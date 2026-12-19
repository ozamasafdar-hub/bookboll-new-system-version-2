<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Services\NotificationFeedService;
use App\Services\NotificationSweepService;

class NotificationFeedController extends Controller
{
    public function __construct(protected NotificationFeedService $feed) {}

    public function index()
    {
        return $this->feed->feed();
    }

    public function markAllRead()
    {
        return $this->feed->markAllRead();
    }

    /* ── Scheduled reminder sweep ────────────────────────────────────────── */

    public function sweepDue(Request $request, NotificationSweepService $sweep)
    {
        // Older dashboards must never receive recipient contact lists.
        return sendSuccess('Scheduled on server', ['bookings'=>[], 'subscriptions'=>[]]);
    }

    public function sweepSent(Request $request, NotificationSweepService $sweep)
    {
        return sendSuccess('Scheduled on server', ['ok'=>false, 'suppressed'=>true]);
    }
}
