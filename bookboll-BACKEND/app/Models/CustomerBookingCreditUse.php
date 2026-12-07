<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerBookingCreditUse extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['amount_minor'=>'integer','native_amount_minor'=>'integer','tender_aud_minor'=>'integer','fee_minor'=>'integer','settlement_minor'=>'integer','settlement_fee_minor'=>'integer','metadata'=>'array'];
    public function credit() { return $this->belongsTo(CustomerBookingCredit::class, 'credit_id'); }
    public function payment() { return $this->belongsTo(Payment::class); }
}
