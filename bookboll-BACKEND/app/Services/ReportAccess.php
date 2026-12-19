<?php

namespace App\Services;

use App\Models\Business;
use App\Support\{AccessScope, BusinessSupport, Capabilities as C, ComplimentaryPlanExpiry, PremiumPlan, RoleGrantGuard};
use Illuminate\Http\Request;

abstract class ReportAccess
{
    public string $layout = 'payments';

    public function authorize(Request $request): string
    {
        $u = $request->user();
        $members = $this instanceof MemberReport;
        abort_unless($u && !BusinessSupport::session() && $u->hasCapability($members ? C::VIEW_SUBSCRIPTIONS : C::VIEW_PAYMENTS)
            && $u->hasCapability($members ? C::EXPORT_SUBSCRIPTIONS : C::EXPORT_PAYMENTS), 403);
        $business = null;
        if (!AccessScope::isPlatform($u)) {
            abort_unless(AccessScope::isProviderScoped($u),403);
            $business = AccessScope::businessId($u);
            $owner = $business ? Business::find($business) : null;
            abort_unless(PremiumPlan::businessEntitled($owner) && !ComplimentaryPlanExpiry::expired($owner),
                402,'A Premium plan is required for exports.');
        }
        if (in_array($this->layout,['fees','allocations'])) abort_unless($this->internal(),403);
        if ($this->layout==='collections') abort_unless($this->financial(),403);
        return implode('.', [$this->layout,$u->id,$business ?: 'platform',RoleGrantGuard::primaryTeamRole($u)]);
    }


    protected function contacts(): bool
    {
        $u = auth()->user();
        return $u->hasCapability(C::VIEW_CUSTOMERS) && $u->hasCapability(C::EXPORT_CUSTOMERS);
    }

    protected function financial(): bool
    {
        $u = auth()->user();
        return $u->hasCapability(C::VIEW_PAYMENTS) && $u->hasCapability(C::EXPORT_PAYMENTS)
            && $u->hasCapability(C::ACCEPT_PAYMENTS);
    }

    protected function internal(): bool
    {
        $u = auth()->user();
        return AccessScope::isPlatform($u) && AccessScope::isGlobal($u)
            && in_array(RoleGrantGuard::primaryTeamRole($u),['super_admin','admin','country_admin'],true);
    }

    protected function request(array $filters): Request
    {
        foreach ($filters as $value) abort_if(!is_scalar($value) && $value!==null,422);
        return Request::create('/','GET',$filters)->setUserResolver(fn()=>auth()->user());
    }

    public function visibility($query): string
    {
        return hash('sha256',serialize([$this->groups(),$query->all()]));
    }

    protected function project(array $row,array $columns): array
    {
        return array_map(fn($key)=>$row[$key] ?? '',$columns);
    }

    public function totals($query): array
    {
        return [];
    }
}
