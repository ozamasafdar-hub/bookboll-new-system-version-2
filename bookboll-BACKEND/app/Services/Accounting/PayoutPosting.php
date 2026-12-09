<?php

namespace App\Services\Accounting;

use DomainException;
use Illuminate\Support\Facades\DB;

/** Shadow accounting of payout lifecycles. There is deliberately no send method. */
final class PayoutPosting
{
    public function __construct(private Journal $journal) {}

    public function creditFunding(int $scope): array
    {
        $wise=$this->journal->balance($scope,'A_WISE','treasury','AUD');
        $claims=$this->claims($scope);
        if ($this->journal->balance($scope,'A_PROCESSOR_UNALLOCATED','unallocated','AUD')!==0) return ['company'=>0,'unreserved'=>0];
        return ['company'=>max(0,$wise-$claims['all']),'unreserved'=>max(0,$wise-$claims['reserved'])];
    }

    public function reserve(int $scope, array $request): int
    {
        return $this->journal->locked($scope, function () use ($scope, $request) {
            PayoutPolicy::fingerprint($request);
            if ($old = $this->find($scope, $request['id'], 'payout_reserved')) {
                if (Journal::canonical(json_decode($old->source, true)['request']) !== Journal::canonical($request)) {
                    throw new DomainException('Payout snapshot changed; new reviewed request required.');
                }

                return (int) $old->id;
            }
            $amount = $request['amount_minor'];
            if (! is_int($amount) || $amount <= 0 || ! is_int($request['fee_minor']) || $request['fee_minor'] < 0 || $request['fee_minor'] >= $amount
                || $request['currency'] !== 'AUD') {
                throw new DomainException('Invalid AUD source-debit budget.');
            }
            $provider = $request['kind'] === 'provider';
            if (($provider && $request['initiation'] !== 'month_end') || (! $provider && ($request['kind'] !== 'company' || $request['owner'] !== 'company' || $request['initiation'] !== 'manual'))) {
                throw new DomainException('Provider generation is monthly; company withdrawals are manual.');
            }
            if ($provider && $amount - $request['fee_minor'] < config('accounting.provider_minimum_minor')) {
                throw new DomainException('Small provider balances roll forward.');
            }
            $locations = DB::table('accounting_lines as l')->join('accounting_events as e', 'e.id', '=', 'l.event_id')
                ->where('e.scope_id', $scope)->whereIn('l.account', ['A_WISE', 'A_WISE_RESERVE'])->where('l.currency', 'AUD')
                ->distinct()->pluck('l.location')->all();
            if ($locations !== [$request['wise_location']]) {
                throw new DomainException('Payout cash must belong to one reconciled source bank pool.');
            }
            $wise = $this->journal->balance($scope, 'A_WISE', 'treasury', 'AUD');
            if ($this->journal->balance($scope, 'A_PROCESSOR_UNALLOCATED', 'unallocated', 'AUD') !== 0) {
                throw new DomainException('Unallocated processor debit requires review before payout.');
            }
            $claims = $this->claims($scope);
            $guaranteed=DB::table('accounting_events')->where('scope_id',$scope)->where('purpose','refund_credit_issued')
                ->where('source->request->reserve_policy','bookboll_guarantee_v2')->exists();
            if ($guaranteed && $wise<$claims['all']) throw new DomainException('Bookboll must fund its guaranteed credit shortfall before payouts.');
            $reserved = $claims['reserved'];
            $capacity = $provider ? max(0, -$this->journal->balance($scope, 'L_PROVIDER_AVAILABLE', $request['owner'], 'AUD')) : max(0, $wise - $claims['all']);
            if ($amount > $capacity || $amount > max(0, $wise - $reserved)) {
                throw new DomainException('Insufficient owned, unreserved bank-backed funds.');
            }
            $base = ['currency' => 'AUD', 'amount_minor' => $amount, 'location' => $request['wise_location'], 'lot' => 'payout:'.$request['id']];
            $lines = $provider ? [
                ['account' => 'L_PROVIDER_AVAILABLE', 'owner' => $request['owner'], 'side' => 'debit'] + $base,
                ['account' => 'L_PROVIDER_PAYOUT', 'owner' => $request['owner'], 'side' => 'credit'] + $base,
            ] : [
                ['account' => 'A_WISE_RESERVE', 'owner' => 'treasury', 'side' => 'debit'] + $base,
                ['account' => 'A_WISE', 'owner' => 'treasury', 'side' => 'credit'] + $base,
            ];

            return $this->journal->post($scope, ['movement_id' => $request['id'], 'purpose' => 'payout_reserved', 'allocation_id' => $request['owner'],
                'actor' => $request['actor'], 'reason' => 'Payout budget reserved once awaiting superadmin approval',
                'occurred_at' => $request['occurred_at'], 'source' => ['request' => $request, 'fingerprint' => PayoutPolicy::fingerprint($request)]], $lines);
        });
    }

    public function funded(int $scope, string $payout, array $proof): int
    {
        return $this->journal->locked($scope, function () use ($scope, $payout, $proof) {
            $r = $this->request($scope, $payout);
            if ($this->find($scope, $payout, 'payout_canceled')) {
                throw new DomainException('Canceled payout cannot be funded.');
            }
            if (empty($proof['transfer_id']) || empty($proof['bank_debit_id']) || ($proof['debit_minor'] ?? null) !== $r['amount_minor']
                || ($proof['fee_minor'] ?? null) !== $r['fee_minor'] || ($proof['fingerprint'] ?? '') !== PayoutPolicy::fingerprint($r)
                || empty($proof['approval_actor']) || ($proof['funding_confirmed'] ?? null) !== true) {
                throw new DomainException('Verified funding and exact approved payout snapshot required.');
            }
            if ($this->sameProof($scope, $payout, 'payout_funded', $proof)) {
                return (int) $this->find($scope, $payout, 'payout_funded')->id;
            }
            if (DB::table('accounting_events')->where('scope_id', $scope)->where('purpose', 'payout_funded')
                ->where(fn ($q) => $q->where('source->proof->bank_debit_id', $proof['bank_debit_id'])->orWhere('source->proof->transfer_id', $proof['transfer_id']))->exists()) {
                throw new DomainException('Bank funding already allocated to another request.');
            }
            $base = ['currency' => 'AUD', 'location' => $r['wise_location'], 'lot' => 'payout:'.$payout];
            $lines = [['account' => 'A_OUTBOUND', 'owner' => 'treasury', 'side' => 'debit', 'amount_minor' => $r['amount_minor'] - $r['fee_minor']] + $base];
            if ($r['fee_minor']) {
                $lines[] = ['account' => $r['kind'] === 'provider' ? 'L_PROVIDER_PAYOUT' : 'S_COMPANY_DISBURSEMENT',
                    'owner' => $r['owner'], 'side' => 'debit', 'amount_minor' => $r['fee_minor']] + $base;
            }
            $lines[] = ['account' => $r['kind'] === 'provider' ? 'A_WISE' : 'A_WISE_RESERVE', 'owner' => 'treasury', 'side' => 'credit', 'amount_minor' => $r['amount_minor']] + $base;

            return $this->post($scope, $payout, 'payout_funded', $r, $proof, $lines, 'Verified bank funding including recipient-paid Wise fee');
        });
    }

    public function sent(int $scope, string $payout, array $proof): int
    {
        return $this->journal->locked($scope, function () use ($scope, $payout, $proof) {
            $r = $this->request($scope, $payout);
            $funded = $this->find($scope, $payout, 'payout_funded');
            if (! $funded || ($proof['status'] ?? '') !== 'outgoing_payment_sent'
                || ($proof['transfer_id'] ?? '') !== json_decode($funded->source, true)['proof']['transfer_id']) {
                throw new DomainException('Verified sent status for the funded transfer required.');
            }
            if ($this->sameProof($scope, $payout, 'payout_sent', $proof)) {
                return (int) $this->find($scope, $payout, 'payout_sent')->id;
            }
            if ($this->returns($scope, $payout)->exists()) {
                throw new DomainException('Returned transfer cannot also be newly sent.');
            }
            $base = ['currency' => 'AUD', 'location' => $r['wise_location'], 'lot' => 'payout:'.$payout, 'amount_minor' => $r['amount_minor'] - $r['fee_minor']];

            return $this->post($scope, $payout, 'payout_sent', $r, $proof, [
                ['account' => $r['kind'] === 'provider' ? 'L_PROVIDER_PAYOUT' : 'S_COMPANY_DISBURSEMENT', 'owner' => $r['owner'], 'side' => 'debit'] + $base,
                ['account' => 'A_OUTBOUND', 'owner' => 'treasury', 'side' => 'credit'] + $base,
            ], 'Verified sent principal; company beneficiary classification remains separate');
        });
    }

    public function cancelUnfunded(int $scope, string $payout, array $proof): int
    {
        return $this->journal->locked($scope, function () use ($scope, $payout, $proof) {
            $r = $this->request($scope, $payout);
            if ($this->find($scope, $payout, 'payout_funded') || ($proof['no_external_effect'] ?? null) !== true
                || ! in_array($proof['status'] ?? '', ['canceled', 'rejected'], true) || empty($proof['external_reference'])) {
                throw new DomainException('Unknown or funded transfers retain reservations until actual outcome proof.');
            }
            if ($this->sameProof($scope, $payout, 'payout_canceled', $proof)) {
                return (int) $this->find($scope, $payout, 'payout_canceled')->id;
            }
            $base = ['currency' => 'AUD', 'location' => $r['wise_location'], 'lot' => 'payout:'.$payout, 'amount_minor' => $r['amount_minor']];
            $lines = $r['kind'] === 'provider' ? [
                ['account' => 'L_PROVIDER_PAYOUT', 'owner' => $r['owner'], 'side' => 'debit'] + $base,
                ['account' => 'L_PROVIDER_AVAILABLE', 'owner' => $r['owner'], 'side' => 'credit'] + $base,
            ] : [
                ['account' => 'A_WISE', 'owner' => 'treasury', 'side' => 'debit'] + $base,
                ['account' => 'A_WISE_RESERVE', 'owner' => 'treasury', 'side' => 'credit'] + $base,
            ];

            return $this->post($scope, $payout, 'payout_canceled', $r, $proof, $lines, 'Verified unfunded cancellation releases the original reservation');
        });
    }

    public function returned(int $scope, string $payout, array $proof): int
    {
        return $this->journal->locked($scope, function () use ($scope, $payout, $proof) {
            $r = $this->request($scope, $payout);
            $funded = $this->find($scope, $payout, 'payout_funded');
            if (! $funded || empty($proof['bank_credit_id']) || ($proof['transfer_id'] ?? '') !== json_decode($funded->source, true)['proof']['transfer_id']
                || ! is_int($proof['returned_minor'] ?? null) || $proof['returned_minor'] <= 0 || ($proof['currency'] ?? '') !== 'AUD'
                || ($proof['bank_confirmed'] ?? null) !== true) {
                throw new DomainException('Actual returned bank cash required, not a bounced status.');
            }
            $old = DB::table('accounting_events')->where('scope_id', $scope)->where('purpose', 'payout_returned')->where('movement_id', $proof['bank_credit_id'])->first();
            if ($old) {
                $oldSource = json_decode($old->source, true);
                if ($oldSource['reservation'] !== $payout || Journal::canonical($oldSource['proof']) !== Journal::canonical($proof)) {
                    throw new DomainException('Returned bank credit already allocated or changed.');
                }

                return (int) $old->id;
            }
            $net = $r['amount_minor'] - $r['fee_minor'];
            $prior = $this->returns($scope, $payout)->get()->sum(fn ($e) => json_decode($e->source, true)['proof']['returned_minor']);
            if ($proof['returned_minor'] > $net - $prior) {
                throw new DomainException('Principal return exceeds funded principal; fee returns need separate evidence.');
            }
            $sent = (bool) $this->find($scope, $payout, 'payout_sent');
            $base = ['currency' => 'AUD', 'location' => $r['wise_location'], 'lot' => 'payout:'.$payout];
            $lines = [];
            $lines[] = ['account' => 'A_WISE', 'owner' => 'treasury', 'side' => 'debit', 'amount_minor' => $proof['returned_minor']] + $base;
            $lines[] = ['account' => $sent ? ($r['kind'] === 'provider' ? 'L_PROVIDER_AVAILABLE' : 'S_COMPANY_DISBURSEMENT') : 'A_OUTBOUND',
                'owner' => $sent ? $r['owner'] : 'treasury', 'side' => 'credit', 'amount_minor' => $proof['returned_minor']] + $base;
            if (! $sent && $r['kind'] === 'provider') {
                $lines[] = ['account' => 'L_PROVIDER_PAYOUT', 'owner' => $r['owner'], 'side' => 'debit', 'amount_minor' => $proof['returned_minor']] + $base;
                $lines[] = ['account' => 'L_PROVIDER_AVAILABLE', 'owner' => $r['owner'], 'side' => 'credit', 'amount_minor' => $proof['returned_minor']] + $base;
            }

            // Unreturned principal remains a traceable outbound claim (or sent cost),
            // not an assumed fee/return. A separately verified cost closes it later.
            return $this->journal->post($scope, ['movement_id' => $proof['bank_credit_id'], 'purpose' => 'payout_returned', 'allocation_id' => $payout,
                'actor' => 'system:bank-evidence', 'reason' => 'Only confirmed returned principal restored; retained Wise fees remain charged',
                'occurred_at' => $proof['occurred_at'], 'source' => ['proof' => $proof, 'reservation' => $payout]], $lines);
        });
    }

    private function claims(int $scope): array
    {
        $all = 0;
        $reserved = 0;
        $claims = [];
        foreach ($this->journal->balances($scope) as $b) {
            if ($b['currency'] !== 'AUD') {
                continue;
            }
            $key = $b['account'].'|'.$b['owner'];
            $claims[$key] = ($claims[$key] ?? 0) + $b['balance_minor'];
        }
        foreach ($claims as $key => $balance) {
            $account = explode('|', $key)[0];
            if ($account === 'D_CUSTOMER_CREDIT') {
                // Unrecovered spent credit is not cash available to the company.
                // An open dispute already protects the same principal as a liability.
                $owner = explode('|', $key)[1];
                $held = max(0, -($claims['L_CUSTOMER_CREDIT_DISPUTE|'.$owner] ?? 0));
                $shortfall = max(0, $balance - $held);
                $all += $shortfall; $reserved += $shortfall;
            }
            if ($account === 'L_PROVIDER_PAYOUT') {
                $owner = explode('|', $key)[1];
                $outbound = 0;
                foreach (DB::table('accounting_events')->where('scope_id', $scope)->where('purpose', 'payout_reserved')->where('allocation_id', $owner)->get() as $request) {
                    $outbound += max(0, $this->journal->balance($scope, 'A_OUTBOUND', 'treasury', 'AUD', 'payout:'.$request->movement_id));
                }
                // Funded principal is already outside Wise. Do not reserve that
                // same money a second time against the remaining bank balance.
                $balance = min(0, $balance + $outbound);
            }
            if (in_array($account, ['L_PROVIDER_AVAILABLE', 'L_PROVIDER_RISK', 'L_PROVIDER_PAYOUT', 'L_PROVIDER_DISPUTE', 'L_CUSTOMER_CREDIT', 'L_CUSTOMER_CREDIT_DISPUTE', 'L_REFUND', 'L_CAPTURE_UNKNOWN', 'L_BANK_UNKNOWN', 'L_PROCESSOR', 'L_TAX', 'L_LANDLORD', 'L_OTHER'], true)) {
                $all += max(0, -$balance);
            }
            if (in_array($account, ['L_PROVIDER_PAYOUT', 'L_PROVIDER_RISK', 'L_CUSTOMER_CREDIT', 'L_CUSTOMER_CREDIT_DISPUTE', 'L_REFUND', 'L_CAPTURE_UNKNOWN', 'L_BANK_UNKNOWN', 'L_PROCESSOR', 'L_TAX', 'L_LANDLORD', 'L_OTHER'], true)) {
                $reserved += max(0, -$balance);
            }
        }

        return ['all' => $all, 'reserved' => $reserved];
    }

    private function returns(int $scope, string $payout)
    {
        return DB::table('accounting_events')->where('scope_id', $scope)->where('purpose', 'payout_returned')->where('source->reservation', $payout);
    }

    private function request(int $scope, string $id): array
    {
        $event = $this->find($scope, $id, 'payout_reserved');
        if (! $event) {
            throw new DomainException('Original payout reservation required.');
        }

        return json_decode($event->source, true)['request'];
    }

    private function find(int $scope, string $id, string $purpose): ?object
    {
        return DB::table('accounting_events')->where('scope_id', $scope)->where('movement_id', $id)->where('purpose', $purpose)->first();
    }

    private function sameProof(int $scope, string $id, string $purpose, array $proof): bool
    {
        $old = $this->find($scope, $id, $purpose);
        if (! $old) {
            return false;
        }
        if (Journal::canonical(json_decode($old->source,true)['proof']) !== Journal::canonical($proof)) {
            throw new DomainException('External payout evidence changed; append a reviewed adjustment.');
        }

        return true;
    }

    private function post(int $scope,string $id,string $purpose,array $request,array $proof,array $lines,string $reason): int
    {
        return $this->journal->post($scope,['movement_id' => $id, 'purpose' => $purpose, 'allocation_id' => $request['owner'],
            'actor' => 'system:bank-evidence', 'reason' => $reason, 'occurred_at' => $proof['occurred_at'], 'source' => ['proof' => $proof, 'reservation' => $id]],$lines);
    }
}
