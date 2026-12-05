<?php
namespace App\Mail;
use Illuminate\Mail\Mailable;
class BookingClaimEmail extends Mailable {
    public function __construct(public string $claimUrl) {}
    public function build() {
        return $this->subject('Claim your Bookboll booking')->view('emails.booking-claim');
    }
}
