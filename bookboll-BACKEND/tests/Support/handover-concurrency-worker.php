<?php
use App\Models\{Business,Payment,VenueFinancialHandover};
use App\Services\{BusinessWalletLedger,FinancialHandoverAccounting,MembershipWalletLedger};
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\{DB,Http};
require __DIR__.'/../../vendor/autoload.php';
$app=require __DIR__.'/../../bootstrap/app.php';$app->make(Kernel::class)->bootstrap();
if(!$app->environment('testing') || DB::connection()->getDriverName()!=='mysql' || !in_array(DB::connection()->getDatabaseName(),['bookboll_test','bookboll_fee_details_test'],true))exit(90);
config(['business_wallet.financial_handovers_enabled'=>true,'preview.enabled'=>false]);Http::preventStrayRequests();
$id=(int)$argv[1];$action=$argv[2];$start=(float)$argv[3];
while(microtime(true)<$start)usleep(1000);
$proposal=VenueFinancialHandover::findOrFail($id);$ledger=app(BusinessWalletLedger::class);
try{
    if($action==='activate') app(FinancialHandoverAccounting::class)->activate($proposal);
    elseif($action==='payout') $ledger->requestMonthEnd($ledger->wallet($proposal->from_business_id,'AUD'),\Carbon\CarbonImmutable::now()->addMonth()->startOfMonth());
    elseif($action==='refund') DB::transaction(function()use($proposal){
        Business::whereKey($proposal->from_business_id)->lockForUpdate()->firstOrFail();usleep(250000);
        $p=Payment::whereKey($proposal->candidate['contracts'][0]['payment_ids'][0])->lockForUpdate()->firstOrFail();
        $p->forceFill(['processor_adjustment'=>['loss_minor'=>10000],'status'=>'refunded'])->saveQuietly();app(MembershipWalletLedger::class)->sync($p);
    },3);
    echo json_encode(['result'=>'completed']);
}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){echo json_encode(['result'=>'blocked','status'=>$e->getStatusCode()]);}
