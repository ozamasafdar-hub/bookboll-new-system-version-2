<?php

namespace App\Services;

use App\Support\PaymentReleaseGate;
use App\Support\StoredPaymentAllocationCheck;
use DomainException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** CLI only. An operator-approved bounded batch is the atomic checkpoint. */
final class ProductionPaymentReconciliation
{
    private const LOG = 'payment_reconciliation_log';
    private const LOCK = 'bookboll:historical-reconciliation:v1';

    public function plan(array $source): array
    {
        $this->check(app()->runningInConsole(), 'Console required');
        return DB::transaction(function () use ($source) {
            $this->target($source);
            $ids = array_column($source['cohort'], 'booking_id');
            $sorted = $ids;
            sort($sorted, SORT_NUMERIC);
            $this->check(is_array($source['cohort']) && array_is_list($source['cohort']) && $sorted === $ids
                && count(array_unique($ids)) === count($source['cohort']) && count($ids) <= 100, 'Expected at most 100 unique ordered bookings');
            $plan = ['schema_version'=>1, 'source'=>$source, 'inventory'=>$this->inventory($ids), 'operations'=>[], 'exceptions'=>[]];
            foreach ($source['cohort'] as $scope) {
                $id = $scope['booking_id'];
                try {
                    $before = $this->read($scope);
                    $after = (new HistoricalReceiptPlan)->project($before, $scope, $source['cutoff']);
                    $plan['operations'][] = ['scope'=>$scope,'before'=>$before,'after'=>$after,
                        'before_totals'=>$this->totals($before),'after_totals'=>$this->totals($after),
                        'decision'=>$before === $after ? 'preserve' : 'change'];
                } catch (DomainException $e) {
                    $plan['exceptions'][] = ['booking_id'=>$id,'reason'=>$e->getMessage()];
                }
            }
            return $plan;
        });
    }

    public function apply(array $plan, array $authorization): array
    {
        return $this->execute($plan, $authorization, 'apply');
    }

    public function reverse(array $plan, array $authorization): array
    {
        return $this->execute($plan, $authorization, 'reverse');
    }

    private function target(array $s): void
    {
        $this->check(($s['identity'] ?? null) === app(PaymentReleaseGate::class)->identity()
            && $s['environment'] === app()->environment() && $s['timezone'] === config('app.timezone')
            && is_string($s['batch']) && preg_match('/^[a-zA-Z0-9_-]{1,80}$/D', $s['batch'])
            && preg_match('/^\d{4}-\d\d-\d\d$/D', $s['cutoff']) && date('Y-m-d', strtotime($s['cutoff'])) === $s['cutoff']
            && $s['cutoff'] <= '2026-11-10' && strtotime($s['as_of']) > 0 && strtotime($s['as_of']) <= time()
            && $s['policy_version'] === json_decode(file_get_contents(config('payment_release.policy_file')), true, 512, JSON_THROW_ON_ERROR)['policy_version'],
            'Source, schema, historical cutoff or policy mismatch');
    }

    private function authorize(array $auth, string $hash, string $action, array $source): array
    {
        $path = config('payment_release.public_key_file');
        $this->check(is_string($path) && is_file($path), 'Operations key missing');
        $key = openssl_pkey_get_public(file_get_contents($path));
        $info = $key ? openssl_pkey_get_details($key) : [];
        $payload = base64_decode($auth['payload'] ?? '', true);
        $signature = base64_decode($auth['signature'] ?? '', true);
        $this->check(($info['type'] ?? null) === OPENSSL_KEYTYPE_RSA && $info['bits'] >= 2048 && $payload && $signature
            && openssl_verify($payload, $signature, $key, OPENSSL_ALGO_SHA256) === 1, 'Invalid operations signature');
        $a = json_decode($payload, true, 32, JSON_THROW_ON_ERROR);
        $this->check(($a['purpose'] ?? '') === 'bookboll.reconciliation.v1' && $a['action'] === $action
            && $a['identity'] === $source['identity'] && $a['plan_sha256'] === $hash
            && is_int($a['issued_at']) && is_int($a['expires_at']) && $a['issued_at'] <= time()
            && $a['expires_at'] > time() && $a['expires_at'] - $a['issued_at'] <= 86400
            && preg_match('/^[a-zA-Z0-9@_.-]{1,120}$/D', $a['actor'])
            && preg_match('/^[a-f0-9]{64}$/D', $a['restore_evidence_sha256']), 'Wrong or expired plan authorization');
        return $a;
    }

    private function execute(array $plan, array $authorization, string $action): array
    {
        $this->check(app()->isDownForMaintenance() || (app()->runningUnitTests() && DB::connection()->getDatabaseName() === 'bookboll_test'),
            'Isolate writers and enable maintenance before historical changes');
        $this->check(app()->runningInConsole() && DB::connection()->getDriverName() === 'mysql'
            && $plan['operations'] && !$plan['exceptions'] && ($plan['inventory']['unclassified'] ?? null) === 0,
            'A classified, clean, non-empty MySQL plan is required');
        $hash = self::digest($plan);
        $source = $plan['source'];
        $this->target($source);
        $auth = $this->authorize($authorization, $hash, $action, $source);
        $this->check((int)DB::selectOne('SELECT GET_LOCK(?, 0) AS acquired', [self::LOCK], false)->acquired === 1, 'Reconciliation already running');
        try {
            return DB::transaction(function () use ($plan, $hash, $auth, $action, $source) {
                $reverse = $action === 'reverse';
                $existing = DB::table(self::LOG)->where('plan_sha256', $hash)->lockForUpdate()->get();
                $this->check($reverse || !$existing->contains('action', 'reverse'), 'Reversed plan cannot be applied again');
                foreach ($existing as $entry) {
                    $receipt = json_decode($entry->receipt, true, 512, JSON_THROW_ON_ERROR);
                    $this->check(($receipt['authorization']['restore_evidence_sha256'] ?? null) === $auth['restore_evidence_sha256'],
                        'Restore evidence changed since the first checkpoint');
                }
                if ($existing->contains('action', $action)) return $this->verify($plan, $reverse);
                $this->check($auth['expires_at'] > time(), 'Authorization expired');
                foreach ($plan['operations'] as $op) $this->read($op['scope'], true);
                if ($reverse) {
                    $this->verify($plan);
                } else {
                    $this->check(hash_equals($hash, self::digest($this->plan($source))), 'Plan drift or altered projection');
                }
                foreach ($plan['operations'] as $op) {
                    // Reversal must record the persisted allocations, including generated IDs.
                    $from = $reverse ? $this->read($op['scope']) : $op['before'];
                    $to = $op[$reverse ? 'before' : 'after'];
                    $this->persist($from, $to);
                    $actual = $this->read($op['scope']);
                    $this->check($this->semantic($actual) === $this->semantic($to), 'Persistence mismatch');
                    DB::table(self::LOG)->insert(['plan_sha256'=>$hash,'booking_id'=>$op['scope']['booking_id'],
                        'action'=>$action,'actor'=>$auth['actor'],'created_at'=>now(),
                        'receipt'=>HistoricalReceiptPlan::json(['source'=>array_diff_key($source, ['cohort'=>true]),
                            'authorization'=>$auth,'scope'=>$op['scope'],'from'=>$from,'to'=>$actual])]);
                }
                return $this->verify($plan, $reverse);
            });
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?)', [self::LOCK], false);
        }
    }

    public function verify(array $plan, bool $reversed = false): array
    {
        return DB::transaction(function () use ($plan, $reversed) {
            $source = $plan['source'];
            $this->target($source);
            $hash = self::digest($plan);
            $this->check(!$plan['exceptions'] && $plan['operations'] && array_column($plan['operations'], 'scope') === $source['cohort'],
                'Incomplete or empty plan');
            $log = DB::table(self::LOG)->where('plan_sha256', $hash)->get();
            $this->check($log->contains('action', 'reverse') === $reversed, 'Unexpected reversal state');
            $applied = $log->where('action', 'apply')->keyBy('booking_id');
            $rows = $reversed ? $log->where('action', 'reverse')->keyBy('booking_id') : $applied;
            $this->check($applied->count() === count($plan['operations']) && $rows->count() === $applied->count()
                && $log->count() === ($reversed ? 2 : 1) * $applied->count(), 'Incomplete audit');
            $inventory = $this->inventory(array_column($source['cohort'], 'booking_id'));
            $this->check($inventory === $plan['inventory'], 'Original receipts or unrelated rows changed');
            $side = $reversed ? 'before' : 'after';
            $totals = [];
            foreach ($plan['operations'] as $op) {
                $id = $op['scope']['booking_id'];
                $actual = $this->read($op['scope']);
                $this->check($applied->has($id) && $rows->has($id), 'Missing audit entry');
                $first = json_decode($applied->get($id)->receipt, true, 512, JSON_THROW_ON_ERROR);
                $audit = $first;
                $this->check(($first['from'] ?? null) === $op['before']
                    && $this->semantic($first['to']) === $this->semantic($op['after']), 'Changed apply evidence');
                if ($reversed) {
                    $audit = json_decode($rows->get($id)->receipt, true, 512, JSON_THROW_ON_ERROR);
                    $this->check(($audit['from'] ?? null) === $first['to']
                        && ($audit['authorization']['restore_evidence_sha256'] ?? null) === $first['authorization']['restore_evidence_sha256'],
                        'Changed reversal evidence');
                }
                foreach (['apply'=>$first] + ($reversed ? ['reverse'=>$audit] : []) as $action => $record) {
                    $auth = $record['authorization'] ?? [];
                    $entry = ($action === 'apply' ? $applied : $rows)->get($id);
                    $this->check(($record['scope'] ?? null) === $op['scope']
                        && ($record['source'] ?? null) === array_diff_key($source, ['cohort'=>true])
                        && ($auth['plan_sha256'] ?? null) === $hash && ($auth['action'] ?? null) === $action
                        && ($auth['actor'] ?? null) === $entry->actor && ($auth['identity'] ?? null) === $source['identity'],
                        'Audit does not match the approved plan');
                }
                $totals[$id] = $this->totals($actual);
                $this->check($audit['to'] === $actual && $audit['scope'] === $op['scope']
                    && $this->semantic($actual) === $this->semantic($op[$side])
                    && $totals[$id] === $op[$side.'_totals'], 'Checkpoint conflict');
            }
            $ledger = StoredPaymentAllocationCheck::inspect();
            $this->check($ledger['invalid_receipts'] === 0, 'Stored allocations do not conserve receipts');
            return ['ledger'=>$ledger,'plan_sha256'=>$hash,'state'=>$reversed ? 'reversed' : 'applied','bookings'=>count($rows),
                'inventory'=>$inventory,'totals_sha256'=>self::digest($totals)];
        });
    }

    private function read(array $scope, bool $lock = false): array
    {
        $get = fn ($table) => DB::table($table)->when($lock, fn ($q) => $q->lockForUpdate());
        $id = $scope['booking_id'];
        $booking = (array)$get('bookings')->find($id);
        if (!$booking || !is_int($id)) throw new DomainException('booking missing');
        $venue = (array)$get('venues')->select('id','name','business_id','owner_user_id','operator_type','updated_at')->find($booking['venue_id']);
        $business = $scope['business_id'] ? (array)$get('businesses')->select('id','name','username','updated_at')->find($scope['business_id']) : [];
        $actor = isset($scope['actor_id']) ? (array)$get('users')->select('id','updated_at')->find($scope['actor_id']) : [];
        $payments = $get('payments')->where('booking_id', $id)->orderBy('id')->get()->map(fn ($p) => (array)$p)->all();
        $allocations = [];
        foreach ($payments as $p) {
            $allocations[$p['id']] = $get('payment_allocations')->where('payment_id', $p['id'])->orderBy('bucket')
                ->get()->map(fn ($a) => (array)$a)->all();
        }
        return compact('booking','venue','business','actor','payments','allocations');
    }

    private function inventory(array $ids): array
    {
        $hash = hash_init('sha256');
        $count = $unknown = 0;
        $currencies = [];
        foreach (DB::table('payments')->orderBy('id')->lazyById(500) as $record) {
            $p = (array)$record;
            $count++;
            if (!preg_match('/^[A-Z]{3}$/D', (string)$p['currency']) || !is_numeric($p['amount'])) $unknown++;
            else $currencies[$p['currency']] = ($currencies[$p['currency']] ?? 0) + HistoricalReceiptPlan::minor($p);
            if (in_array($p['booking_id'], $ids, true)) {
                unset($p['status'], $p['recipient'], $p['type'], $p['financial_context'], $p['reconciliation_batch_id']);
            }
            hash_update($hash, HistoricalReceiptPlan::json($p)."\n");
        }
        foreach (DB::table('payment_allocations as a')->leftJoin('payments as p','a.payment_id','=','p.id')
            ->where(fn ($q) => $q->whereNull('p.booking_id')->orWhereNotIn('p.booking_id', $ids))
            ->select('a.*')->lazyById(500, 'a.id', 'id') as $a) {
            hash_update($hash, HistoricalReceiptPlan::json((array)$a)."\n");
        }
        return ['receipts'=>$count, 'unclassified'=>$unknown, 'amount_minor'=>$currencies,'sha256'=>hash_final($hash)];
    }

    private function totals(array $state): array
    {
        $totals = [];
        foreach ($state['payments'] as $p) {
            $ctx = HistoricalReceiptPlan::context($p['financial_context']);
            $key = HistoricalReceiptPlan::json([$p['currency'],$ctx['operator'] ?? null,$ctx['channel'] ?? null,$p['recipient'],$p['status']]);
            $amount = HistoricalReceiptPlan::minor($p);
            $parts = $state['allocations'][$p['id']];
            if ($parts && array_sum(array_column($parts, 'amount_minor')) !== $amount) throw new DomainException('split mismatch');
            $totals[$key]['raw'] = ($totals[$key]['raw'] ?? 0) + $amount;
            foreach ($parts as $part) {
                if ($part['currency'] !== $p['currency'] || $part['amount_minor'] < 0) throw new DomainException('invalid split');
                $bucket = $part['bucket'];
                $totals[$key][$bucket] = ($totals[$key][$bucket] ?? 0) + $part['amount_minor'];
            }
        }
        return $totals;
    }

    private function semantic(array $state): array
    {
        foreach ($state['allocations'] as &$parts) {
            foreach ($parts as &$part) {
                unset($part['id'], $part['payment_id'], $part['created_at'], $part['updated_at']);
                if ($part['fee_rate'] !== null) $part['fee_rate'] = number_format($part['fee_rate'], 4, '.', '');
                ksort($part);
            }
        }
        foreach (['financial_context','creation_context','payment_breakdown'] as $key) {
            if (isset($state['booking'][$key])) $state['booking'][$key] = HistoricalReceiptPlan::context($state['booking'][$key]);
        }
        foreach ($state['payments'] as &$p) $p['financial_context'] = HistoricalReceiptPlan::context($p['financial_context']);
        if (isset($state['booking']['commission_effective_pct'])) $state['booking']['commission_effective_pct'] = (float)$state['booking']['commission_effective_pct'];
        return $this->ordered($state);
    }

    private function ordered(array $values): array
    {
        if (!array_is_list($values)) ksort($values);
        foreach ($values as $key => $value) {
            if (is_array($value)) $values[$key] = $this->ordered($value);
        }
        return $values;
    }

    private function persist(array $from, array $to): void
    {
        $update = function (string $table, array $old, array $new, array $fields) {
            $changes = [];
            foreach ($fields as $field) if ($new[$field] !== $old[$field]) $changes[$field] = $new[$field];
            if ($changes) DB::table($table)->where('id', $old['id'])->update($changes);
        };
        $update('bookings', $from['booking'], $to['booking'], ['creation_context','origin','commission_effective_pct','commission_fee_minor','payment_breakdown','financial_context']);
        foreach ($to['payments'] as $i => $p) {
            $update('payments', $from['payments'][$i], $p, ['financial_context','type','recipient','reconciliation_batch_id','status']);
            $id = $p['id'];
            if ($from['allocations'][$id] === $to['allocations'][$id]) continue;
            DB::table('payment_allocations')->where('payment_id', $id)->delete();
            foreach ($to['allocations'][$id] as $part) DB::table('payment_allocations')->insert(['payment_id'=>$id] + $part);
        }
    }

    public static function digest(array $plan): string
    {
        return hash('sha256', HistoricalReceiptPlan::json($plan));
    }

    private function check(bool $ok, string $message): void
    {
        if (!$ok) throw new RuntimeException($message);
    }
}
