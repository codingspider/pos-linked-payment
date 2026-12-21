<?php

namespace Modules\LinkPayment\Utils;

use App\Contact;
use App\System;
use App\Transaction;
use App\TransactionPayment;
use App\Utils\TransactionUtil;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Log;
use App\Events\TransactionPaymentAdded;
use App\Events\TransactionPaymentDeleted;
use Modules\LinkPayment\Entities\TransactionLink;
use Modules\LinkPayment\Entities\TransactionUnusedSource;
use Modules\LinkPayment\Entities\TransactionUnusedUse;

/**
 * Link Payment to Transactions.
 *
 * A link settles part of one transaction (the bill being edited, the "source")
 * against an open transaction of the same party on the opposite side (the
 * "target"). Every link is stored once in transaction_links and is carried by
 * two payment rows (method "other"), one on each transaction. Because Ultimate
 * POS derives due amounts, payment status, ledger and reports from
 * transaction_payments, linked money counts as paid / received everywhere
 * without touching core code.
 */
class LinkPaymentUtil
{
    const EPS = 0.005;

    /** Bill types that can open the dialog => types they can link to. */
    const LINKABLE = [
        'purchase' => ['sell', 'purchase_return', 'opening_balance', 'journal_entry', 'party_transfer'],
        'sell' => ['purchase', 'sell_return', 'expense', 'opening_balance', 'journal_entry', 'party_transfer'],
        // returns (credit / debit notes) can open the dialog too, from their own Sell Return / Purchase Return page
        'sell_return' => ['sell', 'purchase_return', 'opening_balance', 'journal_entry', 'party_transfer'],
        'purchase_return' => ['purchase', 'sell_return', 'expense', 'opening_balance', 'journal_entry', 'party_transfer'],
        // an expense for a party links like a purchase (it is money we owe the party)
        'expense' => ['sell', 'purchase_return', 'opening_balance', 'journal_entry', 'party_transfer'],
        // Journal Entry / Party to Party: [Paid] = receivable side, [Received] = payable side (direction() picks the side)
    ];

    /** Bill types that are returns: no unused (advance) balance, the party comes from the parent invoice. */
    const RETURN_TYPES = ['sell_return', 'purchase_return'];

    protected static $installed = null;

    /** @var TransactionUtil */
    protected $transactionUtil;

    public function __construct()
    {
        $this->transactionUtil = new TransactionUtil();
    }

    public static function isInstalled()
    {
        if (is_null(static::$installed)) {
            try {
                static::$installed = ! empty(System::getProperty('linkpayment_version'))
                    && Schema::hasTable('transaction_links');
            } catch (\Throwable $e) {
                static::$installed = false;
            }
        }

        return static::$installed;
    }

    /**
     * True when the current request was posted from a form that carries the
     * Link Payment widget (the injected UI adds link_payment[enabled]=1).
     */
    public static function requestHasForm()
    {
        $request = request();

        return ! empty($request) && ! empty($request->input('link_payment.enabled'));
    }

    // ------------------------------------------------------------------
    // Unused (advance) balance usage
    // ------------------------------------------------------------------

    protected static $unused_ready = false;

    /**
     * True when the table that records unused-balance usage exists. With
     * $create it is created on the spot (only call that outside a DB
     * transaction, e.g. from GET requests and the migration).
     */
    public static function unusedReady($create = false)
    {
        if (static::$unused_ready) {
            return true;
        }
        try {
            if (! Schema::hasTable('transaction_unused_uses')) {
                if (! $create) {
                    return false;
                }
                Schema::create('transaction_unused_uses', function ($table) {
                    $table->bigIncrements('id');
                    $table->unsignedInteger('business_id')->index();
                    $table->unsignedInteger('contact_id')->index();
                    $table->unsignedInteger('transaction_id')->unique();
                    $table->decimal('amount', 22, 4);
                    $table->unsignedInteger('payment_id')->nullable()->index();
                    $table->unsignedInteger('created_by')->nullable();
                    $table->timestamps();
                    $table->foreign('transaction_id')->references('id')->on('transactions')->onDelete('cascade');
                });
            }
            $made_sources = false;
            if (! Schema::hasTable('transaction_unused_sources')) {
                if (! $create) {
                    return false;
                }
                $made_sources = true;
                // which Payment In / Out each bill took its unused amount from
                Schema::create('transaction_unused_sources', function ($table) {
                    $table->bigIncrements('id');
                    $table->unsignedInteger('business_id')->index();
                    $table->unsignedInteger('transaction_id')->index();
                    $table->unsignedInteger('source_payment_id')->index();
                    $table->decimal('amount', 22, 4);
                    $table->timestamps();
                    $table->foreign('transaction_id')->references('id')->on('transactions')->onDelete('cascade');
                });
            }
            static::$unused_ready = true;
            if ($made_sources) {
                (new static())->backfillSources();
            }
        } catch (\Throwable $e) {
            Log::error('LinkPayment unused table: '.$e->getMessage());
        }

        return static::$unused_ready;
    }

    /** The unused-balance usage record of a bill, if any. */
    public function unusedUse($transaction_id)
    {
        if (! static::unusedReady()) {
            return null;
        }

        return TransactionUnusedUse::where('transaction_id', $transaction_id)->first();
    }

    /** Name of an unused-balance row: the party's Payment In (sales) / Payment Out (purchases). */
    public function unusedLabel($bill_type)
    {
        // a Credit Note is settled by a Payment Out, a Debit Note by a Payment In
        if (in_array($bill_type, ['purchase', 'sell_return', 'expense'])) {
            return __('linkpayment::lang.payment_out_label');
        }
        if (in_array($bill_type, ['sell', 'purchase_return'])) {
            return __('linkpayment::lang.payment_in_label');
        }

        return __('linkpayment::lang.unused_balance');
    }

    /** Row shown in the dialog / history for unused balance that has no payment attached (older saves). */
    protected function unusedRow($available, $linked)
    {
        return [
            'id' => 'unused',
            'date' => '',
            'date_display' => '',
            'type' => 'unused_balance',
            'type_label' => $this->unusedLabel(null),
            'ref_no' => '-',
            'total' => max(0, $available),
            'available' => max(0, $available),
            'linked' => $linked,
        ];
    }

    /** payment_type of the party payments a bill takes its unused amount from: sales use Payment In, purchases Payment Out. */
    protected function sourceType($bill_type)
    {
        return in_array($bill_type, ['purchase', 'expense', 'sell_return']) ? 'debit' : 'credit';
    }

    /**
     * The party's individual Payment In (sales) / Payment Out (purchases) that still have an unused amount,
     * oldest first. 'available' adds back what $bill_id already took from the payment, so an edited bill
     * sees its own use as still free. Keyed by payment id.
     */
    public function unusedSources($business_id, $contact_id, $bill_type, $bill_id = null, $with_children = false)
    {
        $parents = TransactionPayment::where('business_id', $business_id)
            ->where('payment_for', $contact_id)
            ->whereNull('transaction_id')
            ->whereNull('parent_id')
            ->where('is_return', 0)
            ->where('payment_type', $this->sourceType($bill_type))
            ->orderBy('paid_on')
            ->orderBy('id')
            ->get();
        if ($parents->isEmpty()) {
            return [];
        }
        $ids = $parents->pluck('id')->all();
        $children = TransactionPayment::whereIn('parent_id', $ids)->groupBy('parent_id')
            ->selectRaw('parent_id, SUM(amount) AS a')->pluck('a', 'parent_id');
        $used = collect();
        $own = collect();
        if (static::unusedReady()) {
            $used = TransactionUnusedSource::whereIn('source_payment_id', $ids)->groupBy('source_payment_id')
                ->selectRaw('source_payment_id, SUM(amount) AS a')->pluck('a', 'source_payment_id');
            if (! empty($bill_id)) {
                $own = TransactionUnusedSource::where('transaction_id', $bill_id)->pluck('amount', 'source_payment_id');
            }
        }
        if ($with_children && ! empty($bill_id)) {
            // what this bill already got through a Payment In / Out of the party (child payments) counts as its own
            $own = collect($own->all());
            foreach ($this->partyChildSums($bill_id) as $pid => $amt) {
                $own[$pid] = round((float) ($own[$pid] ?? 0) + $amt, 4);
            }
        }

        $offs = $this->offsetSums(array_map('intval', $ids));
        $rows = [];
        foreach ($parents as $p) {
            $mine = round((float) ($own[$p->id] ?? 0), 4);
            $free = round((float) $p->amount - (float) ($children[$p->id] ?? 0) - (float) ($used[$p->id] ?? 0) - (float) ($offs[$p->id] ?? 0), 4);
            $available = round(max($free, 0) + $mine, 4);
            if ($available <= self::EPS && $mine <= 0) {
                continue;
            }
            $rows[(int) $p->id] = [
                'id' => 'p'.$p->id,
                'payment_id' => (int) $p->id,
                'date' => $p->paid_on,
                'date_display' => $this->transactionUtil->format_date($p->paid_on),
                'type' => 'unused_balance',
                'type_label' => $this->unusedLabel($bill_type),
                'ref_no' => $p->payment_ref_no ?: ('#'.$p->id),
                'total' => round((float) $p->amount, 4),
                'available' => $available,
                'linked' => $mine,
            ];
        }

        return $rows;
    }

    /**
     * Bills that used unused balance before each Payment In / Out was tracked: attribute their amount to
     * the oldest unused payments (one time, when the sources table is created).
     */
    protected function backfillSources()
    {
        foreach (TransactionUnusedUse::orderBy('id')->get() as $rec) {
            try {
                if (TransactionUnusedSource::where('transaction_id', $rec->transaction_id)->exists()) {
                    continue;
                }
                $bill = Transaction::find($rec->transaction_id);
                if (empty($bill)) {
                    continue;
                }
                foreach ($this->allocateUnused($bill, (float) $rec->amount, [], false) as $pid => $amt) {
                    TransactionUnusedSource::create([
                        'business_id' => $bill->business_id,
                        'transaction_id' => $bill->id,
                        'source_payment_id' => $pid,
                        'amount' => $amt,
                    ]);
                }
            } catch (\Throwable $e) {
                Log::error('LinkPayment backfill: '.$e->getMessage());
            }
        }
    }

    /**
     * Take $amount from the oldest unused payments (FIFO); $taken = payment_id => amount already chosen.
     * $strict = false returns what could be taken instead of failing.
     */
    public function allocateUnused($bill, $amount, array $taken = [], $strict = true)
    {
        $rem = round((float) $amount, 4);
        $map = [];
        foreach ($this->unusedSources($bill->business_id, $bill->contact_id, $bill->type, $bill->id) as $pid => $r) {
            if ($rem <= self::EPS) {
                break;
            }
            $free = round($r['available'] - (float) ($taken[$pid] ?? 0), 4);
            $take = round(min($free, $rem), 4);
            if ($take > 0) {
                $map[$pid] = $take;
                $rem = round($rem - $take, 4);
            }
        }
        if ($strict && $rem > self::EPS) {
            throw new \Exception(__('linkpayment::lang.err_unused_exceeds'));
        }

        return $map;
    }

    /** Replace the payments a bill takes its unused amount from, and write each change to those payments' history. */
    protected function replaceSources($bill, array $map)
    {
        $old = TransactionUnusedSource::where('transaction_id', $bill->id)->pluck('amount', 'source_payment_id')
            ->map(function ($v) {
                return round((float) $v, 4);
            })->all();
        TransactionUnusedSource::where('transaction_id', $bill->id)->delete();
        foreach ($map as $pid => $amt) {
            TransactionUnusedSource::create([
                'business_id' => $bill->business_id,
                'transaction_id' => $bill->id,
                'source_payment_id' => $pid,
                'amount' => $amt,
            ]);
        }
        foreach (array_unique(array_merge(array_keys($old), array_keys($map))) as $pid) {
            $this->logSourceChange($pid, $bill, $old[$pid] ?? 0, $map[$pid] ?? 0);
        }
    }

    /** History entry on a Payment In / Out: a bill took (more / less / none) of its unused amount. */
    protected function logSourceChange($payment_id, $bill, $old, $new)
    {
        try {
            $old = round((float) $old, 4);
            $new = round((float) $new, 4);
            if (abs($old - $new) < 0.00005) {
                return;
            }
            $payment = TransactionPayment::find($payment_id);
            if (empty($payment)) {
                return;
            }
            $action = $old <= 0 ? 'party_payment_linked' : ($new <= 0 ? 'party_payment_unlinked' : 'party_payment_link_changed');
            $this->transactionUtil->activityLog($payment, $action, null, [
                'bill_id' => (int) $bill->id,
                'bill_ref' => $this->refNo($bill),
                'bill_type' => $this->typeLabel($bill->type, null, $bill->sub_type),
                'old' => $old,
                'new' => $new,
                'snapshot' => $this->partyPaymentSnapshot($payment),
            ], false, $payment->business_id);
        } catch (\Throwable $e) {
            Log::error('LinkPayment history: '.$e->getMessage());
        }
    }

    /**
     * Make the bill's unused-balance payment match $desired.
     *   array  = payment_id => amount, the Payment In / Out rows the amount is taken from
     *   number = a total, taken from the oldest unused payments
     *   null   = keep what is recorded and only re-create a payment row that went missing
     * Uses core's "advance" payment method and events, so the party's
     * advance balance, ledger and reports follow core behaviour.
     */
    protected function syncUnused($bill, $desired)
    {
        if (! static::unusedReady()) {
            return;
        }
        $rec = TransactionUnusedUse::where('transaction_id', $bill->id)->lockForUpdate()->first();
        $map = null;
        if (is_array($desired)) {
            $map = [];
            foreach ($desired as $pid => $amt) {
                $amt = round((float) $amt, 4);
                if ((int) $pid > 0 && $amt > 0) {
                    $map[(int) $pid] = ($map[(int) $pid] ?? 0) + $amt;
                }
            }
            $desired = round(array_sum($map), 4);
        } elseif (! is_null($desired)) {
            $desired = round((float) $desired, 4);
            if ($desired > 0 && $this->isLinkableBill($bill)) {
                $map = $this->allocateUnused($bill, $desired);
            } else {
                $map = [];
            }
        }
        if (is_null($desired)) {
            if (empty($rec)) {
                return;
            }
            $desired = (float) $rec->amount;
        }
        if ($desired > 0 && ! $this->isLinkableBill($bill)) {
            $desired = 0;
            $map = [];
        }
        if (empty($rec) && $desired <= 0) {
            if (is_array($map)) {
                $this->replaceSources($bill, []);
            }

            return;
        }
        if (! empty($rec) && $desired > 0 && (int) $rec->contact_id !== (int) $bill->contact_id) {
            throw new \Exception(__('linkpayment::lang.err_party_locked'));
        }

        // every chosen payment must still have that much unused
        if (! empty($map)) {
            TransactionPayment::whereIn('id', array_keys($map))->lockForUpdate()->get();
            $sources = $this->unusedSources($bill->business_id, $bill->contact_id, $bill->type, $bill->id);
            foreach ($map as $pid => $amt) {
                if (! isset($sources[$pid]) || $amt > $sources[$pid]['available'] + self::EPS) {
                    throw new \Exception(__('linkpayment::lang.err_unused_exceeds'));
                }
            }
        }

        $payment = (! empty($rec) && ! empty($rec->payment_id))
            ? TransactionPayment::where('id', $rec->payment_id)->where('transaction_id', $bill->id)->first()
            : null;

        if ($desired <= 0) {
            if (! empty($payment)) {
                $payment->delete();
                event(new TransactionPaymentDeleted($payment)); // core gives the amount back to the advance balance
            }
            $rec->delete();
            $this->replaceSources($bill, []);

            return;
        }

        $contact = Contact::where('id', $bill->contact_id)->lockForUpdate()->first();
        $balance = (float) optional($contact)->balance;

        if (! empty($payment)) {
            $delta = round($desired - (float) $payment->amount, 4);
            if (abs($delta) > 0.00005) {
                if ($delta > $balance + self::EPS) {
                    throw new \Exception(__('linkpayment::lang.err_unused_exceeds'));
                }
                $this->transactionUtil->updateContactBalance($contact, abs($delta), $delta > 0 ? 'deduct' : 'add');
                $payment->amount = $desired;
                $payment->save();
            }
        } else {
            if ($desired > $balance + self::EPS) {
                throw new \Exception(__('linkpayment::lang.err_unused_exceeds'));
            }
            $payment = $this->createUnusedPayment($bill, $desired);
        }

        if (empty($rec)) {
            $rec = new TransactionUnusedUse();
            $rec->business_id = $bill->business_id;
            $rec->transaction_id = $bill->id;
            $rec->created_by = auth()->check() ? auth()->user()->id : $bill->created_by;
        }
        $rec->contact_id = $bill->contact_id;
        $rec->amount = $desired;
        $rec->payment_id = $payment->id;
        $rec->save();

        if (is_array($map)) {
            $this->replaceSources($bill, $map);
        }
    }

    protected function createUnusedPayment($bill, $amount)
    {
        $prefix = in_array($bill->type, ['purchase', 'purchase_return', 'expense']) ? 'purchase_payment' : 'sell_payment';
        $ref_count = $this->transactionUtil->setAndGetReferenceCount($prefix, $bill->business_id);
        $ref_no = $this->transactionUtil->generateReferenceNumber($prefix, $ref_count, $bill->business_id);

        $payment = TransactionPayment::create([
            'transaction_id' => $bill->id,
            'business_id' => $bill->business_id,
            'amount' => $amount,
            'method' => 'advance',
            'is_return' => 0,
            'paid_on' => \Carbon::now()->toDateTimeString(),
            'created_by' => auth()->check() ? auth()->user()->id : $bill->created_by,
            'payment_for' => $bill->contact_id,
            'payment_ref_no' => $ref_no,
            'note' => __('linkpayment::lang.unused_payment_note'),
        ]);
        // core listener deducts the amount from the party's advance balance
        event(new TransactionPaymentAdded($payment, ['transaction_type' => $bill->type, 'amount' => $amount]));

        return $payment;
    }

    // ------------------------------------------------------------------
    // Classification
    // ------------------------------------------------------------------

    /**
     * +1 = the party owes the business (receivable), -1 = the business owes the party (payable).
     */
    public function direction($type, $contact_type = null, $sub_type = null)
    {
        switch ($type) {
            case 'sell':
            case 'purchase_return':
                return 1;
            case 'purchase':
            case 'sell_return':
            case 'expense':
                return -1;
            case 'journal_entry':
            case 'party_transfer':
                return $sub_type == 'paid' ? 1 : -1;
            case 'opening_balance':
                // a "both" party's opening balance carries its own direction
                if ($contact_type == 'both' && in_array($sub_type, ['receivable', 'payable'])) {
                    return $sub_type == 'payable' ? -1 : 1;
                }

                return $contact_type == 'supplier' ? -1 : 1;
        }

        return 0;
    }

    public function typeLabel($type, $contact_type = null, $sub_type = null)
    {
        if ($type == 'opening_balance') {
            return $this->direction($type, $contact_type, $sub_type) > 0
                ? __('linkpayment::lang.type_opening_receivable')
                : __('linkpayment::lang.type_opening_payable');
        }

        if (in_array($type, ['journal_entry', 'party_transfer'])) {
            return __('linkpayment::lang.type_'.$type.'_'.($sub_type == 'paid' ? 'paid' : 'received'));
        }

        return __('linkpayment::lang.type_'.$type);
    }

    public function refNo($t)
    {
        if (in_array($t->type, ['sell', 'sell_return']) && ! empty($t->invoice_no)) {
            return $t->invoice_no;
        }

        return $t->ref_no ?: ('#'.$t->id);
    }

    public function isLinkableBill($t)
    {
        if ($t->type == 'purchase' || $t->type == 'expense' || in_array($t->type, self::RETURN_TYPES)) {
            return true;
        }

        return $t->type == 'sell' && $t->status == 'final';
    }

    protected function isEligibleTarget($bill, $t, $contact_type)
    {
        if ((int) $t->business_id !== (int) $bill->business_id
            || (int) $t->contact_id !== (int) $bill->contact_id
            || (int) $t->id === (int) $bill->id) {
            return false;
        }
        if (! in_array($t->type, self::LINKABLE[$bill->type] ?? [])) {
            return false;
        }
        if ($t->type == 'sell' && $t->status != 'final') {
            return false;
        }

        return $this->direction($t->type, $contact_type, $t->sub_type) === -1 * $this->direction($bill->type, $contact_type);
    }

    // ------------------------------------------------------------------
    // Amounts
    // ------------------------------------------------------------------

    public function totalPaid($transaction_id)
    {
        return (float) ($this->transactionUtil->getTotalPaid($transaction_id) ?? 0);
    }

    public function available($t)
    {
        return round((float) $t->final_total - $this->totalPaid($t->id), 4);
    }

    /** Ids of every payment row that carries a link on this transaction. */
    public function linkPaymentIds($transaction_id)
    {
        $ids = [];
        $links = TransactionLink::where('source_transaction_id', $transaction_id)
            ->orWhere('target_transaction_id', $transaction_id)
            ->get();
        foreach ($links as $l) {
            $ids[] = (int) $l->source_transaction_id === (int) $transaction_id ? $l->source_payment_id : $l->target_payment_id;
        }
        $u = $this->unusedUse($transaction_id);
        if (! empty($u) && ! empty($u->payment_id)) {
            $ids[] = $u->payment_id;
        }

        return array_values(array_filter($ids));
    }

    // ------------------------------------------------------------------
    // Data for the dialog / history
    // ------------------------------------------------------------------

    /**
     * Rows for the Link Payment dialog.
     *
     * Returns the opposite-side open transactions of the party with an
     * available amount, plus rows already linked from this bill (with this
     * bill's link added back to their available amount). Already linked rows
     * first, then oldest first.
     *
     * On a return page $parent_id adds the parent invoice's own links as
     * context rows (already linked by the parent, display only).
     */
    public function linkableRows($business_id, $bill_type, $contact_id, $bill = null, array $extra_linked = [], $parent_id = null)
    {
        $contact = Contact::where('business_id', $business_id)->find($contact_id);
        if (empty($contact) || ! isset(self::LINKABLE[$bill_type])) {
            return ['contact' => null, 'rows' => []];
        }

        $existing = collect();
        if (! empty($bill)) {
            $existing = TransactionLink::where('source_transaction_id', $bill->id)->get()->keyBy('target_transaction_id');
        }

        $query = Transaction::where('business_id', $business_id)
            ->where('contact_id', $contact->id)
            ->whereIn('type', self::LINKABLE[$bill_type])
            ->where(function ($q) {
                $q->where('type', '!=', 'sell')->orWhere('status', 'final');
            })
            ->select(
                'id', 'type', 'sub_type', 'status', 'invoice_no', 'ref_no', 'transaction_date', 'final_total',
                DB::raw('(SELECT COALESCE(SUM(IF(tp.is_return = 1, -1 * tp.amount, tp.amount)), 0) FROM transaction_payments AS tp WHERE tp.transaction_id = transactions.id) AS total_paid')
            );
        if (! empty($bill)) {
            $query->where('id', '!=', $bill->id);
        }

        $bill_direction = $this->direction($bill_type, $contact->type);
        $rows = [];
        foreach ($query->get() as $t) {
            if ($this->direction($t->type, $contact->type, $t->sub_type) !== -1 * $bill_direction) {
                continue;
            }
            $linked = $existing->has($t->id) ? (float) $existing[$t->id]->amount : (float) ($extra_linked[$t->id] ?? 0);
            $available = round((float) $t->final_total - (float) $t->total_paid + $linked, 4);
            if ($available <= self::EPS && $linked <= 0) {
                continue;
            }
            $rows[] = [
                'id' => $t->id,
                'date' => $t->transaction_date,
                'date_display' => $this->transactionUtil->format_date($t->transaction_date),
                'type' => $t->type,
                'type_label' => $this->typeLabel($t->type, $contact->type, $t->sub_type),
                'ref_no' => $this->refNo($t),
                'total' => round((float) $t->final_total, 4),
                'available' => max(0, $available),
                'linked' => $linked,
            ];
        }

        // Return pages: the parent invoice's own links are shown as context rows
        // (already linked by the parent). Display only - the return never re-links them.
        // Turned off: those rows could never be linked to the return (same side), so they only showed as locked rows.
        // Every row in a return's dialog is now the return's own and can be changed.
        if (false && ! empty($parent_id) && in_array($bill_type, self::RETURN_TYPES)) {
            $parent = Transaction::where('business_id', $business_id)
                ->where('type', $bill_type == 'sell_return' ? 'sell' : 'purchase')
                ->where('contact_id', $contact->id)
                ->find($parent_id);
            $plinks = empty($parent) ? collect() : TransactionLink::where('source_transaction_id', $parent->id)->get();
            foreach ($plinks as $pl) {
                $tid = (int) $pl->target_transaction_id;
                if (! empty($bill) && (int) $bill->id === $tid) {
                    continue;
                }
                $dup = false;
                foreach ($rows as $r) {
                    if ((int) $r['id'] === $tid) {
                        $dup = true;
                        break;
                    }
                }
                if ($dup) {
                    continue;
                }
                $t = Transaction::where('business_id', $business_id)->find($tid);
                if (empty($t)) {
                    continue;
                }
                $linked = (float) $pl->amount;
                $available = round((float) $t->final_total - $this->totalPaid($t->id) + $linked, 4);
                $rows[] = [
                    'id' => $t->id,
                    'date' => $t->transaction_date,
                    'date_display' => $this->transactionUtil->format_date($t->transaction_date),
                    'type' => $t->type,
                    'type_label' => $this->typeLabel($t->type, $contact->type, $t->sub_type),
                    'ref_no' => $this->refNo($t),
                    'total' => round((float) $t->final_total, 4),
                    'available' => max(0, $available),
                    'linked' => $linked,
                    'context' => true,
                ];
            }
        }

        // Links made from other bills to this bill are shown as its own (ticked, editable) rows on every
        // bill page, so a purchase shows the sale linked to it and the sale shows the purchase.
        if (! empty($bill)) {
            $incoming_links = TransactionLink::where('target_transaction_id', $bill->id)->get();
            foreach ($incoming_links as $il) {
                $sid = (int) $il->source_transaction_id;
                $linked = (float) $il->amount;
                if ($linked <= 0) {
                    continue;
                }
                $found = false;
                foreach ($rows as $k => $r) {
                    if ((int) $r['id'] === $sid) {
                        $rows[$k]['linked'] = round((float) $r['linked'] + $linked, 4);
                        $rows[$k]['available'] = round((float) $r['available'] + $linked, 4);
                        $found = true;
                        break;
                    }
                }
                if ($found) {
                    continue;
                }
                $t = Transaction::where('business_id', $business_id)->find($sid);
                if (empty($t)) {
                    continue;
                }
                $available = round((float) $t->final_total - $this->totalPaid($t->id) + $linked, 4);
                $rows[] = [
                    'id' => $t->id,
                    'date' => $t->transaction_date,
                    'date_display' => $this->transactionUtil->format_date($t->transaction_date),
                    'type' => $t->type,
                    'type_label' => $this->typeLabel($t->type, $contact->type, $t->sub_type),
                    'ref_no' => $this->refNo($t),
                    'total' => round((float) $t->final_total, 4),
                    'available' => max($linked, $available),
                    'linked' => $linked,
                ];
            }
        }

        usort($rows, function ($a, $b) {
            $la = $a['linked'] > 0 ? 0 : 1;
            $lb = $b['linked'] > 0 ? 0 : 1;
            if ($la !== $lb) {
                return $la - $lb;
            }
            $d = strcmp((string) $a['date'], (string) $b['date']);

            return $d !== 0 ? $d : $a['id'] - $b['id'];
        });

        // the party's unused amounts, one row per Payment In / Out, always first
        // (a Credit Note takes from Payment Out, a Debit Note from Payment In)
        if (static::unusedReady()) {
            $bill_id = ! empty($bill) ? $bill->id : null;
            $unused_rows = array_values($this->unusedSources($business_id, $contact->id, $bill_type, $bill_id, true));
            // an older save that has no payment recorded: one lump row for what it used
            if (! empty($bill) && ($u = $this->unusedUse($bill->id)) && ! empty($u->payment_id)
                && TransactionPayment::where('id', $u->payment_id)->exists()) {
                $lump = round((float) $u->amount - (float) TransactionUnusedSource::where('transaction_id', $bill->id)->sum('amount'), 4);
                if ($lump > self::EPS) {
                    array_unshift($unused_rows, $this->unusedRow($lump, $lump));
                }
            }
            $rows = array_merge($unused_rows, $rows);
        }

        return ['contact' => $contact, 'rows' => $rows];
    }

    /**
     * Saved link info for a bill, used by the injected UI and history.
     */
    /** parent (party) payment id => amount this bill got through child payments of that Payment In / Out. */
    public function partyChildSums($transaction_id)
    {
        $out = [];
        foreach ($this->partyChildren($transaction_id) as $c) {
            $out[(int) $c->parent_id] = round(($out[(int) $c->parent_id] ?? 0) + (float) $c->amount, 4);
        }

        return $out;
    }

    /** Child payments of this bill that come from a party Payment In / Out (not from the bill's own form). */
    public function partyChildren($transaction_id)
    {
        $kids = TransactionPayment::where('transaction_id', $transaction_id)
            ->whereNotNull('parent_id')
            ->where('is_return', 0)
            ->get();
        if ($kids->isEmpty()) {
            return collect();
        }
        $parents = TransactionPayment::whereIn('id', $kids->pluck('parent_id')->unique()->all())
            ->whereNull('transaction_id')->whereNull('parent_id')->pluck('id')->flip();

        return $kids->filter(function ($c) use ($parents) {
            return isset($parents[$c->parent_id]);
        })->values();
    }

    public function billContext($bill)
    {
        $contact_type = optional($bill->contact)->type;
        $links = TransactionLink::where('source_transaction_id', $bill->id)
            ->orWhere('target_transaction_id', $bill->id)
            ->get();

        $other_ids = $links->map(function ($l) use ($bill) {
            return $l->otherTransactionId($bill->id);
        })->unique()->values()->all();
        $others = Transaction::whereIn('id', $other_ids)->get()->keyBy('id');

        $outgoing = [];
        $incoming = [];
        foreach ($links as $l) {
            $o = $others[$l->otherTransactionId($bill->id)] ?? null;
            if (empty($o)) {
                continue;
            }
            $row = [
                'id' => $o->id,
                'date' => $o->transaction_date,
                'date_display' => $this->transactionUtil->format_date($o->transaction_date),
                'type' => $o->type,
                'type_label' => $this->typeLabel($o->type, $contact_type, $o->sub_type),
                'ref_no' => $this->refNo($o),
                'amount' => (float) $l->amount,
            ];
            if ((int) $l->source_transaction_id === (int) $bill->id) {
                $outgoing[] = $row;
            } else {
                $incoming[] = $row;
            }
        }

        $u = $this->unusedUse($bill->id);
        if (! empty($u) && $u->amount > 0) {
            $covered = 0;
            $src = static::unusedReady() ? TransactionUnusedSource::where('transaction_id', $bill->id)->get() : collect();
            if ($src->isNotEmpty()) {
                $pays = TransactionPayment::whereIn('id', $src->pluck('source_payment_id')->all())->get()->keyBy('id');
                foreach ($src as $sr) {
                    $pp = $pays[$sr->source_payment_id] ?? null;
                    $outgoing[] = [
                        'id' => 'p'.$sr->source_payment_id,
                        'date' => $pp ? $pp->paid_on : '',
                        'date_display' => $pp ? $this->transactionUtil->format_date($pp->paid_on) : '',
                        'type' => 'unused_balance',
                        'type_label' => $this->unusedLabel($bill->type),
                        'ref_no' => $pp ? ($pp->payment_ref_no ?: ('#'.$pp->id)) : '-',
                        'amount' => (float) $sr->amount,
                    ];
                    $covered += (float) $sr->amount;
                }
            }
            $lump = round((float) $u->amount - $covered, 4);
            if ($lump > self::EPS) {
                $outgoing[] = array_merge($this->unusedRow($lump, $lump), ['amount' => $lump]);
            }
        }

        // payments the party made through Payment In / Out and applied to this bill (child payments)
        $party_children = $this->partyChildren($bill->id);
        $party_child_ids = $party_children->pluck('id')->map(function ($v) { return (int) $v; })->all();
        if ($party_children->isNotEmpty()) {
            $parents = TransactionPayment::whereIn('id', $party_children->pluck('parent_id')->unique()->all())->get()->keyBy('id');
            foreach ($party_children->groupBy('parent_id') as $pid => $kids) {
                $amt = round((float) $kids->sum('amount'), 4);
                $idx = null;
                foreach ($outgoing as $i => $o) {
                    if ((string) $o['id'] === 'p'.$pid) {
                        $idx = $i;
                    }
                }
                if (! is_null($idx)) {
                    $outgoing[$idx]['amount'] = round($outgoing[$idx]['amount'] + $amt, 4);

                    continue;
                }
                $pp = $parents[$pid] ?? null;
                $outgoing[] = [
                    'id' => 'p'.$pid,
                    'date' => $pp ? $pp->paid_on : '',
                    'date_display' => $pp ? $this->transactionUtil->format_date($pp->paid_on) : '',
                    'type' => 'unused_balance',
                    'type_label' => $this->unusedLabel($bill->type),
                    'ref_no' => $pp ? ($pp->payment_ref_no ?: ('#'.$pp->id)) : '-',
                    'amount' => $amt,
                ];
            }
        }

        $link_payment_ids = $this->linkPaymentIds($bill->id);
        $non_link_paid = (float) TransactionPayment::where('transaction_id', $bill->id)
            ->whereNotIn('id', array_merge($link_payment_ids, $party_child_ids) ?: [0])
            ->sum(DB::raw('IF(is_return = 1, -1 * amount, amount)'));

        return [
            'outgoing' => $outgoing,
            'incoming' => $incoming,
            'incoming_total' => array_sum(array_column($incoming, 'amount')),
            'link_payment_ids' => $link_payment_ids,
            'party_child_ids' => $party_child_ids,
            'non_link_paid' => round($non_link_paid, 4),
        ];
    }

    // ------------------------------------------------------------------
    // Saving
    // ------------------------------------------------------------------

    /**
     * Called (inside the save's DB transaction) after a purchase or sale is
     * saved from a form that carries the widget.
     */
    /**
     * Purchase edit page: the "Add payment" box (lp_cash[...]) adds one normal purchase payment.
     */
    public function addPurchaseCashPayment($bill)
    {
        if (! static::isInstalled() || ! static::requestHasForm() || empty($bill) || empty($bill->id) || ! in_array($bill->type, ['purchase', 'sell_return', 'purchase_return', 'expense'])) {
            return;
        }
        // the same request can save a return twice (payment status update): add the payment once
        if (isset(static::$cash_added[$bill->id])) {
            return;
        }
        $p = request()->input('lp_cash');
        if (! is_array($p) || $bill->status == 'draft') {
            return;
        }
        $amount = round((float) $this->transactionUtil->num_uf($p['amount'] ?? 0), 4);
        if (! empty($p['total'])) {
            // Edit pages: the box holds everything paid on the bill itself (not through links), so only the
            // difference is added, or taken off the latest payments when the amount was lowered.
            static::$cash_added[$bill->id] = true;
            $own = $this->ownPayments($bill);
            $have = round((float) $own->sum('amount'), 4);
            $delta = round($amount - $have, 4);
            if (abs($delta) <= self::EPS) {
                return;
            }
            if ($delta < 0) {
                $cut = -$delta;
                foreach ($own->sortByDesc('id') as $op) {
                    if ($cut <= self::EPS) {
                        break;
                    }
                    $take = round(min($cut, (float) $op->amount), 4);
                    $op->amount = round((float) $op->amount - $take, 4);
                    if ($op->amount <= self::EPS) {
                        $op->delete();
                        event(new TransactionPaymentDeleted($op));
                    } else {
                        $op->save();
                        event(new \App\Events\TransactionPaymentUpdated($op, $bill->type));
                    }
                    $cut = round($cut - $take, 4);
                }
                $this->transactionUtil->updatePaymentStatus($bill->id, $bill->final_total);

                return;
            }
            $amount = $delta;
            unset(static::$cash_added[$bill->id]);
        }
        if ($amount <= 0) {
            return;
        }
        $types = $this->transactionUtil->payment_types($bill->location_id, false, $bill->business_id);
        $method = isset($types[$p['method'] ?? '']) ? $p['method'] : 'cash';
        $paid_on = ! empty($p['paid_on']) ? $this->transactionUtil->uf_date($p['paid_on'], true) : \Carbon::now()->toDateTimeString();

        static::$cash_added[$bill->id] = true;
        $prefix = $bill->type == 'sell_return' ? 'sell_payment' : 'purchase_payment';
        $ref_count = $this->transactionUtil->setAndGetReferenceCount($prefix, $bill->business_id);
        $payment_ref_no = $this->transactionUtil->generateReferenceNumber($prefix, $ref_count, $bill->business_id);
        $data = [
            'amount' => $amount,
            'method' => $method,
            'business_id' => $bill->business_id,
            'is_return' => 0,
            'note' => $p['note'] ?? null,
            'paid_on' => $paid_on,
            'created_by' => auth()->user()->id,
            'payment_for' => $bill->contact_id,
            'payment_ref_no' => $payment_ref_no,
            'account_id' => null,
        ];
        $payment = new TransactionPayment($data);
        $bill->payment_lines()->save($payment);
        $data['transaction_type'] = $bill->type;
        event(new TransactionPaymentAdded($payment, $data));
        $this->transactionUtil->updatePaymentStatus($bill->id, $bill->final_total);
    }

    /** Payments entered on the bill itself: not made by a link, a Payment In / Out or an unused amount. */
    public function ownPayments($bill)
    {
        $skip = array_merge($this->linkPaymentIds($bill->id), $this->partyChildren($bill->id)->pluck('id')->map(function ($v) {
            return (int) $v;
        })->all());

        return TransactionPayment::where('transaction_id', $bill->id)
            ->where('is_return', 0)
            ->whereNotIn('id', $skip ?: [0])
            ->get();
    }

    public function handleBillSave($bill)
    {
        if (! static::isInstalled() || ! static::requestHasForm() || empty($bill) || empty($bill->id)) {
            return;
        }

        $form = request()->input('link_payment', []);
        if (! empty($form['transaction_id']) && (int) $form['transaction_id'] !== (int) $bill->id) {
            return;
        }

        $is_return = in_array($bill->type, self::RETURN_TYPES);
        $new_links = null;
        $unused = null;
        if (! empty($form['submitted'])) {
            $new_links = [];
            $unused = [];
            $lump = 0;
            foreach ((array) ($form['links'] ?? []) as $l) {
                $amount = round((float) ($l['amount'] ?? 0), 4);
                $tid = (string) ($l['target_id'] ?? '');
                if ($tid === 'unused' || preg_match('/^p(\d+)$/', $tid, $m)) {
                    if ($amount > 0) {
                        if ($tid === 'unused') {
                            $lump += $amount;
                        } else {
                            $unused[(int) $m[1]] = ($unused[(int) $m[1]] ?? 0) + $amount;
                        }
                    }

                    continue;
                }
                $target_id = (int) $tid;
                if ($target_id > 0 && $amount > 0) {
                    $new_links[$target_id] = ($new_links[$target_id] ?? 0) + $amount;
                }
            }
            if ($lump > 0) {
                // an older "unused balance" row: take it from the oldest unused payments
                foreach ($this->allocateUnused($bill, $lump, $unused) as $pid => $amt) {
                    $unused[$pid] = ($unused[$pid] ?? 0) + $amt;
                }
            }
        }

        if (is_array($unused)) {
            $unused = $this->applyPartyChildren($bill, $unused);
        }

        $this->saveLinks($bill, $new_links, $unused);
        $this->assertPaymentLimits($bill);
    }

    /**
     * A sale / purchase can never be paid more than its total, and no payment can be negative.
     * (Change return is not allowed to hide an overpayment: payments are counted as entered.)
     */
    protected function assertPaymentLimits($bill)
    {
        if (empty($bill) || ! in_array($bill->type, ['sell', 'purchase'])) {
            return;
        }
        $b = Transaction::where('id', $bill->id)->first();
        if (empty($b) || ($b->type == 'sell' && $b->status != 'final')) {
            return;
        }
        if (TransactionPayment::where('transaction_id', $b->id)->where('amount', '<', 0)->exists()) {
            throw new \App\Exceptions\PurchaseSellMismatch(__('linkpayment::lang.err_negative_payment'));
        }
        $paid = (float) TransactionPayment::where('transaction_id', $b->id)->where('is_return', 0)->sum('amount');
        if ($paid > (float) $b->final_total + self::EPS) {
            throw new \App\Exceptions\PurchaseSellMismatch(__('linkpayment::lang.err_overpaid'));
        }
    }

    /**
     * Amounts the bill already got through child payments of a party Payment In / Out are not taken a second time:
     * they are taken off the chosen amounts; if the user lowered or unticked one, that child payment is reduced.
     */
    protected function applyPartyChildren($bill, array $unused)
    {
        foreach ($this->partyChildSums($bill->id) as $pid => $have) {
            $want = round((float) ($unused[$pid] ?? 0), 4);
            if ($want >= $have - self::EPS) {
                $left = round($want - $have, 4);
                if ($left > self::EPS) { $unused[$pid] = $left; } else { unset($unused[$pid]); }

                continue;
            }
            unset($unused[$pid]);
            $cut = round($have - $want, 4);
            $kids = $this->partyChildren($bill->id)->where('parent_id', $pid)->sortByDesc('id');
            foreach ($kids as $c) {
                if ($cut <= self::EPS) {
                    break;
                }
                $take = min($cut, (float) $c->amount);
                $c->amount = round((float) $c->amount - $take, 4);
                if ($c->amount <= self::EPS) {
                    $c->delete();
                    event(new TransactionPaymentDeleted($c));
                } else {
                    $c->save();
                }
                $cut = round($cut - $take, 4);
            }
            $this->transactionUtil->updatePaymentStatus($bill->id, $bill->final_total);
        }

        return $unused;
    }

    /**
     * Replace the bill's own links (when $new_links is an array of
     * target_id => amount), re-create any paired payment row that is missing,
     * validate, and recompute payment status on every affected transaction.
     */
    public function saveLinks($bill_model, $new_links = null, $unused = null)
    {
        $bill = Transaction::where('id', $bill_model->id)->lockForUpdate()->first();
        if (empty($bill)) {
            return;
        }

        $affected = [$bill->id];

        if (! $this->isLinkableBill($bill)) {
            // e.g. a sale saved as draft / quotation: it cannot hold payments.
            $affected = array_merge($affected, $this->removeAllLinks($bill));
            $this->syncUnused($bill, 0);
            $this->recalc($affected, $bill_model);

            return;
        }

        $contact_type = Contact::where('id', $bill->contact_id)->value('type');
        $existing = TransactionLink::where('source_transaction_id', $bill->id)->lockForUpdate()->get()->keyBy('target_transaction_id');

        // Links made to this bill from other bills are edited from this bill too
        $incoming = collect();
        if (is_array($new_links)) {
            $incoming = TransactionLink::where('target_transaction_id', $bill->id)->lockForUpdate()->get()->keyBy('source_transaction_id');
        }

        if (is_array($new_links)) {
            $ids = array_unique(array_merge(array_keys($new_links), $existing->keys()->all(), $incoming->keys()->all()));
            $targets = Transaction::whereIn('id', $ids ?: [0])->lockForUpdate()->get()->keyBy('id');

            // 1. validate the new links against what each target has available
            $sum = 0;
            foreach ($new_links as $target_id => $amount) {
                $t = $targets[$target_id] ?? null;
                if (empty($t) || ! $this->isEligibleTarget($bill, $t, $contact_type)) {
                    throw new \Exception(__('linkpayment::lang.err_not_linkable'));
                }
                $old = $existing->has($target_id) ? (float) $existing[$target_id]->amount : 0;
                $old += $incoming->has($target_id) ? (float) $incoming[$target_id]->amount : 0;
                $available = $this->available($t) + $old;
                if ($amount > $available + self::EPS) {
                    throw new \Exception(__('linkpayment::lang.err_exceeds_available', ['ref' => $this->refNo($t)]));
                }
                $sum += $amount;
            }

            // 2. give back what the old links used
            foreach ($existing as $link) {
                $affected[] = (int) $link->target_transaction_id;
                $this->deleteLink($link);
            }
            foreach ($incoming as $link) {
                $affected[] = (int) $link->source_transaction_id;
                $this->deleteLink($link);
            }

            // 3. write the new links
            foreach ($new_links as $target_id => $amount) {
                $this->createLink($bill, $targets[$target_id], $amount);
                $affected[] = (int) $target_id;
            }
        }

        // 4. make sure every link touching this bill still has both payment rows
        //    (editing a sale rewrites its payment lines)
        $affected = array_merge($affected, $this->resync($bill));

        // 4b. the part paid from the party's unused balance
        $this->syncUnused($bill, $unused);

        // 5. bill-level checks
        $links = TransactionLink::where('source_transaction_id', $bill->id)
            ->orWhere('target_transaction_id', $bill->id)
            ->get();
        if ($links->isNotEmpty() || ! empty($this->unusedUse($bill->id))) {
            foreach ($links as $l) {
                if ((int) $l->contact_id !== (int) $bill->contact_id) {
                    throw new \Exception(__('linkpayment::lang.err_party_locked'));
                }
            }
            if ($this->totalPaid($bill->id) > (float) $bill->final_total + self::EPS) {
                throw new \Exception(__('linkpayment::lang.err_paid_more_than_total'));
            }
        }

        $this->recalc($affected, $bill_model);
    }

    protected function createLink($bill, $target, $amount)
    {
        $link = TransactionLink::create([
            'business_id' => $bill->business_id,
            'contact_id' => $bill->contact_id,
            'source_transaction_id' => $bill->id,
            'target_transaction_id' => $target->id,
            'amount' => $amount,
            'created_by' => auth()->check() ? auth()->user()->id : $bill->created_by,
        ]);

        $link->source_payment_id = $this->createPayment($bill, $amount, $target)->id;
        $link->target_payment_id = $this->createPayment($target, $amount, $bill)->id;
        $link->save();

        return $link;
    }

    protected function createPayment($on, $amount, $other)
    {
        $prefix = 'purchase_payment';
        if (in_array($on->type, ['sell', 'sell_return'])) {
            $prefix = 'sell_payment';
        }
        $ref_count = $this->transactionUtil->setAndGetReferenceCount($prefix, $on->business_id);
        $ref_no = $this->transactionUtil->generateReferenceNumber($prefix, $ref_count, $on->business_id);

        $contact_type = Contact::where('id', $on->contact_id)->value('type');

        return TransactionPayment::create([
            'transaction_id' => $on->id,
            'business_id' => $on->business_id,
            'amount' => $amount,
            'method' => config('linkpayment.payment_method', 'other'),
            'is_return' => 0,
            'paid_on' => \Carbon::now()->toDateTimeString(),
            'created_by' => auth()->check() ? auth()->user()->id : $on->created_by,
            'payment_for' => $on->contact_id,
            'payment_ref_no' => $ref_no,
            'note' => __('linkpayment::lang.payment_note', [
                'type' => $this->typeLabel($other->type, $contact_type, $other->sub_type),
                'ref' => $this->refNo($other),
            ]),
        ]);
    }

    /** Delete a link and both of its payment rows (no core events fired). */
    protected function deleteLink($link)
    {
        $ids = array_filter([$link->source_payment_id, $link->target_payment_id]);
        if (! empty($ids)) {
            // model deletes (not a bulk query) so history/audit listeners see them
            TransactionPayment::whereIn('id', $ids)->get()->each(function ($p) {
                $p->delete();
            });
        }
        $link->delete();
    }

    /**
     * Re-create missing paired payment rows and fix amounts. Returns the ids
     * of the transactions on the other side.
     */
    public function resync($bill)
    {
        $affected = [];
        $links = TransactionLink::where('source_transaction_id', $bill->id)
            ->orWhere('target_transaction_id', $bill->id)
            ->get();

        foreach ($links as $link) {
            $source = Transaction::find($link->source_transaction_id);
            $target = Transaction::find($link->target_transaction_id);
            if (empty($source) || empty($target)) {
                $this->deleteLink($link);

                continue;
            }
            foreach (['source' => [$source, $target], 'target' => [$target, $source]] as $side => $pair) {
                $col = $side.'_payment_id';
                $payment = empty($link->$col) ? null : TransactionPayment::find($link->$col);
                if (empty($payment) || (int) $payment->transaction_id !== (int) $pair[0]->id) {
                    $link->$col = $this->createPayment($pair[0], $link->amount, $pair[1])->id;
                } elseif (abs((float) $payment->amount - (float) $link->amount) > 0.0001) {
                    $payment->amount = $link->amount;
                    $payment->save();
                }
            }
            if ($link->isDirty()) {
                $link->save();
            }
            $affected[] = $link->otherTransactionId($bill->id);
        }

        return $affected;
    }

    /** Remove every link touching a transaction. Returns the other side's ids. */
    public function removeAllLinks($transaction)
    {
        $affected = [];
        $links = TransactionLink::where('source_transaction_id', $transaction->id)
            ->orWhere('target_transaction_id', $transaction->id)
            ->get();
        foreach ($links as $link) {
            $affected[] = $link->otherTransactionId($transaction->id);
            $this->deleteLink($link);
        }

        return $affected;
    }

    protected function recalc($ids, $bill_model = null)
    {
        foreach (array_unique(array_filter($ids)) as $id) {
            if (Transaction::where('id', $id)->exists()) {
                $status = $this->transactionUtil->updatePaymentStatus($id);
                if (! empty($bill_model) && (int) $bill_model->id === (int) $id) {
                    $bill_model->payment_status = $status;
                }
            }
        }
    }

    // ------------------------------------------------------------------
    // Payment In / Payment Out
    // ------------------------------------------------------------------

    /**
     * Per direction: 'in' = party pays the business (receivables),
     * 'out' = business pays the party (payables).
     */
    const PARTY_PAYMENT = [
        // rows are the ones a bill of the opposite side would link to
        'in' => ['bill_type' => 'purchase', 'direction' => 1, 'txn_type' => 'sell', 'prefix' => 'sell_payment', 'is_advance' => 1],
        // expenses are left out: the contact ledger does not show expense payments
        'out' => ['bill_type' => 'sell', 'direction' => -1, 'txn_type' => 'purchase', 'prefix' => 'purchase_payment', 'is_advance' => 0],
    ];

    /**
     * Open transactions of a party for Payment In ('in': final sales, purchase
     * returns, receivable opening balance) or Payment Out ('out': purchases,
     * sell returns, payable opening balance), with what is still outstanding.
     */
    public function partyPaymentRows($business_id, $contact_id, $dir = 'in', array $own = [], $payment_id = null)
    {
        $cfg = self::PARTY_PAYMENT[$dir];
        $data = $this->linkableRows($business_id, $cfg['bill_type'], $contact_id, null, $own);
        $data['rows'] = array_values(array_filter($data['rows'], function ($r) use ($cfg) {
            // the unused-balance row is only for bills, never for Payment In / Out
            return $r['type'] !== 'unused_balance' && ! in_array($r['type'], $cfg['exclude'] ?? []) && $r['available'] > self::EPS;
        }));
        // the other side's unused Payment Out / In of the same party can be linked too
        $data['rows'] = array_merge($data['rows'], $this->partyOffsetRows($business_id, $contact_id, $dir, $payment_id));

        return $data;
    }

    /**
     * transaction_id => amount a party payment (parent) has applied to invoices: its own child payments, plus
     * what sales / purchases took from its unused amount (a bill that has both is shown by its child payment).
     */
    public function partyPaymentOwn($parent_id)
    {
        $own = TransactionPayment::where('parent_id', $parent_id)
            ->whereNotNull('transaction_id')
            ->selectRaw('transaction_id, SUM(amount) AS amt')
            ->groupBy('transaction_id')
            ->pluck('amt', 'transaction_id')
            ->map(function ($v) {
                return round((float) $v, 4);
            })
            ->all();
        foreach ($this->partySourced($parent_id) as $tid => $amt) {
            if (! isset($own[$tid])) {
                $own[$tid] = $amt;
            }
        }

        return $own;
    }


    /* ---------- Payment In <-> Payment Out links (offsets) ---------- */

    protected static $offsets_ready = false;

    /** Table of Payment In <-> Payment Out links of the same party (made on first use). */
    public static function offsetsReady($create = false)
    {
        if (static::$offsets_ready) {
            return true;
        }
        try {
            if (! Schema::hasTable('lp_payment_offsets')) {
                if (! $create) {
                    return false;
                }
                Schema::create('lp_payment_offsets', function ($table) {
                    $table->bigIncrements('id');
                    $table->unsignedInteger('business_id')->index();
                    $table->unsignedInteger('contact_id')->index();
                    $table->unsignedInteger('in_payment_id')->index();
                    $table->unsignedInteger('out_payment_id')->index();
                    $table->decimal('amount', 22, 4);
                    $table->unsignedInteger('created_by')->nullable();
                    $table->timestamps();
                });
            }
            static::$offsets_ready = true;
        } catch (\Exception $e) {
            Log::warning('LinkPayment offsets table: '.$e->getMessage());

            return false;
        }

        return true;
    }

    /** payment id => total linked to Payment In / Out of the other side. */
    public function offsetSums(array $ids)
    {
        $out = [];
        if (empty($ids) || ! static::offsetsReady()) {
            return $out;
        }
        foreach (DB::table('lp_payment_offsets')->whereIn('in_payment_id', $ids)->orWhereIn('out_payment_id', $ids)->get() as $o) {
            foreach (['in_payment_id', 'out_payment_id'] as $col) {
                if (in_array((int) $o->$col, $ids)) {
                    $out[(int) $o->$col] = round(($out[(int) $o->$col] ?? 0) + (float) $o->amount, 4);
                }
            }
        }

        return $out;
    }

    /** Other payment id => amount linked with $payment_id. */
    public function offsetsOf($payment_id)
    {
        $out = [];
        if (empty($payment_id) || ! static::offsetsReady()) {
            return $out;
        }
        foreach (DB::table('lp_payment_offsets')->where('in_payment_id', $payment_id)->orWhere('out_payment_id', $payment_id)->get() as $o) {
            $other = (int) $o->in_payment_id === (int) $payment_id ? (int) $o->out_payment_id : (int) $o->in_payment_id;
            $out[$other] = round(($out[$other] ?? 0) + (float) $o->amount, 4);
        }

        return $out;
    }

    /** What is still free on a party payment: amount - applied to bills - taken by bills - linked to other payments. */
    public function partyPaymentFree($p)
    {
        $children = (float) TransactionPayment::where('parent_id', $p->id)->sum('amount');
        $sourced = array_sum($this->partySourced($p->id));
        $offs = array_sum($this->offsetsOf($p->id));

        return round((float) $p->amount - $children - $sourced - $offs, 4);
    }

    /** The other side's party payments (unused Payment Out for a Payment In, and the reverse) as dialog rows. */
    public function partyOffsetRows($business_id, $contact_id, $dir, $payment_id = null)
    {
        $q = TransactionPayment::where('business_id', $business_id)
            ->where('payment_for', $contact_id)
            ->whereNull('transaction_id')->whereNull('parent_id')->where('is_return', 0)
            ->where('payment_type', $dir == 'in' ? 'debit' : 'credit');
        if ($dir == 'out') {
            $q->where('is_advance', 1);
        }
        $others = $q->orderBy('paid_on')->orderBy('id')->get();
        if ($others->isEmpty()) {
            return [];
        }
        $ids = $others->pluck('id')->map(function ($v) {
            return (int) $v;
        })->all();
        $children = TransactionPayment::whereIn('parent_id', $ids)->groupBy('parent_id')
            ->selectRaw('parent_id, SUM(amount) AS a')->pluck('a', 'parent_id');
        $used = static::unusedReady()
            ? TransactionUnusedSource::whereIn('source_payment_id', $ids)->groupBy('source_payment_id')->selectRaw('source_payment_id, SUM(amount) AS a')->pluck('a', 'source_payment_id')
            : collect();
        $offs = $this->offsetSums($ids);
        $mine_all = $this->offsetsOf($payment_id);

        $rows = [];
        foreach ($others as $p) {
            $mine = round((float) ($mine_all[$p->id] ?? 0), 4);
            $free = round((float) $p->amount - (float) ($children[$p->id] ?? 0) - (float) ($used[$p->id] ?? 0) - (float) ($offs[$p->id] ?? 0), 4);
            $available = round(max($free, 0) + $mine, 4);
            if ($available <= self::EPS && $mine <= 0) {
                continue;
            }
            $rows[] = [
                'id' => 'pp'.$p->id,
                'offset_payment_id' => (int) $p->id,
                'date' => $p->paid_on,
                'date_display' => $this->transactionUtil->format_date($p->paid_on),
                'type' => 'party_payment',
                'type_label' => __($dir == 'in' ? 'linkpayment::lang.payment_out_label' : 'linkpayment::lang.payment_in_label'),
                'ref_no' => $p->payment_ref_no ?: ('#'.$p->id),
                'total' => round((float) $p->amount, 4),
                'available' => $available,
                'linked' => $mine,
            ];
        }

        return $rows;
    }

    /** Remove every link of a party payment and give both sides their unused amount (advance balance) back. */
    public function removeOffsets($payment)
    {
        if (empty($payment) || ! static::offsetsReady()) {
            return;
        }
        $rows = DB::table('lp_payment_offsets')->where('in_payment_id', $payment->id)->orWhere('out_payment_id', $payment->id)->get();
        $total = round($rows->sum('amount'), 4);
        if ($total > 0) {
            $c = Contact::where('id', $payment->payment_for)->lockForUpdate()->first();
            if (! empty($c)) {
                $this->transactionUtil->updateContactBalance($c, 2 * $total);
            }
        }
        DB::table('lp_payment_offsets')->whereIn('id', $rows->pluck('id')->all() ?: [0])->delete();
    }

    /**
     * Link a saved Payment In / Out with the other side's payments of the same party: other payment id => amount.
     * Both payments' unused amounts go down, and so does the party's advance balance (by both). Run after the old
     * links were removed (removeOffsets), inside the DB transaction.
     */
    public function saveOffsets($business_id, $contact, $parent, $dir, array $offsets)
    {
        $clean = [];
        foreach ($offsets as $pid => $amt) {
            $amt = round((float) $amt, 4);
            if ((int) $pid > 0 && $amt > 0) {
                $clean[(int) $pid] = $amt;
            }
        }
        if (empty($clean)) {
            return;
        }
        static::offsetsReady(true);
        $parent = TransactionPayment::where('id', $parent->id)->lockForUpdate()->first();
        $q = TransactionPayment::where('business_id', $business_id)
            ->where('payment_for', $contact->id)
            ->whereNull('transaction_id')->whereNull('parent_id')->where('is_return', 0)
            ->where('payment_type', $dir == 'in' ? 'debit' : 'credit')
            ->whereIn('id', array_keys($clean));
        if ($dir == 'out') {
            $q->where('is_advance', 1);
        }
        $others = $q->lockForUpdate()->get()->keyBy('id');

        $user_id = optional(auth()->user())->id;
        $now = \Carbon::now();
        foreach ($clean as $pid => $amt) {
            $o = $others[$pid] ?? null;
            if (empty($o)) {
                throw new \Exception(__('linkpayment::lang.pi_err_invalid'));
            }
            if ($amt > $this->partyPaymentFree($o) + self::EPS) {
                throw new \Exception(__('linkpayment::lang.pi_err_exceeds', ['ref' => $o->payment_ref_no ?: '#'.$o->id]));
            }
            DB::table('lp_payment_offsets')->insert([
                'business_id' => $business_id,
                'contact_id' => $contact->id,
                'in_payment_id' => $dir == 'in' ? $parent->id : $pid,
                'out_payment_id' => $dir == 'in' ? $pid : $parent->id,
                'amount' => $amt,
                'created_by' => $user_id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        if ($this->partyPaymentFree($parent) < -self::EPS) {
            throw new \Exception(__('linkpayment::lang.pi_err_alloc_exceeds'));
        }
        $total = round(array_sum($clean), 4);
        $c = Contact::where('id', $contact->id)->lockForUpdate()->first() ?: $contact;
        $this->transactionUtil->updateContactBalance($c, 2 * $total, 'deduct');
    }

    /** transaction_id => amount bills took from this payment's unused amount. */
    public function partySourced($parent_id)
    {
        if (! static::unusedReady()) {
            return [];
        }

        return TransactionUnusedSource::where('source_payment_id', $parent_id)
            ->get()
            ->mapWithKeys(function ($r) {
                return [(int) $r->transaction_id => round((float) $r->amount, 4)];
            })
            ->all();
    }

    /**
     * What a row of the party ledger relates to: for a payment, the invoices it was applied to (or the payment
     * it belongs to / the unused payments it was paid from); for a sale / purchase, its payments and links.
     * Returns title, summary (label => value) and sections (title, head, rows) with ready-to-show text.
     */
    public function ledgerRelated($business_id, $payment_id = null, $transaction_id = null)
    {
        $tu = $this->transactionUtil;
        $m = function ($v) use ($tu) {
            return $tu->num_f((float) $v, true);
        };
        $d = function ($v) use ($tu) {
            return $v ? $tu->format_date($v) : '';
        };
        $pref = function ($p) {
            return $p->payment_ref_no ?: ('#'.$p->id);
        };
        $paid_of = function ($tid) {
            return (float) TransactionPayment::where('transaction_id', $tid)->sum(DB::raw('IF(is_return = 1, -1 * amount, amount)'));
        };
        $inv_head = [__('linkpayment::lang.pl_hist_invoice'), __('linkpayment::lang.pl_hist_type'), __('linkpayment::lang.pl_hist_date'),
            __('linkpayment::lang.pl_hist_total'), __('linkpayment::lang.lr_paid'), __('linkpayment::lang.lr_due')];
        $bill_row = function ($t) use ($m, $d, $paid_of) {
            $ct = optional(Contact::find($t->contact_id))->type;
            $paid = $paid_of($t->id);

            return [$this->refNo($t), $this->typeLabel($t->type, $ct, $t->sub_type), $d($t->transaction_date),
                $m($t->final_total), $m($paid), $m((float) $t->final_total - $paid)];
        };

        $out = ['title' => '', 'summary' => [], 'sections' => []];

        if (! empty($payment_id)) {
            $p = TransactionPayment::where('business_id', $business_id)->find($payment_id);
            if (empty($p)) {
                return null;
            }
            $out['title'] = __('linkpayment::lang.lr_payment').' '.$pref($p);
            $parent = $p;
            if (! empty($p->parent_id)) {
                $parent = TransactionPayment::find($p->parent_id) ?: $p;
            }
            $is_party = empty($parent->transaction_id) && empty($parent->parent_id);

            if ($is_party) {
                // a party payment (Payment In / Out): the invoices it was applied to
                $snap = $this->partyPaymentSnapshot($parent);
                $out['summary'] = [
                    __('linkpayment::lang.pl_hist_date') => $d($parent->paid_on),
                    __('linkpayment::lang.pl_col_amount') => $m($snap['amount']),
                    __('linkpayment::lang.pl_col_allocated') => $m($snap['allocated']),
                    __('linkpayment::lang.pl_col_unused') => $m($snap['unused']),
                ];
                if ((int) $parent->id !== (int) $p->id) {
                    $out['summary'] = [__('linkpayment::lang.lr_part_of') => $pref($parent)] + $out['summary'];
                }
                $rows = [];
                foreach ($this->partyPaymentInvoices($parent) as $r) {
                    $rows[] = [$r['ref'], $r['type'], $r['date'] !== '' ? $d($r['date']) : '', $m($r['total']), $m($r['amount']),
                        __('linkpayment::lang.'.($r['via'] == 'unused' ? 'pl_hist_via_unused' : 'pl_hist_via_payment'))];
                }
                $out['sections'][] = [
                    'title' => __('linkpayment::lang.pl_hist_current'),
                    'head' => [__('linkpayment::lang.pl_hist_invoice'), __('linkpayment::lang.pl_hist_type'), __('linkpayment::lang.pl_hist_date'),
                        __('linkpayment::lang.pl_hist_total'), __('linkpayment::lang.pl_hist_amount'), __('linkpayment::lang.pl_hist_via')],
                    'rows' => $rows,
                    'empty' => __('linkpayment::lang.pl_hist_no_invoices'),
                ];

                return $out;
            }

            // a payment made on an invoice
            $t = Transaction::where('business_id', $business_id)->find($p->transaction_id);
            $out['summary'] = [
                __('linkpayment::lang.pl_hist_date') => $d($p->paid_on),
                __('linkpayment::lang.pl_col_amount') => $m($p->amount),
            ];
            $use = static::unusedReady() ? TransactionUnusedUse::where('payment_id', $p->id)->first() : null;
            if (! empty($use)) {
                $src = TransactionUnusedSource::where('transaction_id', $use->transaction_id)->get();
                $pays = TransactionPayment::whereIn('id', $src->pluck('source_payment_id')->all() ?: [0])->get()->keyBy('id');
                $rows = [];
                foreach ($src as $sr) {
                    $pp = $pays[$sr->source_payment_id] ?? null;
                    $rows[] = [$pp ? $pref($pp) : '#'.$sr->source_payment_id, $pp ? $d($pp->paid_on) : '', $pp ? $m($pp->amount) : '', $m($sr->amount)];
                }
                $out['sections'][] = [
                    'title' => __('linkpayment::lang.lr_paid_from'),
                    'head' => [__('linkpayment::lang.lr_payment'), __('linkpayment::lang.pl_hist_date'), __('linkpayment::lang.pl_col_amount'), __('linkpayment::lang.lr_used_here')],
                    'rows' => $rows,
                    'empty' => __('linkpayment::lang.pl_hist_no_invoices'),
                ];
            } elseif ((int) $parent->id !== (int) $p->id) {
                $out['summary'] = [__('linkpayment::lang.lr_part_of') => $pref($parent)] + $out['summary'];
            }
            $out['sections'][] = [
                'title' => __('linkpayment::lang.lr_invoice'),
                'head' => $inv_head,
                'rows' => $t ? [$bill_row($t)] : [],
                'empty' => '-',
            ];

            return $out;
        }

        $t = Transaction::where('business_id', $business_id)->find($transaction_id);
        if (empty($t)) {
            return null;
        }
        $out['title'] = $this->typeLabel($t->type, optional(Contact::find($t->contact_id))->type, $t->sub_type).' '.$this->refNo($t);
        $paid = $paid_of($t->id);
        $out['summary'] = [
            __('linkpayment::lang.pl_hist_date') => $d($t->transaction_date),
            __('linkpayment::lang.pl_hist_total') => $m($t->final_total),
            __('linkpayment::lang.lr_paid') => $m($paid),
            __('linkpayment::lang.lr_due') => $m((float) $t->final_total - $paid),
        ];

        // Journal Entry / Party to Party: the party's opening balance, what was received / paid and what is still
        // receivable / payable, for this entry and (Party to Party) for both of its parties
        if (in_array($t->type, ['journal_entry', 'party_transfer'])) {
            $halves = collect([$t]);
            if ($t->type == 'party_transfer') {
                $pair = ! empty($t->transfer_parent_id)
                    ? Transaction::where('business_id', $business_id)->where('type', 'party_transfer')->find($t->transfer_parent_id)
                    : Transaction::where('business_id', $business_id)->where('type', 'party_transfer')->where('transfer_parent_id', $t->id)->first();
                if (! empty($pair)) {
                    $halves = $t->sub_type == 'paid' ? collect([$t, $pair]) : collect([$pair, $t]);
                }
            }
            $ob_of = function ($contact_id) use ($business_id, $m) {
                $ob = Transaction::where('business_id', $business_id)->where('type', 'opening_balance')->where('contact_id', $contact_id)->first();
                if (empty($ob)) {
                    return $m(0);
                }
                $c = Contact::find($contact_id);
                $dir = $this->direction('opening_balance', optional($c)->type, $ob->sub_type) > 0
                    ? __('linkpayment::lang.lr_receivable') : __('linkpayment::lang.lr_payable');

                return $m($ob->final_total).' ('.$dir.')';
            };
            $rows = [];
            $sum_recv = 0;
            $sum_payable = 0;
            foreach ($halves as $h) {
                $hp = $paid_of($h->id);
                $left = (float) $h->final_total - $hp;
                $receivable = $h->sub_type == 'paid'; // [Paid]: the party owes us; [Received]: we owe the party
                $rows[] = [optional(Contact::find($h->contact_id))->name, $this->typeLabel($h->type, null, $h->sub_type), $ob_of($h->contact_id),
                    $m($h->final_total),
                    $receivable ? $m($hp) : '-', $receivable ? '-' : $m($hp),
                    $receivable ? $m($left).' ('.__('linkpayment::lang.lr_receivable').')' : $m($left).' ('.__('linkpayment::lang.lr_payable').')'];
                if ($receivable) {
                    $sum_recv += $hp;
                } else {
                    $sum_payable += $left;
                }
            }
            $receivable = $t->sub_type == 'paid';
            $out['summary'] = [
                __('linkpayment::lang.pl_hist_date') => $d($t->transaction_date),
                __('linkpayment::lang.lr_opening_balance') => $ob_of($t->contact_id),
                __('sale.amount') => $m($t->final_total),
                __('linkpayment::lang.lr_total_received') => $m($receivable ? $paid : 0),
                __('linkpayment::lang.lr_total_paid') => $m($receivable ? 0 : $paid),
                __('linkpayment::lang.lr_total_payable') => $m($receivable ? 0 : (float) $t->final_total - $paid),
                __('linkpayment::lang.lr_total_receivable') => $m($receivable ? (float) $t->final_total - $paid : 0),
            ];
            $out['sections'][] = [
                'title' => __('linkpayment::lang.lr_entry_parties'),
                'head' => [__('contact.contact'), __('linkpayment::lang.pl_hist_type'), __('linkpayment::lang.lr_opening_balance'),
                    __('sale.amount'), __('linkpayment::lang.lr_total_received'), __('linkpayment::lang.lr_total_paid'),
                    __('linkpayment::lang.lr_balance')],
                'rows' => $rows,
            ];
        }

        // its payments, and what each one came from
        $use = static::unusedReady() ? TransactionUnusedUse::where('transaction_id', $t->id)->first() : null;
        $src = ! empty($use) ? TransactionUnusedSource::where('transaction_id', $t->id)->get() : collect();
        $src_refs = [];
        if ($src->isNotEmpty()) {
            $pays = TransactionPayment::whereIn('id', $src->pluck('source_payment_id')->all())->get()->keyBy('id');
            foreach ($src as $sr) {
                $src_refs[] = (isset($pays[$sr->source_payment_id]) ? $pref($pays[$sr->source_payment_id]) : '#'.$sr->source_payment_id).' ('.$m($sr->amount).')';
            }
        }
        // Opening balance: receivable or payable, how much was received / paid against it and what is left
        if ($t->type == 'opening_balance') {
            $ct = optional(Contact::find($t->contact_id))->type;
            $is_recv = $this->direction('opening_balance', $ct, $t->sub_type) > 0;
            $left = (float) $t->final_total - $paid;
            $out['summary'] = [
                __('linkpayment::lang.pl_hist_date') => $d($t->transaction_date),
                __('linkpayment::lang.lr_opening_balance').' ('.__($is_recv ? 'linkpayment::lang.lr_receivable' : 'linkpayment::lang.lr_payable').')' => $m($t->final_total),
                __($is_recv ? 'linkpayment::lang.lr_total_received' : 'linkpayment::lang.lr_total_paid') => $m($paid),
                __($is_recv ? 'linkpayment::lang.lr_total_receivable' : 'linkpayment::lang.lr_total_payable') => $m($left),
            ];
        }

        $all_pays = TransactionPayment::where('transaction_id', $t->id)->orderBy('paid_on')->orderBy('id')->get();
        $pay_src = $this->paymentSources($all_pays);
        $rows = [];
        foreach ($all_pays as $p) {
            $via = '';
            if (! empty($pay_src[$p->id]) && empty($p->parent_id) && ! (! empty($use) && (int) $use->payment_id === (int) $p->id)) {
                // a link with another bill: that bill
                $via = __('linkpayment::lang.lr_linked_with').' '.$pay_src[$p->id]['label'].' '.$pay_src[$p->id]['ref'];
            } elseif (! empty($p->parent_id)) {
                $par = TransactionPayment::find($p->parent_id);
                $via = $par ? __('linkpayment::lang.lr_part_of').' '.$pref($par) : '';
            } elseif (! empty($use) && (int) $use->payment_id === (int) $p->id) {
                $via = __('linkpayment::lang.lr_paid_from').': '.implode(', ', $src_refs);
            }
            $rows[] = [$d($p->paid_on), $pref($p), (string) $p->method, ($p->is_return ? '-' : '').$m($p->amount), $via];
        }
        $out['sections'][] = [
            'title' => __('linkpayment::lang.lr_payments'),
            'head' => [__('linkpayment::lang.pl_hist_date'), __('linkpayment::lang.lr_payment'), __('linkpayment::lang.pl_col_method'), __('linkpayment::lang.pl_col_amount'), __('linkpayment::lang.lr_source')],
            'rows' => $rows,
            'empty' => __('linkpayment::lang.lr_no_payments'),
        ];

        // bills linked to this one
        if ($this->isLinkableBill($t) || TransactionLink::where('source_transaction_id', $t->id)->orWhere('target_transaction_id', $t->id)->exists()) {
            $ctx = $this->billContext($t);
            $rows = [];
            foreach (array_merge($ctx['outgoing'], $ctx['incoming']) as $r) {
                if (($r['type'] ?? '') === 'unused_balance') {
                    continue;
                }
                $rows[] = [$r['ref_no'], $r['type_label'], $r['date_display'], $m($r['amount'])];
            }
            if (! empty($rows)) {
                $out['sections'][] = [
                    'title' => __('linkpayment::lang.lr_linked'),
                    'head' => [__('linkpayment::lang.pl_hist_invoice'), __('linkpayment::lang.pl_hist_type'), __('linkpayment::lang.pl_hist_date'), __('linkpayment::lang.pl_hist_amount')],
                    'rows' => $rows,
                    'empty' => '-',
                ];
            }
        }

        return $out;
    }

    /**
     * Receive one payment from ('in') or make one payment to ('out') a party
     * and apply it to the chosen invoices.
     *
     * Same shape as core "Pay due" (TransactionUtil::payContact / payAtOnce):
     * one parent payment for the party (payment_for = contact, no
     * transaction) and one child payment per invoice (parent_id), so ledger,
     * account book and payment status behave exactly like core. Must run
     * inside a DB transaction.
     *
     * @param  array  $inputs  payment fields (method, paid_on, note, account_id, card_*, cheque_number, ...)
     * @param  array  $allocations  transaction_id => amount
     * @param  float|null  $entered_amount  Total amount received (in) / paid (out). Anything not allocated to an
     *                                      invoice is the unused amount: it stays on the party payment and is
     *                                      added to the party's advance balance, as core payContact does.
     *                                      null = old behaviour, the payment is the sum of the allocations.
     */
    public function savePartyPayment($business_id, $contact, array $inputs, array $allocations, $dir = 'in', $entered_amount = null)
    {
        $cfg = self::PARTY_PAYMENT[$dir];
        $r = $this->resolvePartyAllocations($business_id, $contact, $allocations, $dir, $entered_amount);

        $user_id = auth()->user()->id;

        // Parent payment: the party-level payment record
        $ref_count = $this->transactionUtil->setAndGetReferenceCount($cfg['prefix'], $business_id);
        $parent_data = array_merge($inputs, [
            'amount' => $r['parent_amount'],
            'business_id' => $business_id,
            'payment_for' => $contact->id,
            'created_by' => $user_id,
            // 'out' is not flagged advance: for a "both" party the ledger would show it as debit and credit
            'is_advance' => $cfg['is_advance'],
            'payment_type' => \App\AccountTransaction::getAccountTransactionType($cfg['txn_type']),
            'payment_ref_no' => $this->transactionUtil->generateReferenceNumber($cfg['prefix'], $ref_count, $business_id),
        ]);
        if (empty($parent_data['account_id'])) {
            unset($parent_data['account_id']);
        }
        $parent = TransactionPayment::create($parent_data);

        event(new \App\Events\TransactionPaymentAdded($parent, array_merge($parent_data, [
            'transaction_type' => $cfg['txn_type'],
            'account_id' => $inputs['account_id'] ?? null,
        ])));

        $this->createPartyChildren($business_id, $contact, $parent, $r['clean'], $r['targets']);
        $this->logPartyPayment($parent, 'party_payment_added');

        // Unused amount: same as core payContact, add the excess to the party's advance balance
        // (the parent keeps is_advance as configured: 1 for in, 0 for out so the ledger shows one debit row)
        if ($r['unused'] > 0) {
            $locked = Contact::where('id', $contact->id)->lockForUpdate()->first();
            $this->transactionUtil->updateContactBalance($locked ?: $contact, $r['unused']);
        }

        return $parent;
    }

    /**
     * Edit a saved Payment In / Out: change its fields, amount and the invoices it is applied to.
     * The old applications are removed first (so those invoices have their dues back), then the new ones
     * are validated and written exactly as a new payment would be. The unused part moves the party's
     * advance balance by the difference only. Must run inside a DB transaction.
     */
    public function updatePartyPayment($business_id, $contact, $parent, array $inputs, array $allocations, $dir = 'in', $entered_amount = null, $manage_sources = false)
    {
        $cfg = self::PARTY_PAYMENT[$dir];

        $parent = TransactionPayment::where('id', $parent->id)->lockForUpdate()->first();
        if (empty($parent) || ! empty($parent->transaction_id) || ! empty($parent->parent_id)
            || (int) $parent->payment_for !== (int) $contact->id) {
            throw new \Exception(__('linkpayment::lang.pl_err_invalid_payment'));
        }

        $before_snapshot = $this->partyPaymentSnapshot($parent);
        $old_children = TransactionPayment::where('parent_id', $parent->id)->get();

        // Bills that took part of this payment's unused amount are shown with it. Their rows come back in
        // $allocations; with $manage_sources a bill left out is unlinked, otherwise it is kept as it is.
        $old_sourced = $this->partySourced($parent->id);
        $child_tids = $old_children->pluck('transaction_id')->filter()->map(function ($v) {
            return (int) $v;
        })->all();
        $sourced = [];
        foreach ($old_sourced as $tid => $old_amt) {
            if (in_array($tid, $child_tids)) {
                continue;
            }
            if (array_key_exists($tid, $allocations)) {
                $sourced[$tid] = round((float) $allocations[$tid], 4);
                unset($allocations[$tid]);
            } else {
                $sourced[$tid] = $manage_sources ? 0 : $old_amt;
            }
        }
        $taken_new = round(array_sum($sourced), 4);
        if ($taken_new > 0 && $entered_amount === null) {
            $entered_amount = round(array_sum(array_map('floatval', $allocations)) + $taken_new, 4);
        }
        $old_tids = $old_children->pluck('transaction_id')->filter()->unique()->values()->all();
        $prev_unused = round(max((float) $parent->amount - (float) $old_children->sum('amount'), 0), 4);
        if ($prev_unused <= self::EPS) {
            $prev_unused = 0;
        }

        if (! empty($old_tids)) {
            Transaction::whereIn('id', $old_tids)->lockForUpdate()->get();
        }
        foreach ($old_children as $c) {
            $c->delete();
        }

        $r = $this->resolvePartyAllocations($business_id, $contact, $allocations, $dir, $entered_amount);

        // what bills take from this payment cannot be more than it has left unused
        if ($taken_new > $r['unused'] + self::EPS) {
            throw new \Exception(__('linkpayment::lang.pl_err_unused_spent'));
        }

        // advance balance: only the change of the unused part
        $net = round($r['unused'] - $prev_unused, 4);
        if (abs($net) > 0.00005) {
            $locked = Contact::where('id', $contact->id)->lockForUpdate()->first() ?: $contact;
            if ($net < 0 && (float) $locked->balance + $net < -self::EPS) {
                throw new \Exception(__('linkpayment::lang.pl_err_unused_spent'));
            }
            $this->transactionUtil->updateContactBalance($locked, abs($net), $net > 0 ? 'add' : 'deduct');
        }

        $keys = ['card_number', 'card_holder_name', 'card_transaction_number', 'card_type', 'card_month', 'card_year',
            'card_security', 'cheque_number', 'bank_account_number', 'transaction_no', 'account_id'];
        $update = array_merge(array_fill_keys($keys, null), $inputs, ['amount' => $r['parent_amount']]);
        if (empty($update['account_id'])) {
            $update['account_id'] = null;
        }
        $parent->update($update);
        $parent = $parent->fresh();
        event(new \App\Events\TransactionPaymentUpdated($parent, $cfg['txn_type']));

        $this->createPartyChildren($business_id, $contact, $parent, $r['clean'], $r['targets']);
        $this->logPartyPayment($parent, 'party_payment_edited', $before_snapshot);

        // bills that took from this payment: lower amounts first, so the payment always has room
        $ordered = [];
        $changes = [];
        foreach ($sourced as $tid => $new_amt) {
            if (abs($new_amt - ($old_sourced[$tid] ?? 0)) > 0.00005) {
                $changes[$tid] = $new_amt;
                $ordered[$tid] = $new_amt - ($old_sourced[$tid] ?? 0);
            }
        }
        asort($ordered);
        foreach (array_keys($ordered) as $tid) {
            $bill = Transaction::where('id', $tid)->lockForUpdate()->first();
            if (empty($bill)) {
                continue;
            }
            $map = TransactionUnusedSource::where('transaction_id', $tid)->pluck('amount', 'source_payment_id')->all();
            if ($changes[$tid] > 0) {
                $map[$parent->id] = $changes[$tid];
            } else {
                unset($map[$parent->id]);
            }
            $this->syncUnused($bill, $map);
            if ($this->totalPaid($bill->id) > (float) $bill->final_total + self::EPS) {
                throw new \Exception(__('linkpayment::lang.pi_err_exceeds', ['ref' => $this->refNo($bill)]));
            }
            $this->transactionUtil->updatePaymentStatus($bill->id, $bill->final_total);
        }

        // invoices that lost their application
        foreach (array_diff($old_tids, array_keys($r['clean'])) as $tid) {
            $t = Transaction::find($tid);
            if (! empty($t)) {
                $this->transactionUtil->updatePaymentStatus($t->id, $t->final_total);
            }
        }

        return $parent;
    }

    /** What a Payment In / Out looks like right now, kept in its history. */
    public function partyPaymentSnapshot($parent)
    {
        $alloc = $this->partyPaymentInvoices($parent);
        $allocated = array_sum(array_column($alloc, 'amount'));

        return [
            'amount' => round((float) $parent->amount, 4),
            'allocated' => round($allocated, 4),
            'unused' => round(max((float) $parent->amount - $allocated, 0), 4),
            'method' => (string) $parent->method,
            'paid_on' => (string) $parent->paid_on,
            'note' => (string) $parent->note,
            'allocations' => $alloc,
        ];
    }

    /**
     * The invoices a Payment In / Out is applied to, with details: its own child payments plus what bills took
     * from its unused amount.
     *
     * @return array of [id, ref, type, date, total, amount, via] ('via' = payment | unused)
     */
    public function partyPaymentInvoices($parent)
    {
        $amounts = [];
        $via = [];
        foreach (TransactionPayment::where('parent_id', $parent->id)->whereNotNull('transaction_id')->get() as $c) {
            $amounts[(int) $c->transaction_id] = ($amounts[(int) $c->transaction_id] ?? 0) + (float) $c->amount;
            $via[(int) $c->transaction_id] = 'payment';
        }
        foreach ($this->partySourced($parent->id) as $tid => $amt) {
            $amounts[$tid] = ($amounts[$tid] ?? 0) + $amt;
            $via[$tid] = isset($via[$tid]) ? 'payment' : 'unused';
        }
        ksort($amounts);
        $txns = Transaction::whereIn('id', array_keys($amounts) ?: [0])->get()->keyBy('id');

        $rows = [];
        foreach ($amounts as $tid => $amt) {
            $t = $txns[$tid] ?? null;
            $rows[] = [
                'id' => $tid,
                'ref' => $t ? $this->refNo($t) : '#'.$tid,
                'type' => $t ? $this->typeLabel($t->type, null, $t->sub_type) : '',
                'date' => $t ? (string) $t->transaction_date : '',
                'total' => $t ? round((float) $t->final_total, 4) : 0,
                'amount' => round($amt, 4),
                'via' => $via[$tid],
            ];
        }

        return $rows;
    }

    /** Record who added / edited a Payment In / Out. A logging problem never blocks the payment. */
    protected function logPartyPayment($parent, $action, $before = null)
    {
        try {
            $props = ['snapshot' => $this->partyPaymentSnapshot($parent)];
            if (! empty($before)) {
                $props['before'] = $before;
            }
            $this->transactionUtil->activityLog($parent, $action, null, $props, false, $parent->business_id);
        } catch (\Throwable $e) {
            Log::error('LinkPayment history: '.$e->getMessage());
        }
    }

    /**
     * Validate the invoices a party payment is applied to and work out the amounts.
     *
     * @return array clean (tid => amount), targets (locked transactions), total, unused, parent_amount
     */
    protected function resolvePartyAllocations($business_id, $contact, array $allocations, $dir, $entered_amount)
    {
        $cfg = self::PARTY_PAYMENT[$dir];

        $clean = [];
        foreach ($allocations as $tid => $amount) {
            $tid = (int) $tid;
            $amount = round((float) $amount, 4);
            if ($tid > 0 && $amount > 0) {
                $clean[$tid] = $amount;
            }
        }
        $entered_amount = $entered_amount === null ? null : round((float) $entered_amount, 4);
        if ($entered_amount !== null && $entered_amount <= 0) {
            throw new \Exception(__('linkpayment::lang.pi_err_amount'));
        }
        // no invoice selected is fine when an amount is entered: the whole amount is unused
        if (empty($clean) && $entered_amount === null) {
            throw new \Exception(__('linkpayment::lang.pi_err_no_rows'));
        }

        // Lock the invoices so two submits cannot pay the same due twice.
        $targets = Transaction::where('business_id', $business_id)
            ->where('contact_id', $contact->id)
            ->whereIn('id', array_keys($clean))
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $total = 0;
        foreach ($clean as $tid => $amount) {
            $t = $targets[$tid] ?? null;
            if (empty($t) || ! in_array($t->type, self::LINKABLE[$cfg['bill_type']])
                || in_array($t->type, $cfg['exclude'] ?? [])
                || ($t->type == 'sell' && $t->status != 'final')
                || $this->direction($t->type, $contact->type, $t->sub_type) !== $cfg['direction']) {
                throw new \Exception(__('linkpayment::lang.pi_err_invalid'));
            }
            if ($amount > $this->available($t) + self::EPS) {
                throw new \Exception(__('linkpayment::lang.pi_err_exceeds', ['ref' => $this->refNo($t)]));
            }
            $total += $amount;
        }
        $total = round($total, 4);

        // Amount received vs amount applied to invoices
        $unused = 0;
        $parent_amount = $total;
        if ($entered_amount !== null) {
            if ($total > $entered_amount + self::EPS) {
                throw new \Exception(__('linkpayment::lang.pi_err_alloc_exceeds'));
            }
            $unused = round(max($entered_amount - $total, 0), 4);
            if ($unused <= self::EPS) {
                $unused = 0;
            }
            $parent_amount = $unused > 0 ? $entered_amount : $total;
        }

        return compact('clean', 'targets', 'total', 'unused', 'parent_amount');
    }

    /** One child payment per invoice (parent_id = the party payment). */
    protected function createPartyChildren($business_id, $contact, $parent, array $clean, $targets)
    {
        $user_id = auth()->user()->id;
        $moduleUtil = new \App\Utils\ModuleUtil();
        foreach ($clean as $tid => $amount) {
            $t = $targets[$tid];
            $before = $t->replicate();

            $prefix = in_array($t->type, ['sell', 'sell_return']) ? 'sell_payment' : 'purchase_payment';
            $ref_count = $this->transactionUtil->setAndGetReferenceCount($prefix, $business_id);

            TransactionPayment::create([
                'transaction_id' => $t->id,
                'business_id' => $business_id,
                'amount' => $amount,
                'method' => $parent->method,
                'transaction_no' => $parent->transaction_no,
                'card_transaction_number' => $parent->card_transaction_number,
                'card_number' => $parent->card_number,
                'card_type' => $parent->card_type,
                'card_holder_name' => $parent->card_holder_name,
                'card_month' => $parent->card_month,
                'card_year' => $parent->card_year,
                'card_security' => $parent->card_security,
                'cheque_number' => $parent->cheque_number,
                'bank_account_number' => $parent->bank_account_number,
                'paid_on' => $parent->paid_on,
                'created_by' => $user_id,
                'payment_for' => $contact->id,
                'parent_id' => $parent->id,
                'payment_ref_no' => $this->transactionUtil->generateReferenceNumber($prefix, $ref_count, $business_id),
            ]);

            $this->transactionUtil->updatePaymentStatus($t->id, $t->final_total);
            $t->refresh();

            if ($t->type == 'sell') {
                $moduleUtil->getModuleData('after_sale_saved', ['transaction' => $t, 'input' => []]);
            }
            $this->transactionUtil->activityLog($t, 'payment_edited', $before);
        }
    }

    // ------------------------------------------------------------------
    // Reacting to core changes
    // ------------------------------------------------------------------

    /** Page of a transaction that holds its Link Payment dialog; ?lp_open=1 opens the dialog straight away. */
    protected function billEditUrl($t)
    {
        switch ($t->type) {
            case 'sell':
                return url('sells/'.$t->id.'/edit').'?lp_open=1';
            case 'purchase':
                return url('purchases/'.$t->id.'/edit').'?lp_open=1';
            case 'sell_return':
                return $t->return_parent_id ? url('sell-return/add/'.$t->return_parent_id).'?lp_open=1' : null;
            case 'purchase_return':
                return $t->return_parent_id ? url('purchase-return/add/'.$t->return_parent_id).'?lp_open=1' : null;
        }

        return null;
    }

    /**
     * Where each payment row of a bill came from, for the View Payments window: payment id =>
     * ['label' => 'Payment Out' / 'Payment In' / the linked bill's type, 'ref' => that payment's / bill's ref no].
     * A payment made through a Payment In / Out shows the Payment In / Out's own ref no (not the child row's).
     */
    public function paymentSources($payments)
    {
        $out = [];
        if (! static::isInstalled()) {
            return $out;
        }
        $payments = collect($payments);
        $ids = $payments->pluck('id')->map(function ($v) {
            return (int) $v;
        })->all();
        if (empty($ids)) {
            return $out;
        }
        $dirLabel = function ($p) {
            return __($p->payment_type == 'debit' ? 'linkpayment::lang.payment_out_label' : 'linkpayment::lang.payment_in_label');
        };

        // made through a Payment In / Out (child of the party payment)
        $parent_ids = $payments->pluck('parent_id')->filter()->unique()->all();
        $parents = empty($parent_ids) ? collect() : TransactionPayment::whereIn('id', $parent_ids)
            ->whereNull('transaction_id')->get()->keyBy('id');
        foreach ($payments as $p) {
            $par = ! empty($p->parent_id) ? ($parents[$p->parent_id] ?? null) : null;
            if (! empty($par)) {
                $out[(int) $p->id] = ['label' => $dirLabel($par), 'ref' => $par->payment_ref_no ?: '#'.$par->id];
            }
        }

        // link between two bills: the other bill
        foreach (TransactionLink::whereIn('source_payment_id', $ids)->orWhereIn('target_payment_id', $ids)->get() as $l) {
            foreach ([[$l->source_payment_id, $l->target_transaction_id], [$l->target_payment_id, $l->source_transaction_id]] as $pair) {
                if (in_array((int) $pair[0], $ids, true) && ! isset($out[(int) $pair[0]])) {
                    $other = Transaction::find($pair[1]);
                    if (! empty($other)) {
                        $ctype = Contact::where('id', $other->contact_id)->value('type');
                        $out[(int) $pair[0]] = ['label' => $this->typeLabel($other->type, $ctype, $other->sub_type), 'ref' => $this->refNo($other)];
                    }
                }
            }
        }

        // taken from unused Payment In / Out amounts
        if (static::unusedReady()) {
            foreach (TransactionUnusedUse::whereIn('payment_id', $ids)->get() as $u) {
                if (isset($out[(int) $u->payment_id])) {
                    continue;
                }
                $srcs = TransactionUnusedSource::where('transaction_id', $u->transaction_id)->pluck('source_payment_id')->all();
                $pps = TransactionPayment::whereIn('id', $srcs ?: [0])->orderBy('id')->get();
                if ($pps->isNotEmpty()) {
                    $out[(int) $u->payment_id] = [
                        'label' => $pps->map($dirLabel)->unique()->implode(' / '),
                        'ref' => $pps->map(function ($pp) {
                            return $pp->payment_ref_no ?: '#'.$pp->id;
                        })->implode(', '),
                    ];
                }
            }
        }

        return $out;
    }

    /**
     * For the party ledger: which of the payment rows are linked to a transaction and where their link is
     * edited. payment_id => ['linked' => bool, 'edit' => ['kind' => 'party'|'bill', 'url' => string] | null].
     *   party  = a Payment In / Out of the party: its edit window opens on the link view (modal).
     *   bill   = a payment row that a link left on a sale / purchase / return: the page that holds the link
     *            opens (new tab) with the Link Payment dialog already open.
     * Payments without a link that cannot be edited are not listed.
     */
    public function ledgerPaymentLinks(array $payment_ids, $contact = null)
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $payment_ids))));
        if (empty($ids) || ! static::isInstalled()) {
            return [];
        }
        $out = [];

        // links between two transactions (paired payment rows): edited from the transaction that created them
        $links = TransactionLink::whereIn('source_payment_id', $ids)->orWhereIn('target_payment_id', $ids)->get();
        foreach ($links as $l) {
            $src = Transaction::find($l->source_transaction_id);
            $url = $src ? $this->billEditUrl($src) : null;
            foreach ([$l->source_payment_id, $l->target_payment_id] as $pid) {
                if (in_array((int) $pid, $ids, true)) {
                    $out[(int) $pid] = ['linked' => true, 'edit' => $url ? ['kind' => 'bill', 'url' => $url] : null];
                }
            }
        }

        // a sale / purchase paid from the party's unused amount: the payment row on that bill
        if (static::unusedReady()) {
            foreach (TransactionUnusedUse::whereIn('payment_id', $ids)->get() as $u) {
                $bill = Transaction::find($u->transaction_id);
                $url = $bill ? $this->billEditUrl($bill) : null;
                $out[(int) $u->payment_id] = ['linked' => true, 'edit' => $url ? ['kind' => 'bill', 'url' => $url] : null];
            }
        }

        // the party's own Payment In / Out: linked when it is applied to invoices (or bills took from its unused amount)
        $parents = TransactionPayment::whereIn('id', $ids)
            ->whereNull('transaction_id')->whereNull('parent_id')->where('is_return', 0)->get();
        if ($parents->isNotEmpty()) {
            $pids = $parents->pluck('id')->all();
            $has_child = TransactionPayment::whereIn('parent_id', $pids)->whereNotNull('transaction_id')
                ->pluck('parent_id')->unique()->flip();
            $has_src = static::unusedReady()
                ? TransactionUnusedSource::whereIn('source_payment_id', $pids)->pluck('source_payment_id')->unique()->flip()
                : collect();
            $has_off = $this->offsetSums(array_map('intval', $pids));
            $ctype = optional($contact)->type;
            $user = auth()->user();
            foreach ($parents as $p) {
                $dir = $p->payment_type == 'credit' ? 'in' : ($p->payment_type == 'debit' ? 'out' : null);
                // same rule as the Payment In / Out list: only those can be opened in the edit window
                $editable = ! empty($dir) && ! empty($user)
                    && ($dir == 'in'
                        ? ($p->is_advance == 1 && in_array($ctype, ['both', 'customer']) && $user->can('sell.payments'))
                        : (in_array($ctype, ['both', 'supplier']) && $user->can('purchase.payments')));
                $out[(int) $p->id] = [
                    'linked' => isset($has_child[$p->id]) || isset($has_src[$p->id]) || ! empty($has_off[$p->id]),
                    'edit' => $editable ? ['kind' => 'party', 'url' => url('link-payment/payment-'.$dir.'/'.$p->id.'/edit').'?link=1'] : null,
                ];
            }
        }

        return $out;
    }

    /** Message of the last failed link save in this request (shown instead of core's generic error). */
    public static $last_error = null;

    protected static $handled_returns = [];

    /** returns / purchases that already got their Add payment in this request */

    protected static $cash_added = [];

    /**
     * A purchase return was saved from the Purchase Return page. That core controller has no module hook,
     * so the links are saved from the model event, inside the controller's DB transaction. A failed check
     * throws, which makes the controller roll the whole return back.
     */
    public function onPurchaseReturnSaved($t)
    {
        if (! static::isInstalled() || empty($t->id) || $t->type !== 'purchase_return') {
            return;
        }
        $req = request();
        if (empty($req) || ! $req->isMethod('post') || ! $req->is('purchase-return', 'purchase-return/save', 'purchase-return/update') || ! static::requestHasForm()) {
            return;
        }
        if (isset(static::$handled_returns[$t->id])) {
            return; // the payment status update inside handleBillSave saves the transaction again
        }
        static::$handled_returns[$t->id] = true;
        try {
            $this->addPurchaseCashPayment($t);
            $this->handleBillSave($t);
        } catch (\Exception $e) {
            static::$last_error = $e->getMessage();
            throw $e;
        }
    }

    /** Any transaction is being deleted: unlink it and restore the other side. */
    public function onTransactionDeleting($transaction)
    {
        if (! static::isInstalled() || empty($transaction->id)) {
            return;
        }
        $affected = $this->removeAllLinks($transaction);
        $affected = array_diff($affected, [$transaction->id]);
        $this->recalc($affected);
    }

    /** A link payment row was deleted from the payments screen: drop the link. */
    public function onPaymentDeleted($payment)
    {
        if (! static::isInstalled() || static::requestHasForm() || empty($payment->id)) {
            return;
        }
        if (static::unusedReady()) {
            // core already gave the amount back to the advance balance
            $use = TransactionUnusedUse::where('payment_id', $payment->id)->first();
            if (! empty($use)) {
                TransactionUnusedSource::where('transaction_id', $use->transaction_id)->delete();
                $use->delete();
            }
        }
        $link = TransactionLink::where('source_payment_id', $payment->id)
            ->orWhere('target_payment_id', $payment->id)
            ->first();
        if (empty($link)) {
            return;
        }
        $affected = [$link->source_transaction_id, $link->target_transaction_id];
        $this->deleteLink($link);
        $this->recalc($affected);
    }

    /** A link payment row was edited from the payments screen: mirror the amount. */
    public function onPaymentUpdated($payment)
    {
        if (! static::isInstalled() || static::requestHasForm() || empty($payment->id)) {
            return;
        }
        $link = TransactionLink::where('source_payment_id', $payment->id)
            ->orWhere('target_payment_id', $payment->id)
            ->first();
        if (empty($link)) {
            return;
        }
        $payment = TransactionPayment::find($payment->id);
        if (empty($payment)) {
            return;
        }
        $new_amount = round((float) $payment->amount, 4);
        if (abs($new_amount - (float) $link->amount) < 0.0001) {
            return;
        }

        $is_source = (int) $link->source_payment_id === (int) $payment->id;
        $other_tid = $is_source ? $link->target_transaction_id : $link->source_transaction_id;
        $other_pid = $is_source ? $link->target_payment_id : $link->source_payment_id;

        if ($new_amount <= 0) {
            $link->delete();
            if (! empty($other_pid) && ($op = TransactionPayment::find($other_pid))) {
                $op->delete();
            }
            $this->recalc([$other_tid, $payment->transaction_id]);

            return;
        }

        $other = Transaction::find($other_tid);
        if (! empty($other) && $new_amount > $this->available($other) + (float) $link->amount + self::EPS) {
            throw new \Exception(__('linkpayment::lang.err_exceeds_available', ['ref' => $this->refNo($other)]));
        }

        $link->amount = $new_amount;
        $link->save();
        if (! empty($other_pid) && ($op = TransactionPayment::find($other_pid))) {
            $op->amount = $new_amount;
            $op->save();
        }
        $this->recalc([$other_tid, $payment->transaction_id]);
    }
}
