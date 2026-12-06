<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class VenueFinancialHandover extends Model {
    protected $guarded=['id'];
    protected $casts=['candidate'=>'array','approved_at'=>'datetime','activated_at'=>'datetime'];
}
