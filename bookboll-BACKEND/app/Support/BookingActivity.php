<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Read-only activity. Each bookings.id is counted once, never once per payment. */
final class BookingActivity
{
    /** Mirrors Booking::customer_status so filters and charts agree with the calendar. */
    public static function statusSql(): string
    {
        return "CASE WHEN bookings.status = 'pending' AND (
            EXISTS (SELECT 1 FROM payments dp WHERE dp.booking_id = bookings.id AND dp.type = 'deposit' AND dp.status = 'paid')
            OR (bookings.payment_status = 'deposit_paid' AND bookings.refunded_at IS NULL AND COALESCE(bookings.refunded_amount, 0) = 0
                AND NOT EXISTS (SELECT 1 FROM payments dp WHERE dp.booking_id = bookings.id AND dp.type = 'deposit'))
            ) THEN 'confirmed' ELSE COALESCE(NULLIF(bookings.status, ''), 'pending') END";
    }

    // Mirrors PaymentReportRules::channel, including the immutable creation stamp.
    public static function channelSql(): string
    {
        return "COALESCE(NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(bookings.creation_context, '$.channel')), 'null'), ''),
            CASE WHEN bookings.origin IN ('manual_admin','manual') THEN 'admin'
            WHEN bookings.commission_channel IN ('site','marketplace') THEN bookings.commission_channel
            WHEN bookings.origin IN ('bookboll_web','bookboll_app','customer_game') THEN 'marketplace'
            WHEN bookings.origin IN ('provider_site','whitelabel','white_label') THEN 'site'
            WHEN bookings.origin = 'class_program' THEN 'auto' ELSE 'unknown' END)";
    }

    public static function purposeSql(): string
    {
        return "CASE WHEN bookings.origin = 'class_program' OR bookings.record_purpose = 'membership_session' THEN 'membership_session'
            WHEN bookings.record_purpose = 'provider_slot_block' OR bookings.payment_method = 'payment_skipped' OR bookings.payment_status = 'payment_skipped' THEN 'provider_slot_block'
            WHEN bookings.record_purpose = 'needs_review' THEN 'needs_review' ELSE 'booking' END";
    }

    /** The caller scopes bookings and projects purposeSql() as activity_purpose. */
    public static function eligible($query)
    {
        return $query->where('activity_purpose','booking')->whereIn('status',['pending','confirmed','completed'])
            ->whereNull('refunded_at')->where(fn($q)=>$q->whereNull('payment_status')->orWhereNotIn('payment_status',['cancelled','refunded']));
    }

    /** Venue reservations only. A cancelled block or class session is not a lost booking. */
    private static function reservationBreakdown($base): array
    {
        // EXISTS keeps one row per actor even when they hold several roles. There
        // is no historical staff-role snapshot, so only use an identifiable
        // canceller with one unambiguous team type as a fallback. Never infer
        // the canceller from the creator, venue owner, or imported history user.
        $actors = User::query()->select('users.id')->withExists([
            'roles as platform_actor' => fn ($roles) => $roles->whereIn('roles.name', Capabilities::platformRoles()),
            'roles as provider_actor' => fn ($roles) => $roles->whereIn('roles.name', Capabilities::providerRoles()),
        ]);

        // A missing cancelled_by can also mean a deleted account or an import.
        // Only the system's own cancellation history identifies automated actions.
        $actor = "CASE
            WHEN activity_status <> 'cancelled' THEN NULL
            WHEN JSON_UNQUOTE(JSON_EXTRACT(activity.creation_context, '$.event_moderator_id')) REGEXP '^[1-9][0-9]*$' THEN 'platform'
            WHEN JSON_UNQUOTE(JSON_EXTRACT(activity.creation_context, '$.customer_cancellation')) = 'true'
                OR activity.cancelled_by = activity.user_id THEN 'customer'
            WHEN activity.cancelled_by IS NULL AND (
                SELECT bh.description LIKE 'Cancelled by System.%'
                    OR bh.description LIKE 'Booking cancelled from % to cancelled by System.'
                FROM booking_histories bh WHERE bh.booking_id = activity.id
                    AND bh.action = 'booking_cancelled' ORDER BY bh.id DESC LIMIT 1
            ) THEN 'automated'
            WHEN actor.platform_actor AND NOT actor.provider_actor THEN 'platform'
            WHEN actor.provider_actor AND NOT actor.platform_actor THEN 'provider'
            ELSE 'unknown' END";
        $groups = $base->where('activity_purpose', 'booking')
            ->leftJoinSub($actors, 'actor', 'actor.id', '=', 'activity.cancelled_by')
            ->selectRaw("activity_status, $actor AS actor_type, COUNT(*) AS n")
            ->groupBy('activity_status', 'actor_type')->get();

        $reservations = ['total'=>0, 'pending'=>0, 'confirmed'=>0, 'completed'=>0, 'no_show'=>0, 'other'=>0];
        $cancellations = ['total'=>0, 'customer'=>0, 'provider'=>0, 'platform'=>0, 'automated'=>0, 'unknown'=>0];
        foreach ($groups as $group) {
            $count = (int) $group->n;
            $reservations['total'] += $count;
            if ($group->activity_status === 'cancelled') {
                $cancellations['total'] += $count;
                $cancellations[$group->actor_type] += $count;
            } else {
                $key = in_array($group->activity_status, ['pending','confirmed','completed','no_show'], true)
                    ? $group->activity_status : 'other';
                $reservations[$key] += $count;
            }
        }

        return compact('reservations', 'cancellations');
    }

    public static function summarize($query, array $filters, bool $summaryOnly = false, $financialQuery = null): array
    {
        $source = (clone $query)->reorder()->setEagerLoads([])->select('bookings.*')
            ->selectRaw(self::channelSql().' AS activity_channel')->selectRaw(self::purposeSql().' AS activity_purpose')
            ->selectRaw(self::statusSql().' AS activity_status');
        $base = fn () => DB::query()->fromSub(clone $source->toBase(), 'activity');
        // Counts booking activity, including unpaid reservations; never claims these are visits or receipts.
        $eligible = fn () => self::eligible($base());
        $matched = $base()->count();
        $count = $eligible()->count();
        $identifiedQuery=fn()=>$eligible()->whereNotNull('user_id')->whereNotIn('user_id',\App\Models\User::where('email','walkin@bookboll.local')->select('id'));
        $identified = $identifiedQuery()->count();
        $frequencies = $identifiedQuery()->selectRaw('user_id, COUNT(*) AS n')->groupBy('user_id');
        $distribution = DB::query()->fromSub($frequencies,'frequency')->selectRaw('n, COUNT(*) AS customers')->groupBy('n')->get();
        $customers = (int) $distribution->sum('customers');
        $repeat = (int) $distribution->where('n','>',1)->sum('customers');
        if ($summaryOnly) {
            return [
                'version'=>1, 'detail'=>'summary', 'matched'=>$matched, 'active'=>$count,
                'customers'=>$customers, 'identified_bookings'=>$identified, 'walk_in_bookings'=>$count-$identified,
                'per_customer'=>$customers ? round($identified/$customers,2) : null,
                'repeat_customers'=>$repeat, 'repeat_pct'=>$customers ? round($repeat/$customers*100,1) : null,
                'slot_blocks'=>$base()->where('activity_purpose','provider_slot_block')->count(),
                'cancelled'=>$base()->where('status','cancelled')->count(),
                'coverage'=>['status'=>'complete','matched'=>$matched],
            ];
        }
        $buckets = [1=>0,2=>0,3=>0,5=>0];
        foreach ($distribution as $row) $buckets[$row->n >= 5 ? 5 : ($row->n >= 3 ? 3 : (int)$row->n)] += (int)$row->customers;
        $dateColumn = ($filters['date_basis'] ?? 'booking') === 'created' ? 'created_at' : 'date';
        if ($dateColumn === 'created_at') {
            // Match the venue-local record date used by the table, filters and export.
            // MySQL installations may not have named time zone tables available.
            $zone = new \DateTimeZone(config('app.timezone'));
            $zones = [];
            $days = [];
            $records = $eligible()->whereNotNull('activity.created_at')
                ->leftJoinSub(DB::table('venues')->select('id','timezone_override'), 'v','v.id','=','activity.venue_id')
                ->select('activity.created_at','v.timezone_override')->cursor();
            foreach ($records as $record) {
                $key = $record->timezone_override ?: $zone->getName();
                $zones[$key] ??= new \DateTimeZone($key);
                $day = (new \DateTimeImmutable($record->created_at, $zone))->setTimezone($zones[$key])->format('Y-m-d');
                $days[$day] = ($days[$day] ?? 0) + 1;
            }
            ksort($days);
        } else {
            $days = $eligible()->whereNotNull('date')->selectRaw('DATE(date) AS day, COUNT(*) AS bookings')
                ->groupBy('day')->orderBy('day')->pluck('bookings','day')->all();
        }
        $monthly = $days && (strtotime(array_key_last($days))-strtotime(array_key_first($days)))/86400 > 120;
        $series = [];
        // Fill missing dates without truncating any part of history.
        if ($days) {
            $indexed = [];
            foreach ($days as $date=>$countForDay) {
                $label = $monthly ? substr($date,0,7) : $date;
                $indexed[$label] = ($indexed[$label] ?? 0) + (int)$countForDay;
            }
            $first = \Carbon\CarbonImmutable::parse(array_key_first($days))->startOfDay();
            $last = \Carbon\CarbonImmutable::parse(array_key_last($days))->startOfDay();
            if ($monthly) { $first=$first->startOfMonth(); $last=$last->startOfMonth(); }
            for ($day=$first; $day <= $last; $day=$monthly ? $day->addMonth() : $day->addDay()) {
                $label=$day->format($monthly ? 'Y-m' : 'Y-m-d');
                $series[]=['label'=>$label,'value'=>$indexed[$label] ?? 0];
            }
        }
        $group = fn ($key) => $base()->selectRaw("$key AS label, COUNT(*) AS value")->groupBy($key)->orderByDesc('value')->orderBy($key)->get()
            ->map(fn ($r)=>['label'=>$r->label ?: 'Not recorded','value'=>(int)$r->value])->all();
        $sales = $eligible()->when($financialQuery,fn($q)=>$q->whereIn('id',(clone $financialQuery)->reorder()->setEagerLoads([])->select('bookings.id')))
            ->selectRaw("COALESCE(NULLIF(currency,''),'Unknown') AS currency, SUM(total_price) AS amount")
            ->groupBy('currency')->orderBy('currency')->get()->map(fn ($r)=>['currency'=>$r->currency,'amount'=>(float)$r->amount])->all();
        $venues = $eligible()->selectRaw('venue_id, COUNT(*) AS bookings, COUNT(DISTINCT user_id) AS customers')
            ->groupBy('venue_id')->orderByDesc('bookings')->orderBy('venue_id')->get()->map(fn ($r)=>['id'=>(string)$r->venue_id,'bookings'=>(int)$r->bookings,'customers'=>(int)$r->customers])->all();
        $identifiedByVenue=$identifiedQuery()->selectRaw('venue_id, COUNT(DISTINCT user_id) AS customers')->groupBy('venue_id')->pluck('customers','venue_id');
        foreach($venues as &$venue) $venue['customers']=(int)($identifiedByVenue[$venue['id']] ?? 0);
        unset($venue);
        $walkIn = \App\Models\User::where('email', 'walkin@bookboll.local')->value('id');
        $listings = $eligible()->select('venue_id', 'listing_id')
            ->selectRaw('COUNT(*) AS bookings, COUNT(DISTINCT NULLIF(user_id, ?)) AS customers', [$walkIn ?? 0])
            ->groupBy('venue_id', 'listing_id')->orderByDesc('bookings')->orderBy('listing_id')->get()
            ->map(fn ($row) => [
                'id' => (string) $row->listing_id, 'venue_id' => (string) $row->venue_id,
                'bookings' => (int) $row->bookings, 'customers' => (int) $row->customers,
            ])->all();
        return [
            'version'=>1,'matched'=>$matched,'active'=>$count,'customers'=>$customers,'identified_bookings'=>$identified,
            ...self::reservationBreakdown($base()),
            'walk_in_bookings'=>$count-$identified,'per_customer'=>$customers ? round($identified/$customers,2) : null,
            'repeat_customers'=>$repeat,'repeat_pct'=>$customers ? round($repeat/$customers*100,1) : null,
            'slot_blocks'=>$base()->where('activity_purpose','provider_slot_block')->count(),
            'pending'=>$base()->where('activity_purpose','booking')->where('activity_status','pending')->count(),
            'cancelled'=>$base()->where('status','cancelled')->count(),
            'unclassified'=>$base()->where('activity_purpose','needs_review')->count(),
            'sales'=>$sales,'series'=>$series,'grain'=>$monthly ? 'month' : 'day',
            'undated'=>$eligible()->whereNull($dateColumn)->count(),
            'statuses'=>$group('activity_status'),'channels'=>$group('activity_channel'),'purposes'=>$group('activity_purpose'),
            'frequency'=>array_map(fn($key)=>['label'=>[1=>'1 booking',2=>'2 bookings',3=>'3–4 bookings',5=>'5+ bookings'][$key],'value'=>$buckets[$key]],array_keys($buckets)),
            'hours'=>$eligible()->selectRaw('HOUR(start_time) AS hour, COUNT(*) AS bookings')->whereNotNull('start_time')->groupBy('hour')->orderBy('hour')->get()
                ->map(fn($r)=>['label'=>sprintf('%02d:00',$r->hour),'value'=>(int)$r->bookings])->all(),
            'venues'=>$venues,'listings'=>$listings,'coverage'=>['status'=>'complete','matched'=>$matched],
        ];
    }
}
