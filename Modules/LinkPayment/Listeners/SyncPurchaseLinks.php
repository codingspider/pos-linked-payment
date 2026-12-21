<?php

namespace Modules\LinkPayment\Listeners;

use App\Events\PurchaseCreatedOrModified;
use Modules\LinkPayment\Utils\LinkPaymentUtil;

class SyncPurchaseLinks
{
    public function handle(PurchaseCreatedOrModified $event)
    {
        if (! empty($event->isDeleted)) {
            return; // cleanup already happened in the Transaction "deleting" hook
        }

        $util = new LinkPaymentUtil();
        $util->addPurchaseCashPayment($event->transaction);
        $util->handleBillSave($event->transaction);
    }
}
