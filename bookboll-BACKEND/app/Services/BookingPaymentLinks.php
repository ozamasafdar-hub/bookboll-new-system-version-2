<?php
namespace App\Services;

use App\Models\{Booking, BookingClaim, BookingOnlineCollection, BookingPaymentLink, Invoice, Payment, StripeSession, User};
use App\Support\{AccessScope, Capabilities, Money, WhatsappRecipientNumber};
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{Auth, Crypt, DB};

/** A manually shared invitation. Creating it never changes a receipt or reserves money. */
class BookingPaymentLinks
{
    public const SOURCE='booking_collection_group';

    public function url(BookingPaymentLink $link): string {
        $base=config('preview.enabled') ? 'https://bookboll-marketplace-preview.up.railway.app' : config('booking_claims.url');
        return rtrim($base,'/').'/pay-booking#token='.Crypt::decryptString($link->token_encrypted);
    }

    /** Largest-remainder allocation; ties follow ascending booking ID. */
    public static function allocateTotal(int $total, array $weights): array {
        $sum=array_sum($weights); abort_unless($total>0 && $sum>0,422,'Enter a positive amount.');
        $parts=[];$fractions=[];
        foreach($weights as $id=>$weight){$exact=$total*($weight/$sum);$parts[$id]=(int)floor($exact);$fractions[$id]=$exact-$parts[$id];}
        arsort($fractions,SORT_REGULAR);$left=$total-array_sum($parts);
        foreach(array_keys($fractions) as $id){if($left--<=0)break;$parts[$id]++;}
        abort_unless(min($parts)>0,422,'Increase the amount or select fewer bookings so each receives a payment.');
        return $parts;
    }

    public function issue($actor, array $ids, $amount=null, ?int $receiptId=null, ?float $rate=null, array $expected=[], ?int $cancelAfter=null): BookingPaymentLink {
        abort_unless($cancelAfter===null || in_array($cancelAfter,[10,30,60],true),422,'Choose a valid payment deadline.');
        $ids=array_values(array_unique(array_map('intval',$ids)));sort($ids);
        abort_unless(count($ids)>0 && count($ids)<=100,422,'Choose between 1 and 100 bookings.');
        abort_if(count($ids)>1 && $receiptId!==null,422,'Choose a receipt only for a single booking.');
        return DB::transaction(function () use ($actor,$ids,$amount,$receiptId,$rate,$expected,$cancelAfter) {
            $bookings=Booking::with('user')->whereIn('id',$ids)->orderBy('id')->lockForUpdate()->get();
            abort_unless($bookings->count()===count($ids),404);
            foreach($bookings as $b) abort_unless($actor && $actor->hasCapability(Capabilities::ACCEPT_PAYMENTS) && AccessScope::canCollectBooking($actor,$b),403);
            abort_unless($bookings->pluck('user_id')->unique()->count()===1,422,'Combine bookings for the same customer only.');
            $sources=[];$weights=[];$currencies=[];
            foreach($bookings as $b){
                $q=$b->payments()->whereIn('type',['full','remaining'])->whereIn('status',['pending','unpaid'])->where('method','!=','online');
                if($receiptId)$q->whereKey($receiptId);
                $p=$q->lockForUpdate()->first();abort_unless($p,422,'Select an unpaid on-arrival balance.');
                $currency=strtoupper($p->currency ?: $b->currency);$currencies[]=$currency;$sources[$b->id]=$p;
                $weights[$b->id]=Money::toMinor($p->amount,$currency);
                abort_if(array_key_exists($b->id,$expected) && Money::toMinor($expected[$b->id],$currency)!==$weights[$b->id],409,'An outstanding balance changed. Refresh the bookings before creating a link.');
            }
            abort_unless(count(array_unique($currencies))===1,422,'Choose bookings in the same currency.');
            $currency=$currencies[0];$total=$amount===null?array_sum($weights):Money::toMinor($amount,$currency);
            abort_unless($total>0 && $total<=999999999 && ($amount===null || (float)$amount===Money::toMajor($total,$currency)),422,'Enter a positive amount using the currency’s precision.');
            abort_if(\App\Support\StripeMinimumCharge::isBelowFloor(Money::toMajor($total,$currency),$currency),422,\App\Support\StripeMinimumCharge::adminMessage(Money::toMajor($total,$currency),$currency));
            $parts=self::allocateTotal($total,$weights);
            $existing=BookingOnlineCollection::where('booking_id',$ids[0])->whereIn('status',['offered','creating','open'])->latest('id')->first();
            if($existing?->booking_payment_link_id) {
                $old=BookingPaymentLink::find($existing->booking_payment_link_id);
                $oldRows=BookingOnlineCollection::whereIn('id',$old?->collection_ids ?? [])->orderBy('booking_id')->get();
                if($old && $old->cancel_after_minutes===$cancelAfter && (!$old->cancel_unpaid_at || $old->cancel_unpaid_at->isFuture()) && $old->status!=='closed' && $old->expires_at->isFuture() && $bookings->every(fn($b)=>!in_array($b->status,['cancelled','refunded'])) && $oldRows->pluck('booking_id')->map(fn($id)=>(int)$id)->all()===$ids
                    && $oldRows->every(fn($c)=>$c->amount_minor===$parts[$c->booking_id])
                    && ($receiptId===null || (int)$existing->source_payment_id===$receiptId)
                    && ($rate===null || (float)$existing->fee_rate===$rate)
                    && $oldRows->every(fn($c)=>in_array($c->status,['offered','creating','open'],true)
                        && $c->expires_at->isFuture() && in_array(Payment::find($c->source_payment_id)?->status,['pending','unpaid'])
                        && Money::toMinor(Payment::find($c->source_payment_id)?->amount ?? 0,$c->currency)===$c->outstanding_minor)) return $old;
            }
            abort_if(BookingPaymentLink::whereIn('id',BookingOnlineCollection::whereIn('booking_id',$ids)->pluck('booking_payment_link_id'))
                ->whereNotNull('cancel_unpaid_at')->whereNull('deadline_processed_at')->where('status','!=','closed')->exists(),409,'Close the existing timed payment link before replacing it.');
            $collections=[];
            foreach($bookings as $b) {
                abort_if(app(BookingOnlineCollections::class)->active($b->id),409,'Close the current checkout before creating a different link.');
                $collections[]=app(BookingOnlineCollections::class)->prepare($actor,$b->id,$sources[$b->id]->id,Money::toMajor($parts[$b->id],$currency),$rate,true,count($ids)>1);
            }
            abort_unless(collect($collections)->pluck('currency')->unique()->count()===1,422,'Choose bookings in the same currency.');
            $token=bin2hex(random_bytes(32));
            $link=BookingPaymentLink::create(['actor_id'=>$actor->id,'token_hash'=>hash('sha256',$token),'token_encrypted'=>Crypt::encryptString($token),
                'collection_ids'=>collect($collections)->pluck('id')->all(),'requires_account'=>$bookings->first()->user?->email==='walkin@bookboll.local',
                'expires_at'=>now()->addDays(7),'cancel_after_minutes'=>$cancelAfter,'cancel_unpaid_at'=>$cancelAfter?now()->addMinutes($cancelAfter):null]);
            foreach($collections as $c) $c->update(['booking_payment_link_id'=>$link->id]);
            ServiceNotices::bookingLink($link,$bookings->first());
            return $link;
        },3);
    }

    public function create(Request $r) {
        $data=$r->validate(['booking_ids'=>'required|array|min:1|max:100','booking_ids.*'=>'required|integer|distinct','amount'=>'nullable|numeric|gt:0','expected_amounts'=>'sometimes|array','expected_amounts.*'=>'numeric|min:0']);
        $link=$this->issue($r->user(),$data['booking_ids'],$data['amount']??null,null,null,$data['expected_amounts']??[]);
        return sendSuccess('Payment link ready',$this->staffSummary($link));
    }

    public function options(Request $r) {
        $data=$r->validate(['booking_ids'=>'required|array|min:1|max:100','booking_ids.*'=>'required|integer|distinct']);
        $bookings=Booking::with('listing.venue','payments')->whereIn('id',$data['booking_ids'])->orderBy('id')->get();
        abort_unless($bookings->count()===count($data['booking_ids']),404);
        $rows=[];
        foreach($bookings as $b) {
            abort_unless($r->user()->hasCapability(Capabilities::ACCEPT_PAYMENTS) && AccessScope::canCollectBooking($r->user(),$b),403);
            $p=$b->payments->first(fn($p)=>in_array($p->type,['full','remaining']) && in_array($p->status,['pending','unpaid']) && $p->method!=='online');
            $ready=$p && $b->status!=='cancelled' && app(ProviderStripeService::class)->available($b->listing->venue);
            $rows[]=['id'=>$b->id,'reference'=>$b->booking_id,'listing'=>$b->listing->name,'date'=>substr((string)$b->date,0,10),
                'start_time'=>$b->start_time,'end_time'=>$b->end_time,'currency'=>$p?->currency ?: $b->currency,'amount'=>(float)($p?->amount ?? 0),'booking_total'=>(float)$b->total_price,
                'fee_rate'=>\App\Support\CommissionPolicy::resolve($b->listing,'collection')['rate'],'available'=>(bool)$ready];
        }
        return sendSuccess('Payment link options',['bookings'=>$rows]);
    }

    public function staffSummary(BookingPaymentLink $link): array {
        $rows=BookingOnlineCollection::whereIn('id',$link->collection_ids)->orderBy('booking_id')->get();
        $currency=$rows->first()->currency;
        return $this->shareDetails($link, $rows) + [
            'id'=>$link->id,'link'=>$this->url($link),'currency'=>$currency,'total_amount'=>Money::toMajor($rows->sum('amount_minor'),$currency),
            'booking_ids'=>$rows->pluck('booking_id')->all(),'fee_rates'=>$rows->pluck('fee_rate')->unique()->values()->all(),
        ];
    }

    /** The booking form and the collection drawer share the same customer-facing deadline. */
    public function shareDetails(?BookingPaymentLink $link, Collection $rows): array
    {
        // Starting checkout can shorten the usable lifetime of a link. Only the
        // separately configured cancellation deadline can release unpaid slots.
        $expires = $link?->expires_at;
        foreach ($rows as $row) {
            if ($link && $row->status === 'offered') continue;
            if ($row->expires_at && (!$expires || $row->expires_at->lt($expires))) {
                $expires = $row->expires_at;
            }
        }

        // Use the timezone agreed at booking. Mixed or legacy snapshots have no
        // single reliable venue clock, so the client can fall back to UTC.
        $zones = $rows->pluck('context.financial_context.service_terms.timezone')->unique();
        $zone = $zones->count() === 1 ? $zones->first() : null;
        return [
            'status' => $link?->status ?? $rows->first()->status,
            'requires_account' => (bool) $link?->requires_account,
            'booking_references' => $rows->pluck('context.reference')
                ->filter(fn ($ref) => is_string($ref) && trim($ref) !== '')->values()->all(),
            'venue_timezone' => $zone && in_array($zone, \DateTimeZone::listIdentifiers(), true) ? $zone : null,
            'expires_at' => $expires?->toIso8601String(),
            'cancel_unpaid_at' => $link?->cancel_unpaid_at?->toIso8601String(),
            'cancel_after_minutes' => $link?->cancel_after_minutes,
        ];
    }

    private function find(string $token): BookingPaymentLink {
        abort_unless(preg_match('/^[a-f0-9]{64}$/D',$token),404,'This payment link is invalid.');
        $link=BookingPaymentLink::where('token_hash',hash('sha256',$token))->first();
        abort_unless($link && $link->expires_at->isFuture() && $link->status!=='closed' && (!$link->cancel_unpaid_at || $link->cancel_unpaid_at->isFuture() || $link->status==='paid'),410,'This link is no longer available. Please contact the venue.');
        return $link;
    }

    public function inspect(Request $r) {
        $link=$this->find((string)$r->input('token'));
        $rows=BookingOnlineCollection::whereIn('id',$link->collection_ids)->get();
        $bookings=Booking::with('listing','venue')->whereIn('id',$rows->pluck('booking_id'))->get()->keyBy('id');
        $available=$rows->every(function($c)use($bookings){$b=$bookings->get($c->booking_id);$p=Payment::find($c->source_payment_id);
            return $b && !in_array($b->status,['cancelled','refunded']) && in_array($c->status,['offered','creating','open','paid'])
                && ($c->status==='paid' || ($p && in_array($p->status,['pending','unpaid']) && Money::toMinor($p->amount,$c->currency)===$c->outstanding_minor));});
        abort_unless($available,409,'This booking or balance has changed. Please ask the venue for an updated link.');
        return sendSuccess('Booking payment',['cancel_unpaid_at'=>$link->cancel_unpaid_at?->toIso8601String(),'status'=>$link->status,'requires_account'=>$link->requires_account,
            'currency'=>$rows->first()->currency,'amount'=>Money::toMajor($rows->sum('amount_minor'),$rows->first()->currency),
            'bookings'=>$rows->map(function($c)use($bookings){$b=$bookings[$c->booking_id];return [
                'reference'=>$b->booking_id,'listing'=>$b->listing?->name,'venue'=>$b->venue?->name,
            'cancellation_terms'=>\App\Support\CustomerServiceTerms::booking($b, true),
                'date'=>substr((string)$b->date,0,10),'start_time'=>$b->start_time,'end_time'=>$b->end_time,
                'amount'=>Money::toMajor($c->amount_minor,$c->currency)];})->values()])->header('Cache-Control','no-store');
    }

    public function rewardPreview(string $token, User $customer): ?array
    {
        $link = $this->find($token);
        if ($link->status !== 'offered') return null;
        $rows = BookingOnlineCollection::whereIn('id',$link->collection_ids)->orderBy('booking_id')->get();
        $bookings = Booking::with('listing.venue')->whereIn('id',$rows->pluck('booking_id'))->get()->keyBy('id');
        return $this->rewardOffer($link, $rows, $bookings, $customer, false);
    }

    private function rewardOffer($link, $rows, $bookings, User $customer, bool $lock): ?array
    {
        if (!$rows->count() || $customer->status !== User::ACTIVE || $customer->email === 'walkin@bookboll.local') return null;
        $provider = null;
        $discountable = true;
        foreach ($rows as $row) {
            $booking = $bookings->get($row->booking_id);
            if (!$booking?->listing || !empty($booking->loyalty_policy['provider_rule_id'])
                || (!$link->requires_account && (int)$booking->user_id !== $customer->id)
                || ($link->claimed_by && (int)$link->claimed_by !== $customer->id)
                || \App\Support\BookingPromotion::bookbollOwned($booking->listing)) return null;
            $business = \App\Support\CommissionPolicy::businessFor($booking->listing);
            if (!$business || ($provider && $provider !== $business->id)
                || (int)($row->context['financial_context']['business_id'] ?? $business->id) !== $business->id) return null;
            $provider = $business->id;
            if ($booking->discount_amount > 0 || $row->amount_minor > $row->outstanding_minor) $discountable = false;
        }
        $offer = app(ProviderRewards::class)->quote($customer, $booking->listing, $row->currency, $rows->sum('amount_minor'), $lock);
        if (!$offer) return null;
        if (!$discountable || $offer['fee_base_minor'] < $rows->count()) $offer['points_used'] = 0;
        $offer['kind'] = 'booking_link';
        $offer['proof'] = hash_hmac('sha256', 'link:'.$link->id, $offer['proof']);
        return $offer;
    }

    public function checkout(Request $r) {
        $link=$this->find((string)$r->input('token'));
        $actor=Auth::guard('sanctum')->user();
        $r->validate(['provider_reward'=>'nullable|string|size:64']);
        $collections=$this->prepareCheckout($link,$actor,$r->input('provider_reward'));
        $link->refresh();
        if($link->status==='paid') return sendSuccess('Already paid',['paid'=>true]);
        if(!$link->session_id) {
            $urls=app(StripeService::class)->checkoutReturnUrls();
            $first=$collections->first();
            try {
                $session=(new \Stripe\StripeClient(config('services.stripe.secret')))->checkout->sessions->create([
                'mode'=>'payment','success_url'=>$urls['success_url'],'cancel_url'=>$urls['cancel_url'],
                'expires_at'=>$first->expires_at->timestamp,
                'metadata'=>['source'=>self::SOURCE,'booking_payment_link_id'=>$link->id,'booking_id'=>$first->booking_id,
                    'user_id'=>$first->context['user_id'],'payment_type'=>'remaining'],
                'line_items'=>$collections->map(fn($c)=>['quantity'=>1,'price_data'=>['currency'=>strtolower($c->currency),'unit_amount'=>$c->amount_minor,
                    'product_data'=>['name'=>'Booking '.$c->context['reference'].' · online collection']]])->all(),
                ],['idempotency_key'=>'booking-payment-link-'.$link->id]);
            } catch (\Stripe\Exception\InvalidRequestException $e) {
                // A definite rejection has no chargeable session. Keep ambiguous transport failures retryable.
                DB::transaction(function () use ($link) {
                    $row=BookingPaymentLink::whereKey($link->id)->lockForUpdate()->firstOrFail();
                    if ($row->status !== 'creating' || $row->session_id) return;
                    $row->update(['status'=>'closed']);
                    BookingOnlineCollection::whereIn('id',$row->collection_ids)->where('status','creating')->update(['status'=>'closed']);
                });
                throw $e;
            }
            DB::transaction(function()use($link,$session,$collections){
                $row=BookingPaymentLink::whereKey($link->id)->lockForUpdate()->firstOrFail();
                $row->update(['session_id'=>$session->id,'checkout_url'=>$session->url,'status'=>$row->status==='paid'?'paid':'open']);
                BookingOnlineCollection::whereIn('id',$row->collection_ids)->where('status','creating')->update(['session_id'=>$session->id,'status'=>'open']);
                StripeSession::firstOrCreate(['session_id'=>$session->id],['booking_id'=>$collections->first()->booking_id,
                    'booking_ids'=>$collections->pluck('booking_id')->all(),'source'=>self::SOURCE,'processed'=>false]);
            });
            $link->refresh();
        }
        return sendSuccess('Continue to payment',['checkout_url'=>$link->checkout_url])->header('Cache-Control','no-store');
    }

    public function prepareCheckout(BookingPaymentLink $link, ?User $customer, ?string $proof = null) {
        return DB::transaction(function()use($link,$customer,$proof){
            // Always lock bookings before links/collections; matches collection/refund paths.
            $ids=BookingOnlineCollection::whereIn('id',$link->collection_ids)->pluck('booking_id');
            $bookings=Booking::whereIn('id',$ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $link=BookingPaymentLink::whereKey($link->id)->lockForUpdate()->firstOrFail();
            abort_unless($link->expires_at->isFuture() && $link->status!=='closed' && (!$link->cancel_unpaid_at || $link->cancel_unpaid_at->isFuture() || $link->status==='paid'),410,'This payment link has expired.');
            if($link->requires_account) {
                abort_unless($customer,401,'Sign in or create your Bookboll account to continue.');
                abort_unless($customer->status===User::ACTIVE && $customer->email!=='walkin@bookboll.local',403,'Use an active personal account.');
                abort_if($link->claimed_by && (int)$link->claimed_by!==$customer->id,403,'This link is already connected to another customer.');
            }
            $rows=BookingOnlineCollection::whereIn('id',$link->collection_ids)->orderBy('booking_id')->lockForUpdate()->get();
            if($link->status==='paid') return $rows;
            if ($link->status !== 'offered') {
                $accepted = $rows->first()->context['reward_proof'] ?? null;
                abort_if(($accepted && $customer?->id !== (int)$rows->first()->context['user_id'])
                    || ($proof && $accepted !== $proof),409,'This checkout has changed. Refresh your payment link.');
            }
            foreach($rows as $c) {
                $b=$bookings[$c->booking_id];$p=Payment::whereKey($c->source_payment_id)->lockForUpdate()->firstOrFail();
                abort_unless(!in_array($b->status,['cancelled','refunded']) && in_array($c->status,['offered','creating','open'])
                    && in_array($p->status,['pending','unpaid']) && Money::toMinor($p->amount,$c->currency)===$c->outstanding_minor,409,'The booking or arrival balance changed. Ask the venue for an updated link.');
                $other=BookingOnlineCollection::where('booking_id',$b->id)->where('id','!=',$c->id)->whereIn('status',['creating','open'])->exists();
                abort_if($other,409,'Another checkout is open for this booking. Please contact the venue.');
                if($link->requires_account && !$link->claimed_by) {
                    abort_unless($b->user?->email==='walkin@bookboll.local' || (int)$b->user_id===$customer->id,409,'This booking is already linked to another customer.');
                    $claim=BookingClaim::where('booking_id',$b->id)->lockForUpdate()->first();
                    if($claim && !$claim->claimed_at) {
                        $matches=$claim->channel==='email' ? strtolower($customer->email)===strtolower($claim->contact)
                            : WhatsappRecipientNumber::normalize($customer->phone,$customer->country?->iso2)===ltrim($claim->contact,'+');
                        abort_unless($matches,403,'Sign in with the contact details the venue added to this booking.');
                        $claim->update(['claimed_at'=>now(),'claimed_by'=>$customer->id]);
                    }
                    $old=$b->user_id;
                    $b->update(['user_id'=>$customer->id]);
                    Payment::where('booking_id',$b->id)->where('user_id',$old)->update(['user_id'=>$customer->id]);
                    Invoice::where('booking_id',$b->id)->where('user_id',$old)->update(['user_id'=>$customer->id]);
                    $b->history()->create(['action'=>'booking_claimed','user_id'=>$customer->id,'description'=>'Customer signed in through the shared payment link.']);
                }
                abort_unless((int)$b->user_id===(int)($link->requires_account ? $customer->id : $c->context['user_id']),409,'The customer on this booking changed.');
                if($c->status==='offered') $c->update(['status'=>'creating','expires_at'=>now()->addHour(),
                    'context'=>array_merge($c->context,['user_id'=>$b->user_id])]);
                abort_unless($c->expires_at->isFuture(),410,'This checkout has expired. Ask the venue for a new link.');
            }
            if($link->requires_account && !$link->claimed_by) $link->update(['claimed_by'=>$customer->id]);
            if($link->status==='offered') {
                $offer = $customer ? $this->rewardOffer($link,$rows,$bookings,$customer,true) : null;
                abort_if($proof && (!$offer || !$offer['points_used'] || !hash_equals($offer['proof'],$proof)),409,'Review your provider points and try again.');
                if ($offer) {
                    $items = $rows->pluck('amount_minor','id')->all();
                    if ($proof) {
                        $items = self::allocateTotal($offer['fee_base_minor'],$items);
                        foreach ($rows as $row) {
                            $amount = $items[$row->id];
                            $row->update(['context'=>array_merge($row->context, [
                                'reward_minor'=>$row->amount_minor-$amount,'reward_proof'=>$proof,
                            ]), 'amount_minor'=>$amount, 'fee_minor'=>Money::percentOf($amount,$row->fee_rate)]);
                        }
                    }
                    app(ProviderRewards::class)->record($offer,$items,(bool)$proof);
                }
                $link->update(['status'=>'creating']);
            }
            return $rows;
        },3);
    }

    public function close($actor,int $id): void {
        $link=BookingPaymentLink::findOrFail($id);
        $rows=BookingOnlineCollection::whereIn('id',$link->collection_ids)->get();
        foreach($rows as $c) abort_unless($actor->hasCapability(Capabilities::ACCEPT_PAYMENTS) && AccessScope::canCollectBooking($actor,Booking::findOrFail($c->booking_id)),403);
        abort_if($link->status==='creating' && !$link->session_id,409,'Checkout is being prepared. Please retry shortly.');
        if($link->session_id) {
            $client=new \Stripe\StripeClient(config('services.stripe.secret'));
            $session=$client->checkout->sessions->retrieve($link->session_id);
            if($session->status==='open') $session=$client->checkout->sessions->expire($session->id);
            abort_unless($session->status==='expired',409,'Payment is completed or processing. Wait for confirmation.');
        }
        DB::transaction(function()use($link,$rows){
            Booking::whereIn('id',$rows->pluck('booking_id'))->orderBy('id')->lockForUpdate()->get();
            $locked=BookingPaymentLink::whereKey($link->id)->lockForUpdate()->firstOrFail();
            abort_if($locked->session_id!==$link->session_id || $locked->status==='paid' || ($locked->status==='creating' && !$locked->session_id),409,'Checkout is processing. Please retry shortly.');
            $locked->update(['status'=>'closed','deadline_processed_at'=>now()]);
            BookingOnlineCollection::whereIn('id',$link->collection_ids)->whereIn('status',['offered','creating','open'])->update(['status'=>'closed']);
        });
    }

    /** A cancelled/expired checkout releases collection locks, never the booked slots. */
    public function expireSession(string $sessionId): void {
        $link=BookingPaymentLink::where('session_id',$sessionId)->first();
        if(!$link) return;
        $ids=BookingOnlineCollection::whereIn('id',$link->collection_ids)->pluck('booking_id');
        Booking::whereIn('id',$ids)->orderBy('id')->lockForUpdate()->get();
        $link=BookingPaymentLink::whereKey($link->id)->lockForUpdate()->firstOrFail();
        if($link->status==='paid') return;
        $link->update(['status'=>'closed']);
        BookingOnlineCollection::whereIn('id',$link->collection_ids)->whereIn('status',['creating','open'])->update(['status'=>'closed']);
    }

    public function settle($session,string $charge,string $intent,$paidAt): array {
        $link=BookingPaymentLink::findOrFail((int)$session->metadata['booking_payment_link_id']);
        $rows=BookingOnlineCollection::whereIn('id',$link->collection_ids)->orderBy('booking_id')->get();
        Booking::whereIn('id',$rows->pluck('booking_id'))->orderBy('id')->lockForUpdate()->get();
        $link=BookingPaymentLink::whereKey($link->id)->lockForUpdate()->firstOrFail();
        if($link->status==='paid') return $rows->pluck('booking_id')->all();
        abort_unless(in_array($link->status,['creating','open']) && (!$link->session_id || $link->session_id===$session->id)
            && $rows->sum('amount_minor')===(int)$session->amount_total && $rows->every(fn($c)=>$c->currency===strtoupper($session->currency)),409,'Combined checkout does not match its recorded amounts.');
        $ids=[];
        foreach($rows as $c) $ids=array_merge($ids,app(BookingOnlineCollections::class)->settle($session,$charge,$intent,$paidAt,$c->id));
        $link->update(['status'=>'paid','session_id'=>$session->id]);
        return $ids;
    }
}
