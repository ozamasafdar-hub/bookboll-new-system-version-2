<?php

namespace App\Services;

use App\Models\{ClassSubscription, CustomerDocument, Payment, ProviderMember, ProviderMemberPayment};
use Illuminate\Support\Facades\DB;

/** Each receipt remains individually revocable. Only the outgoing email is grouped. */
final class ReceiptNotices
{
    public static function stage(CustomerDocument $doc): void
    {
        $out = app(NotificationOutbox::class);
        $out->document($doc);
        if (!in_array($doc->kind,['payment','member'],true)) return;
        $payment = $doc->kind==='payment' ? Payment::find($doc->source_id) : null;
        $booking = $payment?->booking;
        $leader = $doc;
        if ($payment && $doc->customer_id && ($booking || $payment->source_type==='membership')) {
            // Match by the checkout or an explicit credit allocation, never by contact or time alone.
            $parent = $payment;
            if ($payment->method==='account_credit') {
                $parent = Payment::where('booking_id',$payment->booking_id)->where('user_id',$payment->user_id)
                    ->where('financial_context->booking_credit_tender_id',$payment->id)->where('status','paid')->first() ?? $payment;
            }
            $parts = $booking && str_starts_with((string)$parent->payment_intent_id,'pi_')
                ? Payment::where('payment_intent_id',$parent->payment_intent_id)->whereNotNull('booking_id')
                    ->where('status','paid')->where('currency',$payment->currency)->get()
                : collect([$parent]);
            $ids = $parts->flatMap(fn($p)=>[$p->id,$p->financial_context['booking_credit_tender_id'] ?? null])->filter();
            if ($ids->count()>1) {
                $candidate = CustomerDocument::where('kind','payment')->where('customer_id',$doc->customer_id)
                    ->whereIn('source_id',$ids)->where('id','<',$doc->id)->whereNull('emailed_at')
                    ->whereIn('id',DB::table(NotificationOutbox::TABLE)->where('source','document')
                        ->where('state','pending')->where('attempts',0)->select('source_id'))->oldest('id')->first();
                if ($candidate && app(DocumentDelivery::class)->recipient($candidate)===app(DocumentDelivery::class)->recipient($doc)) {
                    $primary = self::pending('document',$candidate->id)->lockForUpdate()->first();
                    if ($primary && (string)$candidate->generation===$primary->revision) {
                        $leader = $candidate;
                        self::include('document',$doc->id,$leader);
                    }
                }
            }
        }
        if ($booking && $booking->customer_status==='confirmed') {
            self::include('booking',$booking->id,$leader,'booking_confirmation',$doc->customer_id);
        }
        if ($m=self::member($doc,$payment)) {
            $email = $m instanceof ClassSubscription ? $m->customer_email : $m->email;
            if ($email && !strcasecmp($email,app(DocumentDelivery::class)->recipient($doc) ?? '')) {
                self::include($m instanceof ClassSubscription?'subscription':'member_access',$m->id,$leader,'member_started');
            }
        }
    }

    private static function member(CustomerDocument $doc,?Payment $payment)
    {
        if ($doc->kind==='member') return ProviderMember::find(ProviderMemberPayment::find($doc->source_id)?->member_id);
        if ($payment?->subscription_id) return $payment->subscription;
        if ($payment?->source_type==='membership') return ProviderMember::find($payment->financial_context['member_id'] ?? null);
        return null;
    }

    private static function pending(string $source,int $id)
    {
        return DB::table(NotificationOutbox::TABLE)->where(['source'=>$source,'source_id'=>$id,
            'audience'=>'client','channel'=>'email','attempts'=>0,'state'=>'pending']);
    }

    private static function include(string $source,int $id,CustomerDocument $leader,?string $event=null,?int $owner=null): void
    {
        self::pending($source,$id)->when($event,fn($q)=>$q->where('event',$event))
            ->when($owner,fn($q)=>$q->where('recipient_id',$owner))
            ->update(['state'=>'suppressed','reason'=>'included_in_'.$leader->id,'updated_at'=>now()]);
    }

    public static function content(CustomerDocument $doc): array
    {
        $rows = DB::table(NotificationOutbox::TABLE)->where('reason','included_in_'.$doc->id)
            ->where('state','suppressed')->get();
        $docs = [$doc];
        foreach ($rows->where('source','document') as $row) {
            $other = CustomerDocument::find($row->source_id);
            if ($other && (int)$other->customer_id===(int)$doc->customer_id
                && app(NotificationAudience::class)->documentCurrent($other,$row)
                && app(DocumentDelivery::class)->recipient($other)===app(DocumentDelivery::class)->recipient($doc)) $docs[]=$other;
        }
        $items = [];
        $title = $doc->snapshot['title'];
        foreach ($docs as $receipt) {
            $payment = $receipt->kind==='payment' ? Payment::find($receipt->source_id) : null;
            $b = $payment?->booking;
            $line = '';
            if ($b && $b->customer_status==='confirmed') {
                if ($rows->where('event','booking_confirmation')->contains('source_id',$b->id)) $title='Booking confirmed · Receipt';
                $line = ServiceNotices::bookingSummary($b);
            }
            if ($m = self::member($receipt,$payment)) {
                $address = $m instanceof ClassSubscription ? $m->customer_email : $m->email;
                if ($address && !strcasecmp($address,app(DocumentDelivery::class)->recipient($receipt) ?? '')) {
                    $terms = ServiceNotices::terms($m);
                    if ($terms['active'] && !$terms['expired']) {
                        $line = $terms['line'];
                        if ($rows->contains('event','member_started')) $title='Membership confirmed · Receipt';
                    }
                }
            }
            if (!$b && ($termsLine = $receipt->snapshot['details']['Cancellation'] ?? null)) {
                $line = trim($line."\n".$termsLine);
            }
            $items[] = ['receipt'=>$receipt,'line'=>$line];
        }
        if (count($items)>1 && $doc->snapshot['title']==='Booking receipt') $title = str_contains($title,'confirmed')?'Bookings confirmed · Receipts':'Booking receipts';
        return compact('title','items');
    }
}
