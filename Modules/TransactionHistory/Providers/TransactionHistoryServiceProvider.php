<?php

namespace Modules\TransactionHistory\Providers;

use App\PurchaseLine;
use App\Transaction;
use App\TransactionPayment;
use App\TransactionSellLine;
use Illuminate\Support\ServiceProvider;
use Modules\TransactionHistory\Http\Middleware\RecordTransactionHistory;
use Modules\TransactionHistory\Utils\HistoryRecorder as H;

class TransactionHistoryServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->mergeConfigFrom(__DIR__.'/../Config/config.php', 'transactionhistory');
    }

    public function boot()
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'transactionhistory');
        $this->loadTranslationsFrom(__DIR__.'/../Resources/lang', 'transactionhistory');
        $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');

        $this->app['router']->pushMiddlewareToGroup('web', RecordTransactionHistory::class);

        // "Before" snapshots: taken the first time anything of a transaction is about to change.
        Transaction::created(fn ($t) => H::created($t->id));
        Transaction::updating(fn ($t) => H::touch($t->id));
        Transaction::deleting(fn ($t) => H::deleting($t->id));

        $touch_child = function ($m) {
            H::touch($m->getOriginal('transaction_id') ?: $m->transaction_id);
            if ($m->isDirty('transaction_id') && $m->transaction_id) {
                H::touch($m->transaction_id);
            }
        };
        foreach ([TransactionPayment::class, TransactionSellLine::class, PurchaseLine::class] as $model) {
            $model::creating($touch_child);
            $model::updating($touch_child);
            $model::deleting($touch_child);
        }
    }
}
