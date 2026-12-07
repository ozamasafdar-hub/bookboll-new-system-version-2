<?php
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
uses(RefreshDatabase::class);

it('rejects copied credentials and financial writes in preview mode', function () {
    config(['preview.enabled'=>true,'preview.admin_email'=>'preview-admin@bookboll.com']);
    $this->postJson('/api/login',['email'=>'copied-user@example.com','password'=>'anything'])->assertForbidden();
    $this->getJson('/api/admin/payments/dashboard?report_version=2')->assertUnauthorized();
    $copied=User::factory()->create();
    $this->actingAs($copied,'sanctum')->getJson('/api/admin/payments/dashboard?report_version=2')->assertUnauthorized();
    $preview=User::factory()->create(['email'=>'preview-admin@bookboll.com']);
    $this->actingAs($preview,'sanctum')->postJson('/api/admin/venues/1/transfers',[])->assertForbidden();
});

it('opens customer browsing but refuses copied dashboard accounts and real integrations in the workspace', function () {
    $copied = User::factory()->create(['email'=>'copied@example.com']);
    config(['preview.enabled'=>true,'preview.workspace'=>true]);
    $this->postJson('/api/login',['email'=>$copied->email,'password'=>'password'])->assertForbidden();
    $this->postJson('/api/register',['email'=>$copied->email])->assertStatus(422)->assertJsonValidationErrors(['name','phone','password']);
    $this->postJson('/api/admin-app/register',['email'=>$copied->email])->assertUnauthorized();
    $this->getJson('/api/business/countries')->assertOk();
    $this->postJson('/api/customer/payments/create-checkout-session')->assertStatus(409);
    $this->postJson('/api/admin/notifications/email')->assertStatus(409);
    $this->actingAs($copied,'sanctum')->getJson('/api/me')->assertOk();
    $this->actingAs($copied,'sanctum')->getJson('/api/admin/payments/dashboard?report_version=2')->assertForbidden();
    $new = User::factory()->create();
    expect((bool)$new->workspace_access)->toBeTrue();
    $this->actingAs($new,'sanctum')->getJson('/api/me')->assertOk();
});

it('supplies a real one-time code for new workspace signup without enabling copied identities', function () {
    config(['preview.enabled'=>true,'preview.workspace'=>true]);
    \Illuminate\Support\Facades\Mail::fake();
    $res = $this->postJson('/api/business/email/send-otp',['email'=>'qa-workspace@example.com'])->assertOk();
    $code = $res->json('data.workspace_code');
    expect($code)->toMatch('/^\d{6}$/');
    $this->postJson('/api/business/email/verify-otp',['email'=>'qa-workspace@example.com','otp'=>$code])
        ->assertOk()->assertJsonStructure(['data'=>['email_verification_token']]);
});

it('lets existing customers sign in with any email domain without a workspace flag', function (string $email) {
    $this->seed(\Database\Seeders\LoyaltyTierTableSeeder::class);
    \Spatie\Permission\Models\Role::findOrCreate('customer', 'web');
    $customer = User::factory()->create(['email'=>$email, 'status'=>User::ACTIVE, 'password'=>'qa-customer-password']);
    $customer->assignRole('customer');
    $customer->forceFill(['workspace_access'=>false])->save();
    config(['preview.enabled'=>true, 'preview.workspace'=>true]);

    $this->postJson('/api/customer/login',['email'=>$email,'password'=>'wrong-password'])
        ->assertJsonPath('success',false);
    expect($customer->tokens()->count())->toBe(0);
    $this->postJson('/api/customer/login',['email'=>$email,'password'=>'qa-customer-password'])
        ->assertOk()->assertJsonPath('success',true)->assertJsonStructure(['data'=>['token']]);
    $this->actingAs($customer,'sanctum')->getJson('/api/customer/profile')->assertOk();
    $this->postJson('/api/customer/preferences',['notifications'=>['marketing_emails'=>false]])->assertOk();
    $this->getJson('/api/marketplace/my-online-memberships')->assertOk();
    // Legacy storefront routes must reach their ordinary validation as well;
    // otherwise login succeeds but choosing a booking time or promo is blocked.
    $this->getJson('/api/fetch-time-slots')->assertStatus(422)->assertJsonValidationErrors(['listing_id','date']);
    $this->postJson('/api/lock-slot',[])->assertStatus(422)->assertJsonValidationErrors(['listing_id','date','start_time','end_time']);
    $this->postJson('/api/promocodes/apply',[])->assertStatus(422)->assertJsonValidationErrors(['promocode','order_amount']);
    $this->getJson('/api/admin/payments/dashboard?report_version=2')->assertForbidden();
    expect((bool)$customer->fresh()->workspace_access)->toBeFalse();
    $customer->update(['status'=>User::BLOCKED]);
    $this->postJson('/api/customer/login',['email'=>$email,'password'=>'qa-customer-password'])->assertJsonPath('success',false);
})->with(['preview-customer@yopmail.com', 'preview-customer@example.org']);

it('allows normal customer signup from marketplace and provider sites without domain restrictions', function (string $origin, string $email) {
    config(['preview.enabled'=>true,'preview.workspace'=>true]);
    $this->seed(\Database\Seeders\LoyaltyTierTableSeeder::class);
    \Spatie\Permission\Models\Role::findOrCreate('customer', 'web');
    \Illuminate\Support\Facades\Mail::fake();
    $this->withHeader('Origin',$origin)->postJson('/api/register',[
        'name'=>'Preview customer','email'=>$email,'phone'=>'+97455001234',
        'password'=>'qa-new-customer-password','password_confirmation'=>'qa-new-customer-password',
    ])->assertOk()->assertJsonPath('success',true)->assertJsonStructure(['data'=>['token']]);
    $customer=User::where('email',$email)->firstOrFail();
    expect($customer->getRoleNames()->all())->toBe(['customer']);
})->with([
    ['https://bookboll-marketplace-preview.up.railway.app','new-preview@yopmail.com'],
    ['https://provider.bookboll.com','new-preview@example.org'],
]);
