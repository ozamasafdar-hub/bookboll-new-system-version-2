<?php

namespace App\Http\Controllers;

use App\Models\ClassProgram;
use App\Models\MembershipCollection;
use App\Models\ProviderMember;
use App\Models\User;
use App\Services\ProviderMemberLedger;
use App\Support\MembershipListingPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OnlineMembershipController extends Controller
{
    public function trial(Request $request, string $uuid)
    {
        $data = $request->validate(['brand_owner' => 'nullable|string|max:100']);
        $program = ClassProgram::where('uuid', $uuid)->firstOrFail();
        abort_unless(MembershipListingPolicy::visible($program, $data['brand_owner'] ?? null), 404);
        $terms = $program->listing_details ?? [];
        $days = (int) ($terms['trial_days'] ?? 0);
        abort_unless(($terms['promotion'] ?? '') === 'trial' && $days >= 1 && $days <= 90, 422, 'This listing has no active trial.');
        return DB::transaction(function () use ($request, $program, $terms, $days, $data) {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $orders = MembershipCollection::where('program_id', $program->id)->where('customer_id', $user->id);
            $previous = (clone $orders)->where('status','trial')->first();
            if ($previous) {
                $member = ProviderMember::find($previous->member_id);
                abort_unless($member?->effectiveStatus() === 'active', 409, 'You have already used this trial. Choose a paid membership to continue.');
                return sendSuccess('Trial already registered', ['member_id' => $previous->member_id]);
            }
            abort_if($orders->whereIn('status', ['paid','settling','open'])->exists(), 409, 'Trials are for new members before their first checkout.');
            $start = now($program->venue?->timezone_override ?: config('app.timezone'))->startOfDay();
            $member = ProviderMember::create(['program_id'=>$program->id, 'name'=>$user->name, 'email'=>$user->email,
                'plan_name'=>'Free trial', 'status'=>'active', 'agreed_fee'=>0, 'billing_interval'=>'once', 'currency'=>$program->currency,
                'starts_on'=>$start->toDateString(), 'ends_on'=>$start->copy()->addDays($days - 1)->toDateString(), 'created_by'=>$user->id]);
            MembershipCollection::create(['reference'=>(string) Str::uuid(), 'program_id'=>$program->id, 'customer_id'=>$user->id,
                'member_id'=>$member->id, 'business_id'=>MembershipListingPolicy::business($program)?->id, 'channel'=>empty($data['brand_owner'])?'marketplace':'provider_site',
                'status'=>'trial', 'amount_minor'=>0, 'interval'=>'once', 'terms'=>$terms, 'title'=>$program->name, 'currency'=>$program->currency]);
            return sendSuccess('Trial started', ['member_id'=>$member->id]);
        }, 3);
    }

    private function orders(Request $request)
    {
        return MembershipCollection::where('customer_id',$request->user()->id)->whereNotNull('member_id')
            ->whereIn('status',['paid','settling','trial'])->orderBy('id');
    }

    public function index(Request $request)
    {
        $orders = $this->orders($request)->get()->unique('member_id');
        $members = ProviderMember::with('program.venue')->whereIn('id',$orders->pluck('member_id'))->get()->keyBy('id');
        $rows = [];
        foreach ($orders as $order) {
            $member = $members->get($order->member_id);
            if (!$member || !$member->program) continue;
            if ($brand = $request->query('brand_owner')) {
                if (!in_array((string) $brand, [(string) $member->program->owner_user_id, (string) $member->program->mapped_owner_user_id], true)) continue;
            }
            $rows[] = ['id'=>$member->id,'program'=>$member->program->uuid,'title'=>$order->title,'plan'=>$member->plan_name,'plan_id'=>$member->plan_id,
                'status'=>$member->effectiveStatus(),'ends_on'=>$member->ends_on,'trial'=>$order->status==='trial',
                'can_pause'=>$order->status!=='trial' && ($order->terms['pause_mode'] ?? '')==='allowed',
                'cancel_mode'=>$order->terms['cancel_mode'] ?? 'immediate'];
        }
        return sendSuccess('Online memberships', ['memberships'=>$rows]);
    }

    public function state(Request $request, int $id, ProviderMemberLedger $ledger)
    {
        $action = $request->validate(['action'=>'required|in:cancel,pause,resume'])['action'];
        $order = $this->orders($request)->where('member_id',$id)->firstOrFail();
        return DB::transaction(function () use ($order, $action, $id, $ledger) {
            $member = ProviderMember::whereKey($id)->lockForUpdate()->firstOrFail();
            abort_if(MembershipCollection::where('member_id',$id)->where('status','open')->exists(), 409, 'Finish or close the outstanding payment link before changing this membership.');
            $today = $ledger->today($member);
            abort_unless(in_array($member->effectiveStatus(), ['active','paused'], true), 409, 'This membership has ended.');
            $member = $ledger->sync($member);
            if ($action === 'cancel') {
                $end = null;
                if ($order->status !== 'trial' && ($order->terms['cancel_mode'] ?? '') === 'period_end') {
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
            DB::table('provider_member_activity')->insert(['member_id'=>$id, 'actor_id'=>$order->customer_id, 'action'=>'Customer membership '.$action,
                'details'=>json_encode(['status'=>$member->status,'ends_on'=>$member->ends_on]), 'created_at'=>now()]);
            return sendSuccess('Membership updated');
        }, 3);
    }
}
