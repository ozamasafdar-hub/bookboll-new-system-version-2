<?php

use App\Http\Controllers\CustomerGameController;
use Illuminate\Support\Facades\Validator;

function hostParticipantRules(): array
{
    $method = (new ReflectionClass(CustomerGameController::class))->getMethod('rules');
    $method->setAccessible(true);
    return collect($method->invoke(app(CustomerGameController::class)))
        ->filter(fn ($rule, $key) => str_starts_with($key, 'manual_participants'))->all();
}

it('preserves every unnamed confirmed seat through request validation', function () {
    $validated = Validator::make(['manual_participants' => [[], [], []]], hostParticipantRules())->validate();
    expect($validated['manual_participants'])->toBe([[], [], []]);
});

it('preserves anonymous seats alongside named players', function () {
    $players = [[], ['name' => 'Confirmed player'], []];
    expect(Validator::make(['manual_participants' => $players], hostParticipantRules())->validate()['manual_participants'])->toEqual($players);
});

it('rejects malformed confirmed player records and invalid contacts', function ($players) {
    expect(Validator::make(['manual_participants' => $players], hostParticipantRules())->fails())->toBeTrue();
})->with([
    'scalar player' => [['not a player record']],
    'invalid email' => [[['email' => 'broken']]],
    'unexpected field' => [[['payment_status' => 'paid']]],
]);
