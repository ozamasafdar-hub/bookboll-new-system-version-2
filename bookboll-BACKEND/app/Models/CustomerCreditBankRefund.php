<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class CustomerCreditBankRefund extends Model {
    protected $guarded=['id'];
    protected $casts=['amount_minor'=>'integer','backing_minor'=>'integer','processor'=>'array'];
    public function credit() { return $this->belongsTo(CustomerBookingCredit::class,'credit_id'); }
}
