<?php

namespace App\Services;

use App\Support\CheckoutReference;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Reserve a customer submission in the same transaction as its bookings.
 * Even on a listing with spare capacity a second tap must never create another
 * order or another payment session. A failed transaction releases the request.
 */
final class CustomerBookingAttempt
{
    private const TABLE = 'customer_booking_attempts';

    private function __construct(
        private readonly array $key,
        private readonly string $fingerprint
    ) {}

    public static function forRequest(int $customerId, array $data, string $channel): ?self
    {
        if (empty($data['request_id'])) {
            return null; // Previous versions of the site and the mobile app.
        }

        $key = ['user_id' => $customerId, 'request_id' => strtolower($data['request_id'])];
        unset($data['request_id']);
        // JSON object key order may change on retry. Preserve list order because
        // the first unit can carry different add-ons or rounding adjustments.
        $normalise = static function (array $fields) use (&$normalise): array {
            if (! array_is_list($fields)) {
                ksort($fields);
            }
            foreach ($fields as $key => $value) {
                if (is_array($value)) {
                    $fields[$key] = $normalise($value);
                }
            }
            return $fields;
        };

        return new self($key, hash('sha256', json_encode([$channel, $normalise($data)], JSON_THROW_ON_ERROR)));
    }

    /** A null response means this transaction owns the submission. */
    public function claim(): ?JsonResponse
    {
        if (! DB::transactionLevel()) {
            throw new \LogicException('Checkout requires a transaction.');
        }
        if (DB::table(self::TABLE)->insertOrIgnore($this->key + [
            'fingerprint' => $this->fingerprint, 'created_at' => now(),
        ])) {
            return null;
        }

        $previous = DB::table(self::TABLE)->where($this->key)->lockForUpdate()->first();
        if (! $previous?->booking_id || $previous->fingerprint !== $this->fingerprint) {
            return sendError('This checkout was already submitted. Check your bookings before trying again.', [], 409);
        }

        try {
            [, $bookings] = CheckoutReference::resolve(
                CheckoutReference::owned($this->key['user_id']), $previous->booking_id,
                columns: ['id', 'currency', 'checkout_reference']
            );
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return sendError('This checkout is no longer available.', [], 409);
        }
        if ($bookings->count() !== (int) $previous->units) {
            return sendError('This checkout has changed. Check your bookings.', [], 409);
        }
        // A replay must check the current state, never reuse a cached payment URL.
        $result = $previous->session_id
            ? ['session_id' => $previous->session_id]
            : ['free_booking' => true, 'bookings' => $bookings->map->only(['id', 'currency'])];

        return sendSuccess('Checkout already submitted', $result + ['replayed' => true], logActivity: false);
    }

    public function record(array $ids, ?string $sessionId = null): void
    {
        if (! $ids || ! DB::transactionLevel()
            || DB::table(self::TABLE)->where($this->key)->whereNull('booking_id')->update([
                'booking_id' => $ids[0], 'units' => count($ids), 'session_id' => $sessionId,
            ]) !== 1) {
            throw new \LogicException('Could not record the booking submission.');
        }
    }
}
