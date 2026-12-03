<?php

namespace App\Services;

use App\Models\ClassProgram;
use App\Models\ProviderMemberClass;

class MembershipListingSchedule
{
    /** Called inside the listing write transaction, with the parent row locked. */
    public function sync(ClassProgram $program, int $actorId): void
    {
        $today = now($program->venue?->timezone_override ?: config('app.timezone'))->toDateString();
        $existing = ProviderMemberClass::where('program_id', $program->id)
            ->where('from_listing', true)->where('active', true)->get()
            ->keyBy(fn ($row) => $row->weekdays[0].' '.substr($row->starts_at, 0, 5).' '.substr($row->ends_at, 0, 5));

        $slots = $program->is_draft || $program->status !== 'active' ? [] : ($program->listing_details['schedule'] ?? []);
        foreach ($slots as $slot) {
            $weekday = (int) $slot['weekday'] % 7;
            $key = $weekday.' '.$slot['start_time'].' '.$slot['end_time'];
            $row = $existing->pull($key);
            if (!$row) {
                $row = new ProviderMemberClass([
                    'program_id' => $program->id, 'from_listing' => true, 'starts_on' => $today, 'active' => true,
                    'weekdays' => [$weekday], 'starts_at' => $slot['start_time'], 'ends_at' => $slot['end_time'],
                    'created_by' => $actorId,
                ]);
            }
            $row->fill(['name' => mb_substr($program->name, 0, 120), 'coach' => mb_substr((string) $program->coach_name, 0, 120)]);
            if ($row->isDirty()) $row->save();
        }
        foreach ($existing as $row) {
            $row->update(['active' => false, 'ends_on' => $today, 'stopped_on' => $today]);
        }
    }
}
