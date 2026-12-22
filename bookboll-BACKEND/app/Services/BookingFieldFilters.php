<?php

namespace App\Services;

use App\Models\{BookbollTreasuryAccount, BookbollTreasuryEntry, BusinessWalletEntry, Venue};
use App\Support\{AccessScope, BookingActivity, Capabilities};
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/** Narrow the scoped booking query before counts, charts, pagination and exports. */
final class BookingFieldFilters
{
    private const IDS = ['id','business_id','venue_id','listing_id','customer_id','payments','payer',
        'wallet','entries','treasury','treasury_entries'];
    private const CALCULATED = ['paid','refund','payment_status','tax','extras_total','discount_type','created_time'];
    private const OPERATORS = ['eq'=>'=', 'min'=>'>=', 'max'=>'<='];

    private array $rules = [];
    private bool $financial = false;

    public static function fromDashboard(array $filters): self
    {
        $instance = new self();
        $input = $filters['field_filters'] ?? '';
        if ($input !== '') {
            abort_unless(auth()->user()?->hasCapability(Capabilities::VIEW_BOOKINGS), 403);
            $groups = app(BookingReport::class)->groups();
            $instance->rules = self::parse($input, $groups);
            $sensitive = ['business','business_id'];
            foreach (['Price and discounts','Payment','Wallets'] as $group) {
                $sensitive = array_merge($sensitive, array_keys($groups[$group] ?? []));
            }
            $instance->financial = (bool) array_intersect(array_column($instance->rules, 'field'), $sensitive);
        }

        // Date basis is retained for existing analytics links. The two dashboard
        // date ranges may be used together and are always inclusive.
        $period = $filters['date_basis'] === 'created' ? 'created_date' : 'date';
        foreach (['date'=>$period,'created'=>'created_date'] as $prefix=>$field) {
            foreach (['from'=>'min','to'=>'max'] as $suffix=>$op) {
                $value = $filters[$prefix.'_'.$suffix] ?? '';
                if ($value !== '') $instance->rules[] = compact('field','op','value');
            }
        }
        return $instance;
    }

    public function needsFinancialAccess(): bool
    {
        return $this->financial;
    }

    /** Only fields returned by this user's export schema are accepted. */
    public static function parse(string $input, array $groups): array
    {
        $rules = json_decode($input, false, 8);
        if (!is_array($rules) || count($rules) > 48) {
            throw ValidationException::withMessages(['field_filters'=>'Choose up to 48 field filters.']);
        }
        $labels = array_merge(...array_values($groups));
        $result = [];
        foreach ($rules as $rule) {
            $field = $rule->field ?? null;
            $op = $rule->op ?? null;
            $value = $rule->value ?? null;
            if (!is_string($field) || !is_string($op) || !is_string($value) || trim($value)==='' || mb_strlen($value)>200) {
                throw ValidationException::withMessages(['field_filters'=>'Enter a field, comparison and value for each filter.']);
            }
            abort_unless(isset($labels[$field]), 403, 'One or more booking fields are unavailable.');
            $value = trim($value);
            $range = isset(self::OPERATORS[$op]);
            $valid = match (true) {
                in_array($field, self::IDS, true) => $op==='eq' && preg_match('/^[1-9][0-9]{0,18}$/D', $value),
                in_array($field, BookingReport::NUMBERS, true) => $range && preg_match('/^-?(?:\d+(?:\.\d*)?|\.\d+)$/D', $value),
                in_array($field, ['date','created_date'], true) => $range && preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $value, $d)
                    && checkdate((int)$d[2], (int)$d[3], (int)$d[1]),
                $field==='created_time' => $range && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D', $value),
                $field==='start', $field==='end' => $range && preg_match('/^(?:(?:[01]\d|2[0-3]):[0-5]\d|24:00)$/D', $value),
                default => in_array($op, ['eq','contains'], true),
            };
            if (!$valid) {
                throw ValidationException::withMessages(['field_filters'=>'Check the comparison and value for '.$labels[$field].'.']);
            }
            $result[] = compact('field','op','value');
        }
        return $result;
    }

    public function apply(Builder $query): void
    {
        $from = $to = null;
        $calculated = [];
        foreach ($this->rules as $rule) {
            ['field'=>$field, 'op'=>$op, 'value'=>$value] = $rule;
            if ($field==='created_date') {
                if ($op!=='max' && (!$from || $value > $from)) $from = $value;
                if ($op!=='min' && (!$to || $value < $to)) $to = $value;
            } elseif (in_array($field, self::CALCULATED, true)) {
                $calculated[] = $rule;
            } else {
                self::condition($query, $field, $op, $value);
            }
        }
        if ($from || $to) self::recordDates($query, $from, $to);
        if ($calculated) self::calculated($query, $calculated);
    }

    /** Expressions are fixed here. User values are always parameter bindings.
     * LOCATE treats %, _ and backslashes in references and names literally. */
    private static function text(Builder $query, string $expression, string $op, string $value, array $bindings = []): void
    {
        if ($op==='contains') {
            $query->whereRaw("LOCATE(LOWER(?), LOWER($expression)) > 0", [$value,...$bindings]);
        } else {
            $query->whereRaw("LOWER($expression) = LOWER(?)", [...$bindings,$value]);
        }
    }

    private static function condition(Builder $query, string $field, string $op, string $value): void
    {
        $columns = ['id'=>'id','customer_id'=>'user_id','listing_id'=>'listing_id','venue_id'=>'venue_id','players'=>'players',
            'price'=>'subtotal','total'=>'total_price','discount'=>'discount_amount','loyalty'=>'loyalty_discount'];
        if (isset($columns[$field])) {
            $query->where('bookings.'.$columns[$field], self::OPERATORS[$op], $value);
            return;
        }
        if ($field==='date') {
            $query->whereDate('bookings.date', self::OPERATORS[$op], $value);
            return;
        }
        if ($field==='start' || $field==='end') {
            $column = $field==='start' ? 'bookings.start_time' : 'bookings.end_time';
            $query->whereRaw("LEFT($column, 5) ".self::OPERATORS[$op].' ?', [$value]);
            return;
        }
        $related = [
            'venue'=>['venue','venues.name'], 'listing'=>['listing','listings.name'],
            'customer'=>['user','users.name'], 'email'=>['user','users.email'], 'phone'=>['user','users.phone'],
            'promo'=>['promocode','promocodes.code'],
            'resources'=>['resourcesAllocated',"CONCAT(resources.name, ' × ', COALESCE(booking_resource.quantity, 1))"],
            'extras'=>['addOns',"CONCAT(add_ons.name, ' × ', COALESCE(add_on_booking.quantity, 1))"],
            'payment_refs'=>['payments',"CONCAT('PAY-', LPAD(payments.id, GREATEST(6, CHAR_LENGTH(payments.id)), '0'))"],
        ];
        if (isset($related[$field])) {
            [$relation, $expression] = $related[$field];
            $query->whereHas($relation, fn($q)=>self::text($q, $expression, $op, $value));
            return;
        }
        if ($field==='payments' || $field==='payer') {
            $query->whereHas('payments', fn($q)=>$q->where($field==='payments' ? 'payments.id' : 'payments.user_id', $value));
            return;
        }
        if ($field==='method') {
            $query->where(fn($q)=>$q->whereHas('payments', fn($p)=>self::text($p,'payments.method',$op,$value))
                ->orWhere(function ($fallback) use ($op,$value) {
                    $fallback->whereDoesntHave('payments', fn($p)=>$p->whereNotNull('method')->where('method','!=',''));
                    self::text($fallback,'bookings.payment_method',$op,$value);
                }));
            return;
        }
        if ($field==='wallet' || $field==='entries') {
            $user = auth()->user();
            $entries = BusinessWalletEntry::where($field==='wallet' ? 'wallet_id' : 'id', $value)
                ->when(!AccessScope::isPlatform($user), fn($q)=>$q->whereHas('wallet',fn($w)=>$w->where('business_id',AccessScope::businessId($user))));
            $query->whereIn('bookings.id', $entries->select('booking_id'));
            return;
        }
        if (in_array($field,['treasury','treasury_entries','treasury_refs'], true)) {
            self::treasury($query, $field, $op, $value);
            return;
        }
        if ($field==='zone') {
            self::text($query, "COALESCE((SELECT NULLIF(v.timezone_override,'') FROM venues v WHERE v.id=bookings.venue_id), ?)",
                $op,$value,[config('app.timezone')]);
            return;
        }
        // Use the business at the time of sale, even after a venue transfer.
        if ($field==='business_id' || $field==='business') {
            $business = "CASE WHEN COALESCE(JSON_LENGTH(bookings.financial_context), 0)=0
                THEN (SELECT v.business_id FROM venues v WHERE v.id=bookings.venue_id)
                ELSE NULLIF(JSON_UNQUOTE(JSON_EXTRACT(bookings.financial_context,'$.business_id')), 'null') END";
            if ($field==='business_id') {
                $query->whereRaw("($business) = ?", [$value]);
            } else {
                self::text($query, "COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(bookings.financial_context,'$.business_name')), 'null'),
                    (SELECT b.name FROM businesses b WHERE b.id=($business)),
                    IF(COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(bookings.financial_context,'$.operator')), 'null'),
                        (SELECT v.operator_type FROM venues v WHERE v.id=bookings.venue_id))='bookboll', 'Bookboll', ''))",$op,$value);
            }
            return;
        }

        $expression = match ($field) {
            'reference'=>"COALESCE(NULLIF(bookings.booking_id,''), CONCAT('#', bookings.id))",
            'status'=>BookingActivity::statusSql(),
            'kind'=>"CASE bookings.origin WHEN 'customer_game' THEN 'Event' WHEN 'class_program' THEN 'Membership' ELSE 'Venue' END",
            'channel'=>BookingActivity::channelSql(),
            'purpose'=>"REPLACE(".BookingActivity::purposeSql().", '_', ' ')",
            'creator'=>"CASE COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(bookings.creation_context, '$.dashboard_origin')), 'null'),
                JSON_UNQUOTE(JSON_EXTRACT(bookings.creation_context, '$.actor_kind')))
                WHEN 'platform_dashboard' THEN 'Platform' WHEN 'provider_dashboard' THEN 'Provider'
                WHEN 'customer' THEN 'Customer' WHEN 'system' THEN 'System' ELSE 'Unknown' END",
            'currency'=>'bookings.currency',
        };
        self::text($query, $expression, $op, $value);
    }

    /** Match either the earning receipt or a ledger entry. A credit may be
     * spent on a different booking than the one funding the original payment. */
    private static function treasury(Builder $query, string $field, string $op, string $value): void
    {
        $account = BookbollTreasuryAccount::where('mode','recorded')->value('id');
        if ($field==='treasury' && (string)$account!==$value) {
            $query->whereRaw('1=0');
            return;
        }
        $receipts = app(BookbollEarnings::class)->query()->withoutEagerLoads()->select('booking_id');
        $entries = BookbollTreasuryEntry::from('bookboll_treasury_entries as te')
            ->leftJoin('payments as p','p.id','=','te.payment_id')
            ->where('te.account_id',$account)
            ->selectRaw("COALESCE(te.booking_id, NULLIF(JSON_UNQUOTE(JSON_EXTRACT(te.metadata, '$.booking_id')), 'null'), p.booking_id)");
        if ($field==='treasury_entries') {
            $query->whereIn('bookings.id', $entries->where('te.id',$value));
            return;
        }
        if ($field==='treasury_refs') {
            self::text($receipts, "CONCAT('payment:',payments.id)", $op,$value);
            self::text($entries, "CONCAT('entry:',te.id)", $op,$value);
        }
        $query->where(fn($q)=>$q->whereIn('bookings.id',$receipts)->orWhereIn('bookings.id',$entries));
    }

    /** Convert both local midnights separately to handle 23/25-hour days.
     * Avoid depending on named timezone tables being installed in MySQL. */
    private static function recordDates(Builder $query, ?string $from, ?string $to): void
    {
        $appZone = config('app.timezone');
        $overrides = Venue::whereIn('id',(clone $query)->reorder()->select('bookings.venue_id'))
            ->whereNotNull('timezone_override')->whereNotIn('timezone_override', ['', $appZone])
            ->pluck('timezone_override','id');
        $zones = $overrides->groupBy(fn($zone)=>$zone, true)->map(fn($rows)=>$rows->keys()->all());
        $zones[$appZone] = $overrides->keys()->all();
        $query->where(function ($dates) use ($zones, $appZone, $from, $to) {
            foreach ($zones as $zone=>$ids) {
                $dates->orWhere(function ($range) use ($zone, $ids, $appZone, $from, $to) {
                    if ($zone!==$appZone) {
                        $range->whereIntegerInRaw('bookings.venue_id', $ids);
                    } elseif ($ids) {
                        // Legacy bookings may have no venue or no override.
                        $range->where(fn($q)=>$q->whereNull('bookings.venue_id')->orWhereIntegerNotInRaw('bookings.venue_id',$ids));
                    }
                    if ($from) $range->where('bookings.created_at','>=', CarbonImmutable::parse($from,$zone)->startOfDay()->setTimezone($appZone));
                    if ($to) $range->where('bookings.created_at','<', CarbonImmutable::parse($to,$zone)->addDay()->startOfDay()->setTimezone($appZone));
                });
            }
        });
    }

    /** Evaluate only non-SQL calculations on the remaining scoped candidates.
     * Read the related records in bulk, once per chunk, for all rules together. */
    private static function calculated(Builder $query, array $rules): void
    {
        $fields = array_unique(array_column($rules,'field'));
        $scan = (clone $query)->reorder()->withoutEagerLoads();
        if (array_intersect($fields,['payment_status','paid'])) $scan->with('payments.ownedAllocations');
        if (in_array('refund',$fields)) $scan->with('payments.paymentRefund');
        if (in_array('extras_total',$fields)) $scan->with('addOns');
        if (in_array('discount_type',$fields)) $scan->with('promocode:id,discount_type');
        if (in_array('created_time',$fields)) $scan->with('venue:id,timezone_override');
        $matches = [];
        $scan->chunkById(500, function ($batch) use ($fields, $rules, &$matches) {
            foreach ($batch as $booking) {
                $values = BookingReport::calculatedValues($booking, $fields);
                if (in_array('created_time',$fields)) {
                    $zone = $booking->venue?->timezone_override ?: config('app.timezone');
                    $values['created_time'] = $booking->created_at?->copy()->setTimezone($zone)->format('H:i:s');
                }
                foreach ($rules as ['field'=>$field, 'op'=>$op, 'value'=>$value]) {
                    $actual = $values[$field] ?? null;
                    if ($actual===null) continue 2;
                    if ($field==='created_time') $actual = substr($actual,0,strlen($value));
                    if (in_array($field,BookingReport::NUMBERS,true)) {
                        $comparison = (float)$actual <=> (float)$value;
                    } else {
                        $comparison = strcmp(mb_strtolower((string)$actual), mb_strtolower($value));
                    }
                    $match = match ($op) {
                        'min'=>$comparison>=0, 'max'=>$comparison<=0, 'eq'=>$comparison===0,
                        'contains'=>mb_stripos((string)$actual,$value)!==false,
                    };
                    if (!$match) continue 2;
                }
                $matches[] = $booking->id;
            }
        }, 'bookings.id','id');
        $query->whereIntegerInRaw('bookings.id', $matches);
    }
}
