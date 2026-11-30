<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProviderWiseTransfer extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['bank_snapshot', 'quote', 'request_key'];
    protected $casts = ['bank_snapshot'=>'encrypted:array', 'quote'=>'array', 'history'=>'array',
        'debit_minor'=>'integer', 'fee_minor'=>'integer', 'target_minor'=>'integer',
        'profile_id'=>'integer', 'balance_id'=>'integer', 'recipient_id'=>'integer',
        'expires_at'=>'datetime', 'submitted_at'=>'datetime', 'funding_attempted_at'=>'datetime', 'sent_at'=>'datetime', 'synced_at'=>'datetime'];

    public function payout() { return $this->belongsTo(BusinessWalletPayout::class); }
}
