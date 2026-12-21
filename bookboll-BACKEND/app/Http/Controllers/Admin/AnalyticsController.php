<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{ClassProgram, HostedGame, ProviderMember};
use App\Services\AdminAnalyticsService;
use App\Services\{BookingService, CustomerService, PaymentReportService};
use App\Support\{AccessScope, BusinessSupport, Capabilities as C, EventAccessScope, MembershipListingPolicy};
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

    /** All-time counts only. Keep the heavier cached financial reports independent of the activity cards. */
    public function home(Request $request)
    {
        $actor = $request->user();
        $section = $request->validate(['section' => 'required|in:activity,payments,fees'])['section'];
        $counts = [];
        if ($section !== 'activity') {
            abort_unless($actor->hasCapability(C::ACCEPT_PAYMENTS) && $actor->hasCapability(C::VIEW_PAYMENTS), 403);
            $platform = AccessScope::isPlatform($actor);
            abort_if($section === 'fees' && (!$platform || BusinessSupport::session()), 403);
            // Match the unfiltered PaymentAnalytics query and its permission-scoped cache.
            // Count grouped customer receipts rather than adding their currency amounts.
            $report = $request->duplicate([
                'scope' => 'all', 'report_version' => '2',
                'presentation' => $section === 'fees' ? 'fees' : ($platform ? 'receipts' : 'payments'),
            ], []);
            $data = app(PaymentReportService::class)->dashboard($report, analyticsOnly: true)->getData(true)['data'];
            $counts[$section] = $section === 'fees'
                ? array_sum(array_column($data['summary'], 'fee_records'))
                : array_sum(array_map(
                    static fn ($currency) => $currency['outcomes']['paid']['count'] ?? 0,
                    $data['customer_payment_outcomes']
                ));
        } else {
            if ($actor->hasCapability(C::VIEW_BOOKINGS)) {
                // Preserve the same historical seller and fulfilment scope as the Bookings tab.
                $report = $request->duplicate(['with_activity' => 1, 'activity_summary' => 1, 'per_page' => 1], []);
                $counts['activity'] = app(BookingService::class)->dashboard($report)->getData(true)['data']['activity']['active'];
            }
            if ($actor->hasCapability(C::MANAGE_CUSTOMERS) && $actor->hasCapability(C::VIEW_CUSTOMERS)) {
                $counts['customers'] = app(CustomerService::class)->directoryCount($request->duplicate([], []));
            }
            if ($actor->hasCapability(C::VIEW_SUBSCRIPTIONS)) {
                $programs = MembershipListingPolicy::scope(ClassProgram::query(), $actor)
                    ->when(AccessScope::pinnedProgramIds($actor), fn ($q, $ids) => $q->whereIn('id', $ids));
                $counts['programs'] = ProviderMember::whereIn('program_id', $programs->select('id'))->count();
            }
            if (AccessScope::isPlatform($actor) && !BusinessSupport::session() && $actor->hasCapability(C::VIEW_EVENTS)) {
                $counts['events'] = EventAccessScope::apply(HostedGame::query(), $actor)->count();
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
