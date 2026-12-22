<?php

namespace App\Utils;

use Illuminate\Support\Facades\DB;

/**
 * Advanced column-based filters (Excel-like) for the Sale, Purchase, Expense and Product lists.
 * The page sends adv_filter = {"logic":"and|or","rules":[{"f":field,"op":operator,"v":value,"v2":value2}]}
 * with every DataTables request; apply() turns it into safe WHERE conditions on the list query.
 * Every column is an SQL expression defined here (never taken from the request), values are bound.
 */
class AdvancedFilterUtil
{
    const OPS = [
        'text' => ['eq', 'neq', 'contains', 'not_contains', 'starts', 'ends', 'empty', 'not_empty'],
        'number' => ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'between', 'empty', 'not_empty'],
        'date' => ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'between', 'empty', 'not_empty'],
        'select' => ['eq', 'neq', 'empty', 'not_empty'],
    ];

    const MAX_RULES = 25;

    /** Name of a user (sql: users table alias $a) */
    private static function userName($col)
    {
        return "(SELECT TRIM(CONCAT_WS(' ', uu.surname, uu.first_name, uu.last_name)) FROM users uu WHERE uu.id = {$col})";
    }

    private static function contactName()
    {
        return "(SELECT TRIM(CONCAT_WS(' ', NULLIF(cc.supplier_business_name, ''), cc.name)) FROM contacts cc WHERE cc.id = transactions.contact_id)";
    }

    private static function paid()
    {
        return '(SELECT COALESCE(SUM(IF(tpx.is_return = 1, -1 * tpx.amount, tpx.amount)), 0) FROM transaction_payments tpx WHERE tpx.transaction_id = transactions.id)';
    }

    private static function locations($business_id)
    {
        $q = DB::table('business_locations')->where('business_id', $business_id);
        $permitted = auth()->user()->permitted_locations();
        if ($permitted != 'all') {
            $q->whereIn('id', $permitted);
        }

        return $q->orderBy('name')->pluck('name', 'id')->toArray();
    }

    private static function paymentStatuses()
    {
        return ['paid' => __('lang_v1.paid'), 'due' => __('lang_v1.due'), 'partial' => __('lang_v1.partial')];
    }

    /** Columns per module: key => [label, type, sql, options?, match?] */
    public static function fields($module, $business_id)
    {
        $paid = self::paid();
        $loc = ['Business location', 'select', 'transactions.location_id', self::locations($business_id)];
        $date = ['Date', 'date', 'transactions.transaction_date'];
        $notes = ['Note', 'text', 'transactions.additional_notes'];
        $added = ['Added by', 'text', self::userName('transactions.created_by')];
        $pstatus = ['Payment status', 'select', 'transactions.payment_status', self::paymentStatuses()];

        if ($module == 'sell') {
            $shipping = [];
            try {
                $shipping = (new Util)->shipping_statuses();
            } catch (\Throwable $e) {
            }

            return [
                'date' => $date,
                'invoice_no' => ['Invoice No.', 'text', 'transactions.invoice_no'],
                'customer' => ['Customer name', 'text', self::contactName()],
                'mobile' => ['Contact number', 'text', '(SELECT cc.mobile FROM contacts cc WHERE cc.id = transactions.contact_id)'],
                'location' => $loc,
                'payment_status' => $pstatus,
                'total' => ['Total amount', 'number', 'transactions.final_total'],
                'paid' => ['Total paid', 'number', $paid],
                'due' => ['Sell due', 'number', "(transactions.final_total - {$paid})"],
                'discount' => ['Discount amount', 'number', 'transactions.discount_amount'],
                'tax' => ['Tax amount', 'number', 'transactions.tax_amount'],
                'items' => ['Total items', 'number', '(SELECT COUNT(*) FROM transaction_sell_lines tslx WHERE tslx.transaction_id = transactions.id AND tslx.parent_sell_line_id IS NULL)'],
                'return_amount' => ['Sell return amount', 'number', "(SELECT COALESCE(SUM(srx.final_total), 0) FROM transactions srx WHERE srx.return_parent_id = transactions.id AND srx.type = 'sell_return')"],
                'shipping_status' => ['Shipping status', 'select', 'transactions.shipping_status', $shipping],
                'added_by' => $added,
                'sell_note' => ['Sell note', 'text', 'transactions.additional_notes'],
                'staff_note' => ['Staff note', 'text', 'transactions.staff_note'],
            ];
        }

        if ($module == 'purchase') {
            return [
                'date' => $date,
                'ref_no' => ['Reference No', 'text', 'transactions.ref_no'],
                'supplier' => ['Supplier', 'text', self::contactName()],
                'location' => $loc,
                'status' => ['Purchase status', 'select', 'transactions.status', ['received' => __('lang_v1.received'), 'pending' => __('lang_v1.pending'), 'ordered' => __('lang_v1.ordered')]],
                'payment_status' => $pstatus,
                'total' => ['Grand total', 'number', 'transactions.final_total'],
                'paid' => ['Total paid', 'number', $paid],
                'due' => ['Payment due', 'number', "(transactions.final_total - {$paid})"],
                'discount' => ['Discount amount', 'number', 'transactions.discount_amount'],
                'return_amount' => ['Purchase return amount', 'number', "(SELECT COALESCE(SUM(prx.final_total), 0) FROM transactions prx WHERE prx.return_parent_id = transactions.id AND prx.type = 'purchase_return')"],
                'added_by' => $added,
                'notes' => $notes,
            ];
        }

        if ($module == 'expense') {
            $cats = DB::table('expense_categories')->where('business_id', $business_id)->whereNull('deleted_at')
                ->where(function ($q) {
                    $q->whereNull('parent_id')->orWhere('parent_id', 0);
                })->orderBy('name')->pluck('name', 'id')->toArray();
            $subs = DB::table('expense_categories')->where('business_id', $business_id)->whereNull('deleted_at')
                ->where('parent_id', '>', 0)->orderBy('name')->pluck('name', 'id')->toArray();
            $has_lines = ExpenseLineUtil::ready();
            // an expense matches a category when the expense or any of its rows has it
            $cat_match = function ($col) use ($has_lines) {
                return "(transactions.expense_{$col} = ?".($has_lines ? " OR EXISTS (SELECT 1 FROM expense_lines elx WHERE elx.transaction_id = transactions.id AND elx.expense_{$col} = ?)" : '').')';
            };
            $f = [
                'date' => $date,
                'ref_no' => ['Reference No', 'text', 'transactions.ref_no'],
                'category' => ['Expense category', 'select', 'transactions.expense_category_id', $cats, $cat_match('category_id')],
                'sub_category' => ['Sub category', 'select', 'transactions.expense_sub_category_id', $subs, $cat_match('sub_category_id')],
                'location' => $loc,
                'payment_status' => $pstatus,
                'total' => ['Total amount', 'number', 'transactions.final_total'],
                'paid' => ['Total paid', 'number', $paid],
                'due' => ['Payment due', 'number', "(transactions.final_total - {$paid})"],
                'contact' => ['Expense for contact', 'text', self::contactName()],
                'expense_for' => ['Expense for', 'text', self::userName('transactions.expense_for')],
                'added_by' => $added,
                'notes' => ['Expense note', 'text', 'transactions.additional_notes'],
            ];
            if ($has_lines) {
                $f['row_description'] = ['Row description', 'text', "(SELECT GROUP_CONCAT(elx.description SEPARATOR ' | ') FROM expense_lines elx WHERE elx.transaction_id = transactions.id)"];
            }

            return $f;
        }

        if ($module == 'product') {
            $permitted = auth()->user()->permitted_locations();
            $loc_sql = $permitted == 'all' ? '' : (' AND vldx.location_id IN ('.(implode(',', array_map('intval', (array) $permitted)) ?: '0').')');

            return [
                'name' => ['Product name', 'text', 'products.name'],
                'sku' => ['SKU', 'text', 'products.sku'],
                'type' => ['Product type', 'select', 'products.type', ['single' => 'Single', 'variable' => 'Variable', 'combo' => 'Combo']],
                'category' => ['Category', 'text', '(SELECT cx.name FROM categories cx WHERE cx.id = products.category_id)'],
                'sub_category' => ['Sub category', 'text', '(SELECT cx.name FROM categories cx WHERE cx.id = products.sub_category_id)'],
                'brand' => ['Brand', 'text', '(SELECT bx.name FROM brands bx WHERE bx.id = products.brand_id)'],
                'unit' => ['Unit', 'text', '(SELECT ux.actual_name FROM units ux WHERE ux.id = products.unit_id)'],
                'tax' => ['Tax', 'text', '(SELECT trx.name FROM tax_rates trx WHERE trx.id = products.tax)'],
                'selling_price' => ['Selling price (inc. tax)', 'number', '(SELECT MAX(vx.sell_price_inc_tax) FROM variations vx WHERE vx.product_id = products.id AND vx.deleted_at IS NULL)'],
                'purchase_price' => ['Purchase price (inc. tax)', 'number', '(SELECT MAX(vx.dpp_inc_tax) FROM variations vx WHERE vx.product_id = products.id AND vx.deleted_at IS NULL)'],
                'stock' => ['Current stock', 'number', "(SELECT COALESCE(SUM(vldx.qty_available), 0) FROM variation_location_details vldx JOIN variations vx ON vx.id = vldx.variation_id WHERE vx.product_id = products.id AND vx.deleted_at IS NULL{$loc_sql})"],
                'alert_quantity' => ['Alert quantity', 'number', 'products.alert_quantity'],
                'status' => ['Status', 'select', 'products.is_inactive', ['0' => 'Active', '1' => 'Inactive']],
                'not_for_selling' => ['Not for selling', 'select', 'products.not_for_selling', ['1' => 'Yes', '0' => 'No']],
                'created_at' => ['Created date', 'date', 'products.created_at'],
            ];
        }

        return [];
    }

    /** Field list for the page (no SQL) */
    public static function clientFields($module, $business_id)
    {
        $out = [];
        foreach (self::fields($module, $business_id) as $key => $f) {
            $row = ['key' => $key, 'label' => $f[0], 'type' => $f[1]];
            if ($f[1] == 'select') {
                $row['options'] = [];
                foreach (($f[3] ?? []) as $v => $l) {
                    $row['options'][] = ['v' => (string) $v, 'l' => (string) $l];
                }
            }
            $out[] = $row;
        }

        return $out;
    }

    /** Adds the advanced filter conditions of the current request to $query */
    public static function apply($query, $module)
    {
        try {
            $raw = request()->input('adv_filter');
            if (empty($raw)) {
                return $query;
            }
            $data = is_array($raw) ? $raw : json_decode($raw, true);
            if (empty($data['rules']) || ! is_array($data['rules'])) {
                return $query;
            }
            $or = strtolower($data['logic'] ?? 'and') === 'or';
            $fields = self::fields($module, request()->session()->get('user.business_id'));

            $parts = [];
            foreach (array_slice($data['rules'], 0, self::MAX_RULES) as $r) {
                $p = self::condition($fields, $r);
                if ($p) {
                    $parts[] = $p;
                }
            }
            if (empty($parts)) {
                return $query;
            }
            $query->where(function ($w) use ($parts, $or) {
                foreach ($parts as $p) {
                    $or ? $w->orWhereRaw($p[0], $p[1]) : $w->whereRaw($p[0], $p[1]);
                }
            });
        } catch (\Throwable $e) {
            \Log::warning('Advanced filter: '.$e->getMessage());
        }

        return $query;
    }

    /** One rule → [sql, bindings] or null when the rule is not valid / not complete */
    private static function condition($fields, $r)
    {
        $key = $r['f'] ?? null;
        $op = $r['op'] ?? null;
        if (! is_string($key) || ! isset($fields[$key])) {
            return null;
        }
        [$label, $type, $e] = $fields[$key];
        $match = $fields[$key][4] ?? null;
        if (! in_array($op, self::OPS[$type], true)) {
            return null;
        }
        $v = isset($r['v']) && ! is_array($r['v']) ? trim((string) $r['v']) : '';
        $v2 = isset($r['v2']) && ! is_array($r['v2']) ? trim((string) $r['v2']) : '';

        if ($op == 'empty') {
            return $type == 'text' || $type == 'select' ? ["({$e} IS NULL OR {$e} = '')", []] : ["({$e} IS NULL)", []];
        }
        if ($op == 'not_empty') {
            return $type == 'text' || $type == 'select' ? ["({$e} IS NOT NULL AND {$e} <> '')", []] : ["({$e} IS NOT NULL)", []];
        }
        if ($v === '' || ($op == 'between' && $v2 === '')) {
            return null; // incomplete rule: ignored
        }

        if ($type == 'select') {
            if ($match) {
                $n = substr_count($match, '?');
                $b = array_fill(0, $n, $v);

                return $op == 'eq' ? [$match, $b] : ["NOT {$match}", $b];
            }

            return $op == 'eq' ? ["{$e} = ?", [$v]] : ["({$e} IS NULL OR {$e} <> ?)", [$v]];
        }

        if ($type == 'text') {
            $like = function ($s) {
                return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);
            };
            switch ($op) {
                case 'eq': return ["{$e} = ?", [$v]];
                case 'neq': return ["({$e} IS NULL OR {$e} <> ?)", [$v]];
                case 'contains': return ["{$e} LIKE ?", ['%'.$like($v).'%']];
                case 'not_contains': return ["({$e} IS NULL OR {$e} NOT LIKE ?)", ['%'.$like($v).'%']];
                case 'starts': return ["{$e} LIKE ?", [$like($v).'%']];
                case 'ends': return ["{$e} LIKE ?", ['%'.$like($v)]];
            }

            return null;
        }

        if ($type == 'number') {
            if (! is_numeric($v) || ($op == 'between' && ! is_numeric($v2))) {
                return null;
            }
            $v = (float) $v;
            $v2 = (float) $v2;
            $x = "ROUND({$e}, 4)";
        } else { // date (Y-m-d)
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || ($op == 'between' && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v2))) {
                return null;
            }
            $x = "DATE({$e})";
        }
        switch ($op) {
            case 'eq': return ["{$x} = ?", [$v]];
            case 'neq': return ["({$e} IS NULL OR {$x} <> ?)", [$v]];
            case 'gt': return ["{$x} > ?", [$v]];
            case 'gte': return ["{$x} >= ?", [$v]];
            case 'lt': return ["{$x} < ?", [$v]];
            case 'lte': return ["{$x} <= ?", [$v]];
            case 'between':
                if ($v > $v2) {
                    [$v, $v2] = [$v2, $v];
                }

                return ["{$x} BETWEEN ? AND ?", [$v, $v2]];
        }

        return null;
    }
}
