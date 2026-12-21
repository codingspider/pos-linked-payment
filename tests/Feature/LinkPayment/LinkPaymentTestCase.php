<?php

namespace Tests\Feature\LinkPayment;

use App\Business;
use App\BusinessLocation;
use App\Contact;
use App\Transaction;
use App\TransactionPayment;
use App\User;
use App\Utils\TransactionUtil;
use Illuminate\Support\Facades\DB;
use Modules\LinkPayment\Utils\LinkPaymentUtil;
use Tests\TestCase;

/**
 * Shared fixtures for the Link Payment tests.
 *
 * The tests run against the real database configured in .env (this project has no separate test
 * database), so everything happens inside database transactions that are rolled back in tearDown().
 * Nothing a test creates is kept. The only thing that may stay is the module's own
 * transaction_unused_uses table, which is created first (a DDL statement cannot be rolled back).
 */
abstract class LinkPaymentTestCase extends TestCase
{
    /** @var Business */
    protected $business;

    protected $location;

    /** @var User */
    protected $user;

    /** @var LinkPaymentUtil */
    protected $util;

    /** @var TransactionUtil */
    protected $tu;

    protected $seq = 0;

    protected $ready = false;

    /** Needs an admin user (all permissions) for the HTTP tests. */
    protected $needAdmin = false;

    protected function setUp(): void
    {
        parent::setUp();

        // DDL first: it commits implicitly, so it must not run inside the test transaction.
        LinkPaymentUtil::unusedReady(true);
        if (! LinkPaymentUtil::isInstalled()) {
            $this->markTestSkipped('The LinkPayment module is not installed in this database.');
        }

        foreach (Business::all() as $b) {
            $loc = BusinessLocation::where('business_id', $b->id)->first();
            $users = User::where('business_id', $b->id)->get();
            $admin = $users->first(function ($u) use ($b) {
                return $u->hasRole('Admin#'.$b->id);
            });
            $user = $this->needAdmin ? $admin : ($admin ?: $users->first());
            if ($loc && $user && $b->currency) {
                $this->business = $b;
                $this->location = $loc;
                $this->user = $user;
                break;
            }
        }
        if (! $this->business) {
            $this->markTestSkipped('No business with a location and '.($this->needAdmin ? 'an admin ' : 'a ').'user was found.');
        }

        $this->actingAs($this->user);
        $currency = $this->business->currency;
        $this->withSession([
            'user' => [
                'id' => $this->user->id,
                'surname' => $this->user->surname,
                'first_name' => $this->user->first_name,
                'last_name' => $this->user->last_name,
                'email' => $this->user->email,
                'business_id' => $this->business->id,
                'language' => $this->user->language,
            ],
            'business' => $this->business,
            'currency' => [
                'id' => $currency->id,
                'code' => $currency->code,
                'symbol' => $currency->symbol,
                'thousand_separator' => $currency->thousand_separator,
                'decimal_separator' => $currency->decimal_separator,
            ],
        ]);
        // helpers such as request()->session() need the store on the request
        request()->setLaravelSession($this->app['session.store']);

        $this->util = new LinkPaymentUtil();
        $this->tu = new TransactionUtil();

        // Two levels: a controller that rolls back on an early error pops one level, never the whole test.
        DB::beginTransaction();
        DB::beginTransaction();
        $this->ready = true;
    }

    protected function tearDown(): void
    {
        if ($this->ready) {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Data builders
    // ------------------------------------------------------------------

    protected function uid()
    {
        return 'LPT'.substr(md5(uniqid('', true)), 0, 8).(++$this->seq);
    }

    protected function makeContact($type = 'both')
    {
        return Contact::create([
            'business_id' => $this->business->id,
            'type' => $type,
            'name' => 'LP Test '.$this->uid(),
            'contact_id' => $this->uid(),
            'mobile' => '0123456789',
            'created_by' => $this->user->id,
            'balance' => 0,
        ]);
    }

    protected function makeBill($contact, $type, $amount, $daysAgo = 1, $status = 'final')
    {
        $data = [
            'business_id' => $this->business->id,
            'location_id' => $this->location->id,
            'type' => $type,
            'status' => $status,
            'payment_status' => 'due',
            'contact_id' => $contact->id,
            'transaction_date' => now()->subDays($daysAgo)->format('Y-m-d H:i:s'),
            'total_before_tax' => $amount,
            'final_total' => $amount,
            'created_by' => $this->user->id,
        ];
        if ($type == 'sell') {
            $data['invoice_no'] = $this->uid();
        } else {
            $data['ref_no'] = $this->uid();
        }

        return Transaction::create($data);
    }

    protected function makeSell($contact, $amount, $daysAgo = 1, $status = 'final')
    {
        return $this->makeBill($contact, 'sell', $amount, $daysAgo, $status);
    }

    protected function makePurchase($contact, $amount, $daysAgo = 1)
    {
        return $this->makeBill($contact, 'purchase', $amount, $daysAgo, 'received');
    }

    /** Run like the controller does: a DB transaction that is rolled back when something throws. */
    protected function tx(callable $fn)
    {
        DB::beginTransaction();
        try {
            $r = $fn();
            DB::commit();

            return $r;
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }

    protected function inputs(array $extra = [])
    {
        return array_merge([
            'method' => 'cash',
            'paid_on' => now()->format('Y-m-d H:i:s'),
            'note' => 'LP test',
        ], $extra);
    }

    /** Save a Payment In ($dir = in) / Payment Out ($dir = out). */
    protected function savePay($dir, $contact, array $allocs, $amount = null, array $extra = [])
    {
        return $this->tx(function () use ($dir, $contact, $allocs, $amount, $extra) {
            return $this->util->savePartyPayment($this->business->id, $contact, $this->inputs($extra), $allocs, $dir, $amount);
        });
    }

    protected function payIn($contact, array $allocs, $amount = null, array $extra = [])
    {
        return $this->savePay('in', $contact, $allocs, $amount, $extra);
    }

    protected function payOut($contact, array $allocs, $amount = null, array $extra = [])
    {
        return $this->savePay('out', $contact, $allocs, $amount, $extra);
    }

    protected function editPay($dir, $parent, $contact, array $allocs, $amount = null, array $extra = [])
    {
        return $this->tx(function () use ($dir, $parent, $contact, $allocs, $amount, $extra) {
            return $this->util->updatePartyPayment($this->business->id, $contact, $parent, $this->inputs($extra), $allocs, $dir, $amount);
        });
    }

    // ------------------------------------------------------------------
    // Readers
    // ------------------------------------------------------------------

    protected function status($t)
    {
        return Transaction::find($t->id)->payment_status;
    }

    protected function paid($t)
    {
        return round((float) TransactionPayment::where('transaction_id', $t->id)->sum('amount'), 4);
    }

    protected function balance($contact)
    {
        return round((float) Contact::find($contact->id)->balance, 4);
    }

    protected function children($parent)
    {
        return TransactionPayment::where('parent_id', $parent->id)->get();
    }

    protected function childSum($parent)
    {
        return round((float) $this->children($parent)->sum('amount'), 4);
    }

    /**
     * What the contact ledger (format 1) shows for the whole period:
     *  running    = credit - debit over every row, the way the ledger adds them up (advance-method rows count 0);
     *               positive = we owe the party (payable), negative = the party owes us (receivable)
     *  balance_due = the "balance due" figure of the ledger summary (receivable positive)
     */
    protected function ledger($contact)
    {
        $d = $this->tu->getLedgerDetails($contact->id, '2000-01-01', '2100-01-01', 'format_1');
        $running = 0;
        foreach ($d['ledger'] as $row) {
            if (($row['payment_method_key'] ?? '') === 'advance') {
                continue;
            }
            $running += (float) ($row['credit'] ?: 0) - (float) ($row['debit'] ?: 0);
        }

        return ['running' => round($running, 4), 'balance_due' => round((float) $d['balance_due'], 4), 'rows' => $d['ledger']];
    }

    protected function assertMoney($expected, $actual, $message = '')
    {
        $this->assertEqualsWithDelta((float) $expected, (float) $actual, 0.005, $message);
    }

    /** The callable must throw, with $needle in the message; its changes are rolled back by tx(). */
    protected function assertFails(callable $fn, $needle = '')
    {
        try {
            $fn();
        } catch (\Exception $e) {
            if ($needle !== '') {
                $this->assertStringContainsString($needle, $e->getMessage());
            }
            $this->assertTrue(true);

            return;
        }
        $this->fail('Expected an exception'.($needle !== '' ? ' containing: '.$needle : '').' but nothing was thrown.');
    }
}
