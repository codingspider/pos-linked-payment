<?php

namespace Modules\LinkPayment\Http\Controllers;

use App\Contact;
use App\Transaction;
use App\TransactionPayment;
use App\Utils\ModuleUtil;
use App\Utils\TransactionUtil;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Yajra\DataTables\Facades\DataTables;
use Modules\LinkPayment\Utils\LinkPaymentUtil;

class LinkPaymentController extends Controller
{
    /**
     * Rows for the Link Payment dialog.
     * GET /link-payment/linkable?bill_type=purchase|sell&contact_id=&transaction_id=
     */
    public function linkable(Request $request)
    {
        $bill_type = $request->input('bill_type');
        if (! in_array($bill_type, ['purchase', 'sell', 'sell_return', 'purchase_return', 'expense'])) {
            abort(422);
        }
        $this->authorizeType($bill_type);

        $business_id = $request->session()->get('user.business_id');
        $util = new LinkPaymentUtil();
        LinkPaymentUtil::unusedReady(true);

        $bill = null;
        if (! empty($request->input('transaction_id'))) {
            $bill = Transaction::where('business_id', $business_id)
                ->where('type', $bill_type)
                ->findOrFail($request->input('transaction_id'));
        }

        // return pages send the parent invoice so its existing links can be shown as context rows
        $parent_id = (int) $request->input('parent_id');
        if (! $parent_id && ! empty($bill) && in_array($bill_type, ['sell_return', 'purchase_return'])) {
            $parent_id = (int) $bill->return_parent_id;
        }

        $data = $util->linkableRows($business_id, $bill_type, $request->input('contact_id'), $bill, [], $parent_id ?: null);

        return response()->json([
            'success' => ! empty($data['contact']),
            'contact_name' => optional($data['contact'])->name,
            'contact_type' => optional($data['contact'])->type,
            'rows' => $data['rows'],
        ]);
    }

    // ------------------------------------------------------------------
    // Payment In (Sell menu) / Payment Out (Purchases menu)
    // ------------------------------------------------------------------

    /** GET /link-payment/payment-in */
    public function paymentIn(Request $request)
    {
        return $this->partyPaymentModal($request, 'in');
    }

    /** GET /link-payment/payment-out */
    public function paymentOut(Request $request)
    {
        return $this->partyPaymentModal($request, 'out');
    }

    /** GET /link-payment/payment-in/list : page of all Payment In records (JSON for the table on ajax) */
    public function paymentInList(Request $request)
    {
        return $this->partyPaymentList($request, 'in');
    }

    /** GET /link-payment/payment-out/list */
    public function paymentOutList(Request $request)
    {
        return $this->partyPaymentList($request, 'out');
    }

    /** GET /link-payment/payment-in/{id}/history */
    public function paymentInHistory(Request $request, $id)
    {
        return $this->partyPaymentHistory($request, 'in', $id);
    }

    /** GET /link-payment/payment-out/{id}/history */
    public function paymentOutHistory(Request $request, $id)
    {
        return $this->partyPaymentHistory($request, 'out', $id);
    }

    /** GET /link-payment/payment-in/{id}/edit */
    public function paymentInEdit(Request $request, $id)
    {
        return $this->partyPaymentModal($request, 'in', $id);
    }

    /** GET /link-payment/payment-out/{id}/edit */
    public function paymentOutEdit(Request $request, $id)
    {
        return $this->partyPaymentModal($request, 'out', $id);
    }

    /** PUT /link-payment/payment-in/{id} */
    public function updatePaymentIn(Request $request, $id)
    {
        return $this->storePartyPayment($request, 'in', $id);
    }

    /** PUT /link-payment/payment-out/{id} */
    public function updatePaymentOut(Request $request, $id)
    {
        return $this->storePartyPayment($request, 'out', $id);
    }

    /** GET /link-payment/payment-in/contacts?q= */
    public function paymentInContacts(Request $request)
    {
        return $this->partyPaymentContacts($request, 'in');
    }

    /** GET /link-payment/payment-out/contacts?q= */
    public function paymentOutContacts(Request $request)
    {
        return $this->partyPaymentContacts($request, 'out');
    }

    /** GET /link-payment/payment-in/invoices?contact_id= */
    public function paymentInInvoices(Request $request)
    {
        return $this->partyPaymentInvoices($request, 'in');
    }

    /** GET /link-payment/payment-out/invoices?contact_id= */
    public function paymentOutInvoices(Request $request)
    {
        return $this->partyPaymentInvoices($request, 'out');
    }

    /** POST /link-payment/payment-in */
    public function storePaymentIn(Request $request)
    {
        return $this->storePartyPayment($request, 'in');
    }

    /** POST /link-payment/payment-out */
    public function storePaymentOut(Request $request)
    {
        return $this->storePartyPayment($request, 'out');
    }

    protected function partyPaymentModal(Request $request, $dir, $payment_id = null)
    {
        $this->authorizePartyPayment($dir);
        if (! $request->ajax()) {
            return redirect()->action($dir == 'in'
                ? [\App\Http\Controllers\SellController::class, 'index']
                : [\App\Http\Controllers\PurchaseController::class, 'index']);
        }

        $business_id = $request->session()->get('user.business_id');
        $transactionUtil = new TransactionUtil();

        $payment_types = $transactionUtil->payment_types(null, false, $business_id);
        $accounts = (new ModuleUtil())->accountsDropdown($business_id, true);

        $edit = ! empty($payment_id);
        $edit_contact = null;
        if ($edit) {
            $payment_line = $this->partyPaymentQuery($business_id, $dir)
                ->select('transaction_payments.*')
                ->where('transaction_payments.id', $payment_id)
                ->firstOrFail();
            $edit_contact = $this->partyPaymentContact($business_id, $payment_line->payment_for, $dir);
            if (empty($edit_contact)) {
                abort(404);
            }
            $party_locked = $this->partyPaymentLinked($payment_line->id);
        } else {
            $payment_line = new TransactionPayment();
            $payment_line->method = 'cash';
            $payment_line->paid_on = \Carbon::now()->toDateTimeString();
        }

        $urls = $dir == 'in'
            ? ['store' => 'storePaymentIn', 'contacts' => 'paymentInContacts', 'invoices' => 'paymentInInvoices']
            : ['store' => 'storePaymentOut', 'contacts' => 'paymentOutContacts', 'invoices' => 'paymentOutInvoices'];
        foreach ($urls as $k => $method) {
            $urls[$k] = action([self::class, $method]);
        }
        if ($edit) {
            $urls['store'] = action([self::class, $dir == 'in' ? 'updatePaymentIn' : 'updatePaymentOut'], [$payment_line->id]);
        }

        // opened from a bill (e.g. Expenses list > Payment Out): party and that bill are preselected
        $pre_contact = ! $edit ? $this->partyPaymentContact($business_id, $request->query('contact_id'), $dir) : null;
        $pre_txn = ! empty($pre_contact) ? (int) $request->query('transaction_id') : 0;

        return view('linkpayment::payment_in')
            ->with(compact('payment_types', 'accounts', 'payment_line', 'dir', 'urls', 'edit', 'edit_contact', 'pre_contact', 'pre_txn'))
            ->with('party_locked', $edit ? $party_locked : false);
    }

    /** Parties for the search: contact type "both" only. */
    protected function partyPaymentContacts(Request $request, $dir)
    {
        $this->authorizePartyPayment($dir);
        $business_id = $request->session()->get('user.business_id');
        $term = $request->input('q', '');

        $query = Contact::where('contacts.business_id', $business_id)
            ->whereIn('contacts.type', $this->partyTypes($dir))
            ->active();
        if ($term !== '') {
            $query->where(function ($q) use ($term) {
                $q->where('contacts.name', 'like', '%'.$term.'%')
                    ->orWhere('supplier_business_name', 'like', '%'.$term.'%')
                    ->orWhere('mobile', 'like', '%'.$term.'%')
                    ->orWhere('contacts.contact_id', 'like', '%'.$term.'%');
            });
        }

        $contacts = $query->select(
            'contacts.id',
            DB::raw("IF(contacts.contact_id IS NULL OR contacts.contact_id='', contacts.name, CONCAT(contacts.name, ' (', contacts.contact_id, ')')) AS text")
        )->orderBy('contacts.name')->limit(50)->get();

        return response()->json($contacts);
    }

    /** Outstanding invoices of the selected party. */
    protected function partyPaymentInvoices(Request $request, $dir)
    {
        $this->authorizePartyPayment($dir);
        LinkPaymentUtil::unusedReady(true);
        $business_id = $request->session()->get('user.business_id');

        $contact = $this->partyPaymentContact($business_id, $request->input('contact_id'), $dir);
        if (empty($contact)) {
            return response()->json(['success' => false, 'msg' => __('linkpayment::lang.pi_err_party'), 'rows' => []]);
        }

        $util = new LinkPaymentUtil();
        $own = [];
        if ($request->filled('payment_id')) {
            // editing: give this payment's own applications back to the invoices' outstanding amounts
            $payment = $this->partyPaymentQuery($business_id, $dir)
                ->select('transaction_payments.*')
                ->where('transaction_payments.id', $request->input('payment_id'))
                ->where('transaction_payments.payment_for', $contact->id)
                ->first();
            if (! empty($payment)) {
                $own = $util->partyPaymentOwn($payment->id);
            }
        }
        $data = $util->partyPaymentRows($business_id, $contact->id, $dir, $own, ! empty($payment) ? $payment->id : null);

        return response()->json(['success' => true, 'contact_name' => $contact->name, 'rows' => $data['rows']]);
    }

    protected function storePartyPayment(Request $request, $dir, $payment_id = null)
    {
        $this->authorizePartyPayment($dir);
        $business_id = $request->session()->get('user.business_id');
        $transactionUtil = new TransactionUtil();

        try {
            $parent = null;
            $move_to = null;
            if (! empty($payment_id)) {
                // editing: the party is the one the payment was made for
                $parent = $this->partyPaymentQuery($business_id, $dir)
                    ->select('transaction_payments.*')
                    ->where('transaction_payments.id', $payment_id)
                    ->first();
                if (empty($parent)) {
                    throw new \Exception(__('linkpayment::lang.pl_err_invalid_payment'));
                }
                $contact = $this->partyPaymentContact($business_id, $parent->payment_for, $dir);

                // another party picked: only while the payment is not linked to anything
                $new_contact_id = (int) $request->input('contact_id');
                if (! empty($contact) && $new_contact_id > 0 && $new_contact_id !== (int) $parent->payment_for) {
                    if ($this->partyPaymentLinked($parent->id)) {
                        throw new \Exception(__('linkpayment::lang.pl_err_party_linked'));
                    }
                    $move_to = $this->partyPaymentContact($business_id, $new_contact_id, $dir);
                    if (empty($move_to)) {
                        throw new \Exception(__('linkpayment::lang.pi_err_party'));
                    }
                }
            } else {
                $contact = $this->partyPaymentContact($business_id, $request->input('contact_id'), $dir);
            }
            if (empty($contact)) {
                throw new \Exception(__('linkpayment::lang.pi_err_party'));
            }

            $method = $request->input('method');
            if (! array_key_exists($method, $transactionUtil->payment_types(null, false, $business_id))) {
                throw new \Exception('Payment method not found');
            }

            $inputs = $request->only(['method', 'note', 'card_number', 'card_holder_name',
                'card_transaction_number', 'card_type', 'card_month', 'card_year', 'card_security',
                'cheque_number', 'bank_account_number', 'account_id', ]);
            $inputs['paid_on'] = $request->filled('paid_on')
                ? $transactionUtil->uf_date($request->input('paid_on'), true)
                : \Carbon::now()->toDateTimeString();
            for ($i = 1; $i < 8; $i++) {
                if ($method == 'custom_pay_'.$i) {
                    $inputs['transaction_no'] = $request->input("transaction_no_{$i}");
                }
            }
            if (empty($inputs['note'])) {
                $inputs['note'] = __($dir == 'in' ? 'linkpayment::lang.pi_payment_note' : 'linkpayment::lang.po_payment_note');
            }

            $allocations = [];
            foreach ((array) $request->input('payments', []) as $tid => $amount) {
                $allocations[$tid] = $transactionUtil->num_uf($amount);
            }
            // Payment Out / In of the other side linked with this payment
            $offsets = [];
            foreach ((array) $request->input('offsets', []) as $pid => $amount) {
                $offsets[(int) $pid] = $transactionUtil->num_uf($amount);
                if ($offsets[(int) $pid] <= 0) {
                    throw new \Exception(__('linkpayment::lang.pi_err_row_amount'));
                }
            }

            // the amount, and the amount of every ticked invoice, must be more than 0
            foreach ($allocations as $a) {
                if ($a <= 0) {
                    throw new \Exception(__('linkpayment::lang.pi_err_row_amount'));
                }
            }

            // Total amount received (in) / paid (out). Whatever is not allocated to an invoice is kept as unused.
            $entered_amount = $request->filled('amount') ? $transactionUtil->num_uf($request->input('amount')) : 0;
            if ($entered_amount <= 0) {
                throw new \Exception(__('linkpayment::lang.pi_err_amount_positive'));
            }

            // the links table is made before the DB transaction (making a table ends a MySQL transaction)
            LinkPaymentUtil::offsetsReady(true);
            DB::beginTransaction();
            if (! empty($parent) && ! empty($move_to)) {
                // move the payment (and its unused amount on the advance balance) to the new party
                $locked_parent = TransactionPayment::where('id', $parent->id)->lockForUpdate()->first();
                $unused = round(max((float) $locked_parent->amount - (float) TransactionPayment::where('parent_id', $parent->id)->sum('amount'), 0), 4);
                if ($unused > 0) {
                    $transactionUtil->updateContactBalance(Contact::where('id', $contact->id)->lockForUpdate()->first(), $unused, 'deduct');
                    $transactionUtil->updateContactBalance(Contact::where('id', $move_to->id)->lockForUpdate()->first(), $unused);
                }
                $locked_parent->payment_for = $move_to->id;
                $locked_parent->save();
                $parent->payment_for = $move_to->id;
                $contact = $move_to;
            }
            $lp = new LinkPaymentUtil();
            if (! empty($parent)) {
                // old Payment In <-> Out links are taken off first, then written again as the form has them
                $lp->removeOffsets($parent);
                $lp->updatePartyPayment($business_id, $contact, $parent, $inputs, $allocations, $dir, $entered_amount, true);
                $saved = $parent;
            } else {
                $saved = $lp->savePartyPayment($business_id, $contact, $inputs, $allocations, $dir, $entered_amount);
            }
            $lp->saveOffsets($business_id, $contact, $saved, $dir, $offsets);
            DB::commit();

            $output = ['success' => true, 'msg' => ! empty($parent) ? __('linkpayment::lang.pl_updated') : __('purchase.payment_added_success')];
        } catch (\Exception $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            \Log::emergency('LinkPayment payment '.$dir.': '.$e->getMessage().' @ '.$e->getFile().':'.$e->getLine());
            $output = ['success' => false, 'msg' => $e->getMessage()];
        }

        return response()->json($output);
    }

    /**
     * Saved party-level payments of a direction: no transaction, not a child of another payment.
     * In = credit payments flagged advance (as this module and core "Pay due" save them);
     * Out = debit payments of suppliers / both-type parties.
     */
    protected function partyPaymentQuery($business_id, $dir)
    {
        $q = TransactionPayment::join('contacts as c', 'c.id', '=', 'transaction_payments.payment_for')
            ->where('transaction_payments.business_id', $business_id)
            ->whereNull('transaction_payments.transaction_id')
            ->whereNull('transaction_payments.parent_id')
            ->where('transaction_payments.is_return', 0)
            ->where('transaction_payments.payment_type', $dir == 'in' ? 'credit' : 'debit')
            ->whereIn('c.type', $this->partyTypes($dir));
        if ($dir == 'in') {
            $q->where('transaction_payments.is_advance', 1);
        }

        return $q;
    }

    /** Who added / edited a payment, with what changed. */
    protected function partyPaymentHistory(Request $request, $dir, $id)
    {
        $this->authorizePartyPayment($dir);
        $business_id = $request->session()->get('user.business_id');
        $payment = $this->partyPaymentQuery($business_id, $dir)
            ->select('transaction_payments.*', 'c.name as contact_name')
            ->where('transaction_payments.id', $id)
            ->firstOrFail();

        $tu = new TransactionUtil();
        $money = function ($v) use ($tu) {
            return $tu->num_f((float) $v, true);
        };
        $name = function ($user) {
            return $user ? trim(($user->first_name ?? '').' '.($user->last_name ?? '')) : '';
        };

        $uutil = new LinkPaymentUtil();
        LinkPaymentUtil::unusedReady(true);
        // table rows (invoice, type, date, total, amount) from snapshot allocations
        $table = function (array $allocs, $old_allocs = null) use ($tu, $money) {
            $old_by = [];
            foreach ((array) $old_allocs as $al) {
                $old_by[$al['ref']] = ($old_by[$al['ref']] ?? 0) + (float) $al['amount'];
            }
            $rows = [];
            $seen = [];
            foreach ($allocs as $al) {
                $seen[$al['ref']] = true;
                $amt = $money($al['amount']);
                if ($old_allocs !== null) {
                    if (isset($old_by[$al['ref']])) {
                        if (abs($old_by[$al['ref']] - (float) $al['amount']) <= 0.00005) {
                            continue;
                        }
                        $amt = $money($old_by[$al['ref']]).' → '.$money($al['amount']);
                    } else {
                        $amt = __('linkpayment::lang.pl_hist_new').': '.$amt;
                    }
                }
                $rows[] = [$al['ref'], $al['type'] ?? '', ! empty($al['date']) ? $tu->format_date($al['date']) : '',
                    isset($al['total']) ? $money($al['total']) : '', $amt];
            }
            if ($old_allocs !== null) {
                foreach ((array) $old_allocs as $al) {
                    if (! isset($seen[$al['ref']])) {
                        $rows[] = [$al['ref'], $al['type'] ?? '', ! empty($al['date']) ? $tu->format_date($al['date']) : '',
                            isset($al['total']) ? $money($al['total']) : '', $money($al['amount']).' → '.__('linkpayment::lang.pl_hist_removed')];
                    }
                }
            }

            return $rows;
        };

        $entries = [];
        $activities = \Spatie\Activitylog\Models\Activity::forSubject($payment)
            ->whereIn('description', ['party_payment_added', 'party_payment_edited', 'party_payment_linked', 'party_payment_link_changed', 'party_payment_unlinked'])
            ->with('causer')
            ->orderBy('id', 'desc')
            ->get();
        $logged_bills = [];
        foreach ($activities as $a) {
            $now = $a->getExtraProperty('snapshot') ?: [];
            $old = $a->getExtraProperty('before');
            $lines = [];
            $tbl = [];
            if (in_array($a->description, ['party_payment_linked', 'party_payment_link_changed', 'party_payment_unlinked'])) {
                $logged_bills[] = (int) $a->getExtraProperty('bill_id');
                $o = (float) $a->getExtraProperty('old');
                $n = (float) $a->getExtraProperty('new');
                $lines = [__('linkpayment::lang.pl_col_allocated').': '.$money($now['allocated'] ?? 0),
                    __('linkpayment::lang.pl_col_unused').': '.$money($now['unused'] ?? 0)];
                $one = null;
                foreach ((array) ($now['allocations'] ?? []) as $al) {
                    if ((int) ($al['id'] ?? 0) === (int) $a->getExtraProperty('bill_id')) {
                        $one = $al;
                    }
                }
                $bill_tbl = [[$a->getExtraProperty('bill_ref'), $a->getExtraProperty('bill_type'),
                    ! empty($one['date']) ? $tu->format_date($one['date']) : '', isset($one['total']) ? $money($one['total']) : '',
                    $a->description == 'party_payment_linked' ? $money($n) : ($a->description == 'party_payment_unlinked' ? $money($o).' → '.__('linkpayment::lang.pl_hist_removed') : $money($o).' → '.$money($n))]];
                $label = ['party_payment_linked' => 'pl_hist_linked', 'party_payment_link_changed' => 'pl_hist_link_changed', 'party_payment_unlinked' => 'pl_hist_unlinked'][$a->description];
                $entries[] = [
                    'ts' => strtotime((string) $a->created_at),
                    'when' => $tu->format_date($a->created_at, true),
                    'by' => $name($a->causer),
                    'action' => __('linkpayment::lang.'.$label),
                    'lines' => $lines,
                    'table' => $bill_tbl,
                ];

                continue;
            }
            if (empty($old)) {
                $lines[] = __('linkpayment::lang.pl_col_amount').': '.$money($now['amount'] ?? 0);
                $lines[] = __('linkpayment::lang.pl_col_allocated').': '.$money($now['allocated'] ?? 0);
                $lines[] = __('linkpayment::lang.pl_col_unused').': '.$money($now['unused'] ?? 0);
                $tbl = $table((array) ($now['allocations'] ?? []));
            } else {
                foreach (['amount' => 'pl_col_amount', 'allocated' => 'pl_col_allocated', 'unused' => 'pl_col_unused'] as $k => $label) {
                    if (abs((float) ($old[$k] ?? 0) - (float) ($now[$k] ?? 0)) > 0.00005) {
                        $lines[] = __('linkpayment::lang.'.$label).': '.$money($old[$k] ?? 0).' → '.$money($now[$k] ?? 0);
                    }
                }
                foreach (['method' => 'pl_col_method', 'paid_on' => 'pl_col_date', 'note' => 'pl_col_note'] as $k => $label) {
                    if (($old[$k] ?? '') !== ($now[$k] ?? '')) {
                        $lines[] = __('linkpayment::lang.'.$label).': '.($old[$k] ?? '').' → '.($now[$k] ?? '');
                    }
                }
                $tbl = $table((array) ($now['allocations'] ?? []), (array) ($old['allocations'] ?? []));
                if (empty($lines) && empty($tbl)) {
                    $lines[] = '-';
                }
            }
            $entries[] = [
                'ts' => strtotime((string) $a->created_at),
                'when' => $tu->format_date($a->created_at, true),
                'by' => $name($a->causer),
                'action' => __('linkpayment::lang.'.($a->description == 'party_payment_added' ? 'pl_hist_added' : 'pl_hist_edited')),
                'lines' => $lines,
                'table' => $tbl,
            ];
        }

        // bills that took from this payment before link changes were logged: show them from the bill's own record
        $took = $uutil->partySourced($payment->id);
        foreach ($took as $tid => $amt) {
            if (in_array((int) $tid, $logged_bills)) {
                continue;
            }
            $bill = \App\Transaction::find($tid);
            $use = \Modules\LinkPayment\Entities\TransactionUnusedUse::where('transaction_id', $tid)->first();
            if (empty($bill)) {
                continue;
            }
            $when = ! empty($use) ? $use->created_at : $bill->created_at;
            $by = ! empty($use) ? $use->created_by : $bill->created_by;
            $entries[] = [
                'ts' => strtotime((string) $when),
                'when' => $tu->format_date($when, true),
                'by' => $name(\App\User::find($by)),
                'action' => __('linkpayment::lang.pl_hist_linked'),
                'lines' => [],
                'table' => [[$uutil->refNo($bill), $uutil->typeLabel($bill->type, null, $bill->sub_type),
                    $tu->format_date($bill->transaction_date), $money($bill->final_total), $money($amt)]],
            ];
        }
        usort($entries, function ($a, $b) {
            return ($b['ts'] ?? 0) <=> ($a['ts'] ?? 0);
        });

        // payments saved before history existed: at least show who created it
        if (! $activities->contains('description', 'party_payment_added')) {
            $entries[] = [
                'ts' => strtotime((string) $payment->created_at) - 1,
                'when' => $tu->format_date($payment->created_at, true),
                'by' => $name(\App\User::find($payment->created_by)),
                'action' => __('linkpayment::lang.pl_hist_added'),
                'lines' => [empty($activities->count()) ? __('linkpayment::lang.pl_hist_none') : '-'],
            ];
        }

        $snap = $uutil->partyPaymentSnapshot($payment);
        $current = [
            'amount' => $money($snap['amount']),
            'allocated' => $money($snap['allocated']),
            'unused' => $money($snap['unused']),
            'rows' => array_map(function ($r) use ($tu, $money) {
                return [$r['ref'], $r['type'], $r['date'] !== '' ? $tu->format_date($r['date']) : '', $money($r['total']), $money($r['amount']),
                    __('linkpayment::lang.'.($r['via'] == 'unused' ? 'pl_hist_via_unused' : 'pl_hist_via_payment'))];
            }, $snap['allocations']),
        ];

        $counts = [
            'edited' => $activities->where('description', 'party_payment_edited')->count(),
            'linked_now' => count($current['rows']),
            'link_changes' => $activities->whereIn('description', ['party_payment_linked', 'party_payment_link_changed', 'party_payment_unlinked'])->count(),
        ];

        return view('linkpayment::payment_history')->with(compact('payment', 'entries', 'current', 'counts'));
    }

    protected function partyPaymentList(Request $request, $dir)
    {
        $this->authorizePartyPayment($dir);
        $business_id = $request->session()->get('user.business_id');

        if (! $request->ajax()) {
            return view('linkpayment::payment_list')->with([
                'dir' => $dir,
                'list_url' => action([self::class, $dir == 'in' ? 'paymentInList' : 'paymentOutList']),
                'add_url' => action([self::class, $dir == 'in' ? 'paymentIn' : 'paymentOut']),
            ]);
        }

        $transactionUtil = new TransactionUtil();
        $payment_types = $transactionUtil->payment_types(null, false, $business_id);

        // bills that took part of the unused amount count as applied too
        $with_sources = LinkPaymentUtil::unusedReady(true);
        $allocated_sql = '(SELECT COALESCE(SUM(ch.amount), 0) FROM transaction_payments AS ch WHERE ch.parent_id = transaction_payments.id)'
            .($with_sources ? ' + (SELECT COALESCE(SUM(us.amount), 0) FROM transaction_unused_sources AS us WHERE us.source_payment_id = transaction_payments.id)' : '');
        $linked_sql = "(SELECT GROUP_CONCAT(COALESCE(NULLIF(t.invoice_no, ''), t.ref_no) ORDER BY t.id SEPARATOR ', ') FROM transactions AS t "
            .'WHERE t.id IN (SELECT ch.transaction_id FROM transaction_payments AS ch WHERE ch.parent_id = transaction_payments.id)'
            .($with_sources ? ' OR t.id IN (SELECT us.transaction_id FROM transaction_unused_sources AS us WHERE us.source_payment_id = transaction_payments.id)' : '').')';
        // Payment In <-> Payment Out links count as applied, and the other payment's ref is listed
        if (LinkPaymentUtil::offsetsReady()) {
            $allocated_sql .= ' + (SELECT COALESCE(SUM(po.amount), 0) FROM lp_payment_offsets AS po WHERE po.in_payment_id = transaction_payments.id OR po.out_payment_id = transaction_payments.id)';
            $linked_sql = "CONCAT_WS(', ', ".$linked_sql.', (SELECT GROUP_CONCAT(op.payment_ref_no ORDER BY op.id SEPARATOR \', \') FROM lp_payment_offsets AS po '
                .'JOIN transaction_payments AS op ON op.id = IF(po.in_payment_id = transaction_payments.id, po.out_payment_id, po.in_payment_id) '
                .'WHERE po.in_payment_id = transaction_payments.id OR po.out_payment_id = transaction_payments.id))';
        }

        $subject = DB::getPdo()->quote((new TransactionPayment())->getMorphClass());
        $edited_sql = "(SELECT CONCAT(COALESCE(eu.first_name, ''), ' ', COALESCE(eu.last_name, '')) FROM activity_log AS al "
            .'JOIN users AS eu ON eu.id = al.causer_id WHERE al.subject_type = '.$subject
            ." AND al.subject_id = transaction_payments.id AND al.description = 'party_payment_edited' ORDER BY al.id DESC LIMIT 1)";

        $query = $this->partyPaymentQuery($business_id, $dir)->leftJoin('users as au', 'au.id', '=', 'transaction_payments.created_by')->select(
            'transaction_payments.id',
            'transaction_payments.paid_on',
            'transaction_payments.payment_ref_no',
            'transaction_payments.method',
            'transaction_payments.amount',
            'transaction_payments.note',
            'c.name as contact_name',
            DB::raw("CONCAT(COALESCE(au.first_name, ''), ' ', COALESCE(au.last_name, '')) AS added_by"),
            DB::raw($edited_sql.' AS edited_by'),
            DB::raw('('.$allocated_sql.') AS allocated'),
            DB::raw('GREATEST(transaction_payments.amount - ('.$allocated_sql.'), 0) AS unused'),
            DB::raw($linked_sql.' AS linked_refs')
        );

        if ($request->filled('start_date') && $request->filled('end_date')) {
            $query->whereDate('transaction_payments.paid_on', '>=', $request->input('start_date'))
                ->whereDate('transaction_payments.paid_on', '<=', $request->input('end_date'));
        }

        $edit_action = $dir == 'in' ? 'paymentInEdit' : 'paymentOutEdit';
        $money = function ($v) {
            return '<span class="display_currency" data-currency_symbol="true" data-orig-value="'.(float) $v.'">'.(float) $v.'</span>';
        };

        return DataTables::of($query)
            ->editColumn('paid_on', function ($row) use ($transactionUtil) {
                return $transactionUtil->format_date($row->paid_on, true);
            })
            ->editColumn('method', function ($row) use ($payment_types) {
                return e($payment_types[$row->method] ?? ucfirst(str_replace('_', ' ', (string) $row->method)));
            })
            ->editColumn('amount', function ($row) use ($money) {
                return $money($row->amount);
            })
            ->editColumn('allocated', function ($row) use ($money) {
                return $money($row->allocated);
            })
            ->editColumn('unused', function ($row) use ($money) {
                return $money($row->unused);
            })
            ->addColumn('status', function ($row) {
                // Vyapar statuses: Unused (nothing linked), Partial (some linked), Used (fully linked)
                $amount = round((float) $row->amount, 4);
                $allocated = round((float) $row->allocated, 4);
                if ($allocated <= 0.0001) {
                    $label = __('linkpayment::lang.status_unused');
                    $class = 'label-default';
                } elseif ($allocated + 0.0001 >= $amount) {
                    $label = __('linkpayment::lang.status_used');
                    $class = 'label-success';
                } else {
                    $label = __('linkpayment::lang.status_partial');
                    $class = 'label-warning';
                }

                return '<span class="label '.$class.'">'.e($label).'</span>';
            })
            ->editColumn('linked_refs', function ($row) {
                return e($row->linked_refs ?? '');
            })
            ->addColumn('link_count', function ($row) use ($transactionUtil) {
                return $transactionUtil->partyPaymentLinkCount($row->id);
            })
            ->addColumn('edit_count', function ($row) use ($transactionUtil) {
                return $transactionUtil->partyPaymentEditCount($row->id);
            })
            ->editColumn('note', function ($row) {
                return e($row->note ?? '');
            })
            ->editColumn('added_by', function ($row) {
                return e(trim($row->added_by));
            })
            ->editColumn('edited_by', function ($row) {
                return e(trim((string) $row->edited_by));
            })
            ->addColumn('action', function ($row) use ($edit_action, $dir) {
                return '<button type="button" class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-xs tw-dw-btn-info btn-modal" '
                    .'data-href="'.url('link-payment/payment-'.$dir.'/'.$row->id.'/history').'" data-container=".view_modal">'
                    .'<i class="fa fa-history"></i> '.__('linkpayment::lang.pl_history').'</button> '
                    .'<button type="button" class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-xs tw-dw-btn-primary btn-modal" '
                    .'data-href="'.action([self::class, $edit_action], [$row->id]).'" data-container=".view_modal">'
                    .'<i class="glyphicon glyphicon-edit"></i> '.__('linkpayment::lang.pl_edit').'</button>';
            })
            ->filterColumn('contact_name', function ($q, $keyword) {
                $q->where('c.name', 'like', '%'.$keyword.'%');
            })
            ->orderColumn('contact_name', 'c.name $1')
            ->orderColumn('allocated', 'allocated $1')
            ->orderColumn('unused', 'unused $1')
            ->orderColumn('linked_refs', 'linked_refs $1')
            ->orderColumn('added_by', 'added_by $1')
            ->orderColumn('edited_by', 'edited_by $1')
            ->rawColumns(['method', 'amount', 'allocated', 'unused', 'status', 'linked_refs', 'note', 'action'])
            ->make(true);
    }

    /** GET /link-payment/ledger-row: related transactions of one party ledger row (modal). */
    public function ledgerRow(Request $request)
    {
        $user = auth()->user();
        if (! ($user->can('supplier.view') || $user->can('customer.view') || $user->can('supplier.view_own') || $user->can('customer.view_own'))) {
            abort(403, 'Unauthorized action.');
        }
        $business_id = $request->session()->get('user.business_id');
        $data = (new LinkPaymentUtil())->ledgerRelated($business_id, $request->input('payment_id'), $request->input('transaction_id'));
        if (empty($data)) {
            abort(404);
        }

        return view('linkpayment::ledger_related')->with($data);
    }

    /** GET /link-payment/return-check?type=sell|purchase&id=: the return already made from that sale / purchase, if any. */
    public function returnCheck(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $is_sell = $request->input('type') === 'sell';
        $ret = Transaction::where('business_id', $business_id)
            ->where('type', $is_sell ? 'sell_return' : 'purchase_return')
            ->where('return_parent_id', (int) $request->input('id'))
            ->first();
        if (empty($ret)) {
            return response()->json(['exists' => false]);
        }
        $ref = $ret->invoice_no ?: $ret->ref_no;

        return response()->json([
            'exists' => true,
            'ref' => $ref,
            'title' => __('linkpayment::lang.return_exists_title'),
            'msg' => __('linkpayment::lang.return_exists_msg', [
                'ref' => $ref,
                'date' => (new \App\Utils\TransactionUtil())->format_date($ret->transaction_date, true),
            ]),
        ]);
    }

    /** GET /link-payment/payment-edit-target?id=: the Payment In / Out (or bill) a payment row of the party belongs to. */
    public function paymentEditTarget(Request $request)
    {
        $user = auth()->user();
        if (! ($user->can('supplier.view') || $user->can('customer.view') || $user->can('supplier.view_own') || $user->can('customer.view_own'))) {
            abort(403, 'Unauthorized action.');
        }
        $business_id = $request->session()->get('user.business_id');
        $payment = TransactionPayment::where('business_id', $business_id)->find((int) $request->input('id'));
        if (empty($payment)) {
            return response()->json(['success' => 0]);
        }
        // a payment a Payment In / Out applied to an invoice is edited through its Payment In / Out
        $target_id = ! empty($payment->parent_id) ? (int) $payment->parent_id : (int) $payment->id;
        $contact = Contact::where('business_id', $business_id)->find($payment->payment_for ?: optional($payment->transaction)->contact_id);
        $meta = (new LinkPaymentUtil())->ledgerPaymentLinks([$target_id], $contact);
        $edit = $meta[$target_id]['edit'] ?? null;
        if (empty($edit)) {
            return response()->json(['success' => 0]);
        }

        return response()->json([
            'success' => 1,
            'kind' => $edit['kind'],
            'url' => $edit['kind'] === 'party' ? preg_replace('/\?link=1$/', '', $edit['url']) : $edit['url'],
        ]);
    }

    /** A Payment In / Out is linked when it is applied to a bill or a bill took part of its unused amount. */
    protected function partyPaymentLinked($payment_id)
    {
        return TransactionPayment::where('parent_id', $payment_id)->exists()
            || ! empty((new LinkPaymentUtil())->partySourced($payment_id))
            || ! empty((new LinkPaymentUtil())->offsetsOf($payment_id));
    }

    protected function partyPaymentContact($business_id, $contact_id, $dir)
    {
        if (empty($contact_id)) {
            return null;
        }

        return Contact::where('business_id', $business_id)
            ->whereIn('type', $this->partyTypes($dir))
            ->find($contact_id);
    }

    /**
     * Parties that can receive this payment: "both" parties, plus customers
     * for Payment In and suppliers for Payment Out (contacts created before
     * the Parties change are still customer / supplier).
     */
    protected function partyTypes($dir)
    {
        return $dir == 'in' ? ['both', 'customer'] : ['both', 'supplier'];
    }

    protected function authorizePartyPayment($dir)
    {
        if (! auth()->user()->can($dir == 'in' ? 'sell.payments' : 'purchase.payments')) {
            abort(403, 'Unauthorized action.');
        }
    }

    protected function authorizeType($bill_type)
    {
        $user = auth()->user();
        if ($bill_type == 'sell_return') {
            $allowed = $user->can('access_sell_return') || $user->can('access_own_sell_return');
        } elseif ($bill_type == 'purchase_return') {
            $allowed = $user->can('purchase.update');
        } elseif ($bill_type == 'expense') {
            $allowed = $user->can('all_expense.access') || $user->can('view_own_expense');
        } else {
            $allowed = $bill_type == 'purchase'
            ? ($user->can('purchase.create') || $user->can('purchase.update'))
            : ($user->can('sell.create') || $user->can('direct_sell.access') || $user->can('sell.update') || $user->can('direct_sell.update'));
        }
        if (! $allowed) {
            abort(403, 'Unauthorized action.');
        }
    }
}
