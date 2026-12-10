<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class BookingPaymentLink extends Model {
    protected $guarded=[];
    protected $hidden=['token_hash','token_encrypted'];
    protected $casts=['collection_ids'=>'array','requires_account'=>'boolean','expires_at'=>'datetime','cancel_unpaid_at'=>'datetime','deadline_processed_at'=>'datetime','cancel_after_minutes'=>'integer'];
}
