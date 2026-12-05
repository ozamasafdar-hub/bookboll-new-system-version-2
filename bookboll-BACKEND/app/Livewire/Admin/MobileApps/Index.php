<?php

namespace App\Livewire\Admin\MobileApps;

use App\Livewire\Admin\Concerns\RequiresSuperAdmin;
use App\Models\MobileAppInstallation;
use App\Models\OnesignalSubscription;
use App\Models\PersonalAccessToken;
use App\Models\Setting;
use App\Services\SettingService;
use App\Support\AdminAppUpdate;
use App\Support\MobileAppCatalog;
use App\Support\SettingsRegistry;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * One page for the two native apps.
 *
 * What it shows, per app: how many installations have signed in (and how many
 * of those recently), on which platforms and which versions; how many devices
 * can receive a push and whether that app's OneSignal credentials are even
 * configured; and how many API sessions are currently held by the app. All of
 * it already existed — in the adoption table, the OneSignal table, the
 * sessions page and the Settings page — but spread over four places, none of
 * them named after the apps.
 *
 * What it edits: the Business app's update policy (minimum and latest version
 * per platform, store links, the message). Same keys, same SettingService::put
 * path and same activity log as the Settings page, which keeps the group too —
 * this page is the front door, not a second source of truth. The customer app
 * has no server-side update policy yet, and the page says so rather than
 * pretending.
 *
 * Numbers are evidence, never guesses: an "installation" here is an account
 * that signed in from the app (see MobileAppAdoption), not a store download.
 */
#[Layout('layouts.admin')]
#[Title('Mobile Apps')]
class Index extends Component
{
    use RequiresSuperAdmin;

    /** "Active" means an authenticated call from the installation within this many days. */
    public const ACTIVE_DAYS = 30;

    /** Versions are counted over installations used within this window — older rows describe builds nobody runs. */
    public const VERSION_WINDOW_DAYS = 90;

    /** Most version rows listed per app. */
    public const VERSION_ROWS = 12;

    /** API sessions used within this many days count as "recent". */
    public const RECENT_SESSION_DAYS = 7;

    /** Business app update policy, key => form value (bool for the switch, string otherwise). */
    public array $policy = [];

    /** The same keys as last read from the database, to tell a real change from a touched field. */
    public array $policyOriginal = [];

    public string $previewPlatform = 'android';

    public string $previewVersion = '';

    public ?string $statusMessage = null;

    public ?string $errorMessage = null;

    public function mount(): void
    {
        $this->loadPolicy();
    }

    private function loadPolicy(): void
    {
        $rows = Setting::query()->whereIn('key', AdminAppUpdate::keys())->pluck('value', 'key');

        $this->policy = [];
        $this->policyOriginal = [];

        foreach (AdminAppUpdate::keys() as $key) {
            $definition = SettingsRegistry::describe($key);

            // The switch defaults to ON when the row is missing, exactly as
            // AdminAppUpdate reads it — a blank must not read as "paused".
            $value = $definition['input'] === 'boolean'
                ? (($rows[$key] ?? '1') !== '0')
                : (string) ($rows[$key] ?? '');

            $this->policy[$key] = $value;
            $this->policyOriginal[$key] = $value;
        }
    }

    /** @return array<string, mixed> only the keys whose value actually differs */
    private function changedPolicy(): array
    {
        $changed = [];

        foreach ($this->policy as $key => $value) {
            if (array_key_exists($key, $this->policyOriginal) && $value !== $this->policyOriginal[$key]) {
                $changed[$key] = $value;
            }
        }

        return $changed;
    }

    public function discardChanges(): void
    {
        $this->loadPolicy();
        $this->resetErrorBag();
        $this->statusMessage = 'Unsaved changes discarded.';
        $this->errorMessage = null;
    }

    public function save(SettingService $settings): void
    {
        $changed = $this->changedPolicy();

        if ($changed === []) {
            $this->errorMessage = 'Nothing to save — no values have changed.';
            $this->statusMessage = null;

            return;
        }

        $rules = [];
        $attributes = [];

        foreach (array_keys($changed) as $key) {
            $rules["policy.{$key}"] = SettingsRegistry::rulesFor($key);
            $attributes["policy.{$key}"] = SettingsRegistry::describe($key)['label'];
        }

        try {
            $this->validate($rules, [], $attributes);
        } catch (ValidationException $e) {
            $this->errorMessage = 'Some values could not be saved — see the fields marked below.';
            $this->statusMessage = null;

            throw $e;
        }

        $written = [];

        DB::transaction(function () use ($changed, $settings, &$written) {
            foreach ($changed as $key => $value) {
                $written += $settings->put($key, $value);
            }
        });

        activity('setting')
            ->causedBy(Auth::user())
            ->withProperties([
                'changed' => array_map(
                    fn ($key) => [
                        'key'  => $key,
                        'from' => $this->policyOriginal[$key] ?? null,
                        'to'   => $written[$key] ?? null,
                    ],
                    array_keys($written)
                ),
            ])
            ->log('Updated '.count($written).' Business app update setting(s) from the Mobile Apps page');

        $this->loadPolicy();

        $this->statusMessage = count($written) === 1
            ? 'Update policy saved.'
            : count($written).' update settings saved.';
        $this->errorMessage = null;
    }

    public function render()
    {
        // Read once: the version table and the preview both decide against the
        // SAVED policy, so an unsaved edit in the form never colours the numbers.
        $policySettings = AdminAppUpdate::settings();

        $apps = [];
        foreach (MobileAppCatalog::all() as $key => $app) {
            $apps[$key] = $app + $this->statsFor($app, $policySettings);
        }

        return view('livewire.admin.mobile-apps.index', [
            'apps'          => $apps,
            'policyFields'  => $this->policyFields(),
            'policyDirty'   => count($this->changedPolicy()),
            'preview'       => $this->preview($policySettings),
            'activeDays'    => self::ACTIVE_DAYS,
            'versionDays'   => self::VERSION_WINDOW_DAYS,
            'recentDays'    => self::RECENT_SESSION_DAYS,
        ]);
    }

    /**
     * @param  array<string, mixed>  $app
     * @param  array<string, mixed>  $policySettings
     * @return array<string, mixed>
     */
    private function statsFor(array $app, array $policySettings): array
    {
        $key = $app['key'];
        $activeSince = now()->subDays(self::ACTIVE_DAYS);

        $installs = MobileAppInstallation::query()
            ->where('app', $key)
            ->selectRaw('count(*) as total')
            ->selectRaw("sum(case when platform = 'ios' then 1 else 0 end) as ios")
            ->selectRaw("sum(case when platform = 'android' then 1 else 0 end) as android")
            ->selectRaw('sum(case when last_authenticated_use_at >= ? then 1 else 0 end) as active', [$activeSince])
            ->first();

        $versions = MobileAppInstallation::query()
            ->where('app', $key)
            ->where('last_authenticated_use_at', '>=', now()->subDays(self::VERSION_WINDOW_DAYS))
            ->selectRaw('platform, app_version, count(*) as installs')
            ->groupBy('platform', 'app_version')
            ->orderByDesc('installs')
            ->orderBy('platform')
            ->orderBy('app_version')
            ->limit(self::VERSION_ROWS)
            ->get()
            ->map(function ($row) use ($app, $policySettings) {
                $version = trim((string) $row->app_version);
                $verdict = null;

                if ($app['has_update_policy'] && $version !== '' && in_array($row->platform, AdminAppUpdate::PLATFORMS, true)) {
                    $verdict = AdminAppUpdate::decide($row->platform, $version, $policySettings)['update'];
                }

                return [
                    'platform' => $row->platform,
                    'version'  => $version !== '' ? $version : 'unknown',
                    'installs' => (int) $row->installs,
                    'update'   => $verdict,
                ];
            })
            ->all();

        $push = OnesignalSubscription::query()
            ->forApp($app['onesignal_app'])
            ->active()
            ->selectRaw('device_type, count(*) as devices')
            ->groupBy('device_type')
            ->pluck('devices', 'device_type')
            ->map(fn ($n) => (int) $n)
            ->all();

        $sessions = PersonalAccessToken::query()->fromSurface($app['surface']);

        return [
            'installs' => [
                'total'   => (int) ($installs->total ?? 0),
                'active'  => (int) ($installs->active ?? 0),
                'ios'     => (int) ($installs->ios ?? 0),
                'android' => (int) ($installs->android ?? 0),
            ],
            'versions' => $versions,
            'push' => [
                'configured' => MobileAppCatalog::pushConfigured($key),
                'total'      => array_sum($push),
                'by_device'  => $push,
            ],
            'sessions' => [
                'total'  => (clone $sessions)->count(),
                'recent' => (clone $sessions)->where('last_used_at', '>=', now()->subDays(self::RECENT_SESSION_DAYS))->count(),
            ],
            'store' => $app['has_update_policy']
                ? [
                    'android' => $policySettings['android']['store_url'] ?? null,
                    'ios'     => $policySettings['ios']['store_url'] ?? null,
                ]
                : [
                    'android' => $app['android_store_url'],
                    'ios'     => $app['ios_store_url'],
                ],
        ];
    }

    /** @return array<string, array<string, mixed>> key => registry definition, in policy order */
    private function policyFields(): array
    {
        $fields = [];

        foreach (AdminAppUpdate::keys() as $key) {
            $fields[$key] = SettingsRegistry::describe($key);
        }

        return $fields;
    }

    /**
     * What a Business app build on the typed version would be told, against
     * the SAVED policy. Null until the inputs make sense.
     *
     * @param  array<string, mixed>  $policySettings
     * @return array<string, mixed>|null
     */
    private function preview(array $policySettings): ?array
    {
        $version = trim($this->previewVersion);

        if ($version === '' || ! AdminAppUpdate::isVersion($version)) {
            return null;
        }

        if (! in_array($this->previewPlatform, AdminAppUpdate::PLATFORMS, true)) {
            return null;
        }

        return AdminAppUpdate::decide($this->previewPlatform, $version, $policySettings);
    }
}
