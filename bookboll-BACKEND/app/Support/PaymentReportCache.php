<?php
namespace App\Support;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Cache derived reporting data, never receipts. Writes invalidate after commit. */
final class PaymentReportCache
{
    private const TABLES = ['payments','payment_allocations','bookings','venues','listings','users',
        'businesses','business_memberships','class_subscriptions','class_programs','model_has_roles','model_has_permissions','role_has_permissions','roles','permissions','user_venue','payment_refunds','payment_review_decisions','payment_bulk_actions','payment_bulk_action_items','stripe_reversal_movements','business_wallet_entries',
        'provider_members','provider_member_payments','business_wallet_debts','financial_contracts','financial_contract_assignments',
        'venue_business_transfers','venue_financial_handovers','financial_handover_lots'];

    private static function prefix(): string
    {
        return 'payment-report-v41:'.hash('sha256', DB::connection()->getDatabaseName());
    }

    public static function version(): string
    {
        return (string) Cache::rememberForever(self::prefix().':version', fn () => (string) Str::uuid());
    }

    public static function remember(string $scope, string $part, callable $build, bool $refresh = false): array
    {
        // A transaction must see its own writes and must not publish uncommitted data.
        if (DB::transactionLevel() > 0) return $build();
        // Bound lock keys even for nested response filters. A MySQL cache has
        // 255-character keys and a text value column. Keep large compressed
        // report pages local, with a shared version and rebuild lock.
        $key = 'payment-report:'.hash('sha256', json_encode([self::prefix(), self::version(), $scope, $part], JSON_THROW_ON_ERROR));
        $values = Cache::store(config('cache.stores.'.config('cache.default').'.driver') === 'database' ? 'file' : null);
        if ($refresh) $values->forget($key);
        if (($cached = $values->get($key)) !== null) return $cached;
        // Prevent simultaneous filters from rebuilding the same history twice.
        return Cache::lock($key.':build', 120)->block(90, fn () => $values->remember($key, now()->addMinutes(15), $build));
    }

    public static function written(QueryExecuted $event): void
    {
        // Covers Eloquent, bulk query-builder updates and reconciliation SQL.
        if (!preg_match('/^\s*(?:insert(?:\s+ignore)?\s+into|replace\s+into|update|delete\s+from|truncate(?:\s+table)?)\s+[`"]?([a-z_]+)/i', $event->sql, $m)
            || !in_array(strtolower($m[1]), self::TABLES, true)) return;
        // Session bookkeeping does not change a report's customer or scope data.
        if (strtolower($m[1]) === 'users' && preg_match('/^\s*update/i', $event->sql)
            && !preg_match('/[`"]?(?:name|email|status|owner_user_id|assigned_country_ids|assigned_location_ids|assigned_listing_ids|assigned_program_ids|custom_permissions)[`"]?\s*=/i', $event->sql)) return;
        // A replay still records its last check for the fresh refund detail.
        // Only timestamp-only writes can bypass invalidation; changed refund
        // status, processor evidence, receipts or money must rebuild reports.
        if (strtolower($m[1]) === 'payment_refunds' && self::refundSyncTimestampsOnly($event->sql)) return;
        $invalidate = fn () => Cache::forever(self::prefix().':version', (string) Str::uuid());
        if ($event->connection->transactionLevel() > 0) $event->connection->afterCommit($invalidate);
        else $invalidate();
    }

    private static function refundSyncTimestampsOnly(string $sql): bool
    {
        if (!preg_match('/^\s*update\s+[`"]?payment_refunds[`"]?\s+set\s+(.+?)\s+where\b/is', $sql, $m)) return false;
        foreach (explode(',', $m[1]) as $assignment) {
            if (!preg_match('/^(?:[`"]?payment_refunds[`"]?\.)?[`"]?(?:synced_at|updated_at)[`"]?\s*=\s*\?$/i', trim($assignment))) return false;
        }
        return true;
    }
}
