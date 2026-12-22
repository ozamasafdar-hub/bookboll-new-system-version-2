<?php
namespace App\Services;

use App\Models\{Booking, BookingOnlineCollection, BookingPaymentLink, Payment, StripeSession};
use App\Support\{AccessScope, BookingPaymentSync, Capabilities, CommissionPolicy, Money, StripeMinimumCharge};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** An amount authorised at the desk, settled exactly once by Stripe confirmation. */
class BookingOnlineCollections
{
    public const SOURCE = 'booking_collection';

    public function active(int $bookingId): ?BookingOnlineCollection
    {
        return BookingOnlineCollection::where('booking_id',$bookingId)->whereIn('status',['creating','open'])->first();
    }

    public function start($actor, int $bookingId, ?int $receiptId, $amount = null, ?float $expectedRate = null): array
    {
        $collection = $this->prepare($actor,$bookingId,$receiptId,$amount,$expectedRate);
        return $this->createCheckout($collection);
    }

    public function prepare($actor, int $bookingId, ?int $receiptId, $amount = null, ?float $expectedRate = null, bool $offered = false, bool $pooled = false): BookingOnlineCollection
    {
        return DB::transaction(function () use ($actor,$bookingId,$receiptId,$amount,$expectedRate,$offered,$pooled) {
            $b = Booking::with('listing.venue')->whereKey($bookingId)->lockForUpdate()->firstOrFail();
            abort_unless($actor && $actor->hasCapability(Capabilities::ACCEPT_PAYMENTS) && AccessScope::canCollectBooking($actor,$b),403,'You cannot collect this booking.');
            abort_if($b->status === 'cancelled',409,'This booking is cancelled.');
            $query = $b->payments()->whereIn('type',['full','remaining'])->whereIn('status',['pending','unpaid'])->where('method','!=','online');
            if ($receiptId) $query->whereKey($receiptId);
            $p = $query->lockForUpdate()->first();
            abort_unless($p && !$p->charge_id && !$p->payment_intent_id,422,'Select an unpaid on-arrival balance.');
            abort_if($b->payments()->where('type','deposit')->where('method','online')->where(function ($q) {
                $q->whereIn('status',['pending','unpaid'])->orWhereHas('paymentRefund',fn($r)=>$r->whereNotIn('status',['failed','canceled']));
            })->exists(),409,'The online deposit must be paid and not under refund before collecting the arrival balance.');
            abort_unless($b->origin === 'manual_admin' || ($b->financial_context['channel'] ?? '') === 'admin' || $b->payments()->where('type','deposit')->where('method','online')->where('status','paid')->exists(),422,'This fee applies only to arrival balances from deposits or manually added bookings.');
            $financial = array_merge(AccessScope::bookingFinancialContext($b),$p->financial_context ?? []);
            abort_unless(($financial['operator'] ?? '') === 'bookboll' || (BusinessWalletLedger::enabled() && BusinessWalletLedger::uses($b)),422,'Online collection requires a configured provider wallet. Ask platform support to review this historical booking.');
            $currency = strtoupper($p->currency ?: $b->currency);
            $minor = Money::toMinor($amount ?? $p->amount,$currency);
            abort_unless($minor > 0 && $minor <= 999999999 && ($amount === null || (float)$amount === Money::toMajor($minor,$currency)),422,'Enter a positive amount using the currency’s precision.');
            abort_if(!$pooled && StripeMinimumCharge::isBelowFloor(Money::toMajor($minor,$currency),$currency),422,StripeMinimumCharge::adminMessage(Money::toMajor($minor,$currency),$currency));
            if ($active = $this->active($b->id)) {
                abort_unless((int)$active->source_payment_id === (int)$p->id && $active->amount_minor === $minor,409,'Close the current payment link before changing the amount.');
                return $active;
            }
            $rate = CommissionPolicy::resolve($b->listing,'collection');
            abort_if($expectedRate !== null && $rate['rate'] !== $expectedRate,409,'The online collection fee changed. Refresh and review it.');
            abort_if(!empty($b->financial_context['connect_destination']),422,'This historical connected payment needs platform review before a new collection.');
            return BookingOnlineCollection::create(['uuid'=>(string)Str::uuid(),'booking_id'=>$b->id,'source_payment_id'=>$p->id,
                'actor_id'=>$actor->id,'currency'=>$currency,'amount_minor'=>$minor,'outstanding_minor'=>Money::toMinor($p->amount,$currency),
                'fee_rate'=>$rate['rate'],'fee_source'=>$rate['source'],'fee_minor'=>Money::percentOf($minor,$rate['rate']),
                'status'=>$offered ? 'offered' : 'creating','expires_at'=>$offered ? now()->addDays(7) : now()->addHour(),'context'=>['user_id'=>$b->user_id,'reference'=>$b->booking_id,'financial_context'=>$financial]]);
        },3);
    }

    public function createCheckout(BookingOnlineCollection $collection): array
    {
        if (!$collection->session_id) {
            $client = new \Stripe\StripeClient(config('services.stripe.secret'));
            $urls = app(StripeService::class)->checkoutReturnUrls();
            $session = $client->checkout->sessions->create([
                'mode'=>'payment','success_url'=>$urls['success_url'],'cancel_url'=>$urls['cancel_url'],
                'expires_at'=>$collection->expires_at->timestamp,
                'metadata'=>['source'=>self::SOURCE,'collection_id'=>$collection->id,'booking_id'=>$collection->booking_id,
                    'user_id'=>$collection->context['user_id'],'payment_type'=>'remaining'],
                'line_items'=>[['quantity'=>1,'price_data'=>['currency'=>strtolower($collection->currency),'unit_amount'=>$collection->amount_minor,
                    'product_data'=>['name'=>'Booking '.$collection->context['reference'].' · online collection']]]],
            ],['idempotency_key'=>'booking-collection-'.$collection->uuid]);
            DB::transaction(function () use ($collection,$session) {
                $row = BookingOnlineCollection::whereKey($collection->id)->lockForUpdate()->firstOrFail();
                $row->update(['session_id'=>$session->id,'checkout_url'=>$session->url,'status'=>$row->status === 'paid' ? 'paid' : 'open']);
                StripeSession::firstOrCreate(['session_id'=>$session->id],['booking_id'=>$row->booking_id,'booking_ids'=>[$row->booking_id],'source'=>self::SOURCE,'processed'=>false]);
            });
            $collection->refresh();
        }
        return $this->present($collection);
    }

    public function present(BookingOnlineCollection $c): array
    {
        $status=$c->status;
        if($status==='offered') {
            $p=Payment::find($c->source_payment_id);
            if(!$p || !in_array($p->status,['pending','unpaid']) || Money::toMinor($p->amount,$c->currency)!==$c->outstanding_minor || $c->expires_at->isPast()) $status='outdated';
        }
        $links = app(BookingPaymentLinks::class);
        $link = $c->booking_payment_link_id ? BookingPaymentLink::findOrFail($c->booking_payment_link_id) : null;
        $rows = $link && count($link->collection_ids) > 1
            ? BookingOnlineCollection::whereIn('id', $link->collection_ids)->orderBy('booking_id')->get()
            : collect([$c]);
        return ['id'=>$c->id,'booking_count'=>$rows->count(),'link'=>$link ? $links->url($link) : $c->checkout_url,'payment_link_id'=>$c->session_id,
            'status'=>$status,'payment_id'=>$c->payment_id,'currency'=>$c->currency,'total_amount'=>Money::toMajor($c->amount_minor,$c->currency),
            'checkout_total_amount'=>Money::toMajor($rows->sum('amount_minor'),$c->currency),
            'fee_rate'=>$c->fee_rate,'fee_amount'=>Money::toMajor($c->fee_minor,$c->currency),'online_payment_available'=>true,
            'remaining_amount'=>Money::toMajor(max(0,$c->outstanding_minor-$c->amount_minor-($c->context['reward_minor']??0)),$c->currency)]
            + $links->shareDetails($link, $rows);
    }

    public function close($actor, int $bookingId): void
    {
        $b = Booking::findOrFail($bookingId);
        abort_unless($actor->hasCapability(Capabilities::ACCEPT_PAYMENTS) && AccessScope::canCollectBooking($actor,$b),403);
        $latest = BookingOnlineCollection::where('booking_id',$bookingId)->whereIn('status',['offered','creating','open'])->orderByRaw("CASE WHEN status IN ('creating','open') THEN 0 ELSE 1 END")->latest('id')->first();
        if ($latest?->booking_payment_link_id) { app(BookingPaymentLinks::class)->close($actor,$latest->booking_payment_link_id); return; }
        $c = $this->active($bookingId);
        if (!$c) return;
        abort_unless($c->session_id,409,'The link is still being created. Retry creating it, then close it.');
        $client = new \Stripe\StripeClient(config('services.stripe.secret'));
        $session = $client->checkout->sessions->retrieve($c->session_id);
        if ($session->status === 'open') $session = $client->checkout->sessions->expire($c->session_id);
        abort_unless($session->status === 'expired',409,'This payment has completed or is processing. Wait for confirmation.');
        DB::transaction(function () use ($c) {
            Booking::whereKey($c->booking_id)->lockForUpdate()->firstOrFail();
            BookingOnlineCollection::whereKey($c->id)->whereIn('status',['open','creating'])->update(['status'=>'closed']);
        });
    }

    /** Called inside the Stripe fulfilment transaction; the outer session lock prevents replay. */
    public function settle($session, string $charge, string $intent, $paidAt, ?int $groupCollectionId = null): array
    {
        $c = BookingOnlineCollection::findOrFail($groupCollectionId ?? (int)$session->metadata['collection_id']);
        $b = Booking::whereKey($c->booking_id)->lockForUpdate()->firstOrFail();
        $c = BookingOnlineCollection::whereKey($c->id)->lockForUpdate()->firstOrFail();
        if ($c->status === 'paid') return [$b->id];
        abort_unless(in_array($c->status,['open','creating'],true) && (!$c->session_id || $c->session_id === $session->id)
            && ($groupCollectionId !== null || $c->amount_minor === (int)$session->amount_total) && $c->currency === strtoupper($session->currency)
            && (int)$session->metadata['user_id'] === (int)$c->context['user_id'] && (int)$b->user_id === (int)$c->context['user_id']
            && $b->status !== 'cancelled',409,'This online collection needs review; the booking or payment changed.');
        $p = Payment::whereKey($c->source_payment_id)->lockForUpdate()->firstOrFail();
        abort_unless(in_array($p->status,['pending','unpaid'],true) && Money::toMinor($p->amount,$c->currency) === $c->outstanding_minor,409,'The arrival balance changed. This received payment needs review.');
        $reward = (int)($c->context['reward_minor'] ?? 0);
        $remaining = max(0,$c->outstanding_minor-$c->amount_minor-$reward);
        if ($reward) {
            $discount = Money::toMajor($reward,$c->currency);
            $b->forceFill(['total_price'=>(float)$b->total_price-$discount,
                'discount_amount'=>(float)$b->discount_amount+$discount]);
        }
        $increase = max(0,$c->amount_minor-$c->outstanding_minor);
        if ($increase) {
            $subtotal=(float)$b->subtotal+Money::toMajor($increase,$c->currency);
            $breakdown=$b->payment_breakdown ?? [];
            $breakdown['base_price']=max(0,$subtotal-(float)($breakdown['addon_total'] ?? 0));
            $b->forceFill(['total_price'=>(float)$b->total_price+Money::toMajor($increase,$c->currency),
                'subtotal'=>$subtotal,'payment_breakdown'=>$breakdown])->save();
        }
        // A zero balance is voided, never marked as a second paid receipt.
        $p->forceFill(['amount'=>Money::toMajor($remaining,$c->currency),'status'=>$remaining ? 'pending' : 'cancelled'])->saveQuietly();
        $p->ownedAllocations()->delete();
        $allocations = \App\Support\OwnedVenueAllocation::plan($p->getAttributes(),$p->financial_context ?? []);
        if ($allocations) $p->ownedAllocations()->createMany($allocations);
        $context = array_merge($c->context['financial_context'] ?? [],['channel'=>'dashboard','collection_fee'=>true,
            'collection_id'=>$c->id,'provider_reward_minor'=>$reward,'fee_rate'=>$c->fee_rate,'fee_source'=>$c->fee_source,'fee_type'=>'percentage',
            'fee_minor'=>$c->fee_minor,'net_fee_minor'=>$c->fee_minor,'total_minor'=>$c->amount_minor,'currency'=>$c->currency,
            'processing_fee_policy'=>StripeProcessingFees::POLICY]);
        unset($context['deposit_minor'],$context['connect_destination']);
        $b->forceFill(['payment_breakdown'=>array_merge($b->payment_breakdown ?? [],['remaining_amount'=>Money::toMajor($remaining,$c->currency)])])->save();
        $receipt = Payment::create(['booking_id'=>$b->id,'user_id'=>$b->user_id,'created_by'=>$c->actor_id,'type'=>'remaining',
            'source_type'=>'booking','method'=>'online','status'=>'paid','amount'=>Money::toMajor($c->amount_minor,$c->currency),
            'currency'=>$c->currency,'payment_id'=>'COLLECT-'.$c->uuid,'charge_id'=>$charge,'payment_intent_id'=>$intent,
            'date'=>$paidAt->format('Y-m-d'),'paid_at'=>$paidAt,'financial_context'=>$context,'notes'=>'Online arrival collection']);
        $c->update(['status'=>'paid','session_id'=>$session->id,'payment_id'=>$receipt->id]);

        BookingPaymentSync::syncPaymentStatus($b->fresh());
        app(BusinessWalletLedger::class)->online($b,[$receipt->id]);
        $b->history()->create(['user_id'=>$c->actor_id,'action'=>'online_collection_paid',
            'description'=>"{$c->currency} ".Money::toMajor($c->amount_minor,$c->currency)." received online; {$c->fee_rate}% collection fee. Remaining ".Money::toMajor($remaining,$c->currency).($increase ? '; booking total increased by '.Money::toMajor($increase,$c->currency) : '')]);
        return [$b->id];
    }
}
