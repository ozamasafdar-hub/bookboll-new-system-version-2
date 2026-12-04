<?php

namespace App\Support;

use App\Models\ProviderMember;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class MemberActivity
{
    public static function dashboard(Request $request, ProviderMember $member, string $action, array $details = []): void
    {
        $support = $request->attributes->get('business_support_actor');
        $actor = $support ?? $request->user();
        $details['attribution'] = [
            'name' => $actor->name,
            'role' => $actor->getRoleNames()->first(),
            'channel' => $support ? 'business_support' : (AccessScope::isPlatform($actor) ? 'platform_dashboard' : 'provider_dashboard'),
        ];
        DB::table('provider_member_activity')->insert([
            'member_id' => $member->id, 'actor_id' => $actor->id, 'action' => $action,
            'details' => json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }
}
