<?php
use App\Models\{Business,FinancialContract,FinancialContractAssignment,Payment,User,VenueBusinessTransfer,VenueFinancialHandover};
use App\Services\{BookbollTreasury,BookbollWallet,BusinessWalletLedger,FinancialHandoverAccounting,StripeProcessingFees,StripeWalletAvailability};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
uses(RefreshDatabase::class);
beforeEach(function(){
    config(['business_wallet.financial_handovers_enabled'=>true,'preview.enabled'=>false,'preview.workspace'=>true]);
    $this->user=User::factory()->create(['status'=>'active']);
    $this->source=Business::create(['name'=>'Original owner','username'=>'handover-source','owner_id'=>$this->user->id,'status'=>'active']);
    $this->target=Business::create(['name'=>'Receiving owner','username'=>'handover-target','owner_id'=>User::factory()->create(['status'=>'active'])->id,'status'=>'active']);
    $this->ledger=app(BusinessWalletLedger::class);$this->account=app(BookbollTreasury::class)->account('recorded');
});
function handoverReceipt($t,?int $business,int $minor=10000):Payment {
    $id=uniqid();$fee=$business?(int)($minor/10):0;$processing=(int)($minor*0.03);
    $p=Payment::withoutEvents(fn()=>Payment::forceCreate(['user_id'=>$t->user->id,'payment_id'=>'HANDOVER-'.$id,'charge_id'=>'ch_'.$id,'type'=>'full','source_type'=>'membership','method'=>'online','status'=>'paid','amount'=>$minor/100,'currency'=>'AUD','date'=>now(),'paid_at'=>now(),
        'financial_context'=>['wallet_version'=>2,'operator'=>$business?'provider':'bookboll','business_id'=>$business,'member_id'=>123,'channel'=>'marketplace','processing_fee_policy'=>StripeProcessingFees::POLICY,'net_fee_minor'=>$fee],
        'processing_cost'=>['status'=>'confirmed','payer'=>$business?'provider':'bookboll','currency'=>'AUD','amount_minor'=>$processing,'settlement_currency'=>'AUD','settlement_payment_minor'=>$minor,'settlement_bookboll_fee_minor'=>$fee,'settlement_fee_minor'=>$processing,'balance_transaction_id'=>'txn_'.$id]]));
    if($business){$w=$t->ledger->wallet($business,'AUD');foreach(['online_payment'=>$minor,'platform_fee'=>-$fee,'processing_fee'=>-$processing] as $type=>$amount)$t->ledger->entry($w,'handover-source:'.$id.':'.$type,$type,$amount,now(),['payment_id'=>$p->id,'stripe_settlement_required'=>true]);}
    return $p;
}
function clearHandoverReceipt(Payment $p):void {StripeWalletAvailability::recordBankProof('po_'.$p->id,now()->subSecond(),[['id'=>$p->processing_cost['balance_transaction_id'],'source'=>$p->charge_id]]);}
function handoverProposal($t,Payment $p,?int $target,string $responsibility='assignee'):VenueFinancialHandover {
    $source=$p->financial_context['business_id'];$operator=$source?'provider':'bookboll';
    $c=FinancialContract::create(['subject_type'=>'member','subject_id'=>123,'venue_id'=>123,'original_business_id'=>$source,'original_operator'=>$operator,'snapshot'=>['business_id'=>$source,'operator'=>$operator]]);
    $transfer=VenueBusinessTransfer::create(['reference'=>(string)Str::uuid(),'venue_id'=>123,'from_business_id'=>$source,'to_business_id'=>$target,'from_operator'=>$operator,'to_operator'=>$target?'provider':'bookboll','actor_id'=>$t->user->id,'status'=>'active','effective_at'=>now()->subMinute(),'scope'=>[],'impact'=>[],'review_version'=>str_repeat('a',64)]);
    $candidate=['contracts'=>[['contract_id'=>$c->id,'expected_version'=>1,'payment_ids'=>[$p->id],'cost_responsibility'=>$responsibility,'obligations'=>['refunds'=>true,'disputes'=>true,'future_collections'=>true,'arrival_collection'=>'original_business']]],
        'compensation'=>['amount_minor'=>0,'currency'=>'AUD'],'reviewed_evidence'=>[['contract_id'=>$c->id,'payments'=>[$p->fresh()->getAttributes()]]]];
    $proposal=VenueFinancialHandover::create(['reference'=>(string)Str::uuid(),'venue_transfer_id'=>$transfer->id,'from_business_id'=>$source,'to_business_id'=>$target,'status'=>'approved','candidate'=>$candidate,'review_version'=>hash('sha256',json_encode($candidate)),'created_by'=>$t->user->id,'reviewed_by'=>$t->user->id,'approved_at'=>now()]);
    $candidate['economic_review']=app(FinancialHandoverAccounting::class)->preview($proposal);
    $proposal->update(['candidate'=>$candidate,'review_version'=>hash('sha256',json_encode($candidate))]);
    return $proposal;
}
it('moves pending provider rights once and sends later refund obligations to their accepted owner',function($targetCompany){
    $p=handoverReceipt($this,$this->source->id);$proposal=handoverProposal($this,$p,$targetCompany?null:$this->target->id);
    $service=app(FinancialHandoverAccounting::class);$service->activate($proposal);$service->activate($proposal);
    $source=$this->ledger->wallet($this->source->id,'AUD');
    $target=fn()=> $targetCompany?app(BookbollWallet::class)->balances($this->account):$this->ledger->balances($this->ledger->wallet($this->target->id,'AUD'));
    expect($this->ledger->balances($source)['balance_minor'])->toBe(0)->and($target()['under_process_minor'])->toBe($targetCompany?9700:8700)
        ->and(FinancialContractAssignment::count())->toBe(1)->and(DB::table('financial_handover_lots')->count())->toBe(1);
    $lot=DB::table('financial_handover_lots')->where('handover_id',$proposal->id)->first();
    $detail=app(\App\Services\FinancialHandoverDetails::class)->forLots([$lot->id])[$lot->id];
    expect($detail['payment_reference'])->toBe($p->payment_id)->and($detail['transferred_minor'])->toBe(8700)
        ->and($detail['from_name'])->toBe('Original owner')->and($detail['to_name'])->toBe($targetCompany?'Bookboll':'Receiving owner')
        ->and($detail['cost_payer'])->toBe($targetCompany?'Bookboll':'Receiving owner')->and($detail)->not->toHaveKeys(['original_payment','customer','bank_snapshot']);
    clearHandoverReceipt($p);expect($target()['available_minor'])->toBe($targetCompany?9700:8700);
    $p->forceFill(['processor_adjustment'=>['loss_minor'=>10000],'status'=>'refunded'])->saveQuietly();
    expect($this->ledger->balances($source)['available_minor'])->toBe(0);
    $after=$target();expect($targetCompany?$after['negative_minor']:$after['available_minor'])->toBe(-300);
    $count=DB::table('business_wallet_entries')->count()+DB::table('bookboll_treasury_entries')->count();$service->synchronize();
    expect(DB::table('business_wallet_entries')->count()+DB::table('bookboll_treasury_entries')->count())->toBe($count)
        ->and($p->fresh()->financial_context['business_id'])->toBe($this->source->id);
})->with([false,true]);
it('rejects a paid-out unbacked receipt without creating a recipient credit or assignment',function(){
    $p=handoverReceipt($this,$this->source->id);clearHandoverReceipt($p);
    $this->ledger->entry($this->ledger->wallet($this->source->id,'AUD'),'already-paid-out','payout',-8700,now(),['stripe_settlement_required'=>false]);
    $proposal=handoverProposal($this,$p,$this->target->id);
    expect(fn()=>app(FinancialHandoverAccounting::class)->activate($proposal))->toThrow(HttpException::class)
        ->and(FinancialContractAssignment::count())->toBe(0)->and(DB::table('financial_handover_lots')->count())->toBe(0)
        ->and($proposal->fresh()->status)->toBe('approved');
});
it('does not move pending earnings away from an original owner with unrecovered debt',function($kind){
    $p=handoverReceipt($this,$this->source->id);
    if($kind==='negative')$this->ledger->entry($this->ledger->wallet($this->source->id,'AUD'),'old-debit','adjustment',-100,now(),['stripe_settlement_required'=>false]);
    else \App\Models\BusinessWalletDebt::create(['event_key'=>'uncollected-fee','business_id'=>$this->source->id,'type'=>'offline_fee','currency'=>'QAR','amount_minor'=>100]);
    $proposal=handoverProposal($this,$p,$this->target->id);
    expect(fn()=>app(FinancialHandoverAccounting::class)->activate($proposal))->toThrow(HttpException::class)
        ->and(DB::table('financial_handover_lots')->count())->toBe(0);
})->with(['negative','uncollected_fee']);
it('keeps Bookboll processing costs with Bookboll and requires cash backing for gross owned rights',function(){
    $p=handoverReceipt($this,null);$proposal=handoverProposal($this,$p,$this->target->id);
    expect(fn()=>app(FinancialHandoverAccounting::class)->activate($proposal))->toThrow(HttpException::class);
    $funding=handoverReceipt($this,null,1000);clearHandoverReceipt($funding);
    app(FinancialHandoverAccounting::class)->activate($proposal);
    expect(app(BookbollWallet::class)->balances($this->account)['available_minor'])->toBe(670)
        ->and($this->ledger->balances($this->ledger->wallet($this->target->id,'AUD'))['under_process_minor'])->toBe(10000);
    clearHandoverReceipt($p);
    expect(app(BookbollWallet::class)->balances($this->account)['available_minor'])->toBe(670)
        ->and($this->ledger->balances($this->ledger->wallet($this->target->id,'AUD'))['available_minor'])->toBe(10000);
});

it('rejects a refund arriving after review without posting any handover entries',function(){
    $p=handoverReceipt($this,$this->source->id);$proposal=handoverProposal($this,$p,$this->target->id);
    $p->forceFill(['processor_adjustment'=>['loss_minor'=>10000],'status'=>'refunded'])->saveQuietly();
    expect(fn()=>app(FinancialHandoverAccounting::class)->activate($proposal))->toThrow(HttpException::class)
        ->and(DB::table('financial_handover_lots')->count())->toBe(0)
        ->and(DB::table('business_wallet_entries')->where('type','contract_transfer')->count())->toBe(0)
        ->and(FinancialContractAssignment::count())->toBe(0);
});

it('runs the preview handover verification with all temporary records rolled back',function(){
    $before=[Payment::count(),Business::count(),DB::table('financial_handover_lots')->count(),DB::transactionLevel()];
    $database=config('database.connections.mysql.database');
    config(['preview.enabled'=>true,'preview.workspace'=>true,'database.connections.mysql.database'=>'bookboll_preview']);
    DB::connection()->setDatabaseName('bookboll_preview');
    try{$exit=\Illuminate\Support\Facades\Artisan::call('preview:verify-financial-handovers');$this->assertSame(0,$exit,\Illuminate\Support\Facades\Artisan::output());}
    finally{config(['database.connections.mysql.database'=>$database]);DB::connection()->setDatabaseName($database);}
    expect([Payment::count(),Business::count(),DB::table('financial_handover_lots')->count(),DB::transactionLevel()])->toBe($before);
});

it('keeps original receipt history without granting either provider refund authority after handover',function(){
    $p=handoverReceipt($this,$this->source->id);$proposal=handoverProposal($this,$p,$this->target->id);
    app(FinancialHandoverAccounting::class)->activate($proposal);
    \Spatie\Permission\Models\Role::findOrCreate('provider_admin','web');
    foreach([$this->source,$this->target] as $business){
        $actor=User::findOrFail($business->owner_id);$actor->assignRole('provider_admin');
        expect(\App\Support\PaymentRefundAccess::allows($actor))->toBeFalse();
        try{app(\App\Services\PaymentRefundService::class)->preview($actor,$p->id);$this->fail('Provider refund preview must be forbidden.');}
        catch(HttpException $e){expect($e->getStatusCode())->toBe(403);}
        expect(app(\App\Services\PaymentReportService::class)->authorizedQuery($actor)->whereKey($p->id)->exists())
            ->toBe($business->id===$this->source->id);
    }
    expect($p->fresh()->status)->toBe('paid')->and(\App\Models\PaymentRefund::count())->toBe(0);
});
