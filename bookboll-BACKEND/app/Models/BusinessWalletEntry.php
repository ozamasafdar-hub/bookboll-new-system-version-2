<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BusinessWalletEntry extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['metadata' => 'array', 'amount_minor' => 'integer', 'available_at' => 'datetime'];

    public function wallet()
    {
        return $this->belongsTo(BusinessWallet::class, 'wallet_id');
    }

    public function booking()
    {
        return $this->belongsTo(Booking::class);
    }

    public function payment()
    {
        return $this->belongsTo(Payment::class);
    }
}
