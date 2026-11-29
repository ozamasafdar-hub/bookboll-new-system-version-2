<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BusinessWalletPayout extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['bank_snapshot', 'receipt_path'];

    protected $casts = ['bank_snapshot' => 'encrypted:array', 'amount_minor' => 'integer', 'paid_at' => 'datetime'];

    public function wallet()
    {
        return $this->belongsTo(BusinessWallet::class, 'wallet_id');
    }
}
