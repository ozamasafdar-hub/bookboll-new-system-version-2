<?php
namespace App\Console\Commands;

use App\Models\{Booking, Business, BusinessMembership, Listing, Payment, User, Venue};
use App\Services\{BookingOnlineCollections, BookingService, StripeProcessingFees, StripeService};
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Mail, Notification, Storage};
use Illuminate\Support\Str;

/** Persistent, inspectable QA fixtures. Never fabricates a paid charge or bank clearance. */
class PreviewArrivalCollections extends Command
{
    protected $signature = 'preview:arrival-collections {--verify}';
    protected $description = 'Prepare and verify actual Stripe sandbox arrival collections on isolated preview';

    public function handle(): int
    {
        abort_unless(config('preview.enabled') && config('preview.workspace')
            && DB::connection()->getDatabaseName() === 'bookboll_preview'
            && str_starts_with(config('services.stripe.secret'), 'sk_test_'),403,'Isolated sandbox preview only.');
        Mail::fake(); Notification::fake();
        $marker = 'qa/arrival-collections-dec10.json';
        $rows = Storage::disk('local')->exists($marker) ? json_decode(Storage::disk('local')->get($marker),true) : null;
        if (!$rows) {
            abort_if($this->option('verify'),422,'Prepare fixtures first.');
            $actor = User::role('super_admin')->where('email','preview-admin@bookboll.com')->firstOrFail();
            auth()->setUser($actor);
            $tag = Str::lower(Str::random(8));
            $owner = User::withoutEvents(fn()=>User::create(['name'=>'QA Arrival Collections '.$tag,'email'=>'qa-arrival-'.$tag.'@example.com','password'=>bcrypt(Str::random(48)),'status'=>'active']));
            $owner->assignRole('provider_admin');
            $business = Business::create(['name'=>'QA Arrival Collections '.$tag,'username'=>'qa-arrival-'.$tag,'owner_id'=>$owner->id,'status'=>'active']);
            BusinessMembership::create(['business_id'=>$business->id,'user_id'=>$owner->id,'role'=>'owner','scope'=>'all','status'=>'active']);
            $venue = Venue::forceCreate(['name'=>'QA Arrival Collections · sandbox only','business_id'=>$business->id,'owner_user_id'=>$owner->id,'operator_type'=>'provider','status'=>'active','currency_override'=>'QAR','timezone_override'=>'Asia/Qatar']);
            $listing = Listing::create(['name'=>'QA Arrival Collections · sandbox only','venue_id'=>$venue->id,'status'=>'active','base_price'=>100,'capacity'=>4,'slot_duration'=>60,'show_on_customer'=>false,'show_on_admin'=>true,'payment_options'=>[]]);
            $rows = [];
            foreach ([40,200] as $index=>$amount) {
                $request = new Request(['listing_id'=>$listing->id,'location_id'=>$venue->id,'customer_id'=>$actor->id,
                    'booking_date'=>now()->addMonths(2)->addDays($index)->toDateString(),'start_time'=>'17:00','end_time'=>'18:00','total'=>100,'payment_method'=>'cash','notes'=>'QA arrival collection '.$amount.' · sandbox only']);
                $request->setUserResolver(fn()=>$actor);
                $response = app(BookingService::class)->dashboardStore($request)->getData(true);
                abort_unless($response['success'],422,json_encode($response));
                $b = Booking::where('listing_id',$listing->id)->latest('id')->firstOrFail();
                $due = $b->payments()->whereIn('type',['full','remaining'])->firstOrFail();
                $collection = app(BookingOnlineCollections::class)->start($owner,$b->id,$due->id,$amount,5);
                $rows[] = ['booking_id'=>$b->id,'booking_ref'=>$b->booking_id,'source_payment_id'=>$due->id,'amount'=>$amount,
                    'business_id'=>$business->id,'listing_id'=>$listing->id,'session_id'=>$collection['payment_link_id'],'url'=>$collection['link']];
                Storage::disk('local')->put($marker,json_encode($rows,JSON_PRETTY_PRINT));
            }
        }
        if (!$this->option('verify')) { $this->line(json_encode($rows,JSON_PRETTY_PRINT)); return 0; }
        $client = new \Stripe\StripeClient(config('services.stripe.secret'));
        $results=[];
        foreach ($rows as $row) {
            $session=$client->checkout->sessions->retrieve($row['session_id']);
            if ($session->payment_status !== 'paid') { $results[]=['booking_id'=>$row['booking_id'],'status'=>$session->payment_status]; continue; }
            $first=app(StripeService::class)->fulfillPaidCheckoutSession($session->id,$session);
            abort_unless($first['processed'],422,json_encode($first));
            $second=app(StripeService::class)->fulfillPaidCheckoutSession($session->id,$session);
            abort_unless($second['already_processed'],422,'Replay was not idempotent.');
            $b=Booking::findOrFail($row['booking_id']);
            $p=$b->payments()->where('method','online')->sole();
            $intent=$client->paymentIntents->retrieve($session->payment_intent,['expand'=>['latest_charge.balance_transaction']]);
            if ($intent->latest_charge?->balance_transaction) app(StripeProcessingFees::class)->record($intent->latest_charge->toArray());
            $p->refresh();
            $remaining=(float)Payment::findOrFail($row['source_payment_id'])->amount;
            abort_unless($remaining === (float)max(0,100-$row['amount']) && (float)$b->total_price === (float)max(100,$row['amount'])
                && (int)$p->financial_context['net_fee_minor'] === $row['amount']*5,422,'Booking or fee amounts do not reconcile.');
            $entries=\App\Models\BusinessWalletEntry::where('payment_id',$p->id)->get();
            $cost=$p->processing_cost;
            if (($cost['status']??'') === 'confirmed') {
                $expected=$cost['settlement_payment_minor']-$cost['settlement_bookboll_fee_minor']-$cost['settlement_fee_minor'];
                abort_unless((int)$entries->sum('amount_minor') === $expected,422,'Provider wallet does not reconcile.');
            }
            $results[]=['booking_id'=>$b->id,'booking_ref'=>$b->booking_id,'payment_id'=>$p->id,'charge_id'=>$p->charge_id,
                'collected'=>$p->amount,'remaining'=>$remaining,'booking_total'=>$b->total_price,'currency'=>$p->currency,
                'fee_minor'=>$p->financial_context['net_fee_minor'],'processing_cost'=>$cost,'wallet_ids'=>$entries->pluck('wallet_id')->unique()->values(),
                'wallet_net_aud_minor'=>(int)$entries->sum('amount_minor'),'replay'=>'no duplicate receipt'];
        }
        $this->line(json_encode($results,JSON_PRETTY_PRINT));
        return 0;
    }
}
