<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentRefund extends Model
{
    public function feePayer(): ?string
    {
        return $this->credit_context['refund_fee_payer'] ?? null;
    }

    public function retainsBookbollFee(): bool
    {
        if (isset($this->credit_context['retain_platform_fee'])) return (bool)$this->credit_context['retain_platform_fee'];
        return $this->requested_for === 'provider' && ((int)($this->policy_version ?? 1) < 2 || (int)$this->policy_version >= 4);
    }

    public function requester() { return $this->belongsTo(User::class, 'requested_by'); }

    protected $guarded = ['id'];
    protected $casts = ['payment_ids'=>'array', 'before'=>'array', 'processor'=>'array', 'synced_at'=>'datetime', 'credit_context'=>'array', 'booking_actions'=>'array'];
}
