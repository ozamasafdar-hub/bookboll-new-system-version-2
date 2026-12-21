<?php
namespace App\Support;

use App\Models\Business;
use App\Models\ClassProgram;
use App\Models\Listing;
use App\Models\Venue;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Model;

/** A decision is bound to the server record actually reviewed, including its operator. */
class ApprovalReview
{
    public static function model(string $type): string {
        return match ($type) {
            'listing' => Listing::class, 'program' => ClassProgram::class,
            'venue' => Venue::class, 'business' => Business::class,
            default => abort(422, 'Invalid approval type.'),
        };
    }
    public static function venue(Model $item): ?Venue { return $item instanceof Venue ? $item : ($item instanceof Business ? null : $item->venue); }
    public static function version(Model $item): string {
        $venue = self::venue($item);
        $business = $item instanceof Business ? $item : ($venue?->business_id ? Business::find($venue->business_id) : null);
        return hash('sha256', json_encode([$item->getAttributes(), $venue?->getAttributes(), $business?->only(['id','status','updated_at'])]));
    }
    public static function authorize($actor, Model $item): void {
        abort_unless($actor && AccessScope::isPlatform($actor), 403, 'Platform review access required.');
        if ($item instanceof Business) {
            abort_unless(AccessScope::isGlobal($actor), 403, 'A superadmin must review this business.');
            return;
        }
        $venues = AccessScope::allowedVenueIds($actor);
        abort_if($venues !== null && !in_array((int) self::venue($item)?->id, array_map('intval', $venues), true), 403, 'Outside your review access.');
        abort_unless(AccessScope::isGlobal($actor) || $actor->hasAnyCapability(['approve_listings']), 403, 'Content approval permission required.');
    }
    public static function marketplaceSubmission(Model $item): bool
    {
        return $item->show_on_marketplace !== false && !($item instanceof ClassProgram && $item->is_draft);
    }

    public static function marketplaceQuery(Builder $query): Builder
    {
        $query->where(fn ($q) => $q->where('show_on_marketplace', true)->orWhereNull('show_on_marketplace'));
        if ($query->getModel() instanceof ClassProgram) {
            $query->where(fn ($q) => $q->where('is_draft', false)->orWhereNull('is_draft'));
        }
        return $query;
    }

    public static function readiness(Model $item): array {
        $issues = [];
        $venue = self::venue($item);
        if ($venue?->business_id) {
            $business = Business::find($venue->business_id);
            if (!$business) {
                $issues[] = 'The operating business is unavailable. Review the venue’s business assignment.';
            } elseif ($business->status === Business::STATUS_SUSPENDED
                || User::whereIn('id', array_filter([$business->owner_id, $business->legacy_owner_id]))
                    ->where('business_status', 'suspended')->exists()) {
                $issues[] = '“'.$business->name.'” is suspended. Reinstate the business before approving its listings.';
            } elseif ($business->status === Business::STATUS_PENDING
                && DB::table('approval_decisions')->where(['entity_type'=>'business','entity_id'=>$business->id])
                    ->where('decision','!=','approved')->exists()) {
                $issues[] = 'This business has an outstanding moderation decision. Contact Bookboll support.';
            } elseif (!in_array($business->status, [Business::STATUS_ACTIVE, Business::STATUS_PENDING], true)) {
                $issues[] = 'The operating business is unavailable. Review the venue’s business assignment.';
            }
        }
        if ($item instanceof Listing || $item instanceof ClassProgram) {
            if (!$venue || !in_array($venue->approval_status, [Venue::APPROVAL_APPROVED, Venue::APPROVAL_PENDING], true)
                || in_array($venue->eligibility_status, [Venue::ELIGIBILITY_PAUSED, Venue::ELIGIBILITY_INELIGIBLE], true)) {
                $issues[] = 'The venue is unavailable. Check its status before publishing this listing.';
            } elseif ($venue->requiresReview()) {
                $issues[] = 'The submitted venue changes need review.';
            }
        }
        if ($item instanceof ClassProgram && !MembershipListingPolicy::phoneReady($item)) $issues[] = 'Add a valid membership contact number.';
        return $issues;
    }

    /** Pending parent reviews the dashboard can open without bypassing approval. */
    public static function prerequisites(Model $item): array {
        $venue = self::venue($item);
        if (($item instanceof Listing || $item instanceof ClassProgram) && $venue?->requiresReview()) {
            return [['type'=>'venue', 'id'=>(string)$venue->id]];
        }
        return [];
    }
}
