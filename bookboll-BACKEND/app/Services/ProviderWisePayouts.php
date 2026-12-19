<?php
namespace App\Services;

use App\Models\{BookbollTreasuryAccount, Business, BusinessWallet, BusinessWalletPayout, ProviderWiseTransfer};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProviderWisePayouts
{
    public function __construct(private WiseProviderGateway $wise, private BusinessWalletLedger $ledger) {}

    public function eligible(BusinessWalletPayout $p): bool
    {
        return $this->wise->configured() && $p->sandbox_only && $p->wallet->currency === 'AUD'
            && ($p->bank_snapshot['country'] ?? '') === 'AU';
    }

    private function guard(BusinessWalletPayout $p): void
    {
        abort_unless($this->eligible($p), 423, 'Wise transfers are not available for this payout. No transfer was created.');
        $bank = $p->bank_snapshot;
        abort_unless(is_string($bank['holder'] ?? null) && trim($bank['holder']) !== ''
            && preg_match('/^[0-9]{6}$/D', $bank['routing'] ?? '') && preg_match('/^[0-9]{5,10}$/D', $bank['account'] ?? ''), 422, 'This payout needs a valid Australian BSB and account number.');
    }

    private function lockedPayout(int $id): BusinessWalletPayout
    {
        app(FinancialHandoverAccounting::class)->lockPayoutOwner();
        $p = BusinessWalletPayout::whereKey($id)->lockForUpdate()->firstOrFail();
        Business::whereKey($p->wallet->business_id)->lockForUpdate()->firstOrFail();
        BusinessWallet::whereKey($p->wallet_id)->lockForUpdate()->firstOrFail();
        return BusinessWalletPayout::whereKey($id)->lockForUpdate()->firstOrFail();
    }

    private function payable(BusinessWalletPayout $p, ?int $bankCash = null, int $debit = 0): void
    {
        $credit = app(CustomerBookingCredit::class);
        if ($bankCash === null) $credit->assertPayoutBacking();
        else app(PayoutReconciliation::class)->requireCoverage($bankCash, $debit, 409, $credit->payoutBalances());
        abort_unless($p->status === 'pending' && $p->amount_minor > 0, 409, 'This payout is no longer pending.');
        abort_if($this->ledger->balances($p->wallet)['available_minor'] < 0 || $this->ledger->pendingProcessingCosts($p->wallet) > 0,
            409, 'Refunds, charges or unsettled fees reduced the available balance. Cancel and recalculate this request before sending.');
    }

    public function quote(BusinessWalletPayout $p, int $actor): ProviderWiseTransfer
    {
        $this->guard($p);
        return DB::transaction(function () use ($p, $actor) {
            $p = $this->lockedPayout($p->id); $this->guard($p); $this->payable($p);
            $t = ProviderWiseTransfer::firstOrCreate(['payout_id'=>$p->id], ['request_key'=>(string)Str::uuid(),
                'profile_id'=>(int)config('bookboll_balance.sandbox_profile_id'), 'balance_id'=>(int)config('bookboll_balance.sandbox_balance_id'),
                'bank_snapshot'=>$p->bank_snapshot, 'debit_minor'=>$p->amount_minor, 'created_by'=>$actor]);
            abort_if($t->submitted_at, 409, 'This payout was already submitted. Refresh the existing Wise transfer.');
            abort_unless($t->bank_snapshot === $p->bank_snapshot && $t->debit_minor === $p->amount_minor, 409, 'The saved payout changed. Review it again.');
            $this->wise->recipient($t);
            $t->update($this->wise->providerQuote($t) + ['last_error'=>null]);
            return $t->fresh();
        });
    }

    public function fingerprint(ProviderWiseTransfer $t): string
    {
        return hash('sha256', json_encode([$t->id, $t->request_key, $t->bank_snapshot, $t->recipient_id, $t->profile_id, $t->balance_id,
            $t->debit_minor, $t->fee_minor, $t->target_minor, $t->quote_id, $t->expires_at?->toIso8601String()]));
    }

    public function submit(BusinessWalletPayout $p, string $fingerprint): ProviderWiseTransfer
    {
        $this->guard($p);
        $t = $p->wiseTransfer()->firstOrFail();
        abort_if($t->cancel_requested_at || $t->resolved_at,409,'This transfer is cancelled or being reviewed for cancellation. It cannot be submitted again.');
        abort_unless(hash_equals($this->fingerprint($t), $fingerprint), 409, 'The quote changed. Review its amounts and bank details again.');
        $this->wise->guard($t);
        if (!$t->submitted_at) {
            $this->wise->verifyRecipient($t);
            // The same pool lock serializes company and provider reservations.
            app(BookbollTreasury::class)->account('recorded');
            $pool = app(BookbollTreasury::class)->account('wise_sandbox');
            DB::transaction(function () use ($t, $pool, $fingerprint) {
                BookbollTreasuryAccount::where('mode','recorded')->lockForUpdate()->first();
                $pool = BookbollTreasuryAccount::whereKey($pool->id)->lockForUpdate()->firstOrFail();
                $p = $this->lockedPayout($t->payout_id);
                $t = ProviderWiseTransfer::whereKey($t->id)->lockForUpdate()->firstOrFail();
                if ($t->submitted_at) return;
                abort_unless(hash_equals($this->fingerprint($t), $fingerprint), 409, 'The quote changed. Review it again.');
                abort_unless($t->bank_snapshot === $p->bank_snapshot && $t->debit_minor === $p->amount_minor, 409, 'This payout changed after review.');
                abort_unless($t->expires_at?->isFuture(), 409, 'The quote expired. Get a new Wise quote.');
                $cash = $this->wise->cash();
                $this->payable($p, $cash, $t->debit_minor);
                if (!$pool->entries()->exists()) $pool->entries()->create(['event_key'=>'wise-sandbox-opening', 'type'=>'opening', 'amount_minor'=>$cash,
                    'description'=>'Wise sandbox pool opening balance — test funds only', 'metadata'=>['balance_id'=>$t->balance_id]]);
                abort_unless(app(BookbollTreasury::class)->balances($pool)['available_minor'] >= $t->debit_minor, 409, 'The funds are reserved for other transfers.');
                $t->update(['status'=>'processing', 'submitted_at'=>now(), 'history'=>[['status'=>'submitted','at'=>now()->toIso8601String()]]]);
                PayoutNotifications::changed($p);
            });
        }
        try {
            // Persistent UUID recovers an ambiguous creation without a second transfer.
            DB::transaction(function () use ($t) {
                $t = ProviderWiseTransfer::whereKey($t->id)->lockForUpdate()->firstOrFail();
                if (!$t->external_id) $t->update(['external_id'=>$this->wise->createProvider($t)]);
            });
            $attempt = DB::transaction(function () use ($t) {
                app(FinancialHandoverAccounting::class)->lockPayoutOwner();
                $t = ProviderWiseTransfer::whereKey($t->id)->lockForUpdate()->firstOrFail();
                abort_if($t->cancel_requested_at || $t->resolved_at,409,'This transfer is being cancelled and cannot be funded.');
                if ($t->funding_attempted_at || $t->sent_at) return false;
                abort_unless($t->bank_snapshot === $t->payout->bank_snapshot && $t->debit_minor === $t->payout->amount_minor,
                    409, 'The approved payout changed. Funding is on hold.');
                $this->wise->verifyRecipient($t);
                // The submitted transfer already counts in poolReservations().
                $this->payable($t->payout, $this->wise->cash());
                $t->update(['funding_attempted_at'=>now()]);
                return true;
            });
            if ($attempt) $this->wise->fundProvider($t->fresh());
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $t->fresh()->update(['last_error'=>$e->getMessage(), 'status'=>'needs_review']);
            PayoutNotifications::changed($p);
            throw $e;
        }
        return $t->fresh();
    }

    public function refresh(ProviderWiseTransfer $t): ProviderWiseTransfer
    {
        $this->guard($t->payout);
        $r = $this->wise->providerStatus($t);
        $evidence = null; $evidenceError = null;
        if (in_array($r['status'] ?? '', ['cancelled','funds_refunded'], true)) {
            try { $evidence = $this->wise->returnEvidence($t); }
            catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $evidenceError = $e->getMessage(); }
        }
        return DB::transaction(function () use ($t, $r, $evidence, $evidenceError) {
            app(FinancialHandoverAccounting::class)->lockPayoutOwner();
            $pool = BookbollTreasuryAccount::where('mode','wise_sandbox')->lockForUpdate()->firstOrFail();
            $p = $this->lockedPayout($t->payout_id);
            $t = ProviderWiseTransfer::whereKey($t->id)->lockForUpdate()->firstOrFail();
            $status = $r['status'] ?? '';
            // A stale external response must never undo a reconciled cancellation/return.
            if ($t->resolved_at && !in_array($status, ['cancelled','funds_refunded'], true)) {
                $t->update(['synced_at'=>now()]);
                return $t->fresh();
            }
            $next = match ($status) {
                'outgoing_payment_sent' => 'sent',
                'cancelled','funds_refunded','bounced_back' => 'return_pending',
                'incoming_payment_waiting' => $t->cancel_requested_at ? 'cancellation_pending' : 'awaiting_funding',
                'processing','funds_converted','outgoing_payment_waiting' => 'processing',
                default => 'needs_review',
            };
            if (($r['hasActiveIssues'] ?? false) && $next === 'processing') $next = 'needs_review';
            // A stale processing response cannot undo a confirmed sent transfer.
            if ($t->sent_at && in_array($next, ['processing','awaiting_funding'], true)) $next = $t->status;
            if ($next === 'sent' && !$t->sent_at) {
                abort_unless($p->status === 'pending', 409, 'This request changed outside its Wise transfer. Reconcile before continuing.');
                // Actual outgoing money must be recorded even if a later refund made this wallet negative.
                $this->recordDebit($p,$t,$pool);
                $p->update(['status'=>'paid', 'paid_by'=>$t->created_by, 'paid_at'=>now(), 'notes'=>'Wise sent transfer '.$t->external_id.'. Recipient AUD '.number_format($t->target_minor/100,2).'; Wise fee AUD '.number_format($t->fee_minor/100,2).'.']);
                $t->sent_at = now();
            }
            if ($evidence && $status === 'cancelled' && $evidence['unfunded'] && !$t->sent_at && !$t->returned_minor) {
                $next = 'cancelled'; $t->resolved_at ??= now(); $t->return_evidence = $evidence;
                $p->update(['status'=>'cancelled','notes'=>$t->cancel_reason ?: 'Wise cancelled the transfer before funding. The wallet reservation was released.']);
            } elseif ($evidence && $evidence['debit_confirmed'] && $evidence['returned_minor'] > 0) {
                abort_if($evidence['returned_minor'] < $t->returned_minor,409,'Wise return evidence changed. The previously credited return is preserved.');
                $this->recordDebit($p,$t,$pool);
                $delta = $evidence['returned_minor'] - $t->returned_minor;
                if ($delta > 0) {
                    $event = 'payout-return:'.$p->id.':'.$evidence['returned_minor'];
                    $meta = ['wise_transfer_id'=>$t->external_id,'returned_minor'=>$evidence['returned_minor'],
                        'unreturned_minor'=>$t->debit_minor-$evidence['returned_minor'],'currency'=>'AUD','sandbox_only'=>(bool)$p->sandbox_only];
                    $this->ledger->entry($p->wallet,$event,'payout_return',$delta,now(),[
                        'payout_id'=>$p->id,'description'=>'Bank payout returned · '.$p->period_label,'metadata'=>$meta]);
                    $pool->entries()->firstOrCreate(['event_key'=>$event],['type'=>'provider_payout_return','amount_minor'=>$delta,
                        'description'=>'Provider payout returned #'.$p->id,'metadata'=>$meta+['business_id'=>$p->wallet->business_id,'payout_id'=>$p->id]]);
                }
                $t->returned_minor = $evidence['returned_minor']; $t->return_evidence = $evidence;
                $t->resolved_at ??= now(); $next = 'returned';
                $p->update(['status'=>'returned','notes'=>'Wise returned AUD '.number_format($t->returned_minor/100,2).' to the wallet. AUD '.number_format(($t->debit_minor-$t->returned_minor)/100,2).' was not returned.']);
            } elseif ($t->resolved_at) {
                $next = $t->status;
            }
            $notify = $next !== $t->status || $t->isDirty('returned_minor') || ($next==='return_pending' && $t->wise_status!==$status);
            if ($next !== $t->status) $t->history = [...($t->history ?? []), ['status'=>$next,'at'=>now()->toIso8601String()]];
            $message = match ($next) {
                'return_pending' => $evidenceError ?: 'Wise stopped or returned this transfer. The wallet stays reserved or debited until the return is confirmed in the Wise balance statement.',
                'cancellation_pending' => 'Cancellation has been requested. Funds stay reserved until Wise confirms the outcome.',
                'needs_review' => 'Wise needs attention. Funds stay reserved or debited. Open the existing transfer in Wise; do not send a replacement.',
                'awaiting_funding' => 'Open this transfer in Wise to complete its funding from the AUD balance. The wallet amount stays reserved. Do not create a separate transfer.',
                default => null,
            };
            $t->fill(['status'=>$next, 'wise_status'=>$status, 'synced_at'=>now(), 'last_error'=>$message])->save();
            if ($notify) PayoutNotifications::changed($p);
            return $t->fresh();
        });
    }

    private function recordDebit(BusinessWalletPayout $p, ProviderWiseTransfer $t, BookbollTreasuryAccount $pool): void
    {
        $metadata = ['wise_transfer_id'=>$t->external_id,'wise_fee_minor'=>$t->fee_minor,'recipient_minor'=>$t->target_minor,
            'currency'=>'AUD','sandbox_only'=>(bool)$p->sandbox_only,'paid_by'=>$t->created_by];
        $this->ledger->entry($p->wallet,'payout:'.$p->id,'payout',-$p->amount_minor,now(),[
            'payout_id'=>$p->id,'description'=>'Bank payout · '.$p->period_label,'metadata'=>$metadata]);
        $pool->entries()->firstOrCreate(['event_key'=>'provider-sandbox-payout:'.$p->id],['type'=>'provider_payout_test',
            'amount_minor'=>-$p->amount_minor,'description'=>'Provider payout #'.$p->id,
            'metadata'=>$metadata+['business_id'=>$p->wallet->business_id,'payout_id'=>$p->id]]);
    }

    public function requestCancellation(BusinessWalletPayout $p, int $actor, string $reason): ProviderWiseTransfer
    {
        $this->guard($p);
        $t = $this->refresh($p->wiseTransfer()->firstOrFail());
        abort_unless(!$t->resolved_at && !$t->sent_at && $t->wise_status === 'incoming_payment_waiting',409,
            'Wise is processing or has sent this transfer. Open it in Wise to check whether support can stop it.');
        DB::transaction(function () use ($t,$actor,$reason) {
            $t = ProviderWiseTransfer::whereKey($t->id)->lockForUpdate()->firstOrFail();
            abort_if($t->resolved_at || $t->sent_at,409,'This transfer has already completed.');
            $t->update(['cancel_requested_at'=>$t->cancel_requested_at ?? now(),'cancel_requested_by'=>$actor,
                'cancel_reason'=>$reason,'status'=>'cancellation_pending',
                'history'=>[...($t->history ?? []),['status'=>'cancellation_requested','at'=>now()->toIso8601String(),'actor_id'=>$actor,'reason'=>$reason]]]);
            PayoutNotifications::changed($t->payout);
        });
        try { $this->wise->cancelProvider($t->fresh()); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $t->fresh()->update(['last_error'=>$e->getMessage()]);
            throw $e;
        }
        return $this->refresh($t->fresh());
    }

    public function view(?ProviderWiseTransfer $t): ?array
    {
        if (!$t) return null;
        return ['status'=>$t->status, 'wise_status'=>$t->wise_status, 'external_id'=>$t->external_id,
            'debit_minor'=>$t->debit_minor, 'fee_minor'=>$t->fee_minor, 'target_minor'=>$t->target_minor, 'currency'=>'AUD',
            'expires_at'=>$t->expires_at, 'submitted_at'=>$t->submitted_at, 'sent_at'=>$t->sent_at, 'synced_at'=>$t->synced_at,
            'resolved_at'=>$t->resolved_at,'returned_minor'=>$t->returned_minor,
            'unreturned_minor'=>$t->status==='returned' ? $t->debit_minor-$t->returned_minor : null,
            'cancel_requested_at'=>$t->cancel_requested_at,'cancel_reason'=>$t->cancel_reason,
            'can_request_cancel'=>!$t->resolved_at && !$t->sent_at && $t->wise_status==='incoming_payment_waiting',
            'return_checked_at'=>$t->return_evidence['checked_at'] ?? null,
            'last_error'=>$t->last_error, 'fingerprint'=>$this->fingerprint($t), 'history'=>$t->history,
            'url'=>$t->external_id ? 'https://wise-sandbox.com/transactions/activities/by-resource/TRANSFER/'.$t->external_id : null];
    }
}
