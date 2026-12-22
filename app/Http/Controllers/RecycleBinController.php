<?php

namespace App\Http\Controllers;

use App\Utils\RecycleBinUtil;
use App\Utils\TransactionUtil;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Recycle Bin: deleted sales, purchases, returns, expenses, products and contacts (admin only). */
class RecycleBinController extends Controller
{
    const KINDS = ['sell', 'sell_return', 'purchase', 'purchase_return', 'expense', 'product', 'contact'];

    protected function authorizeAdmin()
    {
        if (! RecycleBinUtil::isAdmin()) {
            abort(403, 'Unauthorized action.');
        }
        RecycleBinUtil::ready(true);
    }

    protected function item(Request $request, $id)
    {
        $item = DB::table(RecycleBinUtil::TABLE)->where('business_id', $request->session()->get('user.business_id'))->where('id', $id)->first();
        if (empty($item)) {
            abort(404);
        }

        return $item;
    }

    public function index(Request $request)
    {
        $this->authorizeAdmin();
        $business_id = $request->session()->get('user.business_id');

        if ($request->ajax()) {
            $kind = in_array($request->input('kind'), self::KINDS) ? $request->input('kind') : '';
            $query = DB::table(RecycleBinUtil::TABLE.' AS rb')
                ->leftJoin('users AS u', 'u.id', '=', 'rb.deleted_by')
                ->where('rb.business_id', $business_id)
                ->select('rb.id', 'rb.kind', 'rb.record_id', 'rb.ref_no', 'rb.contact_name', 'rb.amount', 'rb.created_at',
                    DB::raw("TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS deleted_by_name"));
            if ($kind !== '') {
                $query->where('rb.kind', $kind);
            }
            $util = new TransactionUtil();
            $labels = self::labels();
            $colors = ['sell' => 'bg-green', 'sell_return' => 'bg-orange', 'purchase' => 'bg-aqua', 'purchase_return' => 'bg-purple',
                'expense' => 'bg-red', 'product' => 'bg-blue', 'contact' => 'bg-gray'];

            return \Yajra\DataTables\Facades\DataTables::of($query)
                ->editColumn('created_at', function ($row) use ($util) {
                    return $util->format_date($row->created_at, true);
                })
                ->editColumn('kind', function ($row) use ($labels, $colors) {
                    return '<span class="label '.($colors[$row->kind] ?? 'bg-gray').'">'.e($labels[$row->kind] ?? $row->kind).'</span>';
                })
                ->editColumn('ref_no', function ($row) {
                    return e($row->ref_no);
                })
                ->editColumn('contact_name', function ($row) {
                    return e($row->contact_name);
                })
                ->editColumn('amount', function ($row) {
                    return is_null($row->amount) ? '' : '<span class="display_currency" data-currency_symbol="true" data-orig-value="'.(float) $row->amount.'">'.(float) $row->amount.'</span>';
                })
                ->editColumn('deleted_by_name', function ($row) {
                    return e($row->deleted_by_name);
                })
                ->addColumn('action', function ($row) use ($labels) {
                    $name = e(($labels[$row->kind] ?? '').' '.$row->ref_no);

                    return '<div style="white-space:nowrap">'
                        .'<button type="button" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-info btn-modal" data-container=".view_modal" data-href="'.url('recycle-bin/'.$row->id).'"><i class="fa fa-eye"></i> '.__('messages.view').'</button> '
                        .'<button type="button" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-success rb-restore" data-href="'.url('recycle-bin/'.$row->id.'/restore').'" data-name="'.$name.'"><i class="fa fa-undo"></i> '.__('lang_v1.rb_restore').'</button> '
                        .'<button type="button" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-error rb-purge" data-href="'.url('recycle-bin/'.$row->id).'" data-name="'.$name.'"><i class="fa fa-trash"></i> '.__('lang_v1.rb_delete_forever').'</button>'
                        .'</div>';
                })
                ->filterColumn('deleted_by_name', function ($q, $keyword) {
                    $q->whereRaw("CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, '')) LIKE ?", ['%'.$keyword.'%']);
                })
                ->orderColumn('deleted_by_name', 'deleted_by_name $1')
                ->rawColumns(['kind', 'amount', 'action'])
                ->make(true);
        }

        $counts = DB::table(RecycleBinUtil::TABLE)->where('business_id', $business_id)
            ->groupBy('kind')->selectRaw('kind, COUNT(*) AS c')->pluck('c', 'kind')->all();

        return view('recycle_bin.index')->with(['kinds' => self::KINDS, 'labels' => self::labels(), 'counts' => $counts]);
    }

    public static function labels()
    {
        return [
            'sell' => __('lang_v1.rb_sale'),
            'sell_return' => __('lang_v1.sell_return'),
            'purchase' => __('lang_v1.rb_purchase'),
            'purchase_return' => __('lang_v1.purchase_return'),
            'expense' => __('lang_v1.expense'),
            'product' => __('sale.product'),
            'contact' => __('contact.contact'),
        ];
    }

    /** What the deleted item held (lines and payments), in a modal. */
    public function show(Request $request, $id)
    {
        $this->authorizeAdmin();
        $item = $this->item($request, $id);
        $data = json_decode($item->payload, true) ?: [];
        $util = new TransactionUtil();

        $products = [];
        $pids = [];
        foreach (array_merge($data['transaction_sell_lines'] ?? [], $data['purchase_lines'] ?? []) as $l) {
            $pids[] = $l['product_id'];
        }
        if (! empty($pids)) {
            $products = DB::table('products')->whereIn('id', array_unique($pids))->pluck('name', 'id')->all();
        }

        return view('recycle_bin.show')->with(compact('item', 'data', 'util', 'products'));
    }

    public function restore(Request $request, $id)
    {
        $this->authorizeAdmin();
        $item = $this->item($request, $id);
        try {
            DB::beginTransaction();
            (new RecycleBinUtil())->restore($item);
            DB::table(RecycleBinUtil::TABLE)->where('id', $item->id)->delete();
            DB::commit();

            return ['success' => 1, 'msg' => __('lang_v1.rb_restored')];
        } catch (\Throwable $e) {
            DB::rollBack();
            \Log::emergency('Recycle bin restore #'.$item->id.': '.$e->getMessage().' @ '.$e->getFile().':'.$e->getLine());
            $msg = $e->getMessage();
            if (get_class($e) == \Illuminate\Database\QueryException::class) {
                $msg = __('messages.something_went_wrong');
            }

            return ['success' => 0, 'msg' => $msg];
        }
    }

    public function destroy(Request $request, $id)
    {
        $this->authorizeAdmin();
        $item = $this->item($request, $id);
        try {
            (new RecycleBinUtil())->purge($item);

            return ['success' => 1, 'msg' => __('lang_v1.rb_deleted')];
        } catch (\Throwable $e) {
            \Log::emergency('Recycle bin purge #'.$item->id.': '.$e->getMessage());

            return ['success' => 0, 'msg' => __('messages.something_went_wrong')];
        }
    }
}
