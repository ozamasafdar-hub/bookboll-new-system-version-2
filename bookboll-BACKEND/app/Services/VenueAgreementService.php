<?php

namespace App\Services;

use App\Models\Venue;
use App\Models\VenueOperatingAgreement as Agreement;
use App\Services\BookingWalletService;
use App\Support\AccessScope;
use App\Models\VenueContractDocument;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/** Read-only archive. Agreements and private documents remain unchanged after retirement. */
class VenueAgreementService
{
    public const CONTRACT_VERSION = 1;
    public const HISTORY_VERSION  = 2;

    /** The largest contract this will take, matching the document's limit. */
    public const MAX_CONTRACT_BYTES = 10 * 1024 * 1024;

    public function storeContract(Request $request, int $venueId) {return sendError('Operating agreements are archived. New documents cannot be added.',[],410);}

    public function index(Request $request, int $venueId)
    {
        [$venue, $actor, $error] = $this->resolve($request, $venueId);
        if ($error) {
            return $error;
        }

        $rows = Agreement::where('venue_id', $venue->id)->orderBy('effective_from')->orderBy('version')->get();
        $today = $this->todayAtVenue($venue);

        // "Current" is what governs TODAY in the venue's own timezone — not the
        // newest row, which may be a future scheduled term.
        $current = $rows->first(fn (Agreement $a) => $a->governsOn($today));

        return sendSuccess('Operating agreements', [
            'contract_version'         => self::CONTRACT_VERSION,
            'agreement_history_version' => self::HISTORY_VERSION,
            'can_manage'               => false,
            'archived'                 => true,
            // The collection version the editor sends back as expected_version.
            'version'                  => (int) ($rows->max('version') ?? 0),
            'currencies'               => $this->currencies($venue),
            // Null during a gap is a real answer: landlord cost is UNDEFINED
            // for that period, never zero and never full retention.
            'current'                  => $current ? $this->map($current, $venue) : null,
            'history'                  => $rows->map(fn ($a) => $this->map($a, $venue))->values()->all(),
        ]);
    }

    public function store(Request $request, int $venueId) {return sendError('Operating agreements are archived and cannot be changed.',[],410);}

    protected function map(Agreement $a, Venue $venue): array
    {
        return [
            'id'            => (string) $a->id,
            'version'       => $a->version,
            'deal_type'     => $a->deal_type,
            'currency'      => $a->currency,
            'landlord_name' => $a->landlord_name ?: '',
            'monthly_rent'  => $a->monthly_rent_minor === null
                ? null : Money::toMajor($a->monthly_rent_minor, $a->currency),
            'bookboll_share_percent' => $a->bookboll_share_percent === null
                ? null : (float) $a->bookboll_share_percent,
            // What the contract says — preserved even after a successor cuts
            // the term short.
            'effective_from' => $a->effective_from?->toDateString(),
            'effective_to'   => $a->effective_to?->toDateString(),
            // What it actually governed, which is what reporting must use.
            'active_until'   => $a->activeUntil(),
            'superseded_on'  => $a->superseded_on?->toDateString(),
            'change_type'    => $a->change_type,
            'change_reason'  => $a->change_reason ?: '',
            'supersedes_agreement_id' => $a->supersedes_agreement_id ? (string) $a->supersedes_agreement_id : null,
            'contract_document_id'    => $a->contract_document_id ? (string) $a->contract_document_id : null,
            'contract_name'  => $a->contract_document_id
                ? VenueContractDocument::whereKey($a->contract_document_id)->value('original_name')
                : null,
            'revenue_basis'  => $a->revenue_basis,
            'rent_proration' => $a->rent_proration,
            'notes'          => $a->notes ?: '',
            'created_at'     => $a->created_at?->toIso8601String(),
        ];
    }

    /** Today where the venue is, not where the server is. */
    protected function todayAtVenue(Venue $venue): string
    {
        $tz = $venue->timezone_override ?: config('app.timezone', 'UTC');

        try {
            return CarbonImmutable::now($tz)->toDateString();
        } catch (\Throwable $e) {
            return CarbonImmutable::now()->toDateString();
        }
    }

    /**
     * Currencies an agreement for this venue may be written in: the venue's
     * own, so rent cannot be agreed in a currency the venue never trades in.
     *
     * @return array<int, string>
     */
    protected function currencies(Venue $venue): array
    {
        $codes = [];

        if ($venue->currency_override) {
            $codes[] = strtoupper($venue->currency_override);
        }

        $countryId = app(BookingWalletService::class)->countryIdForVenue($venue);
        if ($countryId) {
            $code = \Nnjeim\World\Models\Country::with('currency')->find($countryId)?->currency?->code;
            if ($code) {
                $codes[] = strtoupper($code);
            }
        }

        return array_values(array_unique($codes));
    }

    protected function canManage($actor): bool
    {
        return AccessScope::isGlobal($actor) || $actor->hasAnyCapability(['manage_locations']);
    }

    /** @return array{0: ?Venue, 1: ?\App\Models\User, 2: mixed} */
    protected function resolve(Request $request, int $venueId): array
    {
        $actor = $request->user();

        if (! $actor || AccessScope::isProviderScoped($actor)) {
            return [null, null, sendError('You do not have access to operating agreements.', [], 403)];
        }

        $venue = Venue::find($venueId);
        if (! $venue) {
            return [null, null, sendError('Venue not found.', [], 404)];
        }

        $allowed = AccessScope::allowedVenueIds($actor);
        if ($allowed !== null && !in_array((int)$venue->id,array_map('intval',$allowed),true)) return [null,null,sendError('This archive is outside your access.',[],403)];

        return [$venue, $actor, null];
    }
}
