<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BookbollTreasuryAccount extends Model
{
    protected $guarded = [];
    protected $hidden = ['bank', 'payout_banks', 'credit_reserve_percent'];
    protected $casts = ['payout_banks'=>'encrypted:array', 'bank'=>'encrypted:array', 'reserve_minor'=>'integer', 'synced_at'=>'datetime'];
    public function entries() { return $this->hasMany(BookbollTreasuryEntry::class, 'account_id'); }
    public function cashEntries()
    {
        $entries = $this->entries();
        if ($this->mode === 'recorded') {
            $entries->where(fn ($q) => $q
                ->where(fn ($q) => $q->whereIn('type', ['wise_deposit_share','wise_reversal_share','system_fee_collection','system_fee_reversal'])->whereNotNull('wise_deposit_id')->whereNotNull('payment_id'))
                ->orWhere(fn ($q) => $q->where('type','stripe_fx_adjustment')->whereNotNull('payment_id')->where(fn($q)=>$q->where('amount_minor','<',0)->orWhereNotNull('wise_deposit_id')))
                ->orWhere(fn ($q) => $q->where('type', 'stripe_dispute_fee')->whereNotNull('payment_id')->whereNotNull('metadata->dispute_fee_id'))
                ->orWhere(fn ($q) => $q->whereIn('type', ['bank_transfer','transfer_fee','transfer_return'])->whereNotNull('transfer_id')));
        }
        return $entries;
    }

    public function transfers() { return $this->hasMany(BookbollTreasuryTransfer::class, 'account_id'); }
}
