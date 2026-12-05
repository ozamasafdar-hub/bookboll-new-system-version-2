<?php

/**
 * Manual membership subscriber payments (readmeAlamgir §11).
 *
 * "Supply a secure customer-scoped saved-payment-method picker... Validate
 * payment-method ownership and subscription/customer/provider scope on the
 * server. Do not accept arbitrary token text as sufficient authorization."
 *
 * The scope half turned out to matter more than the picker: these actions
 * loaded a subscription by bare id with no business check at all, so a
 * provider could charge or cancel another business's subscriber.
 */

use App\Models\ClassProgram;
use App\Models\ClassSubscription;
use App\Models\PaymentMethod;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    foreach (['super_admin', 'provider_admin'] as $r) {
        Role::findOrCreate($r, 'web');
    }
});

function provider(): User
{
    $u = User::factory()->create(['status' => User::ACTIVE]);
    $u->assignRole('provider_admin');

    return $u->fresh();
}

/** A programme owned by $owner, with one subscriber. */
function subscriptionOf(User $owner, ?User $customer = null): ClassSubscription
{
    $customer ??= User::factory()->create();
    $program = ClassProgram::create([
        'name' => 'Padel Club', 'status' => 'active', 'owner_user_id' => $owner->id,
        'mapped_owner_user_id' => $owner->id, 'price' => 100, 'currency' => 'QAR',
    ]);

    return ClassSubscription::create([
        'uuid' => (string) Str::uuid(), 'program_id' => $program->id,
        'customer_id' => $customer->uuid, 'status' => 'active',
        'monthly_amount' => 100, 'currency' => 'QAR',
    ]);
}

it('keeps retired subscriber payment routes closed without changing subscriptions or exposing saved cards', function (string $role, string $action) {
    \Illuminate\Support\Facades\Http::preventStrayRequests();
    $actor=User::factory()->create(['status'=>User::ACTIVE]);$actor->assignRole($role);
    $owner=provider();$sub=subscriptionOf($owner);
    $card=PaymentMethod::create(['user_id'=>User::where('uuid',$sub->customer_id)->value('id'),
        'brand'=>'visa','last_four'=>'4242','exp_month'=>12,'exp_year'=>2030,'stripe_payment_method_id'=>'pm_RETIRED_SECRET']);
    $path='/api/admin/subscriptions/dashboard/'.($action==='bulk-cancel'?'bulk-cancel':$sub->id.'/'.$action);
    $response=$action==='payment-methods' ? $this->actingAs($actor)->getJson($path)
        : $this->actingAs($actor)->postJson($path,['ids'=>[$sub->id],'payment_method_id'=>$card->id]);
    $response->assertStatus(410);
    expect($response->getContent())->not->toContain('pm_RETIRED_SECRET')
        ->and($sub->fresh()->status)->toBe('active');
})->with(['super_admin','provider_admin'])->with(['payment-methods','charge','cancel','pause','bulk-cancel']);
