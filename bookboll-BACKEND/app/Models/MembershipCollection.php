<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MembershipCollection extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['amount_minor' => 'integer', 'terms' => 'array', 'billing_state' => 'array'];
}
