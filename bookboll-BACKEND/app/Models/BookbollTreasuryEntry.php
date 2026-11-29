<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BookbollTreasuryEntry extends Model
{
    protected $guarded = [];
    protected $casts = ['amount_minor'=>'integer', 'metadata'=>'array'];
}
