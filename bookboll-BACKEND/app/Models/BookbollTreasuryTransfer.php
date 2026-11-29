<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BookbollTreasuryTransfer extends Model
{
    protected $guarded = [];
    protected $hidden = ['bank_snapshot', 'quote'];
    protected $casts = ['bank_snapshot'=>'encrypted:array', 'quote'=>'array', 'history'=>'array', 'expires_at'=>'datetime', 'sent_at'=>'datetime', 'debit_minor'=>'integer', 'fee_minor'=>'integer', 'target_minor'=>'integer', 'returned_minor'=>'integer'];
    public function account() { return $this->belongsTo(BookbollTreasuryAccount::class, 'account_id'); }
}
