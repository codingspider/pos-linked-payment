<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('transaction_histories')) {
            Schema::create('transaction_histories', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('business_id')->index();
                // no FK: history must survive when the transaction is deleted
                $table->unsignedInteger('transaction_id')->index();
                $table->string('transaction_type', 50)->nullable();
                $table->string('ref_no')->nullable();
                $table->string('action', 50);
                $table->longText('changes')->nullable();
                $table->unsignedInteger('user_id')->nullable();
                $table->string('ip_address', 64)->nullable();
                $table->string('source')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        foreach (['transactionhistory_version' => '1.0', 'transactionhistory_installed_at' => date('Y-m-d H:i:s')] as $k => $v) {
            if (! DB::table('system')->where('key', $k)->exists()) {
                DB::table('system')->insert(['key' => $k, 'value' => $v]);
            }
        }
    }

    public function down()
    {
        Schema::dropIfExists('transaction_histories');
        DB::table('system')->whereIn('key', ['transactionhistory_version', 'transactionhistory_installed_at'])->delete();
    }
};
