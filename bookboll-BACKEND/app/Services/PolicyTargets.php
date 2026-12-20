<?php

namespace App\Services;

use App\Models\{Booking, BookingOnlineCollection, BookingPaymentLink, Business, City, ClassProgram, ClassSubscription, GameJoinRequest, HostedGame, Listing, MembershipCollection, Venue};
use App\Support\{MembershipListingPolicy, ServiceRuleOverrides};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Nnjeim\World\Models\Country;

/** Each audience has its own draft, version sequence and immutable signed copies.
 * Public policy URLs always use the root workspace, never a private stream. */
final class PolicyTargets
{
    public const MODELS = ['country'=>Country::class, 'city'=>City::class, 'business'=>Business::class];

    public static function audience(Request $request, string $document): ?array
    {
        if (!$request->hasAny(['scope','target'])) return null;
        abort_if($document === 'privacy', 422);
        $data = $request->validate(['scope'=>'required|in:country,city,business','target'=>'required|integer|min:1']);
        $scope = $data['scope'];
        $model = self::MODELS[$scope]::findOrFail($data['target']);
        $parent = $scope === 'city' ? Country::find($model->country_id)?->name : null;
        return ['scope'=>$scope, 'target'=>$model->id,
            'label'=>ucfirst($scope).' · '.$model->name.($parent ? ', '.$parent : '').' #'.$model->id];
    }

    public static function stream(string $workspace, ?array $audience): string
    {
        return $audience ? $workspace.'/'.$audience['scope'].'/'.$audience['target'] : $workspace;
    }

    public static function outstanding(Request $request, string $workspace, string $document, int $subject, bool $lock = false): ?object
    {
        // Only the latest effective edition of each addendum can require a signature.
        $ids = DB::table('platform_policies')->where('document',$document)
            ->where('workspace','like',$workspace.'/%')->where('version','>',0)->where('effective_at','<=',now('UTC'))
            ->when($document === 'provider', fn ($q)=>$q->where(fn ($scopes)=>$scopes
                ->where('workspace','not like',$workspace.'/fees/%')->orWhere('workspace',$workspace.'/fees/'.$subject)))
            ->groupBy('workspace')->selectRaw('MAX(id)');
        $pending = DB::table('platform_policies as p')->whereIn('p.id',$ids)
            ->whereNotExists(fn ($q) => $q->from('policy_agreements as a')->whereColumn('a.policy_id','p.id')
                ->where('a.subject_id',$subject))
            ->orderBy('p.id')->get(['p.id','p.workspace','p.version','p.effective_at']);
        if ($pending->isEmpty()) return null;

        $matches = $document === 'provider' ? self::provider($subject)
            : self::customer($request, $workspace, $subject);
        foreach ($pending as $row) {
            [, $scope, $id] = explode('/', $row->workspace);
            if (!isset($matches[$scope][$id])) continue;
            if ($lock) {
                $latest = DB::table('platform_policies')->where('workspace',$row->workspace)
                    ->where('document',$document)->where('effective_at','<=',now('UTC'))
                    ->orderByDesc('version')->sharedLock()->first();
                abort_unless($latest && $latest->id === $row->id, 409);
            }
            $data = json_decode(DB::table('platform_policies')->where('id',$row->id)->value('content'), true);
            if ($scope === 'fees' && empty($data['changes'])) continue; // Unsigned change was reversed.
            $row->label = $data['label'];
            $row->scope = $scope;
            unset($row->workspace);
            return $row;
        }
        return null;
    }

    private static function add(array &$matches, array $targets): void
    {
        foreach ($targets as $scope => $id) if ($id) $matches[$scope][$id] = true;
    }

    private static function provider(int $id): array
    {
        $business = Business::findOrFail($id);
        $matches = ['business'=>[$id=>true], 'fees'=>[$id=>true]];
        $venues = Venue::where(fn ($q) => $q->where('business_id',$id)->orWhere(fn ($v) =>
            $v->whereNull('business_id')->whereIn('owner_user_id',array_filter([$business->owner_id,$business->legacy_owner_id]))))
            ->get()->filter(fn ($v) => ServiceRuleOverrides::businessOf($v)?->is($business));
        if ($venues->isEmpty()) self::add($matches,['country'=>$business->country_id]);
        foreach ($venues as $venue) self::add($matches,ServiceRuleOverrides::targets($venue,$business));
        return $matches;
    }

    private static function customer(Request $request, string $workspace, int $id): array
    {
        // Use the service location, never IP, language, the city picker or a caller-supplied business.
        $venues = Booking::where('user_id',$id)->distinct()->pluck('venue_id');
        // Booking and collection rows use numeric IDs. Older subscriptions,
        // hosted games and joins use account UUIDs, including numeric prefixes.
        $uuid = $request->user('sanctum')?->uuid;
        $programs = MembershipCollection::where('customer_id',$id)->pluck('program_id');
        $games = collect();
        if ($uuid) {
            $programs = $programs->merge(ClassSubscription::where('customer_id',$uuid)->pluck('program_id'));
            $games = HostedGame::where(fn ($q) => $q->where('host_customer_id',$uuid)
                ->orWhereIn('id',GameJoinRequest::where('joiner_customer_id',$uuid)->select('game_id')))
                ->get(['location_id','country_id','city_id']);
        }
        $matches = [];
        self::locations($matches,$venues,$programs,$games);

        // On first use, remember the resolved checkout context across the 428 and
        // the agreement request. An expired cache always rechecks on checkout.
        $key = 'policy-checkout:'.$workspace.':'.$id;
        $extra = Cache::get($key,[]);
        if ($request->isMethod('post') && !$request->is('*/agreements')) {
            $venues = collect();
            $programs = $games = collect();
            if ($request->is('api/customer/bookings/*','api/customer/payments/create-checkout-session','api/customer/games','api/customer/tournaments')) {
                $venues->push(Listing::whereKey($request->integer('listing_id'))->value('venue_id'));
            } elseif ($request->is('*/programs/*/enroll','*/programs/*/trial','*/programs/*/purchase')) {
                $programs = ClassProgram::where('uuid',$request->route('uuid'))->pluck('id');
            } elseif ($request->is('api/customer/games/*/*')) {
                $games = HostedGame::where('uuid',$request->route('uuid'))->get();
            } elseif ($request->is('api/pay/*/checkout')) {
                $venues = Booking::where('uuid',$request->route('uuid'))->pluck('venue_id');
            } elseif ($request->is('api/marketplace/membership-payment/*/checkout')) {
                $programs = MembershipCollection::where('reference',$request->route('reference'))->pluck('program_id');
            } elseif ($request->is('*/booking-payment-links/checkout') && is_string($request->input('token'))) {
                $link = BookingPaymentLink::where('token_hash',hash('sha256',$request->input('token')))->first();
                if ($link) $venues = Booking::whereIn('id',BookingOnlineCollection::whereIn('id',$link->collection_ids)->select('booking_id'))->pluck('venue_id');
            }
            $checkout = [];
            self::locations($checkout,$venues,$programs,$games);
            if ($checkout) {
                $extra = array_replace_recursive($extra,$checkout);
                Cache::put($key,$extra,now()->addMinutes(30));
            }
        }
        return array_replace_recursive($matches,$extra);
    }

    private static function locations(array &$matches, $venues, $programs, $games): void
    {
        foreach ($games as $game) {
            if ($game->location_id) $venues->push($game->location_id);
            else self::add($matches,ServiceRuleOverrides::area($game->country_id,$game->city_id));
        }
        foreach (Venue::whereIn('id',$venues->filter()->unique())->get() as $venue) {
            self::add($matches,ServiceRuleOverrides::targets($venue,ServiceRuleOverrides::businessOf($venue)));
        }
        foreach (ClassProgram::with('venue')->whereIn('id',$programs->filter()->unique())->get() as $program) {
            self::add($matches,ServiceRuleOverrides::targets($program->venue,MembershipListingPolicy::business($program)));
        }
    }
}
