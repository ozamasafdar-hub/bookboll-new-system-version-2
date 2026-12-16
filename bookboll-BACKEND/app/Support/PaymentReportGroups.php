<?php
namespace App\Support;

/** Checkout payments contain booking allocations; parents never add revenue. */
final class PaymentReportGroups
{
    private array $keys = [], $counts = [], $references = [], $kinds = [], $paymentReferences = [], $displayIds = [];

    private array $createdBySource = [];

    public function __construct(array $rows, bool $customerReceipts = false)
    {
        $charges = []; $bookingCheckouts = []; $online = []; $checkoutCharges = [];
        foreach ($rows as $r) {
            if (isset($r['created_at']) && ($source = PaymentReference::sourceId($r))) {
                $this->createdBySource[$source] = $r['created_at'];
            }
            if (($r['method'] ?? '') === 'online' && !empty($r['charge_id']) && !empty($r['payment_intent_id']))
                $charges[$r['currency'].'|'.$r['payment_intent_id']][$r['charge_id']] = true;
            if (!empty($r['checkout_reference']) && !empty($r['charge_id']))
                $checkoutCharges[$r['checkout_reference']][$r['charge_id']] = true;
        }
        foreach ($rows as $r) {
            if (empty($r['booking_id']) || empty($r['currency']) || ($r['row_kind'] ?? '') === 'receipt') continue;
            if (($r['method'] ?? '') !== 'online') continue;
            $charge = $r['charge_id'] ?? null; $intent = $r['payment_intent_id'] ?? null;
            $candidates = $intent ? array_keys($charges[$r['currency'].'|'.$intent] ?? []) : [];
            if (!$charge && count($candidates) > 1) continue;
            $identity = $charge ?: ($candidates[0] ?? ($intent ? 'intent:'.$intent : null));
            $checkout = $r['checkout_reference'] ?? null;
            if (!$identity && !$checkout) continue;
            $checkout ??= 'CHK-'.strtoupper(substr(hash('sha256',$r['currency'].'|'.$identity),0,16));
            $stableCheckout = !empty($r['checkout_reference']) && count($checkoutCharges[$checkout] ?? []) <= 1;
            $key = 'online:'.hash('sha256',$r['currency'].'|'.($stableCheckout ? $checkout : ($identity ?: $checkout)));
            $online[(string)$r['id']] = [$key,$checkout];
            if (($r['type'] ?? '') === 'deposit') $bookingCheckouts[$r['booking_id']][$checkout] = true;
        }
        foreach ($rows as $r) {
            if (empty($r['booking_id']) || empty($r['currency']) || ($r['row_kind'] ?? '') === 'receipt') continue;
            $id = (string)$r['id'];
            if (isset($online[$id])) {
                [$key,$checkout] = $online[$id]; $kind = 'online';
            } elseif (($r['method'] ?? '') !== 'online' && in_array($r['type'] ?? '', ['remaining','full'], true)) {
                $candidates = array_keys($bookingCheckouts[$r['booking_id']] ?? []);
                $checkout = $r['checkout_reference'] ?? (count($candidates) === 1 ? $candidates[0] : null);
                if (!$checkout) continue;
                // Offline balances are collected per booking, even when their deposits shared a checkout.
                $collector = ($r['operator'] ?? '').'|'.($r['business_id'] ?? '').'|'.($r['customer_id'] ?? $r['customer_email'] ?? '');
                $key = 'remaining:'.hash('sha256',$checkout.'|booking:'.$r['booking_id'].'|'.$r['currency'].'|'.$collector); $kind = 'remaining';
            } else continue;
            $this->keys[$id] = $key;
            $this->counts[$key] = ($this->counts[$key] ?? 0) + 1;
            $this->references[$key] = $checkout;
            $this->kinds[$key] = $kind;
            $this->paymentReferences[$key] = $checkout.'-'.($kind === 'online' ? 'ONLINE' : 'BAL').'-'.strtoupper(substr(explode(':',$key,2)[1],0,6));
            if ($sourceId = PaymentReference::sourceId($r)) $this->displayIds[$key] = min($this->displayIds[$key] ?? $sourceId, $sourceId);
        }
        if ($customerReceipts) {
            foreach ($rows as $row) {
                $id = (string)$row['id'];
                if (isset($this->keys[$id]) || empty($row['currency']) || !empty($row['wallet_charge'])
                    || $row['category'] === 'unclassified' || count($row['source_receipt_ids'] ?? []) > 1) continue;
                if (!empty($row['member_receipt_id'])) {
                    $key = $row['source_payment_id'];
                    $this->keys[$id] = $key;
                    $this->counts[$key] = ($this->counts[$key] ?? 0) + 1;
                    $this->kinds[$key] = 'receipt';
                    continue;
                }
                $source = PaymentReference::sourceId($row);
                if (!$source) continue;
                // Older subscriptions may store the two shares directly against a single card charge.
                $charge = $row['method'] === 'online' ? ($row['charge_id'] ?? null) : null;
                $key = 'receipt:'.$row['currency'].'|'.($charge ? 'charge:'.$charge : 'payment:'.$source);
                $this->keys[$id] = $key;
                $this->counts[$key] = ($this->counts[$key] ?? 0) + 1;
                $this->kinds[$key] = 'receipt';
                $this->displayIds[$key] = min($this->displayIds[$key] ?? $source, $source);
            }
        }
    }

    public function key(array $r): ?string { return $this->keys[(string)$r['id']] ?? null; }

    public static function status(array $allocations): string
    {
        // A fully reversed allocation can retain a zero-value paid sibling.
        $valued = array_filter($allocations, fn ($row) => (float) $row['amount'] !== 0.0);
        $statuses = array_values(array_unique(array_column($valued ?: $allocations, 'status')));
        sort($statuses);
        return match ($statuses) {
            ['paid', 'refunded'] => 'partially_refunded',
            ['paid', 'pending'] => 'partially_paid',
            default => count($statuses) === 1 ? $statuses[0] : 'mixed',
        };
    }

    public function decorate(array $r): array
    {
        $r['source_payment_reference'] = PaymentReference::forRow($r);
        if ($key = $this->key($r)) {
            if (isset($this->references[$key])) {
                $r['checkout_reference'] = $this->references[$key];
                $r['checkout_payment_reference'] = $this->paymentReferences[$key];
            }
            if (isset($this->displayIds[$key])) {
                $r['created_at'] = $this->createdBySource[$this->displayIds[$key]] ?? null;
            }
            // Preserve the full-scope alias when a filtered provider view is regrouped.
            $r['display_reference'] ??= isset($this->displayIds[$key]) ? PaymentReference::format($this->displayIds[$key]) : null;
        }
        $r['display_reference'] ??= $r['source_payment_reference'];
        return $r;
    }

    public function entries(array $rows, bool $platform): array
    {
        $decorated = array_map($this->decorate(...), $rows);
        return iterator_to_array($this->statementEntries($decorated, $platform), false);
    }

    /** Yield statement entries from rows already decorated for this access scope. */
    public function statementEntries(array $decoratedRows, bool $platform): \Generator
    {
        $groups = [];
        foreach ($decoratedRows as $r) {
            $key = $this->key($r);
            if ($key && ($this->counts[$key] > 1 || $this->kinds[$key] === 'remaining')) $groups[$key][] = $r;
            else yield $r;
        }
        foreach ($groups as $key => $children) {
            $first = $children[0]; $kind = $this->kinds[$key];
            $hasUnbookedAllocation = false;
            $bookings = []; $minor = 0; $paid = 0; $pending = 0; $refunded = 0;
            foreach ($children as $r) {
                $amount = Money::toMinor($r['amount'],$r['currency']); $minor += $amount;
                if ($r['status'] === 'paid') $paid += $amount;
                if ($r['status'] === 'pending') $pending += $amount;
                if ($r['status'] === 'refunded') $refunded += $amount;
                if (empty($r['booking_id'])) {
                    $hasUnbookedAllocation = true;
                    continue;
                }
                $bookings[$r['booking_id']] ??= ['id'=>$r['booking_id'],'reference'=>$r['booking_ref'],
                    'venue_name'=>$r['venue_name'],'listing_name'=>$r['listing_name'],'allocations'=>[]];
                $bookings[$r['booking_id']]['allocations'][] = $r;
            }
            $unique = fn ($field,$fallback) => count(array_unique(array_column($children,$field))) === 1 ? ($first[$field] ?? $fallback) : $fallback;
            $partial = count($children) !== $this->counts[$key];
            yield [
                'id'=>$key, 'row_kind'=>$kind.'_group', 'kind'=>$kind,
                'payment_id'=>$first['checkout_payment_reference'] ?? $first['payment_id'],'checkout_reference'=>$first['checkout_reference'] ?? null,
                'display_reference'=>$first['display_reference'], 'membership_receipts'=>$unique('membership_receipts',null),
                'title'=>$kind === 'online' ? ($unique('type','full') === 'deposit' ? 'Online deposit' : 'Online payment') : ($kind === 'remaining' ? 'Remaining payment' : ($first['method'] === 'online' ? 'Online payment' : 'Customer payment')),
                'method'=>$kind === 'online' ? 'online' : $unique('method','mixed'), 'currency'=>$first['currency'],
                'amount'=>Money::toMajor($minor,$first['currency']), 'paid_amount'=>Money::toMajor($paid,$first['currency']),
                'pending_amount'=>Money::toMajor($pending,$first['currency']),
                'refunded_amount'=>Money::toMajor($refunded,$first['currency']),
                'created_at'=>$first['created_at'] ?? null, 'payment_date'=>max(array_column($children,'payment_date')),
                'sort_id'=>max(array_map(fn ($r)=>(int)($r['source_payment_id'] ?? $r['id']),$children)),
                'status'=>self::status($children),
                'customer_name'=>$unique('customer_name','Multiple customers'),'venue_name'=>$unique('venue_name','Multiple venues'),
                'channel'=>$unique('channel','mixed'),'recipient_label'=>$unique('recipient_label','Multiple recipients'),
                'source'=>$unique('source','mixed'), 'sales_origin'=>$unique('sales_origin','mixed'), 'listing_name'=>$unique('listing_name','Multiple listings'),
                'booking_count'=>count($bookings),'allocation_count'=>count($children),'partial'=>$partial,'scoped'=>!$platform,
                'bookings'=>array_values($bookings),'anchor'=>$first,
                'source_payment_id'=>$this->displayIds[$key] ?? $first['source_payment_id'] ?? $first['id'],
                'member_receipt_id'=>$unique('member_receipt_id',null), 'member_id'=>$unique('member_id',null),'program_id'=>$unique('program_id',null),
                'membership_name'=>$unique('membership_name',null),'subscription_id'=>$unique('subscription_id',null),
                ...($hasUnbookedAllocation ? ['allocations'=>$children] : []),
                'can_request_refund'=>$kind === 'online' && !$partial && $platform && collect($children)->every(fn ($r)=>!empty($r['can_request_refund'])),
            ];
        }
    }
}
