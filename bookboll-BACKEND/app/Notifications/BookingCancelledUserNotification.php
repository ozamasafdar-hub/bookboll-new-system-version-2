<?php
namespace App\Notifications;

use App\Models\Booking;
use App\Support\BookingDate;
use BookingStatus;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class BookingCancelledUserNotification extends Notification
{
    use Queueable;

    public function __construct(public Booking $booking, private bool $declined=false)
    {}

    public function via()
    {
        // External delivery is handled once per transition by NotificationOutbox.
        return ['database'];
    }

    public function toMail($notifiable)
    {
        $booking = $this->booking;

        $mail = (new MailMessage)
            ->subject($this->declined ? 'Booking request declined' : 'Booking cancelled')
            ->greeting('Hi ' . $booking->user->name . ',')
            ->line(($this->declined ? 'Your booking request for ' : 'Your booking for ') . ($booking->listing?->name ?: 'your booking') . ' at ' . ($booking->venue?->name ?: 'the venue') . ($this->declined ? ' was declined.' : ' was cancelled.'))
            ->line('Date: ' . BookingDate::labelOrUnknown($booking->date))
            ->line('Time: ' . BookingDate::rangeOrUnknown($booking->start_time, $booking->end_time))
            ->line('Cancel Reason: ' . ($booking->cancel_reason ?? 'N/A'));

        if ($booking->creation_context['customer_cancellation'] ?? false) {
            $saved = \Illuminate\Support\Facades\DB::table('customer_booking_cancellations')->where('booking_id', $booking->id)->value('decision');
            $decision = json_decode($saved ?? 'null', true);
            if ($decision && $decision['early'] === false) $mail->line('The refundable window had closed when you cancelled. No refund is due.');
            if ($decision && $decision['deposit_paid']) $mail->line('Your online deposit is non-refundable on customer cancellation.');
            if ($decision && $decision['refund_minor']) {
                $mail->line('Online refund requested: '.$decision['currency'].' '.$decision['refund_amount'].'. No gateway fee is deducted.');
                $mail->line(!empty($decision['credit_refund']['customer_choice'])
                    ? 'Choose where to receive the refund in My Wallet.' : 'Check My Wallet for refund updates.');
            }
            if (!empty($decision['booking_credit_refund_minor'])) {
                $mail->line('Bookboll credit to return to My Wallet · '.$decision['booking_credit_currency'].' '.$decision['booking_credit_refund_amount']);
            }
        }
        if ($booking->venue?->maps_url) {
            $mail->line('Venue Location: ' . $booking->venue->maps_url);
        }

        $mail->line('If this was not intended, please contact support or try booking again.')
            ->action('View Your Bookings', rtrim(config('app.frontend_url'), '/').'/my-bookings?booking='.$this->booking->id)
            ->line('We hope to serve you again soon.');

        return $mail;
    }

    public function toArray($notifiable)
    {
        return [
            'booking_id'     => $this->booking->id,
            'booking_number' => $this->booking->booking_id,
            'venue_name'     => $this->booking->venue?->name,
            'listing_name'   => $this->booking->listing?->name,
            'status'         => BookingStatus::CANCELLED,
            // The booking's own day, kept distinct from when it was cancelled.
            'date'           => BookingDate::iso($this->booking->date),
            'date_label'     => BookingDate::label($this->booking->date),
            'start_time'     => $this->booking->start_time,
            'end_time'       => $this->booking->end_time,
            'cancelled_by'   => auth()->id(),
            'cancelled_at'   => now(),
        ];
    }
}
