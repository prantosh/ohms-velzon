<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CashTransfer extends Model
{
    protected $table = 'cash_transfers';

    protected $fillable = [
        'transfer_no',
        'from_user_id',
        'to_user_id',
        'amount',
        'transfer_date',
        'status',
        'return_of_id',
        'note',
        'responded_at',
    ];

    protected $casts = [
        'transfer_date' => 'date:Y-m-d',
        'responded_at' => 'datetime',
        'amount' => 'float',
    ];
}
