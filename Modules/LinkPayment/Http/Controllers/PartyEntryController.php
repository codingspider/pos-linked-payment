<?php

namespace Modules\LinkPayment\Http\Controllers;

use App\BusinessLocation;
use App\Contact;
use App\Transaction;
use App\TransactionPayment;
use App\Utils\TransactionUtil;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Yajra\DataTables\Facades\DataTables;

/**
 * Journal Entry and Party to Party transfer (Vyapar style).
 *
 * Journal Entry  : one party, [Paid] = party owes us more (receivable), [Received] = we owe the party more (payable).
 * Party to Party : two parties, one amount. The "paid" party gets a [Paid] row, the "received" party a [Received] row.
 *
 * Both are transactions of type journal_entry / party_transfer with sub_type paid / received.
 * They change only the party balance and ledger (no stock, not in sales / purchase reports)
 * and can be linked with Link Payment, Payment In and Payment Out like any other open amount.
 */
class PartyEntryController extends Controller
{
    protected $transactionUtil;

    const KINDS = [
        'journal' => ['type' => 'journal_entry', 'ref' => 'journal_entry', 'prefix' => 'JE'],
        'transfer' => ['type' => 'party_transfer', 'ref' => 'party_transfer', 'prefix' => 'PTP'],
    ];

    public function __construct(TransactionUtil $transactionUtil)
    {
        $this->transactionUtil = $transactionUtil;
    }

    protected function authorizeAccess()
    {
        if (! auth()->user()->can('sell.payments') && ! auth()->user()->can('purchase.payments')) {
            abort(403, 'Unauthorized action.');
        }
    }

    // ---------------------------------------------------------------- lists

    public function journalList(Request $request)
    {
        return $this->listPage($request, 'journal');
    }

    public function transferList(Request $request)
    {
        return $this->listPage($request, 'transfer');
    }

    protected function listPage(Request $request, $kind)
    {
        $this->authorizeAccess();
        $business_id = $request->session()->get('user.business_id');
        $type = self::KINDS[$kind]['type'];

        if ($request->ajax()) {
            $query = Transaction::leftJoin('contacts as c', 'transactions.contact_id', '=', 'c.id')
                ->leftJoin('users as u', 'transactions.created_by', '=', 'u.id')
                ->where('transactions.business_id', $business_id)
                ->where('transactions.type', $type)
                ->select(
                    'transactions.id', 'transactions.transaction_date', 'transactions.ref_no', 'transactions.sub_type',
                    'transactions.final_total', 'transactions.payment_status', 'transactions.additional_notes',
                    'c.name as party', 'c.supplier_business_name',
                    DB::raw("CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, '')) as added_by"),
                    DB::raw('(SELECT COALESCE(SUM(IF(tp.is_return = 1, -1 * tp.amount, tp.amount)), 0) FROM transaction_payments tp WHERE tp.transaction_id = transactions.id) as linked')
                );

            if (! empty($request->input('start_date')) && ! empty($request->input('end_date'))) {
                $query->whereDate('transactions.transaction_date', '>=', $request->input('start_date'))
                    ->whereDate('transactions.transaction_date', '<=', $request->input('end_date'));
            }

            $delete_url = $kind == 'journal' ? 'journal-entry' : 'party-to-party';

            return DataTables::of($query)
                ->editColumn('transaction_date', '{{@format_datetime($transaction_date)}}')
                ->editColumn('party', function ($row) {
                    return e(trim($row->party.(! empty($row->supplier_business_name) ? ' ('.$row->supplier_business_name.')' : '')));
                })
                ->editColumn('sub_type', function ($row) {
                    return $row->sub_type == 'paid'
                        ? '<span class="label bg-green">'.__('lang_v1.pe_paid').'</span>'
                        : '<span class="label bg-red">'.__('lang_v1.pe_received').'</span>';
                })
                ->editColumn('final_total', function ($row) {
                    return '<span class="display_currency" data-currency_symbol="true">'.$row->final_total.'</span>';
                })
                ->editColumn('linked', function ($row) {
                    return '<span class="display_currency" data-currency_symbol="true">'.$row->linked.'</span>';
                })
                ->addColumn('balance', function ($row) {
                    return '<span class="display_currency" data-currency_symbol="true">'.($row->final_total - $row->linked).'</span>';
                })
                ->addColumn('link_count', function ($row) {
                    return (new \App\Utils\TransactionUtil())->linkCount($row->id);
                })
                ->addColumn('edit_count', function ($row) {
                    return (new \App\Utils\TransactionUtil())->editCount($row->id);
                })
                ->editColumn('payment_status', function ($row) {
                    return __('lang_v1.'.$row->payment_status);
                })
                ->editColumn('additional_notes', '{{ $additional_notes }}')
                ->addColumn('action', function ($row) use ($delete_url) {
                    // Edit / Edit History / Link History (link history = the same window as the party ledger rows)
                    return '<button type="button" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-primary btn-modal" data-container=".view_modal" data-href="'
                        .url('link-payment/'.$delete_url.'/'.$row->id.'/edit').'"><i class="glyphicon glyphicon-edit"></i> '.__('messages.edit').'</button> '
                        .'<button type="button" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-default btn-modal" data-container=".view_modal" data-href="'
                        .url('link-payment/'.$delete_url.'/'.$row->id.'/history').'"><i class="fa fa-history"></i> '.__('linkpayment::lang.edit_history').'</button> '
                        .'<button type="button" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-info btn-modal" data-container=".view_modal" data-href="'
                        .url('link-payment/ledger-row').'?transaction_id='.$row->id.'"><i class="fa fa-history"></i> '.__('linkpayment::lang.link_history').'</button> '
                        .'<button type="button" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-error delete_party_entry" data-href="'
                        .url('link-payment/'.$delete_url.'/'.$row->id).'"><i class="fa fa-trash"></i> '.__('messages.delete').'</button>';
                })
                ->rawColumns(['sub_type', 'final_total', 'linked', 'balance', 'action'])
                ->make(true);
        }

        return view('linkpayment::party_entry_list')->with(['kind' => $kind]);
    }

    // ---------------------------------------------------------------- add forms

    public function journalCreate(Request $request)
    {
        $this->authorizeAccess();

        return view('linkpayment::party_entry_form')->with(['kind' => 'journal']);
    }

    public function transferCreate(Request $request)
    {
        $this->authorizeAccess();

        return view('linkpayment::party_entry_form')->with(['kind' => 'transfer']);
    }

    /** GET /link-payment/party-entry/contacts?q= : every party (customer, supplier, both) */
    public function contacts(Request $request)
    {
        $this->authorizeAccess();
        $business_id = $request->session()->get('user.business_id');
        $q = trim((string) $request->input('q'));

        $query = Contact::where('business_id', $business_id)
            ->whereIn('type', ['customer', 'supplier', 'both'])
            ->where(function ($w) {
                $w->whereNull('is_default')->orWhere('is_default', 0);
            });
        if ($q !== '') {
            $query->where(function ($w) use ($q) {
                $w->where('name', 'like', '%'.$q.'%')
                    ->orWhere('supplier_business_name', 'like', '%'.$q.'%')
                    ->orWhere('mobile', 'like', '%'.$q.'%')
                    ->orWhere('contact_id', 'like', '%'.$q.'%');
            });
        }

        return response()->json($query->orderBy('name')->limit(30)->get(['id', 'name', 'supplier_business_name', 'mobile'])
            ->map(function ($c) {
                $text = $c->name.(! empty($c->supplier_business_name) ? ' ('.$c->supplier_business_name.')' : '').(! empty($c->mobile) ? ' - '.$c->mobile : '');

                return ['id' => $c->id, 'text' => $text];
            }));
    }

    // ---------------------------------------------------------------- save

    public function journalStore(Request $request)
    {
        $this->authorizeAccess();
        $business_id = $request->session()->get('user.business_id');

        try {
            $amount = $this->transactionUtil->num_uf($request->input('amount'));
            $sub_type = $request->input('sub_type') == 'received' ? 'received' : 'paid';
            $contact = $this->findContact($business_id, $request->input('contact_id'));
            if (empty($contact) || $amount <= 0) {
                return ['success' => 0, 'msg' => __('lang_v1.pe_err_party_amount')];
            }

            DB::beginTransaction();
            $ref_no = $this->refNo($business_id, 'journal', $request->input('ref_no'));
            $this->createEntry($business_id, 'journal_entry', $sub_type, $contact, $amount, $ref_no, $request);
            DB::commit();

            return ['success' => 1, 'msg' => __('lang_v1.success')];
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            return ['success' => 0, 'msg' => __('messages.something_went_wrong')];
        }
    }

    public function transferStore(Request $request)
    {
        $this->authorizeAccess();
        $business_id = $request->session()->get('user.business_id');

        try {
            $amount = $this->transactionUtil->num_uf($request->input('amount'));
            $paid_party = $this->findContact($business_id, $request->input('paid_contact_id'));
            $received_party = $this->findContact($business_id, $request->input('received_contact_id'));
            if (empty($paid_party) || empty($received_party) || $amount <= 0) {
                return ['success' => 0, 'msg' => __('lang_v1.pe_err_parties_amount')];
            }
            if ($paid_party->id == $received_party->id) {
                return ['success' => 0, 'msg' => __('lang_v1.pe_err_same_party')];
            }

            DB::beginTransaction();
            $ref_no = $this->refNo($business_id, 'transfer', $request->input('ref_no'));
            $paid_row = $this->createEntry($business_id, 'party_transfer', 'paid', $paid_party, $amount, $ref_no, $request);
            // the two halves are paired through transfer_parent_id (received row -> paid row)
            $this->createEntry($business_id, 'party_transfer', 'received', $received_party, $amount, $ref_no, $request, $paid_row->id);
            DB::commit();

            return ['success' => 1, 'msg' => __('lang_v1.success')];
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            return ['success' => 0, 'msg' => __('messages.something_went_wrong')];
        }
    }

    protected function findContact($business_id, $id)
    {
        if (empty($id)) {
            return null;
        }

        return Contact::where('business_id', $business_id)->whereIn('type', ['customer', 'supplier', 'both'])->find($id);
    }

    protected function refNo($business_id, $kind, $typed)
    {
        $typed = trim((string) $typed);
        if ($typed !== '') {
            return $typed;
        }
        $k = self::KINDS[$kind];
        $count = $this->transactionUtil->setAndGetReferenceCount($k['ref'], $business_id);

        return $this->transactionUtil->generateReferenceNumber($k['ref'], $count, $business_id, $k['prefix']);
    }

    protected function createEntry($business_id, $type, $sub_type, $contact, $amount, $ref_no, Request $request, $pair_id = null)
    {
        $location_id = $request->input('location_id');
        $location = ! empty($location_id) ? BusinessLocation::where('business_id', $business_id)->find($location_id) : null;
        if (empty($location)) {
            $location = BusinessLocation::where('business_id', $business_id)->orderBy('id')->first();
        }

        $date = $request->input('transaction_date');
        $date = ! empty($date) ? $this->transactionUtil->uf_date($date, true) : \Carbon::now()->toDateTimeString();

        $t = Transaction::create([
            'business_id' => $business_id,
            'location_id' => optional($location)->id,
            'type' => $type,
            'sub_type' => $sub_type,
            'status' => 'final',
            'payment_status' => 'due',
            'contact_id' => $contact->id,
            'transaction_date' => $date,
            'ref_no' => $ref_no,
            'total_before_tax' => $amount,
            'final_total' => $amount,
            'additional_notes' => $request->input('note'),
            'created_by' => auth()->user()->id,
            'transfer_parent_id' => $pair_id,
        ]);

        $this->transactionUtil->activityLog($t, 'added');

        return $t;
    }

    // ---------------------------------------------------------------- edit / history

    /** The rows of one entry: a Journal Entry is one row, a Party to Party is its [Paid] and [Received] rows. */
    protected function entryRows($business_id, $type, $id)
    {
        $t = Transaction::where('business_id', $business_id)->where('type', $type)->findOrFail($id);
        $rows = ['main' => $t, 'paid' => null, 'received' => null];
        if ($type == 'party_transfer') {
            $pair = ! empty($t->transfer_parent_id)
                ? Transaction::where('business_id', $business_id)->where('type', 'party_transfer')->find($t->transfer_parent_id)
                : Transaction::where('business_id', $business_id)->where('type', 'party_transfer')->where('transfer_parent_id', $t->id)->first();
            $rows['paid'] = $t->sub_type == 'paid' ? $t : $pair;
            $rows['received'] = $t->sub_type == 'paid' ? $pair : $t;
        }

        return $rows;
    }

    protected function paidOn($transaction_id)
    {
        if (empty($transaction_id)) {
            return 0;
        }

        return round((float) TransactionPayment::where('transaction_id', $transaction_id)
            ->sum(DB::raw('IF(is_return = 1, -1 * amount, amount)')), 4);
    }

    public function journalEdit(Request $request, $id)
    {
        return $this->editEntry($request, 'journal', $id);
    }

    public function transferEdit(Request $request, $id)
    {
        return $this->editEntry($request, 'transfer', $id);
    }

    protected function editEntry(Request $request, $kind, $id)
    {
        $this->authorizeAccess();
        $business_id = $request->session()->get('user.business_id');
        $rows = $this->entryRows($business_id, self::KINDS[$kind]['type'], $id);
        $t = $rows['main'];
        $label = function ($cid) {
            $c = Contact::find($cid);

            return $c ? $c->name.(! empty($c->supplier_business_name) && $c->supplier_business_name != $c->name ? ' ('.$c->supplier_business_name.')' : '') : '';
        };

        if ($kind == 'journal') {
            $paid = $this->paidOn($t->id);
            $entry = [
                'id' => $t->id,
                'contact_id' => $t->contact_id, 'contact_text' => $label($t->contact_id),
                'sub_type' => $t->sub_type,
                // once something is paid / linked against it, the party and its side stay as they are
                'party_locked' => $paid > 0,
                'min_amount' => $paid,
            ];
        } else {
            $pp = $this->paidOn(optional($rows['paid'])->id);
            $rp = $this->paidOn(optional($rows['received'])->id);
            $entry = [
                'id' => $t->id,
                'paid_contact_id' => optional($rows['paid'])->contact_id, 'paid_contact_text' => $label(optional($rows['paid'])->contact_id),
                'received_contact_id' => optional($rows['received'])->contact_id, 'received_contact_text' => $label(optional($rows['received'])->contact_id),
                'paid_locked' => $pp > 0,
                'received_locked' => $rp > 0,
                'min_amount' => max($pp, $rp),
            ];
        }
        $entry += [
            'amount' => $t->final_total,
            'date' => $this->transactionUtil->format_date($t->transaction_date, true),
            'ref_no' => $t->ref_no,
            'note' => $t->additional_notes,
        ];

        return view('linkpayment::party_entry_form')->with(['kind' => $kind, 'entry' => $entry]);
    }

    public function journalUpdate(Request $request, $id)
    {
        return $this->updateEntry($request, 'journal', $id);
    }

    public function transferUpdate(Request $request, $id)
    {
        return $this->updateEntry($request, 'transfer', $id);
    }

    protected function updateEntry(Request $request, $kind, $id)
    {
        $this->authorizeAccess();
        $business_id = $request->session()->get('user.business_id');

        try {
            DB::beginTransaction();
            $rows = $this->entryRows($business_id, self::KINDS[$kind]['type'], $id);
            $amount = round((float) $this->transactionUtil->num_uf($request->input('amount')), 4);
            $date = $request->input('transaction_date');
            $date = ! empty($date) ? $this->transactionUtil->uf_date($date, true) : $rows['main']->transaction_date;
            $ref_no = trim((string) $request->input('ref_no')) !== '' ? trim((string) $request->input('ref_no')) : $rows['main']->ref_no;
            $note = $request->input('note');

            // what each row should become: [row, contact id, sub_type]
            $plan = [];
            if ($kind == 'journal') {
                $plan[] = [$rows['main'], (int) $request->input('contact_id'), $request->input('sub_type') == 'received' ? 'received' : 'paid'];
            } else {
                if ((int) $request->input('paid_contact_id') === (int) $request->input('received_contact_id')) {
                    throw new \Exception(__('lang_v1.pe_err_same_party'));
                }
                $plan[] = [$rows['paid'], (int) $request->input('paid_contact_id'), 'paid'];
                $plan[] = [$rows['received'], (int) $request->input('received_contact_id'), 'received'];
            }
            if ($amount <= 0) {
                throw new \Exception(__('lang_v1.pe_err_party_amount'));
            }

            foreach ($plan as [$row, $cid, $sub]) {
                if (empty($row)) {
                    continue;
                }
                $row = Transaction::where('id', $row->id)->lockForUpdate()->first();
                $paid = $this->paidOn($row->id);
                $contact = $this->findContact($business_id, $cid);
                if (empty($contact)) {
                    throw new \Exception(__('lang_v1.pe_err_parties_amount'));
                }
                if ($paid > 0 && ((int) $contact->id !== (int) $row->contact_id || $sub !== $row->sub_type)) {
                    throw new \Exception(__('linkpayment::lang.pe_err_party_linked'));
                }
                if ($amount + 0.0001 < $paid) {
                    throw new \Exception(__('linkpayment::lang.pe_err_amount_below_paid', ['amount' => $this->transactionUtil->num_f($paid)]));
                }

                $before = [
                    'contact' => optional(Contact::find($row->contact_id))->name,
                    'sub_type' => $row->sub_type,
                    'amount' => (float) $row->final_total,
                    'date' => (string) $row->transaction_date,
                    'ref_no' => (string) $row->ref_no,
                    'note' => (string) $row->additional_notes,
                ];
                $row->contact_id = $contact->id;
                $row->sub_type = $sub;
                $row->final_total = $amount;
                $row->total_before_tax = $amount;
                $row->transaction_date = $date;
                $row->ref_no = $ref_no;
                $row->additional_notes = $note;
                $row->save();
                $this->transactionUtil->updatePaymentStatus($row->id, $row->final_total);

                $after = [
                    'contact' => $contact->name,
                    'sub_type' => $sub,
                    'amount' => (float) $amount,
                    'date' => (string) $row->transaction_date,
                    'ref_no' => (string) $ref_no,
                    'note' => (string) $note,
                ];
                $changes = [];
                foreach ($after as $k => $v) {
                    if ((string) $before[$k] !== (string) $v) {
                        $changes[$k] = [$before[$k], $v];
                    }
                }
                $this->transactionUtil->activityLog($row, 'edited', null, ['changes' => $changes], false);
            }
            DB::commit();

            return ['success' => 1, 'msg' => __('lang_v1.updated_success')];
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            return ['success' => 0, 'msg' => $e->getMessage()];
        }
    }

    public function journalHistory(Request $request, $id)
    {
        return $this->entryHistory($request, 'journal', $id);
    }

    public function transferHistory(Request $request, $id)
    {
        return $this->entryHistory($request, 'transfer', $id);
    }

    /** Who added / edited the entry and what changed (both rows of a Party to Party). */
    protected function entryHistory(Request $request, $kind, $id)
    {
        $this->authorizeAccess();
        $business_id = $request->session()->get('user.business_id');
        $rows = $this->entryRows($business_id, self::KINDS[$kind]['type'], $id);
        $ids = collect([$rows['main'], $rows['paid'], $rows['received']])->filter()->pluck('id')->unique()->values()->all();
        $side = [];
        foreach ([$rows['main'], $rows['paid'], $rows['received']] as $r) {
            if (! empty($r)) {
                $side[$r->id] = optional(Contact::find($r->contact_id))->name.' ['.($r->sub_type == 'paid' ? __('lang_v1.pe_paid') : __('lang_v1.pe_received')).']';
            }
        }
        $names = [
            'contact' => __('contact.contact'), 'sub_type' => __('lang_v1.pe_side'), 'amount' => __('sale.amount'),
            'date' => __('messages.date'), 'ref_no' => __('purchase.ref_no'), 'note' => __('brand.note'),
        ];
        $logs = DB::table('activity_log AS al')
            ->leftJoin('users AS u', 'u.id', '=', 'al.causer_id')
            ->where('al.subject_type', (new Transaction)->getMorphClass())
            ->whereIn('al.subject_id', $ids)
            ->orderBy('al.id', 'desc')
            ->select('al.*', DB::raw("TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS by_name"))
            ->get();
        $list = [];
        foreach ($logs as $l) {
            $props = json_decode($l->properties ?? '[]', true) ?: [];
            $details = [];
            foreach ((array) ($props['changes'] ?? []) as $k => $pair) {
                $fmt = function ($v) use ($k) {
                    if ($k == 'amount') {
                        return $this->transactionUtil->num_f((float) $v, true);
                    }
                    if ($k == 'date' && ! empty($v)) {
                        return $this->transactionUtil->format_date($v, true);
                    }
                    if ($k == 'sub_type') {
                        return $v == 'paid' ? __('lang_v1.pe_paid') : __('lang_v1.pe_received');
                    }

                    return $v === '' || is_null($v) ? '-' : $v;
                };
                $details[] = ($names[$k] ?? $k).': '.$fmt($pair[0]).' → '.$fmt($pair[1]);
            }
            $list[] = [
                'date' => $this->transactionUtil->format_date($l->created_at, true),
                'action' => __('lang_v1.'.$l->description) !== 'lang_v1.'.$l->description ? __('lang_v1.'.$l->description) : ucfirst($l->description),
                'by' => $l->by_name,
                'row' => $side[$l->subject_id] ?? '',
                'details' => $details,
            ];
        }

        return view('linkpayment::party_entry_history')->with([
            'title' => ($kind == 'journal' ? __('lang_v1.journal_entry') : __('lang_v1.party_transfer')).' '.$rows['main']->ref_no,
            'list' => $list,
        ]);
    }

    // ---------------------------------------------------------------- delete

    public function journalDestroy(Request $request, $id)
    {
        return $this->destroyEntry($request, 'journal_entry', $id);
    }

    public function transferDestroy(Request $request, $id)
    {
        return $this->destroyEntry($request, 'party_transfer', $id);
    }

    protected function destroyEntry(Request $request, $type, $id)
    {
        $this->authorizeAccess();
        $business_id = $request->session()->get('user.business_id');

        try {
            $t = Transaction::where('business_id', $business_id)->where('type', $type)->findOrFail($id);

            // a Party to Party transfer is one entry on two parties: both rows go together
            $rows = collect([$t]);
            if ($type == 'party_transfer') {
                $pair = ! empty($t->transfer_parent_id)
                    ? Transaction::where('business_id', $business_id)->where('type', 'party_transfer')->find($t->transfer_parent_id)
                    : Transaction::where('business_id', $business_id)->where('type', 'party_transfer')->where('transfer_parent_id', $t->id)->first();
                if (! empty($pair)) {
                    $rows->push($pair);
                }
            }

            // anything paid / linked against it must be removed first (it changes other bills)
            if (TransactionPayment::whereIn('transaction_id', $rows->pluck('id')->all())->exists()) {
                return ['success' => 0, 'msg' => __('lang_v1.pe_err_linked')];
            }

            DB::beginTransaction();
            foreach ($rows as $row) {
                $this->transactionUtil->activityLog($row, 'deleted');
                $row->delete();
            }
            DB::commit();

            return ['success' => 1, 'msg' => __('lang_v1.deleted_success')];
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            return ['success' => 0, 'msg' => __('messages.something_went_wrong')];
        }
    }
}
