<?php

namespace App\Services;

use App\Models\{Booking, Business, ClassProgram, Listing, MembershipCollection, Payment, User};
use App\Support\{BookingPromotion, CommissionPolicy, MembershipListingPolicy, Money, StripeMinimumCharge};
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Each checkout records its rule and the point lots it holds. Receipts determine
 * earnings, so replaying a webhook cannot issue points twice. No cash ledger entries. */
final class ProviderRewards
{
    public function accounts(Request $request)
    {
        $user = $request->user();
        $filter = $request->validate(['business_id'=>'sometimes|integer|min:1', 'currency'=>'sometimes|string|size:3', 'page'=>'sometimes|integer|min:1|max:100000']);
        $accounts = DB::table('provider_reward_sales as s')->join('businesses as b', 'b.id', 's.business_id')
            ->when(isset($filter['business_id']), fn ($q) => $q->where('s.business_id', $filter['business_id']))
            ->when(isset($filter['currency']), fn ($q) => $q->where('s.currency', $filter['currency']))
            ->orderBy('b.name')->orderBy('s.currency')
            ->where('s.user_id', $user->id)->distinct()->get(['s.business_id', 's.currency', 'b.name']);
        if ($request->boolean('booking_activity')) {
            $entries = [];
            foreach ($accounts as $account) {
                $history = $this->project($user, $account->business_id, $account->currency, false, true)['history'];
                foreach ($history as $row) {
                    // One award per checkout. Show it once on the lead booking.
                    if ($row['kind'] === 'bookings' && ($row['earned'] || $row['pending'])) {
                        $entries[$row['reference']] = ['earned'=>$row['earned'], 'pending'=>$row['pending']];
                    }
                }
            }
            return sendSuccess('Booking rewards', ['entries'=>$entries]);
        }
        foreach ($accounts as $account) {
            $summary = $this->statement($user, $account->business_id, $account->currency, (int)($filter['page'] ?? 1));
            foreach ($summary as $key => $value) $account->$key = $value;
            $account->published = (bool) DB::table('provider_reward_rules')
                ->where(['business_id'=>$account->business_id, 'currency'=>$account->currency])
                ->orderByDesc('revision')->value('published');
            $account->factor = Money::factor($account->currency);
        }
        return sendSuccess('Provider points', ['accounts' => $accounts]);
    }

    public function preview(Request $request)
    {
        $data = $request->validate(['kind'=>'required|in:bookings,memberships,booking_link,membership_link', 'subject'=>'required|string|max:80',
            'currency'=>'required|string|size:3', 'subtotal_minor'=>'required|integer|min:1|max:1000000000']);
        $offer = match ($data['kind']) {
            'booking_link' => app(BookingPaymentLinks::class)->rewardPreview($data['subject'], $request->user()),
            'membership_link' => $this->periodOffer(MembershipCollection::where('reference',$data['subject'])
                ->where('channel','dashboard')->where('status','open')->firstOrFail(), $request->user()),
            default => $this->quote($request->user(), $data['kind'] === 'bookings'
                ? Listing::findOrFail($data['subject'])
                : ClassProgram::where('uuid', $data['subject'])->firstOrFail(), $data['currency'], $data['subtotal_minor']),
        };
        if ($offer && ($offer['currency'] !== $data['currency'] ||
            $offer['fee_base_minor'] + $offer['discount_minor'] !== (int)$data['subtotal_minor'])) $offer = null;
        return sendSuccess('Rewards', ['offer' => $offer ? array_intersect_key($offer, array_flip([
            'business', 'available', 'discount_minor', 'points_used', 'points_earned', 'earn_without', 'proof',
        ])) : null]);
    }

    public function periodOffer(MembershipCollection $order, User $customer, bool $lock = false): ?array
    {
        if (!$order->business_id || !$order->member_id || !$order->amount_minor
            || ($order->customer_id && (int)$order->customer_id !== $customer->id)
            || ($order->expires_at && $order->expires_at->isPast())
            || isset($order->terms['link_reward']) || isset($order->terms['credit'])) return null;
        if ($order->channel === 'dashboard' && !$order->customer_id) {
            $email = \App\Models\ProviderMember::find($order->member_id)?->email;
            if (!$email || strcasecmp(trim($email), trim((string)$customer->email)) !== 0) return null;
        }
        $program = ClassProgram::find($order->program_id);
        if (!$program) return null;
        $offer = $this->quote($customer, $program, $order->currency, $order->amount_minor, $lock);
        if (!$offer || $offer['business_id'] !== (int)$order->business_id) return null;
        $offer['proof'] = hash_hmac('sha256', $order->reference, $offer['proof']);
        return $offer;
    }

    /** Automatic invoices and customer renewals can earn, never silently spend. */
    public function earnRenewal(MembershipCollection $order, User $customer): void
    {
        if ($order->channel === 'dashboard' || !$order->member_id || !$order->business_id) return;
        $source = ['kind'=>'memberships','source_id'=>$order->id];
        if (DB::table('provider_reward_sales')->where($source)->exists()) return;
        if ($order->contract_id) {
            $items = DB::table('provider_reward_sales')->where('kind','memberships')
                ->where('source_id',$order->contract_id)->value('items');
            if ($items && isset(json_decode($items, true)[$order->id])) return;
        }
        $program = ClassProgram::find($order->program_id);
        if (!$program) return;
        $offer = $this->quote($customer, $program, $order->currency, $order->amount_minor, true);
        if ($offer && $offer['business_id'] === (int)$order->business_id) {
            $this->record($offer, [$order->id=>$order->amount_minor], false);
        }
    }

    public function quote(User $user, Listing|ClassProgram $item, string $currency, int $subtotal, bool $lock = false): ?array
    {
        if ($subtotal <= 0 || $subtotal > 1000000000) return null;
        $booking = $item instanceof Listing;
        $kind = $booking ? 'bookings' : 'memberships';
        $business = $booking
            ? (BookingPromotion::bookbollOwned($item) ? null : CommissionPolicy::businessFor($item))
            : MembershipListingPolicy::business($item);
        if (!$business || $business->status !== Business::STATUS_ACTIVE) return null;
        $row = DB::table('provider_reward_rules')->where('business_id', $business->id)->where('currency', $currency)
            ->orderByDesc('revision')->when($lock, fn ($q) => $q->sharedLock())->first();
        if (!$row?->published) return null;
        $rules = json_decode($row->rules, true, 512, JSON_THROW_ON_ERROR);
        if (!$rules[$kind]) return null;
        if ($lock) {
            throw_unless(DB::transactionLevel() > 0, \LogicException::class);
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
        }
        $lots = $this->available($user, $business->id, $currency, $lock);
        $points = array_sum($lots);
        $offer = ProviderRewardRules::example($rules, $currency, $subtotal, min(1000000000, $points));
        // Always leave a chargeable amount for memberships and Stripe checkouts.
        $minimum = max(1, Money::toMinor(StripeMinimumCharge::floorFor($currency) ?? 0, $currency));
        if ($offer['fee_base_minor'] < $minimum) {
            $blocks = intdiv(max(0, $subtotal - $minimum), $rules['discount_units'] * Money::factor($currency));
            $offer = ProviderRewardRules::example($rules, $currency, $subtotal, $blocks * $rules['redeem_points']);
        }
        $proof = hash_hmac('sha256', json_encode([$user->id, $kind, $item->id, $row->id, $currency, $subtotal,
            $offer['points_used'], $offer['discount_minor']]), config('app.key'));
        return $offer + [
            'earn_without'=>ProviderRewardRules::example($rules, $currency, $subtotal, 0)['points_earned'],
            'business'=>$business->name, 'business_id'=>$business->id, 'rule_id'=>$row->id, 'currency'=>$currency,
            'kind'=>$kind, 'available'=>$points, 'proof'=>$proof, 'lots'=>$lots, 'user_id'=>$user->id,
        ];
    }

    public function record(array $offer, array $items, bool $redeem): void
    {
        $used = $redeem ? $offer['points_used'] : 0;
        $needed = $used;
        $lots = [];
        foreach ($offer['lots'] as $id => $remaining) {
            if (!$needed) break;
            $lots[$id] = min($needed, $remaining);
            $needed -= $lots[$id];
        }
        abort_if($needed || ($redeem && array_sum($items) !== $offer['fee_base_minor']), 409, 'Refresh your points and try again.');
        DB::table('provider_reward_sales')->insert([
            'rule_id'=>$offer['rule_id'], 'user_id'=>$offer['user_id'], 'business_id'=>$offer['business_id'],
            'currency'=>$offer['currency'], 'kind'=>$offer['kind'], 'source_id'=>array_key_first($items),
            'items'=>json_encode($items, JSON_THROW_ON_ERROR), 'net_minor'=>array_sum($items),
            'discount_minor'=>$redeem ? $offer['discount_minor'] : 0, 'points_used'=>$used,
            'lots'=>json_encode($lots, JSON_THROW_ON_ERROR), 'created_at'=>now(),
        ]);
    }

    /** Resolve the current state from the same payment records as the wallet.
     * A pending sale holds its lots but never earns. Cancelled items release their
     * share of the hold back to the original lots, retaining their expiry dates. */
    public function available(User $user, int $business, string $currency, bool $lock = false): array
    {
        return $this->project($user, $business, $currency, $lock)['lots'];
    }

    public function statement(User $user, int $business, string $currency, int $page = 1): array
    {
        $result = $this->project($user, $business, $currency, false, true);
        $rows = array_reverse($result['history']);
        $totals = [];
        foreach (['earned','used','held','restored','expired','pending'] as $metric) {
            $totals[$metric] = array_sum(array_column($rows, $metric));
        }
        return $totals + [
            'points'=>array_sum($result['lots']), 'next_expiry'=>$result['next'],
            'offset'=>$result['debt'], 'entries'=>array_slice($rows, ($page - 1) * 10, 10),
            'has_more'=>count($rows) > $page * 10,
        ];
    }

    private function project(User $user, int $business, string $currency, bool $lock, bool $details = false): array
    {
        $sales = DB::table('provider_reward_sales as s')->join('provider_reward_rules as r', 's.rule_id', 'r.id')
            ->where(['s.user_id'=>$user->id, 's.business_id'=>$business, 's.currency'=>$currency])
            ->orderBy('s.id')->when($lock, fn ($q) => $q->lockForUpdate())->get(['s.*', 'r.rules']);
        if ($sales->isEmpty()) return ['lots'=>[], 'history'=>[], 'next'=>null, 'debt'=>0];
        $ids = ['bookings'=>[], 'memberships'=>[], 'booking_link'=>[]];
        foreach ($sales as $sale) {
            $sale->items = json_decode($sale->items, true);
            array_push($ids[$sale->kind], ...array_keys($sale->items));
        }
        $bookings = Booking::where('user_id', $user->id)->whereIn('id', $ids['bookings'])
            ->with('payments')->get()->keyBy('id');
        $orders = MembershipCollection::where('customer_id', $user->id)->where('business_id', $business)
            ->whereIn('id', $ids['memberships'])->get()->keyBy('id');
        $linked = \App\Models\BookingOnlineCollection::whereIn('id', $ids['booking_link'])->get()->keyBy('id');
        $payments = Payment::whereIn('id', $orders->flatMap(fn ($m) => [$m->payment_id, $m->terms['credit']['payment_id'] ?? null])
            ->concat($linked->pluck('payment_id'))->filter())
            ->get()->keyBy('id');
        $earned = $expiry = $spent = $history = [];
        foreach ($sales as $sale) {
            $paid = $returned = 0;
            $when = null;
            foreach ($sale->items as $id => $net) {
                if ($sale->kind === 'booking_link') {
                    $collection = $linked->get($id);
                    if (!$collection || in_array($collection->status, ['closed','expired','cancelled'], true)) {
                        $returned += $net;
                        continue;
                    }
                    if (!$collection->payment_id) continue;
                    $receipts = $payments->only([$collection->payment_id]);
                } elseif ($sale->kind === 'bookings') {
                    $b = $bookings->get($id);
                    if (!$b) continue;
                    if (in_array($b->status, ['cancelled','expired'], true) || $b->payment_status === 'refunded') {
                        $returned += $net;
                        continue;
                    }
                    $receipts = $b->payments;
                } else {
                    $m = $orders->get($id);
                    if (!$m) continue;
                    if (in_array($m->status, ['expired','void'], true)) { $returned += $net; continue; }
                    if (!$m->payment_id) continue;
                    $receipts = $payments->only(array_filter([$m->payment_id, $m->terms['credit']['payment_id'] ?? null]));
                }
                $received = $reversed = 0;
                foreach ($receipts as $p) {
                    if ($p->currency !== $currency || !in_array($p->status, ['paid','refunded'], true)) continue;
                    $amount = Money::toMinor($p->amount, $currency);
                    $received += $amount;
                    $reversed += $p->status === 'refunded' ? $amount : min($amount, max(0, (int) ($p->processor_adjustment['loss_minor'] ?? 0)));
                    $when = max($when, $p->paid_at ?? $p->created_at);
                }
                $returned += min($net, $reversed);
                if ($sale->kind !== 'bookings' || $b->payment_status === 'fully_paid' || $received >= $net) {
                    $paid += max(0, min($net, $received) - $reversed);
                }
            }
            $rules = json_decode($sale->rules, true);
            $earned[$sale->id] = ProviderRewardRules::example($rules, $currency, $paid, 0)['points_earned'];
            $expiry[$sale->id] = $rules['expiry_months']
                ? Carbon::parse($when ?? $sale->created_at)->addMonthsNoOverflow($rules['expiry_months'])->timestamp : PHP_INT_MAX;
            $held = $sale->points_used - intdiv($sale->points_used * $returned, max(1, $sale->net_minor));
            if ($details) {
                $pending = $paid + $returned < $sale->net_minor;
                $history[$sale->id] = [
                    'id'=>$sale->id, 'kind'=>$sale->kind === 'booking_link' ? 'bookings' : $sale->kind,
                    'reference'=>$sale->kind === 'booking_link' ? $linked->get($sale->source_id)?->booking_id : $sale->source_id,
                    'date'=>Carbon::parse($sale->created_at)->toIso8601String(),
                    'state'=>$returned >= $sale->net_minor ? 'reversed' : ($returned ? 'adjusted' : ($pending ? 'pending' : 'paid')),
                    'paid_minor'=>$paid, 'discount_minor'=>$sale->discount_minor,
                    'pending'=>$pending ? max(0, ProviderRewardRules::example($rules, $currency, $sale->net_minor - $returned, 0)['points_earned'] - $earned[$sale->id]) : 0,
                    'earned'=>$earned[$sale->id], 'used'=>$pending ? 0 : $held, 'held'=>$pending ? $held : 0,
                    'restored'=>$sale->points_used - $held, 'expired'=>0,
                ];
            }
            foreach (json_decode($sale->lots, true) as $lot => $points) {
                $spent[$lot] = ($spent[$lot] ?? 0) + min($points, $held);
                $held -= min($points, $held);
            }
        }
        // Refunding the source after spending cannot create a second discount.
        $lots = [];
        $debt = 0;
        asort($expiry);
        foreach ($expiry as $id => $end) {
            $left = $earned[$id] - ($spent[$id] ?? 0);
            if ($left < 0) $debt -= $left;
            elseif ($left && $end > now()->timestamp) $lots[$id] = $left;
            elseif ($details && $left) $history[$id]['expired'] = $left;
        }
        foreach ($lots as $id => $left) {
            if (!$debt) break;
            $lots[$id] -= min($debt, $left);
            $debt -= min($debt, $left);
        }
        $lots = array_filter($lots);
        $next = null;
        if ($details && $lots) {
            $end = $expiry[array_key_first($lots)];
            if ($end !== PHP_INT_MAX) {
                $count = 0;
                foreach ($lots as $id => $points) {
                    if ($expiry[$id] !== $end) break;
                    $count += $points;
                }
                $next = ['points'=>$count, 'date'=>Carbon::createFromTimestampUTC($end)->toIso8601String()];
            }
        }
        return compact('lots', 'history', 'next', 'debt');
    }
}
