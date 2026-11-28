<?php

namespace App\Support;

use App\Models\{AuditLog, Business};
use Illuminate\Support\Facades\DB;

class ComplimentaryPlanExpiry
{
    public static function expired(Business $business): bool
    {
        $values = $business->getAttributes();
        return ($values['plan_override'] ?? null) === 'premium'
            && !empty($values['plan_override_expires_on'])
            && substr($values['plan_override_expires_on'], 0, 10) < now()->toDateString();
    }

    /** Also runs on retrieval, so delayed scheduler execution cannot extend access. */
    public static function expire(Business $business): void
    {
        if (!self::expired($business)) return;
        DB::transaction(function () use ($business) {
            $row = DB::table('businesses')->where('id', $business->id)->lockForUpdate()->first();
            if ($row && $row->plan_override === 'premium' && $row->plan_override_expires_on
                && $row->plan_override_expires_on < now()->toDateString()) {
                DB::table('businesses')->where('id', $row->id)->update([
                    'plan' => 'free', 'plan_override' => null, 'plan_override_expires_on' => null,
                    'premium_since' => null, 'brand_whitelabel' => false, 'updated_at' => now(),
                ]);
                AuditLog::create(['action' => 'business.plan_expired', 'resource' => 'business',
                    'resource_id' => (string) $row->id, 'actor_id' => null, 'actor_email' => 'system',
                    'timestamp' => now(), 'details' => json_encode([
                        'before' => ['plan' => 'premium', 'expires_on' => $row->plan_override_expires_on],
                        'after' => ['plan' => 'free', 'override' => null],
                        'reason' => 'Complimentary Premium reached its expiry date.',
                    ])]);
            }
            if ($row) $business->setRawAttributes((array) DB::table('businesses')->where('id', $row->id)->first(), true);
        });
    }
}
