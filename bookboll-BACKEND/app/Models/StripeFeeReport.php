<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StripeFeeReport extends Model
{
    protected $guarded = ['id'];
    protected function casts(): array { return ['extracted_rows'=>'array', 'livemode'=>'boolean', 'checked_at'=>'datetime']; }
}
