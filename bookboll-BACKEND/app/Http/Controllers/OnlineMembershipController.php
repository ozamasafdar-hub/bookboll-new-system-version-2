<?php

namespace App\Http\Controllers;

use App\Models\ClassProgram;
use App\Models\MembershipCollection;
use App\Models\ProviderMember;
use App\Models\User;
use App\Services\MembershipCollections;
use App\Services\MembershipCardUpdates;
use App\Services\AutomaticMembershipBilling;
use App\Support\MembershipBillingQuote;
use App\Services\ProviderMemberLedger;
use App\Support\MembershipListingPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OnlineMembershipController extends Controller
{
    public function trial(Request $request, string $uuid)
    {
        $data = $request->validate(['brand_owner' => 'nullable|string|max:100', 'accepted_terms' => 'sometimes|boolean', 'terms_fingerprint' => 'nullable|string|size:64']);
        return DB::transaction(function () use ($request, $uuid, $data) {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $program = ClassProgram::where('uuid', $uuid)->lockForUpdate()->firstOrFail();
            abort_unless(MembershipListingPolicy::visible($program, $data['brand_owner'] ?? null), 404);
            MembershipListingPolicy::requireOnlineEnrolment($program);
            $terms = $program->listing_details ?? [];
            abort_if(($terms['trial_policy'] ?? '') === 'auto_charge', 422, 'Start this trial through Stripe to authorize the first charge.');
            $quote = MembershipBillingQuote::for($program, null, true);
            MembershipBillingQuote::verify($quote, $data['terms_fingerprint'] ?? null, (bool) ($data['accepted_terms'] ?? false));
            $orders = MembershipCollection::where('program_id', $program->id)->where('customer_id', $user->id);
            $previous = (clone $orders)->where('status','trial')->first();
            if ($previous) {
                $member = ProviderMember::find($previous->member_id);
                abort_unless(empty($previous->terms['converted_member_id']) && $member?->effectiveStatus($previous->terms['sale_quote']['timezone'] ?? null) === 'active',
                    409, 'You have already used this trial. Choose a paid membership to continue.');
                return sendSuccess('Trial already registered', ['member_id' => $previous->member_id]);
            }
            abort_if($orders->whereIn('status', ['paid','settling','open','subscribed'])->exists(), 409, 'Trials are for new members before their first checkout.');
            $terms['sale_quote'] = $quote;
            $terms['service_terms'] = \App\Support\TransactionTerms::membership($program, MembershipListingPolicy::business($program), $quote['timezone']);
            $terms['accepted_at'] = now()->toIso8601String();
            $member = ProviderMember::create(['program_id'=>$program->id, 'name'=>$user->name, 'email'=>$user->email,
                'plan_name'=>'Free trial', 'status'=>'active', 'agreed_fee'=>0, 'billing_interval'=>'once', 'currency'=>$program->currency,
                'starts_on'=>$quote['trial_starts_on'], 'ends_on'=>$quote['trial_last_free_on'], 'billing_initialized'=>true, 'created_by'=>$user->id]);
            MembershipCollection::create(['reference'=>(string) Str::uuid(), 'program_id'=>$program->id, 'customer_id'=>$user->id,
                'member_id'=>$member->id, 'business_id'=>MembershipListingPolicy::business($program)?->id, 'channel'=>empty($data['brand_owner'])?'marketplace':'provider_site',
                'status'=>'trial', 'amount_minor'=>0, 'interval'=>'once', 'terms'=>$terms, 'title'=>$program->name, 'currency'=>$program->currency]);
            return sendSuccess('Trial started', ['member_id'=>$member->id]);
        }, 3);
    }

    private function orders(Request $request)
    {
        return MembershipCollection::where('customer_id',$request->user()->id)->whereNotNull('member_id')
            ->where(fn($q) => $q->whereIn('status',['paid','settling','trial','subscribed'])
                ->orWhere(fn($w) => $w->where('status','open')->where('terms->sale_quote->payment_option','monthly')->whereNotNull('stripe_subscription_id')))->orderBy('id');
    }

    public function index(Request $request, ProviderMemberLedger $ledger)
    {
        $filters = $request->validate(['brand_owner' => 'nullable|string|max:100', 'program' => 'nullable|uuid']);
        $brand = $filters['brand_owner'] ?? null;
        $query = $this->orders($request);
        if (!empty($filters['program'])) {
            $query->whereIn('program_id', ClassProgram::select('id')->where('uuid', $filters['program']));
        }
        // A customer returning from a hosted renewal invoice can arrive before its paid webhook.
        $pending = (clone $query)->whereNotNull('stripe_subscription_id')
            ->where(fn ($q) => $q->where('status','open')->orWhere(fn ($renewal) => $renewal
                ->where('status','subscribed')->whereIn('billing_state->status',['past_due','unpaid'])))
            ->limit(8)->get();
        foreach ($pending as $contract) {
            $program = ClassProgram::find($contract->program_id);
            if (!$program || !MembershipListingPolicy::matchesBrand($program, $brand)) continue;
            if (\Illuminate\Support\Facades\Cache::add('membership-invoice-refresh:'.$contract->id, true, 10)) {
                try { app(AutomaticMembershipBilling::class)->refreshPackage($contract); }
                catch (\Throwable $exception) { report($exception); }
            }
        }
        $orders = $query->get()->unique('member_id');
        $members = ProviderMember::with('program.venue')->withCount(['attendance as present_visits'=>fn ($q) => $q->where('status','present')])
            ->whereIn('id',$orders->pluck('member_id'))->get()->keyBy('id');
        $activePasses = $members->filter(fn ($member) => $member->access_terms && in_array($member->effectiveStatus(), ['active','paused','upcoming'], true))
            ->keyBy(fn ($member) => $member->program_id.':'.$member->plan_id);
        $rows = [];
        foreach ($orders as $order) {
            $member = $members->get($order->member_id);
            if (!$member || !$member->program) continue;
            if (!MembershipListingPolicy::matchesBrand($member->program, $brand)) continue;

            $visible = MembershipListingPolicy::visible($member->program, $brand);
            $trial = $order->status === 'trial';
            $savedZone = $order->terms['sale_quote']['timezone'] ?? $order->terms['service_terms']['timezone'] ?? null;
            $status = $trial && !empty($order->terms['converted_member_id']) ? 'converted' : $member->effectiveStatus($savedZone);
            $action = null;
            $nextDue = null;
            if ($trial && $visible && !$member->program->call_to_subscribe && in_array($status, ['active', 'expired'], true)) {
                $action = ['kind' => 'convert_trial'];
            } elseif (!$trial && !$member->automatic_contract_id && $member->status === 'active' && $member->billing_interval !== 'once') {
                // Dues have the same venue-local cut-off as the provider register.
                if (!$member->billing_initialized || ($member->next_due_on && $member->next_due_on <= $ledger->today($member))) {
                    $member = $ledger->sync($member);
                }
                $summary = $ledger->summary($member);
                $nextDue = $summary['next_due_on'];
                $due = $ledger->firstDue($summary);
                if ($due && ($visible || MembershipListingPolicy::acceptsDues($member->program))) {
                    $action = [
                        'kind' => 'renew', 'charge_id' => $due['id'], 'amount' => $due['balance'], 'currency' => $due['currency'],
                        'due_on' => $due['due_on'], 'period_start' => $due['period_start'], 'period_end' => $due['period_end'],
                    ];
                }
            }
            $automatic = $member->automatic_contract_id ? AutomaticMembershipBilling::presentation($order) : [];
            if (($access = $member->access_terms) && !$member->automatic_contract_id) {
                $limit = $access['session_count'] ?? null;
                $ended = in_array($status, ['expired','exhausted','cancelled'], true);
                $zone = $member->program->venue?->timezone_override ?: config('app.timezone');
                $terms = $member->program->listing_details ?? [];
                $available = \App\Support\DatedMembershipPayments::choices($terms, $zone) + \App\Support\PrepaidMembershipAccess::window($terms, $zone);
                $automatic = $access + ['sessions_used'=>$limit ? $member->presentVisits() : null,
                    'sessions_remaining'=>$limit ? max(0, $limit - $member->presentVisits()) : null,
                    'can_repurchase'=>$visible && !$member->program->call_to_subscribe && $ended && empty($available['sales_closed']) && !$activePasses->has($member->program_id.':'.$member->plan_id),
                    'can_pause'=>in_array($status, ['active','paused'], true) && ($access['pause_mode'] ?? 'disabled') === 'allowed',
                    'can_cancel'=>!$ended && $access['cancel_mode'] === 'immediate'];
            } elseif ($access) {
                $automatic += $access;
            }
            if ($trial && $member->ends_on) {
                // Older no-card enrolments have their original member dates without a quote snapshot.
                $zone = $savedZone ?: ($member->program->venue?->timezone_override ?: config('app.timezone'));
                $end = isset($order->terms['sale_quote']['trial_ends_at'])
                    ? \Carbon\CarbonImmutable::parse($order->terms['sale_quote']['trial_ends_at'])->timezone($zone)
                    : \Carbon\CarbonImmutable::parse($member->ends_on, $zone)->addDay();
                $automatic = ['trial_policy'=>'expires', 'trial_ends_at'=>$end->toIso8601String(), 'trial_ends_on'=>$end->toDateString(),
                    'trial_last_free_on'=>$end->subSecond()->toDateString(), 'timezone'=>$zone, 'auto_charge_authorized'=>false];
            }
            if (($order->terms['sale_quote']['payment_option'] ?? null) === 'upfront') {
                $automatic = \Illuminate\Support\Arr::only($order->terms['sale_quote'], ['package_months','payment_option','package_total','package_cancel','first_amount']) + [
                    'package_ends_on' => \Carbon\CarbonImmutable::parse($member->ends_on)->addDay()->toDateString(), 'can_cancel' => false, 'can_pause' => false,
                ] + $automatic;
            }
            $rows[] = [
                'directions_url' => $visible && (int) $order->program_id === (int) $member->program_id
                    ? $member->program->venue?->directionsUrl() : null,
            ] + $automatic + [
                'use_credit_for_renewals'=>(bool)($order->terms['use_credit_for_renewals']??false),
                'id' => $member->id, 'program' => $member->program->uuid, 'title' => $order->title,
                'plan' => $member->plan_name, 'plan_id' => $member->plan_id, 'billing_interval' => $member->billing_interval,
                'status' => $status, 'starts_on' => $member->starts_on, 'ends_on' => $member->ends_on, 'trial' => $trial, 'listing_visible' => $visible,
                'payment_action' => $action, 'next_due_on' => $nextDue, 'currency' => $member->currency,
                'next_amount' => $nextDue ? (float) $member->agreed_fee : null,
                'can_pause' => !$trial && ($order->terms['pause_mode'] ?? '') === 'allowed',
                'cancel_mode' => $order->terms['sale_quote']['cancel_mode'] ?? $order->terms['cancel_mode'] ?? 'immediate',
                'billing_mode' => 'manual',
            ];
        }
        return sendSuccess('Online memberships', ['memberships'=>$rows]);
    }

    public function startCardSetup(Request $request, int $id, MembershipCardUpdates $updates)
    {
        $data = $request->validate(['request_id'=>'required|uuid','consent_future_charges'=>'required|accepted','brand_owner'=>'nullable|string|max:100']);
        return sendSuccess('Card setup ready', ['url'=>$updates->start((int)$request->user()->id,$id,$data['brand_owner'] ?? null,$data['request_id'])]);
    }

    public function confirmCardSetup(Request $request, int $id, string $reference, MembershipCardUpdates $updates)
    {
        $data = $request->validate(['brand_owner'=>'nullable|string|max:100','cancelled'=>'sometimes|boolean']);
        return sendSuccess('Card setup status', $updates->confirm((int)$request->user()->id,$id,$data['brand_owner'] ?? null,$reference,$request->boolean('cancelled')));
    }

    public function pay(Request $request, int $id, MembershipCollections $collections)
    {
        $data = $request->validate([
            'charge_id' => 'required|integer|min:1', 'request_id' => 'required|uuid', 'brand_owner' => 'nullable|string|max:100', 'credit_quote_id'=>'nullable|uuid',
        ]);
        $url = $collections->renew($request->user(), $id, (int) $data['charge_id'], $data['brand_owner'] ?? null, $data['request_id'], $data['credit_quote_id']??null);
        return sendSuccess('Renewal checkout ready', ['url' => $url]);
    }

    public function creditPreference(Request $request, int $id)
    {
        $data=$request->validate(['enabled'=>'required|boolean','brand_owner'=>'nullable|string|max:100']);
        DB::transaction(function()use($request,$id,$data){
            $order=MembershipCollection::where('customer_id',$request->user()->id)->where('member_id',$id)
                ->whereNotNull('stripe_subscription_id')->lockForUpdate()->firstOrFail();
            abort_unless(MembershipListingPolicy::matchesBrand(ClassProgram::findOrFail($order->program_id),$data['brand_owner']??null),404);
            $order->update(['terms'=>array_merge($order->terms,['use_credit_for_renewals'=>$data['enabled'],
                'credit_renewal_consent_at'=>now()->toIso8601String()])]);
        });
        return sendSuccess('Credit preference updated. This applies to future invoices.');
    }

    public function state(Request $request, int $id, ProviderMemberLedger $ledger)
    {
        $action = $request->validate(['action'=>'required|in:cancel,pause,resume'])['action'];
        $order = $this->orders($request)->where('member_id',$id)->firstOrFail();
        abort_if(($order->terms['sale_quote']['payment_option'] ?? null) === 'upfront', 422, 'Prepaid access ends automatically at the end of your package.');
        if ($order->stripe_subscription_id) {
            abort_unless($action === 'cancel', 422, 'This automatically billed plan does not offer pauses.');
            app(AutomaticMembershipBilling::class)->cancel($order);
            return sendSuccess('Stripe cancellation updated.');
        }
        return DB::transaction(function () use ($order, $action, $id, $ledger, $request) {
            $member = ProviderMember::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($member->access_terms) {
                abort_unless($action === 'cancel' ? $member->access_terms['cancel_mode'] === 'immediate' : ($member->access_terms['pause_mode'] ?? null) === 'allowed', 422,
                    'Your prepaid access continues through its included dates or visits. There are no future payments to cancel.');
            }
            abort_if(MembershipCollection::where('member_id',$id)->where('status','open')->exists(), 409, 'Finish or close the outstanding payment link before changing this membership.');
            $zone = $order->terms['sale_quote']['timezone'] ?? $order->terms['service_terms']['timezone'] ?? null;
            $today = $zone ? now($zone)->toDateString() : $ledger->today($member);
            $allowedStates = $action === 'cancel' && $member->access_terms ? ['active','paused','upcoming'] : ['active','paused'];
            abort_unless(in_array($member->effectiveStatus($zone), $allowedStates, true), 409, 'This membership is outside its active dates.');
            $member = $ledger->sync($member);
            if ($action === 'cancel') {
                $end = null;
                if ($order->status !== 'trial' && ($order->terms['sale_quote']['cancel_mode'] ?? $order->terms['cancel_mode'] ?? '') === 'period_end') {
                    $end = $ledger->summary($member)['charges']->where('status','paid')->max('period_end');
                }
                if ($end && $end >= $today && $member->status === 'active') {
                    $member->ends_on = $member->ends_on ? min($end,$member->ends_on) : $end;
                } else $member->status = 'cancelled';
            } else {
                abort_unless($order->status !== 'trial' && ($order->terms['pause_mode'] ?? '') === 'allowed', 422, 'This plan does not include pauses.');
                abort_unless($member->status === ($action === 'pause' ? 'active' : 'paused'), 409, 'Refresh your membership status.');
                $member->status = $action === 'pause' ? 'paused' : 'active';
                if ($action === 'resume' && $member->next_due_on && $member->next_due_on < $today) {
                    $member->next_due_on = $today;
                    $member->billing_anchor = $today;
                }
            }
            $member->save();
            if ($action==='cancel' && $member->status==='active' && $member->ends_on) {
                \App\Services\ServiceNotices::endsAfterPeriod($member);
            }
            DB::table('provider_member_activity')->insert(['member_id'=>$id, 'actor_id'=>$order->customer_id, 'action'=>'Customer membership '.$action,
                'details'=>json_encode(['status'=>$member->status,'ends_on'=>$member->ends_on,'attribution'=>['name'=>$request->user()->name,'role'=>'customer','channel'=>'customer_account']]), 'created_at'=>now()]);
            return sendSuccess('Membership updated');
        }, 3);
    }
}
