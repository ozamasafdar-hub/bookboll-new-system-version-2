<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

class BusinessWallet extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['bank_details'];

    protected $casts = ['bank_details' => 'encrypted:array', 'auto_payout' => 'boolean', 'bank_updated_at' => 'datetime'];

    public function business()
    {
        return $this->belongsTo(Business::class);
    }

    public function nextPayoutMonth(): CarbonImmutable
    {
        return CarbonImmutable::now($this->timezone)->startOfMonth()->addMonth();
    }

    public function entries()
    {
        return $this->hasMany(BusinessWalletEntry::class, 'wallet_id');
    }

    public function payouts()
    {
        return $this->hasMany(BusinessWalletPayout::class, 'wallet_id');
    }
}
