<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MembershipCollection extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['amount_minor' => 'integer', 'terms' => 'array', 'billing_state' => 'array', 'expires_at'=>'datetime'];

    public function scopeForPeriod($query, int $id) {
        return $query->where(fn($q) => $q->where('charge_id',$id)->orWhereJsonContains('terms->period_ids',$id));
    }
}
