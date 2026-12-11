<?php

namespace App\Console\Commands;

use App\Http\Middleware\WalletAccess;
use App\Models\User;
use App\Services\PaymentReportService;
use App\Support\{AccessScope, PaymentReportCache};
use Illuminate\Console\Command;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, DB, Http};

/** Real report data, no fixtures or money writes. CLI only; never a public cache-clear route. */
class BenchmarkTransactionsPreview extends Command
{
    protected $signature = 'preview:benchmark-transactions {--runs=3 : Cold runs, clamped to 1–5} {--actor= : Existing workspace user ID; defaults to the preview administrator}';
    protected $description = 'Measure cold and warm Transactions report reads on the isolated Railway preview database';

    public function handle(): int
    {
        if (!config('preview.enabled') || !config('preview.workspace')) {
            $this->error('Requires the isolated preview workspace.');
            return self::FAILURE;
        }
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'mysql' || $connection->getDatabaseName() !== 'bookboll_preview') {
            $this->error('Requires the isolated bookboll_preview database.');
            return self::FAILURE;
        }
        if ($connection->transactionLevel() !== 0) {
            $this->error('Run outside a database transaction so normal cache behavior is measured.');
            return self::FAILURE;
        }
        $actorId = trim((string)$this->option('actor'));
        if ($actorId !== '' && (!ctype_digit($actorId) || (int)$actorId < 1)) {
            $this->error('Actor must identify an existing workspace user.');
            return self::FAILURE;
        }
        $actor = $actorId !== '' ? User::find((int)$actorId) : User::where('email', config('preview.admin_email'))->first();
        if (!$actor || $actor->status !== User::ACTIVE || (!$actor->workspace_access && $actor->email !== config('preview.admin_email')) || !$actor->hasCapability('accept_payments')) {
            $this->error('An active, authorized workspace financial reader is required. No account permissions were changed.');
            return self::FAILURE;
        }
        $runs = max(1, min(5, (int)$this->option('runs')));
        $parameters = ['report_version'=>'2', 'presentation'=>AccessScope::isPlatform($actor) ? 'receipts' : 'payments',
            'scope'=>'all', 'sort'=>'date', 'sort_dir'=>'desc', 'page'=>'1', 'records_per_page'=>'25', 'group_by'=>'stripe'];
        $previous = Auth::user();
        $measuring = false; $queryCount = 0; $databaseMs = 0.0;
        // Cache storage may write its own rows. Any business-data write is refused
        // before execution, including an accidental side effect added to a reader.
        $store = config('cache.stores.'.config('cache.default'), []);
        $cacheTables = ($store['driver'] ?? '') === 'database' ? [$store['table'] ?? 'cache', $store['lock_table'] ?? 'cache_locks'] : [];
        $connection->beforeExecuting(function ($sql) use (&$measuring, $cacheTables): void {
            if ($measuring && !self::isReadOrCacheStatement($sql, $cacheTables)) {
                throw new \RuntimeException('The benchmark refused a non-cache write before execution.');
            }
        });
        DB::listen(function (QueryExecuted $event) use (&$measuring, &$queryCount, &$databaseMs, $connection): void {
            if ($measuring && $event->connection === $connection) { $queryCount++; $databaseMs += $event->time; }
        });
        Http::preventStrayRequests();
        Auth::setUser($actor);
        $cold = []; $warm = []; $consistent = true; $expected = null;
        try {
            for ($run = 1; $run <= $runs; $run++) {
                foreach (['cold', 'warm'] as $mode) {
                    // Each sample represents a separate HTTP request. Release the
                    // previous response and cyclic report/model references before
                    // measuring another full rebuild in this long-lived CLI process.
                    unset($request, $response, $body);
                    gc_collect_cycles();
                    gc_mem_caches();
                    $request = Request::create('/api/admin/payments/dashboard', 'GET', $parameters + ($mode === 'cold' ? ['refresh'=>'1'] : []));
                    $request->headers->set('from', 'admin-web');
                    $request->setUserResolver(fn () => $actor);
                    $versionBefore = PaymentReportCache::version();
                    $queryCount = 0; $databaseMs = 0.0;
                    if (function_exists('memory_reset_peak_usage')) memory_reset_peak_usage();
                    $started = hrtime(true); $measuring = true;
                    try {
                        $response = app(WalletAccess::class)->handle($request, fn ($r) => app(PaymentReportService::class)->dashboard($r));
                        // Includes the same JSON construction/decoding performed for
                        // normal responses, but excludes network and browser time.
                        $body = $response->getData(true);
                    } finally { $measuring = false; }
                    $duration = round((hrtime(true) - $started) / 1e6, 2);
                    if ($response->getStatusCode() !== 200 || !($body['success'] ?? false)) throw new \RuntimeException('The authorized report read failed.');
                    $signature = self::signatureFor($body['data'] ?? []);
                    $changed = $versionBefore !== PaymentReportCache::version();
                    $expected ??= $signature['digest'];
                    $consistent = $consistent && !$changed && hash_equals($expected, $signature['digest']);
                    $sample = ['run'=>$run, 'duration_ms'=>$duration, 'query_count'=>$queryCount, 'database_ms'=>round($databaseMs,2),
                        'peak_memory_bytes'=>memory_get_peak_usage(true), 'source_changed_during_read'=>$changed] + $signature;
                    if ($mode === 'cold') $cold[] = $sample; else $warm[] = $sample;
                    $this->line(json_encode(['transactions_benchmark_sample'=>$mode] + $sample, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                }
            }
            $this->line(json_encode(['transactions_benchmark'=>['status'=>$consistent ? 'passed' : 'data_changed', 'actor_id'=>$actor->id,
                'parameters'=>$parameters, 'cold'=>self::timings($cold), 'warm'=>self::timings($warm),
                'consistent_results'=>$consistent, 'external_calls'=>false, 'business_data_writes'=>false,
                'measurement'=>'Server report read and JSON response; excludes network and browser rendering']], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            return $consistent ? self::SUCCESS : self::FAILURE;
        } catch (\Throwable $e) {
            // Do not print SQL bindings, customer details, credentials, or URLs.
            $this->error('Transactions benchmark failed ('.class_basename($e).'). No benchmark business-data writes were allowed.');
            return self::FAILURE;
        } finally {
            $measuring = false;
            if ($previous) Auth::setUser($previous); else Auth::guard()->forgetUser();
        }
    }

    public static function isReadOrCacheStatement(string $sql, array $cacheTables = []): bool
    {
        if (preg_match('/^\s*(?:select|show|describe|explain)\b/i', $sql)) return true;
        return preg_match('/^\s*(?:insert(?:\s+ignore)?\s+into|update|delete\s+from)\s+[`"]?([a-zA-Z0-9_]+)/i', $sql, $match)
            && in_array($match[1], $cacheTables, true);
    }

    private static function timings(array $samples): array
    {
        $times = array_column($samples, 'duration_ms'); sort($times);
        return ['runs'=>count($times), 'min_ms'=>min($times), 'median_ms'=>$times[intdiv(count($times),2)], 'max_ms'=>max($times)];
    }

    /** Stable, privacy-preserving equality check: URLs and labels never enter the digest. */
    public static function signatureFor(array $data): array
    {
        $ids = ['payment'=>[], 'receipt'=>[], 'booking'=>[], 'member'=>[]]; $allocationRows = 0;
        $fields = array_flip(['id','allocation_id','payment_id','source_payment_id','source_receipt_ids','booking_id','subscription_id','program_id',
            'member_id','member_receipt_id','business_id','operator','recipient_kind','category','type','row_kind','source','sales_origin',
            'amount','receipt_amount','fee_amount','processing_amount','net_amount','pending_amount','refunded_amount','gross_amount',
            'gateway_fee','fee_rate','fee_type','fee_source','fee_status','fee_posting','currency','status','payment_date','created_at','method','refund_status']);
        $row = function (array $value) use (&$row, &$ids, &$allocationRows, $fields): array {
            if (isset($value['source_payment_id'])) $ids['payment'][(string)$value['source_payment_id']] = true;
            foreach ($value['source_receipt_ids'] ?? [] as $id) $ids['receipt'][(string)$id] = true;
            foreach (['booking','member'] as $kind) if (isset($value[$kind.'_id'])) $ids[$kind][(string)$value[$kind.'_id']] = true;
            $result = array_intersect_key($value, $fields);
            if (isset($result['source_receipt_ids'])) sort($result['source_receipt_ids'], SORT_STRING);
            foreach (['allocations','bookings'] as $nested) if (isset($value[$nested]) && is_array($value[$nested])) {
                if ($nested === 'allocations') $allocationRows += count($value[$nested]);
                $result[$nested] = array_map($row, $value[$nested]);
            }
            return $result;
        };
        $summary = $data['summary'] ?? [];
        usort($summary, fn ($a,$b) => strcmp((string)($a['currency']??''),(string)($b['currency']??'')));
        $page = $data['payments'] ?? [];
        $counts = ['total'=>(int)($page['total']??0), 'allocation_total'=>(int)($page['allocation_total']??0), 'page_rows'=>count($page['data']??[]),
            'review_count'=>(int)($data['review_count']??0), 'fee_split_count'=>(int)($data['fee_split_count']??0)];
        $canonical = self::canonical(['report_version'=>$data['report_version']??null, 'perspective'=>$data['perspective']??null,
            'presentation'=>$data['presentation']??null, 'group_by'=>$data['group_by']??null, 'current_page'=>$page['current_page']??null,
            'counts'=>$counts, 'summary'=>$summary, 'fee_split_statuses'=>$data['fee_split_statuses']??[], 'rows'=>array_map($row,$page['data']??[])]);
        return ['digest'=>hash('sha256',json_encode($canonical,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)), 'counts'=>$counts,
            'reference_counts'=>array_map('count',$ids)+['nested_allocations'=>$allocationRows]];
    }

    private static function canonical(mixed $value): mixed
    {
        if (is_array($value)) {
            if (!array_is_list($value)) ksort($value);
            return array_map([self::class,'canonical'],$value);
        }
        if ((is_string($value) || is_int($value) || is_float($value)) && preg_match('/^-?\d+(?:\.\d+)?$/D',(string)$value)) {
            $number=(string)$value; $negative=str_starts_with($number,'-'); $number=ltrim($number,'-');
            [$whole,$fraction]=array_pad(explode('.',$number,2),2,''); $whole=ltrim($whole,'0')?:'0'; $fraction=rtrim($fraction,'0');
            return ($negative&&($whole!=='0'||$fraction!=='')?'-':'').$whole.($fraction!==''?'.'.$fraction:'');
        }
        return $value;
    }
}
