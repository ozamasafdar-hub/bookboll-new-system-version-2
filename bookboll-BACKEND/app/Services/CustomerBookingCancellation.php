<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Payment;
use App\Models\User;
use App\Support\AccountAdministration;
use App\Notifications\BookingCancelledUserNotification;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class CustomerBookingCancellation
{
    public const TABLE = 'customer_booking_cancellations';

    public static function timing(Booking $booking): array
    {
        $policy = $booking->creation_context['refundable_window'] ?? [];
        $terms = $booking->financial_context['service_terms'] ?? [];
        $fallback = ($policy['source'] ?? null) === 'preview_recovery_2026_12_20';
        if ($fallback && !(config('preview.enabled') && config('preview.workspace'))) $policy = [];
        $hours = $policy['hours'] ?? $terms['values']['cancellation_hours'] ?? null;
        $zone = $policy['timezone'] ?? $terms['timezone'] ?? null;
        // An undocumented legacy sale cannot be judged by today's settings.
        if ($hours === null || !$zone) {
            return ['hours' => $hours, 'timezone' => $zone, 'cutoff' => null, 'early' => null];
        }
        $date = \App\Support\BookingDate::iso($booking->date);
        return self::slotTiming($date, (string) $booking->getRawOriginal('start_time'), (int) $hours, $zone)
            + ($fallback && $policy ? ['preview_fallback'=>true] : []);
    }

    public static function slotTiming(?string $date, ?string $time, int $hours, string $zone): array
    {
        if (!$date || !preg_match('/(\d{2}:\d{2}(?::\d{2})?)$/', (string) $time, $match)) {
            return ['hours' => $hours, 'timezone' => $zone, 'cutoff' => null, 'early' => null];
        }
        $start = CarbonImmutable::parse($date.' '.$match[1], $zone);
        $deadline = $start->utc()->subHours($hours)->setTimezone($zone);
        return ['hours' => $hours, 'timezone' => $zone, 'cutoff' => $deadline->toIso8601String(), 'early' => now()->lte($deadline)];
    }

    private function ownerBooking(Request $request, bool $lock): Booking
    {
        $data = $request->validate(['booking_id' => 'required|integer', 'fingerprint' => 'nullable|string|size:64', 'cancel_reason' => 'nullable|string|max:255',
            'delivery_method'=>'nullable|in:online,bookboll_credit','customer_agreed'=>'nullable|boolean']);
        $query = Booking::where('user_id', $request->user()->id)->whereKey($data['booking_id']);
        return ($lock ? $query->lockForUpdate() : $query)->firstOrFail();
    }

    private function decision(Booking $booking): array
    {
        abort_unless(in_array($booking->status, ['pending', 'confirmed'], true), 409, 'This booking has already ended or been cancelled.');
        $timing = self::timing($booking);
        $receipts = $booking->payments()->where('method', 'online')->where('status', 'paid')
            ->whereIn('type', ['deposit','remaining','full'])->orderBy('id')->get();
        $creditReceipts = $booking->payments()->where('method','account_credit')->where('status','paid')->get();
        $receiptCurrencies = $receipts->pluck('currency')->filter()->unique();
        $currency = strtoupper((string) ($booking->currency ?: $booking->commission_currency
            ?: ($receiptCurrencies->count() === 1 ? $receiptCurrencies->first() : '')));
        $groups = [];
        $deposit = 0;
        $review = false;
        foreach ($receipts as $p) {
            if (!$currency || strtoupper((string) $p->currency) !== $currency) { $review = true; continue; }
            // A previous custom return can only be topped up through a reviewed
            // portion. Never quote the original sale again on self-cancellation.
            $minor = max(0, Money::toMinor($p->amount, $currency) - ($p->financial_context['partial_refund']['loss_minor'] ?? 0));
            if ($p->type === 'deposit') { $deposit += $minor; continue; }
            if (!$timing['early'] || $p->payment_refund_id || $minor <= 0) continue;
            $key = $p->charge_id ?: $p->payment_intent_id;
            if (!$key) { $review = true; continue; }
            $groups[$key] ??= ['source' => $p->id, 'minor' => 0];
            $groups[$key]['minor'] += $minor;
        }
        $onlinePaid = $booking->payment_method === 'online_payment' && $booking->payment_status === 'fully_paid';
        if ($timing['early'] && $onlinePaid && $receipts->isEmpty() && $creditReceipts->isEmpty() && !$booking->payments()->where('status','refunded')->exists()) $review = true;
        $amount = array_sum(array_column($groups, 'minor'));
        $creditRefund = $timing['early'] ? $creditReceipts->where('type','!=','deposit')->sum(fn($p)=>Money::toMinor($p->amount,$p->currency)) : 0;
        $decision = $timing + ['currency' => $currency, 'refund_minor' => $amount, 'refund_amount' => Money::toMajor($amount, $currency),
            'booking_credit_refund_minor'=>$creditRefund, 'booking_credit_refund_amount'=>Money::toMajor($creditRefund,$currency),'booking_credit_currency'=>$currency,
            'deposit_amount' => Money::toMajor($deposit, $currency), 'deposit_paid' => $deposit > 0 || $booking->hasPaidDeposit(),
            'gateway_fee' => 0, 'groups' => array_values($groups), 'review' => ($timing['early'] && $review) || ($timing['early'] === null && ($onlinePaid || $receipts->whereIn('type', ['remaining','full'])->isNotEmpty() || $creditReceipts->where('type','!=','deposit')->isNotEmpty() || $booking->gift_card_amount > 0))];
        $decision['fingerprint'] = hash('sha256', json_encode([$booking->id, $decision]));
        if ($amount>0 && !$decision['review']) {
            $decision['credit_refund']=app(CreditRefundFunding::class)->preview($receipts->whereIn('type',['full','remaining'])->values());
            // Customers receive their amount/availability, not another party's wallet information.
            $decision['credit_refund']=array_intersect_key($decision['credit_refund'],array_flip(['available','currency','amount_minor','native_balances','review_required','customer_reason']));
            if (config('refund_decisions.enabled')) $decision['credit_refund']['customer_choice']=true;
        }
        return $decision;
    }

    private function display(array $decision, string $state, ?int $bookingId = null): array
    {
        unset($decision['groups']);
        if ($bookingId && ($decision['booking_credit_refund_minor'] ?? 0) > 0) {
            $uses = \App\Models\CustomerBookingCreditUse::where('booking_id', $bookingId)
                ->whereIn('state', ['returned', 'refund_pending'])->get();
            $returned = (int) $uses->where('state', 'returned')->sum(fn($u)=>($decision['booking_credit_currency']??'AUD')===$u->credit->native_currency ? ($u->native_amount_minor ?? $u->amount_minor) : $u->amount_minor);
            $decision['booking_credit_refund_state'] = $returned >= $decision['booking_credit_refund_minor'] ? 'returned' : 'pending';
            $decision['booking_credit_returned_minor'] = min($returned, $decision['booking_credit_refund_minor']);
        }
        return $decision + ['state' => $state];
    }

    public function preview(Request $request)
    {
        $booking = $this->ownerBooking($request, false);
        $saved = DB::table(self::TABLE)->where('booking_id', $booking->id)->first();
        if ($saved) return sendSuccess('Cancellation details', $this->display(json_decode($saved->decision, true), $saved->state, $booking->id));
        return sendSuccess('Cancellation estimate', $this->display($this->decision($booking), 'preview'));
    }

    public function cancel(Request $request)
    {
        {
            abort_if($request->input('delivery_method')==='online',403,config('refund_decisions.enabled')
                ? 'Choose your refund destination in My wallet after approval.'
                : 'Refunds are issued as Bookboll credit. Contact Bookboll from your wallet for a bank refund.');
            $booking=$this->ownerBooking($request,false);
            if (!DB::table(self::TABLE)->where('booking_id',$booking->id)->exists()) {
                $decision=$this->decision($booking);
                if (!$decision['groups']) return $this->cancelWithPlans($request);
                abort_unless($decision['early'] && !$decision['review'] && !empty($decision['credit_refund']['available']),409,'This credit refund needs Bookboll review.');
                return app(PaymentRefundService::class)->withCustomerCreditPlans($booking,$decision['groups'],fn($plans)=>$this->cancelWithPlans($request,$plans));
            }
        }
        return $this->cancelWithPlans($request);
    }

    public function requestCreditReview(Request $request)
    {
        $booking=$this->ownerBooking($request,false);
        $decision=$this->decision($booking);
        abort_unless($decision['early'] && !$decision['review'] && $decision['refund_minor']>0
            && !empty($decision['credit_refund']['review_required']),409,'Review the current refund options first.');
        DB::transaction(function()use($booking,$request){
            foreach ($booking->payments()->where('method','online')->where('status','paid')->whereIn('type',['full','remaining'])->whereNull('payment_refund_id')->lockForUpdate()->get() as $p) {
                DB::table('payment_refund_reviews')->insertOrIgnore(['payment_id'=>$p->id,'business_id'=>$p->financial_context['business_id']??null,
                    'requested_by'=>$request->user()->id,'reason'=>'Customer requests a Bookboll credit refund. Funding shortfall requires review. Booking '.$booking->booking_id,
                    'status'=>'pending','created_at'=>now(),'updated_at'=>now()]);
            }
        });
        return sendSuccess('Sent to Bookboll for review. Your booking and payment are unchanged.');
    }

    public function eventDecision(Booking $booking): array
    {
        $decision = $this->decision($booking);
        $decision['blocked'] = match (true) {
            app(BookingOnlineCollections::class)->active($booking->id) != null => 'Close the open venue payment link first.',
            $decision['review'] || $decision['early'] === null ||
                ($decision['groups'] && empty($decision['credit_refund']['available'])) => 'The venue refund needs a payment review first.',
            default => null,
        };
        return $decision;
    }

    // Acquire the usual receipt locks before closing both records in one transaction.
    public function cancelForEvent(Booking $booking, array $decision, User $moderator, string $reason, \Closure $closeEvent): void
    {
        abort_unless(AccountAdministration::isSuperAdmin($moderator), 403);
        abort_if($decision['blocked'], 409, $decision['blocked'] ?? '');
        $request = Request::create('/admin/moderation/events', 'POST', [
            'booking_id' => $booking->id, 'fingerprint' => $decision['fingerprint'], 'cancel_reason' => $reason,
        ]);
        $request->setUserResolver(fn () => $booking->user);
        $cancel = fn ($plans) => $this->cancelWithPlans($request, $plans, $moderator, $closeEvent);
        if ($decision['groups']) {
            app(PaymentRefundService::class)->withCustomerCreditPlans($booking, $decision['groups'], $cancel);
        } else {
            $cancel([]);
        }
    }

    private function cancelWithPlans(Request $request, array $creditPlans=[], ?User $moderator = null, ?\Closure $closeEvent = null)
    {
        [$id, $created] = DB::transaction(function () use ($request,$creditPlans,$moderator,$closeEvent) {
            app(FinancialHandoverAccounting::class)->lockPayoutOwner();
            $businesses=Payment::where('booking_id',$request->input('booking_id'))->get()
                ->map(fn($p)=>$p->financial_context['business_id']??null)->filter()->unique()->sort();
            \App\Models\Business::whereIn('id',$businesses)->orderBy('id')->lockForUpdate()->get();
            $booking = $this->ownerBooking($request, true);
            if (DB::table(self::TABLE)->where('booking_id', $booking->id)->exists()) {
                abort_if($closeEvent !== null, 409, 'The booking has already been cancelled.');
                return [$booking->id, false];
            }
            $decision = $this->decision($booking);
            abort_if($decision['early'] === null && $decision['review'], 409,
                'Bookboll needs to verify the original refund terms before cancellation. Your booking and payment are unchanged.');
            if ($request->filled('fingerprint')) {
                abort_unless(hash_equals($decision['fingerprint'], $request->input('fingerprint')), 409, 'Your refund estimate changed. Review it again before cancelling.');
            } else {
                // Older clients can still cancel a pending unpaid reservation.
                abort_unless($booking->status === 'pending' && $booking->payment_status === 'pending' && !$decision['deposit_paid'] && !$decision['groups'], 409, 'Review the refund estimate before cancelling.');
            }
            abort_if(app(BookingOnlineCollections::class)->active($booking->id),409,'An arrival payment link is open. Ask the venue to close it before cancelling.');
            $previous = $booking->status;
            $reason = $request->input('cancel_reason');
            if ($closeEvent) $closeEvent($booking);
            $actor = $moderator ?? $request->user();
            $booking->update(['status' => 'cancelled', 'cancelled_by' => $actor->id, 'cancelled_at' => now(), 'cancel_reason' => $reason]);
            processBookingCancellation($booking, $actor->id, $reason, false, $previous, $booking->payment_status, $decision);
            $state = $decision['groups'] ? 'queued' : ($decision['review'] ? 'review' : 'none');
            if ($creditPlans) {
                $decision['credit_issued']=app(PaymentRefundService::class)->creditCancelledBooking($booking,$creditPlans,(int)$actor->id,$moderator);
                $decision['delivery_method']='bookboll_credit';
                $state='credited';
            }
            DB::table(self::TABLE)->insert(['booking_id' => $booking->id, 'decision' => json_encode($decision),
                'state' => $state, 'next_attempt_at' => $state === 'queued' ? now() : null, 'created_at' => now(), 'updated_at' => now()]);
            $context = $booking->creation_context ?? [];
            if ($moderator) $context['event_moderator_id'] = $moderator->id;
            else $context['customer_cancellation'] = true;
            $booking->forceFill(['creation_context' => $context])->saveQuietly();
            return [$booking->id, true];
        });
        if ($created) {
            $booking = Booking::findOrFail($id);
            try {
                expireOpenStripeCheckoutSessionsForBooking($booking);
            } catch (\Throwable $e) { report($e); }
            try {
                app(BookingService::class)->sendBookingNotification($booking, 'cancelled');
                $booking->user?->notify(new BookingCancelledUserNotification($booking));
            } catch (\Throwable $e) { report($e); }
        }
        if ($moderator) return;
        $this->process($id);
        $row = DB::table(self::TABLE)->where('booking_id', $id)->first();
        $booking = Booking::with(['venue:id,name,maps_url', 'payments', 'history.user:id,name'])->findOrFail($id);
        return sendSuccess('Booking cancelled', ['booking' => $booking,
            'cancellation' => $this->display(json_decode($row->decision, true), $row->state, $id)]);
    }

    public function process(int $id): void
    {
        Cache::lock('customer-cancellation:'.$id, 120)->get(function () use ($id) {
            $row = DB::table(self::TABLE)->where('booking_id', $id)->first();
            if (!$row || !in_array($row->state, ['queued','processing'], true) || CarbonImmutable::parse($row->next_attempt_at)->isFuture()) return;
            $decision = json_decode($row->decision, true);
            $state = $decision['review'] ? 'review' : 'refunded';
            $pending = false;
            foreach ($decision['groups'] as $group) {
                try {
                    $result = app(PaymentRefundService::class)->refundCancelledBooking($id, $group['source'], $group['minor']);
                    if (in_array($result, ['failed','canceled','requires_action'], true)) $state = 'review';
                    elseif ($result !== 'succeeded') $pending = true;
                } catch (\Throwable $e) {
                    report($e);
                    if ($e instanceof HttpExceptionInterface && in_array($e->getStatusCode(), [403,404,409,422], true)) $state = 'review';
                    else $pending = true;
                }
            }
            if ($pending && now()->diffInHours($row->created_at, true) < 23) $state = 'processing';
            elseif ($pending) $state = 'review';
            DB::table(self::TABLE)->where('booking_id', $id)->update(['state' => $state,
                'next_attempt_at' => $state === 'processing' ? now()->addMinutes(3) : null, 'updated_at' => now()]);
        });
    }
}
