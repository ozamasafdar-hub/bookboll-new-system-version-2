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
            'payment_option' => 'nullable|in:monthly,upfront', 'promocode'=>'nullable|string|max:100', 'start_trial' => 'sometimes|boolean', 'accepted_terms' => 'sometimes|boolean', 'terms_fingerprint' => 'nullable|string|size:64']);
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
        return sendSuccess('Membership terms', \App\Support\MembershipPromotion::quote($program,$quote,$request->user('sanctum') ?: $request->user(),$data['promocode'] ?? null,
            !empty($data['brand_owner']) ? 'provider_site' : 'marketplace'));
    }

    private function member(Request $request, int $id): ProviderMember
    {
        $member=\App\Support\MembershipFinancialAccess::financeQuery($request->user())->findOrFail($id);
        abort_unless(\App\Support\MembershipFinancialAccess::canCollect($request->user(),$member),403,'This membership collection belongs to its recorded financial owner.');
        return $member;
    }

    public function link(Request $request, int $id)
    {
        $data = $request->validate(['charge_id' => 'required|integer', 'amount' => 'sometimes|numeric|decimal:0,2|gt:0|max:1000000', 'expected_fee_rate'=>'sometimes|numeric|between:0,100']);
        $member = $this->member($request, $id);
        $order = DB::transaction(fn () => $this->collections->periodOrder($member, $data['charge_id'], $request->user()->id, 'dashboard', null, isset($data['amount']) ? (float)$data['amount'] : null, isset($data['expected_fee_rate']) ? (float)$data['expected_fee_rate'] : null), 3);

        return sendSuccess('Payment link ready', [
            'url' => $this->collections->link($order),
            'fee_rate' => $order->terms['platform_fee']['rate'] ?? 10.0,
            'amount' => \App\Support\Money::toMajor($order->amount_minor, $order->currency),
            'qr_url' => rtrim(config('app.url'), '/').'/api/membership-pay/'.$order->reference,
        ]);
    }

    public function scan(string $reference)
    {
        $order = MembershipCollection::where('reference', $reference)->firstOrFail();
        if ($order->status !== 'open') {
            return redirect('/api/membership-receipts/'.$reference)->header('Cache-Control', 'no-store');
        }
        abort_unless(parse_url($order->url ?? '', PHP_URL_SCHEME) === 'https'
            && parse_url($order->url ?? '', PHP_URL_HOST) === 'checkout.stripe.com', 404);

        return redirect()->away($order->url)->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function close(Request $request, int $id)
    {
        $data = $request->validate(['charge_id' => 'required|integer']);
        $member = $this->member($request, $id);
        $order = MembershipCollection::where('member_id', $member->id)->where('charge_id', $data['charge_id'])->where('status', 'open')->first();
        if ($order) {
            if (! $order->session_id) {
                $this->collections->link($order);
            }
            if ($this->collections->refresh($order) === 'open') {
                app(MembershipCheckoutGateway::class)->expire($order->session_id);
                $this->collections->refresh($order);
            }
        }

        return sendSuccess('Payment link closed.');
    }

    public function receipt(Request $request, string $reference)
    {
        $order = MembershipCollection::where('reference', $reference)->firstOrFail();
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
