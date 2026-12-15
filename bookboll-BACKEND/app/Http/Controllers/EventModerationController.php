<?php

namespace App\Http\Controllers;

use App\Services\EventModerationService;
use Illuminate\Http\Request;

class EventModerationController extends Controller
{
    public function __construct(protected EventModerationService $service)
    {}

    public function dashboard(Request $request)
    {
        return $this->service->dashboard($request);
    }

    public function flag(Request $request, string $id)
    {
        return $this->service->flag($request, $id);
    }

    public function cancellationPreview(Request $request, string $id)
    {
        return sendSuccess('Cancellation estimate', app(\App\Services\EventCancellation::class)->preview($request->user(), $id));
    }

    public function remove(Request $request, string $id)
    {
        return $this->service->remove($request, $id);
    }

    public function restore(Request $request, string $id)
    {
        return $this->service->restore($request, $id);
    }
}
