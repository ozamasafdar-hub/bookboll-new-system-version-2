<?php

namespace App\Services;

use App\Models\{Business, User};
use App\Support\{AccessScope, BusinessOwnership, PlatformPolicies, RoleGrantGuard};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PolicyAgreements
{
    public function workspace(Request $request): string
    {
        if (!$request->hasHeader('X-Policy-Rehearsal')) return 'main';
        $id = $request->header('X-Policy-Rehearsal');
        abort_unless(config('preview.workspace') && preg_match('/^[a-f0-9]{32}$/D', $id), 403);
        return 'test-'.$id;
    }

    private function versions(string $workspace, string $document)
    {
        return DB::table('platform_policies')->where(compact('workspace','document'));
    }

    public function current(string $workspace, string $document, bool $lock = false): ?object
    {
        $versions = $this->versions($workspace, $document);
        if ($lock) {
            // The publisher locks the same draft while installing a new version.
            (clone $versions)->where('version',0)->sharedLock()->first();
        }
        return $versions->where('version','>',0)->where('effective_at','<=',now('UTC'))
            ->orderByDesc('version')->first(['id','version','effective_at']);
    }

    public function subject(User $user, string $document, bool $lock = false): array
    {
        if ($document === 'customer') {
            return ['id'=>$user->id, 'business'=>null, 'can_sign'=>true, 'role'=>'customer'];
        }
        abort_unless($document === 'provider' && AccessScope::isProviderScoped($user)
            && !AccessScope::isPlatform($user) && $user->status === User::ACTIVE,403);
        $businessId = AccessScope::businessId($user);
        $business = Business::query()->when($lock,fn($q)=>$q->lockForUpdate())->find($businessId);
        abort_unless($business,403);
        $membership = $user->businessMemberships()->where('business_id',$businessId)
            ->when($lock,fn($q)=>$q->lockForUpdate())->first();
        abort_if($membership ? !$membership->isActive() : $user->businessMemberships()->exists(),403);
        return [
            'id'=>$business->id, 'business'=>$business->name,
            'can_sign'=>$user->hasRole('provider_admin') && BusinessOwnership::owns($user,$business)
                && $business->status !== Business::STATUS_SUSPENDED,
            'role'=>$membership?->role ?? RoleGrantGuard::primaryTeamRole($user),
        ];
    }

    public function pending(object $release, int $subject): bool
    {
        return !DB::table('policy_agreements')->where(['policy_id'=>$release->id,'subject_id'=>$subject])->exists();
    }

    public function required(Request $request, string $workspace, string $document, int $subject, bool $lock = false): ?object
    {
        $global = $this->current($workspace,$document,$lock);
        if ($global && $this->pending($global,$subject)) return $global;
        return PolicyTargets::outstanding($request,$workspace,$document,$subject,$lock);
    }

    public function status(Request $request, string $document, bool $check = false): array
    {
        $workspace = $this->workspace($request);
        $subject = $this->subject($request->user(),$document);
        $required = $this->required($request,$workspace,$document,$subject['id']);
        $current = $required ?? $this->current($workspace,$document);
        if ($check) return ['policy_id'=>$current?->id, 'pending'=>(bool)$required];

        $history = DB::table('policy_agreements as a')->join('platform_policies as p','p.id','=','a.policy_id')
            ->where(fn ($q) => $q->where('p.workspace',$workspace)->orWhere('p.workspace','like',$workspace.'/%'))
            ->when(!$subject['can_sign'],fn ($q) => $q->where('p.workspace','not like',$workspace.'/fees/%'))
            ->where('p.document',$document)->where('a.subject_id',$subject['id'])
            ->orderByDesc('a.id')->get(['p.id','p.workspace','p.version','a.accepted_at','a.locale','a.role','a.surface']);
        $last = $history->where('workspace',$workspace)->max('version') ?? 0;
        $private = $history->where('workspace','!=',$workspace);
        $labels = DB::table('platform_policies')->whereIn('id',$private->pluck('id'))->pluck('content','id');
        foreach ($history as $item) {
            if ($item->workspace !== $workspace) $item->label = json_decode($labels[$item->id],true)['label'];
            unset($item->workspace);
        }
        $changes = [];
        if ($required && isset($required->scope)) {
            $summary = $required->scope === 'fees' && !$subject['can_sign']
                ? 'Only the owner can review changes to commission rates.'
                : json_decode(DB::table('platform_policies')->where('id',$required->id)->value('content'),true)['summary'];
            $changes[] = ['version'=>$required->version,'summary'=>$summary];
        } elseif ($required) {
            // Cached clients always read changes[0] when a signature is required.
            $changes = $this->versions($workspace,$document)
                ->whereBetween('version',[$last+1,$current->version])->orderByDesc('version')
                ->get(['version','content'])->map(fn($row)=>[
                    'version'=>$row->version,'summary'=>PlatformPolicies::summary(json_decode($row->content,true)['summary']),
                ]);
        }
        return [
            'subject'=>$subject, 'user_id'=>$request->user()->id, 'document'=>$document,
            'previous_version'=>(int)$last,
            'current'=>$current, 'pending'=>(bool)$required, 'changes'=>$changes, 'history'=>$history,
        ];
    }

    public function copy(Request $request, string $document, int $id): array
    {
        $status = $this->status($request,$document);
        $current = $status['current'];
        $allowed = $status['pending'] && $current->id === $id
            && (($current->scope ?? '') !== 'fees' || $status['subject']['can_sign']);
        abort_unless($allowed || $status['history']->contains('id',$id),404);
        $release = DB::table('platform_policies')->find($id);
        return ['release'=>['version'=>$release->version,'effective_at'=>$release->effective_at.' UTC',
            'sections'=>PlatformPolicies::englishSections(json_decode($release->snapshot,true))]];
    }

    public function accept(Request $request, string $document, array $data): void
    {
        $workspace = $this->workspace($request);
        DB::transaction(function () use ($workspace,$document,$request,$data) {
            $user = $request->user();
            $subject = $this->subject($user,$document,true);
            abort_unless($subject['can_sign'],403);
            abort_unless($subject['id'] == $data['subject_id'] && $user->id == $data['user_id'],409);
            $current = $this->required($request,$workspace,$document,$subject['id'],true);
            if (!$current || $current->id != $data['policy_id']) {
                // Retry of a decision already committed on another device.
                $prior = DB::table('policy_agreements as a')->join('platform_policies as p','p.id','=','a.policy_id')
                    ->where('a.policy_id',$data['policy_id'])->where('a.subject_id',$subject['id'])
                    ->where('p.document',$document)->where(fn ($q)=>$q->where('p.workspace',$workspace)
                        ->orWhere('p.workspace','like',$workspace.'/%'))->exists();
                abort_unless($prior && !$current,409,'The policy or account changed. Review it again.');
                return;
            }
            // Concurrent submissions preserve the first signer's identity and time.
            DB::table('policy_agreements')->upsert([[
                'policy_id'=>$current->id, 'subject_id'=>$subject['id'], 'user_id'=>$user->id,
                'business_id'=>$document==='provider' ? $subject['id'] : null,
                'role'=>$subject['role'], 'locale'=>$data['locale'], 'surface'=>$data['surface'],
                'accepted_at'=>now('UTC'),
            ]],['policy_id','subject_id'],['policy_id']);
        },3);
    }
}
