<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Modules\LinkPayment\Utils\LinkPaymentUtil;

return new class extends Migration
{
    public function up()
    {
        LinkPaymentUtil::unusedReady(true);
    }

    public function down()
    {
        Schema::dropIfExists('transaction_unused_uses');
    }
};
