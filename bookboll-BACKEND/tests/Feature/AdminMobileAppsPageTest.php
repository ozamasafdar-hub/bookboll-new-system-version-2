<?php

/**
 * The admin panel's Mobile Apps page.
 *
 * One place for the two native apps. Pinned here: who may open it, that it is
 * in the sidebar, that its numbers come from the adoption, OneSignal and
 * sessions tables and are split by app, that versions are judged against the
 * saved Business app policy, and that editing that policy here writes the same
 * settings rows the Settings page does — with an activity log entry.
 */

use App\Livewire\Admin\MobileApps\Index as MobileAppsPage;
use App\Models\MobileAppInstallation;
use App\Models\OnesignalSubscription;
use App\Models\PersonalAccessToken;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    foreach (['super_admin', 'customer'] as $role) {
        Role::findOrCreate($role, 'web');
    }
});

function mobileAppsAdmin(): User
{
    $admin = User::factory()->create(['status' => User::ACTIVE, 'name' => 'Ops Admin']);
    $admin->assignRole('super_admin');

    return $admin->fresh();
}

function installationFor(User $user, string $app, string $platform, ?string $version, int $daysAgo = 1): MobileAppInstallation
{
    return MobileAppInstallation::create([
        'app'                        => $app,
        'installation_id'            => fake()->uuid(),
        'user_id'                    => $user->id,
        'platform'                   => $platform,
        'app_version'                => $version,
        'first_authenticated_use_at' => now()->subDays($daysAgo + 10),
        'last_authenticated_use_at'  => now()->subDays($daysAgo),
    ]);
}

function pushDeviceFor(User $user, string $app, string $platform, bool $active = true): OnesignalSubscription
{
    return OnesignalSubscription::create([
        'app'          => $app,
        'user_id'      => $user->id,
        'is_active'    => $active,
        'device_type'  => $platform,
        'device_info'  => ucfirst($platform).' device',
        'onesignal_id' => fake()->uuid(),
    ]);
}

function appSessionFor(User $user, string $surface, int $lastUsedDaysAgo = 0): PersonalAccessToken
{
    return PersonalAccessToken::forceCreate([
        'tokenable_type' => User::class,
        'tokenable_id'   => $user->id,
        'name'           => 'bookboll-customer-login-api-token',
        'token'          => hash('sha256', uniqid('tok', true)),
        'abilities'      => ['*'],
        'client_surface' => $surface,
        'last_used_at'   => now()->subDays($lastUsedDaysAgo),
    ]);
}

/* ---------------------------------------------------------------------------
 | Access and navigation
 --------------------------------------------------------------------------- */

it('is reachable only by a super admin', function () {
    $this->withoutVite();

    $this->actingAs(mobileAppsAdmin())
        ->get(route('mobile-apps.index'))
        ->assertOk()
        ->assertSeeLivewire(MobileAppsPage::class)
        ->assertSee('Mobile Apps')
        ->assertSee('Bookboll App')
        ->assertSee('Bookboll Business');

    $customer = User::factory()->create(['status' => User::ACTIVE]);
    $customer->assignRole('customer');

    $this->actingAs($customer)
        ->get(route('mobile-apps.index'))
        ->assertRedirect(route('login'));

    $this->actingAs($customer);
    Livewire::test(MobileAppsPage::class)->assertForbidden();
});

it('has its own entry in the admin sidebar', function () {
    $this->withoutVite();

    $this->actingAs(mobileAppsAdmin())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee(route('mobile-apps.index'))
        ->assertSee('Mobile Apps');
});

/* ---------------------------------------------------------------------------
 | Numbers, per app
 --------------------------------------------------------------------------- */

it('counts signed-in installations, push devices and API sessions per app', function () {
    $admin = mobileAppsAdmin();
    $alice = User::factory()->create();
    $bob = User::factory()->create();

    // Customer app: two recent installs, one stale (past the active window).
    installationFor($alice, 'customer', 'ios', '1.0.6');
    installationFor($bob, 'customer', 'android', '1.0.5');
    installationFor($bob, 'customer', 'ios', '1.0.3', daysAgo: 100);
    // Business app: one install.
    installationFor($alice, 'admin', 'android', '2.0.5');

    pushDeviceFor($alice, 'customer', 'ios');
    pushDeviceFor($bob, 'customer', 'android', active: false);
    pushDeviceFor($alice, 'admin', 'web');

    appSessionFor($alice, 'customer_mobile_app');
    appSessionFor($bob, 'customer_mobile_app', lastUsedDaysAgo: 30);
    appSessionFor($alice, 'admin_mobile_app');
    appSessionFor($bob, 'frontend-web');

    Livewire::actingAs($admin)
        ->test(MobileAppsPage::class)
        ->assertViewHas('apps', function (array $apps) {
            expect($apps['customer']['installs'])->toMatchArray(['total' => 3, 'active' => 2, 'ios' => 2, 'android' => 1])
                ->and($apps['customer']['push'])->toMatchArray(['total' => 1, 'by_device' => ['ios' => 1]])
                ->and($apps['customer']['sessions'])->toMatchArray(['total' => 2, 'recent' => 1])
                ->and($apps['admin']['installs'])->toMatchArray(['total' => 1, 'active' => 1, 'ios' => 0, 'android' => 1])
                ->and($apps['admin']['push'])->toMatchArray(['total' => 1, 'by_device' => ['web' => 1]])
                ->and($apps['admin']['sessions'])->toMatchArray(['total' => 1, 'recent' => 1]);

            return true;
        });
});

it('judges Business app versions in use against the saved policy, and leaves the customer app unjudged', function () {
    Setting::updateOrCreate(['key' => 'admin_app_android_min_version'], ['value' => '2.1.0']);
    Setting::updateOrCreate(['key' => 'admin_app_android_latest_version'], ['value' => '2.1.3']);

    $alice = User::factory()->create();
    $bob = User::factory()->create();
    $carol = User::factory()->create();

    installationFor($alice, 'admin', 'android', '2.0.5');
    installationFor($bob, 'admin', 'android', '2.1.1');
    installationFor($carol, 'admin', 'android', '2.1.3');
    // Beyond the version window: not listed.
    installationFor($carol, 'admin', 'ios', '1.9.0', daysAgo: 120);

    installationFor($alice, 'customer', 'ios', '1.0.6');

    Livewire::actingAs(mobileAppsAdmin())
        ->test(MobileAppsPage::class)
        ->assertViewHas('apps', function (array $apps) {
            $byVersion = collect($apps['admin']['versions'])->keyBy('version');

            expect($byVersion->keys()->all())->toEqualCanonicalizing(['2.0.5', '2.1.1', '2.1.3'])
                ->and($byVersion['2.0.5']['update'])->toBe('required')
                ->and($byVersion['2.1.1']['update'])->toBe('optional')
                ->and($byVersion['2.1.3']['update'])->toBe('none')
                ->and($apps['customer']['versions'][0]['update'])->toBeNull();

            return true;
        })
        ->assertSee('Update required')
        ->assertSee('Update offered')
        ->assertSee('Up to date');
});

/* ---------------------------------------------------------------------------
 | Update policy
 --------------------------------------------------------------------------- */

it('saves the Business app update policy through the settings rows and records it', function () {
    $admin = mobileAppsAdmin();

    Livewire::actingAs($admin)
        ->test(MobileAppsPage::class)
        ->assertSee('Android: minimum version')
        ->set('policy.admin_app_android_min_version', 'latest')
        ->call('save')
        ->assertHasErrors(['policy.admin_app_android_min_version']);

    expect(Setting::where('key', 'admin_app_android_min_version')->value('value'))->toBe('');

    Livewire::actingAs($admin)
        ->test(MobileAppsPage::class)
        ->set('policy.admin_app_android_min_version', '2.1.0')
        ->set('policy.admin_app_update_message', 'Please update to keep accepting bookings.')
        ->set('policy.admin_app_updates_enabled', false)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('3 update settings saved.');

    expect(Setting::where('key', 'admin_app_android_min_version')->value('value'))->toBe('2.1.0')
        ->and(Setting::where('key', 'admin_app_update_message')->value('value'))->toBe('Please update to keep accepting bookings.')
        ->and(Setting::where('key', 'admin_app_updates_enabled')->value('value'))->toBe('0');

    $entry = Activity::query()->where('log_name', 'setting')->latest('id')->first();

    expect($entry)->not->toBeNull()
        ->and($entry->causer_id)->toBe($admin->id)
        ->and($entry->description)->toContain('Mobile Apps')
        ->and(collect($entry->properties['changed'])->pluck('key')->all())
            ->toEqualCanonicalizing(['admin_app_android_min_version', 'admin_app_update_message', 'admin_app_updates_enabled']);
});

it('refuses to save when nothing changed, and can discard edits', function () {
    Livewire::actingAs(mobileAppsAdmin())
        ->test(MobileAppsPage::class)
        ->call('save')
        ->assertSee('Nothing to save')
        ->set('policy.admin_app_ios_latest_version', '3.0.0')
        ->call('discardChanges')
        ->assertSet('policy.admin_app_ios_latest_version', '')
        ->assertSee('Unsaved changes discarded.');

    expect(Setting::where('key', 'admin_app_ios_latest_version')->value('value'))->toBe('');
});

it('previews what a build would be told by the saved policy', function () {
    Setting::updateOrCreate(['key' => 'admin_app_android_min_version'], ['value' => '2.1.0']);
    Setting::updateOrCreate(['key' => 'admin_app_android_latest_version'], ['value' => '2.1.3']);

    Livewire::actingAs(mobileAppsAdmin())
        ->test(MobileAppsPage::class)
        ->set('previewPlatform', 'android')
        ->set('previewVersion', '2.0.5')
        ->assertViewHas('preview', fn ($p) => $p['update'] === 'required')
        ->set('previewVersion', '2.1.3')
        ->assertViewHas('preview', fn ($p) => $p['update'] === 'none')
        ->set('previewVersion', 'latest')
        ->assertViewHas('preview', null)
        ->assertSee('digits and dots only');
});
