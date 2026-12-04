<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BookbollTreasuryAccount extends Model
{
    protected $guarded = [];
    protected $hidden = ['bank', 'payout_banks'];
    protected $casts = ['payout_banks'=>'encrypted:array', 'bank'=>'encrypted:array', 'reserve_minor'=>'integer', 'synced_at'=>'datetime'];
    public function entries() { return $this->hasMany(BookbollTreasuryEntry::class, 'account_id'); }
    public function transfers() { return $this->hasMany(BookbollTreasuryTransfer::class, 'account_id'); }
}
