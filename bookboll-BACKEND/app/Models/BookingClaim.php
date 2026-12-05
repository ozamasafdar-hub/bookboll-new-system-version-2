<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class BookingClaim extends Model {
    protected $guarded = ['id'];
    protected $hidden = ['token_hash'];
    protected $casts = ['expires_at'=>'datetime', 'claimed_at'=>'datetime'];
    public function booking() { return $this->belongsTo(Booking::class); }
}
