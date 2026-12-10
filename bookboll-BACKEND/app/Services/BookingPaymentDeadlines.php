<?php
namespace App\Services;

use App\Models\{Booking, BookingOnlineCollection, BookingPaymentLink, Payment};
use App\Support\Money;
use Illuminate\Support\Facades\DB;

class BookingPaymentDeadlines
{
    /** Read-only presentation of the payment deadline, scoped to each booking's collection. */
    public static function attachStatus($bookings): void
    {
        $bookings=collect($bookings);
        $eligible=$bookings->filter(fn($b)=>in_array($b->status,['pending','confirmed']) && !in_array($b->payment_status,['fully_paid','deposit_paid','cancelled','payment_skipped']));
        $states=[];
        if ($eligible->isNotEmpty()) {
            $rows=DB::table('booking_online_collections as c')->join('booking_payment_links as l','l.id','=','c.booking_payment_link_id')
                ->whereIn('c.booking_id',$eligible->pluck('id'))->whereNotNull('l.cancel_unpaid_at')->whereNull('l.deadline_processed_at')
                ->where('l.status','!=','paid')->where('c.status','!=','paid')
                ->whereNotExists(function($q){$q->selectRaw('1')->from('payments as p')->whereColumn('p.booking_id','c.booking_id')->whereIn('p.type',['full','deposit','remaining','booking'])->where('p.status','paid');})
                ->orderBy('l.cancel_unpaid_at')->get(['c.booking_id','c.amount_minor','c.currency','l.cancel_unpaid_at']);
            foreach($rows as $row) $states[$row->booking_id] ??= ['deadline'=>\Carbon\Carbon::parse($row->cancel_unpaid_at)->toIso8601String(),'amount'=>Money::toMajor($row->amount_minor,$row->currency)];
        }
        foreach($bookings as $b) $b->setRelation('timedPaymentState',$states[$b->id]??[]);
    }

    public function sweep(): int
    {
        $count=0;
        foreach (BookingPaymentLink::whereNotNull('cancel_unpaid_at')->where('cancel_unpaid_at','<=',now())
            ->whereNull('deadline_processed_at')->orderBy('id')->limit(200)->get() as $link) {
            try { $count += $this->expire($link); }
            catch (\Throwable $e) { report($e); } // Retry safely; never cancel without processor evidence.
        }
        return $count;
    }

    public function expire(BookingPaymentLink $link): int
    {
        return DB::transaction(function () use ($link) {
            $ids=BookingOnlineCollection::whereIn('id',$link->collection_ids)->pluck('booking_id');
            $bookings=Booking::whereIn('id',$ids)->orderBy('id')->lockForUpdate()->get();
            $link=BookingPaymentLink::whereKey($link->id)->lockForUpdate()->firstOrFail();
            if (!$link->cancel_unpaid_at || $link->cancel_unpaid_at->isFuture() || $link->deadline_processed_at) return 0;
            if ($link->status==='paid') { $link->update(['deadline_processed_at'=>now()]); return 0; }
            // A request may be between the Stripe call and saving its session ID.
            if ($link->status==='creating' && !$link->session_id) return 0;
            if ($link->session_id) {
                $client=new \Stripe\StripeClient(config('services.stripe.secret'));
                $session=$client->checkout->sessions->retrieve($link->session_id);
                if ($session->status==='open') $session=$client->checkout->sessions->expire($link->session_id);
                // Includes delayed payment methods and a paid session whose webhook is late.
                $unpaid=($session->payment_status ?? null)==='unpaid';
                $safe=$session->status==='expired' && $unpaid;
                if (!$safe && $unpaid && $session->status==='complete' && $session->payment_intent) {
                    $intent=$client->paymentIntents->retrieve(is_string($session->payment_intent)?$session->payment_intent:$session->payment_intent->id);
                    $safe=in_array($intent->status,['canceled','requires_payment_method'],true);
                }
                if (!$safe) return 0;
            }
            $rows=BookingOnlineCollection::whereIn('id',$link->collection_ids)->lockForUpdate()->get()->keyBy('booking_id');
            // Another checkout must be resolved before releasing any of its slots.
            if (BookingOnlineCollection::whereIn('booking_id',$ids)->whereNotIn('id',$link->collection_ids)->whereIn('status',['creating','open'])->exists()) return 0;
            $count=0;
            foreach ($bookings as $b) {
                $c=$rows[$b->id];
                $p=Payment::whereKey($c->source_payment_id)->lockForUpdate()->first();
                if ($c->status==='paid' || !in_array($b->status,['pending','confirmed']) || !$p
                    || !in_array($p->status,['pending','unpaid']) || Money::toMinor($p->amount,$c->currency)!==$c->outstanding_minor
                    || $b->payments()->whereIn('type',['full','deposit','remaining','booking'])->where('status','paid')->exists()) continue;
                $previous=$b->status;$paymentStatus=$b->payment_status;
                $reason='Payment link was not paid within '.$link->cancel_after_minutes.' minutes';
                $b->update(['status'=>'cancelled','cancelled_at'=>now(),'cancelled_by'=>null,'cancel_reason'=>$reason]);
                processBookingCancellation($b,null,$reason,true,$previous,$paymentStatus);
                \App\Models\BookingClaim::where('booking_id',$b->id)->whereNull('claimed_at')->update(['expires_at'=>now()]);
                $count++;
            }
            BookingOnlineCollection::whereIn('id',$link->collection_ids)->whereIn('status',['offered','creating','open'])->update(['status'=>'closed']);
            $link->update(['status'=>'closed','deadline_processed_at'=>now()]);
            return $count;
        },3);
    }
}
