<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\Venue;
use App\Support\AccessScope;
use App\Support\CustomerPaymentOutcomes;
use App\Support\PaymentReference;
use App\Support\PaymentReportCache;
use App\Support\PaymentReportRules;
use App\Support\PaymentReportFilter;
use App\Support\PaymentReportTotals;
use App\Support\PaymentReportPage;
use App\Support\PaymentReportGroups;
use App\Support\PlatformFeeRevenue;
use App\Support\StripeDocumentLink;
use Illuminate\Http\Request;

/** Recipient-based report over recorded amounts; does not mutate old payments. */
final class PaymentReportService
{
    /** Shared ledger scope for list, connected transactions and document reads. */
    public function authorizedQuery($actor)
    {
        $platform = AccessScope::isPlatform($actor);
        $businessId = $platform ? null : AccessScope::businessId($actor);
        $venueIds = AccessScope::allowedVenueIds($actor);
        $query = Payment::query();
        if ($pins=AccessScope::pinnedListingIds($actor)) $query->where(fn($q)=>$q->whereNull('booking_id')->orWhereHas('booking',fn($b)=>$b->whereIn('listing_id',$pins)));
        if ($pins=AccessScope::pinnedProgramIds($actor)) $query->where(fn($q)=>$q->where(fn($w)=>$w->whereNull('subscription_id')->where(fn($s)=>$s->whereNull('source_type')->orWhere('source_type','!=','membership')))->orWhereHas('subscription',fn($s)=>$s->whereIn('program_id',$pins))->orWhereIn('financial_context->program_id',$pins));
        // Older receipts have no payment snapshot. A transfer freezes their seller
        // in the booking contract, even when the venue now belongs to someone else.
        $contracts = !$platform && $businessId && \Illuminate\Support\Facades\Schema::hasTable('financial_contracts');
        $bookingContract = fn ($q) => $q->selectRaw('1')->from('financial_contracts as fc')
            ->where('fc.subject_type','booking')->whereColumn('fc.subject_id','payments.booking_id');
        $originalSeller = fn ($q) => $bookingContract($q)->where('fc.original_operator','provider')
            ->where('fc.original_business_id',$businessId);
        if ($venueIds !== null) {
            $programIds = AccessScope::scopedProgramIds($actor, $venueIds);
            $historicalOwner = !$platform && $businessId && $actor->hasRole('provider_admin');
            $query->where(function ($q) use ($venueIds, $programIds, $historicalOwner, $businessId, $contracts, $originalSeller) {
                $q->whereHas('booking', fn ($b) => $b->whereIn('venue_id', $venueIds))
                    ->orWhereHas('subscription', fn ($s) => $s->whereIn('program_id', $programIds))
                    ->orWhere(fn($m)=>$m->where('source_type','membership')->whereIn('financial_context->program_id',$programIds))
                    ->orWhere(fn($w)=>$w->where('source_type','wallet_fee')->whereIn('financial_context->venue_id',$venueIds));
                if ($historicalOwner) {
                    $q->orWhere('financial_context->business_id', $businessId);
                    if ($contracts) $q->orWhere(fn ($legacy) => $legacy->whereNull('financial_context')->whereExists($originalSeller));
                }
            });
        }
        if (!$platform && \Illuminate\Support\Facades\Schema::hasColumn('payments', 'financial_context')) {
            $query->where(fn ($q) => $q->where(fn ($legacy) => $legacy->whereNull('financial_context')
                ->when($contracts, fn ($rows) => $rows->where(fn ($scope) => $scope
                    ->whereNotExists($bookingContract)->orWhereExists($originalSeller))))
                ->orWhere('financial_context->business_id', $businessId ?? -1));
        }
        return $query;
    }

    public function dashboard(Request $request, bool $selectionOnly = false, bool $analyticsOnly = false, ?\Closure $project = null)
    {
        if ($request->boolean('reward_export')) app(PaymentExport::class)->authorize($request);
        if ($selectionOnly) abort_unless(\App\Support\PaymentBulkRules::allows($request->user()),403);
        $request->validate([
            'from_date' => 'nullable|date_format:Y-m-d',
            'to_date' => 'nullable|date_format:Y-m-d'.($request->filled('from_date') ? '|after_or_equal:from_date' : ''),
            'amount_min' => 'nullable|numeric|min:0', 'amount_max' => 'nullable|numeric|min:0'.($request->filled('amount_min') ? '|gte:amount_min' : ''),
            'page' => 'nullable|integer|min:1', 'records_per_page' => 'nullable|integer|min:1|max:250',
            'search' => 'nullable|string|max:150', 'booking_id'=>'nullable|integer|min:1',
            'sort' => 'nullable|in:date,amount,status,method', 'sort_dir' => 'nullable|in:asc,desc',
            'scope' => 'nullable|in:all,bookboll,provider,review,fee_split',
            'collection_kind' => ['nullable', 'string', 'max:180', 'regex:/^(online_full|online_deposit|online_balance|arrival_balance|direct|wallet_adjustment|other)(,(online_full|online_deposit|online_balance|arrival_balance|direct|wallet_adjustment|other))*$/D'],
            'refund_for' => ['nullable', 'string', 'max:80', 'regex:/^(customer|provider|bookboll|unrecorded)(,(customer|provider|bookboll|unrecorded))*$/D'],
            'group_by' => 'nullable|in:stripe,allocation',
            'fee_rate' => ['nullable','string','max:240','regex:/^(?:unrecorded|\d{1,3}(?:\.\d+)?)(?:,(?:unrecorded|\d{1,3}(?:\.\d+)?))*$/D'],
            'presentation' => 'nullable|in:payments,receipts,fees',
            'fee_kind' => ['nullable','string','max:200','regex:/^(booking_platform_fee|membership_platform_fee|retained_refund_fee|event_fee|offline_system_fee|online_collection_fee)(,(booking_platform_fee|membership_platform_fee|retained_refund_fee|event_fee|offline_system_fee|online_collection_fee))*$/D'],
        ]);
        $actor = $request->user();
        $platform = AccessScope::isPlatform($actor);
        $providerView = !$platform && $request->input('presentation') === 'payments';
        $receiptView = $platform && $request->input('presentation') === 'receipts';
        $feeView = $request->input('presentation') === 'fees';
        abort_if($feeView && (!$platform || \App\Support\BusinessSupport::session()), 403);
        $businessId = $platform ? null : AccessScope::businessId($actor);
        $query = $this->authorizedQuery($actor);
        $venueIds = AccessScope::allowedVenueIds($actor);
        $hasAllocations = \Illuminate\Support\Facades\Schema::hasTable('payment_allocations');
        $sort = $request->input('sort', 'date');
        $dir = $request->input('sort_dir', 'desc');
        $perPage = $project ? PHP_INT_MAX : (int) $request->input('records_per_page', 25);
        $page = (int) $request->input('page', 1);
        $start = ($page - 1) * $perPage;
        $pageRows = new PaymentReportPage($start, $perPage, $sort, $dir);
        $matched = 0; $totals = new PaymentReportTotals;
        $currencies = []; $venues = []; $listings = []; $programs = []; $businesses = [];

        // Process bounded batches. Keep the requested sorted window and totals;
        // allocations may inherit a receipt date older than their creation date.
        // Siblings are loaded BEFORE any payment filter so a filtered-out receipt
        // cannot make its fee/share rows look like additional receipts.
        // Scope before caching. A permission or ownership change selects a new key.
        $withFeeEvidence = $platform && PlatformFeeRevenue::allowed($actor);
        $scope = hash('sha256', json_encode([$actor->id, $platform, $businessId, $venueIds, $query->toSql(), $query->getBindings(), config('preview.workspace'), $withFeeEvidence]));
        // Cache the derived response as well as normalized rows. Repeated visits
        // and pagination no longer regroup every historical allocation. This is
        // a display projection only: writes invalidate it after commit and all
        // money actions continue to read their original receipts under locks.
        if (!$project && !$selectionOnly && !$request->attributes->get('payment_report_building')) {
            $criteria = $request->query();
            unset($criteria['refresh']);
            ksort($criteria);
            $capabilities = $actor->getAllPermissions()->pluck('name')->sort()->values()->all();
            $readScope = hash('sha256', json_encode([$scope, $capabilities, $actor->custom_permissions,
                AccessScope::pinnedListingIds($actor), AccessScope::pinnedProgramIds($actor), (bool)\App\Support\BusinessSupport::session()]));
            $part = 'response:'.hash('sha256',json_encode([$criteria,$analyticsOnly]));
            $data = PaymentReportCache::remember($readScope,$part,function () use ($request,$analyticsOnly) {
                $build = clone $request;
                $build->attributes = clone $request->attributes;
                $build->attributes->set('payment_report_building',true);
                return $this->dashboard($build,false,$analyticsOnly)->getData(true)['data'];
            },$request->boolean('refresh'));
            return sendSuccess('Payments fetched',$data);
        }
        // Avoid deserializing the entire uncompressed payment history in the file cache.
        $built = null;
        $packed = PaymentReportCache::remember($scope, 'row-chunks-v3', function () use ($query, $hasAllocations, $actor, &$built, $withFeeEvidence) {
            $rows = [];
            $settledFees = $withFeeEvidence ? [] : null;
            $query->toBase()->chunkById(min(1500,\App\Support\PaymentReportBatch::SIZE), function ($batch) use (&$rows, $hasAllocations, &$settledFees) {
                foreach (\App\Support\PaymentReportBatch::rows($batch, $hasAllocations, $settledFees) as $row) $rows[] = $row;
            });
            $built = $this->withProcessorIdentity($actor, $rows);
            unset($rows);
            // Reuse column names for rows of the same shape. Otherwise PHP allocates
            // a separate copy of every column name on every cache hit.
            $shapes = $chunks = $page = [];
            foreach ($built as $record) {
                $columns = array_keys($record);
                $shape = array_search($columns,$shapes,true);
                if ($shape===false) {
                    $shape = count($shapes);
                    $shapes[] = $columns;
                }
                $page[] = [$shape,array_values($record)];
                if (count($page)===500) {
                    $chunks[] = gzcompress(serialize($page),1);
                    $page = [];
                }
            }
            if ($page) $chunks[] = gzcompress(serialize($page),1);
            return [$shapes,$chunks,$settledFees];
        }, $request->boolean('refresh'));
        // A cold request already has the normalized rows. Never deserialize them a second time.
        $rows = $built ?? [];
        if ($built===null) {
            [$shapes,$chunks] = $packed;
            foreach ($chunks as $chunk) {
                foreach (unserialize(gzuncompress($chunk),['allowed_classes'=>false]) as [$shape,$values]) {
                    $rows[] = array_combine($shapes[$shape],$values);
                }
            }
        }
        $settledFees = $analyticsOnly && $feeView ? $packed[2] : null;
        unset($packed,$built,$shapes,$chunks,$chunk,$values);
        gc_collect_cycles();
        $creditReferences = [];
        array_push($rows, ...app(OfflineMembershipReport::class)->rows($actor, $creditReferences, $settledFees));
        $feeRevenue = $settledFees !== null ? new PlatformFeeRevenue : null;
        $rows = array_map([\App\Support\BookbollFeeType::class, 'annotate'], $rows);
        $availableCollections = []; $statuses = []; $methods = []; $sources = []; $origins = []; $feeTypes = []; $feeRates = [];
        $venueBusinesses = []; $listingBusinesses = []; $programBusinesses = [];
        $mayRefund = \App\Support\PaymentRefundAccess::canRefund($actor);
        $mayReview = \App\Support\PaymentRefundAccess::allows($actor);
        $mayOpenBookings = $actor->hasAnyCapability(['view_bookings','manage_bookings','view_calendar']);
        $listingPins = AccessScope::pinnedListingIds($actor);
        $retainedArrivalBookings = $actor->hasRole('provider_admin') ? array_fill_keys(\App\Models\FinancialContract::where('subject_type','booking')
            ->where('original_business_id',AccessScope::businessId($actor))
            ->whereHas('assignments',fn($q)=>$q->where('effective_at','<=',now())->where(fn($w)=>$w->where('terms->arrival_collection','original_business')->orWhere('terms->obligations->arrival_collection','original_business')))
            ->pluck('subject_id')->all(),true) : [];
        $grouped = !$analyticsOnly && !$feeView && $request->input('group_by', $receiptView ? 'stripe' : null) === 'stripe';
        $groups = new PaymentReportGroups($rows, $receiptView);
        $matching = []; $selection = [];
        $rowFilters = $request->query();
        if ($providerView) foreach (['amount_min','amount_max','search','status','method','category','scope','collection_kind','refund_for','fee_kind'] as $field) unset($rowFilters[$field]);
        // Status, method, amount and date belong to the displayed customer payment.
        // A listing or search term can match any authorized allocation in that payment.
        $receiptFilters = array_intersect_key($rowFilters, array_flip(['amount_min','amount_max','status','method','from_date','to_date','source','sales_origin']));
        $allocationFilters = array_diff_key($rowFilters, $receiptFilters);
        $matchesRow = PaymentReportFilter::matcher($rowFilters);
        $matchesAllocation = PaymentReportFilter::matcher($allocationFilters);
        $matchesReceipt = PaymentReportFilter::matcher($receiptFilters);
        $receiptMatches = [];
        $analytics = $analyticsOnly ? new \App\Support\PaymentReportAnalytics($rows, $request->query()) : null;
        $outcomes = $analyticsOnly && ($receiptView || $providerView) ? new CustomerPaymentOutcomes : null;
        foreach ($rows as &$row) {
            if ($feeView && !in_array($row['category'], PaymentReportRules::FEE_CATEGORIES, true)) continue;
            $row = $groups->decorate($row);
            if ($row['method'] === 'account_credit' && $row['source'] === 'subscription') {
                $refs = $creditReferences[\App\Support\PaymentReference::sourceId($row)] ?? [];
                if ($refs) $row['membership_receipts'] = implode(' ', $refs);
            }
            $row['can_request_refund'] = $mayRefund
                && $row['method'] === 'online' && $row['status'] === 'paid'
                && empty($row['refund_status'])
                && (!empty($row['charge_id']) || !empty($row['payment_intent_id']) || !empty($row['source_receipt_ids']));
            $row['can_view_booking'] = $mayOpenBookings
                && ($venueIds === null || in_array((int)$row['venue_id'], $venueIds, true)
                    || ($request->user()?->hasRole('provider_admin') && (int)($row['business_id']??0)===(int)(AccessScope::businessId($request->user())??-1)))
                && (!$listingPins || in_array((int)$row['listing_id'], $listingPins, true));
            $row['can_collect'] = $row['can_collect'] && $row['can_view_booking'] && ($venueIds === null || in_array((int)$row['venue_id'],$venueIds,true) || isset($retainedArrivalBookings[(int)($row['booking_id']??0)]));
            $row['can_review'] = $mayReview && $row['category'] === 'unclassified';
            // Provider choices describe their customer payments and wallet adjustments.
            if ((!$receiptView || empty($row['wallet_charge'])) && (!$providerView || $row['recipient_kind'] === 'provider' || $row['category'] === 'unclassified' || !empty($row['wallet_charge']))) {
                $availableCollections[$row['collection_kind']] = true;
                $businessKey = $row['operator'] === 'bookboll' ? 'bookboll' : ($row['business_id'] ?? null);
                if ($businessKey !== null) {
                    if ($row['venue_id']) $venueBusinesses[$row['venue_id']][(string) $businessKey] = true;
                    if ($row['listing_id']) $listingBusinesses[$row['listing_id']][(string) $businessKey] = true;
                    if ($row['program_id']) $programBusinesses[$row['program_id']][(string) $businessKey] = true;
                }
                if ($row['currency']) $currencies[$row['currency']] = true;
                if ($row['venue_id']) $venues[$row['venue_id']] = ['value' => (string) $row['venue_id'], 'label' => $row['venue_name']];
                if ($row['listing_id']) $listings[$row['listing_id']] = [
                    'value' => (string) $row['listing_id'], 'label' => $row['listing_name'] ?: 'Listing #'.$row['listing_id'],
                    'venue_id' => $row['venue_id'], 'venue_name' => $row['venue_name'],
                ];
                if ($row['program_id']) $programs[$row['program_id']] = [
                    'value' => $row['program_id'], 'label' => $row['membership_name'] ?: 'Membership #'.$row['program_id'],
                    'venue_id' => $row['venue_id'], 'venue_name' => $row['venue_name'],
                ];
                if ($row['business_id'] && $row['operator'] !== 'bookboll') $businesses[$row['business_id']] = ['value' => (string) $row['business_id'], 'label' => $row['business_name'] ?: $row['recipient_label']];
            }
            if ($receiptView) {
                if (!empty($row['wallet_charge']) && !$request->filled('fee_kind')) {
                    // The headline includes standalone system fees; they have their own register.
                    if (!$selectionOnly && $matchesRow($row)) {
                        $totals->add($row);
                        $analytics?->add($row);
                    }
                    continue;
                }
                $matches = $matchesAllocation($row);
                if ($matches) $receiptMatches[$groups->key($row) ?? 'row:'.$row['id']] = true;
                $row['bulk_match'] = $matches && empty($row['member_receipt_id']);
                $matching[] = $row;
                continue;
            }
            if ($feeView) {
                $row['fee_method'] = empty($row['fee_posting']) ? $row['method'] : 'wallet_system_fee';
                $row['fee_status'] = \App\Support\BookbollFeeType::feeStatus($row);
                if (!empty($row['retained_platform_fee'])) $row['status'] = $row['fee_status'];
                $feeRate = isset($row['fee_rate']) ? (string)(float)$row['fee_rate'] : 'unrecorded';
                $statuses[$row['fee_status']] = $methods[$row['fee_method']] = true;
                $sources[$row['source']] = $origins[$row['sales_origin']] = true;
                $feeTypes[$row['allocation_type']] = $feeRates[$feeRate] = true;
                $feeFields = ['method'=>$row['fee_method'], 'status'=>$row['fee_status'], 'fee_rate'=>$feeRate];
                if (!$matchesRow($feeFields + $row)) continue;
            } elseif (!$matchesRow($row)) continue;
            if ($providerView) { $matching[] = $row; continue; }
            if ($selectionOnly) {
                if (!empty($row['member_receipt_id'])) continue;
                $selection[] = ['id'=>(string)$row['id'], 'booking_id'=>$row['booking_id'], 'subscription_id'=>$row['subscription_id'] ?? null];
                continue;
            }
            $totals->add($row);
            $feeRevenue?->add($row, $settledFees[$row['id']] ?? null);
            if ($analytics) $analytics->add($row);
            elseif ($grouped) $matching[] = $row;
            else $pageRows->add($project ? $project($row) : $row);
            $matched++;
        }
        unset($row);
        $entryCount = $matched;
        if ($receiptView) {
            unset($rows);
            foreach ($groups->statementEntries($matching, true) as $entry) {
                $statuses[$entry['status']] = $methods[$entry['method']] = true;
                $sources[$entry['source']] = $origins[$entry['sales_origin']] = true;
                $anchor = $entry['anchor'] ?? $entry;
                if (!isset($receiptMatches[$groups->key($anchor) ?? 'row:'.$anchor['id']])
                    || !$matchesReceipt($entry)) continue;
                $parts = $entry['allocations'] ?? (isset($entry['bookings'])
                    ? array_merge(...array_column($entry['bookings'], 'allocations')) : [$entry]);
                $outcomes?->add($parts);
                foreach ($parts as $part) {
                    if ($selectionOnly) {
                        if ($part['bulk_match']) $selection[] = ['id'=>(string)$part['id'], 'booking_id'=>$part['booking_id'], 'subscription_id'=>$part['subscription_id'] ?? null];
                        continue;
                    }
                    $totals->add($part);
                    if ($analytics) $analytics->add($part);
                    elseif (!$grouped) $pageRows->add($project ? $project($part) : $part);
                    $matched++;
                }
                if ($grouped && !$selectionOnly) $pageRows->add($project ? $project($entry) : $entry);
                $entryCount += $grouped ? 1 : count($parts);
            }
        } elseif ($providerView && !$selectionOnly) {
            $entries = \App\Support\ProviderPaymentView::entries($matching, $rows);
            $entryCount = 0;
            foreach ($entries as $entry) {
                $filters = array_intersect_key($request->query(), array_flip(['amount_min','amount_max','status','method','collection_kind']));
                if ($request->input('scope') === 'review' && !$entry['needs_review']) continue;
                if (!\App\Support\PaymentReportFilter::matches($entry, $filters)) continue;
                if ($request->filled('refund_for') && !collect($entry['allocations'])->contains(fn ($r) =>
                    \App\Support\PaymentReportFilter::matches($r, ['refund_for'=>$request->input('refund_for')]))) continue;
                if ($request->filled('search') && !collect($entry['allocations'])->contains(fn ($r) =>
                    \App\Support\PaymentReportFilter::matches($r, ['search'=>$request->input('search')]))) continue;
                if ($request->filled('fee_kind') && !collect($entry['allocations'])->contains(fn ($r) =>
                    PaymentReportFilter::matches($r, ['fee_kind'=>$request->input('fee_kind')]))) continue;
                $outcomes?->add($entry['allocations']);
                foreach ($entry['allocations'] as $allocation) {
                    $totals->add($allocation);
                    if ($analytics) $analytics->add($allocation);
                    $matched++;
                }
                if (!$analyticsOnly) $pageRows->add($project ? $project($entry) : $entry);
                $entryCount++;
            }
        } elseif ($grouped) {
            $entryCount = 0;
            unset($rows, $receiptMatches);
            foreach ($groups->statementEntries($matching, $platform) as $entry) {
                $pageRows->add($project ? $project($entry) : $entry);
                $entryCount++;
            }
        }
        if ($selectionOnly) return sendSuccess('All filtered allocations selected', ['rows'=>$selection, 'allocation_count'=>count($selection)]);
        unset($rows, $matching, $entries, $groups);
        $visible = $pageRows->rows();
        if ($project) return $visible;
        $documentRows = [];
        foreach ($visible as $entry) {
            if (isset($entry['allocations']) && isset($entry['bookings'])) array_push($documentRows, ...$entry['allocations']);
            if (isset($entry['anchor'])) $documentRows[] = $entry['anchor'];
            if (!isset($entry['bookings'])) $documentRows[] = $entry;
            else foreach ($entry['bookings'] as $booking) foreach ($booking['allocations'] as $child) $documentRows[] = $child;
        }
        if ($request->boolean('reward_export')) {
            abort_unless($actor->hasCapability('export_payments'),403);
            $ids = collect($documentRows)->flatMap(fn($r)=>$r['source_receipt_ids'] ?? [$r['source_payment_id'] ?? $r['id']])
                ->filter(fn($id)=>is_numeric($id))->unique();
            $sales = [];
            foreach ($this->authorizedQuery($actor)->whereKey($ids->all())->get() as $payment) {
                if ($sale = RewardSettlement::forPayment($payment)) {
                    $sales[$payment->id] = $sale + ['reference'=>$payment->booking_id ? 'Booking '.$payment->booking_id : 'Membership '.($payment->financial_context['membership_reference'] ?? $payment->id)];
                }
            }
            foreach ($documentRows as &$r) {
                $r['sale_contributions'] = array_values(array_intersect_key($sales,array_flip($r['source_receipt_ids'] ?? [$r['source_payment_id'] ?? $r['id']])));
            }
            unset($r);
        }
        $documented = collect($this->withDocuments($actor, $documentRows))->keyBy('id');
        foreach ($visible as &$entry) {
            if (!isset($entry['bookings'])) {
                $entry = $documented[$entry['id']];
                continue;
            }
            if (isset($entry['allocations'])) $entry['allocations'] = array_map(fn ($r) => $documented[$r['id']], $entry['allocations']);
            $entry['anchor'] = $documented[$entry['anchor']['id']];
            foreach ($entry['bookings'] as &$booking) {
                $booking['allocations'] = array_map(fn ($r) => $documented[$r['id']], $booking['allocations']);
            }
            unset($booking);
        }
        unset($entry);
        if ($receiptView) $visible = array_map(\App\Support\BookbollPaymentView::decorate(...), $visible);
        foreach ($venues as $id => &$option) $option['business_ids'] = array_map('strval', array_keys($venueBusinesses[$id] ?? []));
        unset($option);
        foreach ($listings as $id => &$option) $option['business_ids'] = array_map('strval', array_keys($listingBusinesses[$id] ?? []));
        unset($option);
        foreach ($programs as $id => &$option) $option['business_ids'] = array_map('strval', array_keys($programBusinesses[$id] ?? []));
        unset($option);
        ksort($currencies);
        uasort($venues, fn ($a, $b) => strcasecmp($a['label'], $b['label']));
        uasort($listings, fn ($a, $b) => strcasecmp($a['label'], $b['label']));
        uasort($programs, fn ($a, $b) => strcasecmp($a['label'], $b['label']));
        uasort($businesses, fn ($a, $b) => strcasecmp($a['label'], $b['label']));
        $businessOptions = array_values($businesses);
        if ($platform) array_unshift($businessOptions, ['value' => 'bookboll', 'label' => 'Bookboll · own venues']);
        return sendSuccess('Payment allocations fetched', [
            'report_version' => 2, 'perspective' => $platform ? 'platform' : 'provider',
            'presentation' => $receiptView ? 'receipts' : ($feeView ? 'fees' : ($providerView ? 'payments' : 'allocations')),
            'can_bulk_edit' => \App\Support\PaymentBulkRules::allows($actor),
            'group_by' => $grouped ? 'stripe' : 'allocation',
            'payments' => ['data' => $visible, 'total' => $entryCount, 'allocation_total'=>$matched, 'current_page' => $page, 'per_page' => $perPage],
            'summary' => $totals->result(), 'review_count' => $totals->reviewCount,
            ...($analytics ? ['analytics'=>$analytics->result()] : []),
            ...($feeRevenue ? ['platform_fees_aud'=>$feeRevenue->result()] : []),
            ...($outcomes ? ['customer_payment_outcomes'=>$outcomes->result()] : []),
            'fee_split_count' => $totals->feeSplitCount, 'fee_split_statuses' => $totals->feeSplitStatuses,
            'filter_options' => [
                'fee_kinds'=>array_keys(\App\Support\BookbollFeeType::LABELS),
                ...($receiptView || $feeView ? ['statuses'=>array_keys($statuses),'methods'=>array_keys($methods),
                    'sources'=>array_keys($sources),'sales_origins'=>array_keys($origins)] : []),
                ...($feeView ? ['fee_types'=>array_keys($feeTypes),'fee_rates'=>array_map('strval',array_keys($feeRates))] : []),
                'collection_kinds' => array_keys($availableCollections), 'currencies' => array_keys($currencies), 'venues' => array_values($venues), 'listings' => array_values($listings), 'programs' => array_values($programs), 'businesses' => $businessOptions],
        ]);
    }

    /** Use the timestamp and processor references of the receipt identified on the statement. */
    public function withProcessorIdentity($actor, array $rows): array
    {
        $ids = collect($rows)->filter(fn ($row) => !empty($row['source_receipt_ids']))
            ->map(fn ($row) => PaymentReference::sourceId($row))->filter()->unique();
        if ($ids->isEmpty()) return $rows;
        $sources = $this->authorizedQuery($actor)->whereIn('id', $ids)->toBase()
            ->get(['id','charge_id','payment_intent_id','payment_refund_id','created_at'])->keyBy('id');
        $refundIds = $sources->pluck('payment_refund_id')->filter()->unique();
        $refunds = $refundIds->isEmpty() ? collect() : \App\Models\PaymentRefund::query()->whereIn('id', $refundIds)
            ->get(['id','status','requested_for','policy_version','credit_context'])->keyBy('id');
        $timestamps = [];
        foreach ($rows as &$row) {
            $links = $row['source_receipt_ids'] ?? [];
            if (!$links) continue;
            $source = $sources->get(PaymentReference::sourceId($row));
            $row['created_at'] = $source ? ($timestamps[$source->id] ??= \App\Support\PaymentReportBatch::timestamp($source->created_at)) : null;
            // A shared reference identifies the displayed receipt, but cannot identify one charge for all receipts.
            if (!$source || count($links) !== 1 || ($row['method'] ?? '') !== 'online') continue;
            $row['charge_id'] ??= $source->charge_id;
            $refund = $refunds->get($source->payment_refund_id);
            if ($refund && empty($row['refund_status'])) {
                $row['refund_status'] = $refund->status;
                $row['refund_for'] = $refund->requested_for ?: 'unrecorded';
                $row['retained_platform_fee'] = $refund->retainsBookbollFee() && (int)$refund->policy_version >= 4 && $refund->status === 'succeeded';
            }
            $row['payment_intent_id'] ??= $source->payment_intent_id;
        }
        return $rows;
    }

    /** Resolve documents from explicit receipt links, only for this authorized page. */
    public function withDocuments($actor, array $rows): array
    {
        $ids = collect($rows)->flatMap(fn ($r) => count($r['source_receipt_ids'] ?? []) === 1 ? $r['source_receipt_ids'] : [])->unique();
        if ($ids->isEmpty()) return $rows;
        $sources = $this->authorizedQuery($actor)->whereIn('id', $ids)->with('paymentRefund')->get()->keyBy('id');
        foreach ($rows as &$row) {
            $links = $row['source_receipt_ids'] ?? [];
            $source = count($links) === 1 ? $sources->get((int)$links[0]) : null;
            if (!$source) continue;
            $row['stripe_receipt_url'] ??= StripeDocumentLink::sanitize($source->stripe_receipt_url);
            $row['stripe_invoice_url'] ??= StripeDocumentLink::sanitize($source->stripe_invoice_url);
            $row['stripe_refund_receipt_url'] ??= StripeDocumentLink::sanitize($source->paymentRefund?->receipt_url);
            $row['refund_status'] ??= $source->paymentRefund?->status;
            if ($row['refund_status']) $row['can_request_refund'] = false;
        }
        return $rows;
    }

    public function raw(Payment $p): array
    {
        return array_merge($p->getAttributes(), ['financial_context' => $p->financial_context ?? [], 'processor_adjustment'=>$p->processor_adjustment, 'dispute_costs'=>$p->dispute_costs, 'processing_cost'=>$p->processing_cost, 'currency' => $p->currency ?: '',
            'owned_allocations'=>$p->relationLoaded('ownedAllocations') ? $p->ownedAllocations->toArray() : []]);
    }

    public function describe(array $row, Payment $payment, bool $details = false): array
    {
        $b = $payment->booking;
        $sub = $payment->subscription;
        $venue = $b?->venue ?? $sub?->program?->venue;
        $context = array_merge($b?->financial_context ?? [], $payment->financial_context ?? []);
        $source = match (true) {
            in_array($payment->source_type, ['membership', 'subscription'], true), (bool) $payment->subscription_id => 'subscription',
            $b?->origin === 'customer_game', in_array($payment->source_type,['hosted_game','event_join'],true) => 'event',
            (bool) $payment->booking_id, !empty($context['wallet_booking_id']), $payment->source_type === 'booking' => 'venue',
            default => 'unknown',
        };
        $programId = $source === 'subscription' ? ($context['program_id'] ?? $sub?->program_id) : null;
        $customer = $b?->user ?? $payment->user;
        // Cache/public rows contain report fields only. Keeping every source
        // attribute, financial audit snapshot and both nested allocations on
        // every expanded row can exhaust memory when serializing full history.
        // The classifier and refund preflight still use complete source facts.
        $retainedPortion = !empty($row['retained_portion']);
        $reversalRow = !empty($row['processor_reversal']);
        $row = array_intersect_key($row, array_flip([
            'processing_cost','missing_gateway_cost','wallet_exchange',
            'id','payment_id','source_payment_id','amount','currency','method','status','type',
            'charge_id','payment_intent_id','operator','channel','business_id','category',
            'recipient_kind','recipient_label','fee_rate','fee_type','fee_source','row_kind','source_receipt_ids',
            'review_reason','review_decision_id','bulk_correction_id','snapshot_recorded','payment_date','allocation_id','receipt_amount','allocation_basis',
        ]));
        // A sale may also have a separate commission allocation.
        if (isset($context['tax']) && $row['recipient_kind'] === 'provider' && $row['row_kind'] === 'allocation'
            && ($tax = \App\Support\SaleTax::payment($payment, $context, $reversalRow))) $row['tax'] = $tax;
        if ($details) $row['notes'] = $payment->notes;
        $row['method'] = \App\Support\PaymentReportFilter::method($row['method'] ?? '');
        $row['collection_kind'] = \App\Support\PaymentReportFilter::collectionKind($row + [
            'collection_fee' => !empty($context['collection_fee']),
            'wallet_charge' => !empty($context['wallet_charge']), 'financial_context' => $context,
        ]);
        return \App\Support\BookbollFeeType::annotate(array_merge($row, [
            'created_at' => $payment->created_at?->toIso8601String(),
            'collection_fee' => !empty($context['collection_fee']),
            'wallet_charge' => !empty($context['wallet_charge']),
            'fee_posting' => !empty($context['wallet_charge']) && $row['type'] === 'offline_fee'
                ? (!empty($context['conversion_pending']) ? 'awaiting_conversion' : 'posted') : null,
            'booking_id' => $payment->booking_id ? (string) $payment->booking_id : (isset($context['wallet_booking_id']) ? (string)$context['wallet_booking_id'] : null),
            'subscription_id' => $payment->subscription_id ? (string) $payment->subscription_id : null,
            'checkout_reference' => $b?->checkout_reference,
            'customer_id' => $payment->source_type === 'membership' ? ($context['customer_id'] ?? null) : $customer?->id,
            'booking_ref' => $b?->booking_id ?: ($context['booking_ref'] ?? ($payment->booking_id ? '#'.$payment->booking_id : '')),
            'created_by_name' => $b?->creation_context['actor_name'] ?? null,
            'created_by_kind' => $b?->creation_context['actor_kind'] ?? 'unknown',
            'creation_basis' => $b?->creation_context['basis'] ?? null,
            'customer_name' => $context['member_name'] ?? ($sub?->customer_name ?: ($customer?->name ?: '—')),
            'customer_email' => $payment->source_type === 'membership' ? ($context['member_email'] ?? '') : ($sub?->customer_email ?: ($customer?->email ?: '')),
            'venue_id' => $venue ? (string) $venue->id : (isset($context['venue_id']) ? (string)$context['venue_id'] : null),
            'listing_id' => $b?->listing_id ? (string) $b->listing_id : (isset($context['listing_id']) ? (string)$context['listing_id'] : null),
            'venue_name' => $venue?->name ?: ($context['venue_name'] ?? '—'), 'listing_name' => $b?->listing?->name ?: ($sub?->program?->name ?: ($context['listing_name'] ?? '')),
            'business_name' => $context['business_name'] ?? null,
            'country_id' => $context['country_id'] ?? $b?->venue?->country_id,
            'city_id' => $context['city_id'] ?? $b?->venue?->city_id,
            'sales_origin' => in_array($row['channel'], ['admin','dashboard'], true)
                ? ($context['dashboard_origin'] ?? $b?->creation_context['dashboard_origin'] ?? 'dashboard_unspecified') : $row['channel'],
            'allocation_type' => match ($row['category']) {
                'provider_online' => $source === 'subscription' ? 'membership_online_share' : ($source === 'event' ? 'event_online_share' : 'booking_online_share'),
                'provider_booking_fee' => !empty($context['wallet_charge']) ? $row['type'] : ($row['type'] === 'deposit' ? 'deposit_fee' : 'online_booking_fee'),
                default => $row['category'],
            },
            'source' => $source,
            'program_id' => $programId ? (string) $programId : null,
            'member_id' => $payment->source_type === 'membership' ? ($context['member_id'] ?? null) : null,
            'membership_name' => $source === 'subscription' ? ($context['membership_title'] ?? $sub?->program?->name ?? $context['listing_name'] ?? null) : null,
            'stripe_receipt_url' => StripeDocumentLink::sanitize($payment->stripe_receipt_url),
            'stripe_invoice_url' => StripeDocumentLink::sanitize($payment->stripe_invoice_url),
            'refund_status' => $retainedPortion ? 'succeeded' : $payment->paymentRefund?->status,
            'retained_platform_fee' => $retainedPortion || $payment->paymentRefund?->retainsBookbollFee() && (int)$payment->paymentRefund?->policy_version >= 4 && $payment->paymentRefund?->status === 'succeeded',
            'refund_for' => $payment->paymentRefund?->requested_for ?: ($payment->paymentRefund || $row['status'] === 'refunded' ? 'unrecorded' : null),
            'stripe_refund_receipt_url' => StripeDocumentLink::sanitize($payment->paymentRefund?->receipt_url),
            'can_collect' => (!config('preview.enabled') || config('preview.workspace')) && $row['status'] === 'pending' && $row['category'] !== 'unclassified'
                && $payment->booking_id && $b?->status !== 'cancelled' && $payment->method !== 'online',
        ]));
    }

}
