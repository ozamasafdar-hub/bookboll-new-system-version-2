<?php

namespace App\Http\Controllers;

use App\Services\{BookingReport, ReportFile};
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
            $data = $r->validate(self::RULES+($step==='prepare' ? [
                'format'=>'required|in:csv,xlsx','columns'=>'required|array|min:1|max:100','columns.*'=>'string|distinct',
                'expected'=>'required|integer|min:1',
            ] : ['columns'=>'prohibited']));
            $scope = $data['scope'];
            $filters = $scope==='all' ? [] : ($data['filters'] ?? []);
            $selected = $scope==='selected' ? array_map('intval',$data['ids']) : [];
            $query = $report->query($filters,$selected);
            $count = (clone $query)->count();
            abort_if($scope==='selected' && (!$selected || count($selected)!==$count),403,'Selection unavailable.');
            if ($step==='options') {
                $defaults = array_values(array_intersect($report::DEFAULTS,array_keys($labels)));
                // A structural preview never sends unselected customer data to the browser.
                $preview = [];
                if ($count) {
                    $id = (clone $query)->first()->id;
                    $values = $report->rows($query,[$id],array_keys($labels))[0];
                    foreach (array_keys($labels) as $i=>$field) {
                        $value = (string)$values[$i];
                        $preview[$field] = $value==='' ? '—' : (in_array($field,['date','start','end','currency','status','payment_status','creator','channel']) ? $value : '••••');
                    }
                }
                return sendSuccess('Export options',compact('count','identity','groups','defaults','preview'),200,false);
            }
            $columns = array_values($data['columns']);
            abort_if(array_diff($columns,array_keys($labels)),403,'One or more fields are unavailable.');
            $ids = $this->ids($query);
            abort_if(count($ids)!==(int)$data['expected'],409,'The matching bookings changed. Refresh the export.');
            $format = $data['format'];
            abort_if($format==='xlsx' && count($ids)>1048575,422,'Choose CSV or narrow the date range.');
            $token = bin2hex(random_bytes(24));
            $key = 'report:'.$identity.':'.$token;
            $expires = now()->addMinutes(15);
            $visibility = $report->visibility($query);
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
        $query = $report->query($job['filters'],$job['selected']);
        $chunks = array_chunk($job['ids'],self::SIZE);
        // The open drawer drives the queue one bounded batch at a time. Repeating a step is safe.
        if ($step==='next') {
            $index = $r->validate(['batch'=>'required|integer|min:0'])['batch'];
            abort_unless(count($chunks)>1 && isset($chunks[$index]),422);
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
                foreach ($chunks as $i=>$_) yield from Crypt::decrypt(Cache::pull("$key:$i"));
            })();
        }
        abort_unless(Cache::forget($key),410);
        $this->audit($r,$name,$job['scope'],$columns,$job['format'],count($job['ids']));
        return ReportFile::download($name,$job['format'],$headers,$report::NUMBERS,$rows);
    }
}
