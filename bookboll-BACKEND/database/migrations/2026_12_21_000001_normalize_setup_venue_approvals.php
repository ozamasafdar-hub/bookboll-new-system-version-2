<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Guided setup first sent an unrequested pending flag on 21 Dec 2026.
        // Limit this correction to owner-created venues with no review history.
        // Use a single conditional update without changing timestamps or notifying staff.
        DB::table('venues')
            ->where('created_at', '>=', '2026-12-21 13:52:22') // 6c692dfe, application time (Qatar)
            ->where('approval_status', 'pending')
            ->where('status', 'active')
            ->where('eligibility_status', 'eligible')
            ->whereColumn('created_by', 'owner_user_id')
            ->where(fn ($query) => $query->whereNull('operator_type')->orWhere('operator_type', 'provider'))
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('businesses')
                ->whereColumn('businesses.id', 'venues.business_id')
                ->whereIn('businesses.status', ['pending', 'active']))
            ->whereNull('submitted_at')
            ->whereNull('submitted_by_name')
            ->whereNull('previous_snapshot')
            ->whereNull('admin_note')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('approval_decisions')
                ->where('entity_type', 'venue')
                ->whereColumn('entity_id', 'venues.id'))
            ->update(['approval_status' => 'approved']);
    }

    public function down(): void
    {
        // A rollback cannot distinguish a corrected setup flag from a later staff decision.
    }
};
