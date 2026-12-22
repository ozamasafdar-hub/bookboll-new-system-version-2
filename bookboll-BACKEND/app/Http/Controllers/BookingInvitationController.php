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

    public function __construct(private readonly BookingInvitations $invitations) {}

    private function response(array $data): JsonResponse
    {
        return sendSuccess('Private invitation', $data, logActivity: false)
            ->header('Cache-Control', 'private, no-store');
    }

    private function validated(Request $request, array $rules): array
    {
        // No client-provided price, audience, owner, window or access override.
        abort_if(array_diff($request->keys(), array_keys($rules)), 422, 'Unsupported invitation option.');

        return $request->validate($rules);
    }

    public function free(Request $request): JsonResponse
    {
        $data = $this->validated($request, self::ORDER);

        return $this->response(['link' => $this->invitations->free($data)]);
    }

    public function paidDraft(Request $request): JsonResponse
    {
        $data = $this->validated($request, self::ORDER + ['paid_places' => 'required|integer|min:1|max:2147483647']);

        return $this->response(\Illuminate\Support\Arr::only($this->invitations->free($data), ['paid_places', 'test_checkout']));
    }

    public function join(Request $request): JsonResponse
    {
        return $this->response($this->invitations->join($this->credential($request)));
    }

    public function status(Request $request): JsonResponse
    {
        return $this->response($this->invitations->status($this->credential($request)));
    }

    private function credential(Request $request): string
    {
        abort_if($request->query->count(), 422);

        return $this->validated($request, ['token' => 'required|string|size:64|regex:/^[a-f0-9]+$/D'])['token'];
    }

    public function roster(Request $request): JsonResponse
    {
        return $this->response($this->invitations->roster($this->validated($request, self::ORDER)));
    }

    public function leave(Request $request): JsonResponse
    {
        abort_if($request->query->count(), 422);
        $data = $this->validated($request, ['visit_id' => 'required|uuid']);

        return $this->response($this->invitations->leave($data['visit_id']));
    }

    public function joined(): JsonResponse
    {
        return $this->response(['visits' => $this->invitations->joined()]);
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

        if (isset($data['windows'])) {
            return $this->response($data);
        }

        return response()->json([
            'success' => false, 'code' => 404, 'message' => 'This invitation is unavailable.',
            'data' => ['reason' => $data['status'] ?? 'unavailable'],
        ], 404)->header('Cache-Control', 'private, no-store');
    }
}
