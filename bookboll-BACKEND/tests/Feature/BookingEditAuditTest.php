<?php

use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\User;
use App\Services\AuditLogService;

it('logs only the changed booking fields and the signed-in actor, without customer data', function () {
    $user = new User();
    $user->setRawAttributes(['id' => 321], true);
    $this->actingAs($user);
    $booking = new Booking();
    $booking->setRawAttributes([
        'id' => 56, 'date' => '2027-02-03', 'start_time' => '10:00', 'total_price' => '31.25',
        'notes' => 'Private message', 'user_id' => 765,
    ], true);
    $audit = new class(new AuditLog()) extends AuditLogService {
        public array $entries = [];

        public function logActivity(string $action, string $resource, string $resourceId, string $details, ?User $user = null)
        {
            $this->entries[] = [$action, $resource, $resourceId, $details, $user?->id];
        }
    };
    $audit->recordBookingEdit($booking, [
        'date' => '2027-02-01', 'start_time' => '10:00:00', 'total_price' => '31.250',
        'notes' => 'Old message', 'user_id' => 987,
    ]);
    $audit->recordBookingEdit($booking, $booking->getRawOriginal());
    expect($audit->entries)->toBe([[
        'updated', 'booking', '56',
        'Booking edited in the admin dashboard — date from 2027-02-01 to 2027-02-03, customer changed, notes changed',
        321,
    ]]);
});
