<?php

namespace App\Services;

use App\Models\ClassProgram;
use App\Models\CustomType;
use Illuminate\Support\Facades\Log;
use App\Support\AdminAlerts;
use App\Models\ProviderTrialAgreement;
use App\Models\Venue;
use App\Support\AccessScope;
use App\Support\CityModules;
use App\Support\CommissionPolicy;
use App\Support\Money;
use App\Support\MembershipBillingQuote;
use App\Support\PrepaidMembershipAccess;
use App\Support\StripeMinimumCharge;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Creating and editing membership programmes, including the approval staging the
 * dashboard relies on.
 *
 * Pricing, access terms, and weekly class hours are reviewed together. A content
 * change to a programme that is already live is STAGED in `pending_content` while
 * the approved content keeps serving, and only that goes into the review queue.
 *
 * The four outcomes, mirroring the dashboard's stageMode:
 *   admin        a platform admin edited it — stays approved, no snapshot
 *   full         first submission, or a resubmit while not live — whole programme
 *                goes to review with a snapshot to roll back to
 *   content      live + content changed — operational fields written, content staged
 *   operational  live + only operational fields changed — live at once, no review
 *
 * Deciding this server-side matters: the browser must not be able to declare its
 * own edit "operational" and skip review.
 */
class ProgramSaveService
{
    public const PLATFORM_COMMISSION = 10;

    /** Fields that require approval before customers see them. */
    protected const CONTENT_KEYS = ['name', 'description', 'photo_url', 'images', 'schedule_description', 'listing_details', 'monthly_price', 'currency', 'billing_interval', 'audience', 'gender_policy', 'sport_category', 'coach_name', 'category'];

    public function store(Request $request)
    {
        return $this->save($request, null);
    }

    public function update(Request $request, $id)
    {
        $program = ClassProgram::find($id);
        if (! $program) {
            return sendError('Program not found.', [], 404);
        }
        if (! $this->mayTouch($request, $program)) {
            return sendError('You do not have permission to edit this program.', [], 403);
        }

        return $this->save($request, $program);
    }

    /**
     * Lifecycle changes that are not content edits: activate / archive (status),
     * and Bookboll pausing or resuming a programme (eligibility).
     *
     * Pausing removes public visibility. Membership classes have their own calendar.
     */
    public function setState(Request $request, $id)
    {
        $program = ClassProgram::find($id);
        if (! $program) {
            return sendError('Program not found.', [], 404);
        }
        if (! $this->mayTouch($request, $program)) {
            return sendError('You do not have permission to change this program.', [], 403);
        }

        $data = $request->validate([
            'status'             => 'nullable|string|in:active,inactive',
            'eligibility_status' => 'nullable|string|in:eligible,paused,ineligible',
            'admin_note'         => 'nullable|string|max:2000',
        ]);

        $patch = [];

        if (array_key_exists('status', $data) && $data['status'] !== null) {
            abort_if($data['status'] === 'active' && (float) $program->monthly_price <= 0, 422, 'Set a membership price before activating the listing.');
            $patch['status'] = $data['status'];
        }

        if (array_key_exists('eligibility_status', $data) && $data['eligibility_status'] !== null) {
            // Only a platform admin may pause or reinstate a provider's programme.
            if (! AccessScope::isPlatform($request->user())) {
                return sendError('Only Bookboll staff can pause or resume a program.', [], 403);
            }
            $patch['eligibility_status'] = $data['eligibility_status'];
            $patch['admin_note']         = $data['admin_note'] ?? '';
            // The programme is back to a settled state either way, so the rollback
            // snapshot is no longer needed.
            $patch['approval_status']    = 'approved';
            $patch['previous_snapshot']  = null;
        }

        if (! $patch) {
            return sendError('Nothing to change.');
        }

        DB::transaction(function () use ($program, $patch, $request) {
            $locked = ClassProgram::whereKey($program->id)->lockForUpdate()->firstOrFail();
            $locked->update($patch);
            app(MembershipListingSchedule::class)->sync($locked, $request->user()->id);
        });

        return sendSuccess('Program updated', ['program' => $program->fresh()]);
    }

    protected function save(Request $request, ?ClassProgram $existing)
    {
        $user = $request->user();
        $isAdmin = AccessScope::isPlatform($user);
        if (!$isAdmin && $existing && !$existing->is_draft && ($existing->approval_status ?: 'approved') === 'approved') {
            // A partial edit starts with the latest proposal. Only the content
            // fields can come from that proposal. Ownership and visibility stay
            // with the live listing unless the provider explicitly changes them.
            $defaults = array_replace($existing->only(self::CONTENT_KEYS),
                array_intersect_key($existing->pending_content ?? [], array_flip(self::CONTENT_KEYS)));
            // A replacement gallery supplies its own first photo.
            if ($request->has('images')) unset($defaults['photo_url']);
            $request->mergeIfMissing($defaults + [
                'location_id' => $existing->venue_id,
                'status' => $existing->status,
                'show_on_marketplace' => $existing->show_on_marketplace,
            ]);
        }
        $data = $this->validated($request);
        $isDraft = (bool) ($data['is_draft'] ?? false);

        $ownerId = $this->resolveOwner($request, $data);
        if (! $ownerId && ! $isAdmin && AccessScope::businessId($user) === null) {
            return sendError('No business found for this account.', [], 404);
        }

        // The venue's city may have the Memberships module switched off. Only a NEW
        // programme (or one being moved to another venue) is refused — an existing
        // programme keeps working, matching how the switch stops new supply only.
        $venueId = $data['location_id'] ?? null;
        abort_if($existing && (int)$existing->venue_id !== (int)$venueId && \App\Models\ProviderMember::where('program_id',$existing->id)->exists(), 409, 'This listing has member records. Create a separate listing for another venue.');
        if ($venueId && (! $existing || (int) $existing->venue_id !== (int) $venueId)) {
            if ($err = CityModules::guard($venueId, CityModules::CLASSES, 'Membership programs')) {
                return $err;
            }
        }

        abort_if($existing && (int) $existing->venue_id !== (int) $venueId && $existing->listingSubscriptions()->whereNotIn('status', ['canceled','incomplete_expired'])->exists(), 409, 'Stop the listing subscription before moving this listing to another venue.');
        $venue = $venueId ? Venue::findOrFail($venueId) : null;
        $allowed = AccessScope::allowedVenueIds($user);
        abort_if($venue && $allowed !== null && !in_array((int) $venue->id, $allowed, true), 403, 'This venue is outside your business or jurisdiction.');
        // Ownership follows the venue, never an arbitrary browser-supplied owner.
        $ownerId = $venue ? ((int) $venue->owner_user_id ?: null) : $ownerId;
        $data['currency'] = strtoupper(CommissionPolicy::venueCurrency($venue));
        $setPaymentPolicy = array_key_exists('call_to_subscribe', $data);
        $authority = $existing?->offline_payment_authority;
        abort_if($setPaymentPolicy && !\App\Support\BusinessPaymentPolicy::canChoose($user, $venue), 403, 'Bookboll must allow this business to choose its listing payment methods.');
        $offline = $setPaymentPolicy ? (bool) $data['call_to_subscribe'] : \App\Support\BusinessPaymentPolicy::isOffline($authority, $venue);
        abort_if(array_key_exists('subscription_phone', $data) && (!$setPaymentPolicy || !$offline), 403);
        $previousPhone = $existing && (int) $existing->venue_id === (int) $venueId ? $existing->contact_phone : null;
        $data['contact_phone'] = $offline
            ? trim((string) ($data['subscription_phone'] ?? ($previousPhone ?: $venue?->phone)))
            : ($venue?->phone ?? '');
        if ($offline && !$isDraft) {
            abort_unless(\App\Support\MembershipListingPolicy::validPhone($data['contact_phone']), 422, 'Enter a phone number for customers to call before publishing.');
        }

        if (!$isDraft) {
            abort_unless($venue, 422, 'Choose a venue before publishing.');
            abort_unless($data['currency'], 422, 'Set the venue country or its currency before publishing.');
            abort_unless(Money::toMinor($data['monthly_price'] ?? 0, $data['currency']) > 0, 422, 'Enter a membership price before publishing.');
            abort_if(StripeMinimumCharge::isBelowFloor((float) $data['monthly_price'], $data['currency']), 422, 'The membership price is below the minimum for card payments in this currency.');
        }
        $settings = $data['listing_details'] ?? [];
        $this->normalizeCoaches($settings, $data, $existing, $isDraft);
        if (PrepaidMembershipAccess::fixed($settings)) {
            unset($settings['duration_unit'], $settings['duration_count']);
        } else {
            unset($settings['term_starts_on'], $settings['term_ends_on']);
        }
        if (($settings['promotion'] ?? '') === 'package') {
            if (($settings['package_payments'] ?? '') === 'upfront') {
                $settings['package_cancel'] = 'term_end';
                unset($settings['package_monthly_price']);
            } elseif (($settings['package_payments'] ?? '') === 'monthly') {
                unset($settings['package_upfront_price']);
            }
        }
        if (($settings['promotion'] ?? '') === 'offer' && isset($settings['offer_percent'])) {
            abort_if(isset($data['monthly_price']) && round((float) $data['monthly_price'], 2) != (float) $data['monthly_price'], 422, 'Enter a regular membership price with up to two decimal places.');
            $regular = Money::toMinor($data['monthly_price'] ?? 0, $data['currency']);
            $settings['offer_price'] = Money::toMajor(MembershipBillingQuote::offerMinor($regular, $data['currency'], $settings), $data['currency']);
        } else {
            unset($settings['offer_percent']);
        }
        $data['listing_details'] = $settings;
        if (!$isDraft && ($settings['promotion'] ?? '') === 'offer') {
            abort_unless(\App\Support\Money::toMinor($settings['offer_price'] ?? 0, $data['currency'] ?? null) > 0 && \App\Support\Money::toMinor($settings['offer_price'], $data['currency'] ?? null) < \App\Support\Money::toMinor($data['monthly_price'] ?? 0, $data['currency'] ?? null), 422, 'The offer price must be above zero and below the standard price.');
        }
        if (!$isDraft) $this->validateTerms($data, $settings);
        if (!$isDraft && !empty($settings['duration_unit'])) abort_unless(!empty($settings['duration_count']), 422, 'Enter the access duration.');
        $data['show_on_provider_site'] ??= $existing?->show_on_provider_site ?? true;
        $feeOverrides = array_intersect_key($data, array_flip(['marketplace_commission_rate', 'website_commission_rate']));
        abort_if(($feeOverrides || array_key_exists('offline_commission_rate', $data)) && !\App\Support\AccountAdministration::isSuperAdmin($user), 403, 'Only superadmins can set membership listing fee overrides.');
        $base = $this->buildAttributes($data, $ownerId) + $feeOverrides;

        // A draft is never live and no money can move, so it skips review entirely.
        if ($isDraft) {
            $base['status']   = 'inactive';
            $base['is_draft'] = true;
        } else {
            $base['is_draft'] = false;
        }

        $content = array_intersect_key($base, array_flip(self::CONTENT_KEYS));

        $entersReview = false;

        $result = DB::transaction(function () use ($request, $existing, $base, $content, $isAdmin, $isDraft, $data, $ownerId, $setPaymentPolicy, $authority, $venue, &$entersReview) {
            if ($setPaymentPolicy) {
                $authority = \App\Support\BusinessPaymentPolicy::authority($request->user(), $venue, (bool) $data['call_to_subscribe'], $existing?->offline_payment_authority);
            }
            if ($existing) {
                $existing = ClassProgram::lockForUpdate()->findOrFail($existing->id);
            }
            // Compare with the locked proposal. Re-saving it must not reset the
            // submission timestamp or supersede the current reviewer alert.
            $sameProposal = $existing && !$existing->is_draft && $existing->show_on_marketplace !== false
                && !empty($existing->pending_content) && $existing->pending_content == $content;
            $agreements = $existing ? CommissionAgreements::item($existing,$base) : null;
            [$program, $stageMode] = $existing
                ? $this->applyUpdate($existing, $base, $content, $isAdmin, $isDraft)
                : $this->applyCreate($base, $isAdmin, $isDraft);
            $agreements?->finish($request->user()->id);

            if ($setPaymentPolicy) {
                $program->offline_payment_authority = $authority;
                if ($authority) $program->contact_phone = $data['contact_phone'];
            }

            // Staged content only survives on the 'content' path; every other
            // outcome clears it so a stale stage can't resurface.
            $program->forceFill([
                'pending_content' => $stageMode === 'content' ? $content : null,
            ])->save();

            app(MembershipListingSchedule::class)->sync($program, $request->user()->id);
            if ($stageMode === 'admin') {
                CustomType::approveForListing(CustomType::DOMAIN_PROGRAM, $program->sport_category, $program->category);
            }

            // The feed only displays alerts matching the current submission.
            if (!$isAdmin && $program->show_on_marketplace !== false
                && ($stageMode === 'full' || ($stageMode === 'content' && !$sameProposal))) {
                $program->forceFill([
                    'submitted_at'      => now(),
                    'submitted_by_name' => $request->user()?->name ?: '',
                ])->save();
                $entersReview = true;
            }

            app(AuditLogService::class)->recordListingSave($program, !$existing, $entersReview);
            return sendSuccess($existing ? 'Program updated' : 'Program created', [
                'program'    => $program->fresh(),
                'stage_mode' => $stageMode,
            ], logActivity: false);
        });

        // After the commit, never inside it: a rolled-back save must not leave staff
        // chasing a programme that was never written. Nothing here may break the save.
        if ($entersReview) {
            try {
                $program = ClassProgram::find($existing?->id ?? ($result->getData(true)['data']['program']['id'] ?? null));
                $venue = $program?->venue;
                AdminAlerts::toPlatform(
                    'approval',
                    'info',
                    ($existing ? 'Programme resubmitted for review — ' : 'New programme awaiting review — ')
                        .($program?->name ?: 'Untitled'),
                    $venue?->name ?: '',
                    '/approvals?type=program&review='.$program->id,
                    $venue?->country_id ? (int) $venue->country_id : null,
                );
            } catch (\Throwable $e) {
                Log::warning('programme approval alert failed: '.$e->getMessage());
            }
        }

        return $result;
    }

    /** @return array{0: ClassProgram, 1: string} */
    protected function applyCreate(array $base, bool $isAdmin, bool $isDraft): array
    {
        $program = ClassProgram::create(array_merge($base, [
            'approval_status'    => $isDraft ? 'draft' : ($isAdmin ? 'approved' : 'pending'),
            'eligibility_status' => 'eligible',
            'admin_note'         => '',
            'previous_snapshot'  => null,
        ]));

        return [$program, $isDraft ? 'draft' : ($isAdmin ? 'admin' : 'full')];
    }

    /** @return array{0: ClassProgram, 1: string} */
    protected function applyUpdate(ClassProgram $existing, array $base, array $content, bool $isAdmin, bool $isDraft): array
    {
        if ($isDraft) {
            abort_if(!$isAdmin && !$existing->is_draft && ($existing->approval_status ?: 'approved') === 'approved',
                422, 'This membership is already published. Submit changes for review or cancel your edit.');
            $existing->update(array_merge($base, [
                'approval_status' => $existing->approval_status ?: 'approved',
            ]));

            return [$existing->fresh(), 'draft'];
        }

        if ($isAdmin) {
            $existing->update(array_merge($base, [
                'approval_status'    => 'approved',
                'eligibility_status' => $existing->eligibility_status ?: 'eligible',
            ]));

            return [$existing->fresh(), 'admin'];
        }

        $isPaused   = $existing->eligibility_status === 'paused';
        $notLiveYet = $existing->is_draft || ($existing->approval_status ?: 'approved') !== 'approved' || $isPaused;

        if ($notLiveYet) {
            // Offline anyway — write the content live and (re)submit the whole thing.
            $patch = array_merge($base, [
                'approval_status'   => 'pending',
                'previous_snapshot' => $existing->previous_snapshot ?: $this->snapshotOf($existing),
            ]);
            if ($isPaused) {
                $patch['admin_note'] = $existing->admin_note;
            }
            $existing->update($patch);

            return [$existing->fresh(), 'full'];
        }

        $liveApproved = $existing->only(self::CONTENT_KEYS);

        // Either way only the operational fields are written; the difference is
        // whether the changed content gets staged for review.
        $operational = $base;
        foreach (self::CONTENT_KEYS as $k) {
            unset($operational[$k]);
        }
        $existing->update($operational);

        $changed = $this->contentChanged($content, $liveApproved);

        return [$existing->fresh(), $changed ? 'content' : 'operational'];
    }

    protected function contentChanged(array $next, array $live): bool
    {
        foreach (self::CONTENT_KEYS as $k) {
            if ($k === 'monthly_price' && (float) $next[$k] === (float) $live[$k]) {
                continue;
            }
            $a = $next[$k] ?? null;
            $b = $live[$k] ?? null;
            if (is_array($a) || is_array($b)) {
                if ((array) $a != (array) $b) {
                    return true;
                }

                continue;
            }
            if (trim((string) $a) !== trim((string) $b)) {
                return true;
            }
        }

        return false;
    }

    protected function snapshotOf(ClassProgram $p): array
    {
        return [
            'listing_details' => $p->listing_details ?? [],
            'name'        => $p->name,
            'description' => $p->description,
            'photo_url'   => $p->photo_url,
            'images'      => is_array($p->images) ? $p->images : [],
            'contact_phone' => $p->contact_phone,
            'schedule_description' => $p->schedule_description,
        ];
    }

    /**
     * Stamp the provider's acceptance of the trial terms, once per programme.
     * The commission and trial length are frozen at acceptance.
     */
    protected function recordTrialAgreement(ClassProgram $program, array $data, ?int $ownerId): void
    {
        if (empty($data['accept_trial_terms'])) {
            return;
        }
        if (ProviderTrialAgreement::where('program_id', $program->id)->exists()) {
            return;
        }

        ProviderTrialAgreement::create([
            'program_id'               => $program->id,
            'owner_user_id'            => $ownerId,
            'terms_version'            => $data['terms_version'] ?? null,
            'commission_at_acceptance' => $program->commission_percentage,
            'trial_days_at_acceptance' => (int) ($program->free_trial_days ?? 0),
        ]);
    }

    /** Column values from the validated form, with the gym rules applied. */
    protected function buildAttributes(array $d, ?int $ownerId): array
    {
        return [
            'owner_user_id' => $ownerId ? (string) $ownerId : null, 'mapped_owner_user_id' => $ownerId,
            'venue_id' => $d['location_id'] ?? null, 'location_id' => $d['location_id'] ?? null,
            'name' => $d['name'], 'description' => $d['description'] ?? '',
            'contact_phone' => $d['contact_phone'] ?? '', 'schedule_description' => $d['schedule_description'] ?? '',
            'listing_details' => $d['listing_details'] ?? [],
            ...(array_key_exists('color', $d) ? ['color' => $d['color']] : []),
            'sport_category' => $d['sport_category'] ?? '', 'coach_name' => $d['coach_name'] ?? '',
            // The base price is used by online checkout unless a public plan is selected.
            'monthly_price' => $d['monthly_price'] ?? 0, 'currency' => strtoupper($d['currency'] ?? ''),
            'billing_interval' => $d['billing_interval'] ?? 'monthly',
            'photo_url' => $d['photo_url'] ?? ($d['images'][0] ?? ''), 'images' => $d['images'] ?? [],
            'status' => $d['status'] ?? 'active', 'category' => $d['category'] ?? 'academy',
            'audience' => $d['audience'] ?? 'all', 'gender_policy' => $d['gender_policy'] ?? 'all',
            'show_on_marketplace' => $d['show_on_marketplace'] ?? true,
            'show_on_provider_site' => $d['show_on_provider_site'] ?? true,
        ];
    }

    private function normalizeCoaches(array &$settings, array &$data, ?ClassProgram $existing, bool $draft): void
    {
        $previous = $existing?->listing_details ?? [];
        $coachFields = array_flip(['coaches', 'coach_enabled', 'coach_message', 'coach_photo_url']);
        if (!array_intersect_key($settings, $coachFields) && !array_intersect_key($previous, $coachFields)
            && empty($existing?->coach_name) && !isset($data['coach_name'])) return;
        if (array_key_exists('coaches', $settings)) {
            $profiles = $settings['coaches'] ?? [];
            $enabled = $settings['coach_enabled'] ?? (bool) $profiles;
        } else {
            // A client editing only the old coach fields can change the first profile.
            // Keep the other coaches and any fields that weren't submitted.
            $profiles = $previous['coaches'] ?? [];
            $first = $profiles[0] ?? [];
            $profiles[0] = [
                'name' => array_key_exists('coach_name', $data) ? $data['coach_name'] : ($first['name'] ?? $existing?->coach_name),
                'message' => array_key_exists('coach_message', $settings) ? $settings['coach_message'] : ($first['message'] ?? $previous['coach_message'] ?? null),
                'photo_url' => array_key_exists('coach_photo_url', $settings) ? $settings['coach_photo_url'] : ($first['photo_url'] ?? $previous['coach_photo_url'] ?? null),
            ];
            $enabled = $settings['coach_enabled'] ?? ($previous['coach_enabled'] ?? (bool) array_filter($profiles[0], fn ($v) => $v !== null && $v !== ''));
        }
        $coaches = [];
        if ($enabled) {
            foreach ($profiles as $i => $profile) {
                $coach = [
                    'name' => trim($profile['name'] ?? ''),
                    'message' => trim($profile['message'] ?? ''),
                    'photo_url' => trim($profile['photo_url'] ?? ''),
                ];
                if (implode('', $coach) === '') {
                    abort_unless($draft, 422, 'Add a name, message or photo for coach '.($i + 1).', or remove the profile.');
                    continue;
                }
                $coaches[] = $coach;
            }
            abort_if(!$draft && !$coaches, 422, 'Add a coach profile or turn off coach profiles.');
        }
        $settings['coach_enabled'] = (bool) $enabled;
        $settings['coaches'] = $coaches;
        $data['coach_name'] = $coaches[0]['name'] ?? '';
        unset($settings['coach_message'], $settings['coach_photo_url']);
        if (($coaches[0]['message'] ?? '') !== '') $settings['coach_message'] = $coaches[0]['message'];
        if (($coaches[0]['photo_url'] ?? '') !== '') $settings['coach_photo_url'] = $coaches[0]['photo_url'];
    }

    private function validateTerms(array $data, array $settings): void
    {
        $interval = $data['billing_interval'] ?? 'monthly';
        $automatic = ($settings['billing_mode'] ?? 'manual') === 'automatic';
        $promotion = $settings['promotion'] ?? 'none';
        $type = $settings['type'] ?? null;
        $fixed = PrepaidMembershipAccess::fixed($settings);
        if ($fixed) {
            abort_unless(!empty($settings['term_starts_on']) && !empty($settings['term_ends_on']) && $settings['term_ends_on'] >= $settings['term_starts_on'],
                422, 'Choose a start date and a last access date on or after it.');
            abort_unless(PrepaidMembershipAccess::type($settings, $interval) && !$automatic && (in_array($promotion, ['none','offer'], true) || \App\Support\DatedMembershipPayments::applies($settings)),
                422, 'Choose prepaid access or a finite course payment schedule for fixed calendar dates.');
        }
        if ($type === 'time_pass') {
            abort_unless($interval === 'term' && !$automatic && ($fixed || (!empty($settings['duration_count']) && !empty($settings['duration_unit']))), 422, 'Choose a prepaid access period for the time pass.');
            abort_if(!empty($settings['session_count']), 422, 'Use a session pack to limit the number of visits.');
        }
        if ($interval === 'session' && in_array($type, ['pack','drop_in'], true)) {
            abort_unless(!empty($settings['session_count']), 422, 'Choose the number of included visits.');
            abort_if($type === 'drop_in' && (int) $settings['session_count'] !== 1, 422, 'A drop-in includes one visit.');
        }
        if ($automatic) {
            abort_unless(in_array($interval, ['weekly', 'monthly', 'yearly'], true), 422, 'Choose a recurring billing period for automatic payments.');
            abort_if(!empty($settings['duration_unit']) || !empty($settings['session_count']), 422, 'Choose a rolling membership for automatic payments.');
            abort_if(($settings['pause_mode'] ?? 'disabled') === 'allowed' || ($settings['cancel_mode'] ?? 'period_end') !== 'period_end', 422, 'Automatic plans end at a billing boundary and cannot be paused.');
        }
        if (!empty($settings['commitment_months'])) {
            abort_unless($automatic && $interval === 'monthly', 422, 'A minimum term needs monthly instalments paid automatically.');
        }
        if ($promotion === 'package') {
            $dated = \App\Support\DatedMembershipPayments::applies($settings);
            abort_unless($dated ? (!$automatic && $interval === 'term') : ($automatic && $interval === 'monthly'), 422, 'Choose the billing period for this package.');
            abort_if(!empty($settings['commitment_months']), 422, 'Use the package cancellation policy to set the commitment.');
            $months = (int) ($settings['package_months'] ?? 0);
            $method = $settings['package_payments'] ?? null;
            abort_unless(($months >= 2 || ($dated && $method === 'upfront')) && $method && !empty($settings['package_cancel']), 422, 'Choose a package length, payment options and cancellation policy.');
            $currency = $data['currency'];
            $regular = Money::toMinor($data['monthly_price'], $currency);
            foreach (['monthly' => $regular, 'upfront' => $regular * $months] as $option => $standard) {
                if ($method !== 'both' && $method !== $option) {
                    continue;
                }
                $price = (float) ($settings['package_'.$option.'_price'] ?? 0);
                $minor = Money::toMinor($price, $currency);
                abort_if($minor <= 0 || (!$dated && $minor >= $standard) || Money::toMajor($minor, $currency) !== $price, 422, "Enter a valid $option price in $currency.");
                abort_if(StripeMinimumCharge::isBelowFloor($price, $currency), 422, "The $option price is below the minimum for card payments.");
            }
        }
        if ($promotion === 'trial') {
            abort_unless((bool) ($settings['trial_days'] ?? 0) !== (bool) ($settings['trial_months'] ?? 0), 422, 'Choose a trial length in days or calendar months.');
            abort_if(!$automatic && ($settings['trial_policy'] ?? 'expires') === 'auto_charge', 422, 'Choose what happens to the membership when its trial ends.');
        }
        if ($promotion === 'offer') {
            abort_if(StripeMinimumCharge::isBelowFloor((float) $settings['offer_price'], $data['currency']), 422, 'The offer price is below the minimum for card payments.');
            if (!empty($settings['offer_cycles'])) {
                abort_unless($automatic && ($interval !== 'weekly' || (int) $settings['offer_cycles'] === 1), 422, 'Choose a supported introductory billing period.');
            }
        }
        $lastEnd = [];
        $slots = collect($settings['schedule'] ?? [])->sortBy('start_time');
        foreach ($slots as $slot) {
            $day = (int) $slot['weekday'];
            abort_if($slot['end_time'] <= $slot['start_time'], 422, 'Each class must end after its start time on the same day.');
            abort_if(isset($lastEnd[$day]) && $slot['start_time'] < $lastEnd[$day], 422, 'Class times overlap on the same day.');
            $lastEnd[$day] = $slot['end_time'];
        }
        $lastEnd = [];
        foreach (collect($settings['dated_sessions'] ?? [])->sortBy('start_time') as $slot) {
            $date = $slot['date'];
            abort_if($fixed && ($date < $settings['term_starts_on'] || $date > $settings['term_ends_on']), 422, 'Choose a class date within the membership dates.');
            abort_if($slot['end_time'] <= $slot['start_time'], 422, 'Each class must end after its start time on the same day.');
            $weekday = \Carbon\CarbonImmutable::parse($date)->dayOfWeekIso;
            $weeklyConflict = $slots->contains(fn ($weekly) => (int) $weekly['weekday'] === $weekday && $slot['start_time'] < $weekly['end_time'] && $weekly['start_time'] < $slot['end_time']);
            abort_if($weeklyConflict || (isset($lastEnd[$date]) && $slot['start_time'] < $lastEnd[$date]), 422, 'Class times overlap on the same date.');
            $lastEnd[$date] = $slot['end_time'];
        }
    }

    protected function validated(Request $request): array
    {
        $timeRequired = $request->boolean('is_draft') ? 'nullable' : 'required';
        return $request->validate([
            'color' => ['sometimes', 'required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'name' => 'required|string|max:150', 'location_id' => 'nullable|integer|exists:venues,id',
            ...array_fill_keys(['marketplace_commission_rate', 'website_commission_rate', 'offline_commission_rate'], 'sometimes|nullable|numeric|between:0,100|decimal:0,2'),
            'call_to_subscribe' => 'sometimes|boolean', 'subscription_phone' => 'sometimes|nullable|string|max:40',
            'description' => 'nullable|string|max:10000', 'contact_phone' => 'nullable|string|max:40',
            'schedule_description' => 'nullable|string|max:2000', 'sport_category' => 'nullable|string|max:100',
            'coach_name' => 'nullable|string|max:150', 'monthly_price' => 'nullable|numeric|min:0|max:1000000',
            'currency' => 'nullable|string|alpha:ascii|size:3', 'billing_interval' => 'nullable|in:monthly,weekly,yearly,session,term,package,day',
            'listing_details' => 'nullable|array:type,inclusions,age_group,level,duration,access,requirements,cancellation_policy,enrolment,pricing_note,duration_count,duration_unit,session_count,promotion,offer_price,offer_percent,trial_days,cancel_mode,pause_mode,billing_mode,trial_policy,trial_months,commitment_months,offer_cycles,audience_group,schedule,package_months,package_payments,package_cancel,package_monthly_price,package_upfront_price,coach_enabled,coach_photo_url,coach_message,coaches,access_window,term_starts_on,term_ends_on,dated_sessions',
            'listing_details.access_window' => 'nullable|in:fixed,rolling',
            'listing_details.term_starts_on' => 'nullable|date_format:Y-m-d',
            'listing_details.term_ends_on' => 'nullable|date_format:Y-m-d',
            'listing_details.dated_sessions' => 'nullable|array|max:60|list',
            'listing_details.dated_sessions.*' => 'required|array:date,start_time,end_time',
            'listing_details.dated_sessions.*.date' => $timeRequired.'|date_format:Y-m-d',
            'listing_details.dated_sessions.*.start_time' => $timeRequired.'|date_format:H:i',
            'listing_details.dated_sessions.*.end_time' => $timeRequired.'|date_format:H:i',
            'listing_details.offer_percent' => 'nullable|numeric|decimal:0,2|between:0.01,99.99',
            'listing_details.package_months' => 'nullable|integer|between:2,24',
            'listing_details.package_payments' => 'nullable|in:monthly,upfront,both',
            'listing_details.package_cancel' => 'nullable|in:period_end,term_end',
            'listing_details.package_monthly_price' => 'nullable|numeric|decimal:0,2|min:0|max:1000000',
            'listing_details.package_upfront_price' => 'nullable|numeric|decimal:0,2|min:0|max:24000000',
            'listing_details.coach_enabled' => 'nullable|boolean',
            'listing_details.coaches' => 'sometimes|array|list',
            'listing_details.coaches.*' => 'array:name,message,photo_url',
            'listing_details.coaches.*.name' => 'nullable|string|max:150',
            'listing_details.coaches.*.message' => 'nullable|string|max:1000',
            'listing_details.coaches.*.photo_url' => 'nullable|url:http,https|max:2048',
            'listing_details.coach_message' => 'nullable|string|max:1000',
            'listing_details.coach_photo_url' => 'nullable|url:http,https|max:2048',
            'listing_details.billing_mode' => 'nullable|in:manual,automatic',
            'listing_details.trial_policy' => 'nullable|in:expires,auto_charge',
            'listing_details.trial_months' => 'nullable|integer|between:1,3',
            'listing_details.commitment_months' => 'nullable|integer|between:0,24',
            'listing_details.offer_cycles' => 'nullable|integer|between:1,12',
            'listing_details.audience_group' => 'nullable|in:everyone,kids_female,kids_male,kids_mixed,adults_female,adults_male,adults_mixed',
            'listing_details.schedule' => 'nullable|array|max:60|list',
            'listing_details.schedule.*' => 'required|array:weekday,start_time,end_time',
            'listing_details.schedule.*.weekday' => $timeRequired.'|integer|between:1,7',
            'listing_details.schedule.*.start_time' => $timeRequired.'|date_format:H:i',
            'listing_details.schedule.*.end_time' => $timeRequired.'|date_format:H:i',
            'listing_details.type' => 'nullable|in:ongoing,course,pack,camp,drop_in,time_pass',
            ...array_fill_keys(array_map(fn ($key) => 'listing_details.'.$key, ['inclusions','age_group','level','duration','access','requirements','cancellation_policy','enrolment','pricing_note']), 'nullable|string|max:2000'),
            'listing_details.session_count' => 'nullable|integer|min:1|max:10000',
            'listing_details.duration_count' => 'nullable|integer|min:1|max:3650', 'listing_details.duration_unit' => 'nullable|in:days,weeks,months',
            'listing_details.promotion' => 'nullable|in:none,offer,trial,package', 'listing_details.offer_price' => 'nullable|numeric|min:0|max:1000000',
            'listing_details.trial_days' => 'nullable|integer|min:1|max:90', 'listing_details.cancel_mode' => 'nullable|in:immediate,period_end',
            'listing_details.pause_mode' => 'nullable|in:allowed,disabled',
            'photo_url' => 'nullable|url:http,https|max:2048', 'images' => 'nullable|array|max:12', 'images.*' => 'url:http,https|max:2048',
            'category' => 'nullable|string|max:40', 'audience' => 'nullable|string|max:40', 'gender_policy' => 'nullable|string|max:40',
            'show_on_marketplace' => 'nullable|boolean', 'show_on_provider_site' => 'nullable|boolean',
            'status' => 'nullable|in:active,inactive', 'is_draft' => 'nullable|boolean',
        ]);
    }

    protected function resolveOwner(Request $request, array $data): ?int
    {
        $user = $request->user();

        $own = AccessScope::ownerUserId($user);
        if ($own !== null) {
            return $own;
        }

        $asked = $data['owner_user_id'] ?? null;
        if ($asked && ctype_digit((string) $asked)) {
            return (int) $asked;
        }

        if (! empty($data['location_id'])) {
            $venueOwner = Venue::whereKey($data['location_id'])->value('owner_user_id');
            if ($venueOwner) {
                return (int) $venueOwner;
            }
        }

        return null;
    }

    protected function mayTouch(Request $request, ClassProgram $program): bool
    {
        return $request->user() && \App\Support\MembershipListingPolicy::scope(ClassProgram::query(), $request->user())->whereKey($program->id)->exists();
    }
}
