<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class ProviderMember extends Model {
    protected $guarded = ['id'];
    protected $casts = ['agreed_fee'=>'decimal:2', 'package_terms'=>'array'];
    public function program() { return $this->belongsTo(ClassProgram::class, 'program_id'); }
    public function attendance() { return $this->hasMany(ProviderMemberAttendance::class, 'member_id'); }
    public function payments() { return $this->hasMany(ProviderMemberPayment::class, 'member_id'); }
    public function charges() { return $this->hasMany(ProviderMemberCharge::class, 'member_id'); }
    public function trialEnrollment() { return $this->hasOne(MembershipCollection::class, 'member_id')->where('status','trial'); }
    public function checkSessionLimit(array $session): void {
        $limit = MembershipCollection::where('member_id', $this->id)->whereNotNull('terms->session_count')->oldest('id')->first(['terms'])?->terms['session_count'] ?? null;
        if (!$limit || $this->attendance()->where($session)->where('status','present')->exists()) return;
        abort_if($this->attendance()->where('status','present')->count() >= (int) $limit, 422, 'All included sessions have been used.');
    }
    public function effectiveStatus(?string $timezone = null): string {
        if ($this->status !== 'active') return $this->status;
        $today = now($timezone ?: ($this->program?->venue?->timezone_override ?: config('app.timezone')))->toDateString();
        if ($this->starts_on > $today) return 'upcoming';
        return $this->ends_on && $this->ends_on < $today ? 'expired' : 'active';
    }
}
