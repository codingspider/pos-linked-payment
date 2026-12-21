<?php

namespace Modules\LinkPayment\Entities;

use Illuminate\Database\Eloquent\Model;

/**
 * How much of one Payment In / Payment Out (party payment) a sale / purchase
 * took as its unused-balance payment. One row per bill and source payment.
 */
class TransactionUnusedSource extends Model
{
    protected $table = 'transaction_unused_sources';

    protected $guarded = ['id'];

    protected $casts = [
        'amount' => 'float',
    ];
}
