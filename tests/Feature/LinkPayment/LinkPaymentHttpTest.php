<?php

namespace Tests\Feature\LinkPayment;

use App\Contact;
use App\TransactionPayment;
use Spatie\Activitylog\Models\Activity;

/**
 * The Payment In / Payment Out pages as the browser uses them: list page and its table data, the add / edit
 * modal, saving, editing and the history window. Needs an admin user (all permissions) in the database.
 *
 * Run:  php artisan test --filter=LinkPaymentHttpTest
 */
class LinkPaymentHttpTest extends LinkPaymentTestCase
{
    protected $needAdmin = true;

    protected function setUp(): void
    {
        parent::setUp();
        // some pages read the client address, which a test request does not have
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
        // the app layout reads $_SERVER directly
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
    }

    /** withHeaders() sticks to later requests, so every call starts clean and then marks itself as ajax. */
    protected function ajax()
    {
        return $this->flushHeaders()->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);
    }

    /** Ids of the payments a list shows (read from the Edit link of each row). */
    protected function listIds($dir, $search)
    {
        $ids = [];
        foreach ($this->listRows($dir, $search)['data'] as $row) {
            if (preg_match('#/payment-(?:in|out)/(\d+)/edit#', $row['action'], $m)) {
                $ids[] = (int) $m[1];
            }
        }

        return $ids;
    }

    protected function paidOn()
    {
        return $this->tu->format_date(now()->format('Y-m-d H:i:s'), true);
    }

    /** DataTables request, the same columns the page script declares. */
    protected function tableQuery($search = '')
    {
        $cols = [
            ['paid_on', 'transaction_payments.paid_on', true, true],
            ['payment_ref_no', 'transaction_payments.payment_ref_no', true, true],
            ['contact_name', 'contact_name', true, true],
            ['method', 'transaction_payments.method', true, true],
            ['amount', 'transaction_payments.amount', false, true],
            ['allocated', 'allocated', false, true],
            ['unused', 'unused', false, true],
            ['linked_refs', 'linked_refs', false, true],
            ['note', 'transaction_payments.note', true, true],
            ['added_by', 'added_by', false, true],
            ['edited_by', 'edited_by', false, true],
            ['action', 'action', false, false],
        ];
        $columns = [];
        foreach ($cols as $c) {
            $columns[] = ['data' => $c[0], 'name' => $c[1], 'searchable' => $c[2] ? 'true' : 'false', 'orderable' => $c[3] ? 'true' : 'false',
                'search' => ['value' => '', 'regex' => 'false']];
        }

        return ['draw' => 1, 'start' => 0, 'length' => 100, 'columns' => $columns,
            'order' => [['column' => 0, 'dir' => 'desc']], 'search' => ['value' => $search, 'regex' => 'false']];
    }

    protected function listRows($dir, $search)
    {
        $res = $this->ajax()->getJson(route('linkpayment.payment_'.$dir.'_list', $this->tableQuery($search)));
        $res->assertStatus(200);

        return $res->json();
    }

    protected function userName()
    {
        return trim($this->user->first_name.' '.$this->user->last_name);
    }

    // ---- pages ---------------------------------------------------------

    public function test_menu_entries_open_the_list_pages()
    {
        $this->assertStringEndsWith('link-payment/payment-in/list', route('linkpayment.payment_in_list'));
        $this->assertStringEndsWith('link-payment/payment-out/list', route('linkpayment.payment_out_list'));

        $res = $this->get(route('linkpayment.payment_in_list'));
        $res->assertStatus(200);
        $res->assertSee('payment_party_table', false);
        $res->assertSee('link-payment/payment-in/list', false);     // the sidebar entries point to the pages
        $res->assertSee('link-payment/payment-out/list', false);

        $this->get(route('linkpayment.payment_out_list'))->assertStatus(200)->assertSee('payment_party_table', false);
    }

    public function test_list_shows_only_payment_in_records_with_who_added_them()
    {
        $c = $this->makeContact('both');
        $s1 = $this->makeSell($c, 1000, 2);
        $p1 = $this->makePurchase($c, 800, 1);
        $in = $this->payIn($c, [$s1->id => 1000], 1500);
        $out = $this->payOut($c, [$p1->id => 300], 300);

        $json = $this->listRows('in', $in->payment_ref_no);
        $this->assertSame(1, $json['recordsFiltered']);
        $row = $json['data'][0];
        $this->assertSame($in->payment_ref_no, $row['payment_ref_no']);
        $this->assertSame($c->name, $row['contact_name']);
        $this->assertStringContainsString($s1->invoice_no, $row['linked_refs']);
        $this->assertStringContainsString('data-orig-value="1500"', $row['amount']);
        $this->assertStringContainsString('data-orig-value="1000"', $row['allocated']);
        $this->assertStringContainsString('data-orig-value="500"', $row['unused']);
        $this->assertSame($this->userName(), $row['added_by']);
        $this->assertSame('', $row['edited_by']);
        $this->assertStringContainsString('link-payment/payment-in/'.$in->id.'/edit', $row['action']);
        $this->assertStringContainsString('link-payment/payment-in/'.$in->id.'/history', $row['action']);

        // each list only has its own kind
        // (payment numbers can repeat between the two kinds, so the rows are told apart by id)
        $this->assertSame([$in->id], $this->listIds('in', $c->name));
        $dbg = \App\TransactionPayment::find($out->id);
        $this->assertSame([$out->id], $this->listIds('out', $c->name),
            'out row: '.json_encode($dbg ? $dbg->only(['id', 'payment_type', 'is_advance', 'is_return', 'transaction_id', 'parent_id', 'payment_for', 'business_id']) : null)
            .' list: '.json_encode($this->listRows('out', ''))
            .' contact: '.json_encode(['id' => $c->id, 'type' => $c->type]));
        // the per-invoice child payments are not listed
        $this->assertNotContains($this->children($in)->first()->id, $this->listIds('in', $c->name));

        // search by party name
        $this->assertGreaterThanOrEqual(1, $this->listRows('in', $c->name)['recordsFiltered']);
    }

    public function test_list_shows_who_edited_last()
    {
        $c = $this->makeContact('both');
        $s1 = $this->makeSell($c, 1000, 2);
        $in = $this->payIn($c, [$s1->id => 400], 400);
        $this->editPay('in', $in, $c, [$s1->id => 700], 700);

        $row = $this->listRows('in', $in->payment_ref_no)['data'][0];
        $this->assertSame($this->userName(), $row['edited_by']);
        $this->assertStringContainsString('data-orig-value="700"', $row['amount']);
    }

    // ---- add / edit modal ----------------------------------------------

    public function test_edit_modal_opens_with_the_saved_payment()
    {
        $c = $this->makeContact('both');
        $s1 = $this->makeSell($c, 1000, 2);
        $in = $this->payIn($c, [$s1->id => 600], 2000, ['note' => 'my saved note']);

        $res = $this->ajax()->get(url('link-payment/payment-in/'.$in->id.'/edit'));
        $res->assertStatus(200);
        $res->assertSee($c->name);
        $res->assertSee('my saved note');
        $res->assertSee('value="PUT"', false);
        $res->assertSee('link-payment/payment-in/'.$in->id, false);
        $res->assertSee('name="contact_id" value="'.$c->id.'"', false);
        $res->assertSee('id="pi_amount"', false);

        // not as a page, and not for a payment of the other kind
        $this->flushHeaders()->get(url('link-payment/payment-in/'.$in->id.'/edit'))->assertStatus(302);
        $this->ajax()->get(url('link-payment/payment-out/'.$in->id.'/edit'))->assertStatus(404);
    }

    public function test_invoice_rows_of_the_modal_include_the_payments_own_amounts_when_editing()
    {
        $c = $this->makeContact('both');
        $s1 = $this->makeSell($c, 1000, 2);
        $in = $this->payIn($c, [$s1->id => 600], 2000);

        $fresh = $this->ajax()->getJson(url('link-payment/payment-in/invoices?contact_id='.$c->id))->assertStatus(200)->json();
        $this->assertTrue($fresh['success']);
        $this->assertCount(1, $fresh['rows']);
        $this->assertMoney(400, $fresh['rows'][0]['available']);

        $edit = $this->ajax()->getJson(url('link-payment/payment-in/invoices?contact_id='.$c->id.'&payment_id='.$in->id))->json();
        $this->assertMoney(1000, $edit['rows'][0]['available']);
        $this->assertMoney(600, $edit['rows'][0]['linked']);

        // the party search of the add modal finds a "both" party
        $found = $this->ajax()->getJson(url('link-payment/payment-in/contacts?q='.urlencode($c->name)))->assertStatus(200)->json();
        $this->assertContains($c->id, array_column($found, 'id'));
    }

    // ---- saving / editing through the controller ----------------------

    public function test_add_payment_in_through_the_form_endpoint()
    {
        $c = $this->makeContact('both');
        $s1 = $this->makeSell($c, 1000, 2);

        $res = $this->ajax()->postJson(url('link-payment/payment-in'), [
            'contact_id' => $c->id, 'method' => 'cash', 'paid_on' => $this->paidOn(), 'amount' => '1500',
            'payments' => [$s1->id => '1000'], 'note' => 'via form',
        ]);
        $res->assertStatus(200)->assertJson(['success' => true]);

        $in = TransactionPayment::where('payment_for', $c->id)->whereNull('transaction_id')->whereNull('parent_id')->first();
        $this->assertNotNull($in);
        $this->assertMoney(1500, $in->amount);
        $this->assertSame('via form', $in->note);
        $this->assertMoney(1000, $this->childSum($in));
        $this->assertSame('paid', $this->status($s1));
        $this->assertMoney(500, $this->balance($c));
        $this->assertSame(1, Activity::forSubject($in)->where('description', 'party_payment_added')->count());

        // an over-allocation is refused with a message and nothing is saved
        $before = TransactionPayment::where('payment_for', $c->id)->count();
        $bad = $this->ajax()->postJson(url('link-payment/payment-in'), [
            'contact_id' => $c->id, 'method' => 'cash', 'paid_on' => $this->paidOn(), 'amount' => '5000', 'payments' => [$s1->id => '999'],
        ]);
        $bad->assertStatus(200)->assertJson(['success' => false]);
        $this->assertSame($before, TransactionPayment::where('payment_for', $c->id)->count());
    }

    public function test_edit_payment_in_through_the_form_endpoint()
    {
        // First, before any data exists: an unknown payment id is refused. (The controller rolls back on this early
        // error, which pops one transaction level, so nothing may have been created yet.)
        $this->ajax()->putJson(url('link-payment/payment-in/999999999'), ['contact_id' => 1, 'method' => 'cash', 'amount' => '10'])
            ->assertStatus(200)->assertJson(['success' => false]);

        $c = $this->makeContact('both');
        $s1 = $this->makeSell($c, 1000, 3);
        $s2 = $this->makeSell($c, 500, 2);
        $in = $this->payIn($c, [$s1->id => 1000], 1000);

        $res = $this->ajax()->putJson(url('link-payment/payment-in/'.$in->id), [
            'contact_id' => $c->id, 'method' => 'cash', 'paid_on' => $this->paidOn(), 'amount' => '1800',
            'payments' => [$s1->id => '1000', $s2->id => '500'], 'note' => 'edited via form',
        ]);
        $res->assertStatus(200)->assertJson(['success' => true, 'msg' => __('linkpayment::lang.pl_updated')]);

        $in = TransactionPayment::find($in->id);
        $this->assertMoney(1800, $in->amount);
        $this->assertSame('edited via form', $in->note);
        $this->assertCount(2, $this->children($in));
        $this->assertSame('paid', $this->status($s2));
        $this->assertMoney(300, $this->balance($c), 'unused 300 = 1800 - 1500');
        $this->assertSame(1, Activity::forSubject($in)->where('description', 'party_payment_edited')->count());

        // refused edit: message, nothing changed
        $bad = $this->ajax()->putJson(url('link-payment/payment-in/'.$in->id), [
            'contact_id' => $c->id, 'method' => 'cash', 'paid_on' => $this->paidOn(), 'amount' => '9000', 'payments' => [$s2->id => '9000'],
        ]);
        $bad->assertStatus(200)->assertJson(['success' => false]);
        $this->assertMoney(1800, TransactionPayment::find($in->id)->amount);
        $this->assertCount(2, $this->children($in));
        $this->assertMoney(300, $this->balance($c));
    }

    public function test_add_and_edit_payment_out_through_the_form_endpoints()
    {
        $c = $this->makeContact('both');
        $p1 = $this->makePurchase($c, 800, 3);
        $p2 = $this->makePurchase($c, 200, 2);

        $this->ajax()->postJson(url('link-payment/payment-out'), [
            'contact_id' => $c->id, 'method' => 'cash', 'paid_on' => $this->paidOn(), 'amount' => '500', 'payments' => [$p1->id => '500'],
        ])->assertStatus(200)->assertJson(['success' => true]);
        $out = TransactionPayment::where('payment_for', $c->id)->whereNull('transaction_id')->whereNull('parent_id')->first();
        $this->assertSame('debit', $out->payment_type);
        $this->assertSame('partial', $this->status($p1));

        $this->ajax()->get(url('link-payment/payment-out/'.$out->id.'/edit'))->assertStatus(200)->assertSee($c->name);
        $this->ajax()->putJson(url('link-payment/payment-out/'.$out->id), [
            'contact_id' => $c->id, 'method' => 'cash', 'paid_on' => $this->paidOn(), 'amount' => '1100',
            'payments' => [$p1->id => '800', $p2->id => '200'],
        ])->assertStatus(200)->assertJson(['success' => true]);
        $this->assertSame('paid', $this->status($p1));
        $this->assertSame('paid', $this->status($p2));
        $this->assertMoney(100, $this->balance($c));
        $this->assertMoney(-100, $this->ledger($c)['running']);
        $this->assertSame([$out->id], $this->listIds('out', $c->name));
    }

    // ---- history window -------------------------------------------------

    public function test_history_window_lists_who_added_and_edited()
    {
        $c = $this->makeContact('both');
        $s1 = $this->makeSell($c, 1000, 2);
        $in = $this->payIn($c, [$s1->id => 400], 400);
        $this->editPay('in', $in, $c, [$s1->id => 700], 900);

        $res = $this->ajax()->get(url('link-payment/payment-in/'.$in->id.'/history'));
        $res->assertStatus(200);
        $res->assertSee($in->payment_ref_no);
        $res->assertSee(__('linkpayment::lang.pl_hist_added'));
        $res->assertSee(__('linkpayment::lang.pl_hist_edited'));
        $res->assertSee($s1->invoice_no);                 // the invoice line of the edit (400 -> 700)
        if ($this->userName() !== '') {
            $res->assertSee($this->userName());
        }
    }

    public function test_history_window_shows_the_linked_invoices_as_a_table()
    {
        $c = $this->makeContact('both');
        $s1 = $this->makeSell($c, 1000, 2);
        $s2 = $this->makeSell($c, 900, 1);
        $in = $this->payIn($c, [$s1->id => 400], 1500);                       // 400 applied, 1100 unused
        $this->tx(function () use ($s2, $in) { $this->util->saveLinks($s2, [], [$in->id => 300]); });   // a sale takes 300 of it

        $res = $this->ajax()->get(url('link-payment/payment-in/'.$in->id.'/history'));
        $res->assertStatus(200);
        $res->assertSee(__('linkpayment::lang.pl_hist_current'));
        $res->assertSee($s1->invoice_no);
        $res->assertSee($s2->invoice_no);
        $res->assertSee(__('linkpayment::lang.pl_hist_linked'));              // the log entry for the sale
        $res->assertSee(__('linkpayment::lang.pl_hist_via_unused'));
        $res->assertSee(__('linkpayment::lang.pl_hist_total'));
        $res->assertSee($this->tu->num_f(900, true), false);                  // the invoice total of the second sale
        $res->assertSee($this->tu->num_f(300, true), false);                  // what it took
    }

    public function test_history_window_for_a_payment_saved_before_history_existed()
    {
        $c = $this->makeContact('both');
        $s1 = $this->makeSell($c, 1000, 2);
        $in = $this->payIn($c, [$s1->id => 400], 400);
        Activity::forSubject($in)->delete();

        $res = $this->ajax()->get(url('link-payment/payment-in/'.$in->id.'/history'));
        $res->assertStatus(200);
        $res->assertSee(__('linkpayment::lang.pl_hist_added'));
        $res->assertSee(__('linkpayment::lang.pl_hist_none'));
    }

    public function test_history_window_is_not_available_for_another_kind_of_payment()
    {
        $c = $this->makeContact('both');
        $s1 = $this->makeSell($c, 1000, 2);
        $in = $this->payIn($c, [$s1->id => 400], 400);
        $this->ajax()->get(url('link-payment/payment-out/'.$in->id.'/history'))->assertStatus(404);
    }
}
