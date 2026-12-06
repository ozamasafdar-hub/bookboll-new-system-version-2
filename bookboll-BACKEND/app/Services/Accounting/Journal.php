<?php

namespace App\Services\Accounting;

use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Append-only shadow journal. It deliberately has no Stripe/Wise/dispatcher dependency. */
final class Journal
{
    public const ACCOUNTS = [
        'A_CAPTURE', 'A_STRIPE_PENDING', 'A_STRIPE_AVAILABLE', 'A_STRIPE_TRANSIT', 'A_WISE', 'A_WISE_RESERVE',
        'A_OUTBOUND', 'A_COMPANY_BANK', 'A_COMPANY_TILL', 'D_PROVIDER', 'A_DISPUTE', 'A_FX_BRIDGE', 'A_PROCESSOR_UNALLOCATED',
        'S_COMPANY_DISBURSEMENT', 'L_CAPTURE_UNKNOWN', 'L_BANK_UNKNOWN', 'L_PROVIDER_PENDING',
        'L_PROVIDER_AVAILABLE', 'L_PROVIDER_RISK', 'L_PROVIDER_PAYOUT', 'L_PROVIDER_DISPUTE',
        'L_REFUND', 'L_COMPANY_DEFERRED', 'L_CUSTOMER_CREDIT', 'L_CUSTOMER_CREDIT_DISPUTE', 'D_CUSTOMER_CREDIT', 'L_TAX', 'L_LANDLORD', 'L_PROCESSOR', 'L_OTHER',
        'R_COMMISSION', 'R_SYSTEM', 'R_OWN', 'R_EVENT', 'R_PLAN', 'R_CANCELLATION', 'R_REVERSAL',
        'E_PROCESSING', 'E_DISPUTE', 'E_FX', 'E_TRANSFER', 'E_PROMOTION', 'E_LANDLORD', 'E_BAD_DEBT', 'R_FX',
        'EQ_CAPITAL', 'L_OWNER_LOAN', 'APPROVED_DISTRIBUTION',
    ];

    public static function canonical(array $value): string
    {
        $sort = function (array $v) use (&$sort): array {
            if (! array_is_list($v)) {
                ksort($v);
            }
            foreach ($v as &$item) {
                if (is_array($item)) {
                    $item = $sort($item);
                }
            }

            return $v;
        };

        return json_encode($sort($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    public function scope(string $environment, string $entity, string $processorAccount, string $namespace = 'shadow-v1'): int
    {
        foreach ([$environment, $entity, $processorAccount, $namespace] as $v) {
            self::required($v, 100);
        }
        if (strlen($environment) > 32 || ! str_starts_with($namespace, 'shadow-')) {
            throw new DomainException('Only explicitly isolated shadow journals are supported.');
        }
        $key = hash('sha256', self::canonical([$environment, $entity, $processorAccount, $namespace]));
        DB::table('accounting_scopes')->insertOrIgnore([
            'scope_key' => $key, 'environment' => $environment, 'entity' => $entity,
            'processor_account' => $processorAccount, 'namespace' => $namespace, 'created_at' => now(),
        ]);

        return (int) DB::table('accounting_scopes')->where('scope_key', $key)->value('id');
    }

    /** One scope lock serializes all owners/currencies in a shared treasury pool. */
    public function locked(int $scope, callable $operation): mixed
    {
        return DB::transaction(function () use ($scope, $operation) {
            if (! DB::table('accounting_scopes')->where('id', $scope)->lockForUpdate()->first()) {
                throw new DomainException('Unknown journal scope.');
            }

            return $operation();
        }, 3);
    }

    /** Same economic identity with changed facts is a conflict, never an update. */
    public function post(int $scope, array $event, array $lines): int
    {
        foreach (['movement_id' => 160, 'purpose' => 80, 'allocation_id' => 120, 'actor' => 160, 'reason' => 500] as $k => $max) {
            self::required($event[$k] ?? null, $max);
        }
        if (! isset($event['occurred_at']) || ! is_array($event['source'] ?? null)) {
            throw new DomainException('Source and occurrence time are required.');
        }
        $at = CarbonImmutable::parse($event['occurred_at'])->utc()->format('Y-m-d H:i:s');
        $policy = $event['policy_version'] ?? config('accounting.policy_version');
        self::required($policy, 80);
        $totals = [];
        $normalized = [];
        foreach ($lines as $line) {
            $line['lot'] ??= '';
            if (! is_string($line['lot']) || strlen($line['lot']) > 120) {
                throw new DomainException('Invalid ownership lot.');
            }
            if (! in_array($line['account'] ?? '', self::ACCOUNTS, true)) {
                throw new DomainException('Unknown journal account.');
            }
            if (! is_string($line['currency'] ?? null) || ! preg_match('/^[A-Z]{3}$/D', $line['currency'])) {
                throw new DomainException('Explicit native currency required.');
            }
            foreach (['owner', 'location'] as $k) {
                self::required($line[$k] ?? null, 100);
            }
            if (($line['account'] === 'D_PROVIDER' || str_starts_with($line['account'], 'L_PROVIDER_')) && ! preg_match('/^provider:[1-9][0-9]*$/D', $line['owner'])) {
                throw new DomainException('Provider account requires its saved business owner.');
            }
            if (in_array($line['account'], ['L_CUSTOMER_CREDIT','L_CUSTOMER_CREDIT_DISPUTE','D_CUSTOMER_CREDIT'], true)
                && ! preg_match('/^customer:[1-9][0-9]*$/D', $line['owner'])) {
                throw new DomainException('Booking credit requires its saved customer owner.');
            }
            if (! is_int($line['amount_minor'] ?? null) || $line['amount_minor'] <= 0) {
                throw new DomainException('Posting amounts must be positive integer minor units.');
            }
            if (! in_array($line['side'] ?? '', ['debit', 'credit'], true)) {
                throw new DomainException('Invalid posting side.');
            }
            $currency = $line['currency'];
            $side = $line['side'];
            $sum = ($totals[$currency][$side] ?? 0) + $line['amount_minor'];
            if (! is_int($sum)) {
                throw new DomainException('Journal total exceeds integer precision.');
            }
            $totals[$currency][$side] = $sum;
            $normalized[] = array_intersect_key($line, array_flip(['account', 'owner', 'currency', 'location', 'lot', 'side', 'amount_minor']));
        }
        if (count($normalized) < 2) {
            throw new DomainException('A journal event requires balanced lines.');
        }
        foreach ($totals as $total) {
            if (($total['debit'] ?? 0) !== ($total['credit'] ?? 0)) {
                throw new DomainException('Journal event must balance separately in every currency.');
            }
        }
        usort($normalized, fn ($a, $b) => strcmp(self::canonical($a), self::canonical($b)));
        $key = hash('sha256', self::canonical([$scope, $event['movement_id'], $event['purpose'], $event['allocation_id']]));
        $facts = ['lines' => $normalized, 'source' => $event['source'], 'occurred_at' => $at, 'policy' => $policy, 'reversal_of' => $event['reversal_of'] ?? null];
        $hash = hash('sha256', self::canonical($facts));

        return $this->locked($scope, function () use ($scope, $event, $normalized, $key, $hash, $at, $policy) {
            if ($existing = DB::table('accounting_events')->where('event_key', $key)->first()) {
                if (! hash_equals($existing->payload_hash, $hash)) {
                    throw new DomainException('Conflicting journal replay; original event preserved.');
                }

                return (int) $existing->id;
            }
            // Once external cash is reconciled, additional cash postings need a
            // reviewed correction, including late ownership discovery after suspense.
            $processorId = match ($event['purpose']) {
                'capture_and_processing', 'processor_unallocated' => $event['source']['movement']['id'] ?? null,
                'refund_settled' => $event['source']['evidence']['balance_transaction_id'] ?? null,
                'dispute_hold' => $event['source']['movement']['balance_transaction_id'] ?? null,
                'dispute_return', 'dispute_fee' => $event['source']['proof']['balance_transaction_id'] ?? null,
                default => null,
            };
            if ($processorId && Schema::hasTable('accounting_processor_movements')
                && DB::table('accounting_processor_movements')->where('scope_id', $scope)->where('external_id', $processorId)->exists()) {
                throw new DomainException('Processor cash already reconciled; reviewed reclassification required.');
            }
            if (isset($event['reversal_of'])) {
                $original = DB::table('accounting_events')->where('id', $event['reversal_of'])->where('scope_id', $scope)->first();
                if (! $original || $original->reversal_of) {
                    throw new DomainException('Invalid compensating-event link.');
                }
                $expected = DB::table('accounting_lines')->where('event_id', $original->id)->get()->map(fn ($l) => [
                    'account' => $l->account, 'owner' => $l->owner, 'currency' => $l->currency, 'location' => $l->location, 'lot' => $l->lot,
                    'side' => $l->side === 'debit' ? 'credit' : 'debit', 'amount_minor' => (int) $l->amount_minor,
                ])->all();
                usort($expected, fn ($a, $b) => strcmp(self::canonical($a), self::canonical($b)));
                if (self::canonical($expected) !== self::canonical($normalized)) {
                    throw new DomainException('A full reversal must exactly compensate its original event.');
                }
            }
            $id = DB::table('accounting_events')->insertGetId([
                'scope_id' => $scope, 'event_key' => $key, 'movement_id' => $event['movement_id'], 'purpose' => $event['purpose'],
                'allocation_id' => $event['allocation_id'], 'actor' => $event['actor'], 'reason' => $event['reason'],
                'policy_version' => $policy, 'occurred_at' => $at, 'recorded_at' => now(), 'payload_hash' => $hash,
                'source' => self::canonical($event['source']), 'reversal_of' => $event['reversal_of'] ?? null,
            ]);
            DB::table('accounting_lines')->insert(array_map(fn ($l) => ['event_id' => $id] + $l, $normalized));

            return (int) $id;
        });
    }

    /** Append each observed external version; do not overwrite previous evidence. */
    public function evidence(int $scope, string $source, array $payload): int
    {
        self::required($source, 160);
        $json = self::canonical($payload);
        $hash = hash('sha256', $json);

        return $this->locked($scope, function () use ($scope, $source, $json, $hash) {
            $query = DB::table('accounting_evidence')->where('scope_id', $scope)->where('source_id', $source)->where('payload_hash', $hash);
            if ($id = $query->value('id')) {
                return (int) $id;
            }

            return DB::table('accounting_evidence')->insertGetId(['scope_id' => $scope, 'source_id' => $source, 'payload_hash' => $hash, 'payload' => $json, 'observed_at' => now()]);
        });
    }

    public function balances(int $scope): array
    {
        return DB::table('accounting_lines as l')->join('accounting_events as e', 'e.id', '=', 'l.event_id')
            ->where('e.scope_id', $scope)->groupBy('l.account', 'l.owner', 'l.currency', 'l.location')
            ->select('l.account', 'l.owner', 'l.currency', 'l.location')
            ->selectRaw("SUM(CASE WHEN l.side = 'debit' THEN l.amount_minor ELSE -l.amount_minor END) AS balance_minor")
            ->orderBy('l.currency')->orderBy('l.owner')->orderBy('l.account')->get()
            ->map(fn ($r) => array_merge((array) $r, ['balance_minor' => (int) $r->balance_minor]))->all();
    }

    /** Signed balance: debit positive, credit negative. Read under locked() before spending. */
    public function balance(int $scope, string $account, string $owner, string $currency, ?string $lot = null): int
    {
        $q = DB::table('accounting_lines as l')->join('accounting_events as e', 'e.id', '=', 'l.event_id')
            ->where('e.scope_id', $scope)->where('l.account', $account)->where('l.owner', $owner)->where('l.currency', $currency);
        if ($lot !== null) {
            $q->where('l.lot', $lot);
        }

        return (int) $q->selectRaw("COALESCE(SUM(CASE WHEN l.side='debit' THEN l.amount_minor ELSE -l.amount_minor END),0) AS amount")->value('amount');
    }

    private static function required(mixed $value, int $max): void
    {
        if (! is_string($value) || trim($value) === '' || strlen($value) > $max) {
            throw new DomainException('Missing or invalid journal identity/audit field.');
        }
    }
}
