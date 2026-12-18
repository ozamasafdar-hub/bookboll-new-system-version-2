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
        abort_unless($actor->hasRole('provider_admin') && !AccessScope::isPlatform($actor), 403);
        $id = AccessScope::managedBusiness($actor)?->id;
        $business = Business::when($write, fn ($q) => $q->lockForUpdate())->find($id);
        abort_unless($business && $business->status === Business::STATUS_ACTIVE
            && BusinessOwnership::owns($actor, $business), 403);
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
                $request->validate(['revision' => 'required|integer|min:0', 'rules' => 'required|array', 'published' => 'sometimes|boolean']);
                $next = ProviderRewardRules::validated($request->input('rules'));
                abort_if((int) $request->revision !== $revision, 409, 'Rules changed. Reload before saving.');
                $publish = $request->boolean('published');
                abort_if($published && !$request->has('published'), 409, 'Refresh before editing a live program.');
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
                'published' => $published,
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

    public function activity(Request $request, \App\Services\ProviderRewards $rewards)
    {
        [$business, , $currency] = $this->context($request);
        $data = $request->validate([
            'customer'=>'sometimes|integer|min:1', 'page'=>'sometimes|integer|min:1|max:100000',
            'search'=>'nullable|string|max:80',
        ]);
        // Always derive the business from the authenticated owner, including direct links.
        $accounts = \App\Models\User::query()->whereIn('id', DB::table('provider_reward_sales')
            ->where(['business_id'=>$business->id,'currency'=>$currency])->select('user_id'));
        if (isset($data['customer'])) {
            $user = $accounts->findOrFail($data['customer']);
            return sendSuccess('Points activity', $rewards->statement($user, $business->id, $currency, (int)($data['page'] ?? 1)));
        }
        $search = trim($data['search'] ?? '');
        if ($search !== '') {
            $accounts->where(fn ($q) => $q->where('name', 'like', '%'.$search.'%')
                ->when(ctype_digit($search), fn ($q) => $q->orWhere('id', (int)$search)));
        }
        $page = $accounts->orderBy('name')->orderBy('id')->simplePaginate(10, ['id','name']);
        $rows = $page->getCollection()->map(function ($user) use ($rewards, $business, $currency) {
            $summary = $rewards->statement($user, $business->id, $currency);
            unset($summary['entries'], $summary['has_more']);
            return ['id'=>$user->id, 'name'=>$user->name] + $summary;
        });
        return sendSuccess('Reward accounts', ['accounts'=>$rows, 'has_more'=>$page->hasMorePages()]);
    }
}
