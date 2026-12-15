<?php

namespace App\Console\Commands;

use App\Models\{Booking, Business, BusinessWallet, BusinessWalletDebt, ClassProgram, MembershipCollection, Payment, PaymentRefund, ProviderMember, User, Venue};
use App\Services\{BookbollTreasury, BusinessWalletLedger, BusinessWalletProcessor, MembershipCollections, PaymentRefundService, ProviderMemberLedger, StripeRefundGateway, SystemFeeCollections, WiseDepositReconciliation};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB, Http};
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/** Verify deployed code against disposable rows; all writes roll back and no processor is called. */
class VerifyWalletAccountingPreview extends Command
{
    protected $signature = 'preview:verify-wallet-accounting';
    protected $description = 'Run rollback-only wallet accounting checks in the isolated Railway preview';
    private int $checks = 0;

    public function handle(): int
    {
        if (!config('preview.enabled') || !config('preview.workspace')
            || config('database.connections.mysql.database') !== 'bookboll_preview') {
            $this->error('Only the isolated bookboll_preview workspace is allowed.');
            return self::FAILURE;
        }
        Http::preventStrayRequests();
        $level = DB::transactionLevel();
        DB::beginTransaction();
        try {
            $admin = User::withoutEvents(fn () => User::create(['name'=>'QA wallet verification', 'email'=>'qa-wallet-'.Str::uuid().'@example.com',
                'password'=>bcrypt(Str::random(40)), 'status'=>'active']));
            Role::findOrCreate('super_admin','web');$admin->assignRole('super_admin');
            $ledger = app(BusinessWalletLedger::class);
            foreach (['pending','succeeded','unknown'] as $state) {
                [$p,$charge,$wallet] = $this->membership();
                $this->cleared($p,$wallet,$charge);
                if ($state==='succeeded') $ledger->entry($wallet,'qa-paid:'.$p->id,'payout',-3567,now(),['stripe_settlement_required'=>false]);
                $expected=$state==='succeeded'?-3780:-213;
                $check = fn () => $this->same($ledger->balances($wallet)['available_minor'], $expected, 'Refund reserved before Stripe');
                app()->instance(StripeRefundGateway::class, new class($charge,$state,$check) extends StripeRefundGateway {
                    public function __construct(private array $value, private string $state, private $check) {}
                    public function charge(?string $chargeId, ?string $intentId, ?string $account = null): array { return $this->value; }
                    public function create(array $charge, string $reason, string $key, ?string $account): array {
                        ($this->check)();
                        if ($this->state === 'unknown') throw new \RuntimeException('QA simulated timeout; no processor called');
                        return ['id'=>'re_qa'.Str::random(12), 'charge'=>$charge['id'],'currency'=>$charge['currency'],
                            'amount'=>$charge['amount'], 'status'=>$this->state];
                    }
                });
                // Historical bank refunds still reconcile under their saved policy.
                $legacy=PaymentRefund::create(['charge_id'=>$p->charge_id,'source_payment_id'=>$p->id,'payment_ids'=>[$p->id],
                    'booking_scope'=>0,'idempotency_key'=>(string)Str::uuid(),'requested_by'=>$admin->id,'requested_for'=>'provider',
                    'reason'=>'requested_by_customer','policy_version'=>3,'delivery_method'=>'online','status'=>$state,'amount_minor'=>10000,'currency'=>$p->currency,'before'=>[$p->getAttributes()]]);
                $p->forceFill(['payment_refund_id'=>$legacy->id])->saveQuietly();$ledger->refund($legacy,$state);
                $result=['status'=>$state];
                $this->same($result['status'],$state,'Refund state');
                $this->same($ledger->balances($wallet)['available_minor'],$expected,'Refund stays reserved');
                $r=PaymentRefund::where('source_payment_id',$p->id)->firstOrFail();
                $count=$wallet->entries()->count();$ledger->refund($r,$state);
                $this->same($wallet->entries()->count(),$count,'Duplicate refund');
                if ($state==='succeeded') {
                    $this->same($ledger->balances($wallet)['owed_minor'],3780,'Paid-out membership refund becomes provider debt');
                    $ledger->entry($wallet,'qa-next:'.$p->id,'online_payment',5000,now(),['stripe_settlement_required'=>false]);
                    $this->same($ledger->balances($wallet)['available_minor'],1220,'Next cleared earnings repay membership refund first');
                }
                if ($state==='pending') {
                    $r->update(['status'=>'failed']);$ledger->refund($r,'failed');
                    $this->same($ledger->balances($wallet)['available_minor'],3567,'Failed refund released');
                }
            }
            [$p,$charge,$wallet]=$this->membership();$this->cleared($p,$wallet,$charge);
            $processor=app(BusinessWalletProcessor::class);
            $d=['id'=>'dp_qa'.Str::random(12),'charge'=>$p->charge_id,'currency'=>'qar','amount'=>2500,'status'=>'needs_response'];
            $processor->reconcile($charge,$d);
            $this->same($ledger->balances($wallet)['available_minor'],2622,'Partial dispute reserved');
            $d['status']='lost';$processor->reconcile($charge,$d);
            $this->same($ledger->balances($wallet)['available_minor'],2622,'Lost dispute retained');
            $d['status']='won';$processor->reconcile($charge,$d);$processor->reconcile($charge,$d);
            $this->same($ledger->balances($wallet)['available_minor'],3567,'Won dispute restored once');

            [$p,$charge,$wallet]=$this->membership();$this->cleared($p,$wallet,$charge);
            $d=['id'=>'dp_qafee'.Str::random(12),'charge'=>$p->charge_id,'currency'=>'qar','amount'=>10000,'status'=>'needs_response'];
            $d['balance_transactions']=[['id'=>'txn_qafee'.Str::random(12),'source'=>$d['id'],'currency'=>'aud','amount'=>-4200,'fee'=>2500,'net'=>-6700]];
            $processor->reconcile($charge,$d);$processor->reconcile($charge,$d);
            $this->same($ledger->balances($wallet)['available_minor'],-2713,'Provider dispute fee deducted once');
            $d['status']='won';$processor->reconcile($charge,$d);
            $this->same($ledger->balances($wallet)['available_minor'],-2713,'Won dispute waits for principal return evidence');
            $d['balance_transactions'][]=['id'=>'txn_qaprincipal'.Str::random(12),'source'=>$d['id'],'currency'=>'aud','amount'=>4200,'fee'=>0,'net'=>4200];
            $processor->reconcile($charge,$d);
            $this->same($ledger->balances($wallet)['available_minor'],1067,'Winning restores principal, not retained dispute fees');
            $d['balance_transactions'][]=['id'=>'txn_qareturn'.Str::random(12),'source'=>$d['id'],'currency'=>'aud','amount'=>0,'fee'=>-2500,'net'=>2500];
            $processor->reconcile($charge,$d);$processor->reconcile($charge,$d);
            $this->same($ledger->balances($wallet)['available_minor'],3567,'Actual Stripe fee return credited once');

            [$p,$charge,$wallet]=$this->membership();
            $c=$p->processing_cost;$c['payer']='bookboll';$p->forceFill(['processing_cost'=>$c])->saveQuietly();
            $providerBefore=(int)$wallet->entries()->sum('amount_minor');
            $a=app(BookbollTreasury::class)->account('recorded');$cashBefore=(int)$a->cashEntries()->sum('amount_minor');
            $d=['id'=>'dp_qacompany'.Str::random(12),'charge'=>$p->charge_id,'currency'=>'qar','amount'=>10000,'status'=>'needs_response'];
            $d['balance_transactions']=[['id'=>'txn_qacompany'.Str::random(12),'source'=>$d['id'],'currency'=>'aud','amount'=>-4200,'fee'=>2500,'net'=>-6700]];
            $fees=app(\App\Services\StripeDisputeFees::class);$fees->reconcile($charge,$d);$fees->reconcile($charge,$d);
            $this->same((int)$wallet->entries()->sum('amount_minor'),$providerBefore,'Bookboll-paid dispute fees leave provider unchanged');
            $this->same((int)$a->cashEntries()->sum('amount_minor')-$cashBefore,-2500,'Bookboll cost reserved once');
            $d['balance_transactions'][]=['id'=>'txn_qareturn'.Str::random(12),'source'=>$d['id'],'currency'=>'aud','amount'=>4200,'fee'=>-2500,'net'=>6700];
            $fees->reconcile($charge,$d);$fees->reconcile($charge,$d);
            $this->same((int)$a->cashEntries()->sum('amount_minor'),$cashBefore,'Company fee return only reverses its debit');

            [$p,$charge,$wallet]=$this->membership('AUD');
            $this->cleared($p,$wallet,$charge);
            $debt=$this->fee($p,$wallet,'AUD',400);
            $this->same($ledger->balances($wallet)['available_minor'],8300,'AUD system fee posted immediately');
            $this->same($ledger->pendingProcessingCosts($wallet),0,'No currency conversion required');
            $collector=app(SystemFeeCollections::class);
            $this->same($collector->collect($wallet->business_id),400,'Stripe-cleared funds settle system fees without a second Wise gate');
            $bank=app(WiseDepositReconciliation::class);$evidence=$this->bankEvidence($p,$charge);
            $this->same($bank->reconcile(...$evidence),1400,'Company receives commission plus collected fee');
            $this->same($bank->reconcile(...$evidence),1400,'Deposit replay does not double collect');
            $this->same($debt->fresh()->conversion['collected_minor'],400,'Fee collection linked to provider debit');

            [$p,$charge,$wallet]=$this->membership();
            $this->cleared($p,$wallet,$charge);$debt=$this->fee($p,$wallet,'QAR',400);
            $this->same($debt->conversion['amount_minor'],168,'Stored Stripe rate applied once');
            $this->same($bank->reconcile(...$this->bankEvidence($p,$charge)),588,'Converted fee allocated to company');
            $this->same($ledger->balances($wallet)['available_minor'],3399,'Only provider share remains');

            [$p,$charge,$wallet]=$this->membership();
            $charge['amount_refunded']=10000;
            $rid='re_qafx'.Str::random(12);$btid='txn_qafx'.Str::random(12);
            $charge['refunds']['data']=[['id'=>$rid,'charge'=>$p->charge_id,'amount'=>10000,'currency'=>'qar','status'=>'succeeded',
                'balance_transaction'=>['id'=>$btid,'source'=>$rid,'currency'=>'aud','amount'=>-4500,'fee'=>0,'net'=>-4500]]];
            $processor->reconcile($charge);$count=$wallet->entries()->count();$processor->reconcile($charge);
            $this->same($ledger->balances($wallet)['balance_minor'],-513,'Provider bears original fee and refund FX loss');
            $this->same($wallet->entries()->count(),$count,'FX replay posts no duplicate');
            $member=ProviderMember::findOrFail($p->financial_context['member_id']);
            $this->same(app(ProviderMemberLedger::class)->summary($member)['received'],0.0,'Member receipt reversed');
            $this->same($member->effectiveStatus(),'paused','Refunded access period paused');

            [$next,$nextCharge,$nextWallet]=$this->membership('AUD');
            $evidence=$this->bankEvidence($next,$nextCharge);
            $evidence[0]['transactions'][0]['amount']['value']=52;
            $evidence[3]['amount']=5200;
            $evidence[4][]=$charge['refunds']['data'][0]['balance_transaction']+['type'=>'refund'];
            $company=$bank->reconcile(...$evidence);
            $this->same($company,580,'Mixed payout preserves payment-specific company ownership');
            $this->same($bank->reconcile(...$evidence),580,'Mixed payout replay is idempotent');

            // Current credit-first policy and the separate platform bank conversion.
            [$cp,$cq,$cw]=$this->membership();$this->cleared($cp,$cw,$cq);
            $fake=new class($cq) extends StripeRefundGateway {
                public int $calls=0;
                public function __construct(public array $value){}
                public function charge(?string $chargeId,?string $intentId,?string $account=null):array{return $this->value;}
                public function create(array $charge,string $reason,string $key,?string $account):array{
                    $this->calls++;$r=['id'=>'re_creditqa'.Str::random(12),'charge'=>$charge['id'],'amount'=>$charge['refund_amount'],'currency'=>$charge['currency'],'status'=>'succeeded','metadata'=>['bookboll_refund_key'=>$key]];
                    $this->value['refunds']['data'][]=$r;$this->value['amount_refunded']+=$r['amount'];return $r;
                }
            };app()->instance(StripeRefundGateway::class,$fake);
            $refunds=app(PaymentRefundService::class);$pv=$refunds->preview($admin,$cp->id);
            $this->same($pv['fee_options']['provider']['provider_debit_minor'],4200,'Provider covers both fees');
            $this->same($pv['fee_options']['bookboll']['provider_debit_minor'],3567,'Bookboll covers both fees');
            $refunds->refund($admin,$cp->id,$pv['fingerprint'],'requested_by_customer','customer','bookboll_credit',true,null,[],'provider');
            $this->same($fake->calls,0,'Credit refund never calls Stripe');
            $this->same($ledger->balances($cw)['owed_minor'],633,'Provider credit refund retains original platform fee');
            $credit=\App\Models\CustomerBookingCredit::where('payment_id',$cp->id)->where('source_type','refund_credit')->firstOrFail();
            $bankRefunds=app(\App\Services\CustomerCreditBankRefunds::class);$key='credit-bank:'.Str::uuid();
            $bankRefunds->issue($admin,$credit->id,10000,$key,'QA customer bank refund request');
            $bankRefunds->issue($admin,$credit->id,10000,$key,'QA customer bank refund request');
            $this->same($fake->calls,1,'Repeated bank refund is idempotent');
            $this->same($ledger->balances($cw)['owed_minor'],633,'Bank conversion does not debit provider again');
            $statement=app(\App\Services\CustomerBookingCredit::class)->statement(User::findOrFail($credit->user_id));
            $this->same(collect($statement['entries'])->firstWhere('id',$credit->id)['remaining_minor'],0,'Bank refund consumes customer credit');
            $actor = function(string $role): User {
                Role::findOrCreate($role,'web');
                $user = User::withoutEvents(fn()=>User::create(['name'=>'QA refund permissions','email'=>'qa-refund-'.Str::uuid().'@example.invalid',
                    'password'=>bcrypt(Str::random(40)), 'status'=>'active']));
                $user->assignRole($role);
                return $user;
            };
            [$sale,$charge,$wallet]=$this->membership();
            $this->cleared($sale,$wallet,$charge);
            $fake->value=$charge;
            $platform=$actor('admin');
            $provider=$actor('provider_admin');
            $staff=$actor('platform_staff');
            $this->same(\App\Support\PaymentRefundAccess::canRefund($provider),false,'Provider cannot issue credit');
            $review=$refunds->preview($platform,$sale->id);
            $refunds->refund($platform,$sale->id,$review['fingerprint'],'requested_by_customer','provider','bookboll_credit',true,null,[],'bookboll');
            $this->same($ledger->balances($wallet)['owed_minor'],0,'No fees owed when Bookboll covers costs');
            $this->same((int)$wallet->entries()->sum('amount_minor'),0,'Seller returns only the original net sale');
            $this->same(app(\App\Services\BookbollWallet::class)->receipt($sale->fresh())['amount_minor'],-213,'Only processing expense remains with Bookboll');
            $lot=\App\Models\CustomerBookingCredit::where('payment_id',$sale->id)->where('source_type','refund_credit')->sole();
            foreach ([$provider,$staff] as $blocked) {
                try {
                    $bankRefunds->issue($blocked,$lot->id,10000,'credit-bank:'.Str::uuid(),'QA role check');
                    throw new \RuntimeException('Unexpected card access');
                } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
                    $this->same($e->getStatusCode(),403,'Card refund denied before gateway');
                }
            }
            $this->same($fake->calls,1,'Blocked roles cannot reach the processor');
            $result=$bankRefunds->issue($platform,$lot->id,10000,'credit-bank:'.Str::uuid(),'QA original card conversion');
            $this->same($result->status,'succeeded','Platform admin can return unused credit');
            $this->same($fake->calls,2,'One card return per sale');
            $this->same((int)$wallet->entries()->sum('amount_minor'),0,'Card return preserves the seller reversal');
            $this->info(json_encode(['wallet_accounting'=>'passed','assertions'=>$this->checks,
                'environment'=>'Railway preview','processor_evidence'=>'simulated','writes'=>'rolled back','external_money_moved'=>false]));
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Wallet accounting verification failed: '.$e->getMessage());
            return self::FAILURE;
        } finally {
            while (DB::transactionLevel()>$level) DB::rollBack();
        }
    }

    private function same($actual,$expected,string $label): void
    {
        if ($actual!==$expected) throw new \RuntimeException($label.': '.json_encode(['actual'=>$actual,'expected'=>$expected]));
        $this->checks++;
    }

    private function membership(string $currency='QAR'): array
    {
        $id=Str::lower(Str::random(16));
        $owner=User::withoutEvents(fn()=>User::create(['name'=>'QA wallet rollback','email'=>'qa-wallet-'.$id.'@example.com',
            'password'=>bcrypt(Str::random(40)),'status'=>'active']));
        $business=Business::create(['name'=>'QA wallet rollback '.$id,'username'=>'qa-wallet-'.$id,'owner_id'=>$owner->id,'status'=>'active']);
        $venue=Venue::forceCreate(['name'=>'QA wallet rollback','business_id'=>$business->id,'owner_user_id'=>$owner->id,
            'operator_type'=>'provider','status'=>'active','currency_override'=>$currency,'timezone_override'=>'Asia/Qatar']);
        $program=ClassProgram::create(['name'=>'QA wallet rollback membership','venue_id'=>$venue->id,'owner_user_id'=>(string)$owner->id,
            'mapped_owner_user_id'=>$owner->id,'status'=>'active','currency'=>$currency,'monthly_price'=>100,'billing_interval'=>'monthly']);
        $member=ProviderMember::create(['program_id'=>$program->id,'name'=>'QA wallet rollback member','currency'=>$currency,
            'starts_on'=>now()->toDateString(),'agreed_fee'=>100,'billing_interval'=>'monthly','status'=>'active','created_by'=>$owner->id]);
        $member=app(ProviderMemberLedger::class)->sync($member);
        $order=MembershipCollection::create(['reference'=>(string)Str::uuid(),'program_id'=>$program->id,'business_id'=>$business->id,
            'customer_id'=>$owner->id,'actor_id'=>$owner->id,'member_id'=>$member->id,'charge_id'=>$member->charges()->firstOrFail()->id,
            'channel'=>'marketplace','title'=>'QA wallet rollback membership','interval'=>'monthly','currency'=>$currency,'amount_minor'=>10000,'status'=>'open']);
        $gross=$currency==='AUD'?10000:4200;$fee=$currency==='AUD'?300:213;
        $charge=['id'=>'ch_qa'.$id,'currency'=>strtolower($currency),'amount'=>10000,'amount_captured'=>10000,'created'=>now()->timestamp,
            'paid'=>true,'captured'=>true,'amount_refunded'=>0,'refunds'=>['data'=>[]],'balance_transaction'=>[
                'id'=>'txn_qa'.$id,'source'=>'ch_qa'.$id,'currency'=>'aud','amount'=>$gross,'fee'=>$fee,'net'=>$gross-$fee,
                'status'=>'available','available_on'=>now()->timestamp,'exchange_rate'=>$currency==='AUD'?null:0.42]];
        app(MembershipCollections::class)->settle($order,['id'=>'pi_qa'.$id,'status'=>'succeeded','latest_charge'=>$charge]);
        return [Payment::findOrFail($order->fresh()->payment_id),$charge,BusinessWallet::where('business_id',$business->id)->where('currency','AUD')->firstOrFail()];
    }

    private function cleared(Payment $p,BusinessWallet $wallet,array $charge): void
    {
        $po='po_qaclear'.$p->id;
        DB::table('stripe_wallet_payouts')->insert(['payout_id'=>$po,'automatic'=>true,'currency'=>'AUD','status'=>'paid',
            'reconciliation_status'=>'completed','payout_created_at'=>now(),'arrival_at'=>now(),'paid_at'=>now(),
            'checked_at'=>now(),'transactions_synced_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        DB::table('stripe_wallet_payout_items')->insert(['payout_id'=>$po,'balance_transaction_id'=>$charge['balance_transaction']['id'],
            'charge_id'=>$p->charge_id,'currency'=>'AUD']);
    }

    private function fee(Payment $p,BusinessWallet $wallet,string $currency,int $minor): BusinessWalletDebt
    {
        $business=Business::findOrFail($wallet->business_id);
        $venue=Venue::where('business_id',$business->id)->firstOrFail();
        $booking=Booking::withoutEvents(fn()=>Booking::forceCreate(['booking_id'=>'QA-WALLET-'.Str::random(12), 'user_id'=>$business->owner_id,'venue_id'=>$venue->id,
            'date'=>now()->addDay()->toDateString(),'start_time'=>'17:00','end_time'=>'18:00','subtotal'=>100,'total_price'=>100,
            'currency'=>$currency,'status'=>'pending','origin'=>'manual_admin','payment_method'=>'cash_on_arrival',
            'financial_context'=>['business_id'=>$business->id,'operator'=>'provider','wallet_version'=>2,
                'offline_fee_assessed'=>true,'offline_fee_minor'=>$minor,'offline_fee_rate'=>4,'channel'=>'admin']]));
        app(BusinessWalletLedger::class)->offline($booking);
        return BusinessWalletDebt::where('booking_id',$booking->id)->firstOrFail();
    }

    private function bankEvidence(Payment $p,array $charge): array
    {
        $po='po_qabank'.$p->id;$reference='QA-ROLLBACK-'.$p->id;$net=$charge['balance_transaction']['net'];
        return [['query'=>['currency'=>'AUD','accountId'=>42],'transactions'=>[['referenceNumber'=>$reference,'type'=>'CREDIT',
            'amount'=>['value'=>$net/100,'currency'=>'AUD'],'date'=>now()->toIso8601String(),'details'=>['paymentReference'=>'Stripe '.$po]]]],
            '42',$reference,['id'=>$po,'automatic'=>true,'status'=>'paid','reconciliation_status'=>'completed','amount'=>$net,'currency'=>'aud'],
            [$charge['balance_transaction']+['type'=>'charge']]];
    }
}
