<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class BusinessWalletEntry extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['metadata' => 'array', 'amount_minor' => 'integer', 'available_at' => 'datetime', 'stripe_settlement_required'=>'boolean'];

    public function scopeReleasedBy(Builder $query, $cutoff): Builder
    {
        $cutoff = CarbonImmutable::parse($cutoff)->setTimezone(config('app.timezone'));
        return $query->where(function ($q) use ($cutoff) {
            $q->where(fn ($local) => $local->where('stripe_settlement_required', false)->where('available_at', '<=', $cutoff))
                ->orWhere(fn ($stripe) => $stripe->where('stripe_settlement_required', true)
                    ->where(fn ($hold) => $hold->whereNotIn('type',['booking_credit_payment','booking_credit_return'])->orWhere('available_at','<=',$cutoff))
                    ->where('business_wallet_entries.created_at', '<=', $cutoff)
                    ->whereExists(\App\Services\StripeWalletAvailability::releaseQuery($cutoff)));
        });
    }

    public function scopeProcessingAt(Builder $query, $cutoff): Builder
    {
        $cutoff = CarbonImmutable::parse($cutoff)->setTimezone(config('app.timezone'));
        return $query->where(function ($q) use ($cutoff) {
            $q->where(fn ($local) => $local->where('stripe_settlement_required', false)->where('available_at', '>', $cutoff))
                ->orWhere(fn ($stripe) => $stripe->where('stripe_settlement_required', true)->where(function ($pending) use ($cutoff) {
                    $pending->where('business_wallet_entries.created_at', '>', $cutoff)
                        ->orWhere(fn ($hold) => $hold->whereIn('type',['booking_credit_payment','booking_credit_return'])->where('available_at','>',$cutoff))
                        ->orWhereNotExists(\App\Services\StripeWalletAvailability::releaseQuery($cutoff));
                }));
        });
    }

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
