<?php

namespace App\Console\Commands;

use App\Support\{HistoricalReceiptEvidence as Evidence, Money, TransactionTerms};
use Illuminate\Console\Command;
use Illuminate\Database\{Connection, SQLiteConnection};
use RuntimeException;
use Illuminate\Support\Facades\DB;

final class ReviewHistoricalEvidence extends Command
{
    protected $signature = 'preview:review-historical-evidence {--apply= : Exact digest of the reviewed plan}';
    protected $description = 'Rehearse or apply the verified December 20 preview corrections';

    private const BATCH = 'preview_recovery_2026_12_20';
    private const CLEANUP = 'c66d676f61ca5057ada50f5bda71f8407b50a1b1ccefc7ab75d2ca231314bd3e';
    private const RETIRED = [28225,30792,30855,30918,30980];
    private array $changes = [];
    private array $counts = [];

    public function handle(): int
    {
        if (!config('preview.enabled') || !config('preview.workspace') || DB::getDefaultConnection() !== 'mysql'
            || DB::getDatabaseName() !== 'bookboll_preview' || DB::transactionLevel()
            || getenv('RAILWAY_ENVIRONMENT_ID') !== '4e93ebf7-420e-4390-8c47-51cf198e98dd'
            || getenv('RAILWAY_PROJECT_ID') !== 'b06ae313-6155-4840-8d56-eb85b129dea3'
            || !DB::table('preview_import_marker')->exists()) {
            $this->error('Historical checks require the isolated preview.');
            return self::FAILURE;
        }

        $apply = $this->option('apply');
        $db = DB::connection();
        if (!$apply) $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        $db->transaction(function () use ($db, $apply) {
            $query = $db->table('preview_reconciliation_audit')->where('entity',self::BATCH);
            if ($apply) $query->lockForUpdate();
            if ($query->first()) {
                $this->line('History recovery already completed.');
                return;
            }
            $this->changes = $this->counts = [];
            $this->plan();
            $digest = hash('sha256',json_encode($this->changes,JSON_THROW_ON_ERROR));
            $this->rehearse();
            $this->line('History recovery rehearsal '.json_encode([$this->counts,$digest]));
            if (!$apply) return;
            self::check(hash_equals($digest,$apply), 'Plan changed');
            self::check(($this->counts['archived_zero_splits']??0) === 10
                && ($this->counts['closed_placeholders']??0) === 5
                && ($this->counts['rate']??0) === 1909 && ($this->counts['fixed']??0) === 288
                && ($this->counts['window']??0) === 2340 && ($this->counts['membership_rate']??0) === 24
                && ($this->counts['membership_zone']??0) === 45 && ($this->counts['event_time']??0) === 5, 'Scope changed');
            $review = app(RehearseServiceRulesPreview::class);
            $before = $review->reconcile();
            self::check(array_keys($before['review_payments']) === self::RETIRED
                && $before['invalid_receipts'] === 5, 'Unexpected allocation exceptions');
            $audit = [];
            foreach ($this->changes as $change) {
                [$table,$id,$old,$new] = $change;
                $audit[] = ['entity'=>'recovery_'.$table, 'entity_id'=>$id, 'basis'=>self::BATCH,
                    'before'=>json_encode(['encrypted'=>encrypt($old)],JSON_THROW_ON_ERROR),
                    'after'=>json_encode(['digest'=>self::digest($new),'fields'=>array_keys($old)],JSON_THROW_ON_ERROR),
                    'created_at'=>now(),'updated_at'=>now()];
                self::applyOne($db, $change);
            }
            foreach (array_chunk($audit,50) as $rows) $db->table('preview_reconciliation_audit')->insert($rows);
            $index = 0;
            foreach ($db->table('preview_reconciliation_audit')->where('basis',self::BATCH)->lazyById() as $log) {
                [$table,$id,$old,$new] = $this->changes[$index++];
                self::check($log->entity === 'recovery_'.$table && $log->entity_id == $id
                    && decrypt(Evidence::json($log->before)['encrypted']) === $old
                    && Evidence::json($log->after)['digest'] === self::digest($new), 'Backup verification failed');
            }
            self::check($index === count($this->changes), 'Incomplete backup');
            $after = $review->reconcile();
            self::check(!$after['review_required'] && $after['receipts_checked'] === $before['receipts_checked'] - 5, 'Reconciliation mismatch');
            foreach (['protected_aud_minor','pending_refunds_aud_minor','provider_transfers_aud_minor','company_transfers_aud_minor'] as $key) {
                self::check($before[$key] === $after[$key], 'Protected funds changed');
            }
            $gaps = $review->replay($db)['historical_evidence'];
            foreach (['fee_review','missing_window','missing_zone','missing_membership_rate','missing_membership_zone','missing_event_times','missing_event_fee'] as $key) {
                self::check($gaps[$key] === 0,'Historical check failed for '.$key);
            }
            self::check($gaps['verified_internal_rates'] === 1909 && $gaps['verified_retained_amounts'] === 288
                && $gaps['verified_price_changes'] === 11 && $gaps['preview_windows'] === 2340, 'Historical check total mismatch');
            $db->table('preview_reconciliation_audit')->insert(['entity'=>self::BATCH,'entity_id'=>1,'basis'=>$digest,
                'before'=>json_encode($before),'after'=>json_encode($after),'created_at'=>now(),'updated_at'=>now()]);
        });
        return self::SUCCESS;
    }

    private static function check(bool $ok, string $message): void
    {
        if (!$ok) throw new RuntimeException($message);
    }

    private function count(string $key): void
    {
        $this->counts[$key] = ($this->counts[$key] ?? 0) + 1;
    }

    private function edit(string $table, object $row, array $fields): void
    {
        if (!$fields) return;
        $old = $new = [];
        foreach ($fields as $column=>$values) {
            $old[$column] = $row->$column;
            $obj = json_decode($row->$column ?? '{}', false, 512, JSON_THROW_ON_ERROR) ?? new \stdClass;
            if ($obj === []) $obj = new \stdClass;
            self::check(is_object($obj), 'Unexpected JSON format');
            foreach ($values as $key=>$value) {
                if ($value === null) unset($obj->$key);
                else {
                    self::check(!isset($obj->$key), 'Refusing to overwrite evidence');
                    $obj->$key = $value;
                }
            }
            $new[$column] = json_encode($obj,JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        }
        $this->changes[] = [$table,$row->id,$old,$new];
    }

    private static function digest(?array $values): string
    {
        if ($values !== null) {
            ksort($values);
            foreach ($values as &$value) if ($value !== null) $value = (string)$value;
        }
        return hash('sha256',serialize($values));
    }

    private static function applyOne(Connection $db, array $change): void
    {
        [$table,$id,$old,$new] = $change;
        $q = $db->table($table)->where('id',$id);
        $read = fn() => (array)(clone $q)->lockForUpdate()->first(array_keys($old));
        self::check(self::digest($read()) === self::digest($old), 'Row changed');
        if ($new === null) {
            self::check($table === 'payment_allocations' && $old['amount_minor'] == 0
                && $old['basis'] === 'membership_sale' && in_array((int)$old['payment_id'],self::RETIRED,true), 'Unsafe archive');
            self::check($q->delete() === 1, 'Empty allocation not archived');
        } else {
            self::check($q->update($new) === 1 && self::digest($read()) === self::digest($new), 'Write verification failed');
        }
    }

    /** Apply the exact changes to a private SQLite copy, then prove rollback. */
    private function rehearse(): void
    {
        $copy = new SQLiteConnection(new \PDO('sqlite::memory:'), ':memory:');
        $tables = [];
        foreach ($this->changes as [$table,$id,$old]) {
            $tables[$table] = ($tables[$table] ?? []) + $old;
        }
        foreach ($tables as $table=>$fields) {
            unset($fields['id']);
            $copy->statement("CREATE TABLE $table (id INTEGER PRIMARY KEY, ".implode(' TEXT, ',array_keys($fields))." TEXT)");
        }
        foreach ($this->changes as [$table,$id,$old]) $copy->table($table)->insert(['id'=>$id]+$old);
        $copy->beginTransaction();
        foreach ($this->changes as $change) self::applyOne($copy,$change);
        $copy->rollBack();
        foreach ($this->changes as [$table,$id,$old]) {
            $row = $copy->table($table)->where('id',$id)->first(array_keys($old));
            self::check($row && self::digest((array)$row) === self::digest($old),'Rehearsal restore mismatch');
        }
    }

    private function plan(): void
    {
        $this->placeholders();
        $venues = DB::table('venues')->get()->keyBy('id');
        $bookings = DB::table('bookings')->where('payment_method','online_payment')->where('payment_status','fully_paid')
            ->orderBy('id')->get()->keyBy('id');
        $payments = DB::table('payments')->whereIn('booking_id',$bookings->keys())->orderBy('id')->get();
        $parts = DB::table('payment_allocations')->whereIn('payment_id',$payments->pluck('id'))->get()->groupBy('payment_id');
        $byBooking = $payments->groupBy('booking_id');
        foreach ($bookings as $b) {
            $changes = [];
            $creation = Evidence::json($b->creation_context);
            $context = Evidence::json($b->financial_context);
            $terms = $context['service_terms'] ?? [];
            if (!isset($creation['refundable_window']) && !isset($terms['values']['cancellation_hours']) && !isset($terms['timezone'])
                && ($venues->get($b->venue_id)?->timezone_override === 'Asia/Qatar')) {
                $changes['creation_context']['refundable_window'] = [
                    'hours'=>48,'timezone'=>'Asia/Qatar','source'=>self::BATCH,'decision_date'=>'2026-12-20',
                ];
                $this->count('window');
            }
            if ($b->commission_effective_pct === null && $b->commission_fee_minor === null
                && !isset($context['fee_rate']) && !isset($context['fee_minor']) && !isset($context['historical_fee'])) {
                $proof = Evidence::booking($b,$byBooking->get($b->id,collect()),$parts);
                if ($proof) {
                    $total = Money::toMinor($b->total_price,$b->currency);
                    if ($total !== $proof['collected_minor']) {
                        $history = DB::table('booking_histories')->where('booking_id',$b->id)->where('action','booking_updated')->get();
                        $matches = $history->filter(fn($row)=>Evidence::matchesEdit($row->description,$proof['collected_minor'],$total));
                        self::check($matches->count() === 1, 'Missing price history for booking '.$b->id);
                        $proof['price_change_id'] = $matches->first()->id;
                        $this->count('price_edits');
                    }
                    $changes['financial_context']['historical_fee'] = $proof;
                    if ($proof['rate'] !== null) $changes['financial_context']['fee_rate'] = $proof['rate'];
                    $this->count($proof['rate'] !== null ? 'rate' : 'fixed');
                }
            }
            $this->edit('bookings',$b,$changes);
        }

        foreach (DB::table('membership_collections')->where('status','paid')->orderBy('id')->get() as $order) {
            $terms = Evidence::json($order->terms);
            $missingZone = !isset($terms['sale_quote']['timezone']) && !isset($terms['service_terms']);
            if (!$missingZone && isset($terms['platform_fee'])) continue;
            $p = DB::table('payments')->find($order->payment_id);
            if (!$p) continue;
            $context = Evidence::json($p->financial_context);
            $changes = [];
            if (!isset($terms['platform_fee'])) {
                $proof = Evidence::membership($order,$p,DB::table('payment_allocations')->where('payment_id',$p->id)->get());
                if ($proof) {
                    $changes['terms']['platform_fee'] = $proof;
                    $this->count('membership_rate');
                }
            }
            if ($missingZone && $order->member_id && ($context['member_id']??0) == $order->member_id) {
                $access = Evidence::json(DB::table('provider_members')->where('id',$order->member_id)->value('access_terms'));
                $v = $venues->get($context['venue_id'] ?? null);
                // Both historical QA venues used the application's original Asia/Qatar default.
                if ($v && in_array((int)$v->id,[24,25],true) && !$v->timezone_override && $v->updated_at && $v->updated_at <= $order->created_at
                    && ($access['timezone'] ?? 'Asia/Qatar') === 'Asia/Qatar') {
                    $changes['terms']['service_terms'] = ['timezone'=>'Asia/Qatar','recovered_by'=>self::BATCH,
                        'timezone_source'=>isset($access['timezone']) ? 'member_access' : 'historical_app_default'];
                    $this->count('membership_zone');
                }
            }
            $this->edit('membership_collections',$order,$changes);
        }

        foreach (DB::table('game_join_requests')->whereNotNull('payment_id')->where('payment_status','refunded')->orderBy('id')->get() as $j) {
            $g = DB::table('hosted_games')->find($j->game_id);
            $snapshot = Evidence::json($j->payment_snapshot);
            if (!$g || !in_array((int)$g->id,[161,162,218,234,411],true) || $g->status !== 'cancelled'
                || $g->payment_model_version != 2 || isset($snapshot['service_terms'])) continue;
            $b = DB::table('bookings')->find($g->booking_id);
            $zone = $b ? Evidence::json($b->creation_context)['refundable_window']['timezone'] ?? null : null;
            if ($zone !== 'Asia/Qatar' || $g->location_id != $b->venue_id || $g->game_date !== $b->date
                || substr($g->start_time,0,5) !== substr($b->start_time,0,5)) continue;
            $terms = TransactionTerms::eventTimes($g->game_date,$g->start_time,$zone,48);
            $this->edit('game_join_requests',$j,['payment_snapshot'=>['service_terms'=>$terms + [
                'recovered_by'=>self::BATCH,'timezone_source'=>'original_court_booking','booking_id'=>$b->id,
                'credit_hours_source'=>'event_v2_2026_12_18','values'=>['event_credit_hours'=>48],
            ]]]);
            $this->count('event_time');
        }
    }

    private function placeholders(): void
    {
        $path = storage_path('app/private/preview-recovery/old-fees-'.substr(self::CLEANUP,0,16).'.enc');
        $archive = unserialize(gzdecode(decrypt(file_get_contents($path),false)),['allowed_classes'=>false]);
        $fingerprint = [];
        foreach ($archive as $table=>$rows) {
            $hashes = array_map(fn($r) => hash('sha256',serialize($table === 'stripe_wallet_charges'
                ? array_diff_key($r,array_flip(['checked_at','next_check_at','updated_at'])) : $r)), $rows);
            sort($hashes);
            $fingerprint[$table] = hash('sha256',implode($hashes));
        }
        self::check(hash('sha256',json_encode($fingerprint)) === self::CLEANUP,'Unexpected backup');
        foreach (self::RETIRED as $id) {
            $p = DB::table('payments')->find($id);
            $rows = DB::table('payment_allocations')->where('payment_id',$id)->orderBy('id')->get();
            self::check($p && Evidence::retired($p,$rows,$archive),'Unconfirmed credit return '.$id);
            $credit = Evidence::json($p->financial_context)['booking_credit_tender_id'];
            self::check(!DB::table('payments')->where('id',$credit)->exists()
                && !DB::table('membership_collections')->whereIn('payment_id',[$credit,$id])->orWhere('id',(int)substr($p->payment_id,4))->exists(),
                'Active collection');
            foreach (['customer_booking_credit_uses','customer_booking_credits','business_wallet_entries','bookboll_treasury_entries'] as $table) {
                self::check(!DB::table($table)->whereIn('payment_id',[$credit,$id])->exists(),'Active wallet link');
            }
            // Preserve the cancelled payment. Archive only its two empty internal splits and its obsolete pointer.
            $this->edit('payments',$p,['financial_context'=>['booking_credit_tender_id'=>null,
                'retired_credit'=>['batch'=>self::BATCH,'backup'=>self::CLEANUP,'state'=>'returned']]]);
            $this->count('closed_placeholders');
            foreach ($rows as $row) {
                $this->changes[] = ['payment_allocations',$row->id,(array)$row,null];
                $this->count('archived_zero_splits');
            }
        }
    }
}
