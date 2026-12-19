<?php

namespace App\Services;

use App\Models\{Booking, CustomerDocument, Payment, User};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Write intents on the business connection so rollbacks discard them. Only a
 * separate scheduler process contacts transports, never a request or webhook.
 */
final class NotificationOutbox
{
    public const TABLE = 'notification_deliveries';
    public const BOOKING_FIELDS = ['date','start_time','end_time','listing_id','venue_id','user_id','total_price'];
    public const EVENTS = [
        'booking_confirmation'=>'Booking confirmed', 'booking_changed'=>'Booking updated',
        'booking_cancelled'=>'Booking cancelled', 'booking_reminder'=>'Booking reminder',
        'payment_receipt'=>'Payment received', 'refund_receipt'=>'Refund receipt',
        'membership_receipt'=>'Membership receipt',
    ];

    public function __construct(private NotificationAudience $audience, private NotificationTransport $transport) {}

    private function record(string $event, string $source, int $id, string $revision, string $audience,
                            ?int $recipient, ?int $business, string $channel, int $due): string
    {
        if (!isset(self::EVENTS[$event]) && !isset(ServiceNotices::TITLES[$event]) && !isset(PayoutNotifications::TITLES[$event]) && !isset(RefundNotifications::TITLES[$event])
            && !isset(RequestNotices::TITLES[$event]) && !isset(EventNotices::TITLES[$event])) throw new \InvalidArgumentException('Unsupported notification');
        $key = hash('sha256', implode('|', [$event,$source,$id,$revision,$audience,$recipient,$business,$channel]));
        DB::table(self::TABLE)->insertOrIgnore([
            'dedupe_key'=>$key, 'event'=>$event, 'source'=>$source, 'source_id'=>$id,
            'revision'=>$revision, 'audience'=>$audience, 'recipient_id'=>$recipient,
            'business_id'=>$business, 'channel'=>$channel, 'due_at'=>$due,
            'created_at'=>now(), 'updated_at'=>now(),
        ]);
        return $key;
    }

    public function staff(string $type,int $id,string $revision,int $recipient): void
    {
        $this->record('staff_submission',$type,$id,$revision,'provider',$recipient,null,'email',now()->timestamp);
    }

    public function service(string $event,string $source,int $id,string $revision,?int $customer,?int $business,?int $due=null): void
    {
        $this->record($event,$source,$id,$revision,'client',$customer,$business,'email',$due ?? now()->timestamp);
    }

    public function payout(string $event,string $source,int $id,string $revision,int $recipient,int $business): void
    {
        $this->record($event,$source,$id,$revision,'provider',$recipient,$business,'email',now()->timestamp);
    }

    public function refundUpdate(int $id,string $revision,?int $due=null): void
    {
        $this->record('refund_update','refund_update',$id,$revision,'system',null,null,'prepare',$due??now()->timestamp);
    }

    public function stageDocument(string $kind, int $id): int
    {
        $event = match ($kind) {
            'payment'=>'payment_receipt', 'refund'=>'refund_receipt', 'member'=>'membership_receipt',
        };
        $key = $this->record($event,$kind,$id,'1','system',null,null,'prepare',now()->timestamp);
        return (int)DB::table(self::TABLE)->where('dedupe_key',$key)->value('id');
    }

    public function booking(Booking $b, string $event, ?Payment $payment = null): void
    {
        if (!$b->user_id || !$b->venue_id || $b->record_purpose === \App\Support\BookingPurpose::SESSION) return;
        $b->unsetRelation('venue');
        $business = $this->audience->business($b);
        $settings = $this->audience->settings($business);
        $start = $this->audience->start($b);
        $due = now()->timestamp;
        if ($event === 'booking_reminder') {
            if (!$start) return;
            $due = $start->timestamp - $this->audience->leadSeconds($settings);
            // A booking made inside the lead window already has a confirmation.
            if ($due <= now()->timestamp) return;
        }
        $revision = match ($event) {
            'booking_reminder' => (string)$start->timestamp,
            'booking_changed' => (string)$b->notification_revision,
            'booking_cancelled' => $b->getRawOriginal('status')==='pending' && $b->cancelled_by
                && (int)$b->cancelled_by!==(int)$b->user_id && !$b->hasPaidDeposit() ? 'declined':'1',
            default => '1',
        };
        $targets = [['client',$b->user_id]];
        foreach (NotificationTeam::ids($business,$event) as $id) $targets[] = ['provider',$id];
        foreach ($targets as [$who,$id]) {
            if (!$id || ($who === 'provider' && (int)$id === (int)$b->user_id)) continue;
            $recipient = User::find($id);
            if (!$recipient || !$this->audience->allowed($recipient,$b,$business,$who,$event)) continue;
            foreach (['email','whatsapp'] as $channel) {
                if ($who === 'provider' && $channel === 'email' && !NotificationTeam::email($recipient,$event)) continue;
                if ($who === 'provider' && $channel === 'whatsapp' && (int)$id !== (int)$business->owner_id) continue;
                // DocumentDelivery owns the customer's one linked payment receipt.
                if ($payment && $who === 'client' && $channel === 'email') continue;
                if (!$this->audience->enabled($settings,$event,$who,$channel)) continue;
                $this->record($event, $payment ? 'payment' : 'booking', $payment?->id ?? $b->id,
                    $revision, $who, $id, $business?->id, $channel, $due);
            }
        }
    }

    public function document(CustomerDocument $doc): void
    {
        $event = match ($doc->kind) {
            'payment'=>'payment_receipt', 'refund'=>'refund_receipt', 'member'=>'membership_receipt',
        };
        if ($doc->emailed_at) return;
        $this->record($event,'document',$doc->id,(string)$doc->generation,'client',$doc->customer_id,null,'email',now()->timestamp);
    }

    /** Return only current authoritative data. Do not trust a serialized recipient, message or URL. */
    private function resolve(object $row): ?array
    {
        if (isset(RequestNotices::TITLES[$row->event])) return RequestNotices::resolve($row);
        if (isset(EventNotices::TITLES[$row->event])) return EventNotices::resolve($row);
        if (isset(RefundNotifications::TITLES[$row->event])) return RefundNotifications::resolve($row);
        if (isset(PayoutNotifications::TITLES[$row->event])) return PayoutNotifications::resolve($row);
        if (isset(ServiceNotices::TITLES[$row->event])) return ServiceNotices::resolve($row);
        if (!isset(self::EVENTS[$row->event])) return null;
        if ($row->source === 'document') {
            $doc = CustomerDocument::find($row->source_id);
            return $doc && $this->audience->documentCurrent($doc,$row) ? ['doc'=>$doc,'bundle'=>ReceiptNotices::content($doc)] : null;
        }
        $payment = $row->source === 'payment' ? Payment::find($row->source_id) : null;
        if ($row->source === 'payment' && $payment?->status !== 'paid') return null;
        $b = Booking::with(['venue','listing','user'])->find($payment ? $payment->booking_id : $row->source_id);
        $recipient = User::find($row->recipient_id);
        if (!$b || !$recipient || !$b->venue || !$b->listing || !$b->user) return null;
        $business = $this->audience->business($b);
        if ((int)$business?->id !== (int)$row->business_id ||
            !$this->audience->allowed($recipient,$b,$business,$row->audience,$row->event)) return null;
        $settings = $this->audience->settings($business);
        if (!$this->audience->enabled($settings,$row->event,$row->audience,$row->channel)) return null;
        if ($row->audience==='provider' && ($row->channel==='email' ? !NotificationTeam::email($recipient,$row->event)
            : (int)$recipient->id !== (int)$business->owner_id)) return null;
        if (!$payment && $b->customer_status !== ($row->event === 'booking_cancelled' ? 'cancelled' : 'confirmed')) return null;
        if ($row->event === 'booking_changed' && $row->revision !== $b->notification_revision) return null;
        $start = $this->audience->start($b);
        if (!$payment && $row->event !== 'booking_cancelled' && (!$start || $start->timestamp <= now()->timestamp)) return null;
        if ($row->event === 'booking_reminder') {
            if ((string)$start->timestamp !== $row->revision) return null;
            $due = $start->timestamp - $this->audience->leadSeconds($settings);
            if ($due > now()->timestamp) return compact('due');
        }
        if ($row->channel === 'email' && (!filter_var($recipient->email, FILTER_VALIDATE_EMAIL)
            || preg_match('/\.(local|invalid|test)$/i',$recipient->email))) return null;
        if ($row->channel === 'whatsapp' && !WhatsappService::normalizeNumber($recipient->phone ?? '')) return null;
        return compact('b','business','settings','recipient','payment','start');
    }

    public function run(int $limit = 100): int
    {
        $now = now()->timestamp;
        // A crash before handoff is safe to retry. After handoff the outcome
        // is uncertain and must be verified before any further attempt.
        $interrupted=DB::table(self::TABLE)->where('state','sending')->where('lease_until','<',$now)
            ->whereIn('source',['credit_return','refund_update'])->get();
        foreach (['checking'=>'pending','sending'=>'uncertain'] as $state=>$next) {
            DB::table(self::TABLE)->where('state',$state)->where('lease_until','<',$now)
                ->update(['state'=>$next,'reason'=>'worker_interrupted','lease'=>null,'lease_until'=>null,'updated_at'=>now()]);
        }
        foreach ($interrupted as $row) RefundNotifications::failed($row);
        $blocked=DeliveryOperations::events(DeliveryOperations::paused());
        $ids = DB::table(self::TABLE)->whereIn('state',['pending','retry'])->where('due_at','<=',$now)
            ->where(fn($q)=>$q->where('channel','prepare')->orWhereNotIn('event',$blocked))
            ->orderBy('due_at')->orderBy('id')->limit($limit)->pluck('id');
        foreach ($ids as $id) $this->attempt($id);
        return $ids->count();
    }

    public function attempt(int $id): void
    {
        $lease = (string)Str::uuid();
        $q = DB::table(self::TABLE)->where('id',$id);
        if (!(clone $q)->whereIn('state',['pending','retry'])->where('due_at','<=',now()->timestamp)
            ->update(['state'=>'checking','lease'=>$lease,'lease_until'=>now()->timestamp+300,'updated_at'=>now()])) return;
        $q->where('lease',$lease);
        $row = $q->first();
        if (!$row) return;
        $handoff = false;
        $tries = $row->attempts;
        $reason = null;
        $due = $row->due_at;
        try {
            if ($row->channel === 'prepare') {
                DB::transaction(fn () => $row->source==='refund_update'
                    ? RefundNotifications::prepare($row->source_id,$row->revision)
                    : app(DocumentDelivery::class)->prepare($row->source,$row->source_id));
                $state = 'prepared';
            } elseif (in_array(DeliveryOperations::category($row->event),DeliveryOperations::paused(),true)) {
                $state='pending';
                $reason='category_paused';
            } elseif (!($context = $this->resolve($row))) {
                $state = 'suppressed';
                $reason = 'ineligible_or_outdated';
            } elseif (isset($context['due'])) {
                $state = 'pending';
                $due = $context['due'];
            } else {
                $tries++;
                if (!$q->update(['state'=>'sending','attempts'=>$tries,'updated_at'=>now()])) return;
                $handoff = true;
                $state = $this->transport->send($row, $context);
                if (!in_array($state, ['accepted','preview','retry','failed','uncertain'], true)) $state = 'uncertain';
                if ($state==='failed') $reason='sender_rejected';
            }
        } catch (\Throwable $e) {
            $state = $handoff ? 'uncertain' : 'retry';
            if (!$handoff) $tries++;
            $reason = $handoff ? 'check_transport' : 'preparation_error';
        }
        if ($state === 'retry') {
            if ($tries >= 4) {
                $state = 'failed';
                $reason = 'retry_limit';
            } else {
                $due = now()->timestamp + [60,300,1800][$tries-1];
                $reason ??= 'temporary_rejection';
            }
        }
        $q->update(['state'=>$state,'reason'=>$reason,'attempts'=>$tries,'due_at'=>$due,
            'lease'=>null,'lease_until'=>null,'updated_at'=>now()]);
        if (in_array($state,['failed','uncertain'],true)) RefundNotifications::failed($row);
    }
}
