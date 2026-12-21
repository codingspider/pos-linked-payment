<?php

namespace Modules\TransactionHistory\Utils;

use App\Utils\Util;
use Illuminate\Support\Facades\DB;

/**
 * Turns two snapshots into readable, stored change records. Display values are
 * resolved at the time of the change (customer name, location, user ...).
 */
class HistoryFormatter
{
    protected $business_id;
    protected $util;
    protected $payment_types = null;
    protected static $cache = [];

    /** columns whose values are ids of other tables => [table, name expression] */
    const REFS = [
        'contact_id' => ['contacts', "COALESCE(NULLIF(supplier_business_name, ''), name)"],
        'location_id' => ['business_locations', 'name'],
        'tax_id' => ['tax_rates', 'name'],
        'selling_price_group_id' => ['selling_price_groups', 'name'],
        'types_of_service_id' => ['types_of_services', 'name'],
        'created_by' => ['users', "TRIM(CONCAT(COALESCE(surname, ''), ' ', COALESCE(first_name, ''), ' ', COALESCE(last_name, '')))"],
        'commission_agent' => ['users', "TRIM(CONCAT(COALESCE(surname, ''), ' ', COALESCE(first_name, ''), ' ', COALESCE(last_name, '')))"],
        'res_waiter_id' => ['users', "TRIM(CONCAT(COALESCE(surname, ''), ' ', COALESCE(first_name, ''), ' ', COALESCE(last_name, '')))"],
        'delivery_person' => ['users', "TRIM(CONCAT(COALESCE(surname, ''), ' ', COALESCE(first_name, ''), ' ', COALESCE(last_name, '')))"],
        'account_id' => ['accounts', 'name'],
    ];

    const MONEY_FIELDS = ['final_total', 'total_before_tax', 'tax_amount', 'discount_amount', 'shipping_charges', 'round_off_amount',
        'additional_expense_value_1', 'additional_expense_value_2', 'additional_expense_value_3', 'additional_expense_value_4',
        'rp_redeemed_amount', 'packing_charge', 'essentials_amount_per_unit_duration'];

    const DATE_FIELDS = ['transaction_date', 'paid_on', 'exp_date', 'repair_completed_on', 'recur_stopped_on', 'delivery_date'];

    public function __construct($business_id)
    {
        $this->business_id = $business_id;
        $this->util = new Util();
    }

    public function diff($before, $after)
    {
        return [
            'fields' => $this->diffFields($before['t'] ?? [], $after['t'] ?? []),
            'lines' => $this->diffRows($before['lines'] ?? [], $after['lines'] ?? [], 'line'),
            'payments' => $this->diffRows($before['payments'] ?? [], $after['payments'] ?? [], 'payment'),
        ];
    }

    public function summary($snap)
    {
        $t = $snap['t'];
        $paid = 0;
        foreach ($snap['payments'] as $p) {
            $paid += $p['is_return'] ? -1 * $p['amount'] : $p['amount'];
        }
        $out = [];
        foreach (['contact_id', 'location_id', 'transaction_date', 'status', 'final_total', 'payment_status'] as $f) {
            if (array_key_exists($f, $t) && $t[$f] !== null && $t[$f] !== '') {
                $out[] = ['label' => $this->label($f), 'value' => $this->display($f, $t[$f])];
            }
        }
        $out[] = ['label' => __('transactionhistory::lang.items'), 'value' => (string) count($snap['lines'])];
        $out[] = ['label' => __('transactionhistory::lang.paid'), 'value' => $this->money($paid)];

        return $out;
    }

    protected function diffFields($old, $new)
    {
        $ignore = config('transactionhistory.ignore_fields', ['id', 'business_id', 'created_at', 'updated_at']);
        $out = [];
        foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $f) {
            if (in_array($f, $ignore)) {
                continue;
            }
            $a = $old[$f] ?? null;
            $b = $new[$f] ?? null;
            if ($this->same($a, $b)) {
                continue;
            }
            $out[] = [
                'field' => $f,
                'label' => $this->label($f),
                'old' => $this->display($f, $a),
                'new' => $this->display($f, $b),
            ];
        }

        return $out;
    }

    protected function diffRows($old, $new, $kind)
    {
        $out = [];
        foreach ($new as $key => $row) {
            if (! array_key_exists($key, $old)) {
                $out[] = ['change' => 'added', 'name' => $this->rowName($kind, $row), 'details' => $this->rowDetails($kind, $row)];
            }
        }
        foreach ($old as $key => $row) {
            if (! array_key_exists($key, $new)) {
                $out[] = ['change' => 'removed', 'name' => $this->rowName($kind, $row), 'details' => $this->rowDetails($kind, $row)];

                continue;
            }
            $diffs = [];
            foreach ($row as $f => $v) {
                if ($f == 'name') {
                    continue;
                }
                $nv = $new[$key][$f] ?? null;
                if (! $this->same($v, $nv)) {
                    $diffs[] = ['label' => $this->rowLabel($f), 'old' => $this->rowValue($f, $v), 'new' => $this->rowValue($f, $nv)];
                }
            }
            if (! empty($diffs)) {
                $out[] = ['change' => 'changed', 'name' => $this->rowName($kind, $new[$key]), 'changes' => $diffs];
            }
        }

        return $out;
    }

    protected function rowName($kind, $row)
    {
        if ($kind == 'line') {
            return $row['name'];
        }
        $name = $this->paymentMethod($row['method']);
        if (! empty($row['payment_ref_no'])) {
            $name .= ' · '.$row['payment_ref_no'];
        }

        return $name;
    }

    protected function rowDetails($kind, $row)
    {
        if ($kind == 'line') {
            $s = __('transactionhistory::lang.qty').' '.$this->qty($row['quantity']).' × '.$this->money($row['unit_price']);
            if ((string) $row['discount'] !== '0') {
                $s .= ', '.__('transactionhistory::lang.discount').' '.$this->rowValue('discount', $row['discount']);
            }

            return $s;
        }
        $s = ($row['is_return'] ? __('transactionhistory::lang.change_return').' ' : '').$this->money($row['amount']);
        if (! empty($row['paid_on'])) {
            $s .= ' · '.$this->display('paid_on', $row['paid_on']);
        }
        if (! empty($row['note'])) {
            $s .= ' · '.$row['note'];
        }

        return $s;
    }

    protected function rowLabel($f)
    {
        $key = 'transactionhistory::lang.row_'.$f;
        $l = __($key);

        return $l === $key ? ucfirst(str_replace('_', ' ', $f)) : $l;
    }

    protected function rowValue($f, $v)
    {
        if ($v === null || $v === '') {
            return '—';
        }
        switch ($f) {
            case 'quantity':
            case 'quantity_returned':
                return $this->qty($v);
            case 'unit_price':
            case 'amount':
                return $this->money($v);
            case 'discount':
                return is_numeric($v) ? $this->money($v) : (string) $v;
            case 'method':
                return $this->paymentMethod($v);
            case 'is_return':
                return $v ? __('messages.yes') : __('messages.no');
        }

        return $this->display($f, $v);
    }

    // ------------------------------------------------------------------

    protected function same($a, $b)
    {
        if (($a === null || $a === '') && ($b === null || $b === '')) {
            return true;
        }
        if (is_numeric($a) && is_numeric($b)) {
            return abs((float) $a - (float) $b) < 0.00005;
        }

        return (string) $a === (string) $b;
    }

    public function label($f)
    {
        $key = 'transactionhistory::lang.field_'.$f;
        $l = __($key);

        return $l === $key ? ucfirst(str_replace('_', ' ', $f)) : $l;
    }

    public function display($f, $v)
    {
        if ($v === null || $v === '') {
            return '—';
        }
        if (isset(self::REFS[$f]) && is_numeric($v)) {
            return $this->ref($f, $v);
        }
        if (in_array($f, self::DATE_FIELDS)) {
            try {
                return $this->util->format_date($v, strlen((string) $v) > 10);
            } catch (\Throwable $e) {
                return (string) $v;
            }
        }
        if (in_array($f, ['status', 'payment_status', 'shipping_status', 'sub_status', 'discount_type', 'pay_term_type'])) {
            $key = 'lang_v1.'.$v;
            $l = __($key);

            return $l === $key ? ucfirst(str_replace('_', ' ', (string) $v)) : $l;
        }
        if (is_numeric($v) && (in_array($f, self::MONEY_FIELDS) || strpos((string) $v, '.') !== false)) {
            return $this->money($v);
        }

        return mb_strimwidth((string) $v, 0, 300, '…');
    }

    protected function ref($f, $id)
    {
        [$table, $expr] = self::REFS[$f];
        $k = $table.':'.$id;
        if (! array_key_exists($k, static::$cache)) {
            try {
                static::$cache[$k] = DB::table($table)->where('id', $id)->value(DB::raw($expr.' as n'));
            } catch (\Throwable $e) {
                static::$cache[$k] = null;
            }
        }

        return static::$cache[$k] ?: '#'.$id;
    }

    protected function money($v)
    {
        try {
            return $this->util->num_f($v);
        } catch (\Throwable $e) {
            return number_format((float) $v, 2);
        }
    }

    protected function qty($v)
    {
        try {
            return $this->util->num_f($v, false, null, true);
        } catch (\Throwable $e) {
            return rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
        }
    }

    protected function paymentMethod($m)
    {
        if (is_null($this->payment_types)) {
            try {
                $this->payment_types = $this->util->payment_types(null, true, $this->business_id);
            } catch (\Throwable $e) {
                $this->payment_types = [];
            }
        }

        return $this->payment_types[$m] ?? ucfirst(str_replace('_', ' ', (string) $m));
    }
}
