<?php
namespace App\Http\Controllers;

use App\Services\WhatsappService;
use App\Services\NotificationTemplateService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class WhatsappController extends Controller
{
    public function __construct(protected WhatsappService $whatsappService)
    {}

    public function send(Request $request)
    {
        $data = $request->validate([
            'event_key' => ['required', 'string', Rule::in(NotificationTemplateService::deliveryEvents())],
            'action'     => 'nullable|in:send_text,send_template',
            'to'         => 'required|string',
            'text'       => 'nullable|string',
            'bodyText'   => 'nullable|string',
            'template'   => 'nullable|array',
            'variables'  => 'nullable|array',
            'ownerId'    => 'nullable',
        ]);

        // Legacy dashboards cannot supply arbitrary contacts, amounts or action links.
        abort(410, 'Notifications are now sent automatically. Refresh the dashboard.');
    }

    public function ownerPhone(Request $request)
    {
        abort(410, 'Recipients are now resolved on the server.');
    }
}
