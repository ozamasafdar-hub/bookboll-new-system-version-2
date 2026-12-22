<?php

namespace App\Http\Controllers;

use App\Services\{BookingReport, ReportFile, MemberReport, PaymentExport};
use App\Support\AccountAdministration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, Crypt};
use Illuminate\Support\Arr;

final class ReportController extends Controller
{
    private const SIZE = 500;
    private const RULES = [
        'scope'=>'required|in:filtered,all,selected','filters'=>'sometimes|array',
        'ids'=>'required_if:scope,selected|array|max:200','ids.*'=>'integer|min:1|distinct',
    ];

    public function bookings(Request $r, BookingReport $report, string $step)
    {
        return $this->run($r,$report,'bookings',$step);
    }

    public function members(Request $r, MemberReport $report, string $layout, string $step)
    {
        $report->layout = $layout;
        return $this->run($r,$report,$layout,$step);
    }

    public function payments(Request $r, PaymentExport $report, string $layout, string $step)
    {
        $report->layout = $layout;
        return $this->run($r,$report,$layout,$step);
    }

    public function legacy(Request $r, BookingReport $report)
    {
        $report->authorize($r);
        $labels = array_merge(...array_values($report->groups()));
        $keys = array_values(array_intersect($report::DEFAULTS,array_keys($labels)));
        abort_if($r->has('columns'),422,'Use the custom export for selected fields.');
        $query = $report->query($r->all());
        $ids = $this->ids($query);
        abort_if(count($ids)>self::SIZE,422,'Use the export drawer for large files.');
        $this->audit($r,'bookings','filtered',$keys,'xlsx',count($ids));
        return ReportFile::download('bookings','xlsx',Arr::only($labels,$keys),$report::NUMBERS,
            $report->rows($query,$ids,array_keys(Arr::only($labels,$keys))));
    }

    private function ids($query): array
    {
        if ($query instanceof \Illuminate\Support\Collection) return $query->keys()->all();
        return (clone $query)->select('bookings.id')->toBase()->pluck('id')->all();
    }

    private function audit($r,$name,$scope,$columns,$format,$count): void
    {
        AccountAdministration::audit($r,'report.download',$name,$r->user()->id,compact('scope','columns','format','count'));
    }

    private function run(Request $r, $report, string $name, string $step)
    {
        $identity = $report->authorize($r);
        $groups = $report->groups();
        $labels = array_merge(...array_values($groups));
        if ($step==='options' || $step==='prepare') {
            $rules = self::RULES;
            if ($report instanceof PaymentExport) $rules['ids.*']='string|max:200|distinct';
            $data = $r->validate($rules+($step==='prepare' ? [
                'format'=>'required|in:csv,xlsx','columns'=>'required|array|min:1|max:100','columns.*'=>'string|distinct',
                'expected'=>'required|integer|min:1',
            ] : ['columns'=>'prohibited']));
            $scope = $data['scope'];
            $filters = $scope==='all' ? [] : ($data['filters'] ?? []);
            $selected = $scope==='selected' ? array_map($report instanceof PaymentExport ? 'strval' : 'intval',$data['ids']) : [];
            if ($step==='prepare' && $report instanceof PaymentExport) {
                abort_if(array_diff($data['columns'],array_keys($labels)),403,'One or more fields are unavailable.');
                $report->stage = (int)$data['expected']>self::SIZE;
            }
            $query = $report->query($filters,$selected);
            $count = (clone $query)->count();
            abort_if($scope==='selected' && (!$selected || count($selected)!==$count),403,'Selection unavailable.');
            if ($step==='options') {
                $defaults = array_values(array_intersect($report::DEFAULTS,array_keys($labels)));
                // A structural preview never sends unselected customer data to the browser.
                $preview = [];
                $totals = [];
                if ($report instanceof PaymentExport || $report instanceof MemberReport) {
                    if ($count) $preview = array_fill_keys(array_keys($labels),'••••');
                    $totals = $report->totals($query);
                } elseif ($count) {
                    $id = (clone $query)->first()->id;
                    $values = $report->rows($query,[$id],array_keys($labels))[0];
                    foreach (array_keys($labels) as $i=>$field) {
                        $value = (string)$values[$i];
                        $preview[$field] = $value==='' ? '—' : (in_array($field,['date','start','end','currency','status','payment_status','creator','channel']) ? $value : '••••');
                    }
                }
                return sendSuccess('Export options',compact('count','identity','groups','defaults','preview','totals'),200,false);
            }
            $columns = array_values($data['columns']);
            abort_if(array_diff($columns,array_keys($labels)),403,'One or more fields are unavailable.');
            $ids = $this->ids($query);
            abort_if(count($ids)!==(int)$data['expected'],409,'The matching records changed. Refresh the export.');
            $format = $data['format'];
            abort_if($format==='xlsx' && count($ids)>1048575,422,'Choose CSV or narrow the date range.');
            $token = bin2hex(random_bytes(24));
            $key = 'report:'.$identity.':'.$token;
            $expires = now()->addMinutes(15);
            $visibility = $report->visibility($query);
            if ($report instanceof PaymentExport && $report->stage) $report->stagePages($query,$key,self::SIZE,$expires);
            $job = compact('filters','scope','selected','ids','columns','format','visibility');
            $job['until'] = $expires->timestamp;
            abort_unless(Cache::put($key,Crypt::encrypt($job),$expires),503);
            return sendSuccess('Export prepared',['token'=>$token,'batches'=>count($ids)>self::SIZE ? (int)ceil(count($ids)/self::SIZE) : 0],200,false);
        }

        $r->validate(['token'=>'required|string|size:48|alpha_num','columns'=>'prohibited']);
        $key = 'report:'.$identity.':'.$r->input('token');
        $ticket = Cache::get($key);
        abort_unless($ticket,410,'Export expired. Start again.');
        $job = Crypt::decrypt($ticket);
        $ttl = $job['until']-now()->timestamp;
        abort_if($ttl<=0,410,'Export expired. Start again.');
        $columns = $job['columns'];
        abort_if(array_diff($columns,array_keys($labels)),403);
        $chunks = array_chunk($job['ids'],self::SIZE);
        $wanted = count($chunks)===1 ? $chunks[0] : ($step==='next' ? ($chunks[$r->integer('batch')] ?? []) : []);
        // Final booking verification must still detect new matches outside a prepared batch.
        if ($step!=='next') $query = $report->query($job['filters'],$job['selected'],$report instanceof BookingReport ? [] : $wanted);
        // The open drawer drives the queue one bounded batch at a time. Repeating a step is safe.
        if ($step==='next') {
            $index = $r->validate(['batch'=>'required|integer|min:0'])['batch'];
            abort_unless(count($chunks)>1 && isset($chunks[$index]),422);
            $query = $report instanceof PaymentExport ? $report->page($key,(int)$index)
                : $report->query($job['filters'],$job['selected'],$wanted);
            $rows = $report->rows($query,$chunks[$index],$columns);
            abort_unless(Cache::put("$key:$index",Crypt::encrypt($rows),$ttl),503);
            return sendSuccess('Batch ready',['count'=>count($rows)],200,false);
        }
        abort_unless($this->ids($query)===$job['ids'] && $report->visibility($query)===$job['visibility'],409,
            'Records or permissions changed. Start the export again.');
        $headers = array_replace(array_fill_keys($columns,''),Arr::only($labels,$columns));
        if (count($chunks)===1) {
            $rows = $report->rows($query,$chunks[0],$columns);
        } else {
            foreach ($chunks as $i=>$_) abort_unless(Cache::has("$key:$i"),410,'Export incomplete or expired. Start again.');
            $rows = (function() use ($chunks,$key) {
                foreach ($chunks as $i=>$_) {
                    yield from Crypt::decrypt(Cache::pull("$key:$i"));
                    Cache::forget("$key:source:$i");
                }
            })();
        }
        abort_unless(Cache::forget($key),410);
        $this->audit($r,$name,$job['scope'],$columns,$job['format'],count($job['ids']));
        return ReportFile::download($name,$job['format'],$headers,$report::NUMBERS,$rows);
    }
}
