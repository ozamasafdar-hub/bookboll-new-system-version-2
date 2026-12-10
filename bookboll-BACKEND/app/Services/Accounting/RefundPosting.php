<?php

namespace App\Services\Accounting;

use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

/** T08. Journals refund evidence; it cannot create an external refund. */
final class RefundPosting
{
    public function __construct(private Journal $journal) {}

    public function authorize(int $scope, array $request): int
    {
        return $this->journal->locked($scope, function () use ($scope, $request) {
            $existing = $this->event($scope, $request['id'], 'refund_authorized');
            if ($existing) {
                if (Journal::canonical(json_decode($existing->source, true)['request']) !== Journal::canonical($request)) {
                    throw new DomainException('Refund request changed after authorization.');
                }

                return (int) $existing->id;
            }
            $capture = DB::table('accounting_events')->where('id', $request['capture_event_id'])->where('scope_id', $scope)->where('purpose', 'capture_and_processing')->first();
            if (! $capture) {
                throw new DomainException('Captured source receipt required.');
            }
            $source = json_decode($capture->source, true);
            $m = $source['movement'];
            $r = collect($source['receipts'])->firstWhere('id', $request['receipt_id']);
            if (! $r) {
                throw new DomainException('Refund receipt does not belong to this charge.');
            }
            foreach (['original_minor', 'company_minor'] as $key) {
                if (! is_int($request[$key] ?? null) || $request[$key] < 0) {
                    throw new DomainException('Explicit integer refund allocation required.');
                }
            }
            $original = $request['original_minor'];
            if ($original <= 0 || $original > $r['original_gross_minor']) {
                throw new DomainException('Refund exceeds original receipt.');
            }
            if ($original !== $r['original_gross_minor'] && empty($request['allocation_review'])) {
                throw new DomainException('Partial refund requires reviewed item allocation.');
            }
            $previous = 0;
            $companyBefore = 0;
            foreach (DB::table('accounting_events')->where('scope_id', $scope)->where('purpose', 'refund_authorized')->get() as $old) {
                $s = json_decode($old->source, true);
                if ($s['receipt']['id'] !== $r['id'] || $this->event($scope, $old->movement_id, 'refund_failed')) {
                    continue;
                }
                $previous += $s['request']['original_minor'];
                $companyBefore += $s['request']['company_minor'];
            }
            if ($original > $r['original_gross_minor'] - $previous) {
                throw new DomainException('Overlapping refunds exceed remaining principal.');
            }
            // An unresolved dispute needs reviewed overlap handling, not a second compensation.
            if (DB::table('accounting_events')->where('scope_id', $scope)->where('purpose', 'dispute_hold')->where('allocation_id', $r['id'])->exists()) {
                throw new DomainException('Disputed principal requires overlap review.');
            }
            $carrying = ExactAmount::portion($previous, $original, $r['gross_minor'], $r['original_gross_minor']);
            $companyBasis = $r['operator'] === 'bookboll' ? $r['gross_minor'] : (!empty($request['retain_platform_fee']) && $r['operator']==='provider'?0:$r['company_minor']);
            $company = $request['company_minor'];
            $provider = $carrying - $company;
            if ($company > $carrying || $company > $companyBasis - $companyBefore
                || ($r['operator'] === 'bookboll' && $provider !== 0)
                || ($original === $r['original_gross_minor'] && $company !== $companyBasis)) {
                throw new DomainException('Refund ownership allocation exceeds saved components.');
            }
            $priorProvider = ExactAmount::ratio($previous, $r['gross_minor'], $r['original_gross_minor']) - $companyBefore;
            if ($provider > $r['gross_minor'] - $companyBasis - $priorProvider) {
                throw new DomainException('Refund exceeds remaining provider principal.');
            }
            $owner = 'provider:'.($r['business_id'] ?? '');
            $lines = [];
            $base = ['currency' => $m['currency'], 'lot' => $r['id']];
            $add = function (string $account, string $lineOwner, string $side, int $amount, string $location) use (&$lines, $base) {
                if ($amount > 0) {
                    $lines[] = ['account' => $account, 'owner' => $lineOwner, 'side' => $side, 'amount_minor' => $amount, 'location' => $location] + $base;
                }
            };
            $eventCredit = $r['operator'] === 'event_host';
            if ($eventCredit) {
                $host = 'customer:'.$r['host_customer_id'];
                $credit = min($provider, max(0, -$this->journal->balance($scope, 'L_CUSTOMER_CREDIT', $host, $m['currency'], $r['id'])));
                $add('L_CUSTOMER_CREDIT', $host, 'debit', $credit, $m['location']);
                $add('D_CUSTOMER_CREDIT', $host, 'debit', $provider - $credit, 'credit:recovery');
                $pending = $available = $debt = 0;
            } else {
            $pending = min($provider, max(0, -$this->journal->balance($scope, 'L_PROVIDER_PENDING', $owner, $m['currency'], $r['id'])));
            $add('L_PROVIDER_PENDING', $owner, 'debit', $pending, $m['location']);
            $available = min($provider - $pending, max(0, -$this->journal->balance($scope, 'L_PROVIDER_AVAILABLE', $owner, $m['currency'])));
            $add('L_PROVIDER_AVAILABLE', $owner, 'debit', $available, 'owner:available');
            $debt = $provider - $pending - $available;
            $add('D_PROVIDER', $owner, 'debit', $debt, 'receivable');
            }
            $add('L_COMPANY_DEFERRED', 'company', 'debit', $company, $m['location']);
            $add('L_REFUND', 'customer', 'credit', $carrying, 'refund:'.$request['id']);

            return $this->journal->post($scope, [
                'movement_id' => $request['id'], 'purpose' => 'refund_authorized', 'allocation_id' => $r['id'],
                'actor' => $request['actor'], 'reason' => $request['reason'], 'occurred_at' => $request['occurred_at'],
                'source' => ['request' => $request, 'receipt' => $r, 'movement' => $m, 'carrying_minor' => $carrying, 'provider_debt_minor' => $debt],
            ], $lines);
        });
    }

    public function settle(int $scope, string $refund, array $evidence): int
    {
        return $this->journal->locked($scope, function () use ($scope, $refund, $evidence) {
            if ($this->event($scope,$refund,'refund_credit_issued')) throw new DomainException('Issued credit cannot also be settled as a cash refund. Reconcile external overlap separately.');
            $auth = $this->event($scope, $refund, 'refund_authorized');
            if (! $auth || $this->event($scope, $refund, 'refund_failed')) {
                throw new DomainException('Active refund authorization required.');
            }
            if ($old = $this->event($scope, $refund, 'refund_settled')) {
                if (Journal::canonical(json_decode($old->source, true)['evidence']) !== Journal::canonical($evidence)) {
                    throw new DomainException('Refund settlement evidence changed.');
                }

                return (int) $old->id;
            }
            $s = json_decode($auth->source, true);
            $m = $s['movement'];
            $r = $s['receipt'];
            if (($evidence['status'] ?? '') !== 'succeeded' || ($evidence['currency'] ?? '') !== $m['currency']
                || ($evidence['charge_id'] ?? '') !== $m['charge_id'] || ($evidence['original_minor'] ?? null) !== $s['request']['original_minor']
                || ! is_int($evidence['principal_minor'] ?? null) || $evidence['principal_minor'] <= 0
                || ! is_int($evidence['fee_minor'] ?? null) || $evidence['fee_minor'] < 0 || empty($evidence['balance_transaction_id'])
                || ! in_array($evidence['cash_account'] ?? '', ['A_STRIPE_PENDING', 'A_STRIPE_AVAILABLE'], true)) {
                throw new DomainException('Complete actual refund balance evidence required.');
            }
            $movementUsed = DB::table('accounting_events')->where('scope_id', $scope)->where('purpose', 'refund_settled')
                ->where('source->evidence->balance_transaction_id', $evidence['balance_transaction_id'])->exists();
            if ($movementUsed) {
                throw new DomainException('Refund balance transaction already accounted for.');
            }
            $lines = [];
            $owner = 'provider:'.($r['business_id'] ?? '');
            $debt = $s['provider_debt_minor'];
            $add = function (string $account, string $lineOwner, string $side, int $amount, string $location) use (&$lines, $m, $r) {
                if ($amount > 0) {
                    $lines[] = ['account' => $account, 'owner' => $lineOwner, 'currency' => $m['currency'], 'lot' => $r['id'],
                        'side' => $side, 'amount_minor' => $amount, 'location' => $location];
                }
            };
            $add('L_REFUND', 'customer', 'debit', $s['carrying_minor'], 'refund:'.$refund);
            $add($evidence['cash_account'], 'treasury', 'credit', $evidence['principal_minor'] + $evidence['fee_minor'], $m['location']);
            $fx = $evidence['principal_minor'] - $s['carrying_minor'];
            if ($r['fee_payer'] === 'bookboll') {
                $add($fx >= 0 ? 'E_FX' : 'R_FX', 'company', $fx >= 0 ? 'debit' : 'credit', abs($fx), $m['location']);
                $add('E_PROCESSING', 'company', 'debit', $evidence['fee_minor'], $m['location']);
            } else {
                $available = max(0, -$this->journal->balance($scope, 'L_PROVIDER_AVAILABLE', $owner, $m['currency']));
                // Separate fee and FX purposes even when both use the same payer.
                foreach (['fx' => $fx, 'fee' => $evidence['fee_minor']] as $kind => $amount) {
                    if ($amount >= 0) {
                        $covered = min($available, $amount);
                        $available -= $covered;
                        $add('L_PROVIDER_AVAILABLE', $owner, 'debit', $covered, 'owner:available');
                        $add('D_PROVIDER', $owner, 'debit', $amount - $covered, 'receivable');
                        $debt += $amount - $covered;
                    } else {
                        $offset = min($debt, -$amount);
                        $debt -= $offset;
                        $add('D_PROVIDER', $owner, 'credit', $offset, 'receivable');
                        $add('L_PROVIDER_PENDING', $owner, 'credit', -$amount - $offset, $m['location']);
                    }
                }
            }
            $id = $this->journal->post($scope, [
                'movement_id' => $refund, 'purpose' => 'refund_settled', 'allocation_id' => $r['id'],
                'actor' => 'system:processor-evidence', 'reason' => 'Actual refund principal, FX and separate processing cost',
                'occurred_at' => $evidence['occurred_at'], 'source' => ['authorization_id' => $auth->id, 'evidence' => $evidence, 'final_provider_debt_minor' => $debt],
            ], $lines);
            // The refund receivable becomes collectible only once its actual debit
            // is confirmed; pending/failed refunds cannot create final collections.
            if ($debt > 0) {
                DB::table('accounting_debts')->insert([
                    'scope_id' => $scope, 'debt_key' => 'refund:'.$refund, 'owner' => $owner, 'currency' => $m['currency'],
                    'amount_minor' => $debt, 'provisional' => false, 'due_at' => CarbonImmutable::parse($evidence['occurred_at'])->utc(), 'event_id' => $id,
                ]);
            }

            return $id;
        });
    }

    public function failBeforeCash(int $scope, string $refund, array $proof): int
    {
        return $this->journal->locked($scope, function () use ($scope, $refund, $proof) {
            if ($this->event($scope,$refund,'refund_credit_issued')) throw new DomainException('Issued credit cannot be reversed as a failed bank refund.');
            $auth = $this->event($scope, $refund, 'refund_authorized');
            if (! $auth || $this->event($scope, $refund, 'refund_settled')) {
                throw new DomainException('Settled refunds need actual return accounting.');
            }
            if (! in_array($proof['status'] ?? '', ['failed', 'canceled'], true) || ($proof['no_cash_movement'] ?? null) !== true || empty($proof['external_reference'])) {
                throw new DomainException('Verified no-effect failure required; a timeout retains the reservation.');
            }
            $lines = DB::table('accounting_lines')->where('event_id', $auth->id)->get()->map(fn ($l) => [
                'account' => $l->account, 'owner' => $l->owner, 'currency' => $l->currency, 'location' => $l->location, 'lot' => $l->lot,
                'side' => $l->side === 'debit' ? 'credit' : 'debit', 'amount_minor' => (int) $l->amount_minor,
            ])->all();

            return $this->journal->post($scope,[
                'movement_id' => $refund, 'purpose' => 'refund_failed', 'allocation_id' => $auth->allocation_id, 'reversal_of' => $auth->id,
                'actor' => 'system:processor-evidence', 'reason' => 'Verified failed refund without cash movement',
                'occurred_at' => $proof['occurred_at'], 'source' => ['proof' => $proof],
            ],$lines);
        });
    }

    private function event(int $scope,string $movement,string $purpose): ?object
    {
        return DB::table('accounting_events')->where('scope_id',$scope)->where('movement_id',$movement)->where('purpose',$purpose)->first();
    }
}
