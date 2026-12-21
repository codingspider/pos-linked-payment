<?php

namespace Modules\TransactionHistory\Entities;

use Illuminate\Database\Eloquent\Model;

class TransactionHistory extends Model
{
    protected $table = 'transaction_histories';

    protected $guarded = ['id'];

    public $timestamps = false;

    protected $casts = ['changes' => 'array', 'created_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(\App\User::class, 'user_id');
    }
}
