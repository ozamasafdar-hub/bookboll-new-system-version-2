<?php

use App\Models\Business;
use App\Models\BusinessMembership;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

// One preview signup made just before automatic site publication was deployed.
// Never infer consent to publish from a draft flag alone.
return new class extends Migration
{
    public function up(): void
    {
        if (!config('preview.workspace') || DB::connection()->getDatabaseName() !== 'bookboll_preview') {
            return;
        }

        DB::transaction(function () {
            $site = Business::query()->whereKey(8278)
                ->where('owner_id', 53157)->where('legacy_owner_id', 53157)
                ->where('brand_subdomain', '34354365346')->whereColumn('username', 'brand_subdomain')
                ->whereNull('created_by')->whereNull('idempotency_key')
                ->where('status', Business::STATUS_PENDING)->where('brand_enabled', false)
                ->lockForUpdate()->first();

            if (!$site || !BusinessMembership::query()->where([
                'business_id' => $site->id, 'user_id' => $site->owner_id, 'created_by' => $site->owner_id,
                'role' => BusinessMembership::ROLE_OWNER, 'status' => BusinessMembership::STATUS_ACTIVE,
            ])->exists()) {
                return;
            }

            $history = Activity::query()->where('subject_type', $site->getMorphClass())
                ->where('subject_id', $site->id)->where('log_name', 'business')
                ->get(['event', 'properties']);
            if (!$history->contains('event', 'created')) {
                return;
            }
            foreach ($history as $entry) {
                $value = data_get($entry->properties, 'attributes.brand_enabled');
                if ($value || data_get($entry->properties, 'old.brand_enabled') !== null
                    || ($entry->event !== 'created' && $value !== null)) {
                    return;
                }
            }

            $site->forceFill(['brand_enabled' => true])->save();
        });
    }

    public function down(): void
    {
        // Preserve subsequent choices made by the provider.
    }
};
