<?php

namespace Modules\LinkPayment\Providers;

use App\Events\PurchaseCreatedOrModified;
use App\Events\TransactionPaymentDeleted;
use App\Events\TransactionPaymentUpdated;
use App\Transaction;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\LinkPayment\Http\Middleware\InjectLinkPaymentUi;
use Modules\LinkPayment\Listeners\SyncPurchaseLinks;
use Modules\LinkPayment\Utils\LinkPaymentUtil;

class LinkPaymentServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->mergeConfigFrom(__DIR__.'/../Config/config.php', 'linkpayment');
    }

    public function boot()
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'linkpayment');
        $this->loadTranslationsFrom(__DIR__.'/../Resources/lang', 'linkpayment');
        $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');

        // Show the Link Payment button on the purchase / sell forms.
        $this->app['router']->pushMiddlewareToGroup('web', InjectLinkPaymentUi::class);

        // Purchases: save links inside the purchase's DB transaction.
        // (Sales use the after_sale_saved hook in DataController.)
        Event::listen(PurchaseCreatedOrModified::class, SyncPurchaseLinks::class);

        // Expenses for a party: Add payment box + links, inside the expense's DB transaction.
        Event::listen(\App\Events\ExpenseCreatedOrModified::class, function ($event) {
            if (! empty($event->isDeleted) || empty($event->expense) || $event->expense->type !== 'expense') {
                return;
            }
            $util = new LinkPaymentUtil();
            $util->addPurchaseCashPayment($event->expense);
            $util->handleBillSave($event->expense);
        });

        // Keep both sides consistent when a payment row or a transaction is removed elsewhere.
        Event::listen(TransactionPaymentDeleted::class, function ($event) {
            (new LinkPaymentUtil())->onPaymentDeleted($event->transactionPayment);
        });
        Event::listen(TransactionPaymentUpdated::class, function ($event) {
            (new LinkPaymentUtil())->onPaymentUpdated($event->transactionPayment);
        });
        // Purchase returns: save links inside the return's DB transaction (core has no hook there).
        Transaction::saved(function ($transaction) {
            if ($transaction->type === 'purchase_return') {
                (new LinkPaymentUtil())->onPurchaseReturnSaved($transaction);
            }
        });
        // a deleted Payment In / Out loses its links with the other side's payments (both get their unused back)
        \App\TransactionPayment::deleting(function ($payment) {
            if (empty($payment->transaction_id) && empty($payment->parent_id)) {
                (new LinkPaymentUtil())->removeOffsets($payment);
            }
        });
        Transaction::deleting(function ($transaction) {
            (new LinkPaymentUtil())->onTransactionDeleting($transaction);
        });
    }
}
