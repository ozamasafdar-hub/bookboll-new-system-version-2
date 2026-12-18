<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Provider configuration only. Resolve the current hierarchy without copying rates onto children. */
final class ProviderTaxAssignments
{
    public const TARGETS = [
        'venues' => 'venue_id', 'listings' => 'listing_id',
        'memberships' => 'program_id', 'addons' => 'addon_link_id',
    ];

    private array $catalog = [];

    public function __construct(private readonly int $business)
    {
        $owner = BusinessMembershipSync::ownerUserIdForBusiness($business);
        $venues = DB::table('venues')
            ->where(fn ($q) => $q->whereNull('operator_type')->orWhere('operator_type', 'provider'))
            ->where(function ($q) use ($owner) {
                $q->where('business_id', $this->business);
                if ($owner && BusinessMembershipSync::businessIdForOwner($owner) === $this->business) {
                    $q->orWhere(fn ($legacy) => $legacy->whereNull('business_id')->where('owner_user_id', $owner));
                }
            })->orderBy('name')->get(['id', 'name'])->keyBy('id');
        foreach ($venues as $venue) {
            $this->item('venues', $venue);
        }

        $listings = DB::table('listings')->whereIn('venue_id', $venues->keys())
            ->orderBy('name')->get(['id', 'name', 'venue_id'])->keyBy('id');
        foreach ($listings as $listing) {
            $this->item('listings', $listing, 'venues', $listing->venue_id);
        }

        // Explicit operators take precedence over legacy owners and the physical location.
        $programs = DB::table('class_programs')
            ->where(fn ($q) => $q->where('operator_type', 'provider')->where('operating_business_id', $business))
            ->orWhere(function ($q) use ($venues, $owner) {
                $q->whereNull('operator_type')->where(function ($scope) use ($venues, $owner) {
                    $scope->whereIn('venue_id', $venues->keys());
                    if ($owner && BusinessMembershipSync::businessIdForOwner($owner) === $this->business) {
                        $scope->orWhere(fn ($legacy) => $legacy->whereNull('venue_id')
                            ->whereRaw('COALESCE(NULLIF(mapped_owner_user_id, 0), owner_user_id) = ?', [(string) $owner]));
                    }
                });
            })->orderBy('name')->get(['id', 'name', 'venue_id']);
        foreach ($programs as $program) {
            $this->item('memberships', $program, 'venues', $venues->has($program->venue_id) ? $program->venue_id : null);
        }

        // The add-on catalog is shared. Only the listing connection belongs to this provider.
        $links = DB::table('add_on_listing as link')->join('add_ons as a', 'a.id', '=', 'link.add_on_id')
            ->whereIn('link.listing_id', $listings->keys())->orderBy('a.name')
            ->get(['link.id', 'link.listing_id', 'a.name', 'link.add_on_id']);
        foreach ($links as $link) {
            $this->item('addons', $link, 'listings', $link->listing_id);
        }
    }

    private function item(string $type, object $item, ?string $parent = null, ?int $parentId = null): void
    {
        $this->catalog[$type][$item->id] = [
            'id' => (int) $item->id, 'name' => $item->name,
            'parent' => $parentId ? $parent : null, 'parent_id' => $parentId,
        ];
    }

    private function overrides()
    {
        return DB::table('provider_tax_assignments')->where('business_id', $this->business);
    }

    public function change(array $input): void
    {
        $type = $input['type'];
        $id = (int) $input['id'];
        abort_unless(isset($this->catalog[$type][$id]), 404);
        $key = ['business_id' => $this->business, self::TARGETS[$type] => $id];
        $table = DB::table('provider_tax_assignments');
        if ($input['mode'] === 'inherit') {
            $table->where($key)->delete();
            return;
        }
        $table->updateOrInsert($key, fn ($exists) => [
            'group_id' => $input['mode'] === 'group' ? $input['group_id'] : null,
            'updated_at' => now(), ...($exists ? [] : ['created_at' => now()]),
        ]);
    }

    public function guardUnused(int $group): void
    {
        foreach ($this->overrides()->where('group_id', $group)->get() as $row) {
            foreach (self::TARGETS as $type => $key) {
                if (isset($this->catalog[$type][$row->$key])) {
                    throw ValidationException::withMessages(['group' => 'Remove this group’s overrides in Assignments first.']);
                }
            }
            // A transferred venue and its children are no longer managed by the old business.
            $this->overrides()->where('id', $row->id)->delete();
        }
    }

    public function resolve(Collection $groups, ?int $default, string $date): array
    {
        $active = $groups->filter(fn ($g) => $g->active && $g->effective_from <= $date)->keyBy('id');
        $base = ['effective_id' => $active->has($default) ? $default : null, 'source' => 'business'];
        $overrides = [];
        foreach ($this->overrides()->get() as $row) {
            foreach (self::TARGETS as $type => $key) {
                if ($row->$key !== null) {
                    $overrides[$type][$row->$key] = $row->group_id === null ? 'none' : (int) $row->group_id;
                }
            }
        }

        $result = [];
        foreach (self::TARGETS as $type => $key) {
            $result[$type] = [];
            foreach ($this->catalog[$type] ?? [] as $id => $item) {
                $parent = $result[$item['parent']][$item['parent_id']] ?? $base;
                $choice = $overrides[$type][$id] ?? 'inherit';
                $override = $choice === 'none' || $active->has($choice);
                $result[$type][$id] = $item + [
                    'choice' => $choice,
                    'effective_id' => $override ? ($choice === 'none' ? null : $choice) : $parent['effective_id'],
                    'source' => $override ? $type : $parent['source'],
                ];
            }
        }
        return array_map('array_values', $result);
    }
}
