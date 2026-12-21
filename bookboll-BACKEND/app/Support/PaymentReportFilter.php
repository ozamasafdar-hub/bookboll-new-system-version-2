<?php
namespace App\Support;

/** Shared filter predicate, applied after receipt reconciliation. */
final class PaymentReportFilter
{
    private const FIELDS = ['fee_kind'=>'fee_kind','status'=>'status','method'=>'method','category'=>'category','channel'=>'channel','sales_origin'=>'sales_origin','allocation_type'=>'allocation_type','fee_rate'=>'fee_rate','currency'=>'currency','source'=>'source','location_id'=>'venue_id','collection_kind'=>'collection_kind','refund_for'=>'refund_for','business_id'=>'business_id','booking_id'=>'booking_id'];

    /** The unfiltered register does not need to re-parse empty controls per row. */
    public static function matcher(array $filters): \Closure
    {
        foreach (array_merge(array_keys(self::FIELDS), ['listing_id','program_id']) as $field) {
            if (self::values($filters[$field] ?? null)) return static fn (array $row): bool => self::matches($row, $filters);
        }
        if (in_array($filters['scope'] ?? 'all', ['review','fee_split','bookboll','provider'], true)
            || !empty($filters['from_date']) || !empty($filters['to_date']) || trim((string)($filters['search'] ?? '')) !== '') {
            return static fn (array $row): bool => self::matches($row, $filters);
        }
        foreach (['amount_min','amount_max'] as $field) {
            if (isset($filters[$field]) && $filters[$field] !== '') return static fn (array $row): bool => self::matches($row, $filters);
        }
        return static fn (array $row): bool => true;
    }

    public static function method(string $method): string
    {
        return match ($method) {
            'credit_card', 'paid_card', 'paid_credit_card' => 'card',
            'wire', 'paid_wire', 'paid_wire_transfer' => 'wire_transfer',
            'paid_cash' => 'cash', 'paid_cheque' => 'cheque',
            default => $method,
        };
    }

    public static function collectionKind(array $row): string
    {
        $type = $row['type'] ?? '';
        $method = self::method($row['method'] ?? '');
        if (!empty($row['wallet_charge']) || $method === 'wallet') return 'wallet_adjustment';
        if ($method === 'online') {
            if ($type === 'deposit' || ($row['financial_context']['reconciliation_kind'] ?? '') === 'deposit_to_fee') return 'online_deposit';
            if (in_array($type, ['remaining','balance'], true)) return 'online_balance';
            if (in_array($type, ['full','booking','booking_commission','booking_earning','subscription_commission','subscription_earning'], true)) return 'online_full';
            return 'other';
        }
        if (in_array($type, ['remaining','balance'], true)) return 'arrival_balance';
        return in_array($method, ['cash','credit_card','card','cheque','wire_transfer'], true) ? 'direct' : 'other';
    }

    private static function values($raw): array
    {
        if ($raw === null || $raw === '' || $raw === []) return [];
        return is_array($raw) ? array_map('strval', $raw) : explode(',', (string) $raw);
    }

    public static function matches(array $row, array $filters): bool
    {
        foreach (self::FIELDS as $filter => $key) {
            $values = self::values($filters[$filter] ?? null);
            if (!$values) continue;
            // A service filter must return the same commissions as its analytics
            // row, even when following the link into the historical register.
            $actual = (string) ($key === 'fee_kind'
                ? BookbollFeeType::kind($row, groupByService: !in_array('retained_refund_fee', $values, true))
                : ($row[$key] ?? ''));
            if ($key === 'method') $actual = self::method($actual);
            // Ownership follows the payment's historical snapshot, not today's
            // venue owner or the fee recipient (external fees also go to Bookboll).
            if ($key === 'business_id' && ($row['operator'] ?? '') === 'bookboll') $actual = 'bookboll';
            if (!in_array($actual, $values, true)) return false;
        }
        $listings = self::values($filters['listing_id'] ?? null);
        $programs = self::values($filters['program_id'] ?? null);
        // Booking and membership listings are alternative sale targets, never required on the same row.
        if (($listings || $programs) && !in_array((string) ($row['listing_id'] ?? ''), $listings, true)
            && !in_array((string) ($row['program_id'] ?? ''), $programs, true)) return false;

        $scope = $filters['scope'] ?? 'all';
        if ($scope === 'review' && $row['category'] !== 'unclassified') return false;
        if ($scope === 'fee_split' && $row['category'] !== 'owned_unallocated') return false;
        if (in_array($scope, ['bookboll','provider'], true) && $row['recipient_kind'] !== $scope) return false;
        $date = $row['payment_date'];
        if (!empty($filters['from_date']) && $date < $filters['from_date']) return false;
        if (!empty($filters['to_date']) && $date > $filters['to_date']) return false;
        foreach (['amount_min','amount_max'] as $key) {
            if (!isset($filters[$key]) || $filters[$key] === '') continue;
            if ($key === 'amount_min' && (float) $row['amount'] < (float) $filters[$key]) return false;
            if ($key === 'amount_max' && (float) $row['amount'] > (float) $filters[$key]) return false;
        }
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            if (preg_match('/^member\\s*#?\\s*([1-9]\\d*)$/iD', $search, $member)) return (string) ($row['member_id'] ?? '') === $member[1];
            $haystack = implode(' ', array_map(fn ($key) => (string) ($row[$key] ?? ''), ['display_reference','source_payment_reference','payment_id','checkout_reference','checkout_payment_reference','booking_ref','booking_id','customer_name','customer_email','venue_name','listing_name','membership_name','member_id','charge_id','payment_intent_id','business_name','recipient_label','created_by_name']));
            if (isset($row['membership_receipts'])) $haystack .= ' '.$row['membership_receipts'];
            $position = function_exists('mb_stripos') ? mb_stripos($haystack, $search) : stripos($haystack, $search);
            if ($position === false) return false;
        }
        return true;
    }
}
