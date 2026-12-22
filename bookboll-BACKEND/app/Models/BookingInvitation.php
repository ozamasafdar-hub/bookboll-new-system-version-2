<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class BookingInvitation extends Model
{
    protected $hidden = ['token', 'token_hash', 'schedule', 'owner_id'];

    protected $casts = [
        'owner_id' => 'integer',
        'anchor_booking_id' => 'integer',
        'schedule' => 'array',
        'paused' => 'boolean',
        'token' => 'encrypted',
        'paid_places' => 'integer',
        'claimed' => 'integer',
        'version' => 'integer',
    ];

    public function bookingIds(): array
    {
        return array_column($this->schedule, 'id');
    }

    public function replaceCredential(): void
    {
        $token = bin2hex(random_bytes(32));
        $this->token_hash = hash('sha256', $token);
        $this->token = $token;
    }
}
