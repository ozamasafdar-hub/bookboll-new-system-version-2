<?php

/**
 * The admin panel's Settings page, and the Stripe rows removed from `settings`.
 *
 * Two things are pinned here. First, that secrets cannot leave through the
 * settings API: the `encrypted` flag never encrypted anything, so a live Stripe
 * key sat in plaintext and GET /api/admin/settings handed it to every dashboard
 * role. Second, that the page can edit any key — including one the registry has
 * never heard of — and that the keys it must not edit stay untouched.
 */

use App\Livewire\Admin\Settings\Index as SettingsPage;
use App\Models\Setting;
use App\Models\User;
use App\Services\SettingService;
use App\Support\SettingsRegistry;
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

function settingsAdmin(): User
{
    $admin = User::factory()->create(['status' => User::ACTIVE]);
    $admin->assignRole('super_admin');

    return $admin->fresh();
}

/**
 * Upsert, not insert: a migration seeds the brand/platform defaults, so these
 * keys already exist in a freshly migrated database.
 */
function putSetting(string $key, ?string $value, string $type = 'string', bool $encrypted = false): Setting
{
    $setting = Setting::firstOrNew(['key' => $key]);

    $setting->forceFill([
        'value' => $value,
        'type' => $type,
        'encrypted' => $encrypted,
    ])->save();

    return $setting->refresh();
}

/* ---------------------------------------------------------------------------
 | Secrets must not leave through the API
 ---------------------------------------------------------------------------*/

it('withholds encrypted-flagged settings from the settings API', function () {
    putSetting('brand_name', 'Bookboll');
    putSetting('some_secret', 'sk_live_do_not_leak', 'string', encrypted: true);

    $payload = app(SettingService::class)->all()->getData(true);

    expect($payload['data']['settings'])->toHaveKey('brand_name')
        ->and($payload['data']['settings'])->not->toHaveKey('some_secret');
});

it('leaves no stripe credential rows behind', function () {
    // The migration removed them; nothing should recreate them.
    expect(Setting::whereIn('key', [
        'stripe_secret_key',
        'stripe_webhook_secret',
        'stripe_publishable_key',
    ])->count())->toBe(0);
});

/* ---------------------------------------------------------------------------
 | Access
 ---------------------------------------------------------------------------*/

it('is reachable only by a super admin', function () {
    $this->withoutVite();
    $customer = User::factory()->create(['status' => User::ACTIVE]);
    $customer->assignRole('customer');

    $this->actingAs($customer)->get(route('platform-settings.index'))->assertRedirect();
    $this->get(route('platform-settings.index'))->assertRedirect(route('login'));
    $this->actingAs(settingsAdmin())->get(route('platform-settings.index'))->assertOk();
});

it('does not collide with the settings API route name', function () {
    expect(route('platform-settings.index'))->toContain('/admin/settings-000009')
        ->and(route('settings.index'))->toContain('/api/admin/settings');
});

/* ---------------------------------------------------------------------------
 | Editing
 ---------------------------------------------------------------------------*/

it('saves a changed value and leaves the others alone', function () {
    putSetting('brand_name', 'Bookboll');
    putSetting('brand_tagline', 'Book your game');

    Livewire::actingAs(settingsAdmin())
        ->test(SettingsPage::class)
        ->set('values.brand_name', 'Bookboll Sports')
        ->call('save')
        ->assertSet('errorMessage', null);

    expect(Setting::where('key', 'brand_name')->value('value'))->toBe('Bookboll Sports')
        ->and(Setting::where('key', 'brand_tagline')->value('value'))->toBe('Book your game');
});

it('refuses to save when nothing has changed', function () {
    putSetting('brand_name', 'Bookboll');

    Livewire::actingAs(settingsAdmin())
        ->test(SettingsPage::class)
        ->call('save')
        ->assertSet('statusMessage', null)
        ->assertSee('no values have changed');
});

it('validates against the registry instead of writing a bad value', function () {
    putSetting('cancellation_hours', '48', 'integer');

    Livewire::actingAs(settingsAdmin())
        ->test(SettingsPage::class)
        ->set('values.cancellation_hours', 'not-a-number')
        ->call('save')
        ->assertHasErrors(['values.cancellation_hours']);

    expect(Setting::where('key', 'cancellation_hours')->value('value'))->toBe('48');
});

it('keeps the slot lock in step with the checkout hold', function () {
    putSetting('booking_hold_minutes', '10', 'integer');
    putSetting('default_bookings_slot_lock_time', '10', 'integer');

    Livewire::actingAs(settingsAdmin())
        ->test(SettingsPage::class)
        ->set('values.booking_hold_minutes', '25')
        ->call('save');

    expect(Setting::where('key', 'booking_hold_minutes')->value('value'))->toBe('25')
        // Written by SettingService::put(), the shared path, not by the page.
        ->and(Setting::where('key', 'default_bookings_slot_lock_time')->value('value'))->toBe('25');
});

it('never writes a read-only setting, even if the form value is tampered with', function () {
    putSetting('stripe_catalog_prices', '{"product:premium":"prod_ABC"}');

    Livewire::actingAs(settingsAdmin())
        ->test(SettingsPage::class)
        ->set('values.stripe_catalog_prices', '{"hacked":true}')
        ->call('save')
        ->assertSee('no values have changed');

    expect(Setting::where('key', 'stripe_catalog_prices')->value('value'))->toBe('{"product:premium":"prod_ABC"}');
});

it('stores booleans as 1 and 0', function () {
    putSetting('loyalty', '1', 'boolean');

    Livewire::actingAs(settingsAdmin())
        ->test(SettingsPage::class)
        ->set('values.loyalty', false)
        ->call('save');

    expect(Setting::where('key', 'loyalty')->value('value'))->toBe('0');
});

it('uppercases the currency code', function () {
    putSetting('platform_default_currency', 'AED');

    Livewire::actingAs(settingsAdmin())
        ->test(SettingsPage::class)
        ->set('values.platform_default_currency', 'qar')
        ->call('save');

    expect(Setting::where('key', 'platform_default_currency')->value('value'))->toBe('QAR');
});

it('discards unsaved edits on request', function () {
    putSetting('brand_name', 'Bookboll');

    Livewire::actingAs(settingsAdmin())
        ->test(SettingsPage::class)
        ->set('values.brand_name', 'Something else')
        ->call('discardChanges')
        ->assertSet('values.brand_name', 'Bookboll');

    expect(Setting::where('key', 'brand_name')->value('value'))->toBe('Bookboll');
});

it('records what changed in the activity log', function () {
    $admin = settingsAdmin();
    putSetting('brand_name', 'Bookboll');

    Livewire::actingAs($admin)
        ->test(SettingsPage::class)
        ->set('values.brand_name', 'Bookboll Sports')
        ->call('save');

    $entry = Activity::query()
        ->where('log_name', 'setting')
        ->where('description', 'like', 'Updated%admin panel')
        ->latest('id')
        ->first();

    expect($entry)->not->toBeNull()
        ->and($entry->causer_id)->toBe($admin->id)
        ->and($entry->properties['changed'][0]['from'])->toBe('Bookboll')
        ->and($entry->properties['changed'][0]['to'])->toBe('Bookboll Sports');
});

/* ---------------------------------------------------------------------------
 | The catch-all: a key the registry has never heard of
 ---------------------------------------------------------------------------*/

it('shows and edits a key the registry does not describe', function () {
    putSetting('a_brand_new_key', 'hello', 'string');

    expect(SettingsRegistry::isKnown('a_brand_new_key'))->toBeFalse();

    Livewire::actingAs(settingsAdmin())
        ->test(SettingsPage::class)
        // Rendered in "Other" with a humanised label rather than hidden.
        ->assertSee('A brand new key')
        ->set('values.a_brand_new_key', 'goodbye')
        ->call('save');

    expect(Setting::where('key', 'a_brand_new_key')->value('value'))->toBe('goodbye');
});

it('picks the control for an undescribed key from its stored type', function () {
    expect(SettingsRegistry::describe('unknown_a', 'boolean')['input'])->toBe('boolean')
        ->and(SettingsRegistry::describe('unknown_b', 'integer')['input'])->toBe('number')
        ->and(SettingsRegistry::describe('unknown_c', 'text')['input'])->toBe('textarea')
        ->and(SettingsRegistry::describe('unknown_d', null)['input'])->toBe('text')
        ->and(SettingsRegistry::describe('unknown_e', 'boolean')['group'])->toBe('other');
});

it('filters by section and by search', function () {
    putSetting('brand_name', 'Bookboll');
    putSetting('cancellation_hours', '48', 'integer');

    $page = Livewire::actingAs(settingsAdmin())->test(SettingsPage::class);

    // Branding shows brand_name but not a booking-rule key.
    $page->set('group', 'branding')
        ->assertSee('brand_name')
        ->assertDontSee('cancellation_hours');

    $page->set('group', 'booking')
        ->assertSee('cancellation_hours')
        ->assertDontSee('brand_name');

    $page->set('group', '')->set('q', 'cancellation_hours')
        ->assertSee('cancellation_hours')
        ->assertDontSee('brand_name');

    $page->set('q', 'nothing-matches-this')->assertViewHas('totalShown', 0);
});


it('publishes only customer policy fields and uses the published hold for a real slot', function () {
    $pool = courtPool(2, ['court' => ['max' => 1]]);
    putSetting('unrelated_private_setting', 'private value', 'string', true);

    $this->actingAs(settingsAdmin(), 'sanctum')->postJson('/api/admin/settings', [
        ['key' => 'booking_hold_minutes', 'value' => '23'],
        ['key' => 'deposit_payment_timeout_minutes', 'value' => '17'],
        ['key' => 'payment_timeout_grace_minutes', 'value' => '3'],
        ['key' => 'cancellation_hours', 'value' => '0'],
        ['key' => 'noshow_policy', 'value' => 'Call reception if you will miss your session.'],
        ['key' => 'trial_cancel_policy', 'value' => 'Check the trial end date in your membership.'],
        ['key' => 'membership_checkout_notice', 'value' => 'Review your payment dates.'],
        ['key' => 'event_join_notice', 'value' => 'Check the start time.'],
        ['key' => 'event_hold_minutes', 'value' => '26'],
    ])->assertOk()->assertJsonPath('success', true);

    $this->getJson('/api/marketplace/booking-policies')->assertExactJson([
        'success' => true, 'message' => 'Booking policies', 'data' => [
            'booking_hold_minutes' => 23, 'deposit_payment_timeout_minutes' => 17,
            'membership_checkout_notice' => 'Review your payment dates.',
            'event_join_notice' => 'Check the start time.',
            'event_hold_minutes' => 26, 'event_credit_hours' => 48,
            'cancellation_hours' => 0, 'noshow_policy' => 'Call reception if you will miss your session.',
            'trial_cancel_policy' => 'Check the trial end date in your membership.',
        ],
    ]);
    $this->freezeSecond();
    $expiry = $this->postJson('/api/lock-slot', [
        'listing_id' => $pool['listings']['court']->id, 'date' => $pool['date'],
        'start_time' => '20:00', 'end_time' => '20:30',
    ])->assertOk()->assertJsonPath('success', true)->json('data.locked_until');
    expect(\Carbon\Carbon::parse($expiry)->timestamp)->toBe(now()->addMinutes(23)->timestamp);
    $expiry = $this->postJson('/api/lock-slot', [
        'listing_id' => $pool['listings']['court']->id, 'date' => $pool['date'], 'hold_purpose' => 'event',
        'start_time' => '20:00', 'end_time' => '20:30',
    ])->assertOk()->assertJsonPath('success', true)->json('data.locked_until');
    expect(\Carbon\Carbon::parse($expiry)->timestamp)->toBe(now()->addMinutes(26)->timestamp);
});

it('rejects invalid policy updates without publishing part of a batch', function () {
    putSetting('booking_hold_minutes', '14', 'integer');
    putSetting('default_bookings_slot_lock_time', '14', 'integer');
    $this->actingAs(settingsAdmin(), 'sanctum')->postJson('/api/admin/settings', [
        ['key' => 'booking_hold_minutes', 'value' => '30'],
        ['key' => 'payment_timeout_grace_minutes', 'value' => '-1'],
    ])->assertUnprocessable();
    $this->getJson('/api/marketplace/booking-policies')->assertJsonPath('data.booking_hold_minutes', 14);
});

it('shows legacy lock timing and suppresses obsolete stock notices on anonymous storefronts', function () {
    putSetting('default_bookings_slot_lock_time', '12', 'integer');
    foreach (\App\Support\BookingPolicies::ORIGINAL_NOTICES as $key => $text) {
        putSetting($key, $text, 'text');
    }
    $this->getJson('/api/marketplace/booking-policies?brand_slug=academy')
        ->assertOk()->assertJsonPath('data.booking_hold_minutes', 12)
        ->assertJsonPath('data.noshow_policy', '')->assertJsonPath('data.trial_cancel_policy', '');
});

it('separates editable platform rules from plan, host and staff details', function () {
    putSetting('payment_timeout_grace_minutes','8','integer');
    $this->actingAs(settingsAdmin(),'sanctum')->getJson('/api/admin/service-rules')
        ->assertOk()->assertJsonPath('data.can_edit',true)
        ->assertJsonPath('data.rules.payment_timeout_grace_minutes',8)
        ->assertJsonPath('data.rules.event_credit_hours',\App\Services\EventJoinPaymentService::CREDIT_HOURS);
    $this->postJson('/api/admin/settings/event_credit_hours',['value'=>'1'])->assertForbidden();
    $this->postJson('/api/admin/settings',[
        ['key'=>'event_join_notice','value'=>'Not saved'],
        ['key'=>'event_hold_minutes','value'=>'0'],
    ])->assertUnprocessable();
    $this->postJson('/api/admin/settings/membership_checkout_notice',['value'=>str_repeat('x',501)])->assertUnprocessable();
    $this->postJson('/api/admin/settings/event_join_notice',['value'=>'تعليمات'])->assertUnprocessable();
    $this->getJson('/api/marketplace/booking-policies?brand_slug=academy')
        ->assertJsonPath('data.event_join_notice','')->assertJsonPath('data.event_hold_minutes',20)
        ->assertJsonMissingPath('data.payment_timeout_grace_minutes');
});

it('shows published rules without permitting changes through either settings endpoint', function ($role) {
    Role::findOrCreate($role,'web');
    $user=User::factory()->create(['status'=>User::ACTIVE])->assignRole($role);
    if ($role === 'provider_admin') {
        $business = \App\Models\Business::create(['name'=>'Rules provider','username'=>'rules-provider',
            'owner_id'=>$user->id,'plan'=>'free','status'=>'active']);
        \App\Models\BusinessMembership::create(['business_id'=>$business->id,'user_id'=>$user->id,
            'role'=>'owner','scope'=>'all','status'=>'active']);
    }
    putSetting('payment_timeout_grace_minutes','3','integer');
    $this->actingAs($user,'sanctum')->getJson('/api/admin/service-rules')
        ->assertOk()->assertJsonPath('data.can_edit',false)->assertJsonMissingPath('data.rules.payment_timeout_grace_minutes')
        ->assertJsonPath('data.rules',\App\Support\BookingPolicies::published());
    $this->getJson('/api/admin/settings')->assertJsonMissingPath('data.settings.payment_timeout_grace_minutes');
    $this->postJson('/api/admin/settings',[['key'=>'event_hold_minutes','value'=>'1']])->assertForbidden();
    $this->postJson('/api/admin/settings/membership_checkout_notice',['value'=>'Denied'])->assertForbidden();
    $this->postJson('/api/admin/settings/DEFAULT_BOOKINGS_SLOT_LOCK_TIME',['value'=>'12'])->assertForbidden();
})->with(['provider_admin','country_admin','platform_viewer']);

it('keeps a provider without a business out of service rules', function () {
    Role::findOrCreate('provider_admin', 'web');
    $user = User::factory()->create(['status'=>User::ACTIVE])->assignRole('provider_admin');
    $this->actingAs($user,'sanctum')->getJson('/api/admin/service-rules')->assertForbidden();
});
