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

    public function status(Request $request, string $document): array
    {
        $workspace = $this->workspace($request);
        $subject = $this->subject($request->user(),$document);
        $current = $this->current($workspace,$document);
        $history = DB::table('policy_agreements as a')->join('platform_policies as p','p.id','=','a.policy_id')
            ->where('p.workspace',$workspace)->where('p.document',$document)->where('a.subject_id',$subject['id'])
            ->orderByDesc('p.version')->get(['p.version','a.accepted_at','a.locale','a.role','a.surface']);
        $last = $history->first()?->version ?? 0;
        $pending = $current && $current->version > $last;
        $changes = $pending ? $this->versions($workspace,$document)
            ->whereBetween('version',[$last+1,$current->version])->orderByDesc('version')
            ->get(['version','content'])->map(fn($row)=>[
                'version'=>$row->version,'summary'=>PlatformPolicies::summary(json_decode($row->content,true)['summary']),
            ]) : [];
        return [
            'subject'=>$subject, 'user_id'=>$request->user()->id, 'document'=>$document,
            'current'=>$current, 'pending'=>$pending, 'changes'=>$changes, 'history'=>$history,
        ];
    }

    public function accept(Request $request, string $document, array $data): void
    {
        $workspace = $this->workspace($request);
        DB::transaction(function () use ($workspace,$document,$request,$data) {
            $user = $request->user();
            $current = $this->current($workspace,$document,true);
            $subject = $this->subject($user,$document,true);
            abort_unless($subject['can_sign'],403);
            abort_unless($current && $current->id == $data['policy_id'] && $subject['id'] == $data['subject_id']
                && $user->id == $data['user_id'],409,'The policy or account changed. Review it again.');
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
