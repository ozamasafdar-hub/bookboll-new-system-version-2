<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BookingOnlineCollection extends Model
{
    protected $guarded = [];
    protected $casts = ['context'=>'array','expires_at'=>'datetime','amount_minor'=>'integer','outstanding_minor'=>'integer','fee_minor'=>'integer','fee_rate'=>'float'];
}
