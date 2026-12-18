<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerBookingCredit extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['amount_minor'=>'integer', 'native_amount_minor'=>'integer', 'available_at'=>'datetime', 'revoked_at'=>'datetime', 'blocked_at'=>'datetime', 'metadata'=>'array'];
    public function payment() { return $this->belongsTo(Payment::class); }
    public function refund() { return $this->belongsTo(PaymentRefund::class, 'refund_id'); }

    /** A portion has its own decision. A legacy receipt still needs the original payment link. */
    public function linkedRefund(): ?PaymentRefund
    {
        $payment = $this->payment;
        if (!$this->portion) return $payment?->paymentRefund;
        $refund = $this->refund;
        return $payment && $refund && !$payment->payment_refund_id && $payment->status === 'paid'
            && $refund->source_payment_id == $payment->id && $refund->charge_id === $payment->charge_id
            && $refund->portion == $this->portion && $refund->amount_minor == $this->native_amount_minor
            && $refund->currency === $this->native_currency
            && $this->portion <= ($payment->financial_context['partial_refund']['loss_minor'] ?? 0)
            && $refund->status === 'succeeded' && $refund->delivery_method === 'bookboll_credit'
            ? $refund : null;
    }

    public function game() { return $this->belongsTo(HostedGame::class, 'game_id')->withoutGlobalScope('published'); }
    public function request() { return $this->belongsTo(GameJoinRequest::class, 'request_id'); }
    public function uses() { return $this->hasMany(CustomerBookingCreditUse::class, 'credit_id'); }
    public function bankRefunds() { return $this->hasMany(CustomerCreditBankRefund::class, 'credit_id'); }
}
