<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BusinessWalletDebt extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['amount_minor' => 'integer', 'conversion' => 'array', 'converted_at' => 'datetime'];

    public function booking()
    {
        return $this->belongsTo(Booking::class);
    }
}
