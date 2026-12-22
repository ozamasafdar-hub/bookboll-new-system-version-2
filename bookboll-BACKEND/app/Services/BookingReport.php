<?php

namespace App\Services;

use App\Models\{Booking, Business, BusinessWalletEntry, BookbollTreasuryAccount, BookbollTreasuryEntry};
use App\Support\{AccessScope, BookingActivity, BookingPaymentSummary, BusinessSupport, Capabilities as C, ComplimentaryPlanExpiry, Money, ReceiptRefundEvidence, PremiumPlan, RoleGrantGuard};
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/** Uses the dashboard query, including location pins and transferred bookings. */
final class BookingReport extends BookingService
{
    public const DEFAULTS = ['reference','date','start','venue','listing','status','payment_status','total','currency'];
    public const NUMBERS = ['price','discount','loyalty','tax','total','paid','refund','players','extras_total'];

    public function authorize(Request $request): string
    {
        $u = $request->user();
        abort_unless($u && !BusinessSupport::session() && $u->hasCapability(C::VIEW_BOOKINGS)
            && $u->hasCapability(C::EXPORT_BOOKINGS), 403);
        $business = null;
        if (!AccessScope::isPlatform($u)) {
            abort_unless(AccessScope::isProviderScoped($u),403);
            $business = AccessScope::businessId($u);
            $owner = $business ? Business::find($business) : null;
            abort_unless(PremiumPlan::businessEntitled($owner) && !ComplimentaryPlanExpiry::expired($owner),
                402,'A Premium plan is required for exports.');
        }
        return implode('.', ['bookings',$u->id,$business ?: 'platform',RoleGrantGuard::primaryTeamRole($u)]);
    }

    public function groups(): array
    {
        $u = auth()->user();
        $groups = [
            'Booking'=>['reference'=>'Booking reference','id'=>'Booking ID','status'=>'Booking status','kind'=>'Booking type','purpose'=>'Record purpose',
                'creator'=>'Booked by','channel'=>'Creation channel','players'=>'Players'],
            'Date and time'=>['date'=>'Booking date','start'=>'Start time','end'=>'End time','zone'=>'Time zone',
                'created_date'=>'Creation date','created_time'=>'Creation time'],
            'Location and extras'=>['business'=>'Business','business_id'=>'Business ID','venue'=>'Venue','venue_id'=>'Venue ID',
                'listing'=>'Listing','listing_id'=>'Listing ID','resources'=>'Resources','extras'=>'Add-ons'],
        ];
        if ($u->hasCapability(C::VIEW_CUSTOMERS) && $u->hasCapability(C::EXPORT_CUSTOMERS)) {
            $groups['Customer'] = ['customer'=>'Customer name','customer_id'=>'Customer ID','email'=>'Email','phone'=>'Phone'];
        }
        if ($u->hasCapability(C::VIEW_PAYMENTS)) {
            $groups['Price and discounts'] = ['price'=>'Subtotal','extras_total'=>'Add-ons total','discount_type'=>'Discount type',
                'discount'=>'Discount amount','promo'=>'Promo code','loyalty'=>'Loyalty discount','tax'=>'Tax','total'=>'Booking total','currency'=>'Currency'];
            $groups['Payment'] = ['payment_status'=>'Payment status','method'=>'Payment method','paid'=>'Total paid','refund'=>'Refund amount'];
            if ($u->hasCapability(C::EXPORT_PAYMENTS)) {
                $groups['Payment'] += ['payments'=>'Payment IDs','payment_refs'=>'Payment references'];
                if (isset($groups['Customer'])) $groups['Payment']['payer'] = 'Payer account IDs';
                // Owners can have legacy venue pivots. Honour the effective scope used by the wallets.
                $wholeWallet = AccessScope::isPlatform($u) ? AccessScope::isGlobal($u) :
                    (!AccessScope::pinnedVenueIds($u) && !AccessScope::pinnedListingIds($u) && !AccessScope::pinnedProgramIds($u));
                if ($wholeWallet && $u->hasCapability(C::VIEW_WALLET)) {
                    $groups['Wallets'] = ['wallet'=>'Provider wallet IDs','entries'=>'Provider wallet entry IDs'];
                    if (AccessScope::isPlatform($u) && AccessScope::isGlobal($u)
                        && in_array(RoleGrantGuard::primaryTeamRole($u),['super_admin','admin','country_admin'],true)) {
                        $groups['Wallets'] += ['treasury'=>'Bookboll balance IDs','treasury_entries'=>'Bookboll balance entry IDs','treasury_refs'=>'Bookboll transaction references'];
                    }
                }
            }
        }
        return $groups;
    }

    public function legacyRows(array $rows): array
    {
        $groups = $this->groups();
        $keys = ['id','booking_id','booking_status','booking_date','start_time','end_time','listing_name','location_name','created_at','report_channel'];
        if (isset($groups['Customer'])) array_push($keys,'customer_name','customer_email','customer_phone','customer_id');
        if (isset($groups['Payment'])) array_push($keys,'currency','total','discount','amount_paid','payment_status','payment_method');
        return array_map(fn($row)=>Arr::only($row,$keys), $rows);
    }

    public function query(array $filters, array $selected = [], array $batch = [])
    {
        $r = Request::create('/', 'GET', $filters);
        $r->validate(['currency.*'=>'string','payment_method.*'=>'string']);
        // Narrow the candidates before evaluating receipt and time calculations.
        $q = $this->dashboardBookingQuery($this->validatedDashboardFilters($r), $batch ?: $selected);
        if ($batch && $selected) $q->whereIntegerInRaw('bookings.id',$selected);
        return $q;
    }

    public function visibility($query): string
    {
        if (AccessScope::isPlatform(auth()->user())) return 'platform';
        $q = clone $query;
        $this->applyDashboardScope($q,false);
        return hash('sha256',$q->reorder('bookings.id')->select('bookings.id')->toBase()->pluck('id')->implode(','));
    }

    /** Shared by the export and its filters. Receipt allocation and currency
     * rules cannot be inferred from a booking's stored payment status. */
    public static function calculatedValues(Booking $b, array $columns): array
    {
        $values = [];
        if (array_intersect($columns, ['paid','payment_status'])) {
            $summary = BookingPaymentSummary::fromBooking($b);
            $values['payment_status'] = $summary['status'] ?? ($b->refunded_at ? 'Refunded' : match($b->payment_status) {
                'fully_paid'=>'Paid','payment_skipped'=>'Skipped',default=>ucfirst(str_replace('_',' ',(string)$b->payment_status))
            });
            $values['paid'] = $summary ? ($summary['currency']===$b->currency ? $summary['paid'] : null) :
                ($b->payments->isEmpty() ? ($b->payment_status==='fully_paid' ? $b->total_price : 0) : null);
        }
        if (in_array('refund', $columns)) {
            $refund = $b->payments->where('method','online')->where('currency',$b->currency)
                ->whereIn('type',['full','remaining','deposit','commission'])
                ->sum(fn($p)=>Money::toMinor(ReceiptRefundEvidence::forPayment($p)['amount'] ?? 0,$b->currency));
            $values['refund'] = $refund ? Money::toMajor($refund,$b->currency) : ($b->refunded_amount ?? 0);
        }
        if (in_array('tax', $columns)) {
            $tax = $b->payment_breakdown['tax']['tax_minor'] ?? null;
            $values['tax'] = $tax===null ? null : Money::toMajor($tax,$b->currency);
        }
        if (in_array('extras_total', $columns)) {
            $values['extras_total'] = $b->payment_breakdown['addon_total'] ?? $b->addOns->sum('pivot.subtotal');
        }
        if (in_array('discount_type', $columns)) {
            $values['discount_type'] = implode(' + ',array_filter([$b->promocode?->discount_type, $b->loyalty_discount>0 ? 'Loyalty' : null,
                $b->discount_amount>0 && !$b->promocode && !$b->loyalty_discount ? 'Other' : null]));
        }
        return $values;
    }

    public function rows($query, array $ids, array $columns): array
    {
        $platform = AccessScope::isPlatform(auth()->user());
        $businessId = $platform ? null : AccessScope::businessId(auth()->user());
        $batch = (clone $query)->whereIntegerInRaw('bookings.id',$ids);
        $readable = null;
        if (!$platform) {
            $financial = clone $batch;
            $this->applyDashboardScope($financial,false);
            $readable = array_flip($financial->reorder()->select('bookings.id')->toBase()->pluck('id')->all());
        }
        $batch->with(['venue:id,name,timezone_override,business_id,operator_type']);
        if (in_array('resources',$columns)) $batch->with('resourcesAllocated');
        if (array_intersect($columns,['extras','extras_total'])) $batch->with('addOns');
        if (in_array('refund',$columns)) $batch->with('payments.paymentRefund');
        $bookings = $batch->selectRaw(BookingActivity::statusSql().' as effective_status')->get()->keyBy('id');
        abort_unless(count($ids) === count($bookings),409,'Bookings changed. Refresh and try again.');
        $names = Business::whereIn('id',$bookings->pluck('financial_context.business_id')->merge($bookings->pluck('venue.business_id'))->filter()->unique())->pluck('name','id');
        $entries = array_intersect($columns,['wallet','entries'])
            ? BusinessWalletEntry::whereIn('booking_id',$ids)
                ->when(!$platform,fn($q)=>$q->whereHas('wallet',fn($w)=>$w->where('business_id',$businessId)))
                ->get(['id','booking_id','wallet_id'])->groupBy('booking_id') : [];
        $account = null;
        $receipts = $treasury = [];
        if ($platform && array_intersect($columns,['treasury','treasury_entries','treasury_refs'])) {
            // Bookboll balance combines projected receipts with actual ledger entries.
            // For credit reuse, the payment belongs to the funding booking, while the
            // booking recorded on the entry identifies where the credit was spent.
            $account = BookbollTreasuryAccount::where('mode','recorded')->value('id');
            $receipts = app(BookbollEarnings::class)->query()->withoutEagerLoads()
                ->whereIn('booking_id',$ids)->get(['id','booking_id'])->groupBy('booking_id');
            $payments = $bookings->flatMap(fn($b)=>$b->payments)->pluck('booking_id','id');
            if ($account) {
                $treasury = BookbollTreasuryEntry::where('account_id',$account)
                    ->where(fn($q)=>$q->whereIn('booking_id',$ids)->orWhereIn('metadata->booking_id',$ids)
                        ->orWhereIn('payment_id',$payments->keys()))
                    ->orderBy('id')->get(['id','booking_id','payment_id','metadata','account_id'])
                    ->groupBy(fn($entry)=>$entry->booking_id ?? $entry->metadata['booking_id'] ?? $payments[$entry->payment_id] ?? null);
            }
        }
        $join = fn($items,$field)=>$items->pluck($field)->filter()->unique()->implode(' | ');
        $items = fn($list)=>$list->map(fn($v)=>$v->name.' × '.($v->pivot->quantity ?? 1))->implode(' | ');
        $result = [];
        foreach ($ids as $id) {
            $b = $bookings[$id];
            $zone = $b->venue?->timezone_override ?: config('app.timezone');
            $created = $b->created_at?->copy()->setTimezone($zone);
            $ctx = $b->creation_context ?? [];
            $row = [
                'reference'=>$b->booking_id ?: '#'.$id,'id'=>$id,'status'=>$b->effective_status,
                'kind'=>match($b->origin) { 'customer_game'=>'Event','class_program'=>'Membership',default=>'Venue' },
                'purpose'=>ucfirst(str_replace('_',' ',$b->activity_purpose)),
                'channel'=>$b->activity_channel,'players'=>$b->players,
                'creator'=>match($ctx['dashboard_origin'] ?? $ctx['actor_kind'] ?? '') {
                    'platform_dashboard'=>'Platform','provider_dashboard'=>'Provider','customer'=>'Customer','system'=>'System',default=>'Unknown'
                },
                'date'=>substr((string)$b->date,0,10),'start'=>substr((string)$b->start_time,0,5),'end'=>substr((string)$b->end_time,0,5),
                'zone'=>$zone,'created_date'=>$created?->format('Y-m-d'),'created_time'=>$created?->format('H:i:s'),
                'venue'=>$b->venue?->name,'venue_id'=>$b->venue_id,'listing'=>$b->listing?->name,'listing_id'=>$b->listing_id,
                'customer'=>$b->user?->name,'email'=>$b->user?->email,'phone'=>$b->user?->phone,'customer_id'=>$b->user_id,
                'resources'=>$b->relationLoaded('resourcesAllocated') ? $items($b->resourcesAllocated) : '',
                'extras'=>$b->relationLoaded('addOns') ? $items($b->addOns) : '',
            ];
            // A new operator can fulfil a booking without seeing a previous operator's finances.
            if ($platform || isset($readable[$id])) {
                $facts = $b->financial_context ?? [];
                $business = $facts['business_id'] ?? (!$facts ? $b->venue?->business_id : null);
                $row += self::calculatedValues($b, $columns) + [
                    'business_id'=>$business,'business'=>$facts['business_name'] ?? $names[$business] ?? (($facts['operator'] ?? $b->venue?->operator_type)==='bookboll' ? 'Bookboll' : ''),
                    'price'=>$b->subtotal,
                    'total'=>$b->total_price,'discount'=>$b->discount_amount,'loyalty'=>$b->loyalty_discount,
                    'promo'=>$b->promocode?->code,'currency'=>$b->currency,
                    'method'=>$join($b->payments,'method') ?: $b->payment_method,
                    'payments'=>$join($b->payments,'id'),'payment_refs'=>$b->payments->map(fn($p)=>sprintf('PAY-%06d',$p->id))->implode(' | '),'payer'=>$join($b->payments,'user_id'),
                    'wallet'=>$join($entries[$id] ?? collect(),'wallet_id'),'entries'=>$join($entries[$id] ?? collect(),'id'),
                    'treasury_refs'=>($receipts[$id] ?? collect())->map(fn($p)=>'payment:'.$p->id)
                        ->concat(($treasury[$id] ?? collect())->map(fn($e)=>'entry:'.$e->id))->implode(' | '),
                    'treasury'=>isset($receipts[$id]) || isset($treasury[$id]) ? $account : null,
                    'treasury_entries'=>$join($treasury[$id] ?? collect(),'id'),
                ];
            }
            $result[] = array_map(fn($field)=>$row[$field] ?? null,$columns);
        }
        return $result;
    }
}
