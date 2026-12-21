<?php

namespace Modules\LinkPayment\Entities;

use Illuminate\Database\Eloquent\Model;

/**
 * Part of a party's unused (advance) balance that a sale / purchase has
 * consumed through Link Payment. The money itself is carried by one payment
 * row (method "advance") on the bill.
 */
class TransactionUnusedUse extends Model
{
    protected $table = 'transaction_unused_uses';

    protected $guarded = ['id'];

    protected $casts = [
        'amount' => 'float',
    ];
}
