<?php

namespace App\Console\Commands;

use App\Models\{Booking, User};
use App\Services\{CustomerCreditPoolReport, PayoutReconciliation};
use App\Support\{HistoricalReceiptEvidence, Money, RecordedBookingFee};
use Illuminate\Console\Command;
use Illuminate\Database\{Connection, SQLiteConnection};
use Illuminate\Support\Facades\{DB, Http, Schema};
use PDO;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class RehearseServiceRulesPreview extends Command
{
    protected $signature = 'preview:rehearse-service-rules';
    protected $description = 'Replay policy migrations on an isolated in-memory copy of preview history';

    private const MIGRATIONS = [
        'platform_policies' => '2026_12_20_200000_create_platform_policies',
        'policy_agreements' => '2026_12_20_210000_create_policy_agreements',
        'service_rule_overrides' => '2026_12_20_220000_create_service_rule_overrides',
    ];

    // Preserve recorded amounts exactly, including JSON and decimal strings. Do not copy files or customer profiles.
    private const HISTORY = [
        'bookings' => 'total_price currency status payment_method payment_status commission_effective_pct commission_fee_minor commission_currency payment_breakdown financial_context creation_context',
        'membership_collections' => 'amount_minor currency status terms',
        'provider_member_payments' => 'charge_id member_id amount method platform_fee_minor collection_reference',
        'hosted_games' => 'status price_per_person payment_mode payment_policy game_date start_time',
        'game_join_requests' => 'game_id payment_id payment_status payment_snapshot refund_state',
        'payments' => 'source_type type status amount currency financial_context payment_refund_id',
        'payment_allocations' => 'payment_id bucket amount_minor currency fee_rate basis',
        'payment_refunds' => 'amount_minor currency status credit_context',
        'customer_booking_credits' => 'payment_id amount_minor native_amount_minor revoked_at',
        'customer_booking_credit_uses' => 'payment_id credit_id state amount_minor',
        'customer_credit_bank_refunds' => 'credit_id status amount_minor backing_minor',
        'bookboll_treasury_entries' => 'account_id payment_id type amount_minor',
        'business_wallet_entries' => 'wallet_id type amount_minor',
        'provider_wise_transfers' => 'status debit_minor',
        'bookboll_treasury_transfers' => 'status debit_minor',
        'customer_documents' => 'kind source_id generation reference snapshot',
    ];

    public function handle(): int
    {
        if (!config('preview.enabled') || !config('preview.workspace')
            || DB::getDefaultConnection() !== 'mysql' || DB::getDatabaseName() !== 'bookboll_preview'
            || DB::transactionLevel() || !DB::table('preview_import_marker')->exists()) {
            $this->error('Only the isolated preview workspace is eligible.');
            return self::FAILURE;
        }

        Http::preventStrayRequests();
        DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        DB::beginTransaction();
        try {
            $report = $this->replay(DB::connection());
            $report['reconciliation'] = $this->reconcile();
        } finally {
            DB::rollBack();
        }
        foreach ($report as $name => $values) {
            $this->line('Service rules rehearsal '.$name.' '.json_encode($values, JSON_THROW_ON_ERROR));
        }
        return self::SUCCESS;
    }

    /** The only DDL target is a new, private SQLite connection, never the source. */
    public function replay(Connection $source): array
    {
        $copy = new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:');
        $copy->statement('PRAGMA foreign_keys = ON');
        $copy->statement('PRAGMA temp_store = MEMORY');
        $archive = [];
        foreach (self::MIGRATIONS as $table => $file) {
            $archive[$table] = $source->table($table)->orderBy('id')->get()->map(fn ($row) => (array)$row)->all();
        }
        $history = [];
        $gaps = ['online_bookings'=>0, 'missing_window'=>0, 'missing_zone'=>0, 'fee_review'=>0, 'open_missing_cutoff'=>0,
            'paid_memberships'=>0, 'missing_membership_rate'=>0, 'missing_membership_zone'=>0,
            'event_payments'=>0, 'missing_event_times'=>0, 'missing_event_fee'=>0,
            'verified_internal_rates'=>0, 'verified_retained_amounts'=>0, 'preview_windows'=>0, 'verified_price_changes'=>0];
        foreach (self::HISTORY as $table => $fields) {
            $history[$table] = $this->copyHistory($source, $copy, $table, explode(' ', $fields), $gaps);
        }

        $this->verifyRecoveredFees($source, $gaps);
        $gaps['verified_preview_deadlines'] = 0;
        if ($gaps['preview_windows']) {
            $fallbacks = $source->table('bookings')->where('payment_method','online_payment')->where('payment_status','fully_paid')
                ->where('creation_context->refundable_window->source', 'preview_recovery_2026_12_20')
                ->select('id','date','start_time','payment_method','creation_context','financial_context')->lazyById();
            foreach ($fallbacks as $fallback) {
                $booking = (new Booking)->setRawAttributes((array)$fallback, true);
                $timing = \App\Services\CustomerBookingCancellation::timing($booking);
                if (($timing['preview_fallback'] ?? false) && $timing['hours'] === 48 && $timing['timezone'] === 'Asia/Qatar'
                    && $timing['cutoff'] && str_contains((string)\App\Support\CustomerServiceTerms::booking($booking), '48-hour rule added later')) {
                    ++$gaps['verified_preview_deadlines'];
                }
            }
        }
        $expected = array_map(fn ($rows) => $this->digest($rows), $archive);
        $original = Schema::getFacadeRoot();
        try {
            Schema::swap($copy->getSchemaBuilder());
            foreach (['install', 'rollback', 'restore'] as $step) {
                $rollback = $step === 'rollback';
                foreach ($rollback ? array_reverse(self::MIGRATIONS) : self::MIGRATIONS as $table => $file) {
                    if (Schema::getConnection() !== $copy) throw new RuntimeException('Unsafe migration target');
                    $migration = require database_path("migrations/$file.php");
                    if ($rollback) {
                        $migration->down();
                        if ($copy->getSchemaBuilder()->hasTable($table)) throw new RuntimeException("Rollback failed for $table");
                        continue;
                    }
                    $migration->up();
                    foreach (array_chunk($archive[$table], 40) as $chunk) $copy->table($table)->insert($chunk);
                    if ($this->digest($copy->table($table)->orderBy('id')->cursor()) !== $expected[$table]) {
                        throw new RuntimeException("Policy history differs for $table");
                    }
                }
                foreach ($history as $table => $control) {
                    if ($this->digest($copy->table($table)->orderBy('id')->cursor()) !== $control) {
                        throw new RuntimeException("Financial history differs for $table after $step");
                    }
                }
            }
        } finally {
            Schema::swap($original);
        }

        return [
            'matched_rows' => array_map(fn ($control) => $control['rows'], $history + $expected),
            'historical_evidence' => $gaps,
            'restore' => ['policies'=>hash('sha256', json_encode($expected, JSON_THROW_ON_ERROR)),
                'history'=>hash('sha256', json_encode($history, JSON_THROW_ON_ERROR))],
        ];
    }

    private function copyHistory(Connection $source, SQLiteConnection $copy, string $table, array $fields, array &$gaps): array
    {
        // All names are constants. Use text columns for the money and JSON so SQLite cannot round them.
        $copy->statement("CREATE TABLE $table (id INTEGER PRIMARY KEY, ".implode(' TEXT, ', $fields).' TEXT)');
        $columns = ['id', ...$fields];
        $insert = $copy->getPdo()->prepare("INSERT INTO $table VALUES (".implode(',', array_fill(0, count($columns), '?')).')');
        $rows = $source->table($table)->select($columns)->lazyById(500);
        return $this->digest($rows->map(function ($row) use ($insert, $table, &$gaps) {
            $insert->execute(array_values((array)$row));
            $this->inventory($table, $row, $gaps);
            return $row;
        }));
    }

    private function digest(iterable $rows): array
    {
        $hash = hash_init('sha256');
        $count = 0;
        foreach ($rows as $row) {
            $values = (array)$row;
            ksort($values);
            hash_update($hash, serialize(array_map(fn ($v) => $v === null ? null : (string)$v, $values)));
            ++$count;
        }
        return ['rows'=>$count, 'digest'=>hash_final($hash)];
    }

    private function inventory(string $table, object $row, array &$gaps): void
    {
        if ($table === 'bookings' && $row->payment_method === 'online_payment' && $row->payment_status === 'fully_paid') {
            ++$gaps['online_bookings'];
            $booking = (new Booking)->setRawAttributes((array)$row);
            $policy = $booking->creation_context['refundable_window'] ?? [];
            $terms = $booking->financial_context['service_terms'] ?? [];
            if (($policy['hours'] ?? $terms['values']['cancellation_hours'] ?? null) === null) ++$gaps['missing_window'];
            $missingZone = empty($policy['timezone'] ?? $terms['timezone'] ?? null);
            if ($missingZone) ++$gaps['missing_zone'];
            if (in_array($row->status, ['pending','confirmed'], true)
                && ($missingZone || !isset($policy['hours']) && !isset($terms['values']['cancellation_hours']))) {
                ++$gaps['open_missing_cutoff'];
            }
            if (($policy['source'] ?? null) === 'preview_recovery_2026_12_20') ++$gaps['preview_windows'];
            // A retained deposit is a fixed fee. Check its amount against the
            // receipt below instead of manufacturing a percentage for it.
            if (isset($booking->financial_context['historical_fee'])) return;
            try {
                RecordedBookingFee::rate($booking);
            } catch (HttpExceptionInterface $error) {
                if ($error->getStatusCode() !== 409) throw $error;
                ++$gaps['fee_review'];
            }
        }
        if ($table === 'membership_collections' && $row->status === 'paid') {
            ++$gaps['paid_memberships'];
            $terms = json_decode($row->terms ?? '[]', true, 512, JSON_THROW_ON_ERROR);
            if (!isset($terms['platform_fee']['rate'])) ++$gaps['missing_membership_rate'];
            if (empty($terms['sale_quote']['timezone'] ?? $terms['service_terms']['timezone'] ?? null)) ++$gaps['missing_membership_zone'];
        }
        if ($table === 'game_join_requests' && $row->payment_id && in_array($row->payment_status, ['paid', 'refunded', 'refund_pending'], true)) {
            ++$gaps['event_payments'];
            $quote = json_decode($row->payment_snapshot ?? '[]', true, 512, JSON_THROW_ON_ERROR);
            if (!isset($quote['service_terms']['starts_at'], $quote['service_terms']['timezone'])) ++$gaps['missing_event_times'];
            if (!isset($quote['platform_fee_minor'])) ++$gaps['missing_event_fee'];
        }
    }

    private function verifyRecoveredFees(Connection $source, array &$gaps): void
    {
        $bookings = $source->table('bookings')->where('payment_method','online_payment')->where('payment_status','fully_paid')
            ->whereNotNull('financial_context->historical_fee')->get(['id','currency','total_price','financial_context','creation_context']);
        if ($bookings->isEmpty()) return;
        $payments = $source->table('payments')->whereIn('booking_id',$bookings->pluck('id'))
            ->get(['id','booking_id','payment_id','currency','method','source_type','status','type','amount','financial_context']);
        $parts = $source->table('payment_allocations')->whereIn('payment_id',$payments->pluck('id'))->get()->groupBy('payment_id');
        $byBooking = $payments->groupBy('booking_id');
        foreach ($bookings as $b) {
            $context = HistoricalReceiptEvidence::json($b->financial_context);
            $proof = HistoricalReceiptEvidence::booking($b,$byBooking->get($b->id,collect()),$parts);
            $saved = $context['historical_fee'];
            if (!$proof || !is_array($saved) || ($context['fee_rate'] ?? null) !== $proof['rate']) {
                ++$gaps['fee_review'];
                continue;
            }
            $total = Money::toMinor($b->total_price,$b->currency);
            if ($proof['collected_minor'] !== $total) {
                $row = $source->table('booking_histories')->where('booking_id',$b->id)->where('action','booking_updated')
                    ->where('id',$saved['price_change_id'] ?? 0)->first();
                if (!$row || !HistoricalReceiptEvidence::matchesEdit($row->description,$proof['collected_minor'],$total)) {
                    ++$gaps['fee_review'];
                    continue;
                }
                $proof['price_change_id'] = $row->id;
                ++$gaps['verified_price_changes'];
            }
            if ($saved !== $proof) ++$gaps['fee_review'];
            else ++$gaps[$proof['rate'] === null ? 'verified_retained_amounts' : 'verified_internal_rates'];
        }
    }

    public function reconcile(): array
    {
        $issues = [];
        $examples = [];
        $splits = \App\Support\StoredPaymentAllocationCheck::inspect(function (string $kind, int $payment) use (&$issues, &$examples) {
            // Only the internal payment key, never a customer or processor identifier.
            if (count($examples) < 10) $examples[$payment] = $kind;
            $issues[$kind] = ($issues[$kind] ?? 0) + 1;
        });
        $report = app(CustomerCreditPoolReport::class)->show([], new User);
        $pool = $report['pool'];
        $review = app(PayoutReconciliation::class)->review(null, 0, ['customer_credit_pool'=>$pool]);
        $checks = [
            'invalid_receipts'=>$splits['invalid_receipts'],
            'wallet_difference'=>$report['difference_minor'],
            'activity_difference'=>$report['activity_difference_minor'],
            'bucket_difference'=>$pool['protected_minor'] - $pool['cleared_minor'] - $pool['pending_minor']
                - $pool['reserved_minor'] - $pool['card_pending_minor'] - $pool['return_pending_minor'],
            'reserve_difference'=>$review['total_minor'] - $pool['protected_minor'] - $review['pending_refund_minor']
                - $review['provider_held_minor'] - $review['company_held_minor'],
            'unverified'=>$review['unverified_refunds'],
            'unmatched_returns'=>$review['unmatched_returns'],
        ];
        return $checks + [
            'review_required'=>(bool)array_filter($checks),
            'receipts_checked'=>$splits['checked_receipts'],
            'receipt_issues'=>$issues,
            'review_payments'=>$examples,
            'protected_aud_minor'=>$pool['protected_minor'],
            'pending_refunds_aud_minor'=>$review['pending_refund_minor'],
            'provider_transfers_aud_minor'=>$review['provider_held_minor'],
            'company_transfers_aud_minor'=>$review['company_held_minor'],
        ];
    }
}
