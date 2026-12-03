<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class BusinessWalletEntry extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['metadata' => 'array', 'amount_minor' => 'integer', 'available_at' => 'datetime'];

    public function scopeClearingInMonth(Builder $query, CarbonImmutable $month): Builder
    {
        $start = $month->startOfMonth();
        $storageZone = config('app.timezone');
        return $query->where('available_at', '>=', $start->setTimezone($storageZone))
            ->where('available_at', '<', $start->addMonth()->setTimezone($storageZone));
    }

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
