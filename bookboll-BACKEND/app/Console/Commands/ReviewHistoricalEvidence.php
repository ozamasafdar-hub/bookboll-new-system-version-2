<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ReviewHistoricalEvidence extends Command
{
    protected $signature = 'preview:review-historical-evidence';
    protected $description = 'Inspect historical evidence on the isolated preview only';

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

        DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        DB::beginTransaction();
        try {
            $this->inspect();
        } finally {
            DB::rollBack();
        }
        return self::SUCCESS;
    }

    private function inspect(): void
    {
        $data = [];
        $add = function ($type, $values) use (&$data) {
            $key = implode('|', $values);
            $data[$type][$key] = ($data[$type][$key] ?? 0) + 1;
        };
        $keys = function ($type, $context) use ($add) {
            foreach (array_keys($context) as $key) if (preg_match('/^[a-zA-Z_]{2,45}$/D', $key)) $add($type, [$key]);
        };
        $archive = storage_path('app/private/preview-recovery/old-fees-c66d676f61ca5057.enc');
        $add('backup', [(int)is_file($archive)]);
        foreach (DB::table('payments')->whereIn('id',[28225,30792,30855,30918,30980])->get() as $p) {
            $c = json_decode($p->financial_context,true);
            $id = $c['booking_credit_tender_id'] ?? 0;
            $a = DB::table('payment_allocations')->where('payment_id',$p->id)->get();
            $add('orphans', [$p->id, $id, (int)DB::table('payments')->where('id',$id)->exists(),
                (int)DB::table('membership_collections')->where('reference',$c['membership_reference']??'')->exists(),
                (int)($p->payment_id==='MEM-CASH-'.($c['membership_reference']??'')), $a->pluck('basis')->join(','),$a->sum('amount_minor')]);
            $keys('placeholder_keys', $c);
        }
        $ids = [];
        $bookings = DB::table('bookings')->where('payment_method','online_payment')->where('payment_status','fully_paid')->get()->keyBy('id');
        foreach ($bookings as $b) {
            try {
                \App\Support\RecordedBookingFee::rate((new \App\Models\Booking)->setRawAttributes((array)$b));
            } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
                $ids[] = $b->id;
                $f = json_decode($b->financial_context??'[]',true) ?: [];
                $c = json_decode($b->creation_context??'[]',true) ?: [];
                $keys('booking_keys',$f);
                $keys('creation_keys',$c);
                $keys('breakdown_keys',json_decode($b->payment_breakdown??'[]',true) ?: []);
                $add('bookings',[$b->status,$b->origin,$c['channel']??'-',$c['actor_kind']??'-',$b->currency,$f['operator']??'-', (int)($b->total_price>0),substr($b->created_at,0,4)]);
            }
        }
        $payments = DB::table('payments')->whereIn('booking_id',$ids)->get();
        $allocations = DB::table('payment_allocations')->whereIn('payment_id',$payments->pluck('id'))->get()->groupBy('payment_id');
        $add('counts',[count($ids),$payments->groupBy('booking_id')->count()]);
        foreach ($payments->groupBy('booking_id') as $group) {
            $parts = [];
            foreach ($group as $p) {
                $a = $allocations[$p->id] ?? collect();
                $f = json_decode($p->financial_context??'[]',true) ?: [];
                $keys('receipt_keys',$f);
                $parts[] = implode(',',[$p->type,$p->status,$p->method,$p->source_type,$a->count(),$a->first()?->basis, $a->first()?->fee_rate,$f['fee_rate']??'-']);
            }
            sort($parts);
            $add('splits',$parts);
        }
        foreach (DB::table('membership_collections')->where('status','paid')->get() as $o) {
            $t = json_decode($o->terms??'[]',true) ?: [];
            if (isset($t['platform_fee']['rate']) && !empty($t['sale_quote']['timezone']??$t['service_terms']['timezone']??null)) continue;
            $keys('terms',$t);
            $keys('sale_quote',$t['sale_quote']??[]);
            $p = DB::table('payments')->where('id',$o->payment_id)->first();
            $f = json_decode($p->financial_context??'[]',true) ?: [];
            $keys('membership_keys',$f);
            $rates = DB::table('provider_member_payments')->where(fn($q)=>$q->where('collection_reference',$o->reference)->orWhere('request_id',$o->reference))->pluck('platform_fee_rate');
            $add('memberships',[$o->channel,$t['platform_fee']['rate']??'-',(int)isset($t['sale_quote']['timezone']),$p?->method,$f['fee_rate']??'-',$f['fee_source']??'-',$rates->unique()->join(','),(int)!!$o->business_id]);
        }
        foreach (DB::table('game_join_requests')->whereNotNull('payment_id')->whereIn('payment_status',['paid','refunded','refund_pending'])->get() as $j) {
            $game = DB::table('hosted_games')->where('id',$j->game_id)->first();
            $keys('event',json_decode($j->payment_snapshot??'[]',true) ?: []);
            $keys('game',json_decode($game->payment_policy??'[]',true) ?: []);
            $keys('event_payment',json_decode(DB::table('payments')->where('id',$j->payment_id)->value('financial_context')??'[]',true) ?: []);
            $add('joins',[$game->id,$game->status,(int)!!$game->booking_id,$game->payment_model_version,$j->payment_status]);
        }
        foreach (['hosted_games','provider_members','venues','customer_documents','provider_member_payments','membership_collections'] as $table) {
            foreach (DB::getSchemaBuilder()->getColumnListing($table) as $key) if(preg_match('/zone|time|date|polic|start|fee|region|context|term|quote|sale|histor|snapshot|cancel|source|commiss/', $key)) $add($table,[$key]);
        }
        foreach (DB::select('SHOW TABLES') as $row) if (preg_match('/histor|config|reconcil|snapshot|polic|audit|version|rule|zone|cancel|quote|setting|recover/',array_values((array)$row)[0])) $add('schema',array_values((array)$row));
        foreach ($data as $name=>$items) {
            arsort($items);
            foreach (array_chunk(array_slice($items,0,60,true),8,true) as $chunk) $this->line("Historical sample $name ".json_encode($chunk));
        }
    }
}
