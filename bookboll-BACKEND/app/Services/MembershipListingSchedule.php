<?php

namespace App\Services;

use App\Models\ClassProgram;
use App\Models\ProviderMemberClass;
use App\Support\PrepaidMembershipAccess;
use Carbon\CarbonImmutable;

class MembershipListingSchedule
{
    /** Called inside the listing write transaction, with the parent row locked. */
    public function sync(ClassProgram $program, int $actorId): void
    {
        $today = now($program->venue?->timezone_override ?: config('app.timezone'))->toDateString();
        $existing = ProviderMemberClass::where('program_id', $program->id)
            ->where('from_listing', true)->where('active', true)->get()->keyBy('id');

        $terms = $program->is_draft || $program->status !== 'active' ? [] : ($program->listing_details ?? []);
        $fixed = PrepaidMembershipAccess::fixed($terms);
        foreach (array_merge($terms['schedule'] ?? [], $terms['dated_sessions'] ?? []) as $slot) {
            $date = $slot['date'] ?? null;
            $weekday = $date ? CarbonImmutable::parse($date)->dayOfWeek : (int) $slot['weekday'] % 7;
            $start = $date ?? ($fixed ? $terms['term_starts_on'] : null);
            $end = $date ?? ($fixed ? $terms['term_ends_on'] : null);
            $row = $existing->first(function ($row) use ($slot, $weekday, $start, $end) {
                if ($row->weekdays !== [$weekday] || substr($row->starts_at,0,5) !== $slot['start_time'] || substr($row->ends_at,0,5) !== $slot['end_time']) return false;
                if (!$end) return !$row->ends_on;
                if ($start === $end || $row->starts_on === $row->ends_on) return $row->starts_on === $start && $row->ends_on === $end;
                // Keep occurrence overrides and attendance on the same class when a term is extended.
                return $row->ends_on && $row->starts_on <= $end && $row->ends_on >= $start;
            });
            if (!$row) {
                $row = new ProviderMemberClass([
                    'program_id' => $program->id, 'from_listing' => true, 'active' => true,
                    'weekdays' => [$weekday], 'starts_at' => $slot['start_time'], 'ends_at' => $slot['end_time'],
                    'created_by' => $actorId,
                ]);
            } else {
                $existing->forget($row->id);
            }
            $row->starts_on = $start ?? $row->starts_on ?? $today;
            $row->ends_on = $end;
            $row->fill(['name' => mb_substr($program->name, 0, 120), 'coach' => mb_substr((string) $program->coach_name, 0, 120)]);
            if ($row->isDirty()) $row->save();
        }
        foreach ($existing as $row) {
            $row->update(['active' => false, 'ends_on' => min($row->ends_on ?: $today, $today), 'stopped_on' => $today]);
        }
    }
}
