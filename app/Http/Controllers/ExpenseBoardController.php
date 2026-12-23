<?php

namespace App\Http\Controllers;

use App\Utils\ExpenseLineUtil;
use App\Utils\TransactionUtil;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Yajra\DataTables\Facades\DataTables;

/**
 * Expense list "Category" and "Items" view: left = categories / items with totals,
 * right = the expenses of the selected category / item.
 * An expense with rows counts each row under its own category / item.
 */
class ExpenseBoardController extends Controller
{
    protected $transactionUtil;

    public function __construct(TransactionUtil $transactionUtil)
    {
        $this->transactionUtil = $transactionUtil;
    }

    private function authorizeView()
    {
        if (! auth()->user()->can('all_expense.access') && ! auth()->user()->can('view_own_expense')) {
            abort(403, 'Unauthorized action.');
        }
    }

    /** derived table: transaction_id, cat_id, sub_cat_id, amt */
    private function categorySplit()
    {
        ExpenseLineUtil::ready(true);

        return ExpenseLineUtil::categorySplitSql();
    }

    /** derived table: transaction_id, item, amt (row description, or the expense title for expenses without rows) */
    private function itemSplit()
    {
        ExpenseLineUtil::ready(true);

        return "(SELECT el.transaction_id, TRIM(el.description) AS item, el.line_total AS amt FROM expense_lines el WHERE el.description IS NOT NULL AND TRIM(el.description) <> ''"
            ." UNION ALL SELECT t2.id, TRIM(t2.expense_title), t2.final_total FROM transactions t2 WHERE t2.type IN ('expense', 'expense_refund')"
            ." AND t2.expense_title IS NOT NULL AND TRIM(t2.expense_title) <> '' AND NOT EXISTS (SELECT 1 FROM expense_lines e2 WHERE e2.transaction_id = t2.id))";
    }

    /** same scope and filters as the expense list */
    private function scope($q)
    {
        $business_id = request()->session()->get('user.business_id');
        $q->where('t.business_id', $business_id)->whereIn('t.type', ['expense', 'expense_refund']);

        $permitted = auth()->user()->permitted_locations();
        if ($permitted != 'all') {
            $q->whereIn('t.location_id', $permitted);
        }
        $is_admin = $this->transactionUtil->is_admin(auth()->user(), $business_id);
        if (! $is_admin && ! auth()->user()->can('all_expense.access')) {
            $uid = auth()->user()->id;
            $q->where(function ($w) use ($uid) {
                $w->where('t.created_by', $uid)->orWhere('t.expense_for', $uid);
            });
        }
        foreach (['location_id' => 't.location_id', 'expense_for' => 't.expense_for', 'created_by' => 't.created_by',
            'contact_id' => 't.contact_id', 'payment_status' => 't.payment_status', ] as $in => $col) {
            if (! empty(request()->input($in))) {
                $q->where($col, request()->input($in));
            }
        }
        if (! empty(request()->start_date) && ! empty(request()->end_date)) {
            $q->whereDate('t.transaction_date', '>=', request()->start_date)
                ->whereDate('t.transaction_date', '<=', request()->end_date);
        }

        return $q;
    }

    private function paidSql()
    {
        return '(SELECT COALESCE(SUM(IF(tpx.is_return = 1, -1 * tpx.amount, tpx.amount)), 0) FROM transaction_payments tpx WHERE tpx.transaction_id = t.id)';
    }

    /** GET expense-board/groups?mode=category|item */
    public function groups()
    {
        $this->authorizeView();
        $mode = request()->input('mode') == 'item' ? 'item' : 'category';
        $sign = "IF(t.type = 'expense_refund', -1, 1)";
        $due = 'GREATEST(t.final_total - '.$this->paidSql().', 0)';

        if ($mode == 'item') {
            $q = DB::table(DB::raw($this->itemSplit().' AS xs'))->join('transactions AS t', 't.id', '=', 'xs.transaction_id');
            $this->scope($q);
            // per expense first (so each expense's due is counted once per item), then per item
            $per = $q->select(DB::raw('LOWER(xs.item) AS k'), DB::raw('MIN(xs.item) AS name'), 't.id',
                DB::raw("SUM({$sign} * xs.amt) AS amt"), DB::raw("MAX({$due}) AS due"))
                ->groupBy(DB::raw('LOWER(xs.item)'), 't.id')->get();
            $items = [];
            foreach ($per as $r) {
                if (! isset($items[$r->k])) {
                    $items[$r->k] = ['key' => $r->name, 'name' => $r->name, 'amount' => 0, 'due' => 0, 'count' => 0];
                }
                $items[$r->k]['amount'] += (float) $r->amt;
                $items[$r->k]['due'] += (float) $r->due;
                $items[$r->k]['count']++;
            }

            return response()->json(['mode' => 'item', 'groups' => array_values($items)]);
        }

        $q = DB::table(DB::raw($this->categorySplit().' AS xc'))->join('transactions AS t', 't.id', '=', 'xc.transaction_id');
        $this->scope($q);
        $per = $q->select(DB::raw('COALESCE(xc.cat_id, 0) AS cat'), DB::raw('COALESCE(xc.sub_cat_id, 0) AS sub'), 't.id',
            DB::raw("SUM({$sign} * xc.amt) AS amt"), DB::raw("MAX({$due}) AS due"))
            ->groupBy(DB::raw('COALESCE(xc.cat_id, 0)'), DB::raw('COALESCE(xc.sub_cat_id, 0)'), 't.id')->get();

        $business_id = request()->session()->get('user.business_id');
        $names = DB::table('expense_categories')->where('business_id', $business_id)->pluck('name', 'id')->toArray();
        $parents = DB::table('expense_categories')->where('business_id', $business_id)->pluck('parent_id', 'id')->toArray();
        $cats = [];
        $seen = []; // expense counted once per main / per sub for the due total
        foreach ($per as $r) {
            $cat = (int) $r->cat;
            $sub = (int) $r->sub;
            // a sub category stored as the main category: put it under its parent
            if ($sub == 0 && ! empty($parents[$cat])) {
                $sub = $cat;
                $cat = (int) $parents[$cat];
            }
            if (! isset($cats[$cat])) {
                $cats[$cat] = ['id' => $cat, 'name' => $cat ? ($names[$cat] ?? '#'.$cat) : __('lang_v1.exb_uncategorized'), 'amount' => 0, 'due' => 0, 'count' => 0, 'subs' => []];
            }
            $cats[$cat]['amount'] += (float) $r->amt;
            if (! isset($seen['c'.$cat.'_'.$r->id])) {
                $seen['c'.$cat.'_'.$r->id] = 1;
                $cats[$cat]['due'] += (float) $r->due;
                $cats[$cat]['count']++;
            }
            if ($sub) {
                if (! isset($cats[$cat]['subs'][$sub])) {
                    $cats[$cat]['subs'][$sub] = ['id' => $sub, 'name' => $names[$sub] ?? '#'.$sub, 'amount' => 0, 'due' => 0, 'count' => 0];
                }
                $cats[$cat]['subs'][$sub]['amount'] += (float) $r->amt;
                if (! isset($seen['s'.$sub.'_'.$r->id])) {
                    $seen['s'.$sub.'_'.$r->id] = 1;
                    $cats[$cat]['subs'][$sub]['due'] += (float) $r->due;
                    $cats[$cat]['subs'][$sub]['count']++;
                }
            }
        }
        foreach ($cats as &$c) {
            $c['subs'] = array_values($c['subs']);
        }

        return response()->json(['mode' => 'category', 'groups' => array_values($cats)]);
    }

    /** GET expense-board/rows : DataTable of the selected category / sub category / item */
    public function rows()
    {
        $this->authorizeView();
        $mode = request()->input('mode') == 'item' ? 'item' : 'category';
        $sign = "IF(t.type = 'expense_refund', -1, 1)";

        if ($mode == 'item') {
            $q = DB::table(DB::raw($this->itemSplit().' AS xs'))->join('transactions AS t', 't.id', '=', 'xs.transaction_id')
                ->whereRaw('LOWER(xs.item) = LOWER(?)', [(string) request()->input('item', '')]);
            $amt = "SUM({$sign} * xs.amt)";
        } else {
            $cat = (int) request()->input('cat_id', 0);
            $sub = (int) request()->input('sub_id', 0);
            $q = DB::table(DB::raw($this->categorySplit().' AS xc'))->join('transactions AS t', 't.id', '=', 'xc.transaction_id');
            if ($sub) {
                // the sub category, or the sub category stored as the main category
                $q->where(function ($w) use ($sub) {
                    $w->where('xc.sub_cat_id', $sub)->orWhere(function ($x) use ($sub) {
                        $x->where('xc.cat_id', $sub)->where(function ($y) {
                            $y->whereNull('xc.sub_cat_id')->orWhere('xc.sub_cat_id', 0);
                        });
                    });
                });
            } elseif ($cat) {
                $q->where(function ($w) use ($cat) {
                    $w->where('xc.cat_id', $cat)->orWhereIn('xc.cat_id', function ($s) use ($cat) {
                        $s->select('id')->from('expense_categories')->where('parent_id', $cat);
                    });
                });
            } else {
                $q->where(function ($w) {
                    $w->whereNull('xc.cat_id')->orWhere('xc.cat_id', 0);
                });
            }
            $amt = "SUM({$sign} * xc.amt)";
        }
        $this->scope($q);

        $has_accounts = Schema::hasTable('accounts');
        $pay_sql = $has_accounts
            ? '(SELECT GROUP_CONCAT(DISTINCT IFNULL(acx.name, tpx.method) SEPARATOR \', \') FROM transaction_payments tpx LEFT JOIN accounts acx ON acx.id = tpx.account_id WHERE tpx.transaction_id = t.id)'
            : '(SELECT GROUP_CONCAT(DISTINCT tpx.method SEPARATOR \', \') FROM transaction_payments tpx WHERE tpx.transaction_id = t.id)';

        $q->leftJoin('contacts AS c', 'c.id', '=', 't.contact_id')
            ->select('t.id', 't.transaction_date', 't.ref_no', 't.type', 't.payment_status', 't.final_total', 't.payment_to', 't.document',
                DB::raw("TRIM(COALESCE(NULLIF(c.supplier_business_name, ''), c.name, '')) AS party"),
                DB::raw("{$pay_sql} AS pay_with"),
                DB::raw("{$amt} AS amount"),
                DB::raw('GREATEST(t.final_total - '.$this->paidSql().', 0) AS balance'))
            ->groupBy('t.id', 't.transaction_date', 't.ref_no', 't.type', 't.payment_status', 't.final_total', 't.payment_to', 't.document', 'c.supplier_business_name', 'c.name');

        $methods = $this->transactionUtil->payment_types(null, true, request()->session()->get('user.business_id'));
        $can_edit = auth()->user()->can('expense.edit');
        $can_delete = auth()->user()->can('expense.delete');

        return DataTables::of($q)
            ->filterColumn('party', function ($query, $kw) {
                $query->whereRaw("CONCAT_WS(' ', c.name, c.supplier_business_name, t.payment_to) LIKE ?", ['%'.$kw.'%']);
            })
            ->filterColumn('ref_no', function ($query, $kw) {
                $query->where('t.ref_no', 'like', '%'.$kw.'%');
            })
            ->editColumn('transaction_date', function ($r) {
                return $this->transactionUtil->format_date($r->transaction_date, true);
            })
            ->editColumn('party', function ($r) {
                return e($r->party !== '' ? $r->party : ($r->payment_to ?: ''));
            })
            ->editColumn('pay_with', function ($r) use ($methods) {
                if (empty($r->pay_with)) {
                    return '';
                }
                $out = [];
                foreach (explode(', ', $r->pay_with) as $m) {
                    $out[] = $methods[$m] ?? $m;
                }

                return e(implode(', ', $out));
            })
            ->editColumn('amount', function ($r) {
                return '<span class="exb-num">'.$this->transactionUtil->num_f($r->amount).'</span>';
            })
            ->editColumn('balance', function ($r) {
                return '<span class="exb-num">'.$this->transactionUtil->num_f($r->balance).'</span>';
            })
            ->editColumn('payment_status', function ($r) {
                $s = $r->payment_status ?: 'due';
                $cls = ['paid' => 'exb-paid', 'partial' => 'exb-partial', 'due' => 'exb-due'][$s] ?? 'exb-due';

                return '<a href="'.action([\App\Http\Controllers\TransactionPaymentController::class, 'show'], [$r->id]).'" class="view_payment_modal '.$cls.'">'.e(__('lang_v1.'.$s)).'</a>';
            })
            ->addColumn('action', function ($r) use ($can_edit, $can_delete) {
                $h = '<div class="btn-group exb-menu"><button type="button" class="exb-dots dropdown-toggle" data-toggle="dropdown" aria-expanded="false">&#8942;</button>'
                    .'<ul class="dropdown-menu dropdown-menu-right" role="menu">';
                if ($can_edit) {
                    $h .= '<li><a href="'.action([\App\Http\Controllers\ExpenseController::class, 'edit'], [$r->id]).'"><i class="glyphicon glyphicon-edit"></i> '.__('messages.edit').'</a></li>';
                }
                $h .= '<li><a href="'.action([\App\Http\Controllers\TransactionPaymentController::class, 'show'], [$r->id]).'" class="view_payment_modal"><i class="fas fa-money-bill-alt"></i> '.__('purchase.view_payments').'</a></li>';
                if (! empty($r->document)) {
                    $h .= '<li><a href="'.url('uploads/documents/'.$r->document).'" download=""><i class="fa fa-download"></i> '.__('purchase.download_document').'</a></li>';
                }
                if ($can_delete) {
                    $h .= '<li class="divider"></li><li><a href="#" data-href="'.action([\App\Http\Controllers\ExpenseController::class, 'destroy'], [$r->id]).'" class="delete_expense"><i class="glyphicon glyphicon-trash"></i> '.__('messages.delete').'</a></li>';
                }

                return $h.'</ul></div>';
            })
            ->rawColumns(['amount', 'balance', 'payment_status', 'action'])
            ->make(true);
    }
}
