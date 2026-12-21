<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('transaction_links')) {
            Schema::create('transaction_links', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('business_id')->index();
                $table->unsignedInteger('contact_id')->index();
                // The bill that was being edited when the link was made
                $table->unsignedInteger('source_transaction_id');
                // The open transaction that was ticked in the dialog
                $table->unsignedInteger('target_transaction_id');
                $table->decimal('amount', 22, 4);
                // Paired payment rows (one on each transaction) that carry the link amount
                $table->unsignedInteger('source_payment_id')->nullable()->index();
                $table->unsignedInteger('target_payment_id')->nullable()->index();
                $table->unsignedInteger('created_by')->nullable();
                $table->timestamps();

                $table->unique(['source_transaction_id', 'target_transaction_id'], 'tl_source_target_unique');
                $table->index('target_transaction_id');

                $table->foreign('source_transaction_id')->references('id')->on('transactions')->onDelete('cascade');
                $table->foreign('target_transaction_id')->references('id')->on('transactions')->onDelete('cascade');
            });
        }

        // Mark the module as installed so Ultimate POS module hooks reach it.
        $exists = DB::table('system')->where('key', 'linkpayment_version')->exists();
        if (! $exists) {
            DB::table('system')->insert(['key' => 'linkpayment_version', 'value' => config('linkpayment.module_version', '1.0')]);
        }
    }

    public function down()
    {
        Schema::dropIfExists('transaction_links');
        DB::table('system')->where('key', 'linkpayment_version')->delete();
    }
};
