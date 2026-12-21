<?php

namespace Modules\LinkPayment\Http\Controllers;

use Illuminate\Routing\Controller;
use Modules\LinkPayment\Utils\LinkPaymentUtil;

/**
 * Ultimate POS calls methods on this class through ModuleUtil::getModuleData().
 */
class DataController extends Controller
{
    /**
     * Runs inside the sale's DB transaction, on create and on edit.
     */
    public function after_sale_saved($data)
    {
        if (! empty($data['transaction'])) {
            try {
                (new LinkPaymentUtil())->handleBillSave($data['transaction']);
            } catch (\App\Exceptions\PurchaseSellMismatch $e) {
                throw $e;
            } catch (\Exception $e) {
                // the POS screen only shows the message of this exception type
                throw new \App\Exceptions\PurchaseSellMismatch($e->getMessage());
            }
        }

        return null;
    }

    /**
     * Sell return saved (create and edit), inside its DB transaction.
     * The sell return controller only shows the message of PurchaseSellMismatch, so a
     * failed link check is passed on as that exception to reach the user.
     */
    public function after_sales_return($data)
    {
        if (! empty($data['transaction'])) {
            try {
                $util = new LinkPaymentUtil();
                $util->addPurchaseCashPayment($data['transaction']);
                $util->handleBillSave($data['transaction']);
            } catch (\Exception $e) {
                throw new \App\Exceptions\PurchaseSellMismatch($e->getMessage());
            }
        }

        return null;
    }
}
