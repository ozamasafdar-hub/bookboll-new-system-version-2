<?php

namespace App\Http\Controllers;

use App\Support\{Capabilities, PlatformPolicies as Policy, RoleGrantGuard};
use App\Services\{PolicyAgreements, PolicyTargets};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PlatformPolicyController extends Controller
{
    private function query(Request $request, string $document, bool $public = false)
    {
        abort_unless(in_array($document, ['customer','provider','privacy'], true), 404);
        if (!$public) {
            $user = $request->user();
            $role = RoleGrantGuard::primaryTeamRole($user);
            abort_if($request->attributes->get('business_support_actor'), 403);
            abort_unless($role === 'super_admin' || ($role === 'admin' && $user->hasCapability(Capabilities::DRAFT_POLICIES)), 403);
        }
        $space = app(PolicyAgreements::class)->workspace($request);
        if (!$public) {
            $audience = PolicyTargets::audience($request,$document);
            $request->attributes->set('policy_target',$audience);
            $space = PolicyTargets::stream($space,$audience);
        }
        return DB::table('platform_policies')->where(['workspace'=>$space, 'document'=>$document]);
    }

    private function template(string $document, ?array $audience): array
    {
        return $audience ? ['addendum'=>['title'=>'Additional terms for '.$audience['label'],'en'=>'']]
            : Policy::seed($document);
    }

    private function reply(array $data)
    {
        return response()->json(['success'=>true,'data'=>$data])->header('Cache-Control','private, no-store');
    }

    public function read(Request $request, string $document, ?int $version = null)
    {
        $query = $this->query($request, $document, true)->where('version','>',0);
        $time = now('UTC');
        $row = (clone $query)->where('effective_at','<=',$time)
            ->when($version !== null, fn($q) => $q->where('version',$version))->orderByDesc('version')->first();
        abort_if($version !== null && !$row, 404);
        $next = $version === null ? $query->where('effective_at','>',$time)->min('effective_at') : null;
        return $this->reply([
            'release'=>$row ? ['version'=>$row->version, 'effective_at'=>$row->effective_at.' UTC',
                'sections'=>Policy::englishSections(json_decode($row->snapshot,true))] : null,
            'refresh_seconds'=>$next ? max(1, strtotime($next.' UTC') - $time->timestamp) : null,
        ]);
    }

    public function editor(Request $request, string $document)
    {
        $query = $this->query($request, $document);
        $audience = $request->attributes->get('policy_target');
        $template = $this->template($document,$audience);
        $draft = (clone $query)->where('version',0)->first();
        $history = $query->where('version','>',0)->orderByDesc('version')->get();
        $latest = $history->first();
        $rules = $audience ? [] : Policy::rules($document);
        $content = json_decode($draft->content ?? 'null', true) ?? ['sections'=>$template,'summary'=>''];
        $content['sections'] = Policy::englishSections($content['sections']);
        if (Policy::summary($content['summary']) !== $content['summary']) $content['summary'] = '';
        $now = now('UTC')->toDateTimeString();
        return $this->reply([
            'audience'=>$audience, 'revision'=>$draft->revision ?? 0, 'draft'=>['sections'=>$content['sections'],'summary'=>$content['summary']],
            'can_publish'=>RoleGrantGuard::primaryTeamRole($request->user()) === 'super_admin',
            'tokens'=>array_map(function ($section) {
                preg_match_all('/\[\[(\w+)\]\]/', $section['en'], $matches);
                return $matches[0];
            }, $template),
            'rules'=>$rules, 'rule_id'=>hash('sha256',json_encode([$document,$audience,$rules])),
            'rules_changed'=>isset($content['rules']) && $content['rules'] != $rules,
            'scheduled'=>$latest && $latest->effective_at > $now,
            'history'=>$history->map(fn($row)=>[
                'version'=>$row->version, 'effective_at'=>$row->effective_at.' UTC',
                'published_at'=>$row->created_at.' UTC','editor'=>$row->editor_id,'publisher'=>$row->publisher_id,
                'summary'=>Policy::summary(json_decode($row->content,true)['summary']), 'sections'=>Policy::englishSections(json_decode($row->snapshot,true)),
            ]),
        ]);
    }

    public function save(Request $request, string $document)
    {
        return $this->write($request, $document, false);
    }

    public function publish(Request $request, string $document)
    {
        return $this->write($request, $document, true);
    }

    private function write(Request $request, string $document, bool $publish)
    {
        $query = $this->query($request, $document);
        $user = $request->user();
        abort_if($publish && RoleGrantGuard::primaryTeamRole($user) !== 'super_admin', 403);
        $audience = $request->attributes->get('policy_target');
        $seed = $this->template($document,$audience);
        $fields = ['revision'=>'required|integer|min:0','rule_id'=>'required|string'];
        if ($publish) {
            $fields += ['effective_at'=>'nullable|date|after:now','confirmed'=>'accepted','reviewed'=>'accepted'];
        } else {
            $fields += ['summary'=>['nullable','string','max:500','not_regex:/\p{Arabic}/u'],'sections'=>'required|array:'.implode(',',array_keys($seed))];
            foreach ($seed as $key => $_) {
                $fields["sections.$key"] = 'required|array:en';
                $fields["sections.$key.en"] = ['present','nullable','string','max:15000','not_regex:/\p{Arabic}/u'];
            }
        }
        $input = $request->validate($fields);
        DB::transaction(function () use ($request,$document,$query,$user,$publish,$seed,$input,$audience) {
            $key = ['workspace'=>PolicyTargets::stream(app(PolicyAgreements::class)->workspace($request),$audience),
                'document'=>$document, 'version'=>0];
            $now = now('UTC');
            DB::table('platform_policies')->insertOrIgnore($key + ['created_at'=>$now,'updated_at'=>$now]);
            $draft = (clone $query)->where('version',0)->lockForUpdate()->first();
            $latest = (clone $query)->where('version','>',0)->orderByDesc('version')->first();
            $rules = $audience ? [] : Policy::rules($document);
            abort_if($draft->revision != $input['revision'] || hash('sha256',json_encode([$document,$audience,$rules])) !== $input['rule_id'],
                409, 'The draft or checkout rules changed. Reload before continuing.');
            abort_if($latest && $latest->effective_at > $now->toDateTimeString(), 409, 'A release is scheduled.');
            $changes = ['revision'=>$draft->revision+1,'updated_at'=>$now];
            if ($publish) {
                $content = json_decode($draft->content ?? 'null',true);
                abort_unless(!empty(trim($content['summary'] ?? '')) && $content['rules'] == $rules, 422, 'Save the reviewed draft and change summary first.');
                abort_unless(Policy::summary($content['summary']) === $content['summary'], 422, 'Save an English change summary first.');
                $content['sections'] = Policy::englishSections($content['sections']);
                $snapshot = Policy::resolve($content['sections'],$rules,$document,$seed);
                abort_if($latest && Policy::englishSections(json_decode($latest->snapshot,true)) === $snapshot, 422, 'No changes to publish.');
                DB::table('platform_policies')->insert([
                    'workspace'=>$draft->workspace,'document'=>$document,'version'=>($latest->version ?? 0)+1,
                    'revision'=>$draft->revision,'editor_id'=>$draft->editor_id,'publisher_id'=>$user->id,
                    'content'=>$draft->content,'snapshot'=>json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),
                    'effective_at'=>$request->date('effective_at')?->utc() ?? $now,
                    'created_at'=>$now,'updated_at'=>$now,
                ]);
                $content['summary'] = '';
            } else {
                foreach ($input['sections'] as $id => $text) {
                    $seed[$id]['en'] = $text['en'] ?? '';
                }
                $content = ['label'=>$audience['label'] ?? null, 'sections'=>$seed, 'summary'=>$input['summary'] ?? '', 'rules'=>$rules];
                $changes['editor_id'] = $user->id;
            }
            $changes['content'] = json_encode($content,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
            DB::table('platform_policies')->where('id',$draft->id)->update($changes);
        }, 3);
        return $this->editor($request, $document);
    }

    public function cleanup(Request $request, string $document)
    {
        abort_unless($request->hasHeader('X-Policy-Rehearsal') && RoleGrantGuard::primaryTeamRole($request->user()) === 'super_admin',403);
        $this->query($request,$document);
        $space = app(PolicyAgreements::class)->workspace($request);
        DB::table('platform_policies')->where('document',$document)
            ->where(fn ($q)=>$q->where('workspace',$space)->orWhere('workspace','like',$space.'/%'))->delete();
        return $this->reply([]);
    }
}
