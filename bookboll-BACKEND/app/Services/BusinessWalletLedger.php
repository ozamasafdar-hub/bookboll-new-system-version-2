<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\BusinessWalletEntry;
use App\Models\BusinessWalletPayout;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\Venue;
use App\Support\CommissionPolicy;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Append-only, integer minor-unit ledger. Old bookings never enter this ledger. */
class BusinessWalletLedger
{
    public static function enabled(): bool
    {
        if (! config('business_wallet.enabled')) {
            return false;
        }
        if (! app()->bound('business_wallet.schema_ready')) {
            app()->instance('business_wallet.schema_ready', Schema::hasTable('business_wallets'));
        }

        return app('business_wallet.schema_ready');
    }

    public static function uses(Booking $b): bool
    {
        return in_array($b->financial_context['wallet_version'] ?? 0, [1, 2], true) && ($b->financial_context['operator'] ?? null) === 'provider' && ! empty($b->financial_context['business_id']);
    }

    public static function offlineRate($listing): array
    {
        return CommissionPolicy::resolve($listing, 'offline');
    }

    public function wallet(int $businessId, string $currency): BusinessWallet
    {
        abort_unless(preg_match('/^[A-Z]{3}$/D', $currency), 422, 'A valid booking currency is required.');
        $b = Business::findOrFail($businessId);
        $zone = Venue::where('business_id', $businessId)->whereNotNull('timezone_override')->value('timezone_override');
        if (! $zone || ! in_array($zone, timezone_identifiers_list(), true)) {
            $zones = $b->country?->iso2 ? \DateTimeZone::listIdentifiers(\DateTimeZone::PER_COUNTRY, strtoupper($b->country->iso2)) : [];
            $zone = $zones[0] ?? 'Asia/Qatar';
        }

        $profile = $b->wallet_bank_profile;
        $defaults = ['timezone' => $zone];
        if ($profile) {
            $bank = $profile['bank'];
            $defaults += ['bank_details'=>$bank, 'bank_country'=>$bank['country'], 'bank_last4'=>substr($bank['iban'] ?? $bank['account'], -4),
                'bank_updated_by'=>$profile['updated_by'], 'bank_updated_at'=>$profile['updated_at'], 'auto_payout'=>$profile['auto_payout']];
        }
        return BusinessWallet::firstOrCreate(['business_id' => $businessId, 'currency' => $currency], $defaults);
    }

    public function entry(BusinessWallet $w, string $key, string $type, int $amount, $available, array $extra = []): BusinessWalletEntry
    {
        $available = CarbonImmutable::parse($available)->setTimezone(config('app.timezone'));

        if (!array_key_exists('stripe_settlement_required', $extra)) {
            $extra['stripe_settlement_required'] = !empty($extra['payment_id']) && in_array($type, [
                'online_payment', 'platform_fee', 'processing_fee', 'refund', 'fee_reversal', 'processor_reversal', 'processor_recovery',
            ], true) && ($extra['metadata']['timing'] ?? 'held') !== 'immediate';
        }

        return BusinessWalletEntry::firstOrCreate(['event_key' => $key], $extra + ['wallet_id' => $w->id, 'type' => $type, 'amount_minor' => $amount, 'available_at' => $available, 'description' => $type]);
    }

    public function offline(Booking $b): void
    {
        if (! self::uses($b) || ! ($b->financial_context['offline_fee_assessed'] ?? false)) {
            return;
        }
        if (SettlementWalletLedger::uses($b)) {
            app(SettlementWalletLedger::class)->offline($b);
            return;
        }
        $w = $this->wallet($b->financial_context['business_id'], strtoupper($b->currency));
        DB::transaction(function () use ($w, $b) {
            BusinessWallet::whereKey($w->id)->lockForUpdate()->firstOrFail();
            $fee = (int) $b->financial_context['offline_fee_minor'];
            $entry = $this->entry($w, 'offline:'.$b->id, 'offline_fee', -$fee, now(), ['booking_id' => $b->id, 'channel' => 'admin', 'description' => 'Offline booking fee · '.$b->booking_id, 'metadata' => ['rate' => $b->financial_context['offline_fee_rate'], 'terms_version' => 'offline-fee-v1', 'accepted_by' => $b->created_by]]);
            if ($entry->wasRecentlyCreated && $fee > 0) {
                $this->chargeRecord($b, $entry, 'offline_fee', $fee);
            }
        });
    }

    public function online(Booking $b, array $receiptIds, bool $feeAlreadyPaid = false): void
    {
        if (! self::uses($b)) {
            return;
        }
        if (SettlementWalletLedger::uses($b)) {
            foreach (Payment::whereIn('id', $receiptIds)->where('booking_id', $b->id)->get() as $p) {
                app(SettlementWalletLedger::class)->sync($p);
            }
            return;
        }
        $w = $this->wallet($b->financial_context['business_id'], strtoupper($b->currency));
        DB::transaction(function () use ($w, $b, $receiptIds, $feeAlreadyPaid) {
            BusinessWallet::whereKey($w->id)->lockForUpdate()->firstOrFail();
            $receipts = Payment::whereIn('id', $receiptIds)->where('booking_id', $b->id)->where('status', 'paid')->where('method', 'online')->orderBy('id')->get();
            $fee = ($feeAlreadyPaid || ($b->financial_context['channel'] ?? null) === 'admin') ? 0 : max(0, (int) ($b->financial_context['net_fee_minor'] ?? $b->commission_fee_minor ?? 0) + (int) $w->entries()->where('booking_id', $b->id)->where('type', 'platform_fee')->sum('amount_minor'));
            foreach ($receipts as $i => $p) {
                if ($w->entries()->where('event_key', 'receipt:'.$p->id)->exists()) {
                    continue;
                }
                $amount = Money::toMinor($p->amount, $p->currency);
                $part = ($p->financial_context['collection_fee'] ?? false) ? SettlementWalletLedger::bookingFee($p) : min($fee, $amount);
                $fee -= $part;
                $at = ($p->paid_at ?? $p->updated_at)->copy();
                $extra = ['booking_id' => $b->id, 'payment_id' => $p->id, 'channel' => $b->financial_context['channel'] ?? 'marketplace', 'metadata' => ['charge_id' => $p->charge_id, 'fee_minor' => $part, 'release_policy' => 'stripe_automatic_payout']];
                $this->entry($w, 'receipt:'.$p->id, 'online_payment', $amount, $at, $extra + ['description' => 'Online payment · '.$b->booking_id]);
                $this->entry($w, 'fee:'.$p->id, 'platform_fee', -$part, $at, $extra + ['description' => 'Bookboll fee · '.$b->booking_id]);
                if ($p->processor_adjustment) {
                    $this->processorPayment($w, $p, $p->processor_adjustment);
                }
                $this->processingFee($w, $p);
            }
        });
    }

    /** Actual processing costs remain after refunds; only their maturity moves to now. */
    public function processingFee(BusinessWallet $w, Payment $p): void
    {
        $cost = $p->processing_cost;
        if (($cost['status'] ?? '') !== 'confirmed' || ($cost['payer'] ?? '') !== 'provider') return;
        $credit = $w->entries()->where('event_key', 'receipt:'.$p->id)->first();
        if (!$credit) return;
        $refund = $p->payment_refund_id ? PaymentRefund::find($p->payment_refund_id) : null;
        $reversed = ($refund && !in_array($refund->status, ['failed','canceled'], true)) || (int)($p->processor_adjustment['loss_minor'] ?? 0) > 0;
        foreach (['held', 'immediate'] as $timing) {
            $rows = $w->entries()->where('metadata->processing_payment', $p->id)->where('metadata->timing', $timing);
            $target = ($timing === 'immediate') === (bool)$reversed ? -(int)$cost['amount_minor'] : 0;
            $delta = $target - (int)(clone $rows)->sum('amount_minor');
            if (!$delta) continue;
            $this->entry($w, 'processing:'.$p->id.':'.$timing.':'.((clone $rows)->count()+1), 'processing_fee', $delta,
                $timing === 'held' ? $credit->available_at : now(), ['payment_id'=>$p->id, 'booking_id'=>$p->booking_id,
                    'channel'=>$p->financial_context['channel'] ?? null, 'description'=>($delta<0?'Stripe processing fee':'Processing fee timing / adjustment').' · '.$p->booking->booking_id,
                    'metadata'=>['processing_payment'=>$p->id, 'timing'=>$timing, 'balance_transaction_id'=>$cost['balance_transaction_id'], 'charge_id'=>$p->charge_id]]);
        }
    }

    public function pendingProcessingCosts(BusinessWallet $w): int
    {
        $legacy = Payment::where('financial_context->business_id', $w->business_id)->where('currency', $w->currency)
            ->where('financial_context->processing_fee_policy', StripeProcessingFees::POLICY)
            ->where('financial_context->wallet_version', 1)->where('method', 'online')->whereNotNull('charge_id')
            ->whereIn('type', ['full','remaining'])->where(fn ($q) => $q->whereNull('processing_cost')->orWhere('processing_cost->status', '!=', 'confirmed'))->count();
        return $legacy + app(SettlementWalletLedger::class)->pending($w->business_id);
    }

    /** Called with the wallet lock held, including when a delayed receipt settles after a reversal. */
    public function processorPayment(BusinessWallet $w, Payment $p, array $adjustment): void
    {
        $amount = Money::toMinor($p->amount, $p->currency);
        $part = (int) $adjustment['loss_minor'];
        $credit = $w->entries()->where('event_key', 'receipt:'.$p->id)->first();
        $fee = $credit ? (int) ($credit->metadata['fee_minor'] ?? 0) : (in_array($p->type, ['deposit', 'commission'], true) ? $amount : (int) ($p->financial_context['net_fee_minor'] ?? 0));
        $feeLoss = min($fee, (int) round($part * $fee / max(1, $amount)));
        $adjustment['fee_loss_minor'] = $feeLoss;
        $adjustment['provider_loss_minor'] = $part - $feeLoss;
        $key = 'processor:'.$p->id;
        $entries = $w->entries()->where('metadata->processor_key', $key);
        $prior = (int) (clone $entries)->sum('amount_minor');
        $target = $credit ? -($part - $feeLoss) : 0;
        $delta = $target - $prior;
        if ($delta !== 0) {
            $this->entry($w, $key.':'.((clone $entries)->count() + 1), $delta < 0 ? 'processor_reversal' : 'processor_recovery', $delta, $credit?->available_at ?? now(), [
                'booking_id' => $p->booking_id, 'payment_id' => $p->id, 'channel' => $p->booking->financial_context['channel'],
                'description' => ($delta < 0 ? 'Stripe refund / disputed earnings' : 'Stripe reversal resolved · earnings restored').' · '.$p->booking->booking_id,
                'metadata' => ['processor_key' => $key, 'charge_id' => $p->charge_id, 'dispute_id' => $adjustment['dispute_id'] ?? null, 'state' => $adjustment['state']]]);
        }
        if ($p->processor_adjustment !== $adjustment) {
            $p->forceFill(['processor_adjustment' => $adjustment])->saveQuietly();
        }
        $this->processingFee($w, $p);
    }

    /** Refunds reserve balance while Stripe is pending; failure appends a release. */
    public function refund(PaymentRefund $refund, string $state): void
    {
        foreach (Payment::whereIn('id', $refund->payment_ids)->where('source_type', 'membership')->get() as $membership) {
            app(MembershipWalletLedger::class)->sync($membership);
        }
        $payments = Payment::whereIn('id', $refund->payment_ids)->with('booking')->get()->filter(fn ($p) => $p->booking && self::uses($p->booking) && $p->method === 'online' && in_array($p->type, ['full', 'remaining', 'deposit'], true));
        foreach ($payments->filter(fn ($p) => SettlementWalletLedger::uses($p->booking)) as $p) {
            app(SettlementWalletLedger::class)->sync($p, $refund, $state);
        }
        $payments = $payments->reject(fn ($p) => SettlementWalletLedger::uses($p->booking));
        foreach ($payments->groupBy(fn ($p) => $p->booking->financial_context['business_id']) as $group) {
            $w = $this->wallet($group->first()->booking->financial_context['business_id'], $refund->currency);
            DB::transaction(function () use ($w, $group, $refund, $state) {
                BusinessWallet::whereKey($w->id)->lockForUpdate()->firstOrFail();
                foreach ($group as $p) {
                    $key = 'refund:'.$refund->id.':'.$p->id;
                    $original = $w->entries()->where('event_key', 'receipt:'.$p->id)->first();
                    $failed = in_array($state, ['failed', 'canceled'], true);
                    $held = $w->entries()->where('event_key', $key)->first();
                    if ($failed) {
                        if ($held) {
                            foreach ($w->entries()->whereIn('event_key', [$key, $key.':fee', $key.':retained'])->get() as $entry) {
                                $this->entry($w, $entry->event_key.':release', 'refund_failed', -$entry->amount_minor, $entry->available_at, ['stripe_settlement_required'=>$entry->stripe_settlement_required, 'booking_id' => $p->booking_id, 'payment_id' => $p->id, 'description' => 'Refund failed · balance restored']);
                            }
                        }

                        $this->processingFee($w, $p);
                        continue;
                    }
                    $amount = Money::toMinor($p->amount, $p->currency);
                    $fee = $original ? (int) ($original->metadata['fee_minor'] ?? 0) : ($p->type === 'deposit' ? $amount : 0);
                    $base = ['booking_id' => $p->booking_id, 'payment_id' => $p->id, 'channel' => $p->booking->financial_context['channel'] ?? null, 'metadata' => ['refund_id' => $refund->id, 'requested_for' => $refund->requested_for]];
                    // Unwind the original held earning first, keeping held totals non-negative.
                    $this->entry($w, $key, 'refund', $original ? -$amount : 0, $original?->available_at ?? now(), $base + ['description' => 'Refund · '.$p->booking->booking_id]);
                    if ($original) {
                        $this->entry($w, $key.':fee', 'fee_reversal', $fee, $original->available_at, $base + ['description' => 'Original fee allocation reversed']);
                    }
                    if ($refund->retainsBookbollFee()) {
                        $retained = $this->entry($w, $key.':retained', 'retained_fee', -$fee, now(), $base + ['description' => 'Provider-requested refund · Bookboll fee retained']);
                        if ((int)$refund->policy_version<4 && $state === 'succeeded' && $fee > 0 && empty($retained->metadata['charge_record_id'])) {
                            $this->chargeRecord($p->booking, $retained, 'retained_refund_fee', $fee);
                        }
                    }
                    $this->processingFee($w, $p);
                }
            });
        }
    }

    public function balances(BusinessWallet $w, $cutoff = null): array
    {
        app(FinancialHandoverAccounting::class)->synchronize($w->business_id);
        $cutoff = CarbonImmutable::parse($cutoff ?? now())->setTimezone(config('app.timezone'));
        $released = $w->entries()->releasedBy($cutoff)->select('business_wallet_entries.id');
        // One database snapshot: a concurrent Stripe update must not count the
        // same share in both cards, or temporarily drop it from the wallet total.
        $totals = $w->entries()->selectRaw('COALESCE(SUM(amount_minor),0) AS total_minor,
            COALESCE(SUM(CASE WHEN id IN ('.$released->toSql().') THEN amount_minor ELSE 0 END),0) AS eligible_minor',
            $released->getBindings())->first();
        $eligible = (int) $totals->eligible_minor;
        $hold = (int) $totals->total_minor - $eligible;
        $reserved = (int) $w->payouts()->where('status', 'pending')->sum('amount_minor');
        $transferring = (int) $w->payouts()->where('status', 'pending')->whereHas('wiseTransfer', fn ($q) => $q->whereNotNull('submitted_at'))->sum('amount_minor');
        $sent = (int) $w->payouts()->where('status', 'paid')->whereDoesntHave('wiseTransfer', fn ($q) => $q->whereIn('status',['return_pending','needs_review']))->sum('amount_minor');
        $returnPending = (int)$w->payouts()->where('status','paid')->whereHas('wiseTransfer',fn($q)=>$q->whereIn('status',['return_pending','needs_review']))->sum('amount_minor');
        $nextMonth = $w->nextPayoutMonth();
        $end = $nextMonth->subMicrosecond()->setTimezone(config('app.timezone'));
        $forecast = $eligible - $reserved;
        $availability = app(StripeWalletAvailability::class)->forecast($w, $cutoff);

        return [
            'payout_schedule' => app(ProviderPayoutSchedule::class)->periods($w, $cutoff),
            'balance_minor' => $eligible + $hold,
            'available_minor' => $eligible - $reserved,
            // Pending payout reservations are not debt. A refund after payment
            // can make the actual cleared ledger negative until future income.
            'owed_minor' => max(0, -$eligible),
            'on_hold_minor' => $hold,
            'month_end' => $end->utc()->toIso8601String(),
            'month_end_minor' => max(0, $forecast),
            'clearing_this_month_minor' => 0,
            'next_month_end' => $nextMonth->endOfMonth()->utc()->toIso8601String(),
            'next_month_minor' => 0,
            'next_month_hold_minor' => 0,
            'under_process_minor' => max(0, $hold),
            'awaiting_payout_minor' => $reserved,
            'payout_review_minor' => $reserved - $transferring,
            'payout_processing_minor' => $transferring,
            'payout_sent_minor' => $sent,
            'payout_return_pending_minor' => $returnPending,
            'processing_costs_pending' => $this->pendingProcessingCosts($w),
        ] + $availability;
    }

    public function requestMonthEnd(BusinessWallet $w, ?CarbonImmutable $clock = null): ?BusinessWalletPayout
    {
        return $this->requestDue($w, $clock);
    }

    public function requestDue(BusinessWallet $w, ?CarbonImmutable $clock = null): ?BusinessWalletPayout
    {
        return DB::transaction(function () use ($w, $clock) {
            app(FinancialHandoverAccounting::class)->lockPayoutOwner();
            Business::whereKey($w->business_id)->lockForUpdate()->firstOrFail();
            $w = BusinessWallet::whereKey($w->id)->lockForUpdate()->firstOrFail();
            $schedule = app(ProviderPayoutSchedule::class)->periods($w, $clock ?? CarbonImmutable::now());
            $start = $schedule['closed_start'];
            $end = $schedule['closed_end'];
            $cutoff = CarbonImmutable::parse($end,$w->timezone)->endOfDay()->utc();
            $cycle = substr($end,0,7);
            // A cancelled period stays closed. Undated legacy requests cover the whole month.
            if ($schedule['paused'] || !$w->bank_details || $w->payouts()->where('cycle',$cycle)
                ->where(fn ($q)=>$q->whereNull('period_end')->orWhere('period_end',$end))->exists()) {
                return null;
            }
            // Paid requests no longer reserve funds. A late payout still consumes
            // the earlier period’s earnings. Newly matured money cannot replace it.
            $paidSinceCutoff = (int) $w->entries()->whereIn('type', ['payout','payout_return'])
                ->where('available_at', '>', $cutoff->setTimezone(config('app.timezone')))->sum('amount_minor');
            // Later debits/refunds must reduce an overdue payout too.
            $amount = min($this->balances($w, $cutoff)['available_minor'] + $paidSinceCutoff, $this->balances($w)['available_minor']);
            if ($amount <= 0 || ($w->currency==='AUD' && $amount < $schedule['closed_minimum_minor']) || $this->pendingProcessingCosts($w) > 0) {
                return null;
            }

            $payout = $w->payouts()->create(['cycle' => $cycle, 'amount_minor' => $amount, 'bank_snapshot' => $w->bank_details,
                'period_start'=>$start, 'period_end'=>$end, 'automatic_period'=>$w->id.':'.$end,
                'statement_snapshot'=>app(ProviderWalletReport::class)->snapshot($w, $cutoff, $amount, null, $start)]);
            PayoutNotifications::changed($payout);
            return $payout;
        });
    }

    public function replacement(BusinessWalletPayout $original): BusinessWalletPayout
    {
        return DB::transaction(function () use ($original) {
            app(FinancialHandoverAccounting::class)->lockPayoutOwner();
            Business::whereKey($original->wallet->business_id)->lockForUpdate()->firstOrFail();
            $w = BusinessWallet::whereKey($original->wallet_id)->lockForUpdate()->firstOrFail();
            $p = BusinessWalletPayout::whereKey($original->id)->lockForUpdate()->firstOrFail();
            if ($existing = BusinessWalletPayout::where('replacement_of',$p->id)->first()) return $existing;
            abort_unless(in_array($p->status,['cancelled','returned'],true),409,'Only cancelled or reconciled returned payouts can be replaced.');
            abort_if($p->wiseTransfer?->submitted_at && !$p->wiseTransfer?->resolved_at,409,'Confirm the Wise return before creating another request.');
            abort_unless($w->bank_details,422,'The business owner must save receiving bank details first.');
            abort_if($this->pendingProcessingCosts($w)>0,409,'Wait for outstanding settlement and fee conversions before recalculating.');
            abort_if($w->payouts()->where('cycle',$p->cycle)->whereIn('status',['pending','paid'])
                ->when($p->period_end,fn($q)=>$q->where(fn($r)=>$r->whereNull('period_end')->orWhere('period_end',$p->period_end)))
                ->exists(),409,'There is already an active or completed request for this period.');
            $cutoff = $p->period_end ? CarbonImmutable::parse($p->period_end,$w->timezone)->endOfDay()->utc()
                : CarbonImmutable::parse($p->cycle.'-01',$w->timezone)->endOfMonth()->utc();
            $since = (int)$w->entries()->whereIn('type',['payout','payout_return'])->where('available_at','>',$cutoff->setTimezone(config('app.timezone')))->sum('amount_minor');
            $amount = min($this->balances($w,$cutoff)['available_minor']+$since,$this->balances($w)['available_minor']);
            abort_unless($amount>0,409,'There is no eligible balance for a replacement payout.');
            $replacement = $w->payouts()->create(['cycle'=>$p->cycle,'amount_minor'=>$amount,'bank_snapshot'=>$w->bank_details,
                'period_start'=>$p->period_start,'period_end'=>$p->period_end,
                'statement_snapshot'=>app(ProviderWalletReport::class)->snapshot($w, $cutoff, $amount, null, $p->period_start),
                'sandbox_only'=>$p->sandbox_only,'replacement_of'=>$p->id,'notes'=>'Replacement for request #'.$p->id.'. Awaiting approval.']);
            PayoutNotifications::changed($replacement);
            return $replacement;
        });
    }

    public function markPaid(BusinessWalletPayout $p, int $actor, string $notes, ?string $receipt): BusinessWalletPayout
    {
        return DB::transaction(function () use ($p, $actor, $notes, $receipt) {
            app(FinancialHandoverAccounting::class)->lockPayoutOwner();
            Business::whereKey(BusinessWallet::findOrFail($p->wallet_id)->business_id)->lockForUpdate()->firstOrFail();
            $w = BusinessWallet::whereKey($p->wallet_id)->lockForUpdate()->firstOrFail();
            $p = BusinessWalletPayout::whereKey($p->id)->lockForUpdate()->firstOrFail();
            abort_unless($p->status === 'pending', 409, 'This payout has already been processed.');
            abort_if($p->wiseTransfer()->whereNotNull('submitted_at')->exists(), 409, 'This payout was submitted to Wise. Refresh its status; do not pay it manually again.');
            abort_if($this->pendingProcessingCosts($w) > 0, 409, 'Stripe settlement or fee conversion is still pending. Wait for confirmation before transferring.');
            abort_if($this->balances($w)['available_minor'] < 0, 409, 'New charges or refunds reduced the balance. Cancel this request and generate a revised payout before transferring.');
            app(CustomerBookingCredit::class)->assertPayoutBacking();
            $holds = BookbollTreasury::reservations();
            if ($holds['total_minor'] > 0 || $holds['unverified_refunds']) {
                $checks = app(PayoutReconciliation::class);
                $cash = $w->currency === 'AUD' && $p->sandbox_only ? $checks->sandboxCash() : null;
                abort_if($cash === null, 409, 'Verify bank coverage of customer funds before marking this payout paid.');
                $checks->requireCoverage($cash, $p->amount_minor);
            }
            $this->entry($w, 'payout:'.$p->id, 'payout', -$p->amount_minor, now(), ['payout_id' => $p->id, 'description' => 'Bank payout · '.$p->period_label, 'metadata' => ['paid_by' => $actor, 'notes' => $notes]]);
            $p->update(['status' => 'paid', 'paid_by' => $actor, 'paid_at' => now(), 'notes' => $notes, 'receipt_path' => $receipt]);
            PayoutNotifications::changed($p);

            return $p->fresh();
        });
    }

    private function chargeRecord(Booking $b, BusinessWalletEntry $entry, string $type, int $fee): void
    {
        // A business charge is not a customer receipt; no booking FK or booking-status events.
        $owner = Business::find($b->financial_context['business_id'])?->owner_id;
        $p = Payment::withoutEvents(fn () => Payment::create(['user_id' => $owner ?: ($b->created_by ?: $b->user_id), 'created_by' => auth()->id(), 'type' => $type, 'source_type' => 'wallet_fee', 'date' => now()->toDateString(), 'paid_at' => now(),
            'amount' => Money::toMajor($fee, $b->currency), 'currency' => $b->currency, 'recipient' => '@bookboll', 'method' => 'wallet', 'status' => 'paid',
            'payment_id' => 'WALLET-'.$entry->id, 'notes' => $entry->description, 'financial_context' => array_merge($b->financial_context,[
                'wallet_charge' => true, 'wallet_entry_id' => $entry->id, 'wallet_booking_id' => $b->id, 'booking_ref' => $b->booking_id,
                'venue_name' => $b->venue?->name, 'listing_id' => $b->listing_id, 'listing_name' => $b->listing?->name,
                'fee_rate' => $type === 'offline_fee' ? $b->financial_context['offline_fee_rate'] : ($b->financial_context['fee_rate'] ?? null)])]));
        $entry->update(['metadata' => array_merge($entry->metadata ?? [],['charge_record_id' => $p->id])]);
    }
}
