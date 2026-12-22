<?php

namespace App\Utils;

use App\Business;
use App\Contact;
use App\Events\TransactionPaymentAdded;
use App\Product;
use App\Transaction;
use App\TransactionPayment;
use App\TransactionSellLine;
use App\VariationLocationDetails;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Recycle Bin: a copy of a sale, purchase, return, expense, product or contact is kept when it is deleted,
 * so an admin can bring it back (stock and payments are put back the way they were) or remove it for good.
 *
 * The core delete code is not changed: the copy is taken just before the delete request runs
 * (RecycleBinCapture middleware) and kept only when the record is really gone afterwards.
 * Linked payments (Link Payment module) are not copied: a restored bill comes back with its own payments only.
 */
class RecycleBinUtil
{
    const TABLE = 'recycle_bin';

    /** first part of the DELETE route (resource/{id}) => kind */
    const ROUTES = [
        'sells' => 'sell',
        'pos' => 'sell',
        'purchases' => 'purchase',
        'expenses' => 'expense',
        'sell-return' => 'sell_return',
        'purchase-return' => 'purchase_return',
        'products' => 'product',
        'contacts' => 'contact',
    ];

    protected static $ready = false;

    public static function ready($create = true)
    {
        if (static::$ready) {
            return true;
        }
        try {
            if (! Schema::hasTable(self::TABLE)) {
                if (! $create) {
                    return false;
                }
                Schema::create(self::TABLE, function ($table) {
                    $table->bigIncrements('id');
                    $table->unsignedInteger('business_id')->index();
                    $table->string('kind', 30)->index();
                    $table->unsignedInteger('record_id')->index();
                    $table->string('ref_no')->nullable();
                    $table->string('contact_name')->nullable();
                    $table->decimal('amount', 22, 4)->nullable();
                    $table->unsignedInteger('deleted_by')->nullable();
                    $table->longText('payload');
                    $table->timestamps();
                });
            }
            static::$ready = true;
        } catch (\Throwable $e) {
            Log::warning('Recycle bin table: '.$e->getMessage());

            return false;
        }

        return true;
    }

    public static function isAdmin()
    {
        $user = auth()->user();

        return ! empty($user) && $user->hasRole('Admin#'.session('business.id', $user->business_id));
    }

    protected function rows($table, $column, $value)
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return [];
        }
        $q = DB::table($table);
        is_array($value) ? $q->whereIn($column, $value ?: [0]) : $q->where($column, $value);

        return $q->get()->map(function ($r) {
            return (array) $r;
        })->all();
    }

    /** Payments of a bill that belong to Link Payment (links, Payment In / Out, unused amounts): never copied. */
    protected function linkedPaymentIds($transaction_id)
    {
        $ids = [];
        if (Schema::hasTable('transaction_links')) {
            foreach (DB::table('transaction_links')->where('source_transaction_id', $transaction_id)
                ->orWhere('target_transaction_id', $transaction_id)->get() as $l) {
                $ids[] = (int) $l->source_payment_id;
                $ids[] = (int) $l->target_payment_id;
            }
        }
        if (Schema::hasTable('transaction_unused_uses')) {
            $ids = array_merge($ids, DB::table('transaction_unused_uses')->where('transaction_id', $transaction_id)
                ->whereNotNull('payment_id')->pluck('payment_id')->map(function ($v) {
                    return (int) $v;
                })->all());
        }
        // payments applied from a party payment (Payment In / Out, Pay due)
        $ids = array_merge($ids, DB::table('transaction_payments')->where('transaction_id', $transaction_id)
            ->whereNotNull('parent_id')->pluck('id')->map(function ($v) {
                return (int) $v;
            })->all());

        return array_values(array_unique(array_filter($ids)));
    }

    // ------------------------------------------------------------------ capture

    /** Copy of the record (and everything restore needs) taken before it is deleted. */
    public function capture($business_id, $kind, $id)
    {
        $id = (int) $id;
        if ($id <= 0) {
            return null;
        }
        if ($kind == 'product') {
            $p = DB::table('products')->where('business_id', $business_id)->where('id', $id)->first();
            if (empty($p)) {
                return null;
            }
            $variation_ids = DB::table('variations')->where('product_id', $id)->pluck('id')->all();
            $opening = DB::table('purchase_lines AS pl')->join('transactions AS t', 't.id', '=', 'pl.transaction_id')
                ->where('pl.product_id', $id)->where('t.type', 'opening_stock')->select('pl.*')->get()
                ->map(function ($r) {
                    return (array) $r;
                })->all();

            return [
                'kind' => 'product', 'id' => $id, 'ref_no' => $p->sku, 'contact_name' => $p->name, 'amount' => null,
                'data' => [
                    'products' => [(array) $p],
                    'product_variations' => $this->rows('product_variations', 'product_id', $id),
                    'variations' => $this->rows('variations', 'product_id', $id),
                    'variation_location_details' => $this->rows('variation_location_details', 'product_id', $id),
                    'product_locations' => $this->rows('product_locations', 'product_id', $id),
                    'product_racks' => $this->rows('product_racks', 'product_id', $id),
                    'variation_group_prices' => $this->rows('variation_group_prices', 'variation_id', $variation_ids),
                    'purchase_lines' => $opening,
                ],
            ];
        }
        if ($kind == 'contact') {
            $c = DB::table('contacts')->where('business_id', $business_id)->where('id', $id)->whereNull('deleted_at')->first();
            if (empty($c)) {
                return null;
            }

            return ['kind' => 'contact', 'id' => $id, 'ref_no' => $c->contact_id, 'contact_name' => trim($c->name.(! empty($c->supplier_business_name) && $c->supplier_business_name != $c->name ? ' ('.$c->supplier_business_name.')' : '')),
                'amount' => null, 'data' => ['contacts' => [(array) $c]]];
        }

        $types = ['sell' => ['sell'], 'purchase' => ['purchase'], 'expense' => ['expense', 'expense_refund'],
            'sell_return' => ['sell_return'], 'purchase_return' => ['purchase_return']];
        $t = DB::table('transactions')->where('business_id', $business_id)->where('id', $id)->whereIn('type', $types[$kind] ?? ['-'])->first();
        if (empty($t)) {
            return null;
        }
        $skip = $this->linkedPaymentIds($id);
        $payments = DB::table('transaction_payments')->where('transaction_id', $id)->whereNotIn('id', $skip ?: [0])->get()
            ->map(function ($r) {
                return (array) $r;
            })->all();
        $data = [
            'transactions' => [(array) $t],
            'transaction_sell_lines' => $this->rows('transaction_sell_lines', 'transaction_id', $id),
            'purchase_lines' => $this->rows('purchase_lines', 'transaction_id', $id),
            'expense_lines' => $this->rows('expense_lines', 'transaction_id', $id),
            'transaction_payments' => $payments,
            'linked_payments_left_out' => count(array_filter($skip, function ($pid) use ($id) {
                return DB::table('transaction_payments')->where('id', $pid)->where('transaction_id', $id)->exists();
            })),
        ];
        // a return made from an invoice keeps its quantities on the invoice's lines
        if ($kind == 'sell_return' && ! empty($t->return_parent_id)) {
            $data['parent_returned'] = DB::table('transaction_sell_lines')->where('transaction_id', $t->return_parent_id)
                ->where('quantity_returned', '>', 0)->pluck('quantity_returned', 'id')->all();
        }
        if ($kind == 'purchase_return' && ! empty($t->return_parent_id)) {
            $data['parent_returned'] = DB::table('purchase_lines')->where('transaction_id', $t->return_parent_id)
                ->where('quantity_returned', '>', 0)->pluck('quantity_returned', 'id')->all();
        }
        $contact = $t->contact_id ? DB::table('contacts')->where('id', $t->contact_id)->first() : null;

        return [
            'kind' => $kind, 'id' => $id,
            'ref_no' => in_array($kind, ['sell', 'sell_return']) ? ($t->invoice_no ?: $t->ref_no) : ($t->ref_no ?: $t->invoice_no),
            'contact_name' => optional($contact)->name,
            'amount' => $t->final_total,
            'data' => $data,
        ];
    }

    /** True when the captured record is really gone after the delete request. */
    public function isGone($snap)
    {
        if ($snap['kind'] == 'product') {
            return ! DB::table('products')->where('id', $snap['id'])->exists();
        }
        if ($snap['kind'] == 'contact') {
            return ! DB::table('contacts')->where('id', $snap['id'])->whereNull('deleted_at')->exists();
        }

        return ! DB::table('transactions')->where('id', $snap['id'])->exists();
    }

    public function store($business_id, $snap)
    {
        DB::table(self::TABLE)->insert([
            'business_id' => $business_id,
            'kind' => $snap['kind'],
            'record_id' => $snap['id'],
            'ref_no' => $snap['ref_no'],
            'contact_name' => $snap['contact_name'],
            'amount' => $snap['amount'],
            'deleted_by' => optional(auth()->user())->id,
            'payload' => json_encode($snap['data']),
            'created_at' => \Carbon::now(),
            'updated_at' => \Carbon::now(),
        ]);
    }

    // ------------------------------------------------------------------ restore

    protected function insertRows($table, array $rows)
    {
        if (empty($rows) || ! Schema::hasTable($table)) {
            return;
        }
        $cols = array_flip(Schema::getColumnListing($table));
        foreach ($rows as $r) {
            $r = array_intersect_key((array) $r, $cols);
            if (isset($r['id']) && DB::table($table)->where('id', $r['id'])->exists()) {
                continue;
            }
            DB::table($table)->insert($r);
        }
    }

    /** Brings a bin item back. Throws with a readable message when it can not be restored. */
    public function restore($item)
    {
        $data = json_decode($item->payload, true) ?: [];
        $business_id = (int) $item->business_id;

        if ($item->kind == 'contact') {
            $row = DB::table('contacts')->where('id', $item->record_id)->first();
            if (empty($row)) {
                throw new \Exception(__('lang_v1.rb_err_gone'));
            }
            DB::table('contacts')->where('id', $item->record_id)->update(['deleted_at' => null]);

            return;
        }

        if ($item->kind == 'product') {
            if (DB::table('products')->where('id', $item->record_id)->exists()) {
                throw new \Exception(__('lang_v1.rb_err_exists'));
            }
            foreach (['products', 'product_variations', 'variations', 'variation_location_details', 'product_racks', 'variation_group_prices'] as $tb) {
                $this->insertRows($tb, $data[$tb] ?? []);
            }
            foreach ($data['product_locations'] ?? [] as $r) {
                if (Schema::hasTable('product_locations')) {
                    DB::table('product_locations')->insertOrIgnore($r);
                }
            }
            // opening stock lines whose opening stock entry is still there
            $lines = array_filter($data['purchase_lines'] ?? [], function ($r) {
                return DB::table('transactions')->where('id', $r['transaction_id'])->exists();
            });
            $this->insertRows('purchase_lines', $lines);

            return;
        }

        $t = $data['transactions'][0] ?? null;
        if (empty($t)) {
            throw new \Exception(__('lang_v1.rb_err_gone'));
        }
        if (DB::table('transactions')->where('id', $t['id'])->exists()) {
            throw new \Exception(__('lang_v1.rb_err_exists'));
        }
        if (! empty($t['contact_id']) && ! DB::table('contacts')->where('id', $t['contact_id'])->exists()) {
            throw new \Exception(__('lang_v1.rb_err_contact'));
        }
        $productUtil = new ProductUtil();
        $transactionUtil = new TransactionUtil();

        if ($item->kind == 'sell_return' || ($item->kind == 'purchase_return' && ! empty($t['return_parent_id']))) {
            $parent = DB::table('transactions')->where('id', $t['return_parent_id'])->first();
            if (empty($parent)) {
                throw new \Exception(__('lang_v1.rb_err_parent'));
            }
            if (DB::table('transactions')->where('return_parent_id', $t['return_parent_id'])->where('type', $t['type'])->exists()) {
                throw new \Exception(__('lang_v1.rb_err_parent_returned'));
            }
        }

        $this->insertRows('transactions', [$t]);

        if ($item->kind == 'sell') {
            // the lines, in the order they were saved (combo / modifier lines point to their parent line)
            $lines = $data['transaction_sell_lines'] ?? [];
            usort($lines, function ($a, $b) {
                return $a['id'] - $b['id'];
            });
            foreach ($lines as &$l) {
                $l['quantity_returned'] = 0;
                $l['so_line_id'] = null;
            }
            unset($l);
            $this->insertRows('transaction_sell_lines', $lines);
            if ($t['status'] == 'final') {
                // stock goes out again, exactly as the delete gave it back
                foreach ($lines as $l) {
                    $p = Product::find($l['product_id']);
                    if (! empty($p) && $p->enable_stock == 1 && (float) $l['quantity'] != 0) {
                        VariationLocationDetails::where('variation_id', $l['variation_id'])->where('product_id', $l['product_id'])
                            ->where('location_id', $t['location_id'])->decrement('qty_available', $l['quantity']);
                    }
                }
                $business = Business::find($business_id);
                $pos_settings = ! empty($business->pos_settings) ? json_decode($business->pos_settings, true) : [];
                $sell = Transaction::with('sell_lines')->find($t['id']);
                $transactionUtil->mapPurchaseSell([
                    'id' => $business_id, 'accounting_method' => $business->accounting_method,
                    'location_id' => $t['location_id'], 'pos_settings' => $pos_settings,
                ], $sell->sell_lines, 'purchase', false);
                if (! empty($t['rp_earned']) || ! empty($t['rp_redeemed'])) {
                    $transactionUtil->updateCustomerRewardPoints($t['contact_id'], $t['rp_earned'] ?? 0, 0, $t['rp_redeemed'] ?? 0, 0);
                }
            }
        } elseif ($item->kind == 'purchase') {
            $lines = $data['purchase_lines'] ?? [];
            foreach ($lines as &$l) {
                // what was sold / returned from it moved to other stock when it was deleted
                foreach (['quantity_sold', 'quantity_adjusted', 'quantity_returned', 'mfg_quantity_used', 'po_quantity_purchased'] as $c) {
                    if (array_key_exists($c, $l)) {
                        $l[$c] = 0;
                    }
                }
            }
            unset($l);
            $this->insertRows('purchase_lines', $lines);
            if ($t['status'] == 'received') {
                foreach ($lines as $l) {
                    $productUtil->updateProductQuantity($t['location_id'], $l['product_id'], $l['variation_id'], $l['quantity'], 0, null, false);
                }
            }
        } elseif ($item->kind == 'sell_return') {
            foreach ($data['parent_returned'] ?? [] as $line_id => $qty) {
                $line = TransactionSellLine::find($line_id);
                if (empty($line)) {
                    continue;
                }
                $line->quantity_returned = $qty;
                $line->save();
                $transactionUtil->updateQuantitySoldFromSellLine($line, $qty, 0, false);
                $productUtil->updateProductQuantity($t['location_id'], $line->product_id, $line->variation_id, $qty, 0, null, false);
            }
        } elseif ($item->kind == 'purchase_return') {
            if (! empty($t['return_parent_id'])) {
                foreach ($data['parent_returned'] ?? [] as $line_id => $qty) {
                    $line = DB::table('purchase_lines')->where('id', $line_id)->first();
                    if (empty($line)) {
                        continue;
                    }
                    DB::table('purchase_lines')->where('id', $line_id)->update(['quantity_returned' => $qty]);
                    $productUtil->decreaseProductQuantity($line->product_id, $line->variation_id, $t['location_id'], $qty);
                }
            } else {
                $lines = $data['purchase_lines'] ?? [];
                $this->insertRows('purchase_lines', $lines);
                foreach ($lines as $l) {
                    $productUtil->decreaseProductQuantity($l['product_id'], $l['variation_id'], $t['location_id'], $l['quantity_returned']);
                }
            }
        }

        // expense rows (category / qty x rate)
        $this->insertRows('expense_lines', $data['expense_lines'] ?? []);

        // its own payments (linked payments were left out)
        $pays = $data['transaction_payments'] ?? [];
        $this->insertRows('transaction_payments', $pays);
        // sales and sell returns gave advance payments back to the party when deleted; the others did not
        $refunded_advance = in_array($item->kind, ['sell', 'sell_return']);
        foreach ($pays as $p) {
            $payment = TransactionPayment::find($p['id']);
            if (empty($payment) || ($payment->method == 'advance' && ! $refunded_advance)) {
                continue;
            }
            event(new TransactionPaymentAdded($payment, [
                'transaction_type' => $t['type'],
                'account_id' => $payment->account_id,
                'amount' => $payment->amount,
            ]));
        }
        $transactionUtil->updatePaymentStatus($t['id'], $t['final_total']);
        $transactionUtil->activityLog(Transaction::find($t['id']), 'restored');
    }

    /** Removes the item for good (a contact is deleted from the database too). */
    public function purge($item)
    {
        if ($item->kind == 'contact') {
            $c = Contact::withTrashed()->find($item->record_id);
            if (! empty($c) && ! empty($c->deleted_at)) {
                try {
                    $c->forceDelete();
                } catch (\Throwable $e) {
                    // still referenced somewhere: keep it soft deleted, it stays hidden everywhere
                }
            }
        }
        DB::table(self::TABLE)->where('id', $item->id)->delete();
    }
}
