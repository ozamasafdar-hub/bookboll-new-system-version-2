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
        abort_unless($this->eligible($p), 423, 'Wise provider testing requires a labelled sandbox payout with an AUD wallet and Australian test bank account. Real transfers remain disabled.');
        $bank = $p->bank_snapshot;
        abort_unless(is_string($bank['holder'] ?? null) && trim($bank['holder']) !== ''
            && preg_match('/^[0-9]{6}$/D', $bank['routing'] ?? '') && preg_match('/^[0-9]{5,10}$/D', $bank['account'] ?? ''), 422, 'This payout needs a valid Australian BSB and account number.');
    }

    private function lockedPayout(int $id): BusinessWalletPayout
    {
        $p = BusinessWalletPayout::findOrFail($id);
        Business::whereKey($p->wallet->business_id)->lockForUpdate()->firstOrFail();
        BusinessWallet::whereKey($p->wallet_id)->lockForUpdate()->firstOrFail();
        return BusinessWalletPayout::whereKey($id)->lockForUpdate()->firstOrFail();
    }

    private function payable(BusinessWalletPayout $p): void
    {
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
        abort_unless(hash_equals($this->fingerprint($t), $fingerprint), 409, 'The quote changed. Review its amounts and bank details again.');
        $this->wise->guard($t);
        if (!$t->submitted_at) {
            $this->wise->verifyRecipient($t);
            $cash = $this->wise->cash();
            // The same pool lock serializes company and provider reservations.
            $pool = app(BookbollTreasury::class)->account('wise_sandbox');
            DB::transaction(function () use ($t, $pool, $cash, $fingerprint) {
                $pool = BookbollTreasuryAccount::whereKey($pool->id)->lockForUpdate()->firstOrFail();
                $p = $this->lockedPayout($t->payout_id);
                $t = ProviderWiseTransfer::whereKey($t->id)->lockForUpdate()->firstOrFail();
                if ($t->submitted_at) return;
                abort_unless(hash_equals($this->fingerprint($t), $fingerprint), 409, 'The quote changed. Review it again.');
                $this->payable($p);
                abort_unless($t->bank_snapshot === $p->bank_snapshot && $t->debit_minor === $p->amount_minor, 409, 'This payout changed after review.');
                abort_unless($t->expires_at?->isFuture(), 409, 'The quote expired. Get a new Wise quote.');
                $pending = (int)ProviderWiseTransfer::where('profile_id', $t->profile_id)->where('balance_id', $t->balance_id)->whereNotNull('submitted_at')->whereNull('sent_at')->sum('debit_minor');
                $companyPending = (int)$pool->transfers()->whereIn('status',['reserved','processing','bounced_back','needs_review'])->sum('debit_minor');
                abort_unless($cash - $pending - $companyPending >= $t->debit_minor, 409, 'The Wise sandbox pool is insufficient after other reserved transfers.');
                if (!$pool->entries()->exists()) $pool->entries()->create(['event_key'=>'wise-sandbox-opening', 'type'=>'opening', 'amount_minor'=>$cash,
                    'description'=>'Wise sandbox pool opening balance — test funds only', 'metadata'=>['balance_id'=>$t->balance_id]]);
                abort_unless(app(BookbollTreasury::class)->balances($pool)['available_minor'] >= $t->debit_minor, 409, 'Other transfers have reserved the sandbox funds.');
                $t->update(['status'=>'processing', 'submitted_at'=>now(), 'history'=>[['status'=>'submitted','at'=>now()->toIso8601String()]]]);
            });
        }
        try {
            // Persistent UUID recovers an ambiguous creation without a second transfer.
            DB::transaction(function () use ($t) {
                $t = ProviderWiseTransfer::whereKey($t->id)->lockForUpdate()->firstOrFail();
                if (!$t->external_id) $t->update(['external_id'=>$this->wise->createProvider($t)]);
            });
            $attempt = DB::transaction(function () use ($t) {
                $t = ProviderWiseTransfer::whereKey($t->id)->lockForUpdate()->firstOrFail();
                if ($t->funding_attempted_at || $t->sent_at) return false;
                $t->update(['funding_attempted_at'=>now()]);
                return true;
            });
            if ($attempt) $this->wise->fundProvider($t->fresh());
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $t->fresh()->update(['last_error'=>$e->getMessage(), 'status'=>'needs_review']);
            throw $e;
        }
        return $t->fresh();
    }

    public function refresh(ProviderWiseTransfer $t): ProviderWiseTransfer
    {
        $this->guard($t->payout);
        $r = $this->wise->providerStatus($t);
        return DB::transaction(function () use ($t, $r) {
            $pool = BookbollTreasuryAccount::where('mode','wise_sandbox')->lockForUpdate()->firstOrFail();
            $p = $this->lockedPayout($t->payout_id);
            $t = ProviderWiseTransfer::whereKey($t->id)->lockForUpdate()->firstOrFail();
            $status = $r['status'] ?? '';
            $next = $status === 'outgoing_payment_sent' ? 'sent' : (in_array($status, ['cancelled','funds_refunded','bounced_back'], true) || ($r['hasActiveIssues'] ?? false) ? 'needs_review' : ($status === 'incoming_payment_waiting' ? 'awaiting_funding' : 'processing'));
            // A stale processing response cannot undo a confirmed sent transfer.
            if ($t->sent_at && in_array($next, ['processing','awaiting_funding'], true)) $next = $t->status;
            if ($next === 'sent' && !$t->sent_at) {
                abort_unless($p->status === 'pending', 409, 'This request changed outside its Wise transfer. Reconcile before continuing.');
                // Actual outgoing money must be recorded even if a later refund made this wallet negative.
                $this->ledger->entry($p->wallet, 'payout:'.$p->id, 'payout', -$p->amount_minor, now(), [
                    'payout_id'=>$p->id, 'description'=>'Wise sandbox payout · '.$p->cycle,
                    'metadata'=>['wise_transfer_id'=>$t->external_id, 'wise_fee_minor'=>$t->fee_minor, 'recipient_minor'=>$t->target_minor,
                        'currency'=>'AUD', 'sandbox_only'=>true, 'paid_by'=>$t->created_by]]);
                $p->update(['status'=>'paid', 'paid_by'=>$t->created_by, 'paid_at'=>now(), 'notes'=>'Wise sandbox sent transfer '.$t->external_id.'. Recipient AUD '.number_format($t->target_minor/100,2).'; Wise fee AUD '.number_format($t->fee_minor/100,2).'.']);
                $pool->entries()->firstOrCreate(['event_key'=>'provider-sandbox-payout:'.$p->id], ['type'=>'provider_payout_test', 'amount_minor'=>-$p->amount_minor,
                    'description'=>'Provider sandbox payout #'.$p->id.' · '.$p->wallet->business_id,
                    'metadata'=>['business_id'=>$p->wallet->business_id,'payout_id'=>$p->id,'wise_transfer_id'=>$t->external_id,
                        'recipient_minor'=>$t->target_minor,'wise_fee_minor'=>$t->fee_minor,'sandbox_only'=>true]]);
                $t->sent_at = now();
            }
            if ($next !== $t->status) $t->history = [...($t->history ?? []), ['status'=>$next,'at'=>now()->toIso8601String()]];
            $t->fill(['status'=>$next, 'wise_status'=>$status, 'synced_at'=>now(), 'last_error'=>$next === 'needs_review'
                ? 'Wise needs attention. Funds stay reserved or debited until the issue or actual return is reconciled. Do not send a replacement payout.'
                : ($next === 'awaiting_funding' ? 'Open this existing transfer in Wise sandbox and complete its funding from the AUD balance using Your account. Other payment methods can change the quoted fee. The wallet amount stays reserved. Do not create a separate transfer.' : null)])->save();
            return $t->fresh();
        });
    }

    public function view(?ProviderWiseTransfer $t): ?array
    {
        if (!$t) return null;
        return ['status'=>$t->status, 'wise_status'=>$t->wise_status, 'external_id'=>$t->external_id,
            'debit_minor'=>$t->debit_minor, 'fee_minor'=>$t->fee_minor, 'target_minor'=>$t->target_minor, 'currency'=>'AUD',
            'expires_at'=>$t->expires_at, 'submitted_at'=>$t->submitted_at, 'sent_at'=>$t->sent_at, 'synced_at'=>$t->synced_at,
            'last_error'=>$t->last_error, 'fingerprint'=>$this->fingerprint($t), 'history'=>$t->history,
            'url'=>$t->external_id ? 'https://wise-sandbox.com/transactions/activities/by-resource/TRANSFER/'.$t->external_id : null];
    }
}
