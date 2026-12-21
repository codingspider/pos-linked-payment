<?php

namespace Modules\TransactionHistory\Utils;

use App\System;
use App\Utils\Util;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\TransactionHistory\Entities\TransactionHistory;

/**
 * Records who created / edited / deleted a transaction and exactly what changed.
 *
 * How it works (no core code is changed):
 *  - The middleware switches recording on for every non-GET web request.
 *  - Model events fire the first time a transaction, one of its lines or one
 *    of its payments is about to change; at that moment the database still
 *    holds the old state, so a full "before" snapshot is taken.
 *  - After the request finishes (committed or rolled back), an "after"
 *    snapshot is taken and the two are compared field by field, line by line
 *    and payment by payment. Only real differences are stored.
 */
class HistoryRecorder
{
    protected static $active = false;
    protected static $before = [];   // id => snapshot (null = did not exist yet)
    protected static $created = [];  // id => true
    protected static $deleted = [];  // id => true
    protected static $installed = null;

    const TRACKED_TYPES = ['sell', 'purchase', 'sell_return', 'purchase_return', 'sales_order', 'purchase_order', 'expense', 'opening_balance'];

    public static function isInstalled()
    {
        if (is_null(static::$installed)) {
            try {
                static::$installed = ! empty(System::getProperty('transactionhistory_version'))
                    && Schema::hasTable('transaction_histories');
            } catch (\Throwable $e) {
                static::$installed = false;
            }
        }

        return static::$installed;
    }

    public static function start()
    {
        static::$active = true;
        static::$before = [];
        static::$created = [];
        static::$deleted = [];
    }

    public static function isActive()
    {
        return static::$active;
    }

    // ------------------------------------------------------------------
    // Event entry points
    // ------------------------------------------------------------------

    /** Something about this transaction is about to change: keep its old state once. */
    public static function touch($transaction_id)
    {
        if (! static::$active || empty($transaction_id) || array_key_exists($transaction_id, static::$before)) {
            return;
        }
        try {
            static::$before[$transaction_id] = static::snapshot($transaction_id);
        } catch (\Throwable $e) {
            \Log::error('TransactionHistory snapshot: '.$e->getMessage());
        }
    }

    public static function created($transaction_id)
    {
        if (! static::$active || empty($transaction_id)) {
            return;
        }
        static::$created[$transaction_id] = true;
        static::$before[$transaction_id] = null;
    }

    public static function deleting($transaction_id)
    {
        if (! static::$active || empty($transaction_id)) {
            return;
        }
        static::touch($transaction_id);
        static::$deleted[$transaction_id] = true;
    }

    // ------------------------------------------------------------------
    // Finish: diff and store
    // ------------------------------------------------------------------

    public static function finish($request)
    {
        if (! static::$active) {
            return;
        }
        static::$active = false;

        $user_id = auth()->check() ? auth()->user()->id : null;
        $ip = $request->ip();
        $source = static::sourceLabel($request);

        foreach (static::$before as $id => $before) {
            try {
                $after = static::snapshot($id);
                if (empty($before) && empty($after)) {
                    continue; // created and rolled back, or never existed
                }
                $type = $after['t']['type'] ?? ($before['t']['type'] ?? null);
                if (! in_array($type, self::TRACKED_TYPES)) {
                    continue;
                }

                $util = new HistoryFormatter($after['t']['business_id'] ?? $before['t']['business_id']);

                if (empty($after)) {
                    $action = 'deleted';
                    $changes = ['summary' => $util->summary($before)];
                } elseif (empty($before)) {
                    $action = 'created';
                    $changes = $util->diff(static::emptySnapshot(), $after);
                    unset($changes['fields']);
                    $changes['summary'] = $util->summary($after);
                } else {
                    $changes = $util->diff($before, $after);
                    if (empty($changes['fields']) && empty($changes['lines']) && empty($changes['payments'])) {
                        continue;
                    }
                    $action = static::editAction($changes);
                }

                $snap = $after ?: $before;
                TransactionHistory::create([
                    'business_id' => $snap['t']['business_id'],
                    'transaction_id' => $id,
                    'transaction_type' => $type,
                    'ref_no' => $snap['t']['invoice_no'] ?: $snap['t']['ref_no'],
                    'action' => $action,
                    'changes' => $changes,
                    'user_id' => $user_id,
                    'ip_address' => $ip,
                    'source' => $source,
                    'created_at' => \Carbon::now(),
                ]);
            } catch (\Throwable $e) {
                \Log::error('TransactionHistory record #'.$id.': '.$e->getMessage().' @ '.$e->getFile().':'.$e->getLine());
            }
        }

        static::$before = [];
        static::$created = [];
        static::$deleted = [];
    }

    protected static function editAction($changes)
    {
        $fields = array_column($changes['fields'] ?? [], 'field');
        $only_payment_fields = empty(array_diff($fields, ['payment_status']));
        if (! empty($changes['payments']) && empty($changes['lines']) && $only_payment_fields) {
            return 'payment';
        }
        if (empty($changes['lines']) && empty($changes['payments']) && $fields == ['status']) {
            return 'status';
        }
        if (empty($changes['lines']) && empty($changes['payments']) && $fields == ['shipping_status']) {
            return 'shipping';
        }

        return 'edited';
    }

    protected static function sourceLabel($request)
    {
        $route = $request->route();
        $name = $route ? $route->getName() : null;
        $action = $route ? class_basename($route->getActionName()) : '';

        return substr(($name ?: $action).' '.$request->method().' /'.ltrim($request->path(), '/'), 0, 190);
    }

    // ------------------------------------------------------------------
    // Snapshots
    // ------------------------------------------------------------------

    public static function emptySnapshot()
    {
        return ['t' => [], 'lines' => [], 'payments' => []];
    }

    public static function snapshot($id)
    {
        $t = DB::table('transactions')->where('id', $id)->first();
        if (empty($t)) {
            return null;
        }

        $lines = [];
        $sell_lines = DB::table('transaction_sell_lines as l')
            ->leftJoin('products as p', 'p.id', '=', 'l.product_id')
            ->leftJoin('variations as v', 'v.id', '=', 'l.variation_id')
            ->where('l.transaction_id', $id)
            ->select('l.id', 'l.quantity', 'l.unit_price_inc_tax', 'l.line_discount_type', 'l.line_discount_amount',
                'l.quantity_returned', 'l.sell_line_note', 'l.parent_sell_line_id', 'p.name as product', 'v.name as variation', 'v.sub_sku')
            ->get();
        foreach ($sell_lines as $l) {
            $lines['s'.$l->id] = [
                'name' => static::productName($l) . (! empty($l->parent_sell_line_id) ? ' (modifier/combo item)' : ''),
                'quantity' => $l->quantity,
                'unit_price' => $l->unit_price_inc_tax,
                'discount' => (float) $l->line_discount_amount > 0 ? ($l->line_discount_type == 'percentage' ? static::pct($l->line_discount_amount).'%' : $l->line_discount_amount) : '0',
                'quantity_returned' => $l->quantity_returned,
                'note' => $l->sell_line_note,
            ];
        }
        $purchase_lines = DB::table('purchase_lines as l')
            ->leftJoin('products as p', 'p.id', '=', 'l.product_id')
            ->leftJoin('variations as v', 'v.id', '=', 'l.variation_id')
            ->where('l.transaction_id', $id)
            ->select('l.id', 'l.quantity', 'l.purchase_price_inc_tax', 'l.discount_percent', 'l.quantity_returned',
                'l.lot_number', 'l.exp_date', 'p.name as product', 'v.name as variation', 'v.sub_sku')
            ->get();
        foreach ($purchase_lines as $l) {
            $lines['p'.$l->id] = [
                'name' => static::productName($l),
                'quantity' => $l->quantity,
                'unit_price' => $l->purchase_price_inc_tax,
                'discount' => (float) $l->discount_percent > 0 ? static::pct($l->discount_percent).'%' : '0',
                'quantity_returned' => $l->quantity_returned,
                'lot_number' => $l->lot_number,
                'exp_date' => $l->exp_date,
            ];
        }

        $payments = [];
        foreach (DB::table('transaction_payments')->where('transaction_id', $id)->get() as $p) {
            $payments[$p->id] = [
                'amount' => $p->amount,
                'method' => $p->method,
                'paid_on' => $p->paid_on,
                'is_return' => $p->is_return,
                'payment_ref_no' => $p->payment_ref_no,
                'account_id' => $p->account_id ?? null,
                'note' => $p->note,
            ];
        }

        return ['t' => (array) $t, 'lines' => $lines, 'payments' => $payments];
    }

    protected static function pct($v)
    {
        return rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
    }

    protected static function productName($l)
    {
        $name = $l->product ?: 'Product';
        if (! empty($l->variation) && $l->variation !== 'DUMMY') {
            $name .= ' - '.$l->variation;
        }
        if (! empty($l->sub_sku)) {
            $name .= ' ('.$l->sub_sku.')';
        }

        return $name;
    }
}
