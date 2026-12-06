<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class FinancialContract extends Model {
    public $timestamps=false;
    protected $guarded=['id'];
    protected $casts=['snapshot'=>'array','created_at'=>'datetime'];
    public function assignments(){return $this->hasMany(FinancialContractAssignment::class,'contract_id');}
    protected static function booted(): void {static::updating(fn()=>throw new \LogicException('Original contract ownership is immutable.'));static::deleting(fn()=>throw new \LogicException('Contract ownership cannot be deleted.'));}
}
