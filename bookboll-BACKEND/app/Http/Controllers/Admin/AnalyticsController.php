<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{ClassProgram, HostedGame, ProviderMember};
use App\Services\AdminAnalyticsService;
use App\Services\{BookingService, PaymentReportService};
use App\Support\{AccessScope, BusinessSupport, Capabilities as C, EventAccessScope, MembershipListingPolicy, PlatformFeeRevenue};
use Illuminate\Http\Request;

/**
 * The analytics dashboard's dataset. Returns raw collections — the page owns the
 * KPI and chart maths.
 */
class AnalyticsController extends Controller
{
    public function __construct(protected AdminAnalyticsService $analytics)
    {}

    public function programs(Request $request, \App\Services\ProgramActivityReport $report)
    {
        $section = $request->validate(['section'=>'sometimes|in:programs,events'])['section'] ?? null;
        return sendSuccess('Membership and event activity', $report->forUser($request->user(), $section));
    }

    public function index(Request $request)
    {
        return $this->analytics->index($request);
    }

    /** Home cards share the date basis and access scope of their individual reports. */
    public function home(Request $request)
    {
        $actor = $request->user();
        $input = $request->validate([
            'section' => 'required|in:activity,payments,fees',
            'from_date' => 'required_with:to_date|date_format:Y-m-d',
            'to_date' => 'required_with:from_date|date_format:Y-m-d|after_or_equal:from_date',
        ]);
        $section = $input['section'];
        $dates = isset($input['from_date']) ? [$input['from_date'], $input['to_date']] : null;
        $counts = [];
        if ($section !== 'activity') {
            abort_unless($actor->hasCapability(C::ACCEPT_PAYMENTS) && $actor->hasCapability(C::VIEW_PAYMENTS), 403);
            $platform = AccessScope::isPlatform($actor);
            if ($section === 'fees') {
                // Match the full fee report. Aggregate-only roles cannot access platform earnings.
                abort_unless(PlatformFeeRevenue::allowed($actor), 403);
            }
            $report = $request->duplicate([
                'scope' => 'all', 'report_version' => '2',
                'presentation' => $section === 'fees' ? 'fees' : ($platform ? 'receipts' : 'payments'),
            ] + ($dates ? ['from_date' => $dates[0], 'to_date' => $dates[1]] : []), []);
            $data = app(PaymentReportService::class)->dashboard($report, analyticsOnly: true)->getData(true)['data'];
            if ($section === 'fees') {
                $counts['platform_fees_aud'] = $data['platform_fees_aud'] ?? null;
            } else {
                $counts['payments'] = array_sum(array_map(
                    static fn ($currency) => $currency['outcomes']['paid']['count'] ?? 0,
                    $data['customer_payment_outcomes']
                ));
            }
        } else {
            $report = $request->duplicate($dates ? ['date_from' => $dates[0], 'date_to' => $dates[1]] : [], []);
            $counts = app(BookingService::class)->homeActivity($report);
            if ($actor->hasCapability(C::VIEW_SUBSCRIPTIONS)) {
                $programs = MembershipListingPolicy::scope(ClassProgram::query(), $actor)
                    ->when(AccessScope::pinnedProgramIds($actor), fn ($q, $ids) => $q->whereIn('id', $ids));
                $counts['programs'] = ProviderMember::whereIn('program_id', $programs->select('id'))
                    ->when($dates, fn ($q) => $q->whereBetween('starts_on', $dates))->count();
            }
            if (AccessScope::isPlatform($actor) && !BusinessSupport::session() && $actor->hasCapability(C::VIEW_EVENTS)) {
                $counts['events'] = EventAccessScope::apply(HostedGame::query(), $actor)
                    ->when($dates, fn ($q) => $q->whereBetween('game_date', $dates))->count();
            }
        }

        return sendSuccess('Dashboard totals', $counts)->header('Cache-Control', 'private, no-store');
    }

    /**
     * Server-computed totals with an explicit coverage statement.
     *
     * Separate from index() on purpose: that endpoint's raw arrays stay exactly
     * as they are for existing consumers, and this is what the finance-shaped
     * cards read instead of adding up a truncated page in the browser.
     */
    public function aggregates(Request $request)
    {
        return app(\App\Services\AnalyticsAggregateService::class)->aggregates($request);
    }
}
