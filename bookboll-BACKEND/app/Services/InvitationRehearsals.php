<?php

namespace App\Services;

use App\Models\{BookingInvitation, User};
use App\Support\BookingEventPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Exercise one full-price purchase per synthetic test player and booking.
 * No publishing, processor traffic, real credit, settlement or spending outside
 * this fixture. Reservations own all fixture rows via cascading foreign keys.
 */
final class InvitationRehearsals
{
    private const PRICE = 5000;
    private const CURRENCY = 'QAR';

    public function __construct(private readonly BookingInvitationSchedule $schedule) {}

    public function occupied(BookingInvitation $link): int
    {
        // Immediate test-credit checkout has no asynchronous holds.
        return DB::table('booking_invitation_guests')->where('invitation_id', $link->id)
            ->whereNull('left_at')->where('admission', 'paid')->count();
    }

    private function credential(BookingInvitation $link): string
    {
        // Independent of the private invitation. Rotation or pause must not affect paid places.
        return hash_hmac('sha256', 'qa-seat:'.$link->id.':'.$link->created_at->timestamp, config('app.key'));
    }

    public function testOffer(BookingInvitation $link): ?array
    {
        foreach ($link->schedule as $slot) {
            if ($slot['currency'] !== self::CURRENCY || ! preg_match('/^QA Invitation Courts [a-f0-9]{8}$/D', $slot['listing']['name'])) {
                return null;
            }
        }

        return ['offer' => $link->paid_places > 0 ? $link->id.'.'.$this->credential($link) : null,
            'price_minor' => self::PRICE, 'currency' => self::CURRENCY];
    }

    private function check(BookingInvitation $link): void
    {
        abort_unless($this->testOffer($link) && $link->paid_places > 0
            && $this->schedule->current($link, $this->schedule->forLink($link, null, true)), 404);
    }

    private function guard(): int
    {
        abort_unless(config('booking_events.invitations') === true, 404);
        BookingEventSchedules::guardPreviewWorkspace();
        BookingEventSchedules::guardOwner();

        return (int) auth()->id();
    }

    public function offer(int $booking): array
    {
        $owner = $this->guard();

        return DB::transaction(function () use ($owner, $booking) {
            $link = BookingInvitation::where('owner_id', $owner)->where('anchor_booking_id', $booking)
                ->lockForUpdate()->firstOrFail();
            $this->check($link);

            return ['offer' => $link->id.'.'.$this->credential($link)];
        }, 3);
    }

    public function checkout(string $offer, bool $pay): array
    {
        $player = $this->guard();
        abort_unless(preg_match('/^qa-b05-[a-f0-9]{24}@example\.org$/D', (string) auth()->user()->email), 404);
        [$id, $secret] = explode('.', $offer, 2);

        return DB::transaction(function () use ($id, $secret, $player, $pay) {
            $link = BookingInvitation::whereKey($id)->lockForUpdate()->firstOrFail();
            abort_unless(hash_equals($this->credential($link), $secret) && $link->owner_id !== $player, 404);
            $this->check($link);
            $host = User::where('status', User::ACTIVE)->findOrFail($link->owner_id, ['id', 'name']);
            $identity = ['invitation_id' => $link->id, 'user_id' => $player];
            $member = DB::table('booking_invitation_guests')->where($identity)->whereNull('left_at')->first();
            $details = $this->schedule->recipient($link, $host->name);
            $details['price_minor'] = self::PRICE;
            $details['currency'] = self::CURRENCY;
            if ($member && $member->admission !== 'paid') {
                return $details + ['status' => 'already_free'];
            }
            if (!$member && $this->occupied($link) >= $link->paid_places) {
                abort_if($pay, 409, 'This place has already been taken.');

                return $details + ['status' => 'full'];
            }
            $fund = DB::table('invitation_test_funds')->where($identity)->lockForUpdate()->first();
            if (!$fund) {
                abort_if($pay || $member, 409, 'Review your place first.');
                DB::table('invitation_test_funds')->insert($identity + [
                    'issued_minor' => self::PRICE, 'balance_minor' => self::PRICE, 'currency' => self::CURRENCY,
                ]);

                return $details + ['status' => 'open', 'balance_minor' => self::PRICE];
            }

            $receipt = DB::table('invitation_test_receipts')->where('fund_id', $fund->id)->first();
            abort_unless($fund->currency === self::CURRENCY && (int) $fund->issued_minor === self::PRICE, 409);
            if (!$receipt) {
                abort_if($member || (int) $fund->balance_minor !== self::PRICE, 409);
                if (!$pay) {
                    return $details + ['status' => 'open', 'balance_minor' => self::PRICE];
                }
                $debit = DB::table('invitation_test_funds')->where('id', $fund->id)
                    ->where('balance_minor', self::PRICE)->decrement('balance_minor', self::PRICE);
                abort_unless($debit === 1, 409);
                $receipt = (object) [
                    'receipt' => (string) Str::uuid(), 'fund_id' => $fund->id,
                    'paid_minor' => self::PRICE, 'policy_version' => BookingEventPolicy::VERSION,
                    'accepted_at' => now(),
                ];
                DB::table('invitation_test_receipts')->insert((array) $receipt);
            } else {
                abort_unless($member && (int) $receipt->paid_minor === self::PRICE && (int) $fund->balance_minor === 0, 409);
            }
            $visit = app(BookingInvitations::class)->admitLocked($link, $player, 'paid');

            return $visit + $details + ['status' => 'joined', 'balance_minor' => 0, 'receipt' => $receipt->receipt];
        }, 3);
    }
}
