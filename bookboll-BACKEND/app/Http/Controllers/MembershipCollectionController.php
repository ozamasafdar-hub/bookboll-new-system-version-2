<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\ClassProgram;
use App\Models\MembershipCollection;
use App\Models\ProviderMember;
use App\Models\ProviderMemberPlan;
use App\Services\MembershipCheckoutGateway;
use App\Services\MembershipCollections;
use App\Support\MembershipListingPolicy;
use App\Support\MembershipBillingQuote;
use App\Support\StorefrontUrl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MembershipCollectionController extends Controller
{
    public function __construct(private MembershipCollections $collections) {}

    public function purchase(Request $request, string $uuid)
    {
        $data = $request->validate(['request_id' => 'required|uuid', 'brand_owner' => 'nullable|string|max:100', 'plan_id' => 'nullable|integer|min:1',
            'provider_reward'=>'nullable|string|size:64',
            'credit_quote_id'=>'nullable|uuid', 'use_credit_for_renewals'=>'sometimes|boolean', 'payment_option' => 'nullable|in:monthly,upfront', 'promocode'=>'nullable|string|max:100', 'start_trial' => 'sometimes|boolean', 'accepted_terms' => 'sometimes|boolean', 'terms_fingerprint' => 'nullable|string|size:64']);
        $program = ClassProgram::where('uuid', $uuid)->firstOrFail();

        return sendSuccess('Membership checkout ready', ['url' => $this->collections->purchase($program, $request->user(), $data['brand_owner'] ?? null, $data['request_id'], $data['plan_id'] ?? null, $data)]);
    }

    public function quote(Request $request, string $uuid)
    {
        $data = $request->validate(['brand_owner' => 'nullable|string|max:100', 'plan_id' => 'nullable|integer|min:1', 'promocode'=>'nullable|string|max:100', 'start_trial' => 'sometimes|boolean', 'payment_option' => 'nullable|in:monthly,upfront']);
        $program = ClassProgram::where('uuid', $uuid)->firstOrFail();
        abort_unless(MembershipListingPolicy::visible($program, $data['brand_owner'] ?? null), 404);
        MembershipListingPolicy::requireOnlineEnrolment($program);
        $plan = empty($data['plan_id']) ? null : ProviderMemberPlan::where('program_id', $program->id)
            ->where('public_sale', true)->where('active', true)->findOrFail($data['plan_id']);
        $quote = MembershipBillingQuote::for($program, $plan, $request->boolean('start_trial'), $data['payment_option'] ?? null);
        $quote = \App\Support\MembershipPromotion::quote($program,$quote,$request->user('sanctum') ?: $request->user(),$data['promocode'] ?? null,
            !empty($data['brand_owner']) ? 'provider_site' : 'marketplace');
        return sendSuccess('Membership terms', \App\Support\CheckoutTax::membership($program, $quote));
    }

    private function member(Request $request, int $id): ProviderMember
    {
        $member=\App\Support\MembershipFinancialAccess::financeQuery($request->user())->findOrFail($id);
        abort_unless(\App\Support\MembershipFinancialAccess::canCollect($request->user(),$member),403,'This membership collection belongs to its recorded financial owner.');
        return $member;
    }

    public function link(Request $request, int $id)
    {
        $data = $request->validate(['charge_id' => 'required|integer', 'amount' => 'sometimes|numeric|decimal:0,2|gt:0|max:1000000', 'expected_fee_rate'=>'sometimes|numeric|between:0,100', 'request_id'=>'sometimes|uuid','timeout_minutes'=>'sometimes|integer|in:0,10,30,60']);
        $member = $this->member($request, $id);
        if(isset($data['amount'])) $this->collections->refreshMember($member);
        $order = isset($data['timeout_minutes'],$data['amount'],$data['request_id'])
            ? $this->collections->combinedOrder($member,[['charge_id'=>$data['charge_id'],'amount'=>$data['amount']]],$request->user()->id,$data['request_id'],$data['expected_fee_rate']??null,$data['timeout_minutes'])
            : DB::transaction(fn () => $this->collections->periodOrder($member, $data['charge_id'], $request->user()->id, 'dashboard', null, isset($data['amount']) ? (float)$data['amount'] : null, isset($data['expected_fee_rate']) ? (float)$data['expected_fee_rate'] : null), 3);
        return $this->linkResponse($order);
    }

    public function combined(Request $request,int $id)
    {
        $data=$request->validate(['request_id'=>'required|uuid','items'=>'required|array|min:1|max:60','items.*.charge_id'=>'required|integer|distinct','items.*.amount'=>'required|numeric|decimal:0,2|gt:0|max:1000000','expected_fee_rate'=>'required|numeric|between:0,100','timeout_minutes'=>'required|integer|in:0,10,30,60']);
        $member=$this->member($request,$id);
        $this->collections->refreshMember($member);
        return $this->linkResponse($this->collections->combinedOrder($member,$data['items'],$request->user()->id,$data['request_id'],$data['expected_fee_rate'],$data['timeout_minutes']));
    }

    public function advance(Request $request,int $id)
    {
        $data=$request->validate(['periods'=>'required|integer|between:1,12','expected_next_due_on'=>'required|date_format:Y-m-d']);
        $member=$this->member($request,$id);
        app(\App\Services\ProviderMemberLedger::class)->advance($member,$data['periods'],$data['expected_next_due_on']);
        \App\Support\MemberActivity::dashboard($request,$member,'Advance payment periods prepared',$data);
        return sendSuccess('Upcoming periods prepared. No payment has been recorded.');
    }

    private function linkResponse(MembershipCollection $order)
    {
        $url=$this->collections->link($order);
        $order->refresh();
        $this->collections->expireDue($order);
        abort_unless($order->fresh()->status==='open',409,'This payment link has closed. Refresh the membership.');

        \App\Services\ServiceNotices::memberLink($order);
        return sendSuccess('Payment link ready', [
            'url' => $order->channel==='dashboard' || ($order->terms['durable_link']??false) ? $this->collections->shareUrl($order) : $url,
            'fee_rate' => $order->terms['platform_fee']['rate'] ?? 10.0,
            'expires_at'=>$order->expires_at?->toIso8601String(),
            'period_count'=>count($order->terms['period_ids']??[$order->charge_id]),
            'reference'=>$order->reference,
            'amount' => \App\Support\Money::toMajor($order->amount_minor, $order->currency),
            'qr_url' => rtrim(config('app.url'), '/').'/api/membership-pay/'.$order->reference,
        ]);
    }

    public function scan(string $reference)
    {
        $order = MembershipCollection::where('reference', $reference)->firstOrFail();
        $this->collections->expireDue($order);
        $order->refresh();
        if ($order->status !== 'open') {
            return redirect('/api/membership-receipts/'.$reference)->header('Cache-Control', 'no-store');
        }
        if ($order->channel==='dashboard') {
            return redirect()->away(StorefrontUrl::path('/pay-membership').'#reference='.$order->reference)
                ->header('Cache-Control','no-store')->header('Referrer-Policy','no-referrer');
        }
        if($order->terms['durable_link']??false) {
            if($this->collections->refresh($order)!=='open') return redirect('/api/membership-receipts/'.$reference)->header('Cache-Control','no-store');
            $this->collections->link($order); $order->refresh();
        }
        abort_unless(parse_url($order->url ?? '', PHP_URL_SCHEME) === 'https'
            && parse_url($order->url ?? '', PHP_URL_HOST) === 'checkout.stripe.com', 404);

        return redirect()->away($order->url)->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function paymentDetails(string $reference)
    {
        $order=MembershipCollection::where('reference',$reference)->where('channel','dashboard')->firstOrFail();
        $this->collections->expireDue($order);
        $status=$this->collections->refresh($order);
        return sendSuccess('Membership payment',[
            'cancellation_terms'=>\App\Support\CustomerServiceTerms::membership(\App\Models\ProviderMember::find($order->member_id), $order),
            'title'=>$order->title,'status'=>$status,'currency'=>$order->currency,
            'amount'=>\App\Support\Money::toMajor($order->amount_minor,$order->currency),
            'expires_at'=>$order->expires_at?->toIso8601String(),
            'periods'=>collect($order->terms['allocations']??[])->map(fn($a)=>['start'=>$a['period_start'],'end'=>$a['period_end'],
                'amount'=>\App\Support\Money::toMajor($a['amount_minor'],$order->currency)])->values(),
        ])->header('Cache-Control','no-store');
    }

    public function paymentCheckout(Request $request,string $reference)
    {
        $data=$request->validate(['credit_quote_id'=>'nullable|uuid','provider_reward'=>'nullable|string|size:64']);
        $order=MembershipCollection::where('reference',$reference)->where('channel','dashboard')->firstOrFail();
        $this->collections->expireDue($order);
        $this->collections->refresh($order);
        abort_unless($order->fresh()->status==='open',409,'This payment link is already paid or closed. Refresh to see its status.');
        $order->refresh();
        $customer=$request->user('sanctum') ?: $request->user();
        $rewards=app(\App\Services\ProviderRewards::class);
        $points=$customer && $rewards->periodOffer($order,$customer);
        if (!empty($data['credit_quote_id']) || !empty($data['provider_reward']) || $points || isset($order->terms['link_reward'])) {
            abort_unless($customer,401,'Sign in to use your credit or points.');
            DB::transaction(function()use($order,$customer,$data){
                $order=MembershipCollection::whereKey($order->id)->lockForUpdate()->firstOrFail();
                abort_unless($order->status==='open' && (!$order->expires_at || $order->expires_at->isFuture()),409,'This payment link has closed.');
                $member=ProviderMember::whereKey($order->member_id)->lockForUpdate()->firstOrFail();
                abort_if($order->customer_id && (int)$order->customer_id!==(int)$customer->id,403,'Sign in with the account linked to this membership.');
                abort_if($member->email && strcasecmp(trim($member->email),trim($customer->email))!==0,403,'Use the account matching this membership, or ask your provider to update its contact details.');
                $proof=$data['provider_reward']??null;
                $existing=$order->terms['link_reward']??null;
                $rewards=app(\App\Services\ProviderRewards::class);
                $offer=$existing ? null : $rewards->periodOffer($order,$customer,true);
                abort_if($proof && ($existing ? $existing['proof']!==$proof : (!$offer || !$offer['points_used'] || !hash_equals($offer['proof'],$proof))),
                    409,'Your points changed. Refresh this payment link.');
                if (empty($order->terms['credit']) && $order->session_id && ((!$existing && $proof) || !empty($data['credit_quote_id']))) {
                    $gateway=app(MembershipCheckoutGateway::class);
                    $session=$gateway->retrieve($order->session_id);
                    if (($session['status']??'')==='open' && ($session['payment_status']??'')==='unpaid') $gateway->expire($order->session_id);
                    $session=$gateway->retrieve($order->session_id);
                    abort_unless(($session['status']??'')==='expired',409,'Your card payment is processing or complete. Refresh before trying another payment method.');
                    $terms=$order->terms;
                    $terms['retired_session_ids']=array_values(array_unique(array_merge($terms['retired_session_ids']??[],[$order->session_id])));
                    unset($terms['session_expired']);
                    $terms['checkout_attempt']=($terms['checkout_attempt']??0)+1;
                    $order->update(['session_id'=>null,'url'=>null,'terms'=>$terms]);
                }
                $order->update(['customer_id'=>$customer->id]);
                if ($offer) {
                    $terms=$order->terms;
                    $terms['link_reward']=['proof'=>$proof,'original_minor'=>$order->amount_minor,
                        'discount_minor'=>$proof?$offer['discount_minor']:0];
                    $amount=$order->amount_minor;
                    if ($proof) {
                        $amount=$offer['fee_base_minor'];
                        $allocations=$terms['allocations']??[['charge_id'=>$order->charge_id,'amount_minor'=>$order->amount_minor]];
                        $parts=\App\Services\BookingPaymentLinks::allocateTotal($amount,array_column($allocations,'amount_minor'));
                        foreach ($allocations as $index=>$part) {
                            $allocations[$index]['reward_minor']=$part['amount_minor']-$parts[$index];
                            $allocations[$index]['amount_minor']=$parts[$index];
                        }
                        $terms['allocations']=$allocations;
                    }
                    $order->update(['terms'=>$terms,'amount_minor'=>$amount]);
                    $rewards->record($offer,[$order->id=>$amount],(bool)$proof);
                }
                if (!empty($data['credit_quote_id'])) app(\App\Services\MembershipCreditPayments::class)->reserve($order,$customer,$data['credit_quote_id']);
            },3);
        }
        $url=$this->collections->link($order->fresh());
        return sendSuccess('Membership payment ready',['url'=>$url,'status'=>$order->fresh()->status]);
    }

    public function close(Request $request, int $id)
    {
        $data = $request->validate(['charge_id' => 'required|integer']);
        $member = $this->member($request, $id);
        $order = MembershipCollection::where('member_id', $member->id)->forPeriod($data['charge_id'])->where('status', 'open')->first();
        if ($order) {
            DB::transaction(function() use($order) {
                $locked=MembershipCollection::whereKey($order->id)->lockForUpdate()->firstOrFail();
                $locked->update(['terms'=>array_merge($locked->terms,['durable_link'=>false])]);
            });
            $order->refresh();
            if (! $order->session_id) {
                $this->collections->link($order);
            }
            if ($this->collections->refresh($order) === 'open') {
                try { app(MembershipCheckoutGateway::class)->expire($order->session_id); }
                catch(\Stripe\Exception\InvalidRequestException $e) { /* Refresh a completion that won the race. */ }
                $this->collections->refresh($order);
            }
            abort_if($order->fresh()->status==='open',409,'Payment is processing. Wait for confirmation before collecting again.');
        }

        return sendSuccess('Payment link closed.');
    }

    public function receipt(Request $request, string $reference)
    {
        $order = MembershipCollection::where('reference', $reference)->firstOrFail();
        $this->collections->expireDue($order);
        $status = $this->collections->refresh($order);
        $resumeUrl = $status === 'open'
            && parse_url($order->url ?? '', PHP_URL_SCHEME) === 'https'
            && parse_url($order->url ?? '', PHP_URL_HOST) === 'checkout.stripe.com'
                ? '/api/membership-pay/'.$order->reference : null;
        $accountUrl = null;
        if ($order->customer_id && in_array($order->channel, ['marketplace', 'provider_site'], true)) {
            $business = $order->channel === 'provider_site' ? Business::find($order->business_id) : null;
            $accountUrl = StorefrontUrl::path('/my-memberships', $business);
        }
        $message = match ($status) {
            'trialing' => 'Your free trial has started. Your saved card will be charged on the date shown in My memberships unless you cancel.',
            'paid','settling' => 'Payment received. Your membership register has been updated.',
            'past_due','unpaid' => 'Your membership payment is due. Open My memberships for your Stripe invoice.',
            'canceled','incomplete_expired' => 'This membership checkout has ended. Open My memberships to see your access and payments.',
            'expired' => $accountUrl ? 'This checkout has expired. Open your memberships to continue.' : 'Payment link expired. Ask the provider for a new link.',
            default => $request->boolean('cancelled')
                ? ($resumeUrl ? 'Your payment was not completed. You can resume checkout when you are ready.' : 'Your payment was not completed. Return to your membership or ask the provider for a new payment link.')
                : 'Waiting for Stripe to confirm your payment.',
        };

        return response()->view('membership-receipt', compact('message', 'accountUrl', 'resumeUrl'))
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
