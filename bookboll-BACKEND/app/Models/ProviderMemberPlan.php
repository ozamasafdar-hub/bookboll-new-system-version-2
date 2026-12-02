<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class ProviderMemberPlan extends Model {
    protected $guarded=['id'];
    protected $casts=['amount'=>'decimal:2','active'=>'boolean','public_sale'=>'boolean'];
    public function program() { return $this->belongsTo(ClassProgram::class,'program_id'); }
}
