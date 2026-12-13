<?php

namespace App\Services;

use App\Models\BusinessWallet;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class ProviderPayoutSchedule
{
    private const TABLE = 'provider_payout_schedules';

    /** Read both applicable histories once per decision. Changes start at a month boundary.
     * The pause switch applies immediately to new requests, including overdue requests. */
    private function policies(int $businessId, CarbonImmutable $local): array
    {
        $previous = $local->startOfMonth()->subMonth()->format('Y-m');
        $month = $local->format('Y-m');
        $next = $local->startOfMonth()->addMonth()->format('Y-m');
        $rows = DB::table(self::TABLE)->whereIn('business_id',[0,$businessId])
            ->orderByDesc('effective_month')->get()->groupBy('business_id');
        $defaults = $rows->get(0,collect());
        $overrides = $businessId ? $rows->get($businessId,collect()) : collect();
        $policy = function (string $key) use ($defaults,$overrides) {
            $default = $defaults->firstWhere('effective_month','<=',$key);
            $override = $overrides->firstWhere('effective_month','<=',$key);
            $rule = $override?->frequency ? $override : $default;
            return ['frequency'=>$rule?->frequency ?? 'monthly','minimum_minor'=>(int)($rule?->minimum_minor ?? 0),
                'inherited'=>!$override?->frequency];
        };
        return [
            'previous'=>$policy($previous),'current'=>$policy($month),'next'=>$policy($next),
            'effective_month'=>$next, 'platform_paused'=>(bool)$defaults->first()?->paused,
            'business_paused'=>(bool)$overrides->first()?->paused,
        ];
    }

    public function settings(int $businessId, string $timezone): array
    {
        return $this->policies($businessId,CarbonImmutable::now($timezone)) + ['timezone'=>$timezone];
    }

    public function save(int $businessId, string $timezone, array $values, int $actor): array
    {
        return DB::transaction(function () use ($businessId,$timezone,$values,$actor) {
            app(FinancialHandoverAccounting::class)->lockPayoutOwner();
            $next = CarbonImmutable::now($timezone)->startOfMonth()->addMonth()->format('Y-m');
            abort_unless($values['effective_month']===$next,409,'The month changed. Reload the payout schedule.');
            $inherit = $values['frequency']==='inherit';
            abort_if(!$businessId && $inherit,422,'Choose a platform frequency.');
            DB::table(self::TABLE)->upsert([[
                'business_id'=>$businessId,'effective_month'=>$next,
                'frequency'=>$inherit ? null : $values['frequency'],
                'minimum_minor'=>$inherit ? 0 : $values['minimum_minor'],
                'paused'=>$values['paused'],'updated_by'=>$actor,'created_at'=>now(),'updated_at'=>now(),
            ]], ['business_id','effective_month'], ['frequency','minimum_minor','paused','updated_by','updated_at']);
            return $this->settings($businessId,$timezone);
        });
    }

    public function periods(BusinessWallet $wallet, CarbonImmutable $clock): array
    {
        $local = $clock->setTimezone($wallet->timezone);
        $rules = $this->policies($wallet->business_id,$local);
        $month = $local->startOfMonth();
        $mid = $month->addDays(15);
        $twice = $rules['current']['frequency']==='twice_monthly';
        $second = $twice && $local->day>=16;
        $previousStart = $month->subMonth();
        if ($rules['previous']['frequency']==='twice_monthly') $previousStart = $previousStart->addDays(15);
        $start = $second ? $mid : $month;
        $next = $twice && !$second ? $mid : $month->addMonth();
        $closed = $second ? $month : $previousStart;
        $minimum = $second ? $rules['current']['minimum_minor'] : $rules['previous']['minimum_minor'];
        return [
            'paused'=>$rules['platform_paused'] || $rules['business_paused'] || !$wallet->auto_payout,
            'frequency'=>$rules['current']['frequency'], 'minimum_minor'=>$rules['current']['minimum_minor'],
            'next_frequency'=>$rules['next']['frequency'], 'effective_month'=>$rules['effective_month'],
            'period_start'=>$start->toDateString(),'period_end'=>$next->subDay()->toDateString(),
            'request_date'=>$next->toDateString(), 'timezone'=>$wallet->timezone,
            'closed_start'=>$closed->toDateString(), 'closed_end'=>$start->subDay()->toDateString(),
            'closed_minimum_minor'=>$minimum,
        ];
    }
}
