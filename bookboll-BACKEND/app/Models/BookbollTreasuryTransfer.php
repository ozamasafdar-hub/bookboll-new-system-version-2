<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BookbollTreasuryTransfer extends Model
{
    protected $guarded = [];
    protected $hidden = ['bank_snapshot', 'quote'];
    protected $casts = ['bank_snapshot'=>'encrypted:array', 'quote'=>'array', 'history'=>'array', 'exchange_rate'=>'decimal:10', 'expires_at'=>'datetime', 'sent_at'=>'datetime', 'debit_minor'=>'integer', 'fee_minor'=>'integer', 'target_minor'=>'integer', 'returned_minor'=>'integer'];
    protected $appends = ['funding_action'];

    public function getFundingActionAttribute(): ?string
    {
        if (!$this->external_id || $this->status !== 'processing') return null;
        $state = $this->quote['wise_status'] ?? null;
        if ($state !== null && $state !== 'incoming_payment_waiting') return null;
        if ($this->quote['funding_approval_required'] ?? false) return 'authorize';
        return $state === 'incoming_payment_waiting' ? 'review' : null;
    }

    public function account() { return $this->belongsTo(BookbollTreasuryAccount::class, 'account_id'); }
}
