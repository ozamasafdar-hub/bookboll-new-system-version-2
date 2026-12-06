<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\HostedGame;
use App\Support\EventPaymentSummary;

final class EventFinancialSummary
{
    /** Multiple currencies are retained separately, including historical retries. */
    public function forGames(array $gameIds): array
    {
        if (! $gameIds) return [];
        $payments = Payment::query()->where('source_type', 'event_join')
            ->whereIn('financial_context->hosted_game_id', array_map('intval', $gameIds))
            ->with('paymentRefund:id,status')
            ->get(['id', 'source_type', 'amount', 'currency', 'status', 'financial_context', 'processor_adjustment', 'payment_refund_id']);
        $cancelled = HostedGame::withUnpublished()->whereIn('id', $gameIds)
            ->where(fn ($q) => $q->where('status', 'cancelled')->orWhere('moderation_status', 'removed'))
            ->pluck('id')->flip();
        $receipts = $payments->map(function ($payment) use ($cancelled) {
            return $payment->toArray() + ['event_cancelled' => $cancelled->has($payment->financial_context['hosted_game_id'] ?? '')];
        });
        $result = [];
        foreach (EventPaymentSummary::fromPayments($receipts) as $summary) {
            $result[$summary['game_id']][] = $summary;
        }

        return $result;
    }
}
