<?php
namespace App\Support;

use App\Models\Booking;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CheckoutReference
{
    /** Called inside the customer-checkout transaction for its newly made slots. */
    public static function stamp($bookings, bool $oneGame = false): string
    {
        $reference = 'CHK-'.strtoupper((string) Str::ulid());
        $values = ['checkout_reference' => $reference];
        if ($oneGame) {
            // Snapshot the full group. A deleted, transferred or split order must
            // never silently sell access to only its remaining reservations.
            $values['creation_context->game_size'] = count($bookings);
        }
        Booking::whereIn('id', collect($bookings)->pluck('id'))->whereNull('checkout_reference')->update($values);
        return $reference;
    }

    public static function owned(int $ownerId, ?int $businessId = null): Builder
    {
        abort_unless($ownerId > 0, 401);
        $owned = Booking::query()->where('user_id', $ownerId);
        if ($businessId !== null) {
            // A new venue operator does not inherit another provider's orders.
            $owned->where('financial_context->operator', 'provider')
                ->where('financial_context->business_id', $businessId)
                ->whereIn('venue_id', DB::table('venues')->select('id')->where('business_id', $businessId));
        }

        return $owned;
    }

    /** Share one identity rule between the booking receipt and future invitations. */
    public static function resolve(Builder $owned, int $bookingId, bool $lock = false, array $columns = ['*']): array
    {
        $anchor = (clone $owned)->findOrFail($bookingId, ['id', 'checkout_reference']);
        $reference = $anchor->checkout_reference;
        // Legacy rows stay separate even if they have a common display code or receipt.
        if (! is_string($reference) || ! preg_match('/^CHK-[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $reference)) {
            $reference = null;
            $owned->whereKey($bookingId);
        } else {
            $owned->where('checkout_reference', $reference);
        }
        if ($lock) {
            $owned->lockForUpdate();
        }
        $rows = $owned->orderBy('id')->limit(101)->get($columns);
        abort_if($rows->count() > 100 || ! $rows->contains('id', $bookingId)
            || $rows->contains(fn (Booking $booking) => $booking->checkout_reference !== $anchor->checkout_reference),
            409, 'Refresh the booking to review this order.');

        return [$reference, $rows];
    }
}
