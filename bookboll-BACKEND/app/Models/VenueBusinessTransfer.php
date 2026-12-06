<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class VenueBusinessTransfer extends Model {
    protected $guarded=['id'];
    protected $casts=['scope'=>'array','impact'=>'array','effective_at'=>'datetime','approved_at'=>'datetime','activated_at'=>'datetime'];
}
