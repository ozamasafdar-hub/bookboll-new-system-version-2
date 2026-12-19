<?php

namespace App\Services;

use App\Models\{Booking, Business, CustomerDocument, Payment, PaymentRefund, ProviderMemberPayment, User};
use App\Support\{AccessScope, Capabilities, ProviderNotifications};
use Carbon\CarbonImmutable;

final class NotificationAudience
{
    public function __construct(private NotificationTemplateService $templates) {}

    public function business(Booking $booking): ?Business
    {
        $venue = $booking->venue;
        if (!$venue || ($booking->financial_context['operator'] ?? null) === 'bookboll') return null;
        $business = $venue->business_id ? Business::find($venue->business_id)
            : ($venue->owner_user_id ? Business::forOwnerId($venue->owner_user_id) : null);
        if (!$business || $business->status !== Business::STATUS_ACTIVE) return null;
        if (isset($booking->financial_context['business_id']) &&
            (int)$booking->financial_context['business_id'] !== (int)$business->id) return null;
        return $business;
    }

    public function start(Booking $booking): ?CarbonImmutable
    {
        $zone = $booking->venue?->timezone_override ?: config('app.timezone');
        $date = \App\Support\BookingDate::iso($booking->date);
        if (!$date || !preg_match('/(\d{2}:\d{2})(?::\d{2})?$/', (string)$booking->start_time, $match)) return null;
        $local = $date.' '.$match[1];
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d H:i', $local, $zone);
            return $date && $date->format('Y-m-d H:i') === $local ? $date : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function settings(?Business $business): array
    {
        return array_replace_recursive($this->templates->readPlatformTemplates() ?? [], $business?->notification_templates ?? []);
    }

    public function leadSeconds(array $settings): int
    {
        $hours = (float)($settings['remind_before_days'] ?? 1) * 24;
        return in_array($hours, [3,12,24,48,72]) ? (int)$hours * 3600 : 86400;
    }

    public function enabled(array $settings, string $event, string $audience, string $channel): bool
    {
        if ($channel === 'email' && $audience === 'client' && $event !== 'booking_reminder') return true;
        $default = $channel === 'email' && ($audience === 'client' || !in_array($event, ['booking_changed','booking_reminder'], true));
        return ($settings['events'][$event][$audience][$channel]['on'] ?? $default) === true;
    }

    public function allowed(User $user, Booking $b, ?Business $business, string $audience, string $event): bool
    {
        if ($user->status !== User::ACTIVE) return false;
        if ($audience === 'client') return (int)$b->user_id === (int)$user->id;
        if (!$business || (int)$business->owner_id !== (int)$user->id || AccessScope::isPlatform($user)
            || AccessScope::businessId($user) !== (int)$business->id || !AccessScope::canAccessBooking($user, $b)) return false;
        if ($b->program_id && ($pins = AccessScope::pinnedProgramIds($user)) && !in_array((int)$b->program_id,$pins,true)) return false;
        if ($user->businessMemberships()->exists() && !$user->activeBusinessMembership()->where('business_id',$business->id)->exists()) return false;
        $capability = $event === 'payment_receipt' ? Capabilities::VIEW_PAYMENTS : Capabilities::VIEW_BOOKINGS;
        return $user->hasCapability($capability) && ProviderNotifications::allows($user, match ($event) {
            'booking_confirmation' => 'booking_new',
            'booking_cancelled' => 'booking_cancelled',
            'payment_receipt' => 'payment_received',
            default => null,
        });
    }

    public function documentCurrent(CustomerDocument $doc, object $row): bool
    {
        if ($doc->emailed_at || (int)$doc->customer_id !== (int)$row->recipient_id ||
            (string)$doc->generation !== $row->revision || app(CustomerDocuments::class)->status($doc)) return false;
        $to = app(DocumentDelivery::class)->recipient($doc);
        if (!$to) return false;
        if ($doc->customer_id) {
            $user = User::find($doc->customer_id);
            if (!$user || $user->status !== User::ACTIVE || strcasecmp($user->email ?? '', $to)) return false;
        }
        if ($doc->kind === 'member') {
            $payment = ProviderMemberPayment::find($doc->source_id);
            $member = $payment ? \App\Models\ProviderMember::find($payment->member_id) : null;
            return $member && !strcasecmp($member->email ?? '', $to);
        }
        $refund = $doc->kind === 'refund' ? PaymentRefund::find($doc->source_id) : null;
        if ($doc->kind === 'refund' && $refund?->status !== 'succeeded') return false;
        $payment = Payment::find($refund?->source_payment_id ?? $doc->source_id);
        if (!$payment) return false;
        $ctx = $payment->financial_context ?? [];
        $owner = ($payment->source_type === 'membership' || $payment->subscription_id) && array_key_exists('customer_id',$ctx)
            ? $ctx['customer_id'] : ($payment->booking?->user_id ?? $payment->user_id);
        return (int)$owner === (int)$doc->customer_id && ($owner || !strcasecmp($ctx['member_email'] ?? '', $to));
    }
}
