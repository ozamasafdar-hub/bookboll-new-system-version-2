<?php

namespace App\Http\Controllers;

use App\Support\ProviderTaxAccess;
use App\Support\ProviderTaxAssignments;
use Illuminate\Validation\Rule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProviderTaxController extends Controller
{
    public function show(Request $request)
    {
        return $this->withSettings($request);
    }

    public function assignments(Request $request)
    {
        return $this->withSettings($request, assignments: true);
    }

    public function assign(Request $request)
    {
        return $this->withSettings($request, function ($groups, $default, $business, $catalog) use ($request) {
            $input = $request->validate([
                'type' => ['required', Rule::in(array_keys(ProviderTaxAssignments::TARGETS))],
                'id' => 'required|integer|min:1',
                'mode' => 'required|in:inherit,none,group',
                'group_id' => 'required_if:mode,group|prohibited_unless:mode,group|nullable|integer|min:1',
            ]);
            if ($input['mode'] === 'group' && !$groups->where('id', $input['group_id'])->where('active', true)->exists()) {
                throw ValidationException::withMessages(['group_id' => 'Choose an active tax group for this business.']);
            }
            $catalog->change($input);
            return $default;
        }, assignments: true);
    }

    public function preferences(Request $request)
    {
        return $this->withSettings($request, function ($groups) use ($request) {
            $id = $request->validate(['default_group_id' => 'present|nullable|integer|min:1'])['default_group_id'];
            if ($id !== null && !(clone $groups)->where('active', true)->where('id', $id)->exists()) {
                throw ValidationException::withMessages(['default_group_id' => 'Choose an active tax group.']);
            }
            return $id;
        });
    }

    public function save(Request $request, ?int $group = null)
    {
        return $this->withSettings($request, function ($groups, $default, $business) use ($request, $group) {
            if ($group !== null) {
                abort_unless((clone $groups)->where('id', $group)->exists(), 404);
            }
            $data = $request->validate([
                'name' => 'required|string|max:80',
                'registration_number' => 'nullable|string|max:64',
                'pricing' => 'required|in:inclusive,exclusive',
                'discount_basis' => 'sometimes|required|in:before,after',
                'effective_from' => 'required|date_format:Y-m-d',
                'active' => 'required|boolean',
                'components' => 'required|array|list|min:1|max:10',
                'components.*' => 'array:name,rate_bps',
                'components.*.name' => 'required|string|max:40|distinct:ignore_case',
                'components.*.rate_bps' => 'required|integer|between:0,10000',
            ], [
                'components.*.name.distinct' => 'Give each tax a different name.',
                'components.*.rate_bps.*' => 'Enter a rate from 0 to 100%.',
            ]);

            $duplicates = (clone $groups)->whereRaw('LOWER(name) = ?', [mb_strtolower($data['name'])]);
            if ($group !== null) {
                $duplicates->where('id', '!=', $group);
            }
            if ($duplicates->exists()) {
                throw ValidationException::withMessages(['name' => 'This group name is already in use.']);
            }
            if (!$data['active'] && $group !== null && $default === $group) {
                throw ValidationException::withMessages(['active' => 'Change the business default before pausing this group.']);
            }
            if (!$data['active'] && $group !== null) {
                (new ProviderTaxAssignments($business))->guardUnused($group);
            }
            if (array_sum(array_column($data['components'], 'rate_bps')) > 10000) {
                throw ValidationException::withMessages(['components' => 'Combined tax cannot exceed 100%.']);
            }
            $data['components'] = json_encode(array_map(fn ($part) => [
                'name' => $part['name'], 'rate_bps' => (int) $part['rate_bps'],
            ], $data['components']), JSON_THROW_ON_ERROR);
            $data['updated_at'] = now();
            if ($group === null) {
                $groups->insert($data + ['business_id' => $business, 'created_at' => now()]);
            } else {
                $groups->where('id', $group)->update($data);
            }
            return $default;
        });
    }

    public function remove(Request $request, int $group)
    {
        return $this->withSettings($request, function ($groups, $default, $business) use ($group) {
            if ($group === $default) {
                throw ValidationException::withMessages(['group' => 'Change the business default before deleting this group.']);
            }
            (new ProviderTaxAssignments($business))->guardUnused($group);
            abort_unless($groups->where('id', $group)->delete(), 404);
            return $default;
        });
    }

    private function businessId(Request $request): int
    {
        $id = ProviderTaxAccess::businessId($request->user());
        abort_unless($id, 403);
        return $id;
    }

    // Lock even the first save when there is no settings row yet. A stale
    // editor must not overwrite a newer change to the default or rates.
    private function withSettings(Request $request, ?callable $change = null, bool $assignments = false)
    {
        $business = $this->businessId($request);
        return DB::transaction(function () use ($business, $request, $change, $assignments) {
            abort_unless(DB::table('businesses')->where('id', $business)->lockForUpdate()->first(), 403);
            $settings = DB::table('provider_tax_settings')->where('business_id', $business)->first();
            $groups = DB::table('provider_tax_groups')->where('business_id', $business);
            $revision = (int) ($settings->revision ?? 0);
            $default = isset($settings->default_group_id) ? (int) $settings->default_group_id : null;
            $catalog = $assignments ? new ProviderTaxAssignments($business) : null;
            if ($change) {
                $input = $request->validate(['revision' => 'required|integer|min:0']);
                abort_if((int) $input['revision'] !== $revision, 409, 'Taxes changed. Reload before saving.');
                $default = $change(clone $groups, $default, $business, $catalog);
                DB::table('provider_tax_settings')->updateOrInsert(['business_id' => $business], [
                    'revision' => ++$revision, 'default_group_id' => $default, 'updated_by' => $request->user()->id,
                    'created_at' => $settings->created_at ?? now(), 'updated_at' => now(),
                ]);
            }
            $rows = $groups->orderBy('name')->get(['id', 'name', 'pricing', 'discount_basis', 'registration_number', 'components', 'active', 'effective_from']);
            foreach ($rows as $row) {
                $row->components = json_decode($row->components, true, flags: JSON_THROW_ON_ERROR);
                $row->active = (bool) $row->active;
            }
            $data = ['revision' => $revision, 'default_group_id' => $default, 'groups' => $rows, 'today' => now()->toDateString()];
            if ($catalog) {
                $data['assignments'] = $catalog->resolve($rows, $default, $data['today']);
            }
            return sendSuccess('Tax settings', $data);
        });
    }
}
