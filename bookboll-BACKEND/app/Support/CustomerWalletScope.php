<?php
namespace App\Support;
use App\Models\{CustomerBookingCredit as Credit,User};

final class CustomerWalletScope
{
    public static function canViewPool(User $actor): bool
    {
        return AccessScope::isGlobal($actor) && $actor->hasCapability(Capabilities::VIEW_WALLET)
            && \App\Services\RefundReconciliation::allowed($actor);
    }

    public static function apply($query,User $actor) {
        if(AccessScope::isGlobal($actor))return $query;
        $payments=app(\App\Services\PaymentReportService::class)->authorizedQuery($actor)->select('payments.id');
        $games=EventAccessScope::apply(\App\Models\HostedGame::withUnpublished(),$actor)->select('id');
        return $query->where(fn($q)=>$q->whereIn('payment_id',$payments)->orWhereIn('game_id',$games));
    }
    public static function assertCredit(User $actor,Credit $credit): void {
        abort_unless(self::apply(Credit::query(),$actor)->whereKey($credit->id)->exists(),403,'This credit is outside your access scope.');
        if(!AccessScope::isGlobal($actor) && $credit->payment?->charge_id) {
            $all=\App\Models\Payment::where('charge_id',$credit->payment->charge_id)->pluck('id');
            $count=app(\App\Services\PaymentReportService::class)->authorizedQuery($actor)->whereIn('id',$all)->count();
            abort_unless($count===$all->count(),403,'This original payment includes records outside your access.');
        }
    }
}
