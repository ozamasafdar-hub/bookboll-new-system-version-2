<?php

namespace App\Services;

use App\Models\{Booking, BookingOnlineCollection, BookingPaymentLink, Business, ClassSubscription, MembershipCollection, Payment, ProviderMember, User};
use App\Support\{BookingPaymentSync, CustomerServiceTerms, Money};
use Carbon\CarbonImmutable as Time;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Only source IDs and a revision are queued. Resolve contacts, dates and private links at handoff. */
final class ServiceNotices
{
    public const TITLES = [
        'booking_requested'=>'Booking request received',
        'booking_payment'=>'Booking payment link',
        'booking_link_expired'=>'Booking payment link expired',
        'member_started'=>'Membership confirmed',
        'member_trial'=>'Trial ending soon',
        'member_renewal'=>'Upcoming membership payment',
        'member_payment'=>'Membership payment link',
        'member_link_expired'=>'Membership payment link expired',
        'member_failed'=>'Membership payment needs attention',
        'member_restored'=>'Membership active again',
        'member_paused'=>'Membership paused',
        'member_cancelling'=>'Membership cancellation scheduled',
        'member_cancelled'=>'Membership cancelled',
        'member_expired'=>'Membership ended',
    ];

    public static function valid(?string $email): bool
    {
        return filter_var($email,FILTER_VALIDATE_EMAIL) && !preg_match('/\.(local|invalid|test)$/i',$email);
    }

    public static function bookingLink(BookingPaymentLink $link, Booking $b): void
    {
        if (!$b->user_id || $link->requires_account) return;
        $business = app(NotificationAudience::class)->business($b);
        $out = app(NotificationOutbox::class);
        $out->service('booking_payment','booking_link',$link->id,'1',$b->user_id,$business?->id);
        $out->service('booking_link_expired','booking_link',$link->id,'1',$b->user_id,$business?->id,
            ($link->cancel_unpaid_at ?? $link->expires_at)->timestamp);
    }

    public static function bookingSummary(Booking $b): string
    {
        $start = app(NotificationAudience::class)->start($b);
        $paid = $b->payments()->whereIn('type',BookingPaymentSync::CUSTOMER_TYPES)->where('status','paid')->sum('amount');
        return implode("\n",array_filter([
            ($b->booking_id ?: 'Booking #'.$b->id).' · '.$b->listing?->name.' · '.$b->venue?->name,
            $start?->format('D, j M Y · H:i T'),
            'Paid '.$b->currency.' '.number_format($paid,Money::exponent($b->currency)).' · Balance due '.$b->currency.' '.number_format($b->due_amount,Money::exponent($b->currency)),
            CustomerServiceTerms::booking($b),
        ]));
    }

    private static function bookingMessage(object $row): ?array
    {
        $user = User::find($row->recipient_id);
        if (!$user || $user->status !== User::ACTIVE || !self::valid($user->email)) return null;
        $link = BookingPaymentLink::find($row->source_id);
        if (!$link || $link->requires_account || !in_array($link->status,['offered','open'],true)) return null;
        $deadline = $link->cancel_unpaid_at ?? $link->expires_at;
        $expired = $row->event === 'booking_link_expired';
        if ($expired !== $deadline->isPast() || ($expired && $link->status === 'open')) return null;
        $items = BookingOnlineCollection::whereIn('id',$link->collection_ids)->where('booking_payment_link_id',$link->id)->get();
        if (!$items->count() || $items->count() !== count($link->collection_ids)) return null;
        $lines = [];
        foreach ($items as $item) {
            $b = Booking::find($item->booking_id);
            $p = Payment::find($item->source_payment_id);
            if (!$b || (int)$b->user_id !== (int)$user->id || !in_array($b->status,['pending','confirmed'],true)
                || !in_array($item->status,['offered','open'],true) || !in_array($p?->status,['unpaid','pending'],true)
                || (int)$p->booking_id !== (int)$b->id || Money::toMinor($p->amount,$item->currency)!==(int)$item->outstanding_minor
                || (int)app(NotificationAudience::class)->business($b)?->id !== (int)$row->business_id) return null;
            $lines[] = self::bookingSummary($b);
        }
        if (!$expired) {
            $lines[] = 'Pay '.$item->currency.' '.Money::toMajor($items->sum('amount_minor'),$item->currency)
                .' by '.$deadline->copy()->timezone($b->venue?->timezone_override ?: config('app.timezone'))->format('j M Y · H:i T');
            $lines[] = app(BookingPaymentLinks::class)->url($link);
        } else {
            $lines[] = 'Check your booking before requesting another link.';
        }
        return self::mail($row,$user->email,$lines);
    }

    private static function mail(object $row,string $to,array $lines): array
    {
        return ['service'=>true,'to'=>$to,'subject'=>self::TITLES[$row->event],
            'body'=>implode("\n\n",array_filter([self::TITLES[$row->event],...$lines]))];
    }

    public static function memberSaved(ProviderMember|ClassSubscription $m): void
    {
        $new = $m->wasRecentlyCreated && !$m->wasChanged('status');
        $before = $new ? null : $m->getRawOriginal('status');
        if (!$new && !$m->wasChanged(['status','access_payment_pending','ends_on','next_due_on','next_billing_at','trial_ends_at','current_period_end','cancelled_at'])) return;
        $status = $m->status ?? 'active';
        $event = match (true) {
            (bool)$m->access_payment_pending => null,
            $status === 'active' && ($new || $before === 'incomplete' || $m->wasChanged('access_payment_pending')) => 'member_started',
            $status === 'active' && in_array($before,['past_due','paused','cancelled','cancelling'],true) => 'member_restored',
            $status==='active' && $m->wasChanged('cancelled_at') => $m->cancelled_at ? 'member_cancelling':'member_restored',
            !$m->wasChanged('status') => null,
            $status === 'cancelled' => 'member_cancelled',
            $status === 'paused' && !$m->automatic_contract_id => 'member_paused',
            $status === 'past_due' => 'member_failed',
            $status === 'cancelling' => 'member_cancelling',
            $status === 'expired' => 'member_expired',
            default => null,
        };
        if ($event) self::queue($m,$event,$event==='member_started'?'first':(string)Str::uuid());
    }

    public static function contractSaved(MembershipCollection $contract): void
    {
        if (!$contract->member_id || $contract->status !== 'subscribed' || !$contract->wasChanged('billing_state')) return;
        $state = $contract->billing_state;
        $old = $contract->getOriginal('billing_state') ?? [];
        $m = ProviderMember::find($contract->member_id);
        if (!$m || (int)$m->automatic_contract_id !== (int)$contract->id) return;
        if (in_array($state['status'] ?? '', ['past_due','unpaid','incomplete'],true)) {
            self::queue($m,'member_failed',($state['latest_invoice'] ?? null) ?: (string)($state['period_end'] ?? 0));
        } elseif (!empty($state['cancel_at']) && $state['cancel_at'] !== ($old['cancel_at'] ?? null)
            && $state['cancel_at'] !== ($state['package_cutoff'] ?? null) && $state['status'] !== 'canceled') {
            self::queue($m,'member_cancelling',(string)$state['cancel_at']);
        } elseif (($state['status'] ?? '')==='paused' && ($old['status'] ?? '')!=='paused') {
            self::queue($m,'member_paused',(string)Str::uuid());
        }
    }

    public static function endsAfterPeriod(ProviderMember $m): void
    {
        self::queue($m,'member_cancelling',$m->ends_on);
    }

    public static function memberLink(MembershipCollection $order): void
    {
        if ($order->channel !== 'dashboard' || !$order->member_id || $order->status !== 'open') return;
        $m = ProviderMember::find($order->member_id);
        if (!$m) return;
        self::queue($m,'member_payment',(string)$order->id,null,$order);
        if ($order->expires_at) self::queue($m,'member_link_expired',(string)$order->id,$order->expires_at->timestamp,$order);
    }

    private static function queue($m,string $event,string $key,?int $due=null,?MembershipCollection $link=null): void
    {
        $legacy = $m instanceof ClassSubscription;
        $email = $legacy ? $m->customer_email : $m->email;
        if (!self::valid($email)) return;
        // Offline members need no account. Bind their delivery to the original address.
        $revision = substr(hash('sha256',strtolower($email)),0,32).substr(hash('sha256',$key),0,32);
        app(NotificationOutbox::class)->service($event,$link?'member_link':($legacy?'subscription':'member_access'),
            $link?->id ?? $m->id,$revision,$legacy?$m->customer_id:null,$link?->business_id ?? $m->program?->venue?->business_id,$due);
    }

    /** Read only. Never issue periods, settle an invoice or refresh Stripe to build a message. */
    public static function terms(ProviderMember|ClassSubscription $m): array
    {
        $legacy = $m instanceof ClassSubscription;
        $auto = $legacy ? null : MembershipCollection::find($m->automatic_contract_id);
        $state = $auto?->billing_state ?? [];
        $trialOrder = !$legacy && !$auto ? $m->trialEnrollment : null;
        $zone = $auto?->terms['sale_quote']['timezone'] ?? $trialOrder?->terms['sale_quote']['timezone'] ?? $m->access_terms['timezone']
            ?? ($m->program?->venue?->timezone_override ?: config('app.timezone'));
        $today = now($zone)->toDateString();
        $end = $legacy ? $m->current_period_end?->toDateString() : $m->ends_on;
        $next = $legacy ? $m->next_billing_at?->toDateString() : $m->next_due_on;
        $automatic = $legacy ? (bool)$m->stripe_subscription_id : (bool)$auto;
        $trial = $legacy ? in_array($m->trial_status,['active','in_trial'],true) :
            (($state['status'] ?? '') === 'trialing' || (bool)$trialOrder);
        $active = $m->status==='active' && !$m->access_payment_pending;
        $expired = !$legacy && $active && $end && $end < $today;
        $cancel = $legacy ? $m->cancelled_at?->timestamp : ($state['cancel_at'] ?? null);
        if ($legacy && $cancel) $next = null;
        if ($auto && (!$active || ($state['billing_complete'] ?? false) || ($state['package_completed'] ?? false)
            || !in_array($state['status'] ?? '',['active','trialing'],true)
            || ($cancel && $cancel<=($state['period_end'] ?? 0)))) $next = null;
        if ($legacy && $trial && !$cancel) $next = $m->trial_ends_at?->toDateString();
        if (!$legacy && !$auto && $active && !$trial && !$expired) {
            $unpaid = collect(app(ProviderMemberLedger::class)->summary($m)['charges'])
                ->first(fn($c)=>$c['balance']>0 && $c['due_on'] >= $today);
            if ($unpaid && (!$next || $unpaid['due_on']<$next)) $next = $unpaid['due_on'];
        }
        if (!$active || $expired || (!$legacy && $end && $next>$end)) $next = null;
        $target = $trial && !$automatic ? $end : $next;
        $date = fn($day)=>Time::parse($day,$zone)->format('j M Y');
        $line = $next ? ($automatic?'Next automatic payment · ':'Manual payment due · ').$date($next) : '';
        if ($trial && !$automatic) $line = 'Free trial · No automatic payment';
        if ($end && (!$legacy || !$active || $cancel)) $line .= ($line ? "\n" : '').($expired?'Access ended · ':'Access through · ').$date($end);
        if ($trial && $automatic && $next) $line = "Free trial ends\n".$line;
        return compact('active','expired','today','zone','automatic','trial','next','target','end','state','cancel','line');
    }

    public static function schedule($m): void
    {
        $t = self::terms($m);
        if (!$t['active']) return;
        if ($t['expired']) {
            if ($t['end'] === now($t['zone'])->subDay()->toDateString()) self::queue($m,'member_expired',$t['end']);
            return;
        }
        if (!$t['target'] || $t['target']<=$t['today']) return;
        $business = $m->program?->venue?->business_id;
        $settings = app(NotificationAudience::class)->settings($business ? Business::find($business) : null);
        $days = (int)($settings['membership_notice_days'] ?? 3);
        $due = Time::parse($t['target'],$t['zone'])->subDays($days)->setTime(9,0);
        if ($due->isFuture() || ($m->created_at && $m->created_at->gt($due))) return;
        self::queue($m,$t['trial']?'member_trial':'member_renewal',$t['target']);
    }

    public static function scan(): void
    {
        $range = [now()->subDays(2)->toDateString(),now()->addDays(8)->toDateString()];
        $batch = function ($rows) {
            foreach ($rows as $m) {
                try { self::schedule($m); } catch (\Throwable $e) { report($e); }
            }
        };
        ProviderMember::where('status','active')->whereNotNull('email')->where(fn($q)=>$q
            ->whereBetween('next_due_on',$range)->orWhereBetween('ends_on',$range)
            ->orWhereHas('charges',fn($c)=>$c->whereBetween('due_on',$range)))
            ->with('program.venue')->chunkById(100,$batch);
        ClassSubscription::where('status','active')->whereNotNull('customer_email')
            ->where(fn($q)=>$q->whereBetween('trial_ends_at',$range)->orWhereBetween('next_billing_at',$range))
            ->with('program.venue')->chunkById(100,$batch);
    }

    public static function resolve(object $row): ?array
    {
        if ($row->event==='booking_requested') {
            $b = Booking::find($row->source_id);
            $user = $b?->user;
            $audience = app(NotificationAudience::class);
            if (!$b || $b->customer_status!=='pending' || !$user || (int)$user->id!==(int)$row->recipient_id
                || $user->status!==User::ACTIVE || !self::valid($user->email) || !$audience->start($b)?->isFuture()
                || (int)$audience->business($b)?->id !== (int)$row->business_id) return null;
            return self::mail($row,$user->email,['Awaiting confirmation',self::bookingSummary($b),
                rtrim(config('app.frontend_url'),'/').'/my-bookings?booking='.$b->id]);
        }
        if ($row->source==='booking_link') return self::bookingMessage($row);
        $order = $row->source==='member_link' ? MembershipCollection::find($row->source_id) : null;
        if ($row->source==='member_link' && !$order?->member_id) return null;
        $legacy = $row->source==='subscription';
        $m = $legacy ? ClassSubscription::find($row->source_id) : ProviderMember::find($order?->member_id ?? $row->source_id);
        if (!$m || !$m->program) return null;
        $email = $legacy ? $m->customer_email : $m->email;
        if (!self::valid($email) || !str_starts_with($row->revision,substr(hash('sha256',strtolower($email)),0,32))) return null;
        $account = $legacy ? $m->customer_id : ($order?->customer_id ?? MembershipCollection::where('member_id',$m->id)
            ->whereNotNull('customer_id')->whereIn('status',['trial','paid','settling','subscribed'])->oldest('id')->value('customer_id'));
        $user = $account ? User::find($account) : User::where('email',$email)->first();
        if (($account && !$user) || ($user && ($user->status !== User::ACTIVE || strcasecmp($email,$user->email ?? '')))) return null;
        $t = self::terms($m);
        $active = $t['active'] && !$t['expired'];
        if ($active && !$legacy && in_array($row->event,['member_started','member_restored','member_renewal','member_trial'],true)
            && !in_array($m->effectiveStatus($t['zone']),['active','upcoming'],true)) return null;
        $failed = $m->status === 'past_due' || in_array($t['state']['status'] ?? '',['past_due','unpaid','incomplete'],true);
        $current = fn($key)=>str_ends_with($row->revision,substr(hash('sha256',(string)$key),0,32));
        // Give reconciliation a chance to confirm expiry before saying a link has closed.
        if ($row->event==='member_link_expired' && $order?->status==='open' && $order->expires_at?->isPast()
            && $order->expires_at->copy()->addHour()->isFuture()) return ['due'=>now()->addMinutes(5)->timestamp];
        $valid = match ($row->event) {
            'member_started','member_restored' => $active && !$failed,
            'member_paused' => $m->status==='paused' && !$failed,
            'member_failed' => $failed && $m->status!=='cancelled' && ($legacy || $current(($t['state']['latest_invoice'] ?? null) ?: ($t['state']['period_end'] ?? 0))),
            'member_cancelled' => $m->status==='cancelled',
            'member_cancelling' => $active && ($legacy || $m->automatic_contract_id
                ? $t['cancel'] && ($legacy || $current($t['cancel']))
                : $t['end'] && $current($t['end'])),
            'member_expired' => $m->status==='expired' || ($t['expired'] && $current($t['end'])),
            'member_trial','member_renewal' => $active && !$failed && ($row->event==='member_trial')===$t['trial']
                && $current($t['target']) && $t['target']>$t['today']
                && ($user?->notification_preferences['membership_reminders'] ?? true),
            'member_payment' => $active || $m->access_payment_pending,
            'member_link_expired' => $order?->status==='expired' && $m->status!=='cancelled',
            default => false,
        };
        if (!$valid) return null;
        if ($row->event==='member_link_expired' && !$order->expires_at?->isPast()) return null;
        $lines = [$m->program->name];
        if ($row->event==='member_cancelling' && !$legacy && !$m->automatic_contract_id) {
            $lines[] = 'Access through · '.Time::parse($t['end'],$t['zone'])->format('j M Y');
            return self::mail($row,$email,$lines);
        }
        if ($order && in_array($row->event,['member_payment','member_link_expired'],true)) {
            $expired = $row->event==='member_link_expired';
            if (!$expired && ($order->status!=='open' || $order->expires_at?->isPast() || $m->status==='cancelled')) return null;
            $charges = collect(app(ProviderMemberLedger::class)->summary($m)['charges'])->keyBy('id');
            foreach ($order->terms['allocations'] ?? [['charge_id'=>$order->charge_id,'amount_minor'=>$order->amount_minor]] as $part) {
                if (Money::toMinor($charges[$part['charge_id']]['balance'] ?? 0,$order->currency)<$part['amount_minor']) return null;
            }
            if ($expired) return self::mail($row,$email,[...$lines,'Ask your provider for a new link if you still need to pay.']);
            $lines[] = 'Pay '.$order->currency.' '.Money::toMajor($order->amount_minor,$order->currency)
                .($order->expires_at ? ' by '.$order->expires_at->timezone($t['zone'])->format('j M Y · H:i T') : '');
            $lines[] = CustomerServiceTerms::membership($m, $order);
            $lines[] = app(MembershipCollections::class)->shareUrl($order);
        } else {
            if ($row->event==='member_cancelled') $lines[]='Your membership has ended.';
            if ($row->event==='member_cancelling' && !$t['end']) $lines[]='Ends on '.Time::createFromTimestamp($t['cancel'],$t['zone'])->format('j M Y');
            if ($active || $t['expired']) $lines[] = $t['line'];
            if (!$legacy && $active && !$t['expired'] && !$t['cancel'] && !$failed && !$t['trial']) {
                $lines[] = CustomerServiceTerms::membership($m);
            }
            if ($failed) $lines[] = 'Open My memberships to check the payment and update your card.';
            if ($user) $lines[] = rtrim(config('app.frontend_url'),'/').'/my-memberships';
            elseif ($active && $t['next']) $lines[] = 'Contact your provider to arrange payment.';
        }
        return self::mail($row,$email,$lines);
    }
}
