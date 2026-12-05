<?php

namespace App\Http\Controllers;

use App\Support\AdminAppUpdate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * GET /api/admin-app/version — may this build of the Bookboll Business app run?
 *
 * Public: the app asks before anyone has logged in, since a build that must
 * update should not get as far as the login form. With `platform` and
 * `version` the answer carries a `decision`; without them it is just the
 * settings, for anything that wants to show them.
 */
class AdminAppUpdateController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'platform' => ['nullable', 'string', Rule::in(AdminAppUpdate::PLATFORMS)],
            'version'  => ['nullable', 'string', 'max:32'],
        ]);

        $data = AdminAppUpdate::settings();

        if (! empty($validated['platform']) && ! empty($validated['version'])) {
            $data['decision'] = AdminAppUpdate::decide($validated['platform'], $validated['version'], $data);
        }

        return sendSuccess('App version info', $data, 200, false);
    }
}
