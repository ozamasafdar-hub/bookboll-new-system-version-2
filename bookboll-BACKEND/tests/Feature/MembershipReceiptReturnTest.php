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
