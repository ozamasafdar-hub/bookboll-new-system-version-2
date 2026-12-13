<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerBookingCredit extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['amount_minor'=>'integer', 'native_amount_minor'=>'integer', 'available_at'=>'datetime', 'revoked_at'=>'datetime', 'blocked_at'=>'datetime', 'metadata'=>'array'];
    public function payment() { return $this->belongsTo(Payment::class); }
    public function game() { return $this->belongsTo(HostedGame::class, 'game_id')->withoutGlobalScope('published'); }
    public function request() { return $this->belongsTo(GameJoinRequest::class, 'request_id'); }
    public function uses() { return $this->hasMany(CustomerBookingCreditUse::class, 'credit_id'); }
    public function bankRefunds() { return $this->hasMany(CustomerCreditBankRefund::class, 'credit_id'); }
}
