<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE businesses ALTER COLUMN status SET DEFAULT 'active'");
        }
        $this->activateUnreviewed();
    }

    public function activateUnreviewed(): void
    {
        // Both self-service and admin registrations used the pending default.
        // Preserve explicit moderation, both suspension markers and site visibility.
        DB::table('businesses')->where('status', 'pending')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('users')
                ->where('business_status', 'suspended')
                ->where(fn ($owner) => $owner->whereColumn('users.id', 'businesses.owner_id')
                    ->orWhereColumn('users.id', 'businesses.legacy_owner_id')))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('approval_decisions')
                ->where('entity_type', 'business')
                ->whereColumn('entity_id', 'businesses.id')
                ->where('decision', '!=', 'approved'))
            ->update(['status' => 'active']);
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE businesses ALTER COLUMN status SET DEFAULT 'pending'");
        }
        // Never reintroduce a review requirement for an already active provider.
    }
};
