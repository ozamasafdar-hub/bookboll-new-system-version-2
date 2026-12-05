<?php
use App\Models\Listing;
use App\Models\User;
use App\Models\Venue;
use App\Services\ListingDashboardService;
use App\Services\MarketplaceCatalogService;
use App\Support\CommissionPolicy;
use App\Support\ListingFeeControl;
use Illuminate\Http\Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
uses(RefreshDatabase::class);
function sharedDepositFixture(array $options = []): Listing {
    $venue = Venue::create(['name'=>'Shared deposit QA','status'=>Venue::ACTIVE,'currency_override'=>'QAR','min_advance_booking'=>0,'max_bookings_per_slot'=>1]);
    return Listing::create(['name'=>'Court','venue_id'=>$venue->id,'status'=>'active','base_price'=>100,'capacity'=>1,'slot_duration'=>60,'max_bookings_per_slot'=>1,'commission_rate'=>20,'website_commission_rate'=>10,'payment_options'=>$options+['shared_deposit'=>true,'deposit_enabled'=>true,'site_deposit_enabled'=>true]]);
}
it('shares percentage and fixed checkout deposits while keeping the real channel commissions',function(){
    foreach ([['online_deposit_pct'=>30],['deposit_amount'=>35],[]] as $options) {
        $listing=sharedDepositFixture($options);
        foreach ([4000,10000,30000] as $total) {
            $market=CommissionPolicy::quote($listing,'marketplace',$total,'QAR','deposit');
            $site=CommissionPolicy::quote($listing,'site',$total,'QAR','deposit');
            expect($market['due_now_minor'])->toBe($site['due_now_minor'])
                ->and($market['arrival_balance_minor'])->toBe($site['arrival_balance_minor'])
                ->and($market['fee_minor'])->toBe((int)round($total*.2))
                ->and($site['fee_minor'])->toBe((int)round($total*.1))
                ->and($site['due_now_minor']+$site['arrival_balance_minor'])->toBe($total);
        }
        $method=new ReflectionMethod(MarketplaceCatalogService::class,'paymentOptions');
        $quoted=$method->invoke(app(MarketplaceCatalogService::class),$listing);
        expect($quoted['deposit_amount'])->toBe($quoted['site_deposit_amount'])
            ->and((float)$quoted['deposit_percentage'])->toBe((float)$quoted['site_deposit_percentage'])
            ->and($quoted['deposit_floor_pct'])->toBe(20.0)
            ->and($quoted['site_deposit_floor_pct'])->toBe(20.0);
    }
});
it('normalizes edited settings and preserves the shared policy through dashboard round trips',function(){
    $listing=sharedDepositFixture();
    $actor=User::factory()->create();
    $request=Request::create('/','PUT');
    $request->setUserResolver(fn()=>$actor);
    $data=ListingFeeControl::prepare($request,['payment'=>['shared_deposit'=>true,'deposit_mode'=>'fixed','deposit_amount'=>35,'site_deposit_amount'=>60]],$listing);
    expect($data['payment']['site_deposit_amount'])->toBe(35.0);
    $service=app(ListingDashboardService::class);
    $mapped=(new ReflectionMethod($service,'mapPaymentIn'))->invoke($service,$data['payment']);
    $listing->payment_options=$mapped['payment_options'];
    $out=(new ReflectionMethod($service,'mapPaymentOut'))->invoke($service,$listing);
    expect($out['shared_deposit'])->toBeTrue()->and($out['deposit_amount'])->toBe(35.0)->and($out['site_deposit_amount'])->toBe(35.0);
    // A provider cannot weaken the policy with a site-only legacy field.
    $next=ListingFeeControl::prepare($request,['payment'=>['site_deposit_amount'=>1]],$listing);
    expect($next['payment']['site_deposit_amount'])->toBe(35.0);
    expect(fn()=>ListingFeeControl::prepare($request,['payment'=>['shared_deposit'=>true,'deposit_mode'=>'percentage','online_deposit_pct'=>15]],$listing))->toThrow(ValidationException::class);
});
