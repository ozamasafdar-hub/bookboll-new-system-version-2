<?php

namespace App\Services;

use App\Models\Business;
use App\Models\ClassProgram;
use App\Models\CustomType;
use App\Models\Listing;
use App\Support\AdminAlerts;
use App\Models\User;
use App\Models\Venue;
use App\Support\ApprovalReview;
use App\Support\AccessScope;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

/**
 * Admin Approvals queue — listings + class_programs (content tab).
 */
class ApprovalsDashboardService
{
    public function bootstrap($request)
    {
        abort_unless(AccessScope::isPlatform($request->user()), 403, 'Platform review access required.');
        $listings = $this->pendingListings();
        $programs = $this->pendingPrograms();

        $items = [];
        foreach ($listings as $row) {
            $items[] = array_merge($row, ['_type' => 'listing']);
        }
        foreach ($programs as $row) {
            $items[] = array_merge($row, ['_type' => 'program']);
        }

        $venues = Venue::query()->where('approval_status', 'pending');
        if (($allowed = AccessScope::allowedVenueIds($request->user())) !== null) $venues->whereIn('id', $allowed);
        foreach ($venues->get() as $venue) $items[] = $this->mapSimple($venue, 'venue');
        if (AccessScope::isGlobal($request->user())) foreach (Business::where('status', Business::STATUS_PENDING)->get() as $business) {
            // A returned unchanged application belongs in History/Needs attention,
            // not back in the approval queue until its contents change.
            if (!DB::table('approval_decisions')->where(['entity_type'=>'business','entity_id'=>$business->id,'review_version'=>ApprovalReview::version($business)])->exists()) $items[] = $this->mapSimple($business, 'business');
        }
        if (AccessScope::isGlobal($request->user())) {
            foreach (DB::table('payment_refund_reviews as r')->leftJoin('businesses as b','b.id','=','r.business_id')
                ->join('payments as p','p.id','=','r.payment_id')->where('r.status','pending')->whereNull('p.payment_refund_id')
                ->select('r.*','b.name as business_name')->get() as $review) {
                $items[]=['id'=>(string)$review->id,'_type'=>'refund','name'=>'Refund review · PAY-'.str_pad($review->payment_id,6,'0',STR_PAD_LEFT),
                    'business_name'=>$review->business_name ?: 'Bookboll','created_at'=>$review->created_at,'status'=>'pending',
                    'review_url'=>'/payments?payment='.$review->payment_id,'readiness'=>[$review->reason]];
            }
        }
        if (PayoutNotifications::approver($request->user())) {
            foreach (\App\Models\BusinessWalletPayout::with(['wallet.business','wiseTransfer'])->where('status','pending')->get() as $payout) {
                $transfer = $payout->wiseTransfer;
                $items[] = ['id'=>(string)$payout->id, '_type'=>'payout', 'name'=>'Payout · '.$payout->period_label,
                    'business_name'=>$payout->wallet?->business?->name, 'created_at'=>$payout->created_at?->toIso8601String(),
                    'amount_minor'=>$payout->amount_minor, 'currency'=>$payout->currency,
                    'status'=>$transfer?->submitted_at ? 'processing' : 'pending',
                    'review_url'=>'/payment-setup?payouts=1&business='.$payout->wallet?->business_id.'&wallet='.$payout->wallet_id,
                    'readiness'=>in_array($transfer?->status,['needs_review','return_pending','cancellation_pending'],true) ? ['Transfer requires attention.'] : []];
            }
        }
        $history = DB::table('approval_decisions')->latest('id');
        if ($allowed !== null) $history->whereIn('venue_id', $allowed);
        return sendSuccess('Approvals dashboard fetched', [
            'listings'  => $listings,
            'programs'  => $programs,
            'items'     => $items,
            'history' => $history->limit(100)->get()->map(function ($row) {
                $row->reviewed = json_decode($row->reviewed, true);
                $row->reviewer_name = User::find($row->actor_id)?->name;
                return $row;
            }),
            'providers' => $this->buildProviders($listings, $programs),
        ]);
    }

    public function approve($request, string $type, string $id)
    {
        return $this->decide($request, $type, $id, 'approved');
    }

    public function requestChanges($request, string $type, string $id)
    {
        return $this->decide($request, $type, $id, 'changes_requested');
    }

    public function bulkApprove($request)
    {
        $data = $request->validate([
            'items'        => 'required|array|min:1',
            'items.*.type' => 'required|in:listing,program',
            'items.*.id'   => 'required|string',
            'items.*.review_version' => 'required|string|size:64',
        ]);

        $ok = 0;
        $errors = [];
        foreach ($data['items'] as $item) {
            try {
                if ($item['type'] === 'listing') {
                    $model = Listing::findOrFail($item['id']);
                } else {
                    $model = ClassProgram::findOrFail($item['id']);
                }
                abort_unless($this->isContentUpdate($model->approval_status, $model->pending_content), 422, 'Only selected updates to approved content can be bulk approved.');
                $review = clone $request;
                $review->merge(['review_version' => $item['review_version']]);
                $response = $this->decide($review, $item['type'], $item['id'], 'approved');
                abort_if($response->getStatusCode() >= 400, $response->getStatusCode(), $response->getData()->message ?? 'Review failed.');
                $ok++;
            } catch (\Throwable $e) {
                $errors[] = "{$item['type']}:{$item['id']} — " . $e->getMessage();
            }
        }

        return sendSuccess("Bulk-approved {$ok} item(s)", [
            'count'  => $ok,
            'errors' => $errors,
        ]);
    }

    private function decide($request, string $type, string $id, string $decision)
    {
        $data = $request->validate(['review_version'=>'required|string|size:64', 'admin_note'=> $decision === 'changes_requested' ? 'required|string|max:2000' : 'nullable|string|max:2000']);
        return DB::transaction(function () use ($request, $type, $id, $decision, $data) {
            $model = ApprovalReview::model($type);
            $item = $model::whereKey($id)->lockForUpdate()->firstOrFail();
            ApprovalReview::authorize($request->user(), $item);
            abort_unless(hash_equals(ApprovalReview::version($item), $data['review_version']), 409, 'This submission changed after you opened it. Refresh and review the latest version.');
            abort_if(DB::table('approval_decisions')->where(['entity_type'=>$type,'entity_id'=>$id,'review_version'=>$data['review_version']])->exists(), 409, 'This version has already been reviewed.');
            $pending = $item instanceof Business ? $item->status === Business::STATUS_PENDING : ($item->approval_status === 'pending' || !empty($item->pending_content));
            abort_unless($pending, 409, 'This record is not awaiting review.');
            if ($decision === 'approved') abort_if(($issues = ApprovalReview::readiness($item)) !== [], 422, implode(' ', $issues));
            $reviewed = $type === 'listing' ? $this->mapListing($item) : ($type === 'program' ? $this->mapProgram($item) : $this->mapSimple($item, $type));
            if (in_array($type, ['listing','program'], true)) {
                $response = $decision === 'approved' ? ($type === 'listing' ? $this->approveListing($id) : $this->approveProgram($id))
                    : ($type === 'listing' ? $this->requestListingChanges($id, trim($data['admin_note'])) : $this->requestProgramChanges($id, trim($data['admin_note'])));
                abort_if($response->getStatusCode() >= 400, $response->getStatusCode(), $response->getData()->message ?? 'Decision failed.');
            } else {
                if ($decision === 'approved') $item->forceFill($type === 'business' ? ['status'=>Business::STATUS_ACTIVE] : ['approval_status'=>'approved','eligibility_status'=>'eligible'])->save();
                else if ($type === 'venue') $item->forceFill(['approval_status'=>'changes_requested','admin_note'=>trim($data['admin_note'])])->save();
                $response = sendSuccess($decision === 'approved' ? 'Approved' : 'Changes requested');
            }
            $venue = ApprovalReview::venue($item);
            $decisionId=DB::table('approval_decisions')->insertGetId(['entity_type'=>$type,'entity_id'=>$id,'review_version'=>$data['review_version'],'decision'=>$decision,'actor_id'=>$request->user()->id,'venue_id'=>$venue?->id,'business_id'=>$item instanceof Business ? $item->id : $venue?->business_id,'reason'=>$data['admin_note'] ?? null,'reviewed'=>json_encode($reviewed),'created_at'=>now()]);
            RequestNotices::decision($decisionId);
            return $response;
        });
    }

    private function mapSimple($item, string $type): array
    {
        $details = $item->only(['phone','address','username','business_types','photo_url','photos','previous_snapshot']);
        if ($item instanceof Business) {
            // Explicit review fields only: never expose bank, SMTP or WhatsApp credentials.
            $owner = $item->ownerMembership?->user ?? $item->owner;
            $creator = $item->created_by ? User::find($item->created_by) : null;
            $venues = Venue::where('business_id', $item->id)->with(['city','country'])->orderBy('name')->get();
            $details = array_merge($details, $item->only(['brand_name','brand_tagline','brand_logo_url','brand_enabled',
                'brand_subdomain','brand_custom_domain','brand_domain_status','brand_languages','plan',
                'brand_show_venues','brand_show_events','brand_show_programs']), [
                'country_name'=>$item->country?->name,
                'owner'=> $owner?->only(['id','name','email','phone']),
                'created_by_account'=> $creator?->only(['id','name','email']),
                'team_count'=>$item->activeMemberships()->count(),
                'venues'=>$venues->map(fn ($venue)=>[
                    'id'=>(string)$venue->id, 'name'=>$venue->name, 'address'=>$venue->address,
                    'location'=>$venue->location_label, 'approval_status'=>$venue->approval_status,
                    'listing_count'=>Listing::where('venue_id',$venue->id)->count(),
                    'membership_count'=>ClassProgram::where('venue_id',$venue->id)->count(),
                ])->values()->all(),
            ]);
        } else {
            $details = array_merge($details, [
                'country_name'=>$item->country?->name, 'city_name'=>$item->city?->name,
                'maps_url'=>$item->maps_url, 'timezone'=>$item->timezone_override,
                'currency'=>$item->currency_override,
                'submitted_at'=>$item->submitted_at?->toIso8601String(),
                'submitted_by_name'=>$item->submitted_by_name,
            ]);
        }
        return array_merge($details, ['id'=>(string)$item->id, '_type'=>$type, 'name'=>$item->name,
            'business_name'=>$type === 'business' ? $item->name : ($item->business_id ? Business::find($item->business_id)?->name : 'Bookboll'),
            'description'=>$item->description, 'created_at'=>$item->created_at?->toIso8601String(),
            'updated_at'=>$item->updated_at?->toIso8601String(), 'review_version'=>ApprovalReview::version($item),
            'readiness'=>ApprovalReview::readiness($item), 'prerequisites'=>ApprovalReview::prerequisites($item), 'approval_status'=>'pending']);
    }

    // ── Listing ──────────────────────────────────────────────────────────────

    protected function approveListing(string $id, bool $wrap = true)
    {
        $li = Listing::query()->with(['venue', 'sportsCategory'])->find($id);
        if (! $li) {
            return sendError('Listing not found', [], 404);
        }

        // Decided BEFORE the update, which clears pending_content and moves the new
        // title onto the row — after it, the two cases are indistinguishable.
        $contentOnly = $this->isContentUpdate($li->approval_status, $li->pending_content);
        $name        = $contentOnly ? ($li->pending_content['name'] ?? $li->name) : $li->name;

        try {
            $this->applyListingApprove($li);
        } catch (\Throwable $e) {
            Log::error('approve listing failed: ' . $e->getMessage(), ['exception' => $e]);

            return sendError('Could not approve listing.');
        }

        AdminAlerts::toVenueOwner($li->venue_id, 'approval', 'ok',
            $contentOnly ? 'Content approved — “'.$name.'”' : '“'.$name.'” was approved 🎉',
            $contentOnly
                ? 'Your updated title, description and photos are now live'
                : 'It is now live on the Bookboll marketplace',
            '/listings');

        $mapped = $this->mapListing($li->fresh(['venue', 'sportsCategory']));

        return sendSuccess('Listing approved', ['item' => array_merge($mapped, ['_type' => 'listing'])]);
    }

    protected function applyListingApprove(Listing $li): void
    {
        if ($this->isContentUpdate($li->approval_status, $li->pending_content)) {
            $pc = is_array($li->pending_content) ? $li->pending_content : [];
            $li->update([
                'name'            => $pc['name'] ?? $li->name,
                'description'     => $pc['description'] ?? $li->description,
                'photo_url'       => $pc['photo_url'] ?? $li->photo_url,
                'photos'          => isset($pc['photos']) && is_array($pc['photos']) ? $pc['photos'] : ($li->photos ?: []),
                'pending_content' => null,
            ]);

            return;
        }

        $li->update([
            'approval_status'    => Listing::APPROVAL_APPROVED,
            'eligibility_status' => Listing::ELIGIBILITY_ELIGIBLE,
            'admin_note'         => '',
            'previous_snapshot'  => null,
        ]);
        CustomType::approveForListing(CustomType::DOMAIN_VENUE, $li->sport_category ?: ($li->sportsCategory?->name ?? ''), $li->category);
    }

    protected function requestListingChanges(string $id, string $note)
    {
        $li = Listing::query()->find($id);
        if (! $li) {
            return sendError('Listing not found', [], 404);
        }

        // The provider is told about the CURRENT listing by name in both cases — a
        // rejected content edit never becomes the listing's name.
        $contentOnly = $this->isContentUpdate($li->approval_status, $li->pending_content);
        $name        = $li->name;

        if ($contentOnly) {
            $li->update(['pending_content' => null]);
        } else {
            if ($note === '') {
                return sendError('Please enter a note for the provider.', [], 422);
            }
            $li->update([
                'admin_note'         => $note,
                'approval_status'    => 'changes_requested',
                'previous_snapshot'  => null,
            ]);
        }

        AdminAlerts::toVenueOwner($li->venue_id, 'approval', 'warn',
            $contentOnly ? 'Content changes not approved — “'.$name.'”' : 'Changes requested — “'.$name.'”',
            $contentOnly
                ? trim($note).' · Your listing stays live on its current content.'
                : ($note ?: 'Update the listing and resubmit it for review'),
            '/listings');

        return sendSuccess('Changes requested', [
            'item' => array_merge($this->mapListing($li->fresh(['venue', 'sportsCategory'])), ['_type' => 'listing']),
        ]);
    }

    // ── Program ──────────────────────────────────────────────────────────────

    protected function approveProgram(string $id, bool $wrap = true)
    {
        $pg = ClassProgram::query()->find($id);
        if (! $pg) {
            return sendError('Program not found', [], 404);
        }

        $contentOnly = $this->isContentUpdate($pg->approval_status, $pg->pending_content);
        $name        = $contentOnly ? ($pg->pending_content['name'] ?? $pg->name) : $pg->name;

        try {
            $this->applyProgramApprove($pg);
        } catch (\Throwable $e) {
            Log::error('approve program failed: ' . $e->getMessage(), ['exception' => $e]);

            return sendError('Could not approve program.');
        }

        AdminAlerts::toUser($this->programOwnerId($pg), 'approval', 'ok',
            $contentOnly ? 'Content approved — “'.$name.'”' : '“'.$name.'” was approved 🎉',
            $contentOnly
                ? 'Your updated title, description and photo are now live'
                : 'It is now live on the Bookboll marketplace',
            '/listings');

        $mapped = $this->mapProgram($pg->fresh());

        return sendSuccess('Program approved', ['item' => array_merge($mapped, ['_type' => 'program'])]);
    }

    protected function applyProgramApprove(ClassProgram $pg): void
    {
        DB::transaction(function () use ($pg) {
            $locked = ClassProgram::whereKey($pg->id)->lockForUpdate()->firstOrFail();
            $this->publishProgram($locked);
            CustomType::approveForListing(CustomType::DOMAIN_PROGRAM, $locked->sport_category, $locked->category);
            app(MembershipListingSchedule::class)->sync($locked, auth()->id());
        });
    }

    private function publishProgram(ClassProgram $pg): void
    {
        if ($this->isContentUpdate($pg->approval_status, $pg->pending_content)) {
            $pc = is_array($pg->pending_content) ? $pg->pending_content : [];
            $pg->fill(array_intersect_key($pc, array_flip(['monthly_price', 'currency', 'billing_interval', 'audience', 'gender_policy', 'sport_category', 'coach_name', 'category'])));
            $pg->update([
                'contact_phone' => $pc['contact_phone'] ?? $pg->contact_phone,
                'schedule_description' => $pc['schedule_description'] ?? $pg->schedule_description,
                'listing_details' => $pc['listing_details'] ?? $pg->listing_details,
                'name'            => $pc['name'] ?? $pg->name,
                'description'     => $pc['description'] ?? $pg->description,
                'photo_url'       => $pc['photo_url'] ?? $pg->photo_url,
                'images'          => isset($pc['images']) && is_array($pc['images']) ? $pc['images'] : ($pg->images ?: []),
                'pending_content' => null,
            ]);

            return;
        }

        $pg->update([
            'approval_status'    => 'approved',
            'eligibility_status' => 'eligible',
            'admin_note'         => '',
            'previous_snapshot'  => null,
        ]);
    }

    protected function requestProgramChanges(string $id, string $note)
    {
        $pg = ClassProgram::query()->find($id);
        if (! $pg) {
            return sendError('Program not found', [], 404);
        }

        $contentOnly = $this->isContentUpdate($pg->approval_status, $pg->pending_content);
        $name        = $pg->name;

        if ($contentOnly) {
            $pg->update(['pending_content' => null]);
        } else {
            if ($note === '') {
                return sendError('Please enter a note for the provider.', [], 422);
            }
            $pg->update([
                'admin_note'         => $note,
                'approval_status'    => 'changes_requested',
                'previous_snapshot'  => null,
            ]);
        }

        AdminAlerts::toUser($this->programOwnerId($pg), 'approval', 'warn',
            $contentOnly ? 'Content changes not approved — “'.$name.'”' : 'Changes requested — “'.$name.'”',
            $contentOnly
                ? trim($note).' · Your program stays live on its current content.'
                : ($note ?: 'Update the program and resubmit it for review'),
            '/listings');

        return sendSuccess('Changes requested', [
            'item' => array_merge($this->mapProgram($pg->fresh()), ['_type' => 'program']),
        ]);
    }

    /** A program's owner as a Laravel user id (imported rows key it by uuid). */
    protected function programOwnerId(ClassProgram $pg): ?int
    {
        if ($pg->mapped_owner_user_id) {
            return (int) $pg->mapped_owner_user_id;
        }
        if ($pg->venue_id) {
            return (int) Venue::where('id', $pg->venue_id)->value('owner_user_id') ?: null;
        }

        return $pg->owner_user_id
            ? (int) User::where('uuid', $pg->owner_user_id)->value('id') ?: null
            : null;
    }

    // ── Queries / maps ───────────────────────────────────────────────────────

    protected function pendingListings(): array
    {
        $pending = Listing::query()
            ->with(['venue', 'sportsCategory'])
            ->where('approval_status', Listing::APPROVAL_PENDING)
            ->get();

        $content = Listing::query()
            ->with(['venue', 'sportsCategory'])
            ->whereNotNull('pending_content')
            ->get();

        $byId = [];
        foreach ($pending->concat($content) as $li) {
            if (($allowed = AccessScope::allowedVenueIds(auth()->user())) !== null && !in_array((int)$li->venue_id, array_map('intval', $allowed), true)) continue;
            if ($li->pending_content === null && $li->approval_status !== Listing::APPROVAL_PENDING) {
                continue;
            }
            // pending_content may be empty array — treat as absent
            if ($li->approval_status !== Listing::APPROVAL_PENDING) {
                $pc = $li->pending_content;
                if (! is_array($pc) || $pc === []) {
                    continue;
                }
            }
            $byId[$li->id] = $this->mapListing($li);
        }

        return array_values($byId);
    }

    protected function pendingPrograms(): array
    {
        $pending = ClassProgram::query()
            ->where('approval_status', 'pending')
            ->get();

        $content = ClassProgram::query()
            ->whereNotNull('pending_content')
            ->get();

        $byId = [];
        foreach ($pending->concat($content) as $pg) {
            if (($allowed = AccessScope::allowedVenueIds(auth()->user())) !== null && !in_array((int)$pg->venue_id, array_map('intval', $allowed), true)) continue;
            if ($pg->approval_status !== 'pending') {
                $pc = $pg->pending_content;
                if (! is_array($pc) || $pc === []) {
                    continue;
                }
            }
            $byId[$pg->id] = $this->mapProgram($pg);
        }

        return array_values($byId);
    }

    protected function mapListing(Listing $l): array
    {
        $photos = is_array($l->photos) ? $l->photos : [];
        if (! $photos && $l->photo_url) {
            $photos = [$l->photo_url];
        }
        $venue = $l->venue;
        $ownerId = $venue?->owner_user_id ? (string) $venue->owner_user_id : null;

        return [
            'id'                    => (string) $l->id,
            'review_version' => ApprovalReview::version($l),
            'readiness' => ApprovalReview::readiness($l),
            'prerequisites' => ApprovalReview::prerequisites($l),
            'business_name' => $venue?->business_id ? Business::find($venue->business_id)?->name : 'Bookboll',
            'venue_name' => $venue?->name,
            'address' => $venue?->address,
            'currency' => \App\Support\CommissionPolicy::venueCurrency($venue),
            'location_id'           => $l->venue_id ? (string) $l->venue_id : null,
            'venue_id'              => $l->venue_id ? (string) $l->venue_id : null,
            'owner_user_id'         => $ownerId,
            'name'                  => $l->name,
            'description'           => $l->description ?? '',
            'sport_category'        => $l->sport_category ?: ($l->sportsCategory?->name ?? ''),
            'category'              => $l->category ?? 'sports',
            'base_price'            => (float) ($l->base_price ?? 0),
            'slot_duration'         => $l->slotDurationMinutes(),
            'buffer_time'           => (int) ($l->buffer_time ?? 0),
            'start_time_mode'       => $l->startTimeMode(),
            'fixed_start_times'     => $l->fixedStartTimes(),
            'custom_slots'          => $l->customSlots(),
            'capacity'              => (int) ($l->capacity ?? 0),
            'status'                => $l->status ?? 'active',
            'loyalty_points'        => (int) ($l->loyalty_points ?? 0),
            'listing_type'          => $l->listing_type ?? 'per_space',
            'max_bookings_per_slot' => (int) ($l->max_bookings_per_slot ?? 1),
            'photo_url'             => $l->photo_url ?? ($photos[0] ?? ''),
            'photos'                => $photos,
            'approval_status'       => $l->approval_status ?? Listing::APPROVAL_APPROVED,
            'eligibility_status'    => $l->eligibility_status ?? Listing::ELIGIBILITY_ELIGIBLE,
            'admin_note'            => $l->admin_note ?? '',
            'previous_snapshot'     => $l->previous_snapshot,
            'pending_content'       => $l->pending_content,
            'show_on_marketplace'   => $l->show_on_marketplace !== false,
            'show_on_provider_site' => $l->show_on_provider_site !== false,
            'extension_pricing'     => $l->extension_pricing ?? 'none',
            'extension_value'       => (float) ($l->extension_value ?? 0),
            'submitted_at'          => optional($l->submitted_at)?->toIso8601String(),
            'submitted_by_name'     => $l->submitted_by_name,
            'created_at'            => optional($l->created_at)?->toIso8601String(),
        ];
    }

    protected function mapProgram(ClassProgram $p): array
    {
        $ownerId = $p->mapped_owner_user_id
            ? (string) $p->mapped_owner_user_id
            : ($p->owner_user_id ? (string) $p->owner_user_id : null);

        return [
            'id'                       => $p->id,
            'review_version' => ApprovalReview::version($p),
            'readiness' => ApprovalReview::readiness($p),
            'prerequisites' => ApprovalReview::prerequisites($p),
            'business_name' => $p->venue?->business_id ? Business::find($p->venue->business_id)?->name : 'Bookboll',
            'venue_name' => $p->venue?->name,
            'address' => $p->venue?->address,
            'uuid'                     => $p->uuid,
            'name'                     => $p->name,
            'description'              => $p->description,
            'sport_category'           => $p->sport_category,
            'coach_name'               => $p->coach_name,
            'contact_phone' => $p->contact_phone,
            'schedule_description' => $p->schedule_description,
            'listing_details' => $p->listing_details ?? [],
            'listing_monthly_price' => \App\Support\MembershipListingPolicy::monthlyPrice($p),
            'monthly_price'            => (float) $p->monthly_price,
            'currency'                 => $p->currency,
            'sessions_per_week'        => $p->sessions_per_week,
            'session_duration_minutes' => $p->session_duration_minutes,
            'day_of_week_mask'         => $p->day_of_week_mask ?? [],
            'session_time'             => $p->session_time,
            'capacity'                 => $p->capacity,
            'commission_percentage'    => (float) $p->commission_percentage,
            'status'                   => $p->status,
            'photo_url'                => $p->photo_url,
            'images'                   => $p->images ?? [],
            'location_id'              => $p->location_id,
            'venue_id'                 => $p->venue_id,
            'owner_user_id'            => $ownerId,
            'owner_user_id_uuid'       => $p->owner_user_id,
            'mapped_owner_user_id'     => $p->mapped_owner_user_id,
            'billing_interval'         => $p->billing_interval,
            'program_type'             => $p->program_type,
            'start_date'               => optional($p->start_date)?->toDateString(),
            'end_date'                 => optional($p->end_date)?->toDateString(),
            'free_trial_days'          => $p->free_trial_days,
            'free_trial_sessions'      => $p->free_trial_sessions,
            'discount_months'          => $p->discount_months,
            'joining_fee'              => (float) ($p->joining_fee ?? 0),
            'category'                 => $p->category,
            'audience'                 => $p->audience,
            'gender_policy'            => $p->gender_policy,
            'show_on_marketplace'      => (bool) $p->show_on_marketplace,
            'show_on_provider_site'    => (bool) $p->show_on_provider_site,
            'approval_status'          => $p->approval_status,
            'eligibility_status'       => $p->eligibility_status,
            'admin_note'               => $p->admin_note,
            'previous_snapshot'        => $p->previous_snapshot,
            'pending_content'          => $p->pending_content,
            'submitted_at'             => optional($p->submitted_at)?->toIso8601String(),
            'submitted_by_name'        => $p->submitted_by_name,
            'created_at'               => optional($p->created_at)?->toIso8601String(),
        ];
    }

    protected function isContentUpdate(?string $approvalStatus, $pendingContent): bool
    {
        if (($approvalStatus ?? '') !== 'approved') {
            return false;
        }
        if (! is_array($pendingContent) || $pendingContent === []) {
            return false;
        }

        return true;
    }

    /**
     * Suspend a provider's whole business: every venue, listing and programme
     * drops off the Bookboll marketplace. Their own white-label site keeps
     * working, and it is reversible.
     *
     * Written to BOTH markers on purpose — users.business_status is what the
     * dashboard reads, businesses.status is what the marketplace catalogue
     * checks when hiding a suspended owner.
     */
    public function suspendBusiness($ownerUserId)
    {
        return $this->setBusinessSuspension($ownerUserId, true);
    }

    public function reinstateBusiness($ownerUserId)
    {
        return $this->setBusinessSuspension($ownerUserId, false);
    }

    protected function setBusinessSuspension($ownerUserId, bool $suspend)
    {
        if (! ctype_digit((string) $ownerUserId)) {
            return sendError('Unknown business.', [], 404);
        }

        $user = User::find((int) $ownerUserId);
        if (! $user) {
            return sendError('Unknown business.', [], 404);
        }

        $user->forceFill(['business_status' => $suspend ? 'suspended' : 'approved'])->save();

        $business = Business::forOwnerId((int) $ownerUserId);
        if ($business) {
            $business->update([
                'status' => $suspend ? Business::STATUS_SUSPENDED : Business::STATUS_ACTIVE,
            ]);
        }

        $name = $business?->name ?: $user->name;

        AdminAlerts::toUser(
            (int) $user->id,
            'approval',
            $suspend ? 'warn' : 'ok',
            $suspend
                ? 'Your business was suspended on the Bookboll marketplace'
                : 'Your business is back on the Bookboll marketplace',
            $suspend
                ? 'Your listings are hidden from the marketplace. Contact Bookboll support for details.'
                : 'Your approved listings and programs are visible again.',
            '/listings'
        );

        return sendSuccess($suspend ? 'Business suspended' : 'Business reinstated', [
            'owner_user_id'   => (string) $user->id,
            'business_name'   => $name,
            'business_status' => self::resolveBusinessStatus($user->fresh(), $business?->fresh()),
        ]);
    }

    /**
     * A business is suspended when EITHER marker says so: users.business_status
     * (what the dashboard writes) or businesses.status (what the marketplace
     * honours when hiding a provider's catalogue).
     */
    public static function resolveBusinessStatus(?User $user, $business): string
    {
        $onUser = strtolower((string) ($user?->business_status ?: ''));
        if ($onUser === 'suspended') {
            return 'suspended';
        }
        if (strtolower((string) ($business?->status ?: '')) === 'suspended') {
            return 'suspended';
        }

        return $onUser ?: 'approved';
    }

    protected function buildProviders(array $listings, array $programs): array
    {
        $ids = [];
        foreach ($listings as $l) {
            if (! empty($l['owner_user_id'])) {
                $ids[(string) $l['owner_user_id']] = true;
            }
        }
        foreach ($programs as $p) {
            if (! empty($p['owner_user_id'])) {
                $ids[(string) $p['owner_user_id']] = true;
            }
        }

        $out = [];
        foreach (array_keys($ids) as $id) {
            if (! ctype_digit((string) $id)) {
                $out[] = [
                    'id'              => (string) $id,
                    'full_name'       => 'Provider',
                    'business_name'   => 'Provider',
                    'role'            => 'provider_admin',
                    'business_status' => 'approved',
                ];

                continue;
            }

            $u = User::find((int) $id);
            $b = Business::forOwnerId((int) $id);
            $contact = $b?->owner ?: $u;

            $out[] = [
                'id'            => (string) $id,
                'full_name'     => $contact?->name,
                'business_name' => $b?->name ?: $u?->name,
                'email'         => $contact?->email,
                'phone'         => $b?->phone ?: $contact?->phone,
                'username'      => $b?->username,
                'country_id'    => $u?->country_id,
                'role'          => 'provider_admin',
                // The real state, so a suspended business actually reads as
                // suspended in the Approvals queue instead of always "approved".
                'business_status' => self::resolveBusinessStatus($u, $b),
            ];
        }

        return $out;
    }
}
