<?php

use App\Models\Business;
use App\Models\ClassProgram;
use App\Models\MembershipCollection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('returns customers to their membership account after online checkout', function (string $channel, string $expectedPath) {
    $front = 'https://bookboll-marketplace-preview.up.railway.app';
    config(['app.frontend_url' => $front]);
    $owner = User::factory()->create();
    $business = Business::create(['owner_id' => $owner->id, 'name' => 'Weekend Club', 'username' => 'weekend-club', 'status' => 'active']);
    $program = ClassProgram::create(['name' => 'Monthly training', 'owner_user_id' => (string) $owner->id, 'status' => 'active', 'currency' => 'QAR']);
    $order = MembershipCollection::create([
        'reference' => (string) Str::uuid(), 'business_id' => $business->id, 'program_id' => $program->id,
        'customer_id' => User::factory()->create()->id, 'channel' => $channel, 'status' => 'paid', 'title' => 'Monthly training',
        'currency' => 'QAR', 'amount_minor' => 6000, 'interval' => 'monthly',
    ]);

    $this->get('/api/membership-receipts/'.$order->reference)
        ->assertOk()->assertSee('Payment received')->assertSee('My memberships')
        ->assertSee('href="'.$front.$expectedPath.'"', false)->assertHeader('Referrer-Policy', 'no-referrer');
})->with([['marketplace','/my-memberships'], ['provider_site','/my-memberships?b=weekend-club']]);

it('only offers a resumable checkout for an open trusted Stripe link', function (string $status, string $url, bool $resumable) {
    $owner = User::factory()->create();
    $program = ClassProgram::create(['name' => 'Training pack', 'owner_user_id' => (string) $owner->id, 'status' => 'active', 'currency' => 'QAR']);
    $order = MembershipCollection::create([
        'program_id' => $program->id, 'channel' => 'marketplace',
        'reference' => (string) Str::uuid(), 'status' => $status, 'title' => 'Training pack',
        'currency' => 'QAR', 'amount_minor' => 10000, 'interval' => 'manual', 'url' => $url,
    ]);

    $response = $this->get('/api/membership-receipts/'.$order->reference.'?cancelled=1')->assertOk();
    if ($resumable) {
        $response->assertSee('Resume payment')->assertSee('Your payment was not completed')
            ->assertSee('href="/api/membership-pay/'.$order->reference.'"', false);
        $this->get('/api/membership-pay/'.$order->reference)->assertRedirect($url);
    } else {
        $response->assertDontSee('Resume payment');
    }
    expect(MembershipCollection::count())->toBe(1);
})->with([
    ['open', 'https://checkout.stripe.com/c/pay/cs_test_resume', true],
    ['paid', 'https://checkout.stripe.com/c/pay/cs_test_resume', false],
    ['expired', 'https://checkout.stripe.com/c/pay/cs_test_resume', false],
    ['open', 'https://untrusted.example/checkout', false],
    ['open', 'http://checkout.stripe.com/c/pay/cs_test_resume', false],
]);
