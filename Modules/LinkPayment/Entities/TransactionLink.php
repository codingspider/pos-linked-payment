<?php

namespace Modules\LinkPayment\Entities;

use App\Transaction;
use Illuminate\Database\Eloquent\Model;

class TransactionLink extends Model
{
    protected $table = 'transaction_links';

    protected $guarded = ['id'];

    protected $casts = [
        'amount' => 'float',
    ];

    public function source()
    {
        return $this->belongsTo(Transaction::class, 'source_transaction_id');
    }

    public function target()
    {
        return $this->belongsTo(Transaction::class, 'target_transaction_id');
    }

    /**
     * Id of the transaction on the other side of the link, seen from $transaction_id.
     */
    public function otherTransactionId($transaction_id)
    {
        return (int) $this->source_transaction_id === (int) $transaction_id
            ? (int) $this->target_transaction_id
            : (int) $this->source_transaction_id;
    }
}
