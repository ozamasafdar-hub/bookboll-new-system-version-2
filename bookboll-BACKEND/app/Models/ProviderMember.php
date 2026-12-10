<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class ProviderMember extends Model {
    protected $guarded = ['id'];
    protected $casts = ['access_payment_pending'=>'boolean', 'agreed_fee'=>'decimal:2', 'package_terms'=>'array', 'access_terms'=>'array', 'offline_listing_terms'=>'array'];
    public function program() { return $this->belongsTo(ClassProgram::class, 'program_id'); }
    public function attendance() { return $this->hasMany(ProviderMemberAttendance::class, 'member_id'); }
    public function payments() { return $this->hasMany(ProviderMemberPayment::class, 'member_id'); }
    public function charges() { return $this->hasMany(ProviderMemberCharge::class, 'member_id'); }
    public function trialEnrollment() { return $this->hasOne(MembershipCollection::class, 'member_id')->where('status','trial'); }
    public function activateAfterInitialPayment(): void {
        if (!$this->access_payment_pending) return;
        $first = $this->charges()->orderBy('period_start')->orderBy('id')->first();
        if ($first && \App\Support\Money::toMinor($first->payments()->whereNull('voided_at')->sum(\Illuminate\Support\Facades\DB::raw('amount - reversed_amount')), $first->currency) >= \App\Support\Money::toMinor($first->amount, $first->currency)) {
            $this->forceFill(['access_payment_pending'=>false])->save();
        }
    }
    public function requireActiveAttendance(): void {
        abort_if($this->access_payment_pending, 422, 'The first membership period must be paid before access begins.');
        abort_if(app(\App\Services\MembershipReceiptReconciliation::class)->accessHeld($this), 422,
            'Membership payment was refunded or disputed. Resolve the payment before recording attendance.');
        abort_if($this->status !== 'active', 422, $this->automatic_contract_id && $this->status === 'paused'
            ? 'Membership access is paused. The member can check the payment in My memberships.'
            : 'Attendance requires an active membership.');
    }
    public function checkSessionLimit(array $session): void {
        $limit = $this->access_terms['session_count'] ?? MembershipCollection::where('member_id', $this->id)->whereNotNull('terms->session_count')->oldest('id')->first(['terms'])?->terms['session_count'] ?? null;
        if (!$limit || $this->attendance()->where($session)->where('status','present')->exists()) return;
        abort_if($this->attendance()->where('status','present')->count() >= (int) $limit, 422, 'All included sessions have been used.');
    }
    public function presentVisits(): int {
        return $this->present_visits ?? $this->attendance()->where('status','present')->count();
    }
    public function scopeVisitBalance($query, bool $exhausted) {
        $limit = 'access_terms->session_count';
        $grammar = $query->getQuery()->getGrammar();
        $limitValue = \Illuminate\Support\Facades\DB::raw($grammar->wrap($limit));
        $used = ProviderMemberAttendance::selectRaw('COUNT(*)')->whereColumn('member_id','provider_members.id')->where('status','present');
        return $exhausted ? $query->whereNotNull($limit)->where($used, '>=', $limitValue)
            : $query->where(fn ($q) => $q->whereNull($limit)->orWhere($used, '<', $limitValue));
    }
    public function effectiveStatus(?string $timezone = null): string {
        if ($this->status !== 'active' && !($this->access_terms && $this->status === 'paused')) return $this->status;
        if ($this->access_payment_pending) return 'awaiting_payment';
        $today = now($timezone ?: ($this->access_terms['timezone'] ?? ($this->program?->venue?->timezone_override ?: config('app.timezone'))))->toDateString();
        if ($this->starts_on > $today) return $this->automatic_contract_id && $this->status === 'paused' ? 'paused' : 'upcoming';
        if ($this->ends_on && $this->ends_on < $today) return 'expired';
        if ($this->status === 'paused') return 'paused';
        if (app(\App\Services\MembershipReceiptReconciliation::class)->accessHeld($this, $today)) return 'paused';
        $limit = $this->access_terms['session_count'] ?? null;
        return $limit && $this->presentVisits() >= $limit ? 'exhausted' : 'active';
    }
}
