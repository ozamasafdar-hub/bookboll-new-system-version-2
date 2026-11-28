<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class ProviderMemberClass extends Model {
    protected $guarded=['id'];
    protected $casts=['weekdays'=>'array','active'=>'boolean'];
    public function program() { return $this->belongsTo(ClassProgram::class,'program_id'); }
}
