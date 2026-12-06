<?php

namespace App\Services\Accounting;

use DomainException;
use Illuminate\Support\Facades\DB;

/** T02/T03: one cash event per charge, all saved receipt allocations together. */
final class CapturePosting
{
    public function __construct(private Journal $journal) {}

    public function post(int $scope, array $movement, array $receipts): int
    {
        foreach (['gross_minor', 'fee_minor', 'net_minor'] as $key) {
            if (! is_int($movement[$key] ?? null)) {
                throw new DomainException('Confirmed integer Stripe settlement amounts required.');
            }
        }
        if ($movement['gross_minor'] <= 0 || $movement['fee_minor'] < 0 || $movement['net_minor'] !== $movement['gross_minor'] - $movement['fee_minor']) {
            throw new DomainException('Stripe cash does not reconcile.');
        }
        if (! $receipts) {
            throw new DomainException('Every captured allocation must be identified.');
        }
        $lines = [];
        $gross = 0;
        $cost = 0;
        $ids = [];
        $lot = '';
        $add = function (string $account, string $owner, string $side, int $amount) use (&$lines, $movement, &$lot) {
            if ($amount < 0) {
                throw new DomainException('Negative allocation.');
            }
            if ($amount) {
                $lines[] = ['account' => $account, 'owner' => $owner, 'side' => $side, 'amount_minor' => $amount,
                    'currency' => $movement['currency'], 'location' => $movement['location'], 'lot' => $lot];
            }
        };
        $add('A_STRIPE_PENDING', 'treasury', 'debit', $movement['gross_minor']);
        foreach ($receipts as $r) {
            foreach (['gross_minor', 'company_minor', 'processing_minor'] as $k) {
                if (! is_int($r[$k] ?? null) || $r[$k] < 0) {
                    throw new DomainException('Incomplete saved receipt allocation.');
                }
            }
            if (! is_string($r['id'] ?? null) || $r['id'] === '' || isset($ids[$r['id']]) || $r['gross_minor'] <= 0 || $r['company_minor'] > $r['gross_minor']) {
                throw new DomainException('Invalid or duplicate receipt.');
            }
            if (! preg_match('/^[A-Z]{3}$/D', $r['original_currency'] ?? '') || ! is_int($r['original_gross_minor'] ?? null) || $r['original_gross_minor'] <= 0) {
                throw new DomainException('Original receipt currency and exact amount required.');
            }
            $ids[$r['id']] = true;
            $lot = $r['id'];
            if (! in_array($r['operator'] ?? '', ['provider', 'bookboll', 'event_host'], true) || ! in_array($r['fee_payer'] ?? '', ['provider', 'bookboll'], true)) {
                throw new DomainException('Saved owner and fee payer required.');
            }
            $gross += $r['gross_minor'];
            $cost += $r['processing_minor'];
            if (! is_int($gross) || ! is_int($cost)) {
                throw new DomainException('Allocation total overflow.');
            }
            $company = $r['operator'] === 'bookboll' ? $r['gross_minor'] : $r['company_minor'];
            $provider = $r['gross_minor'] - $company;
            if ($r['operator'] === 'event_host') {
                $host = 'customer:'.($r['host_customer_id'] ?? '');
                if (! preg_match('/^customer:[1-9][0-9]*$/D', $host) || $r['fee_payer'] !== 'bookboll') {
                    throw new DomainException('Event receipt requires its saved host and Bookboll-paid processing costs.');
                }
                $add('L_CUSTOMER_CREDIT', $host, 'credit', $provider);
                $add('L_COMPANY_DEFERRED', 'company', 'credit', $company);
                $add('E_PROCESSING', 'company', 'debit', $r['processing_minor']);
                continue;
            }
            $owner = 'provider:'.($r['business_id'] ?? '');
            if (($provider > 0 || $r['fee_payer'] === 'provider') && ! preg_match('/^provider:[1-9][0-9]*$/D', $owner)) {
                throw new DomainException('Saved provider identity required.');
            }
            if ($r['operator'] === 'bookboll' && $r['fee_payer'] === 'provider') {
                throw new DomainException('Owned-venue receipt cannot charge an external provider.');
            }
            $add('L_PROVIDER_PENDING', $owner, 'credit', $provider);
            // D11: captured cash is not automatically earned revenue.
            $add('L_COMPANY_DEFERRED', 'company', 'credit', $company);
            if ($r['fee_payer'] === 'provider') {
                $covered = min($provider, $r['processing_minor']);
                $add('L_PROVIDER_PENDING', $owner, 'debit', $covered);
                $add('D_PROVIDER', $owner, 'debit', $r['processing_minor'] - $covered);
            } else {
                $add('E_PROCESSING', 'company', 'debit', $r['processing_minor']);
            }
        }
        if ($gross !== $movement['gross_minor'] || $cost !== $movement['fee_minor']) {
            throw new DomainException('Receipt allocations do not reconcile to the complete charge.');
        }
        $lot = '';
        $add('A_STRIPE_PENDING', 'treasury', 'credit', $cost);
        usort($receipts, fn ($a, $b) => strcmp($a['id'], $b['id']));

        return $this->journal->locked($scope, function () use ($scope, $movement, $receipts, $lines) {
            $account = DB::table('accounting_scopes')->where('id', $scope)->value('processor_account');
            if (($movement['location'] ?? '') !== 'stripe:'.$account || empty($movement['charge_id'])) {
                throw new DomainException('Capture must belong to this processor account scope.');
            }
            if (DB::table('accounting_events')->where('scope_id', $scope)->where('purpose', 'capture_and_processing')
                ->where('movement_id', '!=', $movement['id'])->where('source->movement->charge_id', $movement['charge_id'])->exists()) {
                throw new DomainException('Charge already captured under different settlement evidence.');
            }
            if (DB::table('accounting_lines as l')->join('accounting_events as e', 'e.id', '=', 'l.event_id')
                ->where('e.scope_id', $scope)->where('e.purpose', 'capture_and_processing')->where('e.movement_id', '!=', $movement['id'])
                ->whereIn('l.lot', array_column($receipts, 'id'))->exists()) {
                throw new DomainException('Receipt already allocated to another charge.');
            }
            $this->journal->evidence($scope, $movement['id'], $movement);

            return $this->journal->post($scope, [
                'movement_id' => $movement['id'], 'purpose' => 'capture_and_processing', 'allocation_id' => 'whole-charge',
                'actor' => 'system:shadow-import', 'reason' => 'Verified gross settlement and saved owner/fee allocations',
                'occurred_at' => $movement['occurred_at'], 'source' => ['movement' => $movement, 'receipts' => $receipts],
            ], $lines);
        });
    }
}
