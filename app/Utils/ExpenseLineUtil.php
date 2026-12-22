<?php

namespace App\Utils;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Expense rows: one expense (one ref no, one total, one payment) with many rows, each with its own
 * category / sub category, description, quantity × rate. The expense keeps the first row's category
 * in its own columns so older screens still show one; category reports count every row under its own category.
 */
class ExpenseLineUtil
{
    const TABLE = 'expense_lines';

    protected static $ready = null;

    public static function ready($create = false)
    {
        if (static::$ready === true) {
            return true;
        }
        try {
            if (! Schema::hasTable(self::TABLE)) {
                if (! $create) {
                    return false;
                }
                Schema::create(self::TABLE, function ($table) {
                    $table->bigIncrements('id');
                    $table->unsignedInteger('transaction_id')->index();
                    $table->unsignedInteger('expense_category_id')->nullable()->index();
                    $table->unsignedInteger('expense_sub_category_id')->nullable();
                    $table->string('description')->nullable();
                    $table->decimal('quantity', 22, 4)->default(1);
                    $table->decimal('unit_price', 22, 4)->default(0);
                    $table->decimal('line_total', 22, 4)->default(0);
                    $table->timestamps();
                    $table->foreign('transaction_id')->references('id')->on('transactions')->onDelete('cascade');
                });
            }
            static::$ready = true;
        } catch (\Throwable $e) {
            Log::warning('Expense lines table: '.$e->getMessage());

            return false;
        }

        return true;
    }

    /**
     * Reads the rows posted with the expense form. When there are rows, the expense's total and its
     * (first) category are taken from them, so the core save code stores the right values.
     * Returns the clean rows, or null when the form has no rows (old form / import).
     */
    public function prepare(Request $request, TransactionUtil $util)
    {
        $posted = $request->input('expense_lines');
        if (! is_array($posted)) {
            return null;
        }
        $rows = [];
        foreach ($posted as $r) {
            $qty = round((float) $util->num_uf($r['quantity'] ?? 1), 4);
            $rate = round((float) $util->num_uf($r['unit_price'] ?? 0), 4);
            $cat = (int) ($r['expense_category_id'] ?? 0);
            $desc = trim((string) ($r['description'] ?? ''));
            if ($cat <= 0 && $rate == 0 && $desc === '') {
                continue; // empty row
            }
            if ($cat <= 0) {
                throw new \Exception(__('lang_v1.el_err_category'), 4221);
            }
            if ($qty <= 0 || $rate < 0) {
                throw new \Exception(__('lang_v1.el_err_amount'), 4221);
            }
            $rows[] = [
                'expense_category_id' => $cat,
                'expense_sub_category_id' => ! empty($r['expense_sub_category_id']) ? (int) $r['expense_sub_category_id'] : null,
                'description' => $desc !== '' ? mb_substr($desc, 0, 190) : null,
                'quantity' => $qty,
                'unit_price' => $rate,
                'line_total' => round($qty * $rate, 4),
            ];
        }
        if (empty($rows)) {
            throw new \Exception(__('lang_v1.el_err_no_rows'), 4221);
        }
        $total = round(array_sum(array_column($rows, 'line_total')), 4);
        if ($total <= 0) {
            throw new \Exception(__('lang_v1.el_err_amount'), 4221);
        }
        $request->merge([
            'final_total' => $util->num_f($total),
            'expense_category_id' => $rows[0]['expense_category_id'],
            'expense_sub_category_id' => $rows[0]['expense_sub_category_id'],
        ]);

        return $rows;
    }

    /** Replaces the expense's rows. */
    public function save($transaction_id, array $rows)
    {
        DB::table(self::TABLE)->where('transaction_id', $transaction_id)->delete();
        $now = \Carbon::now();
        foreach ($rows as $r) {
            DB::table(self::TABLE)->insert($r + ['transaction_id' => $transaction_id, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    /** Rows of a saved expense for the edit form (an older expense without rows gives one row from its own fields). */
    public function rowsFor($expense)
    {
        $rows = static::ready() ? DB::table(self::TABLE)->where('transaction_id', $expense->id)->orderBy('id')->get()
            ->map(function ($r) {
                return (array) $r;
            })->all() : [];
        if (empty($rows)) {
            $rows[] = [
                'expense_category_id' => $expense->expense_category_id,
                'expense_sub_category_id' => $expense->expense_sub_category_id,
                'description' => null,
                'quantity' => 1,
                'unit_price' => (float) $expense->final_total,
                'line_total' => (float) $expense->final_total,
            ];
        }

        return $rows;
    }

    /**
     * SQL of a derived table (transaction_id, cat_id, sub_cat_id, amt): every expense row under its own
     * category, plus expenses without rows under their own category. Null when there is no rows table yet.
     */
    public static function categorySplitSql()
    {
        if (! static::ready()) {
            return null;
        }

        return '(SELECT el.transaction_id, el.expense_category_id AS cat_id, el.expense_sub_category_id AS sub_cat_id, el.line_total AS amt FROM expense_lines el'
            .' UNION ALL SELECT t2.id, t2.expense_category_id, t2.expense_sub_category_id, t2.final_total FROM transactions t2'
            ." WHERE t2.type IN ('expense', 'expense_refund') AND NOT EXISTS (SELECT 1 FROM expense_lines e2 WHERE e2.transaction_id = t2.id))";
    }
}
