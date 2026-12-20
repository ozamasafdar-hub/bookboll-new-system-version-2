<?php

use App\Models\{Booking, GameJoinRequest, HostedGame, MembershipCollection, Payment, ProviderMember, Venue};
use App\Services\CustomerBookingCancellation;
use App\Support\CustomerServiceTerms as Terms;

it('uses elapsed hours through a daylight saving change and includes the deadline itself', function () {
    $this->travelTo(\Carbon\Carbon::parse('2027-03-13 15:00:00 UTC'));
    $timing = CustomerBookingCancellation::slotTiming('2027-03-14', '11:00', 24, 'America/Toronto');
    expect($timing['cutoff'])->toBe('2027-03-13T10:00:00-05:00')->and($timing['early'])->toBeTrue();
    $this->travel(1)->second();
    expect(CustomerBookingCancellation::slotTiming('2027-03-14', '11:00', 24, 'America/Toronto')['early'])->toBeFalse();
});

it('keeps a deposit distinct from a separate balance and never invents missing dates', function () {
    $b = new Booking;
    $b->setRawAttributes(['date'=>'2027-04-05','start_time'=>'08:30:00','payment_method'=>'deposit_remaining_on_arrival',
        'creation_context'=>json_encode(['refundable_window'=>['hours'=>24,'timezone'=>'Asia/Qatar']])], true);
    expect(Terms::booking($b))->toContain('4 Apr 2027, 08:30 (Asia/Qatar)', 'non-refundable', 'balance payments');
    $b->setRawAttributes(['creation_context'=>$b->getRawOriginal('creation_context')], true);
    expect(Terms::booking($b))->toBeNull();
});

it('never uses a new global window to decide an undocumented old sale', function () {
    $booking = new Booking;
    $booking->setRawAttributes(['date'=>'2027-01-10','start_time'=>'10:30','payment_method'=>'online_payment'], true);
    expect(CustomerBookingCancellation::timing($booking)['early'])->toBeNull()
        ->and(Terms::booking($booking))->toContain('verify your original refund terms');
    $booking->payment_method = 'deposit_remaining_on_arrival';
    expect(Terms::booking($booking))->toContain('non-refundable');
});

it('honours the paid event mode even if the public offer changes', function () {
    $game = (new HostedGame)->forceFill(['location_id'=>100,'game_date'=>'2027-04-05','start_time'=>'09:30',
        'payment_mode'=>'full_online','payment_model_version'=>2])->setRelation('eventVenue', (new Venue)->forceFill(['timezone_override'=>'Asia/Qatar']));
    $request = (new GameJoinRequest)->setRelation('game',$game)->setRelation('payment', (new Payment)->forceFill(['type'=>'deposit']));
    expect(Terms::event($game,Terms::eventMode($request)))->toContain('non-refundable')
        ->and(Terms::event($game,'full_online'))->toContain('3 Apr 2027, 09:30 (Asia/Qatar)');
});

it('distinguishes a paid term, a cancellable package and a trial from an immediate end', function () {
    $m = new ProviderMember;
    $order = (new MembershipCollection)->forceFill(['terms'=>['sale_quote'=>['cancel_mode'=>'period_end']]]);
    expect(Terms::membership($m,$order))->toContain('end of the paid period');
    $order->terms=['sale_quote'=>['payment_option'=>'monthly','package_cancel'=>'term_end']];
    expect(Terms::membership($m,$order))->toContain('instalments remain due');
    $order->terms=['sale_quote'=>['payment_option'=>'monthly','package_cancel'=>'period_end']];
    expect(Terms::membership($m,$order))->toContain('before the next instalment');
    $order->status='trial';
    expect(Terms::membership($m,$order))->toContain('before the trial ends');
});
