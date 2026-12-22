<?php

namespace App\Services;

use App\Models\AddOn;
use App\Models\Listing;
use App\Models\SpecialDay;
use App\Support\SpecialHours;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

class CustomerBookingQuoteService
{
    /**
     * Price of an extra (contiguous) slot after the first in a block.
     */
    public function extensionSlotPrice(Listing $listing, float $fullPrice): float
    {
        $mode = $listing->extension_pricing ?? 'none';
        $val  = (float) ($listing->extension_value ?? 0);

        if ($mode === 'flat') {
            return max(0, $val);
        }

        if ($mode === 'percent') {
            return max(0, $fullPrice * (1 - $val / 100));
        }

        return max(0, $fullPrice);
    }

    public function isExtensionIndex(Listing $listing, int $index): bool
    {
        return $index === 1 && in_array($listing->extension_pricing, ['flat', 'percent'], true)
            && $listing->extension_value > 0;
    }

    public function isPerPerson(Listing $listing): bool
    {
        $type = $listing->listing_type;

        return $type && ! in_array($type, ['per_space', 'court'], true);
    }

    /**
     * Split a contiguous block into individual slot windows.
     *
     * @return array<int, array{start_time: string, end_time: string}>
     */
    public function splitBlockIntoSlots(Listing $listing, string $startTime, string $endTime): array
    {
        $slotMinutes = $listing->slotDurationMinutes();
        $start       = Carbon::createFromFormat('H:i', substr($startTime, 0, 5));
        $end         = Carbon::createFromFormat('H:i', substr($endTime, 0, 5));

        // Midnight is the END of the day, so 23:00-00:00 is one hour, not a block
        // that ends before it starts. The old `&& $endTime !== '00:00'` skipped the
        // roll-over for exactly the case that needs it most: `end` stayed at 00:00,
        // never got past `start`, and the loop below produced ZERO slots. Every
        // block finishing at midnight then failed to price — the customer could not
        // book the last slot of the day, and a hosted game got the court for free
        // because courtPrice() swallows the resulting exception and returns 0.
        if ($end->lte($start)) {
            $end->addDay();
        }

        $slots   = [];
        $current = $start->copy();

        while ($current->lt($end)) {
            $slotEnd = $current->copy()->addMinutes($slotMinutes);

            if ($slotEnd->gt($end)) {
                break;
            }

            $slots[] = [
                'start_time' => $current->format('H:i'),
                'end_time'   => $slotEnd->format('H:i'),
            ];

            $current = $slotEnd;
        }

        return $slots;
    }

    /**
     * Quote one contiguous block with extension pricing applied per slot index.
     */
    public function quoteBlock(
        Listing $listing,
        string $date,
        string $startTime,
        string $endTime,
        int $quantity = 1,
        SpecialDay|SpecialHours|null $specialDay = null
    ): array {
        $weekday    = strtolower(Carbon::parse($date)->format('l'));
        $slotWindows = $this->splitBlockIntoSlots($listing, $startTime, $endTime);

        if (empty($slotWindows)) {
            throw new \InvalidArgumentException('Invalid time block: could not resolve slot windows.');
        }

        $slotsTotal = 0.0;
        $fullTotal  = 0.0;

        foreach ($slotWindows as $index => $window) {
            $fullPrice = (float) determineSlotPrice(
                $listing,
                $weekday,
                $window['start_time'],
                $window['end_time'],
                $specialDay instanceof SpecialHours ? $specialDay->at($window['start_time']) : $specialDay
            );

            $fullTotal += $fullPrice;

            $offerPrice = \App\Support\ListingLastMinuteOffer::quote($listing, $date, $window['start_time'], $fullPrice)['price'];
            $slotPrice = $this->isExtensionIndex($listing, $index)
                ? $this->extensionSlotPrice($listing, $offerPrice)
                : $offerPrice;

            $slotsTotal += $slotPrice;
        }

        $players = $this->isPerPerson($listing) ? max(1, $quantity) : 1;
        $slotsTotal = round($slotsTotal * $players, 2);
        $fullTotal  = round($fullTotal * $players, 2);

        return [
            'date'        => $date,
            'start_time'  => substr($startTime, 0, 5),
            'end_time'    => substr($endTime, 0, 5),
            'quantity'    => max(1, $quantity),
            'slot_count'  => count($slotWindows),
            'slots_total' => $slotsTotal,
            'full_total'  => $fullTotal,
            'savings'     => max(0, round($fullTotal - $slotsTotal, 2)),
            'addon_total' => 0.0,
            'subtotal'    => $slotsTotal,
        ];
    }

    /**
     * Quote a full customer checkout from blocks[] payload.
     *
     * @param  array<int, array{date: string, start_time: string, end_time: string, quantity?: int}>  $blocks
     */
    public function quoteCheckout(Listing $listing, array $blocks, array $addOnIds = []): array
    {
        $specialDays = [];
        $quotedBlocks = [];
        $addonsTotal  = 0.0;

        if (! empty($addOnIds)) {
            $addonsTotal = (float) AddOn::whereIn('id', $addOnIds)->sum('price');
        }

        foreach ($blocks as $index => $block) {
            $date = $block['date'];

            if (! isset($specialDays[$date])) {
                $specialDays[$date] = SpecialHours::forDate($listing, $date);
            }

            $quoted = $this->quoteBlock(
                $listing,
                $date,
                $block['start_time'],
                $block['end_time'],
                (int) ($block['quantity'] ?? 1),
                $specialDays[$date]
            );

            if ($index === 0) {
                $quoted['addon_total'] = round($addonsTotal, 2);
                $quoted['subtotal']    = round($quoted['slots_total'] + $addonsTotal, 2);
            }

            $quotedBlocks[] = $quoted;
        }

        $combinedSubtotal = round(array_sum(array_column($quotedBlocks, 'subtotal')), 2);
        $slotsTotal       = round(array_sum(array_column($quotedBlocks, 'slots_total')), 2);
        $savings          = round(array_sum(array_column($quotedBlocks, 'savings')), 2);

        return [
            'blocks'            => $quotedBlocks,
            'combined_subtotal' => $combinedSubtotal,
            'slots_total'       => $slotsTotal,
            'addons_total'      => round($addonsTotal, 2),
            'savings'           => $savings,
            'booking_count'     => count($quotedBlocks),
        ];
    }

    /**
     * Normalize customer checkout payload to one entry per bookable slot window.
     * Expands legacy blocks[] and multi-hour spans into individual slots.
     *
     * Keep the number of simultaneous bookings separate from players per booking.
     *
     * @return array<int, array{date: string, start_time: string, end_time: string, quantity: int, slot_count: int}>
     */
    public function normalizeCustomerSlots(Listing $listing, array $formData): array
    {
        $raw = array_merge($formData['slots'] ?? [], $formData['blocks'] ?? []);
        $normalized = [];
        $limit = $listing->slotCountLimit();
        $total = 0;

        foreach ($raw as $entry) {
            $windows = $this->splitBlockIntoSlots(
                $listing,
                $entry['start_time'],
                $entry['end_time']
            );

            if (empty($windows)) {
                $windows[] = [
                    'start_time' => substr($entry['start_time'], 0, 5),
                    'end_time'   => substr($entry['end_time'], 0, 5),
                ];
            }

            $count = (int) ($entry['slot_count'] ?? 1);
            $players = max(1, (int) ($entry['quantity'] ?? 1));
            if ($listing->capacity > 0 && $players > $listing->capacity) {
                throw ValidationException::withMessages(['slots' => "Choose up to {$listing->capacity} players per slot."]);
            }
            $date = Carbon::parse($entry['date'])->toDateString();
            foreach ($windows as $window) {
                // Legacy blocks and slots may resolve to the same window. They
                // must share a single capacity check and per-order limit.
                $key = $date.' '.$window['start_time'].' '.$window['end_time'];
                $previous = $normalized[$key] ?? null;
                if ($previous && $previous['quantity'] !== $players) {
                    throw ValidationException::withMessages(['slots' => 'Choose one player count per time slot.']);
                }
                $combined = $count + ($previous['slot_count'] ?? 0);
                if ($count < 1 || $combined > $limit) {
                    $unit = $limit === 1 ? 'slot' : 'slots';
                    throw ValidationException::withMessages(['slots' => "Choose up to {$limit} {$unit} for the same time."]);
                }
                $total += $count;
                if ($total > 100) {
                    throw ValidationException::withMessages(['slots' => 'Choose up to 100 slots per checkout.']);
                }
                $normalized[$key] = [
                    'date'       => $date,
                    'start_time' => $window['start_time'],
                    'end_time'   => $window['end_time'],
                    'quantity'   => $players,
                    'slot_count' => $combined,
                ];
            }
        }

        return array_values($normalized);
    }

    /**
     * Quote individual slots with extension pricing within contiguous chains per day.
     *
     * @param  array<int, array{date: string, start_time: string, end_time: string, quantity?: int, slot_count?: int}>  $slots
     */
    public function quoteSlots(Listing $listing, array $slots, array $addOnIds = []): array
    {
        $addonsTotal = 0.0;
        if (! empty($addOnIds)) {
            $addonsTotal = (float) AddOn::whereIn('id', $addOnIds)->sum('price');
        }

        // Validate the original windows and price them separately. Collapse only
        // new court purchases, before allocating tax, promotions and payments.
        $merge = config('preview.enabled') === true && config('preview.workspace') === true
            && ! $this->isPerPerson($listing);
        $byDate = [];
        foreach ($slots as $slot) {
            $byDate[$slot['date']][] = $slot;
        }

        $specialDays  = [];
        $quotedSlots  = [];
        $isFirstSlot  = true;

        foreach ($byDate as $date => $daySlots) {
            usort($daySlots, fn ($a, $b) => strcmp($a['start_time'], $b['start_time']));

            if (! isset($specialDays[$date])) {
                $specialDays[$date] = SpecialHours::forDate($listing, $date);
            }

            $weekday = strtolower(Carbon::parse($date)->format('l'));
            $previous = [];
            foreach ($daySlots as $slot) {
                $startTime = substr($slot['start_time'], 0, 5);
                $endTime   = substr($slot['end_time'], 0, 5);
                $quantity  = max(1, (int) ($slot['quantity'] ?? 1));
                $count     = (int) ($slot['slot_count'] ?? 1);
                $fullPrice = (float) determineSlotPrice(
                    $listing,
                    $weekday,
                    $startTime,
                    $endTime,
                    $specialDays[$date]->at($startTime)
                );
                $offer = \App\Support\ListingLastMinuteOffer::quote($listing, $date, $startTime, $fullPrice);

                // Each simultaneous booking has its own extension chain. If two
                // courts become three next hour, only the first two continue.
                for ($unit = 0; $unit < $count; $unit++) {
                    $index = ($previous[$unit]['end'] ?? null) === $startTime
                        ? $previous[$unit]['index'] + 1 : 0;
                    $join = $index > 0 && $merge && $previous[$unit]['quantity'] === $quantity;
                    $position = $join ? $previous[$unit]['position'] : count($quotedSlots);
                    $previous[$unit] = ['end' => $endTime, 'index' => $index, 'position' => $position, 'quantity' => $quantity];
                    $slotPrice = $this->isExtensionIndex($listing, $index)
                        ? $this->extensionSlotPrice($listing, $offer['price'])
                        : $offer['price'];

                    $players    = $this->isPerPerson($listing) ? $quantity : 1;
                    $slotsTotal = round($slotPrice * $players, 2);
                    $fullTotal  = round($fullPrice * $players, 2);

                    $quoted = [
                        'date'             => $date,
                        'start_time'       => $startTime,
                        'end_time'         => $endTime,
                        'quantity'         => $quantity,
                        'extension_index'  => $index,
                        'last_minute_discount' => round($offer['discount'] * $players, 2),
                        'is_extension'     => $this->isExtensionIndex($listing, $index),
                        'slots_total'      => $slotsTotal,
                        'full_total'       => $fullTotal,
                        'savings'          => max(0, round($fullTotal - $slotsTotal, 2)),
                        'addon_total'      => 0.0,
                        'subtotal'         => $slotsTotal,
                    ];

                    if ($isFirstSlot) {
                        $quoted['addon_total'] = round($addonsTotal, 2);
                        $quoted['subtotal']    = round($slotsTotal + $addonsTotal, 2);
                        $isFirstSlot           = false;
                    }

                    if ($join) {
                        $booking = $quotedSlots[$position];
                        $booking['end_time'] = $endTime;
                        foreach (['subtotal', 'slots_total', 'full_total', 'savings', 'last_minute_discount'] as $key) {
                            $booking[$key] = round($booking[$key] + $quoted[$key], 2);
                        }
                        // Store what was actually discounted, after any last-minute
                        // offer and before tax or promo codes. Never reprice on read.
                        $pricing = $booking['session_pricing'] ?? [
                            'slots' => 1, 'saved' => 0.0,
                            'percent' => $listing->extension_pricing === 'percent' ? (float) $listing->extension_value : null,
                        ];
                        $pricing['slots']++;
                        if ($quoted['is_extension']) {
                            $pricing['saved'] = max(0, round(round($offer['price'] * $players, 2) - $slotsTotal, 2));
                        }
                        $pricing['before'] = round($booking['slots_total'] + $pricing['saved'], 2);
                        $pricing['after'] = $booking['slots_total'];
                        $booking['session_pricing'] = $pricing;
                        $quotedSlots[$position] = $booking;
                    } else {
                        $quotedSlots[] = $quoted;
                    }
                }
            }
        }

        $combinedSubtotal = round(array_sum(array_column($quotedSlots, 'subtotal')), 2);
        $slotsTotal       = round(array_sum(array_column($quotedSlots, 'slots_total')), 2);
        $savings          = round(array_sum(array_column($quotedSlots, 'savings')), 2);

        return [
            'slots'             => $quotedSlots,
            'combined_subtotal' => $combinedSubtotal,
            'slots_total'       => $slotsTotal,
            'addons_total'      => round($addonsTotal, 2),
            'savings'           => $savings,
            'booking_count'     => count($quotedSlots),
        ];
    }
}
