<?php
namespace App\Services;

use App\Models\{BusinessWalletEntry, CustomerBookingCredit as Credit, CustomerBookingCreditUse as CreditUse,
    Payment, PaymentRefund, User};
use App\Notifications\AdminAlert;
use App\Support\{AccessScope, Money, PaymentRefundAccess, ReceiptRefundEvidence};
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/** Financial records are authoritative. Never decide, retry or move funds from a notification. */
final class RefundNotifications
{
    public const TITLES = [
        'refund_update'=>'Refund status check', 'refund_choice'=>'Choose your refund',
        'refund_credit'=>'Bookboll credit accepted', 'refund_requested'=>'Card refund requested',
        'refund_sent'=>'Refund sent to your card', 'refund_delayed'=>'Card refund taking longer',
        'refund_check'=>'Bookboll is checking your refund', 'refund_failed'=>'Card refund failed',
        'refund_reversed'=>'Card refund reversed', 'refund_recovered'=>'Refund added to Bookboll credit',
        'refund_split'=>'Refund sent to card and credit', 'credit_restored'=>'Booking credit restored',
    ];

    private static function money(int $minor,string $currency): string
    {
        return $currency.' '.number_format(Money::toMajor($minor,$currency),Money::exponent($currency));
    }

    // Keep the decision separate from cumulative amounts for the same selected receipts.
    public static function detail(User $payer,int $id,bool $withTotals=true): ?array
    {
        if (!$id || $payer->status!==User::ACTIVE) return null;
        $r = PaymentRefund::whereKey($id)->where('status','succeeded')->where('delivery_method','bookboll_credit')
            ->where('credit_context->decision->payer_id',$payer->id)->first();
        if (!$r) return null;
        $d = $r->credit_context['decision'];
        $ids = collect($r->payment_ids)->sort()->values();
        if (!$ids->count() || ($d['payer_id']??null)!==$payer->id || ($d['currency']??null)!==$r->currency
            || ($d['amount_minor']??0)!==(int)$r->amount_minor || $r->amount_minor<=0) return null;
        $payments = Payment::whereIn('id',$ids)->where('user_id',$payer->id)->where('currency',$r->currency)
            ->where('method','online')->where('charge_id',$r->charge_id)->get();
        if ($payments->count()!==$ids->count()) return null;
        $lots = Credit::where('refund_id',$id)->where('source_type','refund_credit')->where('user_id',$payer->id)
            ->where('metadata->decision_required',true)->with(['bankRefunds','payment.paymentRefund','refund'])->get();
        if ($lots->pluck('payment_id')->sort()->values()->all()!==$ids->all()
            || $lots->sum('native_amount_minor')!==$d['amount_minor']
            || !$lots->every(fn($c)=>$c->native_currency===$r->currency && $c->linkedRefund()?->id===$r->id)) return null;

        $state = $d['state']==='card_requested' ? RefundCardDelivery::summary($r) : $d['state'];
        $last = $lots->flatMap(fn($c)=>$c->bankRefunds)->sortByDesc('id')->first();
        $held = $lots->contains(fn($c)=>$c->blocked_at || $c->revoked_at);
        $event = match ($state) {
            'awaiting_decision'=>RefundDecisions::expired($d) ? 'refund_check' : 'refund_choice',
            'credit_accepted'=>empty($d['recovered']) ? 'refund_credit' : 'refund_recovered',
            'card_requested','card_processing'=>'refund_requested',
            'card_returned'=>'refund_sent', 'card_and_credit'=>'refund_split',
            'card_failed'=>'refund_failed', default=>'refund_check',
        };
        if ($held) $event='refund_check';
        if ($event==='refund_choice' && !collect(app(RefundDecisions::class)->pending($payer))->contains('id',$id)) return null;
        $attempt = (int)$last?->id;
        if ($event==='refund_failed' && self::jobs($id)->where('revision','reversed-'.$attempt)->exists()) {
            $event='refund_reversed';
        }
        $since = $last?->created_at?->timestamp ?? strtotime($d['decided_at']??$d['opened_at']);
        if ($event==='refund_requested' && now()->timestamp >= $since+86400) $event='refund_delayed';
        $deadline = $d['auto_card_at']??null;
        $message = match($event) {
            'refund_choice'=>'Choose Bookboll credit or your original card in My Wallet.'
                .($deadline ? ' Without a choice, we’ll request a card refund on '.gmdate('j M Y, H:i',$deadline).' UTC.' : ''),
            'refund_credit','refund_recovered'=>'This credit stays in My Wallet for future purchases.',
            'refund_requested'=>'We’re processing your refund to the original card.',
            'refund_sent'=>'Your bank may take a few days to show the refund.',
            'refund_failed','refund_reversed'=>'Your refund is still reserved. Review your options in My Wallet.',
            'refund_split'=>'See the amount returned to each destination below.',
            default=>'We’re checking the status. You don’t need to submit another request.',
        };
        $totals=$withTotals ? ReceiptRefundEvidence::summary($payments) : null;
        return ['id'=>$id,'event'=>$event,'title'=>self::TITLES[$event],'message'=>$message,
            'payment_ids'=>$ids->all(),'amount_minor'=>$d['amount_minor'],'currency'=>$r->currency,'attempt'=>$attempt,'since'=>$since,
            'totals'=>$totals,'partial'=>(bool)$r->portion,'action'=>in_array($event,['refund_choice','refund_failed','refund_reversed'],true)];
    }

    private static function jobs(int $id)
    {
        return DB::table(NotificationOutbox::TABLE)->where('source','refund_update')->where('source_id',$id);
    }

    /** Called by the outbox worker once the entire ledger transaction has committed. */
    public static function prepare(int $id,string $revision): void
    {
        $r=PaymentRefund::find($id);
        if (!$r || $r->status!=='succeeded') return;
        if ($revision==='initial') self::provider($r);
        if (!isset($r->credit_context['decision'])) return;
        $payer=User::find($r->credit_context['decision']['payer_id']);
        $info=$payer ? self::detail($payer,$id,false) : null;
        if (!$info) {
            self::alert($id,'check','Check refund ownership and backing.');
            return;
        }
        $event=$info['event'];
        if (!ServiceNotices::valid($payer->email)) self::alert($id,'address','No deliverable email. Check the payer’s contact details.');
        $out=app(NotificationOutbox::class);
        if ($event==='refund_choice') {
            if ($revision==='unresolved') {
                self::alert($id,'unresolved','The payer has not chosen a refund destination.');
                return;
            }
            $out->refundUpdate($id,'unresolved',$info['since']+172800);
            if ($deadline=$r->credit_context['decision']['auto_card_at']??null) $out->refundUpdate($id,'deadline',$deadline+3600);
        }
        if ($event==='refund_requested') $out->refundUpdate($id,'delay-'.$info['attempt'],$info['since']+86400);
        if (in_array($event,['refund_check','refund_delayed','refund_failed','refund_reversed'],true)) {
            self::alert($id,$event.'-'.$info['attempt'],self::TITLES[$event].'. Check the delivery status.');
        }
        $out->service($event,'refund_update',$id,self::version($info),$payer->id,null);
    }

    private static function version(array $info): string
    {
        return in_array($info['event'],['refund_failed','refund_reversed','refund_sent','refund_delayed','refund_check'],true)
            ? (string)$info['attempt'] : '1';
    }

    private static function restored(User $payer,int $id): ?array
    {
        $p=Payment::whereKey($id)->where('status','refunded')->where('method','account_credit')->where('user_id',$payer->id)->first();
        if (!$p) return null;
        $uses=CreditUse::where('payment_id',$id)->with('credit')->get();
        if (!$uses->count() || !$uses->every(fn($use)=>$use->state==='returned' && $use->credit?->user_id==$payer->id
            && !$use->credit->revoked_at && !$use->credit->blocked_at)) return null;
        return ['event'=>'credit_restored','title'=>self::TITLES['credit_restored'],'currency'=>$p->currency,
            'amount_minor'=>Money::toMinor($p->amount,$p->currency),'action'=>false,
            'message'=>'The credit you used is back in My Wallet. Host earnings stay as booking credit.'];
    }

    public static function resolve(object $row): ?array
    {
        $u=User::find($row->recipient_id);
        if (!$u || $u->status!==User::ACTIVE || !ServiceNotices::valid($u->email)) return null;
        $info=$row->source==='credit_return' ? self::restored($u,$row->source_id) : self::detail($u,$row->source_id);
        if (!$info || $row->event!==$info['event'] || $row->revision!==self::version($info)) return null;
        $amount=self::money($info['amount_minor'],$info['currency']);
        $lines=[$info['title'].' · '.$amount,$info['message']];
        if (!empty($info['payment_ids'])) $lines[]='Payment · '.implode(', ',array_map(fn($id)=>sprintf('PAY-%06d',$id),$info['payment_ids']));
        $url=rtrim(config('app.frontend_url'),'/').'/my-credit-wallet';
        if (isset($info['id'])) {
            $url.='?refund='.$info['id'];
            $t=$info['totals'];
            if (isset($t['remaining_minor'],$t['card_minor'])) {
                $lines[]="Refunds for this payment\nReturned to card  ".self::money($t['card_minor'],$t['currency'])
                    ."\nCredit left  ".self::money($t['remaining_minor'],$t['currency'])
                    ."\nTotal refunded  ".self::money($t['total_minor'],$t['currency']);
            }
        }
        $lines[]="My Wallet\n".$url;
        if (isset($info['id'])) $lines[]="Receipts\n".rtrim(config('app.frontend_url'),'/').'/my-documents';
        return ['service'=>true,'to'=>$u->email,'subject'=>$info['title'].' · '.$amount,'body'=>implode("\n\n",$lines)];
    }

    /** Only show new transitions, never replay old refunds on rollout. */
    public static function inbox(User $payer): array
    {
        if ($payer->status!==User::ACTIVE) return [];
        $rows=DB::table(NotificationOutbox::TABLE)->where('recipient_id',$payer->id)
            ->where('audience','client')->whereIn('source',['refund_update','credit_return'])
            ->where('created_at','>=',now()->subDays(30))->where('event','!=','refund_choice')
            ->latest('id')->limit(24)->get()->unique(fn($row)=>$row->source.'-'.$row->source_id)->take(8);
        $updates=[];
        foreach ($rows as $row) {
            $restored=$row->source==='credit_return';
            $info=$restored ? self::restored($payer,$row->source_id) : self::detail($payer,$row->source_id,false);
            if (!$info || $info['event']==='refund_choice') continue;
            $updates[]=['id'=>$row->source_id,'restored'=>$restored,'title'=>$info['title'],'event'=>$info['event'],
                'action'=>$info['action'],'amount_minor'=>$info['amount_minor'],'currency'=>$info['currency'],
                'at'=>\Carbon\Carbon::parse($row->created_at)->toIso8601String()];
        }
        return $updates;
    }

    private static function provider(PaymentRefund $r): void
    {
        $entries=BusinessWalletEntry::whereIn('payment_id',$r->payment_ids??[])
            ->where(fn($q)=>$q->where('metadata->refund_id',$r->id)
                ->orWhere('event_key','like','settlement-refund:'.$r->id.':%'))
            ->with('wallet.business')->get();
        foreach ($entries->groupBy('wallet_id') as $rows) {
            $w=$rows->first()->wallet;
            if (!$w?->business) continue;
            // Full refunds can also move processing costs between the parties.
            // Use this business’s recorded allocation, including those fee changes.
            $funding=collect($r->credit_context['rows']??[])->where('business_id',$w->business_id);
            $net=$w->currency==='AUD' && $funding->isNotEmpty() && $funding->every(fn($row)=>isset($row['provider_debit_minor']))
                ? -(int)$funding->sum('provider_debit_minor') : (int)$rows->sum('amount_minor');
            if (!$net) continue;
            $entry=$rows->firstWhere('type','refund') ?? $rows->first();
            $body='Wallet change · '.self::money($net,$w->currency).' · Entry #'.$entry->id;
            foreach (NotificationTeam::members($w->business) as $u) {
                if (!PayoutNotifications::provider($u)) continue;
                self::bell($u,'provider-'.$r->id.'-'.$w->id,'Customer refund',$body,
                    '/payment-setup?business='.$w->business_id.'&wallet='.$w->id.'&entry='.$entry->id,$w->business_id);
            }
        }
    }

    public static function operator(User $user): bool
    {
        return $user->status===User::ACTIVE && AccessScope::isGlobal($user)
            && PaymentRefundAccess::platform($user) && PaymentRefundAccess::creditPlatform($user);
    }

    public static function failed(object $row): void
    {
        if ($row->source==='refund' && $row->channel==='prepare') self::alert($row->source_id,'prepare','Check refund notification preparation.');
        if ($row->source==='refund_update') self::alert($row->source_id,'delivery-'.$row->id,
            'Check notification #'.$row->id.' before resending. This does not change the refund.');
        if ($row->source==='credit_return') self::alert(0,'delivery-'.$row->id,
            'Check restored credit notification #'.$row->id.' before resending.');
    }

    private static function alert(int $id,string $key,string $body): void
    {
        $payment=$id ? PaymentRefund::whereKey($id)->value('source_payment_id') : null;
        foreach (User::role(['super_admin','admin'])->get() as $u) {
            if (self::operator($u)) self::bell($u,$id.'-'.$key,$id?'Review refund #'.$id:'Review wallet notification',
                $body,$payment?'/payments?payment='.$payment:'/notifications',null);
        }
    }

    private static function bell(User $u,string $key,string $title,string $body,string $link,?int $business): void
    {
        $data=(new AdminAlert($business?'wallet':'payment',$business?'ok':'warn',$title,$body,$link))->toArray($u);
        $data+=['refund_business'=>$business,'action'=>!$business];
        DB::table('notifications')->insertOrIgnore([
            'id'=>(string)Uuid::uuid5(Uuid::NAMESPACE_URL,'bookboll/refund/'.$key.'/'.$u->id),
            'type'=>AdminAlert::class,'notifiable_type'=>$u->getMorphClass(),'notifiable_id'=>$u->id,
            'data'=>json_encode($data,JSON_THROW_ON_ERROR),'created_at'=>now(),'updated_at'=>now(),
        ]);
    }
}
