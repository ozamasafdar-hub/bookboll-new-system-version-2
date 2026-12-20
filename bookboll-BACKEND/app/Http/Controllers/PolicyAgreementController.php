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
                'locale'=>'required|in:en',
                'surface'=>$document==='provider' ? 'required|in:dashboard' : 'required|in:marketplace,provider_site',
            ]);
            $policies->accept($request,$document,$data);
        }
        $status = $request->isMethod('get') && $request->has('copy')
            ? $policies->copy($request,$document,$request->integer('copy'))
            : $policies->status($request,$document,$request->isMethod('get') && $request->boolean('check'));
        return response()->json(['success'=>true,'data'=>$status])
            ->header('Cache-Control','private, no-store');
    }
}
