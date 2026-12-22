<?php

namespace App\Http\Controllers;

use App\Utils\TransactionUtil;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Previous history of an item, shown under the price box while adding / editing a sale or purchase.
 * View only: it never changes the transaction being entered.
 *  - sale:     last 5 final sales of the item to the selected party
 *  - purchase: last 5 purchases of the item (any supplier)
 */
class ItemHistoryController extends Controller
{
    public function index(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $type = in_array($request->input('type'), ['purchase', 'expense']) ? $request->input('type') : 'sell';
        $variation_id = (int) $request->input('variation_id');
        $contact_id = (int) $request->input('contact_id');
        $exclude = (int) $request->input('exclude_id'); // the transaction being edited
        $util = new TransactionUtil();

        if ($type == 'sell' && ! (auth()->user()->can('sell.view') || auth()->user()->can('direct_sell.access') || auth()->user()->can('sell.create') || auth()->user()->can('direct_sell.view'))) {
            abort(403, 'Unauthorized action.');
        }
        if ($type == 'purchase' && ! (auth()->user()->can('purchase.view') || auth()->user()->can('purchase.create'))) {
            abort(403, 'Unauthorized action.');
        }
        if ($type == 'expense') {
            return $this->expenseHistory($request, $business_id, $exclude, $util);
        }
        if ($variation_id <= 0) {
            return ['rows' => []];
        }

        if ($type == 'sell') {
            if ($contact_id <= 0) {
                return ['rows' => [], 'need_party' => true];
            }
            $rows = DB::table('transaction_sell_lines AS sl')
                ->join('transactions AS t', 't.id', '=', 'sl.transaction_id')
                ->where('t.business_id', $business_id)
                ->where('t.type', 'sell')
                ->where('t.status', 'final')
                ->where('t.contact_id', $contact_id)
                ->where('sl.variation_id', $variation_id)
                ->whereNull('sl.parent_sell_line_id')
                ->when($exclude > 0, function ($q) use ($exclude) {
                    $q->where('t.id', '!=', $exclude);
                })
                ->orderBy('t.transaction_date', 'desc')->orderBy('t.id', 'desc')
                ->limit(5)
                ->select('t.id', 't.invoice_no', 't.transaction_date', 'sl.unit_price_inc_tax', 'sl.quantity')
                ->get()
                ->map(function ($r) use ($util) {
                    return [
                        'id' => $r->id,
                        'no' => $r->invoice_no,
                        'date' => $util->format_date($r->transaction_date, true),
                        'rate' => $util->num_f((float) $r->unit_price_inc_tax, true),
                        'qty' => $util->num_f((float) $r->quantity),
                    ];
                });

            return ['rows' => $rows];
        }

        $rows = DB::table('purchase_lines AS pl')
            ->join('transactions AS t', 't.id', '=', 'pl.transaction_id')
            ->leftJoin('contacts AS c', 'c.id', '=', 't.contact_id')
            ->leftJoin('products AS p', 'p.id', '=', 'pl.product_id')
            ->where('t.business_id', $business_id)
            ->where('t.type', 'purchase')
            ->where('pl.variation_id', $variation_id)
            ->when($exclude > 0, function ($q) use ($exclude) {
                $q->where('t.id', '!=', $exclude);
            })
            ->orderBy('t.transaction_date', 'desc')->orderBy('t.id', 'desc')
            ->limit(5)
            ->select('t.id', 't.ref_no', 't.transaction_date', 'pl.purchase_price_inc_tax', 'pl.quantity', 'p.name AS product',
                DB::raw("COALESCE(NULLIF(c.supplier_business_name, ''), c.name) AS supplier"))
            ->get()
            ->map(function ($r) use ($util) {
                return [
                    'id' => $r->id,
                    'no' => $r->ref_no,
                    'item' => $r->product,
                    'supplier' => $r->supplier,
                    'date' => $util->format_date($r->transaction_date, true),
                    'rate' => $util->num_f((float) $r->purchase_price_inc_tax, true),
                    'qty' => $util->num_f((float) $r->quantity),
                ];
            });

        return ['rows' => $rows];
    }

    /** Last 5 expenses of the chosen category (and sub category, when one is chosen). */
    protected function expenseHistory(Request $request, $business_id, $exclude, $util)
    {
        $user = auth()->user();
        if (! ($user->can('all_expense.access') || $user->can('view_own_expense'))) {
            abort(403, 'Unauthorized action.');
        }
        $cat = (int) $request->input('category_id');
        $sub = (int) $request->input('sub_category_id');
        if ($cat <= 0) {
            return ['rows' => [], 'need_category' => true];
        }
        // expense rows count under their own category; expenses without rows under the expense's category
        $split = \App\Utils\ExpenseLineUtil::categorySplitSql()
            ?: "(SELECT t3.id AS transaction_id, t3.expense_category_id AS cat_id, t3.expense_sub_category_id AS sub_cat_id, t3.final_total AS amt FROM transactions t3 WHERE t3.type = 'expense')";
        $rows = DB::table(DB::raw($split.' AS xc'))
            ->join('transactions AS t', 't.id', '=', 'xc.transaction_id')
            ->leftJoin('expense_categories AS ec', 'ec.id', '=', 'xc.cat_id')
            ->leftJoin('expense_categories AS esc', 'esc.id', '=', 'xc.sub_cat_id')
            ->leftJoin('contacts AS c', 'c.id', '=', 't.contact_id')
            ->where('t.business_id', $business_id)
            ->where('t.type', 'expense')
            ->where('xc.cat_id', $cat)
            ->when($sub > 0, function ($q) use ($sub) {
                $q->where('xc.sub_cat_id', $sub);
            })
            ->when($exclude > 0, function ($q) use ($exclude) {
                $q->where('t.id', '!=', $exclude);
            })
            ->when(! $user->can('all_expense.access'), function ($q) use ($user) {
                $q->where('t.created_by', $user->id);
            })
            ->orderBy('t.transaction_date', 'desc')->orderBy('t.id', 'desc')
            ->limit(5)
            ->select('t.id', 't.ref_no', 't.transaction_date', 'xc.amt AS final_total', 't.payment_to', 'ec.name AS category', 'esc.name AS sub_category',
                DB::raw("COALESCE(NULLIF(c.supplier_business_name, ''), c.name) AS contact"))
            ->get()
            ->map(function ($r) use ($util) {
                return [
                    'id' => $r->id,
                    'no' => $r->ref_no,
                    'date' => $util->format_date($r->transaction_date, true),
                    'category' => trim($r->category.(! empty($r->sub_category) ? ' / '.$r->sub_category : '')),
                    'to' => $r->contact ?: $r->payment_to,
                    'rate' => $util->num_f((float) $r->final_total, true),
                ];
            });

        return ['rows' => $rows];
    }
}
