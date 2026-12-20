<?php

namespace App\Services;

use App\Models\{CustomerBookingCredit as Credit, User};
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/** Read-only reconciliation. Filters apply to activity only, never to the protected total. */
final class CustomerCreditPoolReport
{
    public function __construct(private CustomerBookingCredit $credits, private BookbollCreditStatement $statement) {}

    public function show(array $filters, User $actor): array
    {
        // A card webhook can settle between reading the pool and summing its
        // activity. Compare all three views at the same committed point in time.
        if (DB::transactionLevel() > 0) return $this->snapshot($filters, $actor);
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }
        return DB::transaction(fn () => $this->snapshot($filters, $actor));
    }

    private function snapshot(array $filters, User $actor): array
    {
        $pool = $this->credits->protectedPool();
        $customers = User::whereIn('id', Credit::select('user_id'))->get(['id','name'])->keyBy('id');
        $wallets = 0;
        foreach ($customers as $customer) {
            $b = $this->credits->statement($customer, readOnlyReport: true)['backing'];
            $wallets += $b['available_minor'] + $b['pending_minor'] + $b['reserved_minor'] + $b['refund_pending_minor'];
        }

        // A card reservation stays protected until success. Use refund states here,
        // since the old treasury statement removes principal at reservation time.
        $visibleKeys = ['booking_id'=>'view_bookings','booking_ref'=>'view_bookings',
            'member_id'=>'view_subscriptions','event_id'=>'view_events'];
        $hidden = array_keys(array_filter($visibleKeys,fn($cap)=>!$actor->hasCapability($cap)));
        $balance = 0;
        $rows = $this->statement->append(collect(),true,true)
            ->sortBy([['created_at','asc'],['key','asc']])
            ->map(function ($row) use (&$balance, $customers, $hidden) {
                foreach ($hidden as $field) unset($row[$field]);
                $balance += $row['amount_minor'];
                $row['balance_after_minor'] = $balance;
                $row['customer'] = $customers->get($row['customer_id'])?->name;
                $row['native_currency'] = $row['statement_conversion']['currency'];
                $row['native_minor'] = $row['original_earnings_minor'];
                $row['native_factor'] = $row['statement_conversion']['factor'];
                if ($row['credit_kind']==='issued' && $row['credit_source']==='event_earnings') $row['credit_kind']='host';
                unset($row['statement_conversion'],$row['original_earnings_minor'],$row['checkout_search']);
                return $row;
            })->reverse();

        $search = mb_strtolower(trim($filters['search'] ?? ''));
        $kind = $filters['movement'] ?? 'credit';
        $visible = $rows->filter(function ($row) use ($filters,$kind,$search) {
            if ($kind !== 'credit' && $row['credit_kind'] !== $kind) return false;
            $date = $row['created_at']->toDateString();
            if ((!empty($filters['from']) && $date < $filters['from']) || (!empty($filters['to']) && $date > $filters['to'])) return false;
            if ($search === '') return true;
            if ($id = \App\Support\WalletSearch::creditId($search)) return (int)$row['credit_id'] === $id;
            if ($id = \App\Support\WalletSearch::paymentId($search)) {
                if (in_array($id, [$row['source_payment_id'] ?? null, $row['credit_payment_id'] ?? null, $row['payment_id'] ?? null], true)) return true;
            }
            $keys = ['description','customer','credit_id','payment_ref','source_reference','source_payment_id',
                'credit_payment_id','booking_ref','provider_name','member_id','event_id'];
            return str_contains(mb_strtolower(implode(' ',array_map(fn($k)=>$row[$k] ?? '',$keys))),$search);
        });
        $page = (int)($filters['page'] ?? 1);
        return [
            'pool'=>$pool, 'wallets_minor'=>$wallets, 'difference_minor'=>$pool['protected_minor']-$wallets,
            'activity_minor'=>$balance, 'activity_difference_minor'=>$pool['protected_minor']-$balance,
            'entries'=>new LengthAwarePaginator($visible->forPage($page,25)->values(),$visible->count(),25,$page),
        ];
    }
}
