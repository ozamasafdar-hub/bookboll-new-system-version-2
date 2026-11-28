<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class ProviderMemberCharge extends Model {
    protected $guarded=['id'];
    protected $casts=['amount'=>'decimal:2'];
    public function payments() { return $this->hasMany(ProviderMemberPayment::class,'charge_id'); }
}
