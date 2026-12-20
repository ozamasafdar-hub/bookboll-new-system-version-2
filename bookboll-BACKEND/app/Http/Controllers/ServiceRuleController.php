<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\City;
use App\Models\User;
use App\Models\Venue;
use App\Support\AccessScope;
use App\Support\BookingPolicies;
use App\Support\ServiceRuleOverrides as Overrides;
use App\Support\SettingsRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Nnjeim\World\Models\Country;

class ServiceRuleController extends Controller
{
    private const TARGETS = ['country' => Country::class, 'city' => City::class, 'business' => Business::class];
    private const STAMP = 'Y-m-d\TH:i:s\Z';

    private function response(array $data)
    {
        return sendSuccess('Service rules', $data)->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request)
    {
        $edit = BookingPolicies::canManage($request);
        $scope = $request->query('scope', 'platform');
        if (!$edit) {
            abort_if($scope !== 'platform' || $request->hasAny(['lookup','target']), 403);
        }
        $request->validate([
            'lookup' => ['sometimes', Rule::in(array_keys(self::TARGETS))],
            'q' => 'nullable|string|max:100',
            'scope' => ['sometimes', Rule::in(['platform', ...array_keys(self::TARGETS)])],
            'target' => 'nullable|integer|min:1',
            'venue' => 'nullable|integer|min:1',
        ]);
        if ($type = $request->query('lookup')) {
            $term = trim((string) $request->query('q'));
            $model = self::TARGETS[$type];
            $items = $model::query()->when($term !== '', function ($q) use ($term) {
                $q->where(function ($q) use ($term) {
                    $q->where('name', 'like', '%'.$term.'%');
                    if (ctype_digit($term)) $q->orWhere('id', (int) $term);
                });
            })->orderBy('name')->orderBy('id')->limit(40)->get();
            $countries = $type === 'city' ? Country::whereIn('id', $items->pluck('country_id'))->pluck('name', 'id') : [];
            return $this->response(['options' => $items->map(fn ($m) => [
                'id' => $m->id, 'name' => $m->name, 'country' => $countries[$m->country_id] ?? null,
            ])->all()]);
        }

        $target = null;
        $targets = $venues = [];
        $venue = null;
        if ($scope !== 'platform') {
            $model = self::TARGETS[$scope];
            $target = $model::findOrFail($request->integer('target'));
            $targets = $scope === 'city' ? Overrides::area($target->country_id, $target->id) : [$scope => $target->id];
        }
        if ($scope === 'business' || (!$edit && AccessScope::isProviderScoped($request->user()))) {
            $business = $target ?? AccessScope::business($request->user());
            $query = Venue::query()->orderBy('name')->orderBy('id');
            if ($edit) {
                $query->where(function ($q) use ($business) {
                    $q->where('business_id', $business->id);
                    if ($business->owner_id) {
                        $q->orWhere(fn ($q) => $q->whereNull('business_id')->where('owner_user_id', $business->owner_id));
                    }
                })->where(fn ($q) => $q->whereNull('operator_type')->orWhere('operator_type','!=','bookboll'));
            } else {
                $query->whereIn('id', AccessScope::allowedVenueIds($request->user()) ?? []);
            }
            $list = $query->get(['id','name','city_id','country_id','owner_user_id','business_id','operator_type']);
            $venues = $list->map->only(['id','name'])->all();
            $venue = $request->filled('venue') ? $list->firstWhere('id', $request->integer('venue')) : $list->first();
            abort_if($request->filled('venue') && !$venue, 403);
            $targets = Overrides::targets($venue, $venue && !$edit ? Overrides::businessOf($venue) : $business);
        } elseif ($request->filled('venue')) {
            abort(403);
        }
        $result = Overrides::resolve($targets, $edit);
        $labels = ['platform' => 'Platform'];
        if ($targets['country'] ?? null) $labels['country'] = Country::find($targets['country'])?->name ?? 'Country';
        if ($targets['city'] ?? null) $labels['city'] = City::find($targets['city'])?->name ?? 'City';
        if ($targets['business'] ?? null) $labels['business'] = Business::find($targets['business'])?->name ?? 'Business';
        $data = [
            'can_edit' => $edit, 'scope' => $scope, 'target' => $target?->id, 'labels' => $labels,
            'venue' => $venue?->id, 'venues' => $venues, 'rules' => $result['rules'], 'sources' => $result['sources'],
        ];
        if ($edit && $target) {
            $rows = DB::table(Overrides::TABLE)->where(['scope'=>$scope,'target_id'=>$target->id])
                ->whereNull('revoked_at')->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at','>',CarbonImmutable::now('UTC')))
                ->orderBy('starts_at')->get();
            $names = User::whereIn('id', $rows->pluck('approved_by'))->pluck('name','id');
            $data += $result;
            $data['approvals'] = $rows->map(fn ($r) => [
                'id' => $r->id, 'key' => $r->rule_key, 'value' => $r->value,
                'start' => CarbonImmutable::parse($r->starts_at, 'UTC')->format(self::STAMP),
                'end' => $r->ends_at ? CarbonImmutable::parse($r->ends_at, 'UTC')->format(self::STAMP) : null,
                'by' => $names[$r->approved_by] ?? 'Admin #'.$r->approved_by,
            ])->all();
        }
        return $this->response($data);
    }

    public function save(Request $request)
    {
        abort_unless(BookingPolicies::canManage($request), 403);
        $input = $request->validate([
            'scope' => ['required',Rule::in(array_keys(self::TARGETS))],
            'target' => 'required|integer|min:1',
            'start' => ['nullable','date_format:'.self::STAMP],
            'end' => ['nullable','date_format:'.self::STAMP],
            'changes' => 'required|array|min:1|max:8',
            'changes.*' => 'array:key,value,action,expected',
            'changes.*.key' => ['required','distinct',Rule::in(BookingPolicies::PUBLIC_KEYS)],
            'changes.*.action' => 'required|in:set,inherit,cancel',
            'changes.*.expected' => 'present|nullable|integer|min:1',
        ]);
        foreach ($input['changes'] as $change) {
            if ($change['action'] === 'set') {
                Validator::make($change, ['value' => ['present', ...SettingsRegistry::rulesFor($change['key'])]])->validate();
            }
        }
        DB::transaction(function () use ($input, $request) {
            $scope = $input['scope'];
            $model = self::TARGETS[$scope];
            // Serialise even the first override, when there is no rule row to lock yet.
            $target = $model::lockForUpdate()->findOrFail($input['target']);
            $now = CarbonImmutable::now('UTC')->startOfSecond();
            $start = isset($input['start']) ? CarbonImmutable::parse($input['start']) : $now;
            $end = isset($input['end']) ? CarbonImmutable::parse($input['end']) : null;
            if ($start < $now || ($end && $end <= $start)) {
                throw ValidationException::withMessages(['start' => 'Choose a future start and an end after the start.']);
            }
            $actor = $request->user()->id;
            foreach ($input['changes'] as $change) {
                $where = ['scope'=>$scope, 'target_id'=>$target->id, 'rule_key'=>$change['key']];
                $query = DB::table(Overrides::TABLE)->where($where)->whereNull('revoked_at');
                $active = (clone $query)->where('starts_at','<=',$now)
                    ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at','>',$now))->first();
                if ($change['action'] === 'cancel') {
                    $count = $query->where('id',$change['expected'])->where('starts_at','>',$now)
                        ->update(['revoked_at'=>$now,'revoked_by'=>$actor]);
                    abort_unless($count, 409, 'Schedule changed. Reload the rules.');
                    continue;
                }
                abort_if($active?->id !== $change['expected'], 409, 'Rules changed. Reload before saving.');
                if ($start == $now && $active) {
                    (clone $query)->where('id',$active->id)->update(['revoked_at'=>$now,'revoked_by'=>$actor]);
                }
                if ($change['action'] === 'inherit') {
                    abort_unless($active && $start == $now, 422, 'Return to inherited rules immediately.');
                    continue;
                }
                $conflict = $query->when($end, fn ($q) => $q->where('starts_at','<',$end))
                    ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at','>',$start))->exists();
                abort_if($conflict, 409, 'These dates overlap another override. Check the schedule.');
                DB::table(Overrides::TABLE)->insert($where + [
                    'value' => (string) ($change['value'] ?? ''), 'starts_at'=>$start, 'ends_at'=>$end,
                    'approved_at'=>$now, 'approved_by'=>$actor,
                ]);
            }
        });
        return $this->response(['saved'=>true]);
    }
}
