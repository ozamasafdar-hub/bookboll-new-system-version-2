<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{Business, Venue};
use App\Services\ProviderRewardRules;
use App\Support\{AccessScope, BusinessOwnership, Money};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ProviderRewardsController extends Controller
{
    private function context(Request $request, bool $write = false): array
    {
        $actor = $request->user();
        abort_unless($actor->hasAnyRole(['provider_admin','facility_admin','provider_supervisor','staff','provider_viewer'])
            && !AccessScope::isPlatform($actor) && $actor->hasCapability('view_rewards'), 403);
        $owner = $actor->hasRole('provider_admin');
        $id = $owner ? AccessScope::managedBusiness($actor)?->id : AccessScope::businessId($actor);
        $business = Business::when($write, fn ($q) => $q->lockForUpdate())->find($id);
        abort_unless($business && $business->status === Business::STATUS_ACTIVE
            && (!$owner || BusinessOwnership::owns($actor, $business)), 403);
        $currencies = Venue::where('business_id', $business->id)->where('operator_type', 'provider')
            ->where('status', 'active')->with('country.currency')->get(['country_id', 'currency_override'])
            ->map(fn ($v) => $v->currency_override ?: $v->country?->currency?->code)
            ->prepend($business->country?->currency?->code)
            ->map(fn ($c) => strtoupper(trim((string) $c)))
            ->filter(fn ($c) => preg_match('/^[A-Z]{3}$/D', $c))->unique()->values()->all();
        abort_if(!$currencies, 422, 'Set a country or a venue currency before creating rewards.');
        $request->validate(['business_id' => 'prohibited', 'currency' => $request->isMethod('GET')
            ? 'sometimes|string|size:3' : 'required|string|size:3']);
        $currency = $request->input('currency', $currencies[0]);
        abort_unless(in_array($currency, $currencies, true), 422, 'Choose a currency used by your business.');
        return [$business, $currencies, $currency];
    }

    public function rules(Request $request)
    {
        return DB::transaction(function () use ($request) {
            $write = $request->isMethod('PUT');
            [$business, $currencies, $currency] = $this->context($request, $write);
            $scope = ['business_id' => $business->id, 'currency' => $currency];
            $latest = DB::table('provider_reward_rules')->where($scope)->orderByDesc('revision')->first();
            $revision = $latest?->revision ?? 0;
            $published = (bool) $latest?->published;
            $rules = $latest ? json_decode($latest->rules, true, 512, JSON_THROW_ON_ERROR) : ProviderRewardRules::DEFAULTS;
            if ($write) {
                $access = $this->access($request);
                abort_unless($access['configure'] || $access['pause'],403);
                $request->validate(['revision' => 'required|integer|min:0', 'rules' => 'required|array', 'published' => 'sometimes|boolean']);
                $next = ProviderRewardRules::validated($request->input('rules'));
                abort_if((int) $request->revision !== $revision, 409, 'Rules changed. Reload before saving.');
                $publish = $request->boolean('published');
                abort_if($published && !$request->has('published'), 409, 'Refresh before editing a live program.');
                abort_if($published && !$publish && !$access['pause'],403);
                abort_if(!$access['configure'] && (!$published || $publish || $next != $rules),403);
                if (!$latest || $next != $rules || $publish !== $published) {
                    $published = $publish;
                    $rules = $next;
                    DB::table('provider_reward_rules')->insert($scope + [
                        'revision' => ++$revision, 'rules' => json_encode($rules, JSON_THROW_ON_ERROR),
                        'created_by' => $request->user()->id, 'created_at' => now(), 'published' => $published,
                    ]);
                }
            }
            return sendSuccess('Provider rewards', [
                'access'=>$this->access($request), 'published' => $published,
                'business' => $business->name, 'currencies' => $currencies, 'currency' => $currency,
                'factor' => Money::factor($currency), 'revision' => $revision, 'rules' => $rules,
            ]);
        });
    }

    public function example(Request $request)
    {
        [, , $currency] = $this->context($request);
        $data = $request->validate([
            'rules' => 'required|array', 'subtotal_minor' => 'required|integer|min:1|max:1000000000',
            'points' => 'required|integer|min:0|max:1000000000',
        ]);
        return sendSuccess('Reward example', ProviderRewardRules::example(
            ProviderRewardRules::validated($data['rules']), $currency, $data['subtotal_minor'], $data['points']
        ));
    }

    private function access(Request $request): array
    {
        $user = $request->user();
        $scoped = (bool)(AccessScope::pinnedVenueIds($user) || AccessScope::pinnedListingIds($user) || AccessScope::pinnedProgramIds($user));
        return [
            'scoped'=>$scoped,'points'=>$user->hasCapability('view_points'),
            'configure'=>!$scoped && $user->hasCapability('configure_rewards'),
            'pause'=>!$scoped && $user->hasCapability('pause_rewards'),
            'adjust'=>!$scoped && $user->hasCapability('adjust_points'),
            'export'=>!$scoped && $user->hasCapability('export_rewards'),
        ];
    }

    private function visible(Request $request, int $business, string $currency): ?array
    {
        $actor = $request->user();
        abort_unless($actor->hasCapability('view_points'),403);
        if (!$this->access($request)['scoped']) return null;
        $venues = AccessScope::allowedVenueIds($actor) ?? [];
        $listings = AccessScope::pinnedListingIds($actor);
        $programs = AccessScope::pinnedProgramIds($actor);
        $bookings = \App\Models\Booking::whereIn('venue_id',$venues)
            ->when($listings, fn($q)=>$q->whereIn('listing_id',$listings));
        $members = \App\Models\ClassProgram::whereIn('venue_id',$venues)
            ->when($programs, fn($q)=>$q->whereIn('id',$programs));
        $sales = DB::table('provider_reward_sales')->where(['business_id'=>$business,'currency'=>$currency])
            ->where(function ($q) use ($listings,$programs,$bookings,$members) {
                if (!$programs || $listings) {
                    $q->where(fn($q)=>$q->where('kind','bookings')->whereIn('source_id',(clone $bookings)->select('id')))
                      ->orWhere(fn($q)=>$q->where('kind','booking_link')->whereIn('source_id',
                          \App\Models\BookingOnlineCollection::whereIn('booking_id',(clone $bookings)->select('id'))->select('id')));
                }
                if (!$listings || $programs) {
                    $q->orWhere(fn($q)=>$q->where('kind','memberships')->whereIn('source_id',
                        \App\Models\MembershipCollection::whereIn('program_id',$members->select('id'))->select('id')));
                }
            })->get(['id','kind','items']);
        // Never disclose an aggregate spanning a hidden item.
        $ids = $sales->where('kind','bookings')->flatMap(fn($s)=>array_keys(json_decode($s->items,true)));
        $allowed = $bookings->whereKey($ids->all())->pluck('id')->all();
        return $sales->filter(fn($s)=>$s->kind!=='bookings' || !array_diff(array_keys(json_decode($s->items,true)),$allowed))->pluck('id')->all();
    }

    private function accounts(int $business, string $currency, ?array $visible)
    {
        return \App\Models\User::query()->whereIn('id', DB::table('provider_reward_sales')
            ->where(['business_id'=>$business,'currency'=>$currency])
            ->when($visible !== null,fn($q)=>$q->whereIn('id',$visible))->select('user_id'));
    }

    public function adjust(Request $request, \App\Services\ProviderRewards $rewards)
    {
        abort_unless($this->access($request)['adjust'],403);
        $data = $request->validate(['customer'=>'required|integer|min:1','request_id'=>'required|uuid',
            'points'=>'required|integer|between:-1000000,1000000|not_in:0','reason'=>'required|string|min:4|max:200']);
        return DB::transaction(function () use ($request,$data,$rewards) {
            [$business, , $currency] = $this->context($request,true);
            $user = $this->accounts($business->id,$currency,null)->findOrFail($data['customer']);
            $rewards->adjust($request->user(),$user,$business->id,$currency,$data);
            return sendSuccess('Points adjusted',$rewards->statement($user,$business->id,$currency));
        });
    }

    public function analytics(Request $request, \App\Services\ProviderRewards $rewards)
    {
        [$business, , $currency] = $this->context($request);
        $export = $request->is('*/export');
        abort_if($export && !$this->access($request)['export'],403);
        $visible = $this->visible($request,$business->id,$currency);
        $accounts = $this->accounts($business->id,$currency,$visible);
        $totals = array_fill_keys(['customers','returning','earned','redeemed','reversed','restored','outstanding',
            'expiring','discount_minor','sales','discounted_sales','sales_minor','adjustments'],0);
        $months = [];
        $rows = [];
        foreach ($accounts->lazyById(100) as $account) {
            $ledger = $rewards->report($account,$business->id,$currency,$visible);
            $purchases = 0;
            $recent = false;
            $balance = array_sum($ledger['lots']);
            $totals['outstanding'] += $balance;
            foreach ($ledger['history'] as $entry) {
                $totals['expiring'] += $entry['expiring'];
                if ($export) $rows[] = [$account->id,$currency,$entry['date'],$entry['kind'],$entry['reference'],$entry['state'],
                    $entry['original_minor'],$entry['discount_minor'],$entry['net_minor'],$entry['paid_minor'],$entry['returned_minor'],
                    $entry['earned'],$entry['used'],$entry['restored'],$entry['reversed'],$entry['adjustment']];
                if ($entry['adjustment']) { $totals['adjustments'] += $entry['adjustment']; continue; }
                $totals['earned'] += $entry['earned'];
                $totals['redeemed'] += $entry['used'];
                $totals['reversed'] += $entry['reversed'];
                $totals['restored'] += $entry['restored'];
                if (!$entry['paid_minor']) continue;
                ++$purchases;
                if ($entry['date'] >= now()->subDays(90)->toIso8601String()) $recent = true;
                $month = substr($entry['date'],0,7);
                $months[$month] ??= ['month'=>$month,'sales'=>0,'sales_minor'=>0,'discount_minor'=>0];
                $discount = $entry['retained_discount_minor'];
                if ($discount) ++$totals['discounted_sales'];
                ++$totals['sales'];
                ++$months[$month]['sales'];
                $months[$month]['sales_minor'] += $entry['paid_minor'];
                $months[$month]['discount_minor'] += $discount;
                $totals['sales_minor'] += $entry['paid_minor'];
                $totals['discount_minor'] += $discount;
            }
            if ($purchases || $balance) ++$totals['customers'];
            if ($purchases > 1 && $recent) ++$totals['returning'];
        }
        if ($export) {
            return response()->streamDownload(function () use ($rows) {
                $out = fopen('php://output','w');
                fputcsv($out,explode(' ','Customer Currency Date Type Reference State OriginalMinor LoyaltyMinor NetMinor PaidMinor ReversedMinor Earned Used Restored EarnedReversed Adjustment'),',','"','');
                foreach ($rows as $row) fputcsv($out,$row,',','"','');
                fclose($out);
            },'rewards-'.$currency.'.csv',['Content-Type'=>'text/csv','Cache-Control'=>'private, no-store']);
        }
        krsort($months);
        if ($visible !== null) $totals['outstanding'] = $totals['expiring'] = null;
        return sendSuccess('Rewards performance',$totals+['months'=>array_values($months)]);
    }

    public function activity(Request $request, \App\Services\ProviderRewards $rewards)
    {
        [$business, , $currency] = $this->context($request);
        $data = $request->validate([
            'customer'=>'sometimes|integer|min:1', 'page'=>'sometimes|integer|min:1|max:100000',
            'search'=>'nullable|string|max:80',
        ]);
        $visible = $this->visible($request,$business->id,$currency);
        $accounts = $this->accounts($business->id,$currency,$visible);
        if (isset($data['customer'])) {
            $user = $accounts->findOrFail($data['customer']);
            return sendSuccess('Points activity', $rewards->statement($user, $business->id, $currency, (int)($data['page'] ?? 1),$visible));
        }
        $search = trim($data['search'] ?? '');
        if ($search !== '') {
            $accounts->where(fn ($q) => $q->where('name', 'like', '%'.$search.'%')
                ->when(ctype_digit($search), fn ($q) => $q->orWhere('id', (int)$search)));
        }
        $page = $accounts->orderBy('name')->orderBy('id')->simplePaginate(10, ['id','name']);
        $rows = $page->getCollection()->map(function ($user) use ($rewards, $business, $currency, $visible) {
            $summary = $rewards->statement($user, $business->id, $currency, 1, $visible);
            unset($summary['entries'], $summary['has_more']);
            return ['id'=>$user->id, 'name'=>$user->name] + $summary;
        });
        return sendSuccess('Reward accounts', ['accounts'=>$rows, 'has_more'=>$page->hasMorePages()]);
    }
}
