<?php
namespace App\Console\Commands;

use App\Models\{User,Business,Venue,Listing,Booking,Payment,CustomerBookingCredit as Credit,CustomerBookingCreditUse as CreditUse};
use App\Services\{CustomerBookingCredit,CustomerCreditQuote,BusinessWalletLedger,BookbollTreasury,BookbollWallet};
use App\Models\{HostedGame, GameJoinRequest};
use App\Services\{EventJoinPaymentService, StripeRefundGateway, CustomerCreditBankRefunds};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB,Http,Notification};
use Illuminate\Support\Str;
use Carbon\CarbonImmutable;

/** Exercises deployed financial services; every synthetic row is rolled back. */
class VerifyCustomerWalletPreview extends Command
{
    protected $signature='preview:verify-customer-wallets';
    protected $description='Verify customer credit payments, refunds and provider payout reservations with rollback-only preview fixtures';
    private array $checks=[];
    private function same($actual,$expected,string $label):void {
        if($actual!==$expected)throw new \RuntimeException($label.': expected '.json_encode($expected).', got '.json_encode($actual));
        $this->checks[]=$label;
    }
    public function handle():int {
        if(!config('preview.enabled')||!config('preview.workspace')||DB::connection()->getDatabaseName()!=='bookboll_preview'){
            $this->error('Only the isolated Railway preview is allowed.');return self::FAILURE;
        }
        $originalClock=\Carbon\Carbon::getTestNow();
        Http::preventStrayRequests();Notification::fake();$level=DB::transactionLevel();DB::beginTransaction();
        try{
            app(\App\Services\FinancialHandoverAccounting::class)->lockPayoutOwner();
            $id=Str::lower(Str::random(16));$creditService=app(CustomerBookingCredit::class);$ledger=app(BusinessWalletLedger::class);
            $user=User::withoutEvents(fn()=>User::create(['name'=>'QA rollback credit '.$id,'email'=>'qa-credit-'.$id.'@example.com','password'=>bcrypt(Str::random(40)),'status'=>'active']));
            $business=Business::create(['name'=>'QA rollback credit provider','username'=>'qa-credit-'.$id,'owner_id'=>$user->id,'status'=>'active']);
            $venue=Venue::forceCreate(['name'=>'QA rollback credit venue','business_id'=>$business->id,'owner_user_id'=>$user->id,'operator_type'=>'provider','status'=>'active','currency_override'=>'AUD']);
            $listing=Listing::create(['name'=>'QA rollback credit listing','venue_id'=>$venue->id,'status'=>'active','base_price'=>40,'capacity'=>2,'slot_duration'=>60,'payment_options'=>[]]);
            $account=app(BookbollTreasury::class)->account('recorded');$before=app(BookbollWallet::class)->balances($account);
            // Ensure this isolated test's company-side refund is funded even if other preview QA rows carry debt.
            $gross=max(10000,(abs((int)$before['negative_minor'])+10000)*10);$fee=intdiv($gross,5);$host=$gross-$fee;
            $reservedBefore=BookbollTreasury::poolReservations();
            $source=Payment::withoutEvents(fn()=>Payment::forceCreate(['payment_id'=>'QA-CREDIT-'.$id,'user_id'=>$user->id,'source_type'=>'event_join','method'=>'online','type'=>'full','status'=>'paid','amount'=>$gross/40,'currency'=>'QAR','paid_at'=>now(),'charge_id'=>'ch_qa_credit_'.$id,
                'financial_context'=>['operator'=>'event_host','total_minor'=>$gross*5/2,'host_credit_minor'=>$host*5/2,'platform_fee_minor'=>$fee*5/2,'net_fee_minor'=>$fee*5/2,'processing_fee_policy'=>\App\Services\StripeProcessingFees::POLICY],
                'processing_cost'=>['status'=>'confirmed','payer'=>'bookboll','settlement_currency'=>'AUD','settlement_payment_minor'=>$gross,'settlement_bookboll_fee_minor'=>$fee,'settlement_fee_minor'=>300,'balance_transaction_id'=>'txn_qa_credit_'.$id]]));
            $credit=Credit::create(['user_id'=>$user->id,'payment_id'=>$source->id,'game_id'=>0,'request_id'=>0,'currency'=>'AUD','amount_minor'=>$host,'native_currency'=>'QAR','native_amount_minor'=>(int)($host*5/2),'available_at'=>now()->addHour()]);
            $available=fn()=>$creditService->statement($user)['backing']['available_minor'];
            $this->same(BookbollTreasury::poolReservations()-$reservedBefore,$host,'Pending host funds protected at shared bank');
            $this->same($available(),0,'Event must end first');$credit->update(['available_at'=>now()->subHour()]);
            $this->same($available(),0,'Stripe paid alone does not prove Wise receipt');
            $po='po_qa_credit_'.$id;
            DB::table('stripe_wallet_charges')->insert(['charge_id'=>$source->charge_id,'balance_transaction_id'=>'txn_qa_credit_'.$id,'currency'=>'AUD','status'=>'available','available_on'=>now()->subDay()]);
            DB::table('stripe_wallet_payouts')->insert(['payout_id'=>$po,'currency'=>'AUD','status'=>'paid','automatic'=>true,'reconciliation_status'=>'completed','payout_created_at'=>now()->subDay(),'arrival_at'=>now(),'paid_at'=>now(),'checked_at'=>now(),'transactions_synced_at'=>now()]);
            DB::table('stripe_wallet_payout_items')->insert(['payout_id'=>$po,'charge_id'=>$source->charge_id,'balance_transaction_id'=>'txn_qa_credit_'.$id,'currency'=>'AUD']);
            DB::table('bookboll_wise_deposits')->insert(['account_id'=>$account->id,'wise_reference'=>'qa-credit-'.$id,'stripe_payout'=>$po,'wise_balance'=>'qa-synthetic-rollback','received_minor'=>$gross-300,'company_minor'=>$fee-300,'received_at'=>now()]);
            $this->same($available(),$host,'Exact source bank evidence releases AUD backing for QAR credit');
            $company=app(BookbollWallet::class);
            $cleared=$company->balances($account);
            $this->same($cleared['cash_minor']-$before['cash_minor'],$fee-300,'Only the net event fee reaches company cash');
            $this->same($cleared['customer_credit_pool']['protected_minor']-$before['customer_credit_pool']['protected_minor'],$host,'All host earnings remain outside payouts');
            $this->same($company->statement($account)->where('type','credit_backing')->count(),0,'Company statement excludes customer principal');
            $makeBooking=function(string $operator='provider',int $minor=10000,string $currency='QAR')use($user,$business,$venue,$listing){
                $ctx=['wallet_version'=>2,'operator'=>$operator,'business_id'=>$business->id,'channel'=>'marketplace','total_minor'=>$minor,'net_fee_minor'=>intdiv($minor,10),'currency'=>$currency];
                $b=Booking::create(['user_id'=>$user->id,'venue_id'=>$venue->id,'listing_id'=>$listing->id,'date'=>now()->addMonths(2)->toDateString(),'start_time'=>'17:00','end_time'=>'18:00','subtotal'=>$minor/100,'total_price'=>$minor/100,'currency'=>$currency,'status'=>'pending','origin'=>'bookboll_web','payment_method'=>'online_payment']);
                $b->forceFill(['financial_context'=>$ctx])->saveQuietly();
                Payment::create(['payment_id'=>'QA-CREDIT-BOOKING-'.Str::uuid(),'booking_id'=>$b->id,'user_id'=>$user->id,'amount'=>$minor/100,'currency'=>$currency,'status'=>'pending','method'=>'online','type'=>'full','financial_context'=>$ctx]);return $b;
            };
            $b=$makeBooking();$quote=app(CustomerCreditQuote::class)->create($user,'QAR',10000);
            $creditService->reserve($user,[$b->id],$quote['id']);
            $this->same(BookbollTreasury::poolReservations()-$reservedBefore,$host,'Checkout reservations remain protected');
            $creditService->consumeBookings([$b->id]);$creditService->consumeBookings([$b->id]);
            $wallet=$ledger->wallet($business->id,'AUD');$use=CreditUse::where('booking_id',$b->id)->firstOrFail();
            $this->same($available(),$host-4000,'Credit deducted once');
            $this->same(BookbollTreasury::poolReservations()-$reservedBefore,$host-4000,'Only consumed credit leaves the pool');
            $this->same($ledger->balances($wallet)['available_minor'],0,'Credit earnings cannot pay out during seven-day processing');
            $this->same($ledger->balances($wallet)['under_process_minor'],3600,'Credit share shows under process');
            \Carbon\Carbon::setTestNow(now()->addDays(7));
            $source->forceFill(['paid_at'=>now()])->saveQuietly();
            $this->same($ledger->balances($wallet)['available_minor'],3600,'Provider receives AUD 36 after seven days');
            $this->same($wallet->entries()->where('type','booking_credit_payment')->count(),1,'Replay creates no duplicate provider income');
            $this->same(\App\Support\BookingPaymentSync::derivePaymentStatus($b->fresh()),'fully_paid','Credit-only receipts fully cover booking');
            $wallet->update(['auto_payout'=>true,'bank_details'=>['country'=>'AU','account'=>'12345678']]);
            $clock=CarbonImmutable::now()->addMonth()->startOfMonth()->addHours(8);$payout=$ledger->requestMonthEnd($wallet,$clock);
            $this->same((int)$payout->amount_minor,3600,'Month end reserves cleared credit provider share');
            $this->same($payout->fresh()->status,'pending','Superadmin approval remains required');
            $this->same($ledger->requestMonthEnd($wallet,$clock),null,'Month-end request is idempotent');
            $companyBeforeReturn=app(BookbollWallet::class)->balances($account)['cash_minor'];
            $creditService->cancelBooking($b,true);$this->same($use->fresh()->state,'returned','Bookboll returns credit despite a reserved provider payout');
            $this->same($ledger->balances($wallet)['owed_minor'],0,'A payout reservation is not provider debt');
            $this->same(\App\Models\BusinessWalletDebt::where('business_id',$business->id)->count(),0,'Reserved payout refund creates no artificial advance');
            $this->same(app(BookbollWallet::class)->balances($account)['cash_minor'],$companyBeforeReturn-400,'Credit restoration reverses only company commission');
            $payout->update(['status'=>'cancelled']);$creditService->reconcileReturns($b->id);
            $this->same($use->fresh()->state,'returned','Cancelled reservation restores funded credit');
            $this->same($available(),$host,'Refund restores exact AUD debit');
            $b2=$makeBooking();$q2=app(CustomerCreditQuote::class)->create($user,'QAR',10000);$creditService->reserve($user,[$b2->id],$q2['id']);$creditService->consumeBookings([$b2->id]);
            \Carbon\Carbon::setTestNow(now()->addDays(7));
            $source->forceFill(['paid_at'=>now()])->saveQuietly();
            $ledger->entry($wallet,'qa-credit-paid-'.$id,'payout',-3600,now(),['stripe_settlement_required'=>false]);
            $creditService->cancelBooking($b2,true);$use2=CreditUse::where('booking_id',$b2->id)->firstOrFail();
            $this->same($use2->state,'returned','Bookboll advances credit after provider payout');
            $this->same($ledger->balances($wallet)['owed_minor'],3600,'Completed payout refund records the provider shortfall');
            $this->same((int)\App\Models\BusinessWalletDebt::where('business_id',$business->id)->sum('amount_minor'),3600,'Only the completed payout needs a company advance');
            $creditService->cancelBooking($b2,true);
            $this->same(\App\Models\BusinessWalletDebt::where('business_id',$business->id)->count(),1,'Refund replay cannot duplicate advance debt');
            $recovery=$ledger->entry($wallet,'qa-credit-recovery-'.$id,'online_payment',3600,now()->addDay(),['stripe_settlement_required'=>false]);
            $creditService->reconcileReturns($b2->id);$this->same($use2->fresh()->state,'returned','Uncleared recovery does not delay customer credit');
            $recovery->update(['available_at'=>now()->subSecond()]);$creditService->reconcileReturns($b2->id);
            $this->same($ledger->balances($wallet)['owed_minor'],0,'Cleared future income offsets provider debt');
            $this->same($use2->fresh()->state,'returned','Cleared provider recovery funds the refund');
            $this->same($available(),$host,'Recovered refund restores exact AUD amount');
            $mixed=$makeBooking('provider',(int)($host*5/2)+2000);$q=app(CustomerCreditQuote::class)->create($user,'QAR',(int)($host*5/2)+2000);$creditService->reserve($user,[$mixed->id],$q['id']);
            $this->same((int)round(Payment::where('booking_id',$mixed->id)->where('method','online')->value('amount')*100),2000,'Mixed payment charges Stripe only for remainder');
            $creditService->cancelBooking($mixed,false);$this->same($available(),$host,'Abandoned checkout releases reservation');
            $cross=$makeBooking('bookboll',5000,'QAR');$q=app(CustomerCreditQuote::class)->create($user,'QAR',5000);
            $expectedAud=intdiv(5000*$q['rate']['numerator']+$q['rate']['denominator']-1,$q['rate']['denominator']);
            $this->same($q['aud_minor'],$expectedAud,'Saved QAR to AUD quote uses verified settlement reference');
            $creditService->reserve($user,[$cross->id],$q['id']);$creditService->consumeBookings([$cross->id]);
            $this->same($ledger->balances($wallet)['available_minor'],0,'Bookboll-owned credit receipt creates no provider share');
            $creditService->cancelBooking($cross,true);$this->same($available(),$host,'Native refund restores original AUD backing');
            $this->same($creditService->statement($user)['balances'][0]['available_minor'],(int)($host*5/2),'Refund restores exact QAR face value');
            try{app(CustomerCreditQuote::class)->create($user,'AUD',1000);throw new \RuntimeException('Cross-currency credit incorrectly allowed');}catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){$this->checks[]='Credit cannot pay another currency';}
            $credit->update(['blocked_at'=>now(),'blocked_reason'=>'QA review']);$this->same($available(),0,'Review hold prevents new spending');
            $this->same(BusinessWalletLedger::offlineRate($listing)['rate'],0.0,'No offline booking fee');
            $this->eventRefunds($source);
            $this->line(json_encode(['passed'=>true,'checks'=>$this->checks,'external_money_moved'=>false,'settlement_evidence'=>'synthetic rollback-only fixture','rows_persisted'=>0],JSON_PRETTY_PRINT));return self::SUCCESS;
        }catch(\Throwable $e){$this->error($e->getMessage().' at '.$e->getFile().':'.$e->getLine());return self::FAILURE;}
        finally{while(DB::transactionLevel()>$level)DB::rollBack();\Carbon\Carbon::setTestNow($originalClock);}
    }
    /** Synthetic receipts only. Never submit a processor refund or send an invitation. */
    private function eventRefunds(Payment $template): void
    {
        $account = fn() => User::withoutEvents(fn()=>User::forceCreate([
            'uuid'=>(string)Str::uuid(), 'name'=>'QA refund rollback',
            'email'=>Str::uuid().'@example.invalid', 'password'=>bcrypt(Str::random(40)), 'status'=>'active',
        ]));
        $host = $account();
        $player = $account();
        $events = app(EventJoinPaymentService::class);
        $gateway = new class extends StripeRefundGateway {
            public function charge(?string $chargeId, ?string $intentId, ?string $account = null): array
            {
                if (!str_starts_with((string)$chargeId, 'ch_qa_policy_')) throw new \LogicException('Unexpected receipt');
                return ['id'=>$chargeId, 'paid'=>true, 'captured'=>true, 'amount'=>10000,
                    'currency'=>'qar', 'amount_refunded'=>0, 'refunds'=>['data'=>[]]];
            }
            public function create(array $charge, string $reason, string $key, ?string $account): array
            {
                throw new \LogicException('No card refunds allowed in this fixture');
            }
        };
        $original = app(StripeRefundGateway::class);
        $originalPolicy = config('refund_decisions.enabled');
        app()->instance(StripeRefundGateway::class, $gateway);
        try {
            foreach (['early','late','deposit','cancelled'] as $case) {
                config(['refund_decisions.enabled'=>true]);
                $baseline = BookbollTreasury::reservations();
                $deposit = in_array($case,['deposit','cancelled'],true);
                $mode = $deposit ? 'deposit' : 'full_online';
                $game = HostedGame::withoutEvents(fn()=>HostedGame::forceCreate([
                    'uuid'=>(string)Str::uuid(),'host_customer_id'=>$host->uuid,'title'=>'QA refund rollback',
                    'published_at'=>now(),'status'=>'published','moderation_status'=>'active','payment_model_version'=>2,
                    'payment_mode'=>$mode,'max_players'=>2,'game_date'=>now()->addDays($case==='late'?1:4)->toDateString(),
                    'start_time'=>'10:00','end_time'=>'11:00',
                ]));
                $join = GameJoinRequest::create(['game_id'=>$game->id,'joiner_customer_id'=>$player->uuid,
                    'status'=>'confirmed','payment_status'=>'paid']);
                $key = Str::random(14);
                $payment = Payment::withoutEvents(fn()=>Payment::forceCreate([
                    'user_id'=>$player->id,'payment_id'=>'QA-POLICY-'.$key,'charge_id'=>'ch_qa_policy_'.$key,
                    'method'=>'online','source_type'=>'event_join','type'=>$deposit?'deposit':'full',
                    'status'=>'paid','paid_at'=>now(),'currency'=>'QAR','amount'=>100,
                    'financial_context'=>array_replace($template->financial_context,[
                        'hosted_game_id'=>$game->id,'event_join_request_id'=>$join->id,'host_customer_id'=>$host->id,
                        'event_payment_mode'=>$mode,'total_minor'=>10000,'host_credit_minor'=>$deposit?0:9000,
                        'platform_fee_minor'=>$deposit?10000:1000,'net_fee_minor'=>$deposit?10000:1000]),
                    'processing_cost'=>array_replace($template->processing_cost,[
                        'settlement_payment_minor'=>4000,'settlement_bookboll_fee_minor'=>$deposit?4000:400,
                        'settlement_fee_minor'=>200,'balance_transaction_id'=>'txn_qa_policy_'.$key]),
                ]));
                $join->update(['payment_id'=>$payment->id]);
                if (!$deposit) {
                    $earnings = Credit::create(['user_id'=>$host->id,'payment_id'=>$payment->id,'game_id'=>$game->id,
                        'request_id'=>$join->id,'source_type'=>'event_earnings','currency'=>'AUD','amount_minor'=>3600,
                        'native_currency'=>'QAR','native_amount_minor'=>9000,'available_at'=>now()->addDays(5)]);
                    $this->same(CustomerCreditBankRefunds::eligibleSource($earnings),false,'Host earnings cannot return to a card');
                }
                try {
                    $events->cancelRequest($host,$join);
                    throw new \LogicException('Host removed a paid player');
                } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
                    $this->same($e->getStatusCode(),403,'Paid player removal blocked');
                }
                $refundable = in_array($case,['early','cancelled'],true);
                if ($refundable && !\App\Support\WorkspaceStripeSandbox::enabled()) {
                    $this->warn('Sandbox disabled. Skipping simulated refund for '.$case);
                    continue;
                }
                if ($case==='cancelled') {
                    $game->forceFill(['status'=>'cancelled'])->saveQuietly();
                    $events->cancelEvent($game);
                } else {
                    $events->cancelRequest($player,$join);
                    $events->cancelRequest($player,$join);
                }
                $issued = Credit::where('payment_id',$payment->id)->where('source_type','refund_credit')->get();
                $this->same($issued->count(),$refundable?1:0,'Player refund count for '.$case);
                if ($refundable) {
                    $this->same((int)$issued->first()->native_amount_minor,10000,'Full captured payment credited for '.$case);
                    $lot = $issued->sole();
                    $this->same(CustomerCreditBankRefunds::eligibleSource($lot),false,'Unchosen funds cannot be manually withdrawn');
                    $held = BookbollTreasury::reservations();
                    $this->same($held['awaiting_decision_minor']-$baseline['awaiting_decision_minor'],4000,'Decision holds exact AUD settlement');
                    $this->same($held['total_minor']-$baseline['total_minor'],4000,'Host and customer backing counted only once');
                    $this->same($held['unverified_refunds'],$baseline['unverified_refunds'],'Refund backing reconciles');
                    $check = app(\App\Services\PayoutReconciliation::class);
                    $review = $check->review($held['total_minor']+99,100);
                    $this->same($review['remaining_minor'],-1,'One cent below payout coverage');
                    $this->same((bool)$review['blocked_reason'],true,'Company and provider payout guard blocks a shortfall');
                    $statement = fn()=>app(CustomerBookingCredit::class)->statement($player)['balances'][0];
                    $prior = $statement()['available_minor'];
                    $this->same($statement()['decision_minor'],10000,'Unselected QAR refund is held separately');
                    $destination = $deposit ? 'card' : 'credit';
                    $decisions = app(\App\Services\RefundDecisions::class);
                    $controller = app(\App\Http\Controllers\CustomerBookingCreditController::class);
                    $request = \Illuminate\Http\Request::create('/api/customer/booking-credits/refunds/'.$lot->refund_id.'/choice','POST',[
                        'currency'=>'QAR','amount_minor'=>10000,'destination'=>$destination,'confirmed'=>true,
                    ]);
                    $request->setUserResolver(fn()=>$player);
                    $wallet = fn()=>$controller->index($request,app(CustomerBookingCredit::class))->getData(true)['data'];
                    $this->same($wallet()['refund_requests'][0]['id']??null,(int)$lot->refund_id,'Wallet offers the approved refund');
                    $this->same($decisions->pending($host),[],'Host cannot see player refund choices');
                    $submit=fn()=>$controller->decide($request,$decisions,$lot->refund_id)->getData(true)['data'];
                    $choice=$submit();
                    $this->same($choice['state'],$deposit?'card_requested':'credit_accepted','Customer refund destination recorded');
                    $this->same($submit(),$choice,'Choice replay is idempotent');
                    $this->same($wallet()['refund_requests'],[],'Confirmed choice removed from wallet requests');
                    $this->same($statement()['available_minor']-$prior,$deposit?0:10000,'Only accepted credit is spendable');
                    $this->same(CustomerCreditBankRefunds::eligibleSource($lot->fresh()),false,'No second card refund');
                    $this->same(BookbollTreasury::poolReservations(),$held['total_minor'],'Destination change keeps full backing');
                }
                if (!$deposit) $this->same((bool)$earnings->fresh()->revoked_at,true,'Host credit reversed after player leaves');
            }
        } finally {
            app()->instance(StripeRefundGateway::class, $original);
            config(['refund_decisions.enabled'=>$originalPolicy]);
        }
    }
}
