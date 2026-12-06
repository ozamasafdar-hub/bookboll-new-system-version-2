<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class ProviderMemberPayment extends Model {
    protected $guarded = ['id'];
    protected $casts = ['amount'=>'decimal:2','reversed_amount'=>'decimal:2','voided_at'=>'datetime','financial_context'=>'array'];
}
