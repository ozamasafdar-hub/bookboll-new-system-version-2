<?php

/** New invoices use private links. Preserve historical booking URLs. */

use App\Models\Booking;
use App\Models\Invoice;
use App\Models\Listing;
use App\Models\User;
use App\Models\Venue;
use App\Models\Payment;
use App\Notifications\BookingConfirmedUserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/** A confirmed booking, with the payment status under test. */
function invoiceLinkBooking(User $user, ?string $paymentStatus): Booking
{
    $venue = Venue::create([
        'name' => 'Abu Hamor', 'status' => Venue::ACTIVE,
        'maps_url' => 'https://maps.google.com/?q=0,0',
        'operator_type' => 'bookboll', 'currency_override' => 'QAR',
        'min_advance_booking' => 0, 'max_bookings_per_slot' => 1,
    ]);

    $listing = Listing::create([
        'name' => 'Indoor Padel Court', 'venue_id' => $venue->id, 'status' => 'active',
        'base_price' => 175, 'capacity' => 4, 'slot_duration' => 2,
        'payment_options' => ['cash_on_arrival' => '0'], 'max_bookings_per_slot' => 1,
    ]);

    $booking = Booking::create([
        'user_id' => $user->id, 'venue_id' => $venue->id, 'listing_id' => $listing->id,
        'booking_id' => 'BKN_2026_11_02154', 'date' => now()->addDays(3)->toDateString(),
        'start_time' => '19:00', 'end_time' => '21:00',
        'subtotal' => 175, 'total_price' => 175, 'status' => 'confirmed',
        'payment_status' => $paymentStatus,
    ]);

    return $booking->fresh()->load('user', 'venue', 'listing');
}

/** Every line of the rendered confirmation mail. */
function confirmationBody(Booking $booking, User $user): string
{
    $mail = (new BookingConfirmedUserNotification($booking))->toMail($user);

    return implode("\n", array_map(
        fn ($line) => (string) $line,
        array_merge($mail->introLines, $mail->outroLines)
    ));
}

function invoiceFor(Booking $booking, string $path): Invoice
{
    return $booking->user->invoices()->create([
        'user_id'        => $booking->user_id,
        'booking_id'     => $booking->id,
        'status'         => 'generated',
        'path'           => $path,
        'invoice_number' => preg_match('/(INV_\d{4}_\d{5})/', $path, $m) ? $m[1] : null,
    ]);
}

it('links the invoice on a fully paid booking', function () {
    $user    = User::factory()->create(['name' => 'Syazwan']);
    $booking = invoiceLinkBooking($user, BookingPaymentStatus::FULLY_PAID);
    $invoice = invoiceFor($booking, 'invoices/invoice_INV_2026_00008_1.pdf');

    expect(confirmationBody($booking->fresh(), $user))
        ->toContain($invoice->full_path)
        ->toContain('View or download your invoice');
});

it('issues a private immutable invoice and supports revocation, expiry and optional attachment',function(){
    Storage::fake('public');
    $user=User::factory()->create(['email'=>'customer@example.com']);
    $b=invoiceLinkBooking($user,BookingPaymentStatus::FULLY_PAID);
    $docs=app(\App\Services\CustomerDocuments::class);
    $invoice=$docs->issue($b);
    $doc=$invoice->document;
    $link=$doc->link();
    $b->update(['total_price'=>999]);
    $this->get($link)->assertOk()->assertSee('QAR 175.00')->assertDontSee('999.00')->assertHeader('Referrer-Policy','no-referrer');
    $pdf=$this->get($link.'/pdf')->assertOk()->assertHeader('Content-Type','application/pdf');
    expect(strlen($pdf->getContent()))->toBeLessThan(200000);
    expect(Storage::disk('public')->allFiles())->toBeEmpty();
    $this->actingAs(User::factory()->create())->getJson('/api/customer/documents')->assertOk()->assertJsonCount(0,'data.items');
    $this->postJson('/api/customer/documents/'.$doc->id.'/revoke')->assertNotFound();
    $this->actingAs($user)->getJson('/api/customer/documents')->assertOk()->assertJsonPath('data.items.0.reference',$doc->reference);
    $this->postJson('/api/customer/documents/'.$doc->id.'/revoke')->assertOk();
    $this->get($link)->assertNotFound();
    $this->get($link.'/pdf')->assertNotFound();
    $fresh=$doc->refresh()->link();
    config(['mail.default'=>'array']);
    $delivery=app(\App\Services\DocumentDelivery::class);
    expect($delivery->send($doc))->toBeTrue()->and($delivery->send($doc,true))->toBeTrue();
    $mail=app('mail.manager')->mailer('array')->getSymfonyTransport()->messages();
    expect($mail->first()->getOriginalMessage()->getAttachments())->toBeEmpty()
        ->and($mail->last()->getOriginalMessage()->getAttachments()[0]->getBody())->toStartWith('%PDF');
    $this->travel(31)->days();
    $this->get($fresh)->assertStatus(410);
    $this->get($doc->link())->assertOk();
    expect(Storage::disk('public')->allFiles())->toBeEmpty();
});

it('serves an older invoice only to its booking owner and keeps the original bytes', function () {
    Storage::fake('public');
    $owner=User::factory()->create();
    $booking=invoiceLinkBooking($owner,BookingPaymentStatus::FULLY_PAID);
    $invoice=invoiceFor($booking,'invoices/invoice_INV_2026_00009_2.pdf');
    Storage::disk('public')->put($invoice->path,'%PDF-original');
    $path='/api/customer/documents/original/'.$invoice->id;
    $this->actingAs(User::factory()->create())->postJson($path)->assertNotFound();
    $this->actingAs($owner)->getJson('/api/customer/documents?archive=1')->assertOk()
        ->assertJsonPath('data.items.0.available',true);
    $url=$this->postJson($path)->assertOk()->json('data.url');
    $this->get($url.'/pdf')->assertOk()->assertContent('%PDF-original');
    Storage::disk('public')->assertExists($invoice->path);
});

it('links the LATEST invoice when the booking has been re-invoiced', function () {
    // regenerateBookingInvoice() marks the old row re_generated and writes a new
    // one, so the customer must be sent the newest, not the first.
    $user    = User::factory()->create();
    $booking = invoiceLinkBooking($user, BookingPaymentStatus::FULLY_PAID);

    $first = invoiceFor($booking, 'invoices/invoice_INV_2026_00008_1.pdf');
    $first->update(['status' => 're_generated']);
    $latest = invoiceFor($booking, 'invoices/invoice_INV_2026_00009_1.pdf');

    $body = confirmationBody($booking->fresh(), $user);

    expect($body)->toContain($latest->full_path)
        ->and($body)->not->toContain($first->full_path);
});

it('links the invoice on a deposit-paid booking too', function () {
    // Real money changed hands, so there is a real invoice worth reading.
    $user    = User::factory()->create();
    $booking = invoiceLinkBooking($user, BookingPaymentStatus::DEPOSIT_PAID);
    $invoice = invoiceFor($booking, 'invoices/invoice_INV_2026_00010_1.pdf');

    expect(confirmationBody($booking->fresh(), $user))->toContain($invoice->full_path);
});

it('says nothing about an invoice when none has been generated', function () {
    $user    = User::factory()->create();
    $booking = invoiceLinkBooking($user, BookingPaymentStatus::FULLY_PAID);

    expect(confirmationBody($booking, $user))->not->toContain('View or download your invoice');
});

it('keeps the private invoice link in confirmation mail if the listing becomes unavailable',function(){
    $owner=User::factory()->create();
    $booking=invoiceLinkBooking($owner,BookingPaymentStatus::FULLY_PAID);
    $invoice=app(\App\Services\CustomerDocuments::class)->issue($booking);
    $booking->setRelation('listing',null)->setRelation('venue',null);
    expect(confirmationBody($booking,$owner))->toContain('/api/documents/'.$invoice->document->id.'/');
});

it('withholds the link while the booking is still unpaid or cancelled', function () {
    foreach ([BookingPaymentStatus::PENDING, BookingPaymentStatus::CANCELLED] as $status) {
        $user    = User::factory()->create();
        $booking = invoiceLinkBooking($user, $status);
        invoiceFor($booking, 'invoices/invoice_INV_2026_00011_'.$booking->id.'.pdf');

        expect(confirmationBody($booking->fresh(), $user))
            ->not->toContain('View or download your invoice');
    }
});

it('keeps the single mail action pointing at the booking', function () {
    // The invoice had to be a line, not an action: MailMessage stores one
    // action, so a third ->action() call would have replaced this one.
    $user    = User::factory()->create();
    $booking = invoiceLinkBooking($user, BookingPaymentStatus::FULLY_PAID);
    invoiceFor($booking, 'invoices/invoice_INV_2026_00012_1.pdf');

    $mail = (new BookingConfirmedUserNotification($booking->fresh()))->toMail($user);

    expect($mail->actionText)->toBe('View Booking')
        ->and($mail->actionUrl)->toBe(rtrim(config('app.frontend_url'), '/').'/my-bookings');
});

it('sends a link without attaching even a legacy file', function () {
    Storage::fake('public');
    $user    = User::factory()->create();
    $booking = invoiceLinkBooking($user, BookingPaymentStatus::FULLY_PAID);
    $invoice = invoiceFor($booking, 'invoices/invoice_INV_2026_00020_1.pdf');
    Storage::disk('public')->put($invoice->path, '%PDF-1.4 test');

    $mail = (new BookingConfirmedUserNotification($booking->fresh()))->toMail($user);

    expect($mail->attachments)->toBeEmpty();
});

it('still links, but does not attach, when the PDF is missing from disk', function () {
    // A missing file must never turn a confirmation email into an exception.
    Storage::fake('public');
    $user    = User::factory()->create();
    $booking = invoiceLinkBooking($user, BookingPaymentStatus::FULLY_PAID);
    $invoice = invoiceFor($booking, 'invoices/invoice_INV_2026_00021_1.pdf');

    $mail = (new BookingConfirmedUserNotification($booking->fresh()))->toMail($user);

    expect($mail->attachments)->toBeEmpty()
        ->and(confirmationBody($booking->fresh(), $user))->toContain($invoice->full_path);
});

it('regenerates the invoice BEFORE sending the confirmation, so the emailed PDF shows the payment', function () {
    // The invoice stored at booking time shows the payment as pending. Every
    // caller used to regenerate only after autoConfirmBookingIfPaid() returned —
    // after the stale PDF had already gone out.
    Storage::fake('public');
    Notification::fake();

    $user    = User::factory()->create();
    $booking = invoiceLinkBooking($user, BookingPaymentStatus::FULLY_PAID);
    $booking->update(['status' => 'pending']);
    $stale = invoiceFor($booking, 'invoices/invoice_INV_2026_00001_'.$booking->id.'.pdf');

    Payment::create([
        'booking_id' => $booking->id, 'user_id' => $user->id, 'type' => PaymentType::FULL,
        'amount' => 175, 'status' => PaymentStatus::PAID, 'method' => PaymentMethod::CASH,
        'date' => now()->toDateString(), 'payment_id' => 'PAY_TEST_0001',
    ]);

    // Creating the paid row is what triggers the sync now (PaymentStatusChanged);
    // a manual second run must find nothing left to do.
    expect(autoConfirmBookingIfPaid($booking->fresh()))->toBeFalse();
    expect(Invoice::where('booking_id', $booking->id)->count())->toBe(2);
    expect($stale->fresh()->status)->toBe('re_generated');

    $latest = $booking->fresh()->latestInvoice;
    expect($latest->id)->not->toBe($stale->id);
    expect($latest->path)->toBeNull()->and($latest->document->snapshot['payments'])->toHaveCount(1);

    Notification::assertSentTo($user, BookingConfirmedUserNotification::class, function ($n) use ($latest) {
        return $n->booking->latestInvoice->id === $latest->id;
    });
});

it('reports false when it does not confirm, so callers regenerate themselves', function () {
    Notification::fake();
    $user    = User::factory()->create();
    $booking = invoiceLinkBooking($user, BookingPaymentStatus::FULLY_PAID); // already confirmed

    expect(autoConfirmBookingIfPaid($booking))->toBeFalse();
    Notification::assertNothingSent();
});

it('keeps the joiner receipt private and excludes host revenue, notes and booking split rows',function(){
    $joiner=User::factory()->create();
    $host=User::factory()->create();
    $payment=Payment::create(['user_id'=>$joiner->id,'source_type'=>'event_join','type'=>'deposit',
        'method'=>'online','amount'=>20,'currency'=>'CAD','status'=>'paid','date'=>today(),'payment_id'=>'QA-EVENT-RECEIPT',
        'notes'=>'Internal note','financial_context'=>['event_title'=>'Late doubles','host_credit_minor'=>1500,'arrival_due_minor'=>3000]]);
    $doc=\App\Models\CustomerDocument::where('kind','payment')->where('source_id',$payment->id)->sole();
    $this->get($doc->link())->assertOk()->assertSee('Event receipt')->assertSee('Late doubles')->assertSee('CAD 20.00')
        ->assertSee('CAD 30.00')->assertDontSee('CAD 15.00')->assertDontSee('Internal note');
    $this->actingAs($host)->getJson('/api/customer/documents')->assertJsonCount(0,'data.items');
    $this->actingAs($joiner)->getJson('/api/customer/documents')->assertJsonPath('data.items.0.id',$doc->id);
    $payment->type=PaymentType::BOOKING_COMMISSION;
    expect(app(\App\Services\CustomerDocuments::class)->eligible($payment))->toBeFalse();
});

it('delivers a lightweight message with linked invoice and payment facts', function () {
    // Through the real mail pipeline (array transport), not just the
    // MailMessage object — what the customer's mail client actually receives.
    Storage::fake('public');
    $user    = User::factory()->create(['name' => 'Syazwan']);
    $booking = invoiceLinkBooking($user, BookingPaymentStatus::FULLY_PAID);
    // Payments written quietly: this test is about what the mail contains,
    // not about the sync a paid row triggers (BookingPaymentSyncTest covers that).
    foreach ([
        [PaymentType::FULL, 175, 'PAY_TEST_0030'],
        // A split-ledger row must never be counted as the customer's money.
        [PaymentType::BOOKING_EARNING, 150, 'PAY_TEST_0031'],
    ] as [$type, $amount, $ref]) {
        (new Payment([
            'booking_id' => $booking->id, 'user_id' => $user->id, 'type' => $type,
            'amount' => $amount, 'status' => PaymentStatus::PAID, 'method' => PaymentMethod::CREDIT_CARD,
            'date' => now()->toDateString(), 'paid_at' => now(), 'payment_id' => $ref,
        ]))->saveQuietly();
    }
    $invoice = invoiceFor($booking, 'invoices/invoice_INV_2026_00030_1.pdf');
    Storage::disk('public')->put($invoice->path, '%PDF-1.4 test');

    config(['preview.enabled'=>false,'preview.workspace'=>false,'mail.default'=>'array']);
    $user->notify(new BookingConfirmedUserNotification($booking->fresh()));
    expect(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages())->toHaveCount(0);
    $state = app(\App\Services\NotificationTransport::class)->send((object)['event'=>'booking_confirmation','audience'=>'client','channel'=>'email'], ['b'=>$booking->fresh(),'recipient'=>$user]);
    expect($state)->toBe('accepted');

    $messages = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages();
    expect($messages)->toHaveCount(1);
    $email = $messages->first()->getOriginalMessage();

    $attachments = $email->getAttachments();
    expect($attachments)->toBeEmpty();

    $html = $email->getHtmlBody();
    expect($html)->toContain('Amount paid: QAR 175.00')
        ->not->toContain('325.00')
        ->toContain('Method: Credit Card')
        ->toContain('Invoice number: INV_2026_00030')
        ->toContain('View or download your invoice');
});

it('separates exclusive tax from rewards on existing invoice links without rewriting the issued invoice', function () {
    $booking = invoiceLinkBooking(User::factory()->create(), 'fully_paid');
    $line = \App\Support\CheckoutTax::line(8000, ['pricing'=>'exclusive','components'=>[['name'=>'Tax','rate_bps'=>500]]]);
    $booking->forceFill(['currency'=>'QAR','payment_breakdown'=>['tax'=>$line+['lines'=>[$line+['discount_minor'=>2000]]]]])->save();
    $invoice = invoiceFor($booking, 'invoices/test.pdf');
    $doc = new \App\Models\CustomerDocument(['kind'=>'invoice','source_id'=>$invoice->id,
        'snapshot'=>['total'=>'QAR 84.00','items'=>[['Court','QAR 100.00'],['Provider rewards','QAR -16.00']]]]);
    $data = app(\App\Services\CustomerDocuments::class)->display($doc);
    expect($data['tax']['tax_minor'])->toBe(400)
        ->and($data['items'][1])->toBe(['Provider rewards','QAR -20.00'])
        ->and($data['items'][2])->toBe(['Tax added','QAR 4.00'])
        ->and($doc->snapshot['items'][1][1])->toBe('QAR -16.00');
});
