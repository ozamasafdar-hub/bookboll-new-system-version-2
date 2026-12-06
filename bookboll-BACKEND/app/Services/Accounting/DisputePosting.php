<?php

namespace App\Services\Accounting;

use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

/** T09: principal, processing expense and returned fees are distinct movements. */
final class DisputePosting
{
    public function __construct(private Journal $journal) {}

    public function withdraw(int $scope, int $capture, string $receipt, array $movement): int
    {
        return $this->journal->locked($scope, function () use ($scope, $capture, $receipt, $movement) {
            if ($old = $this->find($scope, $movement['id'], 'dispute_hold')) {
                $saved = json_decode($old->source, true);
                if ((int) $saved['capture_event_id'] !== $capture || $saved['receipt']['id'] !== $receipt
                    || Journal::canonical($saved['movement']) !== Journal::canonical($movement)) {
                    throw new DomainException('Dispute withdrawal evidence changed.');
                }

                return (int) $old->id;
            }
            $original = DB::table('accounting_events')->where('id', $capture)->where('scope_id', $scope)->where('purpose', 'capture_and_processing')->first();
            if (! $original) {
                throw new DomainException('Disputed capture required.');
            }
            $source = json_decode($original->source, true);
            $m = $source['movement'];
            $r = collect($source['receipts'])->firstWhere('id', $receipt);
            if (! $r || ($movement['charge_id'] ?? '') !== $m['charge_id'] || ($movement['currency'] ?? '') !== $m['currency']
                || ! is_int($movement['principal_minor'] ?? null) || $movement['principal_minor'] <= 0 || empty($movement['balance_transaction_id'])
                || ($movement['original_minor'] ?? null) !== $r['original_gross_minor']) {
                throw new DomainException('Full identified dispute and actual debit evidence required; partial/ambiguous cases require review.');
            }
            if (DB::table('accounting_events')->where('scope_id', $scope)->whereIn('purpose', ['refund_authorized', 'dispute_hold'])->where('allocation_id', $receipt)->exists()) {
                throw new DomainException('Overlapping refund/dispute needs explicit allocation review.');
            }
            if (DB::table('accounting_events')->where('scope_id', $scope)->where('purpose', 'dispute_hold')->where('source->movement->balance_transaction_id', $movement['balance_transaction_id'])->exists()) {
                throw new DomainException('Dispute debit already accounted for.');
            }
            $company = $r['operator'] === 'bookboll' ? $r['gross_minor'] : $r['company_minor'];
            $provider = $r['gross_minor'] - $company;
            $eventCredit = $r['operator'] === 'event_host';
            $owner = $eventCredit ? 'customer:'.$r['host_customer_id'] : 'provider:'.($r['business_id'] ?? '');
            $pendingAccount = $eventCredit ? 'L_CUSTOMER_CREDIT' : 'L_PROVIDER_PENDING';
            $disputeAccount = $eventCredit ? 'L_CUSTOMER_CREDIT_DISPUTE' : 'L_PROVIDER_DISPUTE';
            $debtAccount = $eventCredit ? 'D_CUSTOMER_CREDIT' : 'D_PROVIDER';
            $lines = [];
            $base = ['currency' => $m['currency'], 'lot' => $receipt];
            $add = function (string $account, string $who, string $side, int $amount, string $location) use (&$lines, $base) {
                if ($amount > 0) {
                    $lines[] = ['account' => $account, 'owner' => $who, 'side' => $side, 'amount_minor' => $amount, 'location' => $location] + $base;
                }
            };
            $pending = min($provider, max(0, -$this->journal->balance($scope, $pendingAccount, $owner, $m['currency'], $receipt)));
            $available = $eventCredit ? 0 : min($provider - $pending, max(0, -$this->journal->balance($scope, 'L_PROVIDER_AVAILABLE', $owner, $m['currency'])));
            $debt = $provider - $pending - $available;
            $add($pendingAccount, $owner, 'debit', $pending, $m['location']);
            $add('L_PROVIDER_AVAILABLE', $owner, 'debit', $available, 'owner:available');
            $add($debtAccount, $owner, 'debit', $debt, $eventCredit ? 'credit:recovery' : 'receivable');
            $add($disputeAccount, $owner, 'credit', $provider, 'dispute:'.$movement['id']);
            $add('A_DISPUTE', 'treasury', 'debit', $r['gross_minor'], 'dispute:'.$movement['id']);
            $add('A_STRIPE_AVAILABLE', 'treasury', 'credit', $movement['principal_minor'], $m['location']);
            $fx = $movement['principal_minor'] - $r['gross_minor'];
            // FX remains provisional with the principal until resolution; fees are
            // posted separately below and follow the saved payer immediately.
            if ($r['fee_payer'] === 'bookboll') {
                $add($fx >= 0 ? 'E_FX' : 'R_FX', 'company', $fx >= 0 ? 'debit' : 'credit', abs($fx), $m['location']);
            } elseif ($fx >= 0) {
                $add('D_PROVIDER', $owner, 'debit', $fx, 'receivable');
                $debt += $fx;
            } else {
                $offset = min($debt, -$fx);
                $debt -= $offset;
                $add('D_PROVIDER', $owner, 'credit', $offset, 'receivable');
                $add('L_PROVIDER_DISPUTE', $owner, 'credit', -$fx - $offset, 'dispute:'.$movement['id']);
            }

            return $this->journal->post($scope, [
                'movement_id' => $movement['id'], 'purpose' => 'dispute_hold', 'allocation_id' => $receipt, 'actor' => 'system:processor-evidence',
                'reason' => 'Verified disputed principal withdrawal; provider recovery remains provisional', 'occurred_at' => $movement['occurred_at'],
                'source' => ['capture_event_id' => $capture, 'receipt' => $r, 'original_movement' => $m, 'movement' => $movement,
                    'provider_principal_minor' => $eventCredit ? 0 : $provider, 'customer_credit_minor' => $eventCredit ? $provider : 0,
                    'company_principal_minor' => $company, 'provider_debt_minor' => $eventCredit ? 0 : $debt, 'customer_credit_debt_minor' => $eventCredit ? $debt : 0],
            ], $lines);
        });
    }

    public function lose(int $scope, string $dispute, array $proof): int
    {
        return $this->journal->locked($scope, function () use ($scope, $dispute, $proof) {
            $event = $this->find($scope, $dispute, 'dispute_hold');
            if (! $event || ($proof['status'] ?? '') !== 'lost' || empty($proof['external_reference'])) {
                throw new DomainException('Verified lost dispute required.');
            }
            if ($this->find($scope, $dispute, 'dispute_return')) {
                throw new DomainException('Returned dispute cannot also be lost.');
            }
            if ($old = $this->find($scope, $dispute, 'dispute_lost')) {
                return (int) $old->id;
            }
            $s = json_decode($event->source, true);
            $r = $s['receipt'];
            $m = $s['original_movement'];
            $owner = 'provider:'.($r['business_id'] ?? '');
            $lines = [];
            $base = ['currency' => $m['currency'], 'lot' => $r['id']];
            if ($r['operator'] === 'event_host' && ($s['customer_credit_minor'] ?? 0)) {
                $lines[] = ['account'=>'L_CUSTOMER_CREDIT_DISPUTE','owner'=>'customer:'.$r['host_customer_id'],'side'=>'debit',
                    'amount_minor'=>$s['customer_credit_minor'],'location'=>'dispute:'.$dispute] + $base;
            }
            if ($s['provider_principal_minor']) {
                $lines[] = ['account' => 'L_PROVIDER_DISPUTE', 'owner' => $owner, 'side' => 'debit',
                    'amount_minor' => $s['provider_principal_minor'], 'location' => 'dispute:'.$dispute] + $base;
            }
            if ($s['company_principal_minor']) {
                $lines[] = ['account' => 'L_COMPANY_DEFERRED', 'owner' => 'company', 'side' => 'debit',
                    'amount_minor' => $s['company_principal_minor'], 'location' => $m['location']] + $base;
            }
            $lines[] = ['account' => 'A_DISPUTE', 'owner' => 'treasury', 'side' => 'credit', 'amount_minor' => $r['gross_minor'], 'location' => 'dispute:'.$dispute] + $base;
            $extra = max(0, -$this->journal->balance($scope, 'L_PROVIDER_DISPUTE', $owner, $m['currency'], $r['id']) - $s['provider_principal_minor']);
            if ($extra) {
                $lines[] = ['account' => 'L_PROVIDER_DISPUTE', 'owner' => $owner, 'side' => 'debit', 'amount_minor' => $extra, 'location' => 'dispute:'.$dispute] + $base;
                $lines[] = ['account' => 'L_PROVIDER_PENDING', 'owner' => $owner, 'side' => 'credit', 'amount_minor' => $extra, 'location' => $m['location']] + $base;
            }
            $id = $this->journal->post($scope, ['movement_id' => $dispute, 'purpose' => 'dispute_lost', 'allocation_id' => $r['id'],
                'actor' => 'system:processor-evidence', 'reason' => 'Verified final dispute loss', 'occurred_at' => $proof['occurred_at'], 'source' => ['withdrawal_event_id' => $event->id, 'proof' => $proof]], $lines);
            if ($s['provider_debt_minor'] > 0) {
                DB::table('accounting_debts')->insert(['scope_id' => $scope, 'debt_key' => 'dispute:'.$dispute,
                    'owner' => $owner, 'currency' => $m['currency'], 'amount_minor' => $s['provider_debt_minor'], 'provisional' => false,
                    'due_at' => CarbonImmutable::parse($proof['occurred_at'])->utc(), 'event_id' => $id]);
            }

            return $id;
        });
    }

    public function returnPrincipal(int $scope, string $dispute, array $proof): int
    {
        return $this->journal->locked($scope, function () use ($scope, $dispute, $proof) {
            $event = $this->find($scope, $dispute, 'dispute_hold');
            if (! $event || ($proof['status'] ?? '') !== 'won' || empty($proof['balance_transaction_id'])
                || ! is_int($proof['amount_minor'] ?? null) || $proof['amount_minor'] <= 0) {
                throw new DomainException('Winning status alone does not prove principal returned.');
            }
            if ($this->find($scope, $dispute, 'dispute_lost')) {
                throw new DomainException('Reopened final loss needs reviewed compensating allocation.');
            }
            if ($old = $this->find($scope, $dispute, 'dispute_return')) {
                if (Journal::canonical(json_decode($old->source, true)['proof']) !== Journal::canonical($proof)) {
                    throw new DomainException('Dispute return evidence changed.');
                }

                return (int) $old->id;
            }
            $s = json_decode($event->source, true);
            $r = $s['receipt'];
            $m = $s['original_movement'];
            $owner = 'provider:'.($r['business_id'] ?? '');
            if (($proof['currency'] ?? '') !== $m['currency']) {
                throw new DomainException('Dispute return currency mismatch.');
            }
            $lines = [];
            $base = ['currency' => $m['currency'], 'lot' => $r['id']];
            $add = function (string $account, string $who, string $side, int $amount, string $location) use (&$lines, $base) {
                if ($amount > 0) {
                    $lines[] = ['account' => $account, 'owner' => $who, 'side' => $side, 'amount_minor' => $amount, 'location' => $location] + $base;
                }
            };
            $add('A_STRIPE_PENDING', 'treasury', 'debit', $proof['amount_minor'], $m['location']);
            $add('A_DISPUTE', 'treasury', 'credit', $r['gross_minor'], 'dispute:'.$dispute);
            $eventCredit = $r['operator'] === 'event_host';
            if ($eventCredit) $owner = 'customer:'.$r['host_customer_id'];
            $disputeAccount = $eventCredit ? 'L_CUSTOMER_CREDIT_DISPUTE' : 'L_PROVIDER_DISPUTE';
            $conditional = max(0, -$this->journal->balance($scope, $disputeAccount, $owner, $m['currency'], $r['id']));
            $add($disputeAccount, $owner, 'debit', $conditional, 'dispute:'.$dispute);
            $fx = $proof['amount_minor'] - $r['gross_minor'];
            $remainingDebt = 0;
            if ($r['fee_payer'] === 'bookboll') {
                $debt = $eventCredit ? ($s['customer_credit_debt_minor'] ?? 0) : $s['provider_debt_minor'];
                $add($eventCredit ? 'D_CUSTOMER_CREDIT' : 'D_PROVIDER', $owner, 'credit', $debt, $eventCredit ? 'credit:recovery' : 'receivable');
                $add($eventCredit ? 'L_CUSTOMER_CREDIT' : 'L_PROVIDER_PENDING', $owner, 'credit', $conditional - $debt, $m['location']);
                $add($fx >= 0 ? 'R_FX' : 'E_FX', 'company', $fx >= 0 ? 'credit' : 'debit', abs($fx), $m['location']);
            } else {
                $restored = $conditional + $fx;
                $offset = min($s['provider_debt_minor'], max(0, $restored));
                $add('D_PROVIDER', $owner, 'credit', $offset, 'receivable');
                $add('L_PROVIDER_PENDING', $owner, 'credit', max(0, $restored - $offset), $m['location']);
                $add('D_PROVIDER', $owner, 'debit', max(0, -$restored), 'receivable');
                $remainingDebt = max(0, $s['provider_debt_minor'] - $offset) + max(0, -$restored);
            }
            $id = $this->journal->post($scope, ['movement_id' => $dispute, 'purpose' => 'dispute_return', 'allocation_id' => $r['id'],
                'actor' => 'system:processor-evidence', 'reason' => 'Actual returned dispute principal; fees require separate evidence',
                'occurred_at' => $proof['occurred_at'], 'source' => ['withdrawal_event_id' => $event->id, 'proof' => $proof]], $lines);
            if ($remainingDebt) {
                DB::table('accounting_debts')->insert(['scope_id' => $scope, 'debt_key' => 'dispute-fx:'.$dispute,
                    'owner' => $owner, 'currency' => $m['currency'], 'amount_minor' => $remainingDebt, 'provisional' => false,
                    'due_at' => CarbonImmutable::parse($proof['occurred_at'])->utc(), 'event_id' => $id]);
            }

            return $id;
        });
    }

    /** Actual fee debit/return, never inferred from the dispute's won/lost status. */
    public function fee(int $scope, string $dispute, array $proof): int
    {
        return $this->journal->locked($scope, function () use ($scope, $dispute, $proof) {
            $withdrawal = $this->find($scope, $dispute, 'dispute_hold');
            if (! $withdrawal || ! is_int($proof['amount_minor'] ?? null) || ! $proof['amount_minor'] || empty($proof['balance_transaction_id'])) {
                throw new DomainException('Identified actual dispute fee movement required.');
            }
            if ($old = $this->find($scope, $proof['balance_transaction_id'], 'dispute_fee')) {
                if (Journal::canonical(json_decode($old->source, true)['proof']) !== Journal::canonical($proof)) {
                    throw new DomainException('Dispute fee evidence changed.');
                }

                return (int) $old->id;
            }
            $s = json_decode($withdrawal->source, true);
            $r = $s['receipt'];
            $m = $s['original_movement'];
            if (($proof['currency'] ?? '') !== $m['currency']) {
                throw new DomainException('Dispute fee currency mismatch.');
            }
            $amount = abs($proof['amount_minor']);
            $return = $proof['amount_minor'] < 0;
            $owner = 'provider:'.($r['business_id'] ?? '');
            $base = ['currency' => $m['currency'], 'lot' => $r['id']];
            $lines = [];
            $debt = null;
            $debtAmount = 0;
            $unpaid = 0;
            $add = function (string $account, string $who, string $side, int $value, string $location) use (&$lines, $base) {
                if ($value > 0) {
                    $lines[] = ['account' => $account, 'owner' => $who, 'side' => $side, 'amount_minor' => $value, 'location' => $location] + $base;
                }
            };
            if ($return) {
                $original = DB::table('accounting_events')->where('id', $proof['original_fee_event_id'] ?? null)->where('scope_id', $scope)->where('purpose', 'dispute_fee')->first();
                $originalSource = $original ? json_decode($original->source, true) : null;
                if (! $originalSource || $originalSource['withdrawal_event_id'] !== $withdrawal->id || $originalSource['proof']['amount_minor'] <= 0) {
                    throw new DomainException('Fee return needs the original payer and fee event.');
                }
                $returned = DB::table('accounting_events')->where('scope_id', $scope)->where('purpose', 'dispute_fee')
                    ->where('source->proof->original_fee_event_id', $original->id)->get()->sum(fn ($e) => abs(json_decode($e->source, true)['proof']['amount_minor']));
                if ($amount > $originalSource['proof']['amount_minor'] - $returned) {
                    throw new DomainException('Fee return exceeds original cost; additional movement requires review.');
                }
                $debt = DB::table('accounting_debts')->where('event_id', $original->id)->first();
                if ($debt) {
                    $collected = (int) DB::table('accounting_debt_collections')->where('debt_id', $debt->id)->sum('original_minor');
                    $reduced = (int) DB::table('accounting_debt_reductions')->where('debt_id', $debt->id)->sum('amount_minor');
                    $unpaid = min($amount, max(0, (int) $debt->amount_minor - $collected - $reduced));
                }
                $add('A_STRIPE_PENDING', 'treasury', 'debit', $amount, $m['location']);
                if ($r['fee_payer'] === 'bookboll') {
                    $add('E_DISPUTE', 'company', 'credit', $amount, $m['location']);
                } else {
                    $add('D_PROVIDER', $owner, 'credit', $unpaid, 'receivable');
                    $add('L_PROVIDER_PENDING', $owner, 'credit', $amount - $unpaid, $m['location']);
                }
            } else {
                $add('A_STRIPE_AVAILABLE', 'treasury', 'credit', $amount, $m['location']);
                if ($r['fee_payer'] === 'bookboll') {
                    $add('E_DISPUTE', 'company', 'debit', $amount, $m['location']);
                } else {
                    $covered = min($amount, max(0, -$this->journal->balance($scope, 'L_PROVIDER_AVAILABLE', $owner, $m['currency'])));
                    $add('L_PROVIDER_AVAILABLE', $owner, 'debit', $covered, 'owner:available');
                    $debtAmount = $amount - $covered;
                    $add('D_PROVIDER', $owner, 'debit', $debtAmount, 'receivable');
                }
            }
            $id = $this->journal->post($scope, ['movement_id' => $proof['balance_transaction_id'], 'purpose' => 'dispute_fee', 'allocation_id' => $r['id'],
                'actor' => 'system:processor-evidence', 'reason' => $return ? 'Actual dispute fee returned to original payer' : 'Actual dispute fee charged to original payer',
                'occurred_at' => $proof['occurred_at'], 'source' => ['withdrawal_event_id' => $withdrawal->id, 'proof' => $proof]], $lines);
            if ($debtAmount > 0) {
                DB::table('accounting_debts')->insert(['scope_id' => $scope, 'debt_key' => 'dispute-fee:'.$proof['balance_transaction_id'],
                    'owner' => $owner, 'currency' => $m['currency'], 'amount_minor' => $debtAmount, 'provisional' => false, 'due_at' => CarbonImmutable::parse($proof['occurred_at'])->utc(), 'event_id' => $id]);
            }
            if ($return && $debt) {
                $reduced = (int) DB::table('accounting_debt_reductions')->where('debt_id',$debt->id)->sum('amount_minor');
                $reduction = min($amount,(int) $debt->amount_minor - $reduced);
                if ($reduction > 0) {
                    DB::table('accounting_debt_reductions')->insert(['debt_id' => $debt->id, 'event_id' => $id, 'amount_minor' => $reduction]);
                }
            }

            return $id;
        });
    }

    private function find(int $scope,string $id,string $purpose): ?object
    {
        return DB::table('accounting_events')->where('scope_id',$scope)->where('movement_id',$id)->where('purpose',$purpose)->first();
    }
}
