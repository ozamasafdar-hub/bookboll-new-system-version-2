<?php
namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Independent, read-only arithmetic check of persisted internal allocations. */
final class StoredPaymentAllocationCheck
{
    public static function inspect(): array
    {
        $checked = 0;
        $invalid = 0;
        $groups = DB::table('payment_allocations')->select('payment_id')
            ->selectRaw('SUM(amount_minor) AS allocated_minor, MIN(currency) AS min_currency, MAX(currency) AS max_currency, COUNT(*) AS allocation_count, COUNT(DISTINCT bucket) AS bucket_count')
            ->selectRaw("SUM(CASE WHEN bucket NOT IN ('platform','venue') OR amount_minor < 0 THEN 1 ELSE 0 END) AS invalid_rows")
            ->selectRaw("SUM(CASE WHEN bucket = 'platform' THEN amount_minor ELSE 0 END) AS platform_minor")
            ->groupBy('payment_id');
        DB::query()->fromSub($groups, 'a')->leftJoin('payments as p','p.id','=','a.payment_id')
            ->leftJoin('bookings as b','b.id','=','p.booking_id')
            ->select('a.*','p.id as receipt_id','p.amount','p.currency','p.source_type','p.method')
            ->selectRaw("EXISTS (
                SELECT 1 FROM membership_collections mc
                JOIN provider_member_payments r ON r.request_id = mc.reference AND r.member_id = mc.member_id AND r.charge_id = mc.charge_id
                WHERE mc.payment_id = p.id AND mc.stripe_charge = p.charge_id AND mc.currency = p.currency
                  AND mc.amount_minor = a.allocated_minor AND r.method = 'stripe' AND r.platform_fee_minor = a.platform_minor
            ) AS matches_member_collection")
            ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(b.creation_context, '$.channel')) AS creator_channel")
            ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(p.financial_context, '$.channel')) AS payment_channel")
            ->orderBy('a.payment_id')->chunk(1000, function ($rows) use (&$checked, &$invalid) {
                foreach ($rows as $row) {
                    $checked++;
                    $manual = $row->creator_channel === 'admin' || $row->payment_channel === 'admin';
                    $onlineMembership = $row->source_type === 'membership' && $row->method === 'online';
                    $feeValid = $onlineMembership ? (bool) $row->matches_member_collection : (!$manual || (int) $row->platform_minor === 0);
                    $valid = $row->receipt_id && $row->currency && $row->amount >= 0
                        && (int) $row->invalid_rows === 0 && (int) $row->allocation_count === (int) $row->bucket_count
                        && $row->min_currency === $row->currency && $row->max_currency === $row->currency
                        && (int) $row->allocated_minor === Money::toMinor($row->amount, $row->currency)
                        && $feeValid;
                    if (!$valid) $invalid++;
                }
            });
        return ['checked_receipts'=>$checked,'invalid_receipts'=>$invalid];
    }
}
