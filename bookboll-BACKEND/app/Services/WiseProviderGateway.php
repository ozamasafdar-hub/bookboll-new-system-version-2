<?php
namespace App\Services;

use App\Models\ProviderWiseTransfer;
use Carbon\CarbonImmutable;

/** Fixed sandbox host; provider recipients never use the company recipient setting. */
class WiseProviderGateway extends WiseTreasuryGateway
{
    public function configured(): bool
    {
        return config('preview.workspace') && config('bookboll_balance.sandbox_token')
            && (int)config('bookboll_balance.sandbox_profile_id') > 0 && (int)config('bookboll_balance.sandbox_balance_id') > 0;
    }

    public function guard(ProviderWiseTransfer $t): void
    {
        abort_unless($this->configured() && $t->payout->sandbox_only, 423, 'Bank transfers are not available for this payout.');
        abort_unless($t->profile_id === (int)config('bookboll_balance.sandbox_profile_id') && $t->balance_id === (int)config('bookboll_balance.sandbox_balance_id'),
            409, 'The Wise account changed. This request stays tied to its original account.');
    }

    public function cash(): int
    {
        $profile = (int)config('bookboll_balance.sandbox_profile_id'); $id = (int)config('bookboll_balance.sandbox_balance_id');
        $r = $this->request('GET', "profiles/$profile/balances/$id");
        abort_unless(($r['id'] ?? null) === $id && ($r['currency'] ?? '') === 'AUD' && data_get($r, 'amount.currency') === 'AUD'
            && is_numeric(data_get($r, 'amount.value')), 409, 'Wise did not return the configured AUD balance.');
        return (int)round(data_get($r, 'amount.value') * 100);
    }

    public function recipient(ProviderWiseTransfer $t): int
    {
        $this->guard($t);
        if (!$t->recipient_id) {
            // A prior recipient is reusable only for the same wallet and full bank snapshot.
            $previous = ProviderWiseTransfer::where('profile_id', $t->profile_id)
                ->whereNotNull('recipient_id')->whereHas('payout', fn ($q) => $q->where('wallet_id', $t->payout->wallet_id))
                ->latest('id')->first();
            if ($previous && $previous->bank_snapshot === $t->bank_snapshot) {
                $t->update(['recipient_id'=>$previous->recipient_id]);
            }
        }
        if (!$t->recipient_id) {
            $b = $t->bank_snapshot;
            $r = $this->request('POST', 'accounts', ['currency'=>'AUD', 'type'=>'australian', 'profile'=>$t->profile_id,
                'accountHolderName'=>$b['holder'], 'ownedByCustomer'=>false,
                'details'=>['legalType'=>'BUSINESS', 'bsbCode'=>$b['routing'], 'accountNumber'=>$b['account']]]);
            abort_unless(is_numeric($r['id'] ?? null) && (int)$r['id'] > 0, 502, 'Wise did not confirm the receiving bank account.');
            $t->update(['recipient_id'=>(int)$r['id']]);
        }
        $this->verifyRecipient($t);
        return $t->recipient_id;
    }

    public function verifyRecipient(ProviderWiseTransfer $t): void
    {
        $this->guard($t);
        $company = \App\Models\BookbollTreasuryAccount::where('mode','recorded')->first();
        abort_if($t->recipient_id === (int)config('bookboll_balance.sandbox_recipient_id')
            || collect($company?->payout_banks)->contains(fn ($bank) =>
                ($bank['sandbox_profile_id'] ?? null) === $t->profile_id && ($bank['sandbox_recipient_id'] ?? null) === $t->recipient_id),
            409, 'This recipient is reserved for company payouts.');
        $r = $this->request('GET', 'accounts/'.$t->recipient_id); $b = $t->bank_snapshot;
        abort_unless((int)($r['id'] ?? 0) === $t->recipient_id && (int)($r['profileId'] ?? 0) === $t->profile_id
            && ($r['currency'] ?? '') === 'AUD' && ($r['active'] ?? false) && !($r['isInternal'] ?? true)
            && (string)data_get($r, 'details.accountNumber') === $b['account']
            && preg_replace('/\D/', '', (string)(data_get($r, 'details.bsbCode') ?? data_get($r, 'details.abartn'))) === $b['routing']
            && trim((string)data_get($r, 'name.fullName')) === trim($b['holder']),
            409, 'Wise recipient details do not match the saved payout bank account. Nothing has been approved.');
    }

    public function providerQuote(ProviderWiseTransfer $t): array
    {
        $this->guard($t);
        $q = $this->request('POST', 'profiles/'.$t->profile_id.'/quotes', ['sourceCurrency'=>'AUD', 'targetCurrency'=>'AUD',
            'sourceAmount'=>$t->debit_minor/100, 'targetAccount'=>$t->recipient_id,
            'payIn'=>'BALANCE', 'preferredPayIn'=>'BALANCE', 'payOut'=>'BANK_TRANSFER']);
        $o = collect($q['paymentOptions'] ?? [])->first(fn ($o) => ($o['payIn'] ?? '') === 'BALANCE' && ($o['payOut'] ?? '') === 'BANK_TRANSFER' && !($o['disabled'] ?? true));
        $price = data_get($o, 'price.total.value');
        abort_unless($o && ($q['sourceCurrency'] ?? '') === 'AUD' && ($q['targetCurrency'] ?? '') === 'AUD'
            && is_numeric($price['amount'] ?? null) && ($price['currency'] ?? '') === 'AUD'
            && is_numeric($o['sourceAmount'] ?? null) && is_numeric($o['targetAmount'] ?? null), 409, 'Wise did not return a complete AUD bank-transfer quote.');
        $debit = (int)round($o['sourceAmount']*100); $fee = (int)round($price['amount']*100); $target = (int)round($o['targetAmount']*100);
        abort_unless($debit === $t->debit_minor && $fee >= 0 && $target > 0 && $target+$fee === $debit
            && (float)($q['rate'] ?? 0) === 1.0 && is_string($q['id'] ?? null) && $q['id'] !== '', 409, 'The Wise quote amounts do not reconcile.');
        try { $expiry = CarbonImmutable::parse($q['expirationTime'] ?? 'invalid'); }
        catch (\Throwable $e) { abort(409, 'Wise did not return a valid quote expiry.'); }
        abort_unless($expiry->isFuture(), 409, 'The Wise quote expired. Review a new quote.');
        return ['quote_id'=>$q['id'], 'fee_minor'=>$fee, 'target_minor'=>$target, 'expires_at'=>$expiry->setTimezone(config('app.timezone')), 'quote'=>$q];
    }

    public function createProvider(ProviderWiseTransfer $t): string
    {
        $this->guard($t);
        $r = $this->request('POST', 'transfers', ['targetAccount'=>$t->recipient_id, 'quoteUuid'=>$t->quote_id,
            'customerTransactionId'=>$t->request_key, 'details'=>['reference'=>'BB payout '.$t->payout_id]]);
        abort_unless(ctype_digit((string)($r['id'] ?? '')) && (int)($r['targetAccount'] ?? 0) === $t->recipient_id,
            409, 'Wise did not confirm the expected provider transfer. Refresh before retrying.');
        return (string)$r['id'];
    }

    public function fundProvider(ProviderWiseTransfer $t): void
    {
        $this->guard($t);
        $r = $this->request('POST', 'profiles/'.$t->profile_id.'/transfers/'.$t->external_id.'/payments', ['type'=>'BALANCE', 'balanceId'=>$t->balance_id]);
        abort_unless(in_array($r['status'] ?? '', ['COMPLETED','CREATED'], true), 409, 'Wise has not confirmed funding. Open the transfer in Wise, then refresh.');
    }

    public function providerStatus(ProviderWiseTransfer $t): array
    {
        $this->guard($t);
        abort_unless(ctype_digit((string)$t->external_id), 409, 'Retry the same submission to recover its Wise transfer reference.');
        $r = $this->request('GET', 'transfers/'.$t->external_id);
        // Identify the failed check without disclosing bank details or accepting mismatched evidence.
        $checks = [
            'transfer reference' => (string)($r['id'] ?? '') === $t->external_id,
            'recipient' => (int)($r['targetAccount'] ?? 0) === $t->recipient_id,
            'currency' => ($r['sourceCurrency'] ?? '') === 'AUD' && ($r['targetCurrency'] ?? '') === 'AUD',
            'debit amount' => is_numeric($r['sourceValue'] ?? null) && (int)round($r['sourceValue']*100) === $t->debit_minor,
            // Unfunded Wise transfers can show the bank-funding price until BALANCE is selected.
            'recipient amount' => is_numeric($r['targetValue'] ?? null)
                && (in_array($r['status'] ?? '', ['incoming_payment_waiting','cancelled','funds_refunded'], true)
                    || (int)round($r['targetValue']*100) === $t->target_minor),
        ];
        $mismatches = array_keys($checks, false, true);
        abort_if($mismatches !== [], 409, 'Wise transfer evidence does not match the approved payout ('
            .implode(', ', $mismatches).'). Its wallet reservation has not been released.');
        return $r;
    }

    public function cancelProvider(ProviderWiseTransfer $t): void
    {
        $this->guard($t);
        $r = $this->providerStatus($t);
        abort_unless(($r['status'] ?? '') === 'incoming_payment_waiting', 409,
            'Wise is already processing this transfer. Open it in Wise to ask whether it can still be stopped. Funds remain reserved.');
        $result = $this->request('PUT', 'transfers/'.$t->external_id.'/cancel');
        abort_unless((string)($result['id'] ?? '') === $t->external_id && ($result['status'] ?? '') === 'cancelled',
            409, 'Wise has not confirmed cancellation. Refresh the transfer before taking another action.');
    }

    public function returnEvidence(ProviderWiseTransfer $t): array
    {
        $this->guard($t);
        return $this->balanceReturnEvidence($t->profile_id,$t->balance_id,$t->external_id,$t->debit_minor,$t->submitted_at);
    }

    public function providerReceipt(ProviderWiseTransfer $t): string
    {
        $this->guard($t);
        abort_unless($t->sent_at && ctype_digit((string)$t->external_id), 409, 'The Wise receipt becomes available after the transfer is sent.');
        $pdf = $this->request('GET', 'transfers/'.$t->external_id.'/receipt.pdf', pdf:true);
        abort_unless(str_starts_with($pdf, '%PDF-'), 502, 'Wise has not returned a PDF receipt yet.');
        return $pdf;
    }

    /** External sandbox evidence only; never exposes the account or token. */
    public function providerEvidence(ProviderWiseTransfer $t): array
    {
        $r = $this->providerStatus($t);
        $payments = $this->request('GET', 'transfers/'.$t->external_id.'/payments');
        abort_unless(array_is_list($payments), 502, 'Wise returned unreadable funding evidence.');
        return ['status'=>$r['status'] ?? null, 'has_active_issues'=>(bool)($r['hasActiveIssues'] ?? false),
            'source_amount'=>$r['sourceValue'], 'target_amount'=>$r['targetValue'], 'currency'=>'AUD',
            'wise_cash_minor'=>$this->cash(), 'payments'=>array_map(fn($p)=>[
                'id'=>$p['id'] ?? null, 'method'=>$p['method'] ?? null, 'amount'=>$p['amount'] ?? null, 'currency'=>$p['currency'] ?? null,
            ], $payments)];
    }

    /** Requests Wise's documented test transition, never writes a local paid state. */
    public function providerSimulation(ProviderWiseTransfer $t, string $state): array
    {
        $this->guard($t);
        abort_unless(in_array($state, ['processing','funds_converted','outgoing_payment_sent'], true), 422, 'Unsupported sandbox transition.');
        $before = $this->providerEvidence($t);
        abort_unless(count($before['payments']) === 1 && ($before['payments'][0]['method'] ?? '') === 'BALANCE'
            && ($before['payments'][0]['currency'] ?? '') === 'AUD' && is_numeric($before['payments'][0]['amount'] ?? null)
            && (int)round($before['payments'][0]['amount']*100) === $t->debit_minor, 409, 'Fund the existing sandbox transfer first; its AUD balance payment must match the approved payout.');
        $this->request('GET', 'simulation/transfers/'.$t->external_id.'/'.$state, empty:true);
        return ['requested'=>$state, 'before'=>$before, 'message'=>'Wise processes sandbox transitions asynchronously. Refresh after at least five seconds. This does not confirm a real bank transfer.'];
    }
}
