<?php

namespace App\Http\Controllers;

use App\Services\PolicyAgreements;
use Illuminate\Http\Request;

final class PolicyAgreementController extends Controller
{
    public function __invoke(Request $request, PolicyAgreements $policies)
    {
        abort_if($request->attributes->get('business_support_actor'),403);
        $document = $request->is('api/business/*') ? 'provider' : 'customer';
        if ($request->isMethod('post')) {
            $data = $request->validate([
                'accepted'=>'required|accepted',
                'policy_id'=>'required|integer|min:1',
                'subject_id'=>'required|integer|min:1',
                'user_id'=>'required|integer|min:1',
                'locale'=>'required|in:en,ar',
                'surface'=>$document==='provider' ? 'required|in:dashboard' : 'required|in:marketplace,provider_site',
            ]);
            $policies->accept($request,$document,$data);
        }
        return response()->json(['success'=>true,'data'=>$policies->status($request,$document)])
            ->header('Cache-Control','private, no-store');
    }
}
