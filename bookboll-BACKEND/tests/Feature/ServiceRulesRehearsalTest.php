<?php

use App\Console\Commands\RehearseServiceRulesPreview;
use App\Models\CustomerDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Schema};

uses(RefreshDatabase::class);

it('keeps transaction locks for wallet actions and avoids them in the snapshot report', function () {
    $user = \App\Models\User::factory()->create();
    $wallet = app(\App\Services\CustomerBookingCredit::class);
    $source = DB::connection();
    $source->enableQueryLog();
    try {
        $wallet->statement($user, readOnlyReport: true);
        $reads = collect($source->getQueryLog())->pluck('query')->implode(' ');
        $source->flushQueryLog();
        $wallet->statement($user);
        $actions = collect($source->getQueryLog())->pluck('query')->implode(' ');
    } finally {
        $source->disableQueryLog();
    }
    expect(strtolower($reads))->toContain('customer_booking_credits')->not->toContain('for update')
        ->and(strtolower($actions))->toContain('for update');
});

it('refuses to run on a non-preview database even with preview flags', function () {
    config(['preview.enabled'=>true, 'preview.workspace'=>true]);
    $this->artisan('preview:rehearse-service-rules')->assertFailed();
});

it('replays only in memory and preserves signed history, zero exceptions and document links', function () {
    $ids = [];
    foreach ([1, 2, 3] as $version) {
        $id = DB::table('platform_policies')->insertGetId([
            'workspace'=>'main', 'document'=>'customer', 'version'=>$version, 'snapshot'=>json_encode(['version'=>$version]),
        ]);
        $ids[] = DB::table('policy_agreements')->insertGetId([
            'policy_id'=>$id, 'user_id'=>5, 'subject_id'=>5, 'role'=>'customer', 'locale'=>'en',
            'surface'=>'marketplace', 'accepted_at'=>now(),
        ]);
    }
    DB::table('service_rule_overrides')->insert([
        'scope'=>'city', 'target_id'=>2, 'rule_key'=>'cancellation_hours', 'value'=>'0',
        'starts_at'=>now(), 'approved_at'=>now(), 'approved_by'=>4,
    ]);
    $document = CustomerDocument::create([
        'kind'=>'booking', 'source_id'=>45, 'reference'=>'B-45', 'snapshot'=>['original'=>'14.10'],
    ]);
    $until = now()->addDay()->timestamp;
    $signature = $document->signature($until);
    $source = DB::connection();
    $job = app(RehearseServiceRulesPreview::class);
    $source->enableQueryLog();
    try {
        $report = $job->replay($source);
        $other = $job->replay($source);
        $reconciliation = $job->reconcile();
        $writes = collect($source->getQueryLog())->reject(fn ($query) => preg_match('/^\s*(select|show)\s/i', $query['query']));
    } finally {
        $source->disableQueryLog();
    }
    expect($writes->values()->all())->toBe([])
        ->and($report)->toBe($other)
        ->and($report['matched_rows']['policy_agreements'])->toBe(3)
        ->and($report['matched_rows']['customer_documents'])->toBe(1)
        ->and($reconciliation['review_required'])->toBeFalse()
        ->and(Schema::getConnection())->toBe($source)
        ->and(DB::table('policy_agreements')->orderBy('id')->pluck('id')->all())->toBe($ids)
        ->and(DB::table('service_rule_overrides')->value('value'))->toBe('0')
        ->and($document->fresh()->signature($until))->toBe($signature);

    DB::table('customer_documents')->where('id',$document->id)->increment('generation');
    expect($job->replay($source)['restore']['history'])->not->toBe($report['restore']['history']);
});
