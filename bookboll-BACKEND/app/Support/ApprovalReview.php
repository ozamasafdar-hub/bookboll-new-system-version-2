<?php
namespace App\Support;

use App\Models\Business;
use App\Models\ClassProgram;
use App\Models\Listing;
use App\Models\Venue;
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
    public static function readiness(Model $item): array {
        $issues = [];
        $venue = self::venue($item);
        if ($venue?->business_id && Business::find($venue->business_id)?->status !== Business::STATUS_ACTIVE) $issues[] = 'The operating business must be active.';
        if (($item instanceof Listing || $item instanceof ClassProgram) && (!$venue || $venue->approval_status !== Venue::APPROVAL_APPROVED)) $issues[] = 'The venue must be approved.';
        if ($item instanceof ClassProgram && !MembershipListingPolicy::phoneReady($item)) $issues[] = 'Add a valid membership contact number.';
        return $issues;
    }
}
