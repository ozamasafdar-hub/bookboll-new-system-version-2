<?php

namespace App\Observers;

use App\Models\Booking;
use App\Services\NotificationTeam;
use BookingStatus;
use App\Services\NotificationOutbox;
use Illuminate\Support\Str;

/** Every booking, however it was created, raises a bell notification for the venue owner. */
class BookingObserver
{
    public function created(Booking $booking): void
    {
        if ($booking->status === BookingStatus::CONFIRMED) {
            $this->confirmed($booking);
        }
        if ($booking->status === BookingStatus::PENDING && $booking->user_id && $booking->venue_id
            && $booking->record_purpose !== \App\Support\BookingPurpose::SESSION) {
            app(NotificationOutbox::class)->service('booking_requested','booking',$booking->id,'1',$booking->user_id,
                app(\App\Services\NotificationAudience::class)->business($booking)?->id,now()->addMinutes(2)->timestamp);
        }
        app(\App\Services\BusinessWalletLedger::class)->offline($booking);
        $booking->loadMissing(['listing:id,name', 'venue:id,name', 'user:id,name']);

        NotificationTeam::routeBell(
            $booking, $booking->status === BookingStatus::CANCELLED ? 'booking_cancelled' : 'booking_confirmation',
            'booking',
            'ok',
            'New booking — '.($booking->listing?->name ?: $booking->venue?->name ?: 'your venue'),
            $this->subtitle($booking),
            '/bookings?booking='.$booking->id
        );
    }

    public function updating(Booking $booking): void
    {
        if ($booking->isDirty(NotificationOutbox::BOOKING_FIELDS)) {
            $booking->notification_revision = (string) Str::uuid();
        }
    }

    private function confirmed(Booking $booking, bool $changed = false): void
    {
        $outbox = app(NotificationOutbox::class);
        $outbox->booking($booking, $changed ? 'booking_changed' : 'booking_confirmation');
        $outbox->booking($booking, 'booking_reminder');
    }

    /**
     * A cancellation is told to the owner too.
     *
     * Settings offered a "Booking cancellation" switch for an alert nothing
     * raised. This is the alert it governs.
     */
    public function updated(Booking $booking): void
    {
        if ($booking->status === BookingStatus::CONFIRMED) {
            if ($booking->wasChanged('status')) $this->confirmed($booking);
            elseif ($booking->wasChanged('notification_revision')) $this->confirmed($booking,true);
        }
        if (! $booking->wasChanged('status') || $booking->status !== BookingStatus::CANCELLED) {
            return;
        }

        app(NotificationOutbox::class)->booking($booking,'booking_cancelled');
        $booking->loadMissing(['listing:id,name', 'venue:id,name', 'user:id,name']);

        NotificationTeam::routeBell(
            $booking, $booking->status === BookingStatus::CANCELLED ? 'booking_cancelled' : 'booking_confirmation',
            'booking',
            'warn',
            'Booking cancelled — '.($booking->listing?->name ?: $booking->venue?->name ?: 'your venue'),
            $this->subtitle($booking),
            '/bookings?booking='.$booking->id
        );
    }

    protected function subtitle(Booking $booking): string
    {
        return implode(' · ', array_filter([$booking->user?->name, $booking->date, $booking->start_time]));
    }
}
