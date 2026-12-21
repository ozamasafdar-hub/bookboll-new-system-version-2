<?php
namespace App\Support;

use App\Models\{Booking, ClassProgram, ClassSubscription, Listing, Payment, PaymentAllocation, PaymentRefund, User, Venue};
use Illuminate\Support\Collection;

/**
 * Read-only batch facts for the report. The financial rules still consume the
 * complete original receipt and booking attributes, including every sibling.
 * Avoid hydrating and repeatedly casting thousands of Eloquent model graphs.
 */
final class PaymentReportBatch
{
    // Bound normalization memory while reducing database round trips across history.
    public const SIZE = 5000;

    public static function rows(Collection $batch, bool $hasAllocations, ?array &$settledFees = null): \Generator
    {
        $payments = $batch->keyBy('id')->all();
        $bookingIds = []; $subscriptionIds = []; $remaining = [];
        foreach ($payments as $p) {
            if ($p->booking_id) $bookingIds[$p->booking_id] = true;
            elseif ($p->subscription_id) $subscriptionIds[$p->subscription_id] = true;
            $key = $p->booking_id ? 'b'.$p->booking_id : ($p->subscription_id ? 's'.$p->subscription_id : 'p'.$p->id);
            $remaining[$key] = ($remaining[$key] ?? 0) + 1;
        }
        // The current batch is already authorized. Extra siblings are facts for
        // reconciliation only and never become independently visible rows.
        $siblings = $payments;
        if ($bookingIds || $subscriptionIds) {
            $extra = Payment::query()->whereNotIn('id', array_keys($payments))
                ->where(function ($q) use ($bookingIds, $subscriptionIds) {
                    if ($bookingIds) $q->whereIn('booking_id', array_keys($bookingIds));
                    if ($subscriptionIds) $q->orWhereIn('subscription_id', array_keys($subscriptionIds));
                })->toBase()->get();
            foreach ($extra as $p) $siblings[$p->id] = $p;
        }
        ksort($siblings, SORT_NUMERIC);
        $allocations = [];
        if ($hasAllocations) {
            foreach (PaymentAllocation::query()->whereIn('payment_id', array_keys($siblings))->toBase()->get() as $allocation) {
                $a = (array) $allocation;
                if ($a['amount_minor'] !== null) $a['amount_minor'] = (int) $a['amount_minor'];
                if ($a['fee_rate'] !== null) $a['fee_rate'] = (float) $a['fee_rate'];
                foreach (['created_at','updated_at'] as $date) if (isset($a[$date])) $a[$date] = self::timestamp($a[$date], true);
                $allocations[$allocation->payment_id][] = $a;
            }
        }
        $raw = []; $bookingPayments = []; $subscriptionPayments = [];
        foreach ($siblings as $id => $p) {
            foreach (['financial_context','processor_adjustment','dispute_costs','processing_cost'] as $field) {
                $p->$field = self::decode($p->$field ?? null);
            }
            $p->financial_context ??= [];
            $p->currency = $p->currency ?: '';
            $raw[$id] = (array)$p + ['owned_allocations'=>$allocations[$id] ?? []];
            if ($p->booking_id && isset($bookingIds[$p->booking_id])) $bookingPayments[$p->booking_id][] = $raw[$id];
            if ($p->subscription_id && isset($subscriptionIds[$p->subscription_id])) {
                // Preserve the existing legacy-subscription classifier input:
                // its sibling loader did not attach owned venue allocations.
                $subscriptionPayments[$p->subscription_id][] = array_replace($raw[$id], ['owned_allocations'=>[]]);
            }
        }
        // Include every classifier/review-hash input, without unrelated booking
        // notes, contact payloads and scheduling data for the entire history.
        $bookings = self::records(Booking::class, array_keys($bookingIds), [
            'id','venue_id','listing_id','user_id','booking_id','status','payment_status','payment_method','origin',
            'commission_channel','commission_effective_pct','commission_fee_type','commission_rate_source',
            'financial_context','creation_context','checkout_reference',
        ]);
        $subscriptions = self::records(ClassSubscription::class, self::ids($payments,'subscription_id'), ['id','program_id','customer_name','customer_email']);
        $programs = self::records(ClassProgram::class, self::ids($subscriptions,'program_id'), ['id','name','venue_id']);
        $venues = self::records(Venue::class, array_unique(array_merge(self::ids($bookings,'venue_id'),self::ids($programs,'venue_id'))), ['id','name','country_id','city_id']);
        $listings = self::records(Listing::class, self::ids($bookings,'listing_id'), ['id','name']);
        $users = self::records(User::class, array_unique(array_merge(self::ids($bookings,'user_id'),self::ids($payments,'user_id'))), ['id','name','email']);
        // Read the recorded fee payer. The requester alone does not determine
        // whether a refund reverses the original commission.
        $refundIds = self::ids($payments, 'payment_refund_id');
        $refunds = $refundIds ? PaymentRefund::whereKey($refundIds)
            ->get(['id','status','requested_for','receipt_url','policy_version','credit_context'])->keyBy('id')->all() : [];
        $creditReturns = [];
        $creditIds = array_keys(array_filter($payments, fn($p) => $p->method === 'account_credit'));
        if ($creditIds && \Illuminate\Support\Facades\Schema::hasTable('customer_booking_credit_uses')) {
            $creditReturns = \App\Models\CustomerBookingCreditUse::whereIn('payment_id', $creditIds)
                ->where('state','returned')->where('metadata->return_retains_platform_fee',true)->pluck('payment_id')->all();
        }
        $bookingFacts = [];
        foreach ($bookings as $b) {
            $b->financial_context = self::decode($b->financial_context) ?? [];
            $b->creation_context = self::decode($b->creation_context) ?? [];
            $bookingFacts[$b->id] = (array)$b;
            $b->venue = $venues[$b->venue_id] ?? null;
            $b->listing = $listings[$b->listing_id] ?? null;
            $b->user = $users[$b->user_id] ?? null;
        }
        foreach ($programs as $program) $program->venue = $venues[$program->venue_id] ?? null;
        foreach ($subscriptions as $sub) $sub->program = $programs[$sub->program_id] ?? null;
        $classified = [];
        foreach ($payments as $p) {
            $key = $p->booking_id ? 'b'.$p->booking_id : ($p->subscription_id ? 's'.$p->subscription_id : 'p'.$p->id);
            if (!isset($classified[$key])) {
                $group = $p->booking_id ? ($bookingPayments[$p->booking_id] ?? [$raw[$p->id]])
                    : ($p->subscription_id ? ($subscriptionPayments[$p->subscription_id] ?? [$raw[$p->id]]) : [$raw[$p->id]]);
                $booking = $bookingFacts[$p->booking_id] ?? ['financial_context'=>[], 'creation_context'=>[]];
                $classified[$key] = [];
                foreach (PaymentReportRules::rows($group, $booking) as $row) {
                    $classified[$key][(string)($row['source_payment_id'] ?? $row['id'])][] = $row;
                }
            }
            $p->creditFeeRetained = in_array($p->id, $creditReturns);
            $p->booking = $bookings[$p->booking_id] ?? null;
            $p->subscription = $subscriptions[$p->subscription_id] ?? null;
            $p->user = $users[$p->user_id] ?? null;
            $p->paymentRefund = $refunds[$p->payment_refund_id] ?? null;
            foreach ($classified[$key][(string)$p->id] ?? [] as $row) {
                if ($row['row_kind'] === 'receipt') continue;
                if ($settledFees !== null && in_array($row['category'], PaymentReportRules::FEE_CATEGORIES, true)) {
                    // Keep evidence out of public rows, including provider statements.
                    $amount = PlatformFeeRevenue::settledMinor($row, $p);
                    if ($amount !== null) $settledFees[$row['id']] = $amount;
                }
                yield self::describe($row, $p);
            }
            // Keep all sibling facts until their last visible payment is processed,
            // then release the expanded classification instead of retaining the batch.
            if (--$remaining[$key] === 0) unset($classified[$key]);
        }
    }

    private static function ids(array $records, string $field): array
    {
        $ids = [];
        foreach ($records as $record) if ($record->$field) $ids[$record->$field] = true;
        return array_keys($ids);
    }

    private static function records(string $model, array $ids, array $columns = ['*']): array
    {
        return $ids ? $model::query()->whereIn('id', $ids)->toBase()->get($columns)->keyBy('id')->all() : [];
    }

    private static function decode($value)
    {
        return is_string($value) ? json_decode($value, true) : $value;
    }

    /** Match Eloquent's local display date or UTC serialized timestamp exactly. */
    public static function timestamp(?string $value, bool $serialized = false): ?string
    {
        if ($value === null) return null;
        $date = new \DateTimeImmutable($value);
        return $serialized ? $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.u\\Z') : $date->format(DATE_ATOM);
    }

    public static function describe(array $row, \stdClass $payment, bool $details = false): array
    {
        $b = $payment->booking;
        $sub = $payment->subscription;
        $venue = $b?->venue ?? $sub?->program?->venue;
        $context = array_merge($b?->financial_context ?? [], $payment->financial_context ?? []);
        $source = match (true) {
            in_array($payment->source_type, ['membership', 'subscription'], true), (bool) $payment->subscription_id => 'subscription',
            $b?->origin === 'customer_game', in_array($payment->source_type, ['hosted_game','event_join'], true) => 'event',
            (bool) $payment->booking_id, !empty($context['wallet_booking_id']), $payment->source_type === 'booking' => 'venue',
            default => 'unknown',
        };
        $programId = $source === 'subscription' ? ($context['program_id'] ?? $sub?->program_id) : null;
        $customer = $b?->user ?? $payment->user;
        // Cache/public rows contain report fields only. Keeping every source
        // attribute, financial audit snapshot and both nested allocations on
        // every expanded row can exhaust memory when serializing full history.
        // The classifier and refund preflight still use complete source facts.
        $retainedPortion = !empty($row['retained_portion']);
        $reversalRow = !empty($row['processor_reversal']);
        $row = array_intersect_key($row, array_flip([
            'processing_cost','missing_gateway_cost','wallet_exchange',
            'id','payment_id','source_payment_id','amount','currency','method','status','type',
            'charge_id','payment_intent_id','operator','channel','business_id','category',
            'recipient_kind','recipient_label','fee_rate','fee_type','fee_source','row_kind','source_receipt_ids',
            'review_reason','review_decision_id','bulk_correction_id','snapshot_recorded','payment_date','allocation_id','receipt_amount','allocation_basis',
        ]));
        // A sale may also have a separate commission allocation.
        if (isset($context['tax']) && $row['recipient_kind'] === 'provider' && $row['row_kind'] === 'allocation'
            && ($tax = \App\Support\SaleTax::payment($payment, $context, $reversalRow))) $row['tax'] = $tax;
        if ($details) $row['notes'] = $payment->notes;
        $row['method'] = \App\Support\PaymentReportFilter::method($row['method'] ?? '');
        $row['collection_kind'] = \App\Support\PaymentReportFilter::collectionKind($row + [
            'collection_fee' => !empty($context['collection_fee']),
            'wallet_charge' => !empty($context['wallet_charge']), 'financial_context' => $context,
        ]);
        return BookbollFeeType::annotate(array_merge($row, [
            'created_at' => self::timestamp($payment->created_at),
            'collection_fee' => !empty($context['collection_fee']),
            'wallet_charge' => !empty($context['wallet_charge']),
            'fee_posting' => !empty($context['wallet_charge']) && $row['type'] === 'offline_fee'
                ? (!empty($context['conversion_pending']) ? 'awaiting_conversion' : 'posted') : null,
            'booking_id' => $payment->booking_id ? (string) $payment->booking_id : (isset($context['wallet_booking_id']) ? (string)$context['wallet_booking_id'] : null),
            'subscription_id' => $payment->subscription_id ? (string) $payment->subscription_id : null,
            'checkout_reference' => $b?->checkout_reference,
            'customer_id' => $payment->source_type === 'membership' ? ($context['customer_id'] ?? null) : $customer?->id,
            'booking_ref' => $b?->booking_id ?: ($context['booking_ref'] ?? ($payment->booking_id ? '#'.$payment->booking_id : '')),
            'created_by_name' => $b?->creation_context['actor_name'] ?? null,
            'created_by_kind' => $b?->creation_context['actor_kind'] ?? 'unknown',
            'creation_basis' => $b?->creation_context['basis'] ?? null,
            'customer_name' => $context['member_name'] ?? ($sub?->customer_name ?: ($customer?->name ?: '—')),
            'customer_email' => $payment->source_type === 'membership' ? ($context['member_email'] ?? '') : ($sub?->customer_email ?: ($customer?->email ?: '')),
            'venue_id' => $venue ? (string) $venue->id : (isset($context['venue_id']) ? (string)$context['venue_id'] : null),
            'listing_id' => $b?->listing_id ? (string) $b->listing_id : (isset($context['listing_id']) ? (string)$context['listing_id'] : null),
            'venue_name' => $venue?->name ?: ($context['venue_name'] ?? '—'), 'listing_name' => $b?->listing?->name ?: ($sub?->program?->name ?: ($context['listing_name'] ?? '')),
            'business_name' => $context['business_name'] ?? null,
            'country_id' => $context['country_id'] ?? $b?->venue?->country_id,
            'city_id' => $context['city_id'] ?? $b?->venue?->city_id,
            'sales_origin' => in_array($row['channel'], ['admin','dashboard'], true)
                ? ($context['dashboard_origin'] ?? $b?->creation_context['dashboard_origin'] ?? 'dashboard_unspecified') : $row['channel'],
            'allocation_type' => match ($row['category']) {
                'provider_online' => $source === 'subscription' ? 'membership_online_share' : ($source === 'event' ? 'event_online_share' : 'booking_online_share'),
                'provider_booking_fee' => !empty($context['wallet_charge']) ? $row['type'] : ($row['type'] === 'deposit' ? 'deposit_fee' : 'online_booking_fee'),
                default => $row['category'],
            },
            'source' => $source,
            'program_id' => $programId ? (string) $programId : null,
            'member_id' => $payment->source_type === 'membership' ? ($context['member_id'] ?? null) : null,
            'membership_name' => $source === 'subscription' ? ($context['membership_title'] ?? $sub?->program?->name ?? $context['listing_name'] ?? null) : null,
            'stripe_receipt_url' => StripeDocumentLink::sanitize($payment->stripe_receipt_url),
            'stripe_invoice_url' => StripeDocumentLink::sanitize($payment->stripe_invoice_url),
            'refund_status' => $retainedPortion || ($payment->creditFeeRetained ?? false) ? 'succeeded' : $payment->paymentRefund?->status,
            'retained_platform_fee' => $retainedPortion || ($payment->creditFeeRetained ?? false) || $payment->paymentRefund?->retainsBookbollFee()
                && (int)($payment->paymentRefund?->policy_version ?? 1) >= 4
                && $payment->paymentRefund?->status === 'succeeded',
            'refund_for' => $payment->paymentRefund?->requested_for ?: ($payment->paymentRefund || $row['status'] === 'refunded' ? 'unrecorded' : null),
            'stripe_refund_receipt_url' => StripeDocumentLink::sanitize($payment->paymentRefund?->receipt_url),
            'can_collect' => (!config('preview.enabled') || config('preview.workspace')) && $row['status'] === 'pending' && $row['category'] !== 'unclassified'
                && $payment->booking_id && $b?->status !== 'cancelled' && $payment->method !== 'online',
        ]));
    }
}
