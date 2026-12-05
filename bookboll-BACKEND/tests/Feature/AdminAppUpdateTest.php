<?php

/**
 * Forced and optional updates for the Bookboll Business app.
 *
 * The app asks GET /api/admin-app/version on launch and does what the answer
 * says; the answer comes from the "Mobile app updates" rows in `settings`,
 * edited on the admin panel's Settings page. Pinned here: the version
 * arithmetic, the three answers, the per-platform split, the off switch, and
 * that every row the migration seeds is one the admin page knows how to edit.
 */

use App\Livewire\Admin\Settings\Index as SettingsPage;
use App\Models\Setting;
use App\Models\User;
use App\Support\AdminAppUpdate;
use App\Support\SettingsRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function appUpdateSetting(string $key, ?string $value): void
{
    Setting::updateOrCreate(['key' => $key], ['value' => $value]);
}

function appUpdateAdmin(): User
{
    Role::findOrCreate('super_admin', 'web');

    $admin = User::factory()->create(['status' => User::ACTIVE]);
    $admin->assignRole('super_admin');

    return $admin->fresh();
}

function appUpdateDecision(string $platform, string $version): array
{
    return test()->getJson("/api/admin-app/version?platform={$platform}&version={$version}")
        ->assertOk()
        ->json('data.decision');
}

/* ---------------------------------------------------------------------------
 | Version arithmetic
 ---------------------------------------------------------------------------*/

it('compares dotted versions numerically, not as strings', function () {
    expect(AdminAppUpdate::compare('2.0.5', '2.1.0'))->toBeLessThan(0)
        ->and(AdminAppUpdate::compare('2.10.0', '2.9.9'))->toBeGreaterThan(0)
        ->and(AdminAppUpdate::compare('2.1', '2.1.0'))->toBe(0)
        ->and(AdminAppUpdate::compare('2.1.0.3', '2.1.0'))->toBeGreaterThan(0)
        ->and(AdminAppUpdate::compare('3.0.0', '2.99.99'))->toBeGreaterThan(0);
});

it('recognises a version string', function () {
    expect(AdminAppUpdate::isVersion('2.1.0'))->toBeTrue()
        ->and(AdminAppUpdate::isVersion('2.1'))->toBeTrue()
        ->and(AdminAppUpdate::isVersion('v2.1.0'))->toBeFalse()
        ->and(AdminAppUpdate::isVersion('abc'))->toBeFalse()
        ->and(AdminAppUpdate::isVersion(''))->toBeFalse();
});

/* ---------------------------------------------------------------------------
 | The seeded rows and the admin page
 ---------------------------------------------------------------------------*/

it('seeds every key and describes each one for the admin page', function () {
    foreach (AdminAppUpdate::keys() as $key) {
        expect(Setting::where('key', $key)->exists())->toBeTrue("{$key} is not seeded");
        expect(SettingsRegistry::isKnown($key))->toBeTrue("{$key} is not in SettingsRegistry");
        expect(SettingsRegistry::describe($key)['group'])->toBe('mobile_app', "{$key} is in the wrong group");
    }

    expect(SettingsRegistry::groups())->toHaveKey('mobile_app');
});

it('seeds blank minimums, so a fresh deploy forces nobody to update', function () {
    expect(Setting::where('key', 'admin_app_android_min_version')->value('value'))->toBe('')
        ->and(Setting::where('key', 'admin_app_ios_min_version')->value('value'))->toBe('')
        ->and(Setting::where('key', 'admin_app_updates_enabled')->value('value'))->toBe('1');

    expect(appUpdateDecision('android', '1.0.0')['update'])->toBe('none');
});

it('is edited from the admin panel, which refuses a version that is not one', function () {
    $admin = appUpdateAdmin();

    Livewire::actingAs($admin)
        ->test(SettingsPage::class)
        ->assertSee('Mobile app updates')
        ->assertSee('Android: minimum version')
        ->set('values.admin_app_android_min_version', 'latest')
        ->call('save')
        ->assertHasErrors(['values.admin_app_android_min_version']);

    expect(Setting::where('key', 'admin_app_android_min_version')->value('value'))->toBe('');

    Livewire::actingAs($admin)
        ->test(SettingsPage::class)
        ->set('values.admin_app_android_min_version', '2.1.0')
        ->set('values.admin_app_update_message', 'Please update to keep accepting bookings.')
        ->call('save')
        ->assertHasNoErrors();

    expect(Setting::where('key', 'admin_app_android_min_version')->value('value'))->toBe('2.1.0')
        ->and(appUpdateDecision('android', '2.0.5'))->toMatchArray([
            'update'  => 'required',
            'message' => 'Please update to keep accepting bookings.',
        ]);
});

/* ---------------------------------------------------------------------------
 | The three answers, with Android at minimum 2.1.0 and latest 2.1.3
 ---------------------------------------------------------------------------*/

describe('with an Android release configured', function () {
    beforeEach(function () {
        appUpdateSetting('admin_app_android_min_version', '2.1.0');
        appUpdateSetting('admin_app_android_latest_version', '2.1.3');
    });

it('requires an update below the minimum version', function () {
    $decision = appUpdateDecision('android', '2.0.5');

    expect($decision['update'])->toBe('required')
        ->and($decision['min_version'])->toBe('2.1.0')
        ->and($decision['latest_version'])->toBe('2.1.3')
        ->and($decision['store_url'])->toContain('play.google.com');
});

it('offers an optional update between the minimum and the latest', function () {
    expect(appUpdateDecision('android', '2.1.0')['update'])->toBe('optional')
        ->and(appUpdateDecision('android', '2.1.2')['update'])->toBe('optional');
});

it('asks nothing of the latest version or a newer one', function () {
    expect(appUpdateDecision('android', '2.1.3')['update'])->toBe('none')
        ->and(appUpdateDecision('android', '2.2.0')['update'])->toBe('none');
});

it('forces nothing while the minimum is blank', function () {
    appUpdateSetting('admin_app_android_min_version', '');

    expect(appUpdateDecision('android', '1.0.0')['update'])->toBe('optional');
});

it('keeps the two platforms apart', function () {
    // Android has a minimum; iOS, still in App Store review, has none yet.
    expect(appUpdateDecision('ios', '2.0.5')['update'])->toBe('none')
        ->and(appUpdateDecision('ios', '2.0.5')['store_url'])->toContain('apps.apple.com');

    appUpdateSetting('admin_app_ios_min_version', '3.0.0');

    expect(appUpdateDecision('ios', '2.0.5')['update'])->toBe('required')
        ->and(appUpdateDecision('android', '2.1.3')['update'])->toBe('none');
});

it('stays quiet while update prompts are switched off', function () {
    appUpdateSetting('admin_app_updates_enabled', '0');

    expect(appUpdateDecision('android', '1.0.0')['update'])->toBe('none');

    // Switched back on, the same build is told to update.
    appUpdateSetting('admin_app_updates_enabled', '1');

    expect(appUpdateDecision('android', '1.0.0')['update'])->toBe('required');
});

it('treats a version it cannot read as nothing to do rather than blocking the app', function () {
    expect(appUpdateDecision('android', 'unknown')['update'])->toBe('none');
});

/* ---------------------------------------------------------------------------
 | The endpoint itself
 ---------------------------------------------------------------------------*/

it('answers the settings alone when no build identifies itself', function () {
    $data = $this->getJson('/api/admin-app/version')->assertOk()->json('data');

    expect($data)->toHaveKeys(['enabled', 'message', 'android', 'ios'])
        ->and($data)->not->toHaveKey('decision')
        ->and($data['android']['min_version'])->toBe('2.1.0');
});

it('rejects a platform it does not know', function () {
    $this->getJson('/api/admin-app/version?platform=windows&version=2.0.5')->assertStatus(422);
});

it('needs no login', function () {
    $this->getJson('/api/admin-app/version?platform=android&version=2.0.5')->assertOk();
});
});
