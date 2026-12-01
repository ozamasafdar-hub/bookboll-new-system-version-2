<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentRefund extends Model
{
    public function requester() { return $this->belongsTo(User::class, 'requested_by'); }

    protected $guarded = ['id'];
    protected $casts = ['payment_ids'=>'array', 'before'=>'array', 'processor'=>'array', 'synced_at'=>'datetime'];
}
