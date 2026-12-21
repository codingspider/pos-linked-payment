<?php

namespace Tests\Feature\LinkPayment;

use App\Events\PurchaseCreatedOrModified;
use App\Events\TransactionPaymentDeleted;
use App\Transaction;
use App\TransactionPayment;
use Illuminate\Support\Facades\Event;
use Modules\LinkPayment\Entities\TransactionLink;
use Modules\LinkPayment\Entities\TransactionUnusedSource;
use Modules\LinkPayment\Entities\TransactionUnusedUse;
use Modules\LinkPayment\Http\Controllers\DataController;
use Modules\LinkPayment\Listeners\SyncPurchaseLinks;
use Spatie\Activitylog\Models\Activity;

/**
 * Payment In / Payment Out, bill-level Link Payment, the unused (advance) balance and the contact ledger.
 *
 * Ledger conventions used below (as TransactionUtil::getLedgerDetails shows them):
 *   running     = credit - debit over all rows -> positive: we owe the party, negative: the party owes us
 *   balance_due = receivable positive / payable negative; it ignores the unused advance that is still left,
 *                 so  running = U - balance_due  for a Payment In with a left-over unused amount U,
 *                     running = -balance_due - U for a Payment Out with a left-over unused amount U.
 *
 * Run:  php artisan test --filter=LinkPaymentLogicTest
 */
class LinkPaymentLogicTest extends LinkPaymentTestCase
{
    // ---- helpers -------------------------------------------------------

    /**
     * The party's advance balance must always equal everything that was received / paid in advance and not
     * applied to an invoice, minus what bills consumed through the "advance" payment method.
     */
    protected function assertAdvanceInvariant($contact)
    {
        $parents = TransactionPayment::where('payment_for', $contact->id)
            ->whereNull('transaction_id')->whereNull('parent_id')->where('is_return', 0)->get();
        $unused = 0;
        foreach ($parents as $p) {
            $unused += (float) $p->amount - $this->childSum($p);
        }
        $consumed = (float) TransactionPayment::where('payment_for', $contact->id)
            ->whereNotNull('transaction_id')->where('method', 'advance')->sum('amount');
        $this->assertMoney($unused - $consumed, $this->balance($contact), 'advance balance must equal unused payments minus advance used on bills');
    }

    protected function msg($key, array $rep = [])
    {
        return __('linkpayment::lang.'.$key, $rep);
    }

    // ---- Payment In ----------------------------------------------------

    public function test_payment_in_spreads_over_invoices_and_the_ledger_stays_right()
    {
        $c = $this->makeContact('both');
        $s1 = $this->makeSell($c, 1000, 3);
        $s2 = $this->makeSell($c, 500, 2);
        $s3 = $this->makeSell($c, 300, 1);

        $parent = $this->payIn($c, [$s1->id => 1000, $s2->id => 200], 1200);

        $this->assertNull($parent->transaction_id);
        $this->assertSame('credit', $parent->payment_type);
        $this->assertEquals(1, $parent->is_advance);
        $this->assertEquals($c->id, $parent->payment_for);
        $this->assertMoney(1200, $parent->amount);
        $this->assertCount(2, $this->children($parent));
        $this->assertMoney(1200, $this->childSum($parent));
        foreach ($this->children($parent) as $ch) {
            $this->assertEquals($parent->id, $ch->parent_id);
            $this->assertEquals($c->id, $ch->payment_for);
        }

        $this->assertSame('paid', $this->status($s1));
        $this->assertSame('partial', $this->status($s2));
        $this->assertSame('due', $this->status($s3));
        $this->assertMoney(1000, $this->paid($s1));
        $this->assertMoney(200, $this->paid($s2));
        $this->assertMoney(0, $this->balance($c));

        $l = $this->ledger($c);
        $this->assertMoney(-600, $l['running'], 'invoices 1800 - received 1200 = 600 receivable');
        $this->assertMoney(600, $l['balance_due']);
        // the payment shows once (the party-level row), its per-invoice children are hidden
        $this->assertCount(1, collect($l['rows'])->where('ref_no', $parent->payment_ref_no));
        foreach ($this->children($parent) as $ch) {
            $this->assertCount(0, collect($l['rows'])->where('ref_no', $ch->payment_ref_no));
        }
        $this->assertAdvanceInvariant($c);
    }

    public function test_payment_in_with_unused_amount_is_kept_as_advance_balance()
    {
        $c = $this->makeContact('both');
        $s1 = $this->makeSell($c, 1000, 3);
        $s2 = $this->makeSell($c, 500, 2);
        $s3 = $this->makeSell($c, 300, 1);

        $parent = $this->payIn($c, [$s1->id => 600], 2000);

        $this->assertMoney(2000, $parent->amount);
        $this->assertMoney(600, $this->childSum($parent));
        $this->assertMoney(1400, $this->balance($c), 'unused 1400 becomes the advance balance');
        $this->assertSame('partial', $this->status($s1));
        $this->assertSame('due', $this->status($s2));
        $this->assertSame('due', $this->status($s3));

        $l = $this->ledger($c);
        $this->assertMoney(200, $l['running'], 'received 2000 against invoices 1800 -> party has 200 credit');
        $this->assertMoney(1200, $l['balance_due'], 'balance due ignores the unused advance');
        $this->assertMoney(1400 - 1200, $l['running'], 'running = unused - balance due');
        $this->assertAdvanceInvariant($c);
    }

    public function test_payment_in_with_only_an_amount_is_all_unused()
    {
        $c = $this->makeContact('both');
        $parent = $this->payIn($c, [], 750);

        $this->assertMoney(750, $parent->amount);
        $this->assertCount(0, $this->children($parent));
        $this->assertMoney(750, $this->balance($c));
        $this->assertMoney(750, $this->ledger($c)['running']);
        $this->assertAdvanceInvariant($c);
    }

    public function test_payment_in_validations_reject_bad_input_and_save_nothing()
    {
        $c = $this->makeContact('both');
        $other = $this->makeContact('both');
        $s1 = $this->makeSell($c, 1000, 3);
        $s2 = $this->makeSell($c, 500, 2);
        $draft = $this->makeSell($c, 300, 1, 'draft');
        $foreign = $this->makeSell($other, 400, 1);
        $purchase = $this->makePurchase($c, 700, 1);

        // more than the outstanding amount of the invoice
        $this->assertFails(function () use ($c, $s1) { $this->payIn($c, [$s1->id => 1500]); }, $s1->invoice_no);
        // more allocated to invoices than the amount entered
        $this->assertFails(function () use ($c, $s1, $s2) { $this->payIn($c, [$s1->id => 400, $s2->id => 200], 500); }, $this->msg('pi_err_alloc_exceeds'));
        // nothing to pay
        $this->assertFails(function () use ($c) { $this->payIn($c, []); }, $this->msg('pi_err_no_rows'));
        // negative amount
        $this->assertFails(function () use ($c, $s1) { $this->payIn($c, [$s1->id => 10], -5); }, $this->msg('pi_err_amount'));
        // draft sale, another party's invoice and a purchase cannot be paid with a Payment In
        $this->assertFails(function () use ($c, $draft) { $this->payIn($c, [$draft->id => 100]); }, $this->msg('pi_err_invalid'));
        $this->assertFails(function () use ($c, $foreign) { $this->payIn($c, [$foreign->id => 100]); }, $this->msg('pi_err_invalid'));
        $this->assertFails(function () use ($c, $purchase) { $this->payIn($c, [$purchase->id => 100]); }, $this->msg('pi_err_invalid'));

        $this->assertSame(0, TransactionPayment::where('payment_for', $c->id)->count());
        $this->assertSame('due', $this->status($s1));
        $this->assertMoney(0, $this->balance($c));
    }

    public function test_a_second_payment_cannot_pay_the_same_due_twice()
    {
        $c = $this->makeContact('both');
        $s1 = $this->makeSell($c, 1000, 2);

        $this->payIn($c, [$s1->id => 700]);
        $this->assertFails(function () use ($c, $s1) { $this->payIn($c, [$s1->id => 400]); }, $s1->invoice_no);
        $this->payIn($c, [$s1->id => 300]);

        $this->assertSame('paid', $this->status($s1));
        $this->assertMoney(1000, $this->paid($s1));
    }

    // ---- Payment Out ---------------------------------------------------

    public function test_payment_out_pays_purchases_and_the_ledger_stays_right()
    {
        $c = $this->makeContact('both');
        $p1 = $this->makePurchase($c, 800, 3);
        $p2 = $this->makePurchase($c, 200, 2);

        $parent = $this->payOut($c, [$p1->id => 500], 500);

        $this->assertNull($parent->transaction_id);
        $this->assertSame('debit', $parent->payment_type);
        $this->assertEquals(0, $parent->is_advance);
        $this->assertMoney(500, $parent->amount);
        $this->assertCount(1, $this->children($parent));
        $this->assertSame('partial', $this->status($p1));
        $this->assertSame('due', $this->status($p2));
        $this->assertMoney(0, $this->balance($c));

        $l = $this->ledger($c);
        $this->assertMoney(500, $l['running'], 'purchases 1000 - paid 500 = 500 payable');
        $this->assertMoney(-500, $l['balance_due']);
        $this->assertCount(1, collect($l['rows'])->where('ref_no', $parent->payment_ref_no));
        $this->assertAdvanceInvariant($c);
    }

    public function test_payment_out_with_unused_amount_is_kept_as_advance_balance()
    {
        $c = $this->makeContact('both');
        $p1 = $this->makePurchase($c, 800, 3);
        $p2 = $this->makePurchase($c, 200, 2);

        $parent = $this->payOut($c, [$p1->id => 800, $p2->id => 200], 1200);

        $this->assertMoney(1200, $parent->amount);
        $this->assertMoney(1000, $this->childSum($parent));
        $this->assertSame('paid', $this->status($p1));
        $this->assertSame('paid', $this->status($p2));
        $this->assertMoney(200, $this->balance($c));

        $l = $this->ledger($c);
        $this->assertMoney(-200, $l['running'], 'paid 1200 against purchases 1000 -> the party owes us 200');
        $this->assertMoney(0, $l['balance_due']);
        $this->assertAdvanceInvariant($c);
    }

    public function test_payment_out_validations()
    {
        $c = $this->makeContact('both');
        $p1 = $this->makePurchase($c, 800, 2);
        $s1 = $this->makeSell($c, 500, 1);

        $this->assertFails(function () use ($c, $p1) { $this->payOut($c, [$p1->id => 900]); }, $p1->ref_no);
        $this->assertFails(function () use ($c, $s1) { $this->payOut($c, [$s1->id => 100]); }, $this->msg('pi_err_invalid'));
        $this->assertSame(0, TransactionPayment::where('payment_for', $c->id)->count());
    }

    public function test_customer_only_and_supplier_only_parties()
    {
        $cust = $this->makeContact('customer');
        $s = $this->makeSell($cust, 1000, 1);
        $this->payIn($cust, [$s->id => 400]);
        $l = $this->ledger($cust);
        $this->assertMoney(-600, $l['running']);
        $this->assertMoney(600, $l['balance_due']);

        $sup = $this->makeContact('supplier');
        $p = $this->makePurchase($sup, 800, 1);
        $this->payOut($sup, [$p->id => 300]);
        $l = $this->ledger($sup);
        $this->assertMoney(500, $l['running']);
        $this->assertMoney(500, $l['balance_due']);
    }

    // ---- editing a saved payment --------------------------------------

    public function test_edit_payment_in_changes_allocations_balance_and_ledger()
    {
        $c = $this->makeContact('both');
        $s1 = $this->makeSell($c, 1000, 3);
        $s2 = $this->makeSell($c, 500, 2);
        $s3 = $this->makeSell($c, 300, 1);
        $parent = $this->payIn($c, [$s1->id => 1000, $s2->id => 200], 1200);

        // more money, one more invoice, and 200 left unused
        $edited = $this->editPay('in', $parent, $c, [$s1->id => 1000, $s2->id => 500, $s3->id => 300], 2000, ['method' => 'bank_transfer', 'note' => 'changed']);
        $this->assertEquals($parent->id, $edited->id, 'the same payment is edited, no new one');
        $this->assertSame(1, TransactionPayment::where('payment_for', $c->id)->whereNull('transaction_id')->whereNull('parent_id')->count());
        $this->assertMoney(2000, $edited->amount);
        $this->assertSame('bank_transfer', $edited->method);
        $this->assertSame('changed', $edited->note);
        $this->assertCount(3, $this->children($parent));
        $this->assertMoney(1800, $this->childSum($parent));
        foreach ($this->children($parent) as $ch) {
            $this->assertSame('bank_transfer', $ch->method);
            $this->assertEquals($edited->paid_on, $ch->paid_on);
        }
        foreach ([$s1, $s2, $s3] as $s) {
            $this->assertSame('paid', $this->status($s));
        }
        $this->assertMoney(200, $this->balance($c));
        $l = $this->ledger($c);
        $this->assertMoney(200, $l['running']);
        $this->assertMoney(0, $l['balance_due']);
        $this->assertAdvanceInvariant($c);

        // smaller payment, only one invoice: the other two are due again and the advance is given back
        $this->editPay('in', $parent, $c, [$s1->id => 1000], 1000);
        $this->assertCount(1, $this->children($parent));
        $this->assertSame('paid', $this->status($s1));
        $this->assertSame('due', $this->status($s2));
        $this->assertSame('due', $this->status($s3));
        $this->assertMoney(0, $this->paid($s2));
        $this->assertMoney(0, $this->balance($c));
        $l = $this->ledger($c);
        $this->assertMoney(-800, $l['running']);
        $this->assertMoney(800, $l['balance_due']);
        $this->assertAdvanceInvariant($c);
    }

    public function test_edit_keeps_the_party_and_rejects_another_payment()
    {
        $c = $this->makeContact('both');
        $other = $this->makeContact('both');
        $s1 = $this->makeSell($c, 1000, 1);
        $parent = $this->payIn($c, [$s1->id => 400], 400);

        // editing it as if it belonged to another party is refused
        $this->assertFails(function () use ($other, $parent, $s1) { $this->editPay('in', $parent, $other, [$s1->id => 100], 100); }, $this->msg('pl_err_invalid_payment'));
        // a child payment is not an editable Payment In
        $child = $this->children($parent)->first();
        $this->assertFails(function () use ($c, $child, $s1) { $this->editPay('in', $child, $c, [$s1->id => 100], 100); }, $this->msg('pl_err_invalid_payment'));
        $this->assertMoney(400, $this->childSum($parent));
    }

    public function test_edit_cannot_reduce_an_unused_amount_that_a_bill_already_used()
    {
        $c = $this->makeContact('both');
        $s1 = $this->makeSell($c, 1000, 3);
        $parent = $this->payIn($c, [$s1->id => 600], 2000);          // unused 1400
        $s4 = $this->makeSell($c, 900, 1);
        $this->tx(function () use ($s4) { $this->util->saveLinks($s4, [], 900); });   // bill takes 900 of it
        $this->assertMoney(500, $this->balance($c));

        // would need to take back 1400 but only 500 is left
        $this->assertFails(function () use ($parent, $c, $s1) { $this->editPay('in', $parent, $c, [$s1->id => 600], 600); }, $this->msg('pl_err_unused_spent'));
        $this->assertMoney(2000, TransactionPayment::find($parent->id)->amount);
        $this->assertMoney(600, $this->childSum($parent));
        $this->assertMoney(500, $this->balance($c));
        $this->assertSame('partial', $this->status($s1));

        // taking back 500 is fine
        $this->editPay('in', $parent, $c, [$s1->id => 600], 1500);
        $this->assertMoney(0, $this->balance($c));
        $this->assertAdvanceInvariant($c);
    }

    public function test_a_failed_edit_changes_nothing()
    {
        $c = $this->makeContact('both');
        $s1 = $this->makeSell($c, 1000, 3);
        $s2 = $this->makeSell($c, 500, 2);
        $parent = $this->payIn($c, [$s1->id => 400], 400);

        $this->assertFails(function () use ($parent, $c, $s2) { $this->editPay('in', $parent, $c, [$s2->id => 900], 900); }, $s2->invoice_no);

        $this->assertMoney(400, TransactionPayment::find($parent->id)->amount);
        $this->assertCount(1, $this->children($parent));
        $this->assertEquals($s1->id, $this->children($parent)->first()->transaction_id);
        $this->assertSame('partial', $this->status($s1));
        $this->assertSame('due', $this->status($s2));
        $this->assertMoney(0, $this->balance($c));
    }

    public function test_edit_payment_out()
    {
        $c = $this->makeContact('both');
        $p1 = $this->makePurchase($c, 800, 3);
        $p2 = $this->makePurchase($c, 200, 2);
        $parent = $this->payOut($c, [$p1->id => 800], 800);

        $this->editPay('out', $parent, $c, [$p1->id => 800, $p2->id => 200], 1300);
        $this->assertSame('debit', TransactionPayment::find($parent->id)->payment_type);
        $this->assertSame('paid', $this->status($p1));
        $this->assertSame('paid', $this->status($p2));
        $this->assertMoney(300, $this->balance($c));
        $this->assertMoney(-300, $this->ledger($c)['running']);

        $this->editPay('out', $parent, $c, [$p2->id => 200], 200);
        $this->assertSame('due', $this->status($p1));
        $this->assertSame('paid', $this->status($p2));
        $this->assertMoney(0, $this->balance($c));
        $l = $this->ledger($c);
        $this->assertMoney(800, $l['running']);
        $this->assertMoney(-800, $l['balance_due']);
        $this->assertAdvanceInvariant($c);
    }

    public function test_rows_for_editing_give_back_the_payments_own_amounts()
    {
        $c = $this->makeContact('both');
        $s1 = $this->makeSell($c, 1000, 3);
        $s2 = $this->makeSell($c, 500, 2);
        $parent = $this->payIn($c, [$s1->id => 600], 2000);

        $rows = collect($this->util->partyPaymentRows($this->business->id, $c->id, 'in')['rows']);
        $this->assertCount(2, $rows, 'only the two invoices, the unused-balance row is for bills only');
        $this->assertNull($rows->firstWhere('id', 'unused'));
        $this->assertMoney(400, $rows->firstWhere('id', $s1->id)['available']);
        $this->assertMoney(500, $rows->firstWhere('id', $s2->id)['available']);

        $own = $this->util->partyPaymentOwn($parent->id);
        $this->assertSame([$s1->id], array_keys($own));
        $this->assertMoney(600, $own[$s1->id]);

        $rows = collect($this->util->partyPaymentRows($this->business->id, $c->id, 'in', $own)['rows']);
        $this->assertMoney(1000, $rows->firstWhere('id', $s1->id)['available']);
        $this->assertMoney(600, $rows->firstWhere('id', $s1->id)['linked']);
        $this->assertMoney(0, $rows->firstWhere('id', $s2->id)['linked']);

        // an invoice fully paid by this very payment is only listed while editing it
        $parent2 = $this->payIn($c, [$s2->id => 500]);
        $rows = collect($this->util->partyPaymentRows($this->business->id, $c->id, 'in')['rows']);
        $this->assertNull($rows->firstWhere('id', $s2->id));
        $rows = collect($this->util->partyPaymentRows($this->business->id, $c->id, 'in', $this->util->partyPaymentOwn($parent2->id))['rows']);
        $this->assertMoney(500, $rows->firstWhere('id', $s2->id)['available']);
        $this->assertMoney(500, $rows->firstWhere('id', $s2->id)['linked']);
    }

    // ---- Link Payment on a sale / purchase (bill against bill) --------

    public function test_link_a_sale_to_a_purchase_of_the_same_party()
    {
        $c = $this->makeContact('both');
        $s1 = $this->makeSell($c, 1000, 2);
        $p1 = $this->makePurchase($c, 800, 1);

        $this->tx(function () use ($s1, $p1) { $this->util->saveLinks($s1, [$p1->id => 800]); });

        $link = TransactionLink::where('source_transaction_id', $s1->id)->first();
        $this->assertNotNull($link);
        $this->assertEquals($p1->id, $link->target_transaction_id);
        $this->assertMoney(800, $link->amount);
        $this->assertMoney(800, $this->paid($s1));
        $this->assertMoney(800, $this->paid($p1));
        $this->assertSame('partial', $this->status($s1));
        $this->assertSame('paid', $this->status($p1));
        foreach ([$s1, $p1] as $t) {
            $this->assertSame(config('linkpayment.payment_method', 'other'), TransactionPayment::where('transaction_id', $t->id)->first()->method);
        }
        $this->assertMoney(0, $this->balance($c), 'a link never touches the advance balance');

        $l = $this->ledger($c);
        $this->assertMoney(-200, $l['running'], 'sale 1000 - purchase 800 = 200 receivable');
        $this->assertMoney(200, $l['balance_due']);
        $this->assertAdvanceInvariant($c);
    }

    public function test_relink_with_another_amount_and_remove_the_link()
    {
        $c = $this->makeContact('both');
        $s1 = $this->makeSell($c, 1000, 2);
        $p1 = $this->makePurchase($c, 800, 1);
        $this->tx(function () use ($s1, $p1) { $this->util->saveLinks($s1, [$p1->id => 800]); });

        $this->tx(function () use ($s1, $p1) { $this->util->saveLinks($s1, [$p1->id => 300]); });
        $this->assertSame(1, TransactionLink::where('source_transaction_id', $s1->id)->count());
        $this->assertMoney(300, $this->paid($s1));
        $this->assertMoney(300, $this->paid($p1));
        $this->assertSame('partial', $this->status($p1));

        // more than the purchase has available
        $this->assertFails(function () use ($s1, $p1) { $this->util->saveLinks($s1, [$p1->id => 900]); }, $p1->ref_no);
        $this->assertMoney(300, $this->paid($p1));

        // a sale cannot be linked to another sale
        $s2 = $this->makeSell($c, 100, 1);
        $this->assertFails(function () use ($s1, $s2) { $this->util->saveLinks($s1, [$s2->id => 50]); }, $this->msg('err_not_linkable'));

        $this->tx(function () use ($s1) { $this->util->saveLinks($s1, []); });
        $this->assertSame(0, TransactionLink::where('source_transaction_id', $s1->id)->count());
        $this->assertMoney(0, $this->paid($s1));
        $this->assertMoney(0, $this->paid($p1));
        $this->assertSame('due', $this->status($s1));
        $this->assertSame('due', $this->status($p1));
        // sales 1000 + 100 - purchase 800 = 300 receivable
        $this->assertMoney(-300, $this->ledger($c)['running']);
    }

    public function test_a_linked_bill_cannot_change_party_or_be_overpaid()
    {
        $c = $this->makeContact('both');
        $other = $this->makeContact('both');
        $s1 = $this->makeSell($c, 1000, 2);
        $p1 = $this->makePurchase($c, 800, 1);
        $this->tx(function () use ($s1, $p1) { $this->util->saveLinks($s1, [$p1->id => 500]); });

        $moved = Transaction::find($s1->id);
        $moved->contact_id = $other->id;
        $moved->save();
        $this->assertFails(function () use ($moved) { $this->tx(function () use ($moved) { $this->util->saveLinks($moved); }); }, $this->msg('err_party_locked'));

        // the bill total drops below what is paid on it
        $s1 = Transaction::find($s1->id);
        $s1->contact_id = $c->id;
        $s1->final_total = 400;
        $s1->save();
        $this->assertFails(function () use ($s1) { $this->tx(function () use ($s1) { $this->util->saveLinks($s1); }); }, $this->msg('err_paid_more_than_total'));
    }

    public function test_payment_in_respects_what_a_link_already_paid()
    {
        $c = $this->makeContact('both');
        $s1 = $this->makeSell($c, 1000, 2);
        $p1 = $this->makePurchase($c, 800, 1);
        $this->tx(function () use ($s1, $p1) { $this->util->saveLinks($s1, [$p1->id => 800]); });

        $this->assertFails(function () use ($c, $s1) { $this->payIn($c, [$s1->id => 300]); }, $s1->invoice_no);
        $this->payIn($c, [$s1->id => 200]);

        $this->assertSame('paid', $this->status($s1));
        $l = $this->ledger($c);
        $this->assertMoney(0, $l['running']);
        $this->assertMoney(0, $l['balance_due']);

        // and a Payment Out cannot pay the purchase a second time
        $this->assertFails(function () use ($c, $p1) { $this->payOut($c, [$p1->id => 10]); }, $p1->ref_no);
    }

    // ---- unused (advance) balance used by a sale / purchase -----------

    public function test_a_sale_can_use_the_unused_balance()
    {
        $c = $this->makeContact('both');
        $s1 = $this->makeSell($c, 1000, 3);
        $this->payIn($c, [$s1->id => 600], 2000);                 // unused 1400
        $s4 = $this->makeSell($c, 900, 1);

        $this->tx(function () use ($s4) { $this->util->saveLinks($s4, [], 900); });

        $adv = TransactionPayment::where('transaction_id', $s4->id)->first();
        $this->assertSame('advance', $adv->method);
        $this->assertMoney(900, $adv->amount);
        $this->assertSame('paid', $this->status($s4));
        $this->assertMoney(500, $this->balance($c));
        $use = TransactionUnusedUse::where('transaction_id', $s4->id)->first();
        $this->assertMoney(900, $use->amount);
        $this->assertEquals($adv->id, $use->payment_id);

        $l = $this->ledger($c);
        $this->assertMoney(100, $l['running'], 'invoices 1900 - received 2000; using the advance changes nothing here');
        $this->assertMoney(400, $l['balance_due']);
        $this->assertMoney(500 - 400, $l['running'], 'running = unused left - balance due');
        $this->assertAdvanceInvariant($c);

        // lower the amount
        $this->tx(function () use ($s4) { $this->util->saveLinks($s4, [], 400); });
        $this->assertMoney(400, TransactionPayment::find($adv->id)->amount, 'the same payment row is changed');
        $this->assertMoney(1000, $this->balance($c));
        $this->assertSame('partial', $this->status($s4));
        $this->assertAdvanceInvariant($c);

        // more than what is left
        $this->assertFails(function () use ($s4) { $this->tx(function () use ($s4) { $this->util->saveLinks($s4, [], 2000); }); }, $this->msg('err_unused_exceeds'));
        $this->assertMoney(1000, $this->balance($c));
        $this->assertMoney(400, TransactionPayment::find($adv->id)->amount);

        // not submitted (null): nothing changes
        $this->tx(function () use ($s4) { $this->util->saveLinks($s4); });
        $this->assertMoney(400, TransactionPayment::find($adv->id)->amount);
        $this->assertMoney(1000, $this->balance($c));

        // remove it: the money goes back to the advance balance
        $this->tx(function () use ($s4) { $this->util->saveLinks($s4, [], 0); });
        $this->assertSame(0, TransactionPayment::where('transaction_id', $s4->id)->count());
        $this->assertNull(TransactionUnusedUse::where('transaction_id', $s4->id)->first());
        $this->assertMoney(1400, $this->balance($c));
        $this->assertSame('due', $this->status($s4));
        $this->assertAdvanceInvariant($c);
    }

    public function test_a_purchase_can_use_the_unused_balance_and_a_draft_sale_cannot()
    {
        $c = $this->makeContact('both');
        $this->payOut($c, [], 1400);                                // a purchase draws on Payment Out
        $p1 = $this->makePurchase($c, 800, 1);
        $this->tx(function () use ($p1) { $this->util->saveLinks($p1, [], 500); });
        $this->assertSame('advance', TransactionPayment::where('transaction_id', $p1->id)->first()->method);
        $this->assertSame('partial', $this->status($p1));
        $this->assertMoney(900, $this->balance($c));

        $draft = $this->makeSell($c, 600, 1, 'draft');
        $this->tx(function () use ($draft) { $this->util->saveLinks($draft, [], 100); });
        $this->assertSame(0, TransactionPayment::where('transaction_id', $draft->id)->count());
        $this->assertNull(TransactionUnusedUse::where('transaction_id', $draft->id)->first());
        $this->assertMoney(900, $this->balance($c));
        $this->assertAdvanceInvariant($c);
    }

    public function test_a_sale_edit_that_rewrites_its_payment_lines_keeps_the_unused_payment()
    {
        $c = $this->makeContact('both');
        $this->payIn($c, [], 1000);
        $s4 = $this->makeSell($c, 900, 1);
        $this->tx(function () use ($s4) { $this->util->saveLinks($s4, [], 700); });
        $adv = TransactionPayment::where('transaction_id', $s4->id)->first();
        $this->assertMoney(300, $this->balance($c));

        // what core does on a sale edit: it drops the payment line (and gives the advance back) while the form
        // that carries the link widget is posted; the link module must put it back
        request()->merge(['link_payment' => ['enabled' => 1]]);
        $row = TransactionPayment::find($adv->id);
        $row->delete();
        event(new TransactionPaymentDeleted($row));
        $this->assertMoney(1000, $this->balance($c));
        $this->assertNotNull(TransactionUnusedUse::where('transaction_id', $s4->id)->first(), 'the record stays during the save');

        $this->tx(function () use ($s4) { $this->util->saveLinks($s4); });
        $again = TransactionPayment::where('transaction_id', $s4->id)->where('method', 'advance')->first();
        $this->assertNotNull($again);
        $this->assertMoney(700, $again->amount);
        $this->assertMoney(300, $this->balance($c));
        $this->assertAdvanceInvariant($c);
        request()->replace([]);
    }

    public function test_deleting_the_unused_payment_from_the_payments_screen_gives_the_balance_back()
    {
        $c = $this->makeContact('both');
        $this->payIn($c, [], 1000);
        $s4 = $this->makeSell($c, 900, 1);
        $this->tx(function () use ($s4) { $this->util->saveLinks($s4, [], 900); });
        $this->assertMoney(100, $this->balance($c));

        $adv = TransactionPayment::where('transaction_id', $s4->id)->first();
        $this->tx(function () use ($adv) { TransactionPayment::deletePayment($adv); });

        $this->assertMoney(1000, $this->balance($c));
        $this->assertNull(TransactionUnusedUse::where('transaction_id', $s4->id)->first());
        $this->assertSame('due', $this->status($s4));
        $this->assertAdvanceInvariant($c);
    }

    public function test_dialog_rows_show_each_payment_in_separately_first()
    {
        $c = $this->makeContact('both');
        $none = $this->util->linkableRows($this->business->id, 'sell', $c->id);
        $this->assertSame([], array_values(array_filter($none['rows'], function ($r) { return $r['type'] === 'unused_balance'; })), 'no balance, no row');

        $s1 = $this->makeSell($c, 1000, 3);
        $pa = $this->payIn($c, [$s1->id => 600], 2000);           // 1400 unused
        $pb = $this->payIn($c, [], 300);                          // 300 unused
        $po = $this->payOut($c, [], 700);                         // Payment Out is for purchases, not sales
        $p1 = $this->makePurchase($c, 300, 1);

        $rows = $this->util->linkableRows($this->business->id, 'sell', $c->id)['rows'];
        $this->assertSame('p'.$pa->id, $rows[0]['id'], 'first Payment In is the first row');
        $this->assertSame('p'.$pb->id, $rows[1]['id'], 'second Payment In is its own row');
        foreach ([0, 1] as $i) {
            $this->assertSame('unused_balance', $rows[$i]['type']);
            $this->assertMoney(0, $rows[$i]['linked']);
        }
        $this->assertSame($pa->payment_ref_no, $rows[0]['ref_no']);
        $this->assertMoney(2000, $rows[0]['total']);
        $this->assertMoney(1400, $rows[0]['available']);
        $this->assertMoney(300, $rows[1]['available']);
        $this->assertNull(collect($rows)->firstWhere('id', 'p'.$po->id), 'a sale does not list Payment Out');
        $this->assertNotNull(collect($rows)->firstWhere('id', $p1->id), 'real transactions follow');

        // a purchase sees the Payment Out row only
        $prows = collect($this->util->linkableRows($this->business->id, 'purchase', $c->id)['rows'])->where('type', 'unused_balance');
        $this->assertSame(['p'.$po->id], $prows->pluck('id')->values()->all());
        $this->assertMoney(700, $prows->first()['available']);
    }

    public function test_a_sale_takes_its_unused_amount_from_the_payments_you_pick()
    {
        $c = $this->makeContact('both');
        $pa = $this->payIn($c, [], 1000);
        $pb = $this->payIn($c, [], 500);
        $s = $this->makeSell($c, 900, 1);

        // 300 from the first and 500 from the second
        $this->tx(function () use ($s, $pa, $pb) { $this->util->saveLinks($s, [], [$pa->id => 300, $pb->id => 500]); });
        $this->assertMoney(800, TransactionPayment::where('transaction_id', $s->id)->sum('amount'));
        $this->assertMoney(700, $this->balance($c));
        $src = TransactionUnusedSource::where('transaction_id', $s->id)->orderBy('source_payment_id')->get();
        $this->assertSame([(int) $pa->id, (int) $pb->id], $src->pluck('source_payment_id')->map(function ($v) { return (int) $v; })->all());
        $this->assertMoney(800, TransactionUnusedUse::where('transaction_id', $s->id)->value('amount'));
        $this->assertAdvanceInvariant($c);

        // each payment shows what is left of it; the bill's own use counts as free while editing
        $other = $this->makeSell($c, 100, 1);
        $rows = collect($this->util->linkableRows($this->business->id, 'sell', $c->id, $other)['rows'])->keyBy('id');
        $this->assertMoney(700, $rows['p'.$pa->id]['available']);
        $this->assertMoney(0, $rows['p'.$pb->id]['available'] ?? 0);
        $mine = collect($this->util->linkableRows($this->business->id, 'sell', $c->id, $s)['rows'])->keyBy('id');
        $this->assertMoney(1000, $mine['p'.$pa->id]['available']);
        $this->assertMoney(300, $mine['p'.$pa->id]['linked']);
        $this->assertMoney(500, $mine['p'.$pb->id]['linked']);

        // another sale cannot take more than is left of a payment, even if the balance would allow it
        $this->assertFails(function () use ($other, $pb) { $this->tx(function () use ($other, $pb) { $this->util->saveLinks($other, [], [$pb->id => 50]); }); }, $this->msg('err_unused_exceeds'));
        $this->tx(function () use ($other, $pa) { $this->util->saveLinks($other, [], [$pa->id => 100]); });
        $this->assertMoney(600, $this->balance($c));

        // the payments cannot be edited below what bills took
        $this->assertFails(function () use ($pa, $c) { $this->editPay('in', $pa, $c, [], 350); }, $this->msg('pl_err_unused_spent'));
        $this->editPay('in', $pa, $c, [], 400);

        // change the pick: everything from the second payment instead
        $this->tx(function () use ($s, $pb) { $this->util->saveLinks($s, [], [$pb->id => 500]); });
        $this->assertSame([(int) $pb->id], TransactionUnusedSource::where('transaction_id', $s->id)->pluck('source_payment_id')->map(function ($v) { return (int) $v; })->all());
        $this->assertMoney(500, TransactionUnusedUse::where('transaction_id', $s->id)->value('amount'));
        $this->assertAdvanceInvariant($c);

        // remove it
        $this->tx(function () use ($s) { $this->util->saveLinks($s, [], []); });
        $this->assertSame(0, TransactionUnusedSource::where('transaction_id', $s->id)->count());
        $this->assertSame(0, TransactionPayment::where('transaction_id', $s->id)->count());
        $this->assertAdvanceInvariant($c);
    }

    public function test_deleting_the_unused_payment_frees_the_picked_payments_again()
    {
        $c = $this->makeContact('both');
        $pa = $this->payIn($c, [], 1000);
        $s = $this->makeSell($c, 600, 1);
        $this->tx(function () use ($s, $pa) { $this->util->saveLinks($s, [], [$pa->id => 600]); });
        $adv = TransactionPayment::where('transaction_id', $s->id)->first();
        $this->tx(function () use ($adv) { TransactionPayment::deletePayment($adv); });

        $this->assertSame(0, TransactionUnusedSource::where('transaction_id', $s->id)->count());
        $rows = $this->util->linkableRows($this->business->id, 'sell', $c->id)['rows'];
        $this->assertMoney(1000, collect($rows)->firstWhere('id', 'p'.$pa->id)['available']);
        $this->assertAdvanceInvariant($c);
    }

    public function test_bill_context_lists_the_payments_a_bill_used()
    {
        $c = $this->makeContact('both');
        $pa = $this->payIn($c, [], 1000);
        $pb = $this->payIn($c, [], 500);
        $s = $this->makeSell($c, 900, 1);
        $this->tx(function () use ($s, $pa, $pb) { $this->util->saveLinks($s, [], [$pa->id => 300, $pb->id => 500]); });

        $ctx = $this->util->billContext(Transaction::find($s->id));
        $this->assertSame(['p'.$pa->id, 'p'.$pb->id], collect($ctx['outgoing'])->pluck('id')->all());
        $this->assertSame([$pa->payment_ref_no, $pb->payment_ref_no], collect($ctx['outgoing'])->pluck('ref_no')->all());
        $this->assertMoney(300, $ctx['outgoing'][0]['amount']);
        $this->assertMoney(500, $ctx['outgoing'][1]['amount']);
        $this->assertCount(1, $ctx['link_payment_ids']);
        $this->assertMoney(0, $ctx['non_link_paid'], 'the advance payment is not counted as a normal payment');
    }

    public function test_the_hook_takes_picked_payments_and_an_old_lump_row()
    {
        $c = $this->makeContact('both');
        $pa = $this->payIn($c, [], 300);
        $pb = $this->payIn($c, [], 500);
        $s = $this->makeSell($c, 900, 1);

        request()->merge(['link_payment' => ['enabled' => 1, 'transaction_id' => $s->id, 'submitted' => 1,
            'links' => [['target_id' => 'p'.$pb->id, 'amount' => 400], ['target_id' => 'unused', 'amount' => 350]]]]);
        $this->tx(function () use ($s) { (new DataController())->after_sale_saved(['transaction' => $s]); });
        request()->replace([]);

        // 400 from the picked payment, the 350 lump comes from the oldest (300) and then what is left of the next (50)
        $src = TransactionUnusedSource::where('transaction_id', $s->id)->pluck('amount', 'source_payment_id')->map(function ($v) { return round((float) $v, 2); })->all();
        $this->assertEquals([$pa->id => 300.0, $pb->id => 450.0], $src);
        $this->assertMoney(750, $this->paid($s));
        $this->assertAdvanceInvariant($c);
    }

    public function test_editing_a_payment_in_shows_and_manages_the_bills_that_took_from_it()
    {
        $c = $this->makeContact('both');
        $pa = $this->payIn($c, [], 1000);
        $s = $this->makeSell($c, 900, 1);
        $this->tx(function () use ($s, $pa) { $this->util->saveLinks($s, [], [$pa->id => 300]); });

        // the edit rows show that sale with its 300, ready to be ticked
        $own = $this->util->partyPaymentOwn($pa->id);
        $this->assertMoney(300, $own[$s->id]);
        $rows = collect($this->util->partyPaymentRows($this->business->id, $c->id, 'in', $own)['rows'])->keyBy('id');
        $this->assertMoney(300, $rows[$s->id]['linked']);
        $this->assertMoney(900, $rows[$s->id]['available'], 'its own 300 is outstanding again while editing');

        // the history snapshot counts it as applied
        $snap = $this->util->partyPaymentSnapshot($pa);
        $this->assertMoney(300, $snap['allocated']);
        $this->assertMoney(700, $snap['unused']);

        // saving the form with that row changed to 500
        $this->tx(function () use ($c, $pa, $s) { $this->util->updatePartyPayment($this->business->id, $c, $pa, $this->inputs(), [$s->id => 500], 'in', 1000, true); });
        $this->assertMoney(500, $this->paid($s));
        $this->assertMoney(500, $this->balance($c));
        $this->assertMoney(500, TransactionUnusedSource::where('source_payment_id', $pa->id)->value('amount'));
        $this->assertSame('partial', $this->status($s));
        $this->assertAdvanceInvariant($c);

        // more than the payment has, or more than the bill is worth
        $this->assertFails(function () use ($c, $pa, $s) { $this->tx(function () use ($c, $pa, $s) { $this->util->updatePartyPayment($this->business->id, $c, $pa, $this->inputs(), [$s->id => 1200], 'in', 1000, true); }); }, $this->msg('pl_err_unused_spent'));
        $this->assertFails(function () use ($c, $pa, $s) { $this->tx(function () use ($c, $pa, $s) { $this->util->updatePartyPayment($this->business->id, $c, $pa, $this->inputs(), [$s->id => 950], 'in', 1000, true); }); }, $s->invoice_no);
        $this->assertMoney(500, $this->paid($s));

        // the row unticked: the bill is unlinked and the money is free again
        $this->tx(function () use ($c, $pa) { $this->util->updatePartyPayment($this->business->id, $c, $pa, $this->inputs(), [], 'in', 1000, true); });
        $this->assertSame(0, TransactionUnusedSource::where('source_payment_id', $pa->id)->count());
        $this->assertSame(0, TransactionPayment::where('transaction_id', $s->id)->count());
        $this->assertMoney(1000, $this->balance($c));
        $this->assertSame('due', $this->status($s));
        $this->assertAdvanceInvariant($c);
    }

    public function test_a_bill_taking_from_a_payment_is_written_to_the_payments_history()
    {
        $c = $this->makeContact('both');
        $pa = $this->payIn($c, [], 1000);
        $s = $this->makeSell($c, 900, 1);

        $this->tx(function () use ($s, $pa) { $this->util->saveLinks($s, [], [$pa->id => 200]); });
        $this->tx(function () use ($s, $pa) { $this->util->saveLinks($s, [], [$pa->id => 500]); });
        $this->tx(function () use ($s) { $this->util->saveLinks($s, [], []); });

        $log = Activity::forSubject($pa)->orderBy('id')->get();
        $this->assertSame(['party_payment_added', 'party_payment_linked', 'party_payment_link_changed', 'party_payment_unlinked'], $log->pluck('description')->all());
        $this->assertEquals($this->user->id, $log[1]->causer_id, 'who linked it is recorded');
        $this->assertSame($s->invoice_no, $log[1]->getExtraProperty('bill_ref'));
        $this->assertMoney(200, $log[1]->getExtraProperty('new'));
        $this->assertMoney(800, $log[1]->getExtraProperty('snapshot')['unused']);
        $this->assertMoney(200, $log[2]->getExtraProperty('old'));
        $this->assertMoney(500, $log[2]->getExtraProperty('new'));
        $this->assertMoney(500, $log[3]->getExtraProperty('old'));
        $this->assertMoney(1000, $log[3]->getExtraProperty('snapshot')['unused']);
    }

    // ---- the save hooks that Add Sale / Add Purchase use --------------

    public function test_add_sale_hook_saves_links_and_unused_balance()
    {
        $c = $this->makeContact('both');
        $this->payIn($c, [], 500);
        $s = $this->makeSell($c, 1000, 2);
        $p = $this->makePurchase($c, 800, 1);

        $form = ['enabled' => 1, 'transaction_id' => $s->id, 'submitted' => 1,
            'links' => [['target_id' => $p->id, 'amount' => 300], ['target_id' => 'unused', 'amount' => 200]]];
        request()->merge(['link_payment' => $form]);
        $this->tx(function () use ($s) { (new DataController())->after_sale_saved(['transaction' => $s]); });

        $this->assertMoney(300, TransactionLink::where('source_transaction_id', $s->id)->value('amount'));
        $this->assertMoney(500, $this->paid($s));
        $this->assertMoney(300, $this->paid($p));
        $this->assertMoney(300, $this->balance($c));
        $this->assertSame('partial', $this->status($s));
        $this->assertAdvanceInvariant($c);

        // a form from another bill is ignored
        request()->merge(['link_payment' => array_merge($form, ['transaction_id' => $s->id + 99999, 'links' => []])]);
        $this->tx(function () use ($s) { (new DataController())->after_sale_saved(['transaction' => $s]); });
        $this->assertMoney(500, $this->paid($s));

        // form posted without a dialog change keeps the saved links
        request()->replace(['link_payment' => ['enabled' => 1, 'transaction_id' => $s->id]]);
        $this->tx(function () use ($s) { (new DataController())->after_sale_saved(['transaction' => $s]); });
        $this->assertMoney(500, $this->paid($s));

        // the dialog was emptied: everything is unlinked and the advance is back
        request()->replace(['link_payment' => ['enabled' => 1, 'transaction_id' => $s->id, 'submitted' => 1]]);
        $this->tx(function () use ($s) { (new DataController())->after_sale_saved(['transaction' => $s]); });
        $this->assertMoney(0, $this->paid($s));
        $this->assertMoney(0, $this->paid($p));
        $this->assertMoney(500, $this->balance($c));
        $this->assertSame('due', $this->status($s));
        $this->assertAdvanceInvariant($c);
        request()->replace([]);
    }

    public function test_add_purchase_hook_saves_links_and_unused_balance()
    {
        $this->assertTrue(Event::hasListeners(PurchaseCreatedOrModified::class), 'the purchase listener is registered');

        $c = $this->makeContact('both');
        $this->payOut($c, [], 400);
        $p = $this->makePurchase($c, 800, 2);
        $s = $this->makeSell($c, 1000, 1);

        request()->merge(['link_payment' => ['enabled' => 1, 'transaction_id' => $p->id, 'submitted' => 1,
            'links' => [['target_id' => $s->id, 'amount' => 100], ['target_id' => 'unused', 'amount' => 250]]]]);
        $this->tx(function () use ($p) { (new SyncPurchaseLinks())->handle(new PurchaseCreatedOrModified($p)); });

        $this->assertMoney(100, TransactionLink::where('source_transaction_id', $p->id)->value('amount'));
        $this->assertMoney(350, $this->paid($p));
        $this->assertMoney(100, $this->paid($s));
        $this->assertMoney(150, $this->balance($c));
        $this->assertSame('partial', $this->status($p));
        $this->assertAdvanceInvariant($c);

        // a purchase that is being deleted is left to the transaction delete hook
        $before = $this->paid($p);
        $this->tx(function () use ($p) { (new SyncPurchaseLinks())->handle(new PurchaseCreatedOrModified($p, true)); });
        $this->assertMoney($before, $this->paid($p));
        request()->replace([]);
    }

    // ---- history -------------------------------------------------------

    public function test_adding_and_editing_a_payment_is_recorded_in_its_history()
    {
        $c = $this->makeContact('both');
        $s1 = $this->makeSell($c, 1000, 2);
        $s2 = $this->makeSell($c, 500, 1);
        $parent = $this->payIn($c, [$s1->id => 400], 400);
        $this->editPay('in', $parent, $c, [$s1->id => 1000, $s2->id => 100], 1500);

        $log = Activity::forSubject($parent)->orderBy('id')->get();
        $this->assertSame(['party_payment_added', 'party_payment_edited'], $log->pluck('description')->all());
        foreach ($log as $a) {
            $this->assertEquals($this->user->id, $a->causer_id, 'who did it is recorded');
        }

        $added = $log[0]->getExtraProperty('snapshot');
        $this->assertMoney(400, $added['amount']);
        $this->assertSame($s1->invoice_no, $added['allocations'][0]['ref']);

        $edited = $log[1];
        $this->assertMoney(400, $edited->getExtraProperty('before')['amount']);
        $now = $edited->getExtraProperty('snapshot');
        $this->assertMoney(1500, $now['amount']);
        $this->assertMoney(1100, $now['allocated']);
        $this->assertMoney(400, $now['unused']);
        $this->assertCount(2, $now['allocations']);

        // a failed edit leaves no entry
        $this->assertFails(function () use ($parent, $c, $s2) { $this->editPay('in', $parent, $c, [$s2->id => 9999], 9999); });
        $this->assertSame(2, Activity::forSubject($parent)->count());
    }
}
