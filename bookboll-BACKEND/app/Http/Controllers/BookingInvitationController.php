<?php

namespace App\Http\Controllers;

use App\Services\BookingInvitations;
use Illuminate\Http\{JsonResponse, Request};

final class BookingInvitationController extends Controller
{
    private const ORDER = [
        'booking_id' => 'required|integer|min:1',
        'brand_owner' => 'nullable|string|max:100',
    ];

    private const OFFER = self::ORDER + [
        'booking_ids' => 'required|array|list|min:1|max:100',
        'booking_ids.*' => 'required|integer|min:1|distinct',
        'revision' => 'required|string|size:64',
        'grouping' => 'required|in:together,date,booking',
        'approval' => 'required|in:automatic,manual',
        'places' => 'required|integer|min:1|max:2147483647',
        'label' => 'required|string|max:80',
    ];

    public function __construct(private readonly BookingInvitations $invitations) {}

    private function response(array $data): JsonResponse
    {
        return sendSuccess('Private invitation', $data, logActivity: false)
            ->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request): JsonResponse
    {
        return $this->response($this->invitations->index($request->validate(self::ORDER)));
    }

    private function validated(Request $request, array $rules): array
    {
        // No client-provided price, audience, owner, window or access override.
        abort_if(array_diff($request->keys(), array_keys($rules)), 422, 'Unsupported invitation option.');

        return $request->validate($rules);
    }

    public function review(Request $request): JsonResponse
    {
        return $this->response($this->invitations->review($this->validated($request, self::OFFER)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, self::OFFER + ['retry_key' => 'required|uuid']);

        return $this->response(['links' => $this->invitations->create($data)]);
    }

    public function manage(Request $request, int $id, string $action): JsonResponse
    {
        $data = $this->validated($request, [
            'brand_owner' => 'nullable|string|max:100',
            'retry_key' => 'required|uuid',
            'version' => 'required|integer|min:1',
        ]);

        return $this->response(['link' => $this->invitations->manage($id, $action, $data)]);
    }

    public function inspect(Request $request): JsonResponse
    {
        $body = $request->json()->all();
        $data = ! $request->query->count() && array_keys($body) === ['token']
            ? $this->invitations->inspect($body['token']) : null;

        return $data ? $this->response($data)
            : sendError('This invitation is unavailable.', [], 404)->header('Cache-Control', 'private, no-store');
    }
}
