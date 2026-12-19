<?php

use App\Http\Controllers\Admin\NotificationEmailController;
use App\Http\Controllers\HelperController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\WhatsappController;
use App\Models\{Booking, Business, Listing, NotificationLog, Setting, User, Venue};
use App\Services\{NotificationSweepService, NotificationTemplateService, SettingService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

it('does not register any public or signed-in customer review action while paused', function () {
    expect(config('customer_reviews.enabled'))->toBeFalse();
    foreach (app('router')->getRoutes() as $route) {
        expect($route->getControllerClass())->not->toBe(ReviewController::class);
    }
    expect(app(HelperController::class)->homePageData()->getData(true)['data'])->toBe([]);
});

it('keeps provider and platform review templates dormant across unrelated edits', function () {
    Role::findOrCreate('provider_admin', 'web');
    $owner = User::factory()->create()->assignRole('provider_admin');
    $old = ['events' => ['review_request' => ['client' => ['email' => ['on' => true, 'body' => 'Old copy']]]]];
    $business = Business::create(['name'=>'Pause test','owner_id'=>$owner->id,'username'=>'pause-test',
        'status'=>Business::STATUS_ACTIVE,'plan'=>'free','notification_templates'=>$old]);
    Setting::updateOrCreate(['key'=>'notification_templates'], ['type'=>'json','value'=>json_encode($old)]);
    $active = ['events' => ['booking_reminder'=>['client'=>['email'=>['body'=>'New copy']]]]];
    $request = Request::create('/', 'PUT', ['templates'=>$active]);
    $request->setUserResolver(fn () => $owner);
    $service = app(NotificationTemplateService::class);
    expect(app(SettingService::class)->all()->getData(true)['data']['settings'])->not->toHaveKey('notification_templates');
    expect($service->saveBusiness($request)->getData(true)['data']['templates'])->toBe($active);
    $request->merge(['templates'=>['events'=>['review_request'=>['on'=>false]] + $active['events']]]);
    expect($service->savePlatform($request)->getData(true)['data']['templates'])->toBe($active);
    $visible = $service->getBusiness($request)->getData(true)['data'];
    expect($visible['platform'])->toBe($active)->and($visible['templates'])->toBe($active);
    config(['customer_reviews.enabled'=>true]);
    $restored = $service->getBusiness($request)->getData(true)['data'];
    foreach (['platform','templates'] as $scope) {
        expect($restored[$scope]['events']['review_request'])->toBe($old['events']['review_request']);
    }
});

it('omits yesterday’s visits, preserves reminders and ignores stale review acknowledgments', function () {
    Role::findOrCreate('provider_admin', 'web');
    $owner = User::factory()->create()->assignRole('provider_admin');
    $customer = User::factory()->create();
    $venue = Venue::create(['name'=>'Pause test','owner_user_id'=>$owner->id,'currency_override'=>'QAR']);
    $listing = Listing::create(['name'=>'Court','venue_id'=>$venue->id,'status'=>'active','base_price'=>100,
        'capacity'=>4,'slot_duration'=>60,'payment_options'=>[]]);
    foreach ([today()->subDay(),today()->addDay()] as $day) {
        Booking::withoutEvents(fn()=>Booking::create(['user_id'=>$customer->id,'venue_id'=>$venue->id,'listing_id'=>$listing->id,
            'date'=>$day->toDateString(),'start_time'=>'12:00','end_time'=>'13:00','duration'=>1,'status'=>'confirmed',
            'subtotal'=>100,'total_price'=>100,'origin'=>'manual_admin']));
    }
    $request = Request::create('/', 'GET');
    $request->setUserResolver(fn () => $owner);
    $sweep = app(NotificationSweepService::class);
    $due = fn () => array_column($sweep->due($request)->getData(true)['data']['bookings'], 'event_key');
    expect($due())->toBe(['booking_reminder']);
    $stale = Request::create('/', 'POST', ['event_key'=>'review_request','subject_type'=>'booking',
        'subject_id'=>'123','cycle_key'=>today()->subDay()->toDateString()]);
    expect($sweep->markSent($stale)->getData(true)['data']['suppressed'])->toBeTrue();
    expect(NotificationLog::where('event_key','review_request')->count())->toBe(0);
    config(['customer_reviews.enabled'=>true]);
    expect($due())->toContain('review_request');
});

it('rejects paused and untyped automated delivery before either transport', function () {
    foreach ([NotificationEmailController::class, WhatsappController::class] as $controller) {
        foreach (['review_request', null] as $key) {
            $request = Request::create('/', 'POST', ['event_key'=>$key,'subject'=>'Test','body'=>'Test',
                'to'=>'qa@example.invalid','text'=>'Test']);
            try {
                app($controller)->send($request);
                $this->fail('Unexpected transport call');
            } catch (ValidationException $e) {
                expect(array_keys($e->errors()))->toBe(['event_key']);
            }
        }
    }
    expect(NotificationTemplateService::deliveryEvents())->toContain('booking_confirmation','booking_reminder','booking_cancelled','booking_changed','payment_receipt','hosted_event');
});
