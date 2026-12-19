<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Console\Commands\VerifyNotificationDelivery;

uses(RefreshDatabase::class);

it('isolates host and player notifications and supersedes old actions', function () {
    config(['preview.enabled'=>true,'preview.workspace'=>true]);
    VerifyNotificationDelivery::eventChecks(fn($ok,$reason)=>$this->assertTrue($ok,$reason));
});
