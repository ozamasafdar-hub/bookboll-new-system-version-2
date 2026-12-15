<?php

namespace App\Models;


use App\Traits\GeneratesUuid;
use App\Traits\LogsModelActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GameJoinRequest extends Model
{
    use GeneratesUuid, LogsModelActivity;

    protected $hidden = ['invitation_token'];

    protected $table = 'game_join_requests';

    protected $fillable = [
        'host_added', 'joiner_email', 'invitation_token', 'invitation_claimed_at', 'invitation_delivery',
        'uuid',
        'game_id',
        'joiner_customer_id',
        'joiner_name',
        'joiner_phone',
        'joiner_whatsapp',
        'joiner_message',
        'status',
        'form_answers',
        'attended',
        'refund_state',
        'payment_id', 'payment_status', 'payment_snapshot', 'accepted_policy_at', 'seat_reserved_until',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'host_added' => 'boolean', 'invitation_token' => 'encrypted', 'invitation_claimed_at' => 'datetime', 'invitation_delivery' => 'array',
        'form_answers' => 'array',
        'payment_snapshot' => 'array',
        'accepted_policy_at' => 'datetime',
        'seat_reserved_until' => 'datetime',
        'attended'     => 'boolean',
        'created_at'   => 'datetime',
        'updated_at'   => 'datetime',
    ];

    public function scopeActiveHold(\Illuminate\Database\Eloquent\Builder $query): void
    {
        $query->where('status', 'payment_pending')->where('seat_reserved_until', '>', now());
    }

    public function game(): BelongsTo
    {
        return $this->belongsTo(HostedGame::class, 'game_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }

    protected function activityLogName(): string
    {
        return 'game_join_request';
    }

    protected function activityLogAttributes(): array
    {
        return [
            'id',
            'host_added', 'joiner_email', 'invitation_claimed_at', 'invitation_delivery',
        'uuid',
            'game_id',
            'joiner_customer_id',
            'joiner_name',
            'joiner_phone',
            'joiner_whatsapp',
            'joiner_message',
            'status',
            'form_answers',
            'attended',
            'refund_state',
            'payment_id', 'payment_status', 'payment_snapshot', 'accepted_policy_at', 'seat_reserved_until',
            'created_at',
            'updated_at',
        ];
    }
}
