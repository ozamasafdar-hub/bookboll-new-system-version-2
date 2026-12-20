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
        $file = storage_path('app/private/preview-recovery/old-fees-c66d676f61ca5057.enc');
        $a = unserialize(gzdecode(decrypt(file_get_contents($file), false)), ['allowed_classes'=>false]);
        $fp = [];
        foreach ($a as $table=>$rows) {
            $checks=array_map(fn($row)=>hash('sha256',serialize($table==='stripe_wallet_charges'?array_diff_key($row,array_flip(['checked_at','next_check_at','updated_at'])):$row)),$rows);
            sort($checks);
            $fp[$table]=hash('sha256',join($checks));
        }
        $add('checksum',[hash('sha256',json_encode($fp))]);
        foreach (DB::table('payments')->whereIn('id',[28225,30792,30855,30918,30980])->get() as $p) {
            $c=json_decode($p->financial_context,true);
            $id=$c['booking_credit_tender_id'];
            $t=collect($a['payments'])->firstWhere('id',$id);
            $o=collect($a['membership_collections'])->firstWhere('payment_id',$id);
            $u=collect($a['customer_booking_credit_uses'])->where('payment_id',$id);
            $terms=json_decode($o['terms']??'[]',true);
            $add('link',[$p->id,(int)($p->payment_id==='MEM-'.($o['id']??'')),(int)($p->user_id==($t['user_id']??null)),
                (int)(($o['reference']??null)===($c['membership_reference']??null)), $t['method']??'-',$t['status']??'-',$t['source_type']??'-',
                (int)(($terms['credit']['cash_payment_id']??null)==$p->id),(int)(($terms['credit']['payment_id']??null)==$id),$u->count(),$u->pluck('state')->unique()->join(',')]);
        }
        $venues=DB::table('venues')->get()->keyBy('id');
        $bookings=DB::table('bookings')->where('payment_method','online_payment')->where('payment_status','fully_paid')->get()->keyBy('id');
        $payments=DB::table('payments')->whereIn('booking_id',$bookings->keys())->get()->groupBy('booking_id');
        $origins=DB::table('preview_reconciliation_audit')->where('entity','booking')->whereIn('entity_id',$bookings->keys())->get()->keyBy('entity_id');
        $dates=DB::table('customer_booking_cancellations')->get()->keyBy('booking_id');
        foreach($bookings as $b) {
            $v=$venues[$b->venue_id]??null;
            $c=json_decode($b->creation_context??'[]',true);
            $f=json_decode($b->financial_context??'[]',true);
            $p=$payments[$b->id]??collect();
            if(!isset($c['refundable_window']['hours']) && !isset($f['service_terms']['values']['cancellation_hours'])){
                $add('bookingZone',[(int)isset($origins[$b->id]),$v?->timezone_override,(int)($v?->updated_at<=$b->created_at),substr($b->created_at,0,7),(int)isset($dates[$b->id]),$b->status]);
                if(!isset($origins[$b->id]))$add('laterBookings',[$b->id,$b->venue_id,$b->status,$v?->timezone_override,substr($v?->updated_at,0,10),substr($b->created_at,0,10)]);
            }
            if (!$b->commission_effective_pct && !isset($f['fee_rate']) && !isset($f['fee_minor'])) {
                $add('sums',[$p->pluck('type')->join(','),(int)($p->sum('amount')==$b->total_price),(int)($b->total_price>0),(int)($p->first()?->amount>0)]);
            }
        }
        foreach(DB::table('membership_collections')->where('status','paid')->get() as $o){
            $t=json_decode($o->terms??'[]',true);
            $p=DB::table('payments')->find($o->payment_id);
            $c=json_decode($p->financial_context??'[]',true);
            $v=$venues[$c['venue_id']??0]??null;
            $m=DB::table('provider_members')->find($o->member_id);
            $access=json_decode($m->access_terms??'[]',true);
            if(!isset($t['platform_fee']['rate']))$add('fee',[(int)($o->amount_minor==($c['total_minor']??0)),(int)(($c['member_id']??null)==$o->member_id),
               (int)($o->stripe_charge===$p->charge_id),(int)(($c['program_id']??null)==$o->program_id),(int)($o->currency===$p->currency),
               (int)($p->amount*100==$o->amount_minor),(int)($c['fee_minor']==round($o->amount_minor*$c['fee_rate']/100)), $p->status,$o->currency, (int)($o->terms===null)]);
            if(empty($t['sale_quote']['timezone']??$t['service_terms']['timezone']??null))$add('zone',[$c['venue_id']??'-',$v?->timezone_override,$access['timezone']??'-',
              substr($v?->updated_at??'',0,10),substr($o->created_at,0,10),(int)($v?->updated_at<=$o->created_at),$o->channel]);
        }
        foreach(DB::table('game_join_requests')->whereNotNull('payment_id')->whereIn('payment_status',['paid','refunded','refund_pending'])->get() as $j){
            $g=DB::table('hosted_games')->find($j->game_id);
            $b=DB::table('bookings')->find($g->booking_id);
            $c=json_decode($b->creation_context??'[]',true);
            $v=$venues[$g->location_id]??null;
            $add('event',[$g->id,$g->location_id,$b->venue_id,(int)($b->date===$g->game_date),(int)($b->start_time===$g->start_time),
                $c['refundable_window']['timezone']??'-',$v?->timezone_override,substr($v?->updated_at??'',0,10),substr($j->created_at,0,10),substr($g->created_at,0,10)]);
        }
        foreach ($data as $name=>$items) {
            arsort($items);
            foreach (array_chunk(array_slice($items,0,60,true),8,true) as $chunk) $this->line("Historical sample $name ".json_encode($chunk));
        }
    }
}
