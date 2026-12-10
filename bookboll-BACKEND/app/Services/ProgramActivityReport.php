<?php

namespace App\Services;

use App\Models\ClassProgram;
use App\Models\HostedGame;
use App\Models\ProviderMember;
use App\Models\User;
use App\Models\Venue;
use App\Support\AccessScope;
use App\Support\EventAccessScope;
use App\Support\MembershipListingPolicy;
use Nnjeim\World\Models\City;
use Nnjeim\World\Models\Country;

final class ProgramActivityReport
{
    public function forUser(User $actor, ?string $section = null): array
    {
        $venueIds = AccessScope::allowedVenueIds($actor);
        $programs = $section === 'events' ? null : MembershipListingPolicy::scope(ClassProgram::query(), $actor)
            ->when(AccessScope::pinnedProgramIds($actor), fn ($q, $ids) => $q->whereIn('id', $ids))
            ->orderBy('name')->get(['id', 'name', 'venue_id']);
        $venues = Venue::query()->when($venueIds !== null, fn ($q) => $q->whereIn('id', $venueIds))
            ->orderBy('name')->get(['id', 'name', 'country_id', 'city_id']);
        $events = $section === 'programs' ? collect() : $this->events($actor, $venueIds);
        $countryIds = $venues->pluck('country_id')->merge($events->pluck('country_id'))->filter()->unique();
        $cityIds = $venues->pluck('city_id')->merge($events->pluck('city_id'))->filter()->unique();

        return [
            'programs' => $programs ?? [],
            'venues' => $venues,
            'countries' => Country::whereIn('id', $countryIds)->orderBy('name')->get(['id','name']),
            'cities' => City::whereIn('id', $cityIds)->orderBy('name')->get(['id','name','country_id']),
            'enrolments' => $programs ? $this->enrolments($programs->modelKeys()) : [],
            'events' => $events,
            'event_financials_visible' => AccessScope::isPlatform($actor),
        ];
    }

    private function enrolments(array $programIds): array
    {
        $groups = [];
        ProviderMember::whereIn('program_id', $programIds)
            ->select(['id','program_id','starts_on','ends_on','status','access_terms','automatic_contract_id','access_payment_pending'])
            ->with(['program:id,venue_id','program.venue:id,timezone_override','trialEnrollment:id,member_id,terms'])
            ->withCount(['attendance as present_visits' => fn ($q) => $q->where('status', 'present')])
            ->chunkById(500, function ($members) use (&$groups) {
                foreach ($members as $member) {
                    $state = $member->effectiveStatus($member->trialEnrollment?->terms['sale_quote']['timezone'] ?? null);
                    $key = implode('|', [$member->program_id, $member->starts_on, $state]);
                    $groups[$key] ??= ['program_id' => $member->program_id, 'day' => $member->starts_on,
                        'status' => $state, 'members' => 0, 'visits' => 0];
                    $groups[$key]['members']++;
                    $groups[$key]['visits'] += (int) $member->present_visits;
                }
            });

        return array_values($groups);
    }

    private function events(User $actor, ?array $venueIds)
    {
        $events = EventAccessScope::apply(HostedGame::query(), $actor)
            ->select(['id','uuid','title','sport','status','game_date','location_id','country_id','city_id','max_players',
                'currency','price_per_person','payment_model_version','payment_mode','payment_policy'])
            ->withCount([
                'joinRequests as accepted' => fn ($q) => $q->where('status','accepted'),
                'joinRequests as pending' => fn ($q) => $q->where('status','pending'),
                'joinRequests as waitlisted' => fn ($q) => $q->where('status','waitlisted'),
            ])
            ->orderByDesc('game_date')->orderByDesc('id')->get();
        $financials = AccessScope::isPlatform($actor)
            ? app(EventFinancialSummary::class)->forGames($events->modelKeys()) : [];

        return $events->map(fn (HostedGame $event) => [
            'game_date' => $event->game_date?->toDateString(),
            'payment_totals' => $financials[$event->id] ?? [],
        ] + $event->toArray());
    }
}
