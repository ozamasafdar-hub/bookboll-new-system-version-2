<?php

namespace App\Services;

use App\Models\{BusinessWallet, BusinessWalletPayout, User};
use App\Notifications\AdminAlert;
use App\Support\{AccessScope, Capabilities as C};
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/** Read-only projections. No payout action or Wise API call belongs in a notice. */
final class PayoutNotifications
{
    public const TITLES = [
        'payout_ready'=>'Ready for payout', 'payout_bank'=>'Bank details needed',
        'payout_requested'=>'Payout under review', 'payout_approved'=>'Payout approved',
        'payout_paid'=>'Payout recorded', 'payout_sent'=>'Wise sent your payout',
        'payout_stopping'=>'Cancellation requested', 'payout_cancelled'=>'Payout cancelled',
        'payout_review'=>'Transfer needs review', 'payout_bounced'=>'Bank returned the transfer',
        'payout_check'=>'Checking the transfer return', 'payout_returned'=>'Payout returned to wallet',
        'payout_mismatch'=>'Payout records need review',
    ];

    public static function provider(User $u): bool
    {
        return $u->status === User::ACTIVE && AccessScope::isProviderScoped($u)
            && $u->hasCapability(C::VIEW_WALLET) && !AccessScope::pinnedVenueIds($u)
            && !AccessScope::pinnedListingIds($u) && !AccessScope::pinnedProgramIds($u);
    }

    public static function approver(User $u): bool
    {
        return $u->status === User::ACTIVE && $u->hasRole('super_admin') && AccessScope::isGlobal($u)
            && $u->hasCapability(C::VIEW_WALLET);
    }

    private static function money(BusinessWallet $w, int $minor): string
    {
        $factor = max(1, (int)($w->minor_factor ?: 100));
        return $w->currency.' '.number_format($minor/$factor, (int)log10($factor));
    }

    public static function schedule(BusinessWallet $w, array $balances): array
    {
        $s = $balances['payout_schedule'] ?? app(ProviderPayoutSchedule::class)->periods($w,\Carbon\CarbonImmutable::now());
        $amount = $balances['available_minor'];
        $reason = match (true) {
            !$w->bank_details => 'Add a receiving bank account.',
            $s['paused'] => 'Automatic payouts are paused.',
            $balances['awaiting_payout_minor'] > 0 => 'An earlier payout is still open.',
            $amount <= 0 => 'Waiting for cleared earnings.',
            $w->currency === 'AUD' && $amount < $s['minimum_minor'] => 'Minimum payout is '.self::money($w,$s['minimum_minor']).'.',
            app(BusinessWalletLedger::class)->pendingProcessingCosts($w)>0 => 'Waiting for final processing costs.',
            default => null,
        };
        return ['reason'=>$reason, 'date'=>$s['request_date'], 'amount'=>$amount];
    }

    private static function upcoming(BusinessWallet $w): ?array
    {
        $next = self::schedule($w,app(BusinessWalletLedger::class)->balances($w));
        if ($next['amount'] <= 0) return null;
        if (!$w->bank_details) return ['payout_bank',$next['date'],$next['reason']];
        if ($next['reason']) return null;
        return ['payout_ready',$next['date'],self::money($w,$next['amount']).' cleared. Next request on '.$next['date'].' ('.$w->timezone.'). The final amount may change.'];
    }

    public static function scheduled(BusinessWallet $w): void
    {
        if ($notice = self::upcoming($w)) self::publish($w,null,$notice);
    }

    public static function changed(BusinessWalletPayout $p): void
    {
        $p = $p->fresh(['wallet','wiseTransfer']);
        if ($p && ($notice = self::state($p))) self::publish($p->wallet,$p,$notice);
    }

    private static function state(BusinessWalletPayout $p): ?array
    {
        $t = $p->wiseTransfer;
        $w = $p->wallet;
        $amount = $p->amount_minor;
        $total = self::money($w,$amount);
        $last = substr(preg_replace('/[^a-z0-9]/i','',$p->bank_snapshot['iban'] ?? $p->bank_snapshot['account'] ?? ''),-4);
        $destination = strlen($last)===4 ? ' Bank ending '.$last.'.' : '';
        $ref = $t?->external_id ? ' Wise #'.$t->external_id.'.' : '';
        $event = match (true) {
            $t?->status==='return_pending' => $t->wise_status==='bounced_back' ? 'payout_bounced' : 'payout_check',
            $t?->status==='cancellation_pending' => 'payout_stopping',
            $t?->status==='returned' => 'payout_returned',
            $p->status==='cancelled' => 'payout_cancelled',
            $t?->status==='sent' => 'payout_sent',
            $p->status==='paid' => 'payout_paid',
            in_array($t?->status,['needs_review','failed','awaiting_funding'],true) => 'payout_review',
            (bool)$t?->submitted_at => 'payout_approved',
            $p->status==='pending' => 'payout_requested',
            default => null,
        };
        if (!$event) return null;
        $revision = '1';
        if (in_array($event,['payout_sent','payout_paid','payout_returned'],true)) {
            $sums = $w->entries()->where('payout_id',$p->id)->groupBy('type')
                ->selectRaw('type, SUM(amount_minor) as amount')->pluck('amount','type');
            if ((int)($sums['payout'] ?? 0)!==-$amount) $event='payout_mismatch';
            if ($event==='payout_returned') {
                $restored = (int)($sums['payout_return'] ?? 0);
                if ($restored<=0 || $restored>$amount || $restored!==$t->returned_minor) $event='payout_mismatch';
                $revision = (string)$restored;
            }
        }
        $message = match ($event) {
            'payout_requested'=>"$total reserved for review.",
            'payout_approved'=>"$total approved for transfer through Wise.".$destination,
            'payout_paid'=>"$total recorded as paid by Bookboll.".$destination,
            'payout_sent'=> self::money($w,$t->target_minor).' sent. Your bank may still be processing it.'.$destination,
            'payout_stopping'=>"$total stays reserved until Wise confirms cancellation.",
            'payout_cancelled'=>"The $total reservation was released. Review your bank details before a new request.",
            'payout_returned'=>self::money($w,$restored).' restored to your wallet. '.($amount>$restored ? self::money($w,$amount-$restored).' remains under review. ' : '').'Check your bank details.',
            'payout_bounced','payout_check'=>"$total under review. We’ll confirm any wallet credit after reconciliation.",
            default=>"$total under review by Bookboll. Do not request another transfer.",
        };
        return [$event,$revision,"Payout #{$p->id} · {$p->period_label} · ".$message.$ref];
    }

    private static function wants(User $u,BusinessWallet $w,string $event): bool
    {
        if (!self::provider($u) || !NotificationTeam::belongs($u,$w->business)) return false;
        $prefs = $u->notification_preferences ?? [];
        if ($event==='payout_ready') return !empty($prefs['payout_ready']);
        if ($event==='payout_bank') return (int)$w->business->owner_id===(int)$u->id;
        if ((int)$w->business->owner_id===(int)$u->id) return true;
        return !empty($prefs['payout_updates']);
    }

    private static function publish(BusinessWallet $w, ?BusinessWalletPayout $p, array $notice): void
    {
        [$event,$revision,$body] = $notice;
        $link = '/payment-setup?business='.$w->business_id.'&wallet='.$w->id.($p ? '&report='.$p->id : '');
        $action = in_array($event,['payout_bank','payout_returned','payout_cancelled'],true);
        $key = implode('|',[$event,$w->id,$p?->id,$revision]);
        foreach (NotificationTeam::members($w->business) as $user) {
            if (!self::wants($user,$w,$event)) continue;
            self::bell($user,$key,self::TITLES[$event],$body,$link,$action,$w->business_id);
            if ($event!=='payout_requested') {
                app(NotificationOutbox::class)->payout($event,$p?'payout':'payout_schedule',$p?->id ?? $w->id,$revision,$user->id,$w->business_id);
            }
        }
        if (in_array($event,['payout_requested','payout_review','payout_bounced','payout_check','payout_returned','payout_mismatch'],true)) {
            foreach (User::role('super_admin')->get() as $user) {
                if (!self::approver($user)) continue;
                $target=in_array($event,['payout_returned','payout_mismatch'],true) ? $link.'&payouts=1'
                    : '/payment-setup?payouts=1&business='.$w->business_id.'&wallet='.$w->id.'&reviewPayout='.$p->id;
                self::bell($user,$key,'Review payout #'.$p->id,$body,$target,true,null,
                    str_contains($target,'reviewPayout=') ? ($event==='payout_requested'?'payout':'transfer') : null);
            }
        }
    }

    private static function bell(User $u,string $key,string $title,string $body,string $link,bool $action,?int $business,?string $reviewKind=null): void
    {
        $data = (new AdminAlert('wallet',$action?'warn':'ok',$title,$body,$link))->toArray($u);
        if ($reviewKind) $data['review_kind']=$reviewKind;
        $data += ['payout_business'=>$business,'action'=>$action];
        DB::table('notifications')->insertOrIgnore([
            'id'=>(string)Uuid::uuid5(Uuid::NAMESPACE_URL,'bookboll/payout/'.$key.'/'.$u->id),
            'type'=>AdminAlert::class,'notifiable_type'=>$u->getMorphClass(),'notifiable_id'=>$u->id,
            'data'=>json_encode($data,JSON_THROW_ON_ERROR),'created_at'=>now(),'updated_at'=>now(),
        ]);
    }

    public static function resolve(object $row): ?array
    {
        $p = $row->source==='payout' ? BusinessWalletPayout::with('wallet','wiseTransfer')->find($row->source_id) : null;
        $w = $p?->wallet ?? ($row->source==='payout_schedule' ? BusinessWallet::find($row->source_id) : null);
        $u = User::find($row->recipient_id);
        if (!$w || !$u || $w->business_id!=$row->business_id || !self::wants($u,$w,$row->event)
            || !NotificationTeam::email($u,$row->event)) return null;
        $notice = $p ? self::state($p) : self::upcoming($w);
        if (!$notice || $notice[0]!==$row->event || $notice[1]!==$row->revision) return null;
        $link = rtrim(config('app.admin_url'),'/').'/payment-setup?business='.$w->business_id.'&wallet='.$w->id.($p ? '&report='.$p->id : '');
        $body = $notice[2]."\n\n".($p?'View payout report':'View wallet')."\n".$link;
        $pdf = null;
        if ($p && $u->email_verified_at && $u->hasCapability(C::EXPORT_PAYMENTS) && !empty($u->notification_preferences['payout_pdf'])
            && in_array($row->event,['payout_approved','payout_sent','payout_paid'],true)) {
            $pdf = app(ProviderWalletReport::class)->pdf($w,$p)->output();
        }
        return ['payout'=>true,'recipient'=>$u,'body'=>$body,'subject'=>self::TITLES[$row->event],'pdf'=>$pdf];
    }
}
