<?php

use App\Models\{User, Business, BusinessMembership};
use App\Support\Capabilities;
use App\Support\CheckoutTax;
use App\Support\SaleTax;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function taxActor(string $role = 'provider_admin', array $permissions = [], string $scope = 'all'): User
{
    $user = User::factory()->create(['status' => 'active', 'custom_permissions' => $permissions]);
    $user->assignRole(Role::findOrCreate($role, 'web'));
    $business = Business::create(['name' => 'Tax QA', 'username' => uniqid('tax-'), 'owner_id' => $user->id,
        'legacy_owner_id' => $user->id, 'status' => 'active']);
    BusinessMembership::create(['business_id' => $business->id, 'user_id' => $user->id,
        'role' => $role === 'provider_admin' ? 'owner' : $role, 'status' => 'active', 'scope' => $scope, 'version' => 1]);
    Sanctum::actingAs($user->fresh());
    return $user;
}

beforeEach(function () {
    config(['preview.workspace' => true]);
    $this->url = '/api/business/settings/taxes';
    $this->group = ['name' => 'Standard', 'pricing' => 'inclusive', 'registration_number' => 'AB-123',
        'components' => [['name' => 'State', 'rate_bps' => 525], ['name' => 'Local', 'rate_bps' => 125]],
        'active' => true, 'revision' => 0, 'effective_from' => '2027-01-01'];
});

it('starts without a default, stores exact rates and guards default and stale edits', function () {
    taxActor();
    $this->getJson('/api/business/settings')->assertJsonPath('data.can_manage_taxes', true);
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.groups', [])->assertJsonPath('data.default_group_id', null);
    $path = $this->url.'/groups';
    $id = $this->postJson($path, $this->group)->assertOk()->assertJsonPath('data.groups.0.components.0.rate_bps', 525)
        ->assertJsonPath('data.groups.0.registration_number', 'AB-123')->json('data.groups.0.id');
    $this->putJson("$path/$id", $this->group)->assertStatus(409);
    $this->postJson($path, ['revision' => 1, 'name' => 'standard'] + $this->group)->assertStatus(422);
    $this->putJson($this->url, ['revision' => 1, 'default_group_id' => $id])->assertOk();
    $this->deleteJson("$path/$id", ['revision' => 2])->assertStatus(422);
    $this->putJson("$path/$id", ['revision' => 2, 'active' => false] + $this->group)->assertStatus(422);
    $this->putJson($this->url, ['revision' => 2, 'default_group_id' => null])->assertOk();
    $this->putJson("$path/$id", ['revision' => 3, 'active' => false, 'pricing' => 'exclusive',
        'components' => [['name' => 'Zero', 'rate_bps' => 0]]] + $this->group)->assertOk()->assertJsonPath('data.groups.0.active', false);
    $this->putJson($this->url, ['revision' => 4, 'default_group_id' => $id])->assertStatus(422);
    $this->deleteJson("$path/$id", ['revision' => 4])->assertOk()->assertJsonPath('data.groups', []);
});

it('checks permissions and entire business scope on the server', function () {
    $grant = ['grant' => [Capabilities::MANAGE_TAXES]];
    foreach (['facility_admin', 'provider_supervisor', 'staff'] as $role) {
        taxActor($role);
        $this->getJson($this->url)->assertForbidden();
        taxActor($role, $grant);
        $this->postJson($this->url.'/groups', $this->group)->assertOk();
    }
    foreach ([['staff', $grant, 'selected'], ['provider_viewer', $grant, 'all'],
        ['provider_admin', ['revoke' => [Capabilities::MANAGE_TAXES]], 'all']] as $args) {
        taxActor(...$args);
        $this->getJson($this->url)->assertForbidden();
        $this->postJson($this->url.'/groups', $this->group)->assertForbidden();
    }
});

it('isolates groups and rejects malformed rates and duplicate components', function () {
    taxActor();
    $path = $this->url.'/groups';
    $id = $this->postJson($path, $this->group)->assertOk()->json('data.groups.0.id');
    taxActor();
    $this->getJson($this->url)->assertJsonPath('data.groups', []);
    $this->putJson("$path/$id", $this->group)->assertNotFound();
    $this->deleteJson("$path/$id", ['revision' => 0])->assertNotFound();
    $this->putJson($this->url, ['revision' => 0, 'default_group_id' => $id])->assertStatus(422);
    foreach ([-1, 1.5, 10001, 9999] as $value) {
        $this->group['components'][0]['rate_bps'] = $value;
        $this->postJson($path, $this->group)->assertStatus(422);
    }
    $this->group['components'][0] = ['name' => 'LOCAL', 'rate_bps' => 0];
    $this->postJson($path, $this->group)->assertStatus(422);
});

function taxCatalog(User $owner): array
{
    $business = BusinessMembership::where('user_id', $owner->id)->value('business_id');
    $venue = \App\Models\Venue::forceCreate(['name' => 'Courts', 'business_id' => $business, 'owner_user_id' => $owner->id]);
    $listing = \App\Models\Listing::forceCreate(['name' => 'Court', 'venue_id' => $venue->id, 'base_price' => 100,
        'slot_duration' => 60, 'capacity' => 4, 'payment_options' => []]);
    $program = \App\Models\ClassProgram::forceCreate(['name' => 'Training', 'venue_id' => $venue->id, 'owner_user_id' => $owner->id]);
    $addon = \App\Models\AddOn::forceCreate(['name' => 'Racket', 'price' => 5]);
    $link = DB::table('add_on_listing')->insertGetId(['listing_id' => $listing->id, 'add_on_id' => $addon->id]);
    return ['venues' => $venue->id, 'listings' => $listing->id, 'memberships' => $program->id, 'addons' => $link];
}

it('resolves venue, program, listing and shared extras dynamically and protects assigned groups', function () {
    $targets = taxCatalog(taxActor());
    $url = $this->url.'/assignments';
    $create = ['effective_from' => '2020-01-01'] + $this->group;
    $id = $this->postJson($this->url.'/groups', $create)->assertOk()->json('data.groups.0.id');
    $other = $this->postJson($this->url.'/groups', ['revision' => 1, 'name' => 'Local'] + $create)->assertOk()->json('data.groups.0.id');
    $this->putJson($this->url, ['revision' => 2, 'default_group_id' => $id])->assertOk();
    $r = $this->getJson($url)->assertOk();
    foreach ($targets as $type => $key) {
        $r->assertJsonPath("data.assignments.$type.0.effective_id", $id)->assertJsonPath("data.assignments.$type.0.source", 'business');
    }
    $set = fn ($type, $choice, $rev) => $this->putJson($url, [
        'revision' => $rev, 'type' => $type, 'id' => $targets[$type],
        'mode' => is_int($choice) ? 'group' : $choice, 'group_id' => is_int($choice) ? $choice : null,
    ]);
    $set('venues', $other, 3)->assertOk()->assertJsonPath('data.assignments.memberships.0.effective_id', $other)
        ->assertJsonPath('data.assignments.addons.0.source', 'venues');
    $set('listings', 'none', 4)->assertOk()->assertJsonPath('data.assignments.addons.0.effective_id', null)
        ->assertJsonPath('data.assignments.addons.0.source', 'listings');
    $set('addons', $id, 5)->assertOk()->assertJsonPath('data.assignments.addons.0.effective_id', $id);
    $set('memberships', 'none', 6)->assertOk()->assertJsonPath('data.assignments.memberships.0.effective_id', null);
    $set('venues', 'inherit', 6)->assertStatus(409);
    $this->deleteJson($this->url.'/groups/'.$other, ['revision' => 7])->assertStatus(422);
    $this->putJson($this->url.'/groups/'.$other, ['revision' => 7, 'active' => false, 'name' => 'Local'] + $create)->assertStatus(422);
    $set('listings', 'inherit', 7)->assertOk()->assertJsonPath('data.assignments.addons.0.source', 'addons');
    $set('addons', 'inherit', 8)->assertOk()->assertJsonPath('data.assignments.addons.0.effective_id', $other);
    $set('venues', 'inherit', 9)->assertOk()->assertJsonPath('data.assignments.addons.0.effective_id', $id)
        ->assertJsonPath('data.assignments.memberships.0.effective_id', null);
    $set('memberships', 'inherit', 10)->assertOk();
    $this->assertDatabaseCount('provider_tax_assignments', 0);
    $this->assertDatabaseHas('listings', ['id' => $targets['listings'], 'base_price' => 100]);
});

it('prevents foreign and paused assignments and keeps a scheduled override on its parent until the start date', function () {
    $foreign = taxCatalog(taxActor());
    $targets = taxCatalog(taxActor());
    $url = $this->url.'/assignments';
    $group = $this->postJson($this->url.'/groups', ['effective_from' => now()->addDay()->toDateString()] + $this->group)
        ->assertOk()->json('data.groups.0.id');
    $this->postJson($this->url.'/groups', ['active' => false, 'revision' => 1, 'name' => 'Paused'] + $this->group)->assertOk();
    $paused = DB::table('provider_tax_groups')->where('name', 'Paused')->value('id');
    $data = ['mode' => 'group', 'group_id' => $group, 'revision' => 2];
    foreach ($foreign as $type => $id) {
        $this->putJson($url, compact('type', 'id') + $data)->assertNotFound();
    }
    $target = ['type' => 'venues', 'id' => $targets['venues']];
    $this->putJson($url, ['group_id' => $paused] + $target + $data)->assertStatus(422);
    $this->putJson($url, $target + $data)->assertOk()->assertJsonPath('data.assignments.venues.0.choice', $group)
        ->assertJsonPath('data.assignments.listings.0.effective_id', null);
    $this->travel(2)->days();
    $this->getJson($url)->assertOk()->assertJsonPath('data.assignments.addons.0.effective_id', $group);
    taxActor('provider_viewer');
    $this->getJson($url)->assertForbidden();
    $this->putJson($url, $target + $data)->assertForbidden();
});

it('isolates a shared add-on by listing and drops disconnected overrides', function () {
    $targets = taxCatalog(taxActor());
    $listing = \App\Models\Listing::forceCreate(['name' => 'Second court', 'venue_id' => $targets['venues'],
        'base_price' => 80, 'slot_duration' => 60, 'capacity' => 3, 'payment_options' => []]);
    $addon = DB::table('add_on_listing')->where('id', $targets['addons'])->value('add_on_id');
    $second = DB::table('add_on_listing')->insertGetId(['listing_id' => $listing->id, 'add_on_id' => $addon]);
    $group = $this->postJson($this->url.'/groups', ['effective_from' => '2020-01-01'] + $this->group)
        ->assertOk()->json('data.groups.0.id');
    $data = ['mode' => 'group', 'group_id' => $group, 'revision' => 1, 'type' => 'addons', 'id' => $targets['addons']];
    $rows = collect($this->putJson($this->url.'/assignments', $data)->assertOk()->json('data.assignments.addons'))->keyBy('id');
    expect($rows[$targets['addons']]['effective_id'])->toBe($group)
        ->and($rows[$second]['choice'])->toBe('inherit')->and($rows[$second]['effective_id'])->toBeNull();
    DB::table('add_on_listing')->where('id', $targets['addons'])->delete();
    $this->assertDatabaseCount('provider_tax_assignments', 0);
    $this->putJson($this->url.'/assignments', ['revision' => 2] + $data)->assertNotFound();
});

it('honours provider-operated standalone programs and excludes Bookboll and transferred venues', function () {
    $first = taxActor();
    $b = BusinessMembership::where('user_id', $first->id)->value('business_id');
    $targets = taxCatalog($first);
    $own = \App\Models\ClassProgram::forceCreate(['name' => 'Standalone', 'operator_type' => 'provider',
        'operating_business_id' => $b, 'owner_user_id' => $first->id]);
    \App\Models\ClassProgram::forceCreate(['name' => 'Platform', 'venue_id' => $targets['venues'],
        'operator_type' => 'bookboll', 'owner_user_id' => $first->id]);
    $this->getJson($this->url.'/assignments')->assertOk()->assertJsonCount(2, 'data.assignments.memberships');
    $other = taxActor();
    $otherBusiness = BusinessMembership::where('user_id', $other->id)->value('business_id');
    DB::table('venues')->where('id', $targets['venues'])->update(['business_id' => $otherBusiness]);
    Sanctum::actingAs($first->fresh());
    $this->getJson($this->url.'/assignments')->assertOk()->assertJsonCount(0, 'data.assignments.venues')
        ->assertJsonCount(0, 'data.assignments.listings')->assertJsonCount(0, 'data.assignments.addons')
        ->assertJsonCount(1, 'data.assignments.memberships')->assertJsonPath('data.assignments.memberships.0.id', $own->id);
});

it('splits rounded tax exactly, including large charges and fractional components', function () {
    $group = ['id'=>1] + $this->group;
    $included = CheckoutTax::line(106500, $group);
    expect($included['net_minor'])->toBe(100000)
        ->and(array_column($included['components'], 'amount_minor'))->toBe([5250,1250])
        ->and($included['total_minor'])->toBe(106500);
    $added = CheckoutTax::line(100, ['pricing'=>'exclusive'] + $group);
    expect($added['total_minor'])->toBe(107)
        ->and(array_sum(array_column($added['components'], 'amount_minor')))->toBe(7)
        ->and(CheckoutTax::line(0, $group)['included_minor'])->toBe(0);
});

it('taxes discounted slots and honours a non-taxable extra on the first slot', function () {
    $targets = taxCatalog(taxActor());
    $listing = \App\Models\Listing::findOrFail($targets['listings']);
    $addon = DB::table('add_on_listing')->where('id',$targets['addons'])->value('add_on_id');
    $quote = fn () => CheckoutTax::booking($listing, [['subtotal'=>105],['subtotal'=>100]], [21,20], [$addon], 'QAR');
    expect($quote())->toBeNull();
    $create = ['effective_from'=>'2020-01-01', 'pricing'=>'exclusive'] + $this->group;
    $id = $this->postJson($this->url.'/groups',$create)->assertOk()->json('data.groups.0.id');
    $this->putJson($this->url, ['revision'=>1,'default_group_id'=>$id])->assertOk();
    $old = $quote();
    $this->putJson($this->url.'/assignments', ['type'=>'addons','id'=>$targets['addons'],'mode'=>'none','revision'=>2])->assertOk();
    $tax = $quote();
    expect($tax['fingerprint'])->not->toBe($old['fingerprint'])
        ->and($tax['slots'][0]['lines'][1]['discount_minor'])->toBe(100)
        ->and($tax['net_minor'])->toBe(16400)
        ->and($tax['added_minor'])->toBe(1040)
        ->and($tax['total_minor'])->toBe(17440);
});

it('recalculates membership tax after points without changing the renewal price', function () {
    $targets = taxCatalog(taxActor());
    $program = \App\Models\ClassProgram::findOrFail($targets['memberships']);
    $create = ['effective_from'=>'2020-01-01','pricing'=>'exclusive'] + $this->group;
    $id = $this->postJson($this->url.'/groups',$create)->assertOk()->json('data.groups.0.id');
    $this->putJson($this->url, ['revision'=>1,'default_group_id'=>$id])->assertOk();
    $quote = CheckoutTax::membership($program, ['first_amount'=>100,'regular_amount'=>100,'automatic'=>true,
        'amount_due_today'=>100, 'currency'=>'QAR','minimum_total'=>300,'commitment_months'=>3,'fingerprint'=>'before']);
    $redeemed = CheckoutTax::redeem($quote, 8000);
    expect($quote['first_amount'])->toBe(106.5)
        ->and($redeemed['amount_due_today'])->toBe(85.2)
        ->and($redeemed['tax']['first']['net_minor'])->toBe(8000)
        ->and($redeemed['minimum_total'])->toBe(298.2)
        ->and($redeemed['regular_amount'])->toBe(106.5);
});

it('reconciles each tax component across split tenders, returns and zero decimal currencies', function () {
    $snapshot = CheckoutTax::line(1001, ['id'=>3,'name'=>'Sales tax','pricing'=>'exclusive','registration_number'=>'R-38',
        'components'=>[['name'=>'State','rate_bps'=>325],['name'=>'Local','rate_bps'=>175]]]);
    $gross = $snapshot['total_minor'];
    expect($gross)->toBe(1051);
    foreach ([1, 10, 100, 503, 1001, 1050] as $split) {
        $first = SaleTax::slice($snapshot,'JPY',$split);
        $last = SaleTax::slice($snapshot,'JPY',$gross-$split,$split);
        expect($first['factor'])->toBe(1)
            ->and($first['tax_minor']+$last['tax_minor'])->toBe(50)
            ->and($first['net_minor']+$last['net_minor'])->toBe(1001);
        foreach ($snapshot['components'] as $i=>$part) {
            expect($first['components'][$i]['amount_minor']+$last['components'][$i]['amount_minor'])->toBe($part['amount_minor']);
        }
    }
    expect(SaleTax::slice(null,'JPY',100))->toBeNull()
        ->and(SaleTax::slice($snapshot,'JPY',1052))->toBeNull();
});

it('shows the original tax on signed documents and counts only the selected refunded receipt', function () {
    $snapshot = CheckoutTax::line(10500, ['id'=>3,'name'=>'VAT','pricing'=>'inclusive','registration_number'=>'VAT-38',
        'components'=>[['name'=>'VAT','rate_bps'=>500]]]);
    $payment = (object)['id'=>51,'amount'=>105,'currency'=>'QAR','status'=>'paid','type'=>'full',
        'financial_context'=>['tax'=>['lines'=>[$snapshot]]+$snapshot]];
    $refunded = clone $payment;
    $refunded->id = 52;
    $refunded->status = 'refunded';
    $refunded->paymentRefund = (object)['status'=>'succeeded'];
    $refunded->processor_adjustment = ['state'=>'refunded','loss_minor'=>0];
    $tax = SaleTax::receipts([$payment, $refunded, $payment]);
    expect($tax['tax_minor'])->toBe(1000)->and($tax['returned_minor'])->toBe(500)->and($tax['net_minor'])->toBe(20000);
    $payment->processor_adjustment = ['state'=>'refunded','loss_minor'=>2100];
    expect(SaleTax::payment($payment)['returned_minor'])->toBe(100);
    $payment->processor_adjustment = ['state'=>'pending','loss_minor'=>2100];
    expect(SaleTax::payment($payment)['returned_minor'])->toBe(0);
    $doc = new \App\Models\CustomerDocument;
    $doc->forceFill(['kind'=>'refund','reference'=>'REF-1','snapshot'=>['date'=>'2026-12-19','title'=>'Refund receipt',
        'subject'=>'Membership','details'=>[],'total'=>'QAR 105.00','tax'=>SaleTax::payment($refunded)]]);
    $html = view('documents.show',['doc'=>$doc,'d'=>$doc->snapshot,'notice'=>null,'pdf'=>true])->render();
    expect($html)->toContain('Tax returned','VAT-38','QAR 100.00','QAR 5.00','QAR 105.00');
});

it('keeps the original tax when a group opts into tax before discounts', function () {
    $targets = taxCatalog(taxActor());
    $program = \App\Models\ClassProgram::findOrFail($targets['memberships']);
    $create = ['effective_from'=>'2020-01-01','pricing'=>'exclusive','discount_basis'=>'before'] + $this->group;
    $this->postJson($this->url.'/groups', ['discount_basis'=>'invalid']+$create)->assertStatus(422);
    $id = $this->postJson($this->url.'/groups',$create)->assertOk()->assertJsonPath('data.groups.0.discount_basis','before')->json('data.groups.0.id');
    $this->putJson($this->url, ['revision'=>1,'default_group_id'=>$id])->assertOk();
    $quote = CheckoutTax::membership($program, ['first_amount'=>100,'regular_amount'=>100,'automatic'=>true,
        'amount_due_today'=>100, 'currency'=>'QAR','fingerprint'=>'before']);
    $redeemed = CheckoutTax::redeem($quote,8000);
    expect($redeemed['amount_due_today'])->toBe(86.5)
        ->and($redeemed['tax']['first']['net_minor'])->toBe(8000)
        ->and($redeemed['tax']['first']['added_minor'])->toBe(650)
        ->and($redeemed['tax']['first']['registration_number'])->toBe('AB-123');
    $inclusive = ['pricing'=>'inclusive','components'=>[['name'=>'VAT','rate_bps'=>500]]] + $create;
    $result = CheckoutTax::line(8500,$inclusive,2000);
    expect($result['included_minor'])->toBe(500)->and($result['net_minor'])->toBe(8000)
        ->and($result['total_minor'])->toBe(8500);
    expect(fn()=>CheckoutTax::line(100,$inclusive,10400))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
});
