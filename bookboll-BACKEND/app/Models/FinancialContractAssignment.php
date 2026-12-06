<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class FinancialContractAssignment extends Model {
    public $timestamps=false;
    protected $guarded=['id'];
    protected $casts=['terms'=>'array','effective_at'=>'datetime','created_at'=>'datetime'];
    protected static function booted(): void {static::updating(fn()=>throw new \LogicException('Contract assignments are append-only.'));static::deleting(fn()=>throw new \LogicException('Contract assignments cannot be deleted.'));}
}
