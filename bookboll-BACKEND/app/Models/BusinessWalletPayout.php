<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BusinessWalletPayout extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['bank_snapshot', 'receipt_path', 'statement_snapshot'];

    protected $casts = ['statement_snapshot'=>'array', 'bank_snapshot' => 'encrypted:array', 'amount_minor' => 'integer', 'paid_at' => 'datetime', 'sandbox_only'=>'boolean'];

    public function wiseTransfer() { return $this->hasOne(ProviderWiseTransfer::class, 'payout_id'); }

    public function wallet()
    {
        return $this->belongsTo(BusinessWallet::class, 'wallet_id');
    }
}
