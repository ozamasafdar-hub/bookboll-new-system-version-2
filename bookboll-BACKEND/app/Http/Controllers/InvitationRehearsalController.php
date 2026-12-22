<?php

namespace App\Http\Controllers;

use App\Services\InvitationRehearsals;
use Illuminate\Http\{JsonResponse, Request};

final class InvitationRehearsalController extends Controller
{
    public function __invoke(Request $request, InvitationRehearsals $sandbox, string $operation): JsonResponse
    {
        $rules = $operation === 'offer'
            ? ['booking_id' => 'required|integer|min:1']
            : ['offer' => 'required|string|regex:/^[1-9][0-9]{0,17}\.[a-f0-9]{64}$/D'];
        if ($operation === 'pay') {
            $rules += ['accepted' => 'required|accepted', 'amount_minor' => 'required|integer|in:5000', 'currency' => 'required|in:QAR'];
        }
        abort_if($request->query->count() || array_diff($request->keys(), array_keys($rules)), 422);
        $data = $request->validate($rules);
        $result = $operation === 'offer'
            ? $sandbox->offer((int) $data['booking_id'])
            : $sandbox->checkout($data['offer'], $operation === 'pay');

        return response()->json(['success' => true, 'data' => $result])->header('Cache-Control', 'private, no-store');
    }
}
