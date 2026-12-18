<?php

namespace App\Services;

use App\Models\Payment;
use App\Support\Money;
use App\Support\OwnedVenueAllocation;
use DomainException;

/** Pure historical attribution for a reviewed whole booking. No model saves or processor calls. */
final class HistoricalReceiptPlan
{
    public function project(array $state, array $scope, string $cutoff): array
    {
        $b = $state['booking'];
        $payments = $state['payments'];
        $rule = $scope['rule'];
        $operator = $scope['operator'];
        $channel = $scope['channel'];
        $creator = self::context($b['creation_context']);
        $manual = $channel === 'admin';
        $this->require($payments && $b['date'] && $b['date'] <= $cutoff && $b['created_at'] && substr($b['created_at'], 0, 10) <= $cutoff
            && $b['status'] !== 'cancelled' && $b['payment_method'] !== 'payment_skipped' && $b['payment_status'] !== 'payment_skipped'
            && $b['venue_id'] == $scope['venue_id'] && $scope['venue_name'] === $state['venue']['name']
            && preg_match('/^[a-f0-9]{64}$/D', $scope['evidence_sha256'])
            && array_column($payments, 'payment_id') === $scope['references'], 'cohort or sibling mismatch');
        $this->require(in_array($operator, ['provider','bookboll'], true)
            && in_array($channel, ['admin','marketplace','site'], true)
            && (!$creator || (($creator['channel'] ?? '') === $channel
                && ($creator['actor_kind'] ?? '') === ($manual ? 'staff' : 'customer')))
            && ($manual || !in_array($b['origin'], ['manual_admin','manual'], true)), 'creator mismatch');
        $this->require(($operator === 'bookboll' && $scope['business_id'] === null)
            || ($operator === 'provider' && $state['business'] && $state['business']['name'] === $scope['business_name']), 'business mismatch');
        $this->require($manual ? $rule === 'P05_MANUAL_ZERO_FEE' : in_array($rule, [
            'P01_CREATOR_EVIDENCE','P08_OWNERSHIP_AND_TRANSFER','P09_PROVIDER_DIRECT_CASH_ASSERTION',
            'P10_MISSING_HISTORICAL_OWN_FEE','P11_SAVED_QUOTE_RESTORATION','P12_EXACT_RETAINED_DEPOSITS',
        ], true), 'unsupported rule');
        if ($creator && isset($scope['actor_id'])) {
            $this->require($state['actor'] && ($creator['actor_id'] ?? null) === $scope['actor_id'], 'conflicting creator evidence');
        }
        if (!$creator) {
            $this->require($rule === 'P01_CREATOR_EVIDENCE' || $manual, 'missing creator evidence');
            $this->require($state['actor'] && ($manual || $scope['actor_id'] == $b['user_id']), 'unknown creator');
            $creator = ['version'=>1, 'channel'=>$channel, 'actor_kind'=>$manual ? 'staff' : 'customer',
                'actor_id'=>$scope['actor_id'], 'basis'=>'reviewed_historical_creator'];
            $b['creation_context'] = self::json($creator);
        }
        $bc = self::context($b['financial_context']);
        if ($rule === 'P08_OWNERSHIP_AND_TRANSFER') {
            $this->require($scope['effective_from'] <= $b['date'] && $b['date'] <= $scope['effective_to'], 'outside historical ownership');
            $b['financial_context'] = self::json($this->ownership($bc, $scope, $state));
        }
        if ($manual) {
            $this->require($state['actor'] && ($creator['actor_id'] ?? null) === $scope['actor_id'], 'missing staff evidence');
            $b['origin'] = 'manual_admin';
            $b['commission_effective_pct'] = 0;
            $b['commission_fee_minor'] = 0;
            $b['payment_breakdown'] = self::json(array_replace(self::context($b['payment_breakdown']), ['commission_amount'=>0]));
            $b['financial_context'] = self::json($this->manual($bc, $creator));
        }
        $quote = null;
        if ($rule === 'P11_SAVED_QUOTE_RESTORATION') {
            $online = array_values(array_filter($payments, fn ($p) => $p['method'] === 'online'));
            $this->require(count($payments) === 2 && count($online) === 1 && !(float)$b['loyalty_discount']
                && array_sum(array_map(self::minor(...), $payments)) === Money::toMinor($b['total_price'], $b['currency']), 'ambiguous quote');
            $quote = self::context($online[0]['financial_context']);
            $fee = $quote['net_fee_minor'] ?? $quote['fee_minor'] ?? null;
            $merchant = $quote['merchant_share_minor'] ?? null;
            $this->require(is_int($fee) && is_int($merchant) && min($fee, $merchant) >= 0
                && $fee + $merchant === self::minor($online[0]) && ($quote['currency'] ?? '') === $b['currency'], 'quote does not conserve');
        }
        $matches = 0;
        foreach ($payments as $i => $p) {
            $id = $p['id'];
            $c = self::context($p['financial_context']);
            $this->require($p['payment_id'] && preg_match('/^[A-Z]{3}$/D', (string)$p['currency']) && is_numeric($p['amount']) && $p['currency'] === $b['currency'] && self::minor($p) >= 0
                && $p['created_at'] && substr($p['created_at'], 0, 10) <= $cutoff
                && in_array($p['status'], ['paid','pending'], true) && !$p['payment_refund_id']
                && in_array($p['type'], ['full','booking','deposit','remaining','balance'], true)
                && $p['source_type'] !== 'hosted_game' && empty($c['collection_fee']) && ($c['channel'] ?? '') !== 'dashboard', 'excluded receipt');
            if ($rule === 'P08_OWNERSHIP_AND_TRANSFER') {
                $this->require(!$state['allocations'][$id] && !$p['reconciliation_batch_id'], 'existing transfer or allocation');
                $p['financial_context'] = self::json($this->ownership($c, $scope, $state));
            } else {
                $this->require(($c['operator'] ?? '') === $operator
                    && ($operator !== 'provider' || ($c['business_id'] ?? null) == $scope['business_id'])
                    && ($manual || ($c['channel'] ?? $channel) === $channel), 'unverified historical operator');
            }
            if ($manual) {
                $p['financial_context'] = self::json($c = $this->manual($c, $creator));
                $p['recipient'] = $operator === 'bookboll' ? '@bookboll' : ($c['provider_recipient'] ?? null);
                $this->require((bool)$p['recipient'], 'missing provider recipient');
                $state['allocations'][$id] = $operator === 'bookboll' ? OwnedVenueAllocation::plan($p, $c) : [];
                $this->require(is_array($state['allocations'][$id]), 'unverified manual split');
            } elseif (in_array($rule, ['P10_MISSING_HISTORICAL_OWN_FEE','P11_SAVED_QUOTE_RESTORATION'], true)) {
                $this->require($operator === 'bookboll' && !$state['allocations'][$id] && !$p['reconciliation_batch_id'], 'existing split or transfer');
                $amount = self::minor($p);
                if ($quote === null) {
                    $this->require(!isset($c['fee_rate']) && !isset($bc['fee_rate']) && !isset($c['fee_minor']) && !isset($c['net_fee_minor']) && !isset($bc['fee_minor']) && !isset($bc['net_fee_minor'])
                        && $b['commission_fee_minor'] === null && $b['commission_effective_pct'] === null
                        && !($p['type'] === 'deposit' && $p['method'] === 'online')
                        && !in_array('deposit_remaining_on_arrival', [$b['payment_method'], $c['payment_method'] ?? null], true), 'saved terms or deposit exception');
                    $split = Money::split($amount, 20)['fee'];
                } else {
                    $this->require(in_array($p['type'], ['full','booking'], true), 'quote receipt type');
                    $split = $p['method'] === 'online' ? $fee : 0;
                }
                $state['allocations'][$id] = [];
                foreach (['platform'=>$split,'venue'=>$amount-$split] as $bucket => $minor) {
                    if ($bucket === 'platform' && !$minor) continue;
                    $state['allocations'][$id][] = ['bucket'=>$bucket,'amount_minor'=>$minor,'currency'=>$p['currency'],
                        'fee_rate'=>$quote === null ? 20 : ($quote['fee_rate'] ?? null),
                        'basis'=>$quote === null ? HistoricalOwnedFeeReconciliation::POLICY : HistoricalOwnedFeeReconciliation::RESTORED_QUOTE];
                }
            } elseif ($rule === 'P12_EXACT_RETAINED_DEPOSITS' && $p['payment_id'] === $scope['target']) {
                $model = (new Payment)->newFromBuilder($p);
                $model->setRelation('booking', (new \App\Models\Booking)->newFromBuilder($b));
                $model->setRelation('ownedAllocations', collect($state['allocations'][$id]));
                $this->require(!$p['reconciliation_batch_id'] && (new HistoricalRetainedDepositReconciliation)->eligible($model), 'not an exact deposit');
                $p['type'] = 'deposit';
                $p['recipient'] = '@bookboll';
                $p['reconciliation_batch_id'] = HistoricalRetainedDepositReconciliation::POLICY;
                $p['financial_context'] = self::json(array_replace($c, ['reconciliation_kind'=>'deposit_to_fee','correction_basis'=>$p['reconciliation_batch_id']]));
                $matches++;
            } elseif ($rule === 'P09_PROVIDER_DIRECT_CASH_ASSERTION' && $p['payment_id'] === $scope['target']) {
                $this->require($operator === 'provider' && $b['date'] < '2026-11-10' && $p['created_at'] < '2026-11-10'
                    && $p['status'] === 'pending' && !$p['reconciliation_batch_id'] && !$state['allocations'][$id]
                    && in_array($p['method'], ['cash','on_arrival'], true) && in_array($p['type'], ['remaining','balance'], true)
                    && $p['recipient'] && $p['recipient'] === ($c['provider_recipient'] ?? null), 'not verified provider arrival');
                $p['status'] = 'paid';
                $p['financial_context'] = self::json($c + ['historical_cash_assertion'=>true, 'collection_time_inferred'=>true]);
                $matches++;
            }
            $payments[$i] = $p;
        }
        if (in_array($rule, ['P09_PROVIDER_DIRECT_CASH_ASSERTION','P12_EXACT_RETAINED_DEPOSITS'], true)) {
            $this->require($matches === 1, 'missing or ambiguous exception');
        }
        return array_replace($state, ['booking'=>$b,'payments'=>$payments]);
    }

    private function manual(array $c, array $creator): array
    {
        return array_replace($c, ['channel'=>'admin','fee_rate'=>0,'fee_minor'=>0,'net_fee_minor'=>0,
            'channel_basis'=>$creator['basis'],'creator_id'=>$creator['actor_id'],'creator_correction_version'=>1]);
    }

    private function ownership(array $c, array $scope, array $state): array
    {
        $this->require(in_array($c['operator'] ?? 'unknown', ['unknown', $scope['operator']], true)
            && empty($c['business_id']) && ($c['channel'] ?? $scope['channel']) === $scope['channel'], 'conflicting frozen owner');
        return array_replace($c, ['operator'=>$scope['operator'],'business_id'=>$scope['business_id'],
            'business_name'=>$state['business']['name'] ?? null,
            'provider_recipient'=>$state['business'] ? \App\Support\PaymentRecipient::forBusiness((new \App\Models\Business)->newFromBuilder($state['business'])) : null,
            'venue_id'=>$scope['venue_id'],
            'ownership_basis'=>'approved_historical_mapping','channel'=>$scope['channel']]);
    }

    public static function minor(array $p): int
    {
        return Money::toMinor($p['amount'], $p['currency']);
    }

    public static function context(?string $raw): array
    {
        return $raw === null ? [] : json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }

    public static function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function require(bool $ok, string $reason): void
    {
        if (!$ok) throw new DomainException($reason);
    }
}
