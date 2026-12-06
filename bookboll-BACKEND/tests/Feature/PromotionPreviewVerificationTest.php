<?php
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
uses(RefreshDatabase::class);

it('verifies deployed promotion funding with no surviving fixtures or processor calls',function () {
    $tables=['users','businesses','venues','listings','class_programs','membership_collections','payments','business_wallet_entries',
        'promocodes','membership_promotion_reservations','provider_members','provider_member_charges','provider_member_payments','business_wallet_debts','financial_contracts'];
    $before=collect($tables)->mapWithKeys(fn($table)=>[$table=>DB::table($table)->count()])->all();
    $result=\Illuminate\Support\Facades\Artisan::call('preview:verify-promotion-funding');
    $this->assertSame(0,$result,\Illuminate\Support\Facades\Artisan::output());
    foreach($before as $table=>$count) expect(DB::table($table)->count())->toBe($count);
});
