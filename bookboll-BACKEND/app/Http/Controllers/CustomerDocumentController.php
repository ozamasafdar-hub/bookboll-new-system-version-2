<?php

namespace App\Http\Controllers;

use App\Models\{Booking, CustomerDocument, Invoice};
use App\Services\{CustomerDocuments, DocumentDelivery, PaymentDetailService, TransactionRecords};
use App\Support\{AccessScope, MembershipFinancialAccess};
use Illuminate\Http\Request;

class CustomerDocumentController extends Controller
{
    public function __construct(private CustomerDocuments $docs,private DocumentDelivery $delivery) {}

    public function show(int $id,int $until,string $signature,?string $format=null)
    {
        $doc = CustomerDocument::findOrFail($id);
        abort_unless(hash_equals($doc->signature($until),$signature),404);
        if ($until <= now()->timestamp) {
            return response('This link has expired. Open Documents in your Bookboll account or request a new link.',410)
                ->header('Cache-Control','no-store');
        }
        $nonce = bin2hex(random_bytes(16));
        $response = $format==='pdf' ? $this->docs->download($doc) : response()->view('documents.show',[
            'doc'=>$doc,'d'=>$this->docs->display($doc),'notice'=>$this->docs->status($doc),'pdf'=>false,'nonce'=>$nonce,
        ]);
        return $response->withHeaders(['Cache-Control'=>'private, no-store','Referrer-Policy'=>'no-referrer',
            'X-Robots-Tag'=>'noindex, nofollow, noarchive','X-Frame-Options'=>'DENY',
            'Content-Security-Policy'=>"default-src 'none'; style-src 'unsafe-inline'; script-src 'nonce-$nonce'; frame-ancestors 'none'; base-uri 'none'"]);
    }

    public function mine(Request $request)
    {
        if ($request->boolean('archive')) {
            $rows=$this->archive($request)->latest('id')->simplePaginate(15);
            return sendSuccess('Original invoices',['more'=>$rows->hasMorePages(),'items'=>$rows->getCollection()->map(fn($invoice)=>[
                'id'=>$invoice->id,'reference'=>$invoice->invoice_number ?: 'INV-'.$invoice->id,
                'date'=>$invoice->created_at->toDateString(),'title'=>'Booking invoice',
                'subject'=>$invoice->booking?->booking_id,'status'=>$invoice->status==='re_generated'?'Superseded invoice':null,
                'available'=>$this->docs->legacyExists($invoice),
            ])->all()]);
        }
        $rows = CustomerDocument::where('customer_id',$request->user()->id)->latest('id')->simplePaginate(15);
        return sendSuccess('Your documents',['more'=>$rows->hasMorePages(),'items'=>$rows->getCollection()->map(fn($doc)=>[
            'id'=>$doc->id,'title'=>$doc->snapshot['title'],'reference'=>$doc->reference,'date'=>$doc->snapshot['date'],
            'subject'=>$doc->snapshot['subject'],'total'=>$doc->snapshot['total'] ?? null,'url'=>$doc->link(),
            'status'=>$this->docs->status($doc),
        ])->all()]);
    }

    private function archive(Request $request)
    {
        $owner=$request->user()->id;
        return Invoice::where('user_id',$owner)->whereNotNull('path')->whereNull('payment_id')
            ->whereHas('booking',fn($q)=>$q->where('user_id',$owner))->with('booking:id,booking_id');
    }

    public function original(Request $request,int $id)
    {
        $doc=$this->docs->invoice($this->archive($request)->findOrFail($id));
        abort_unless((int)$doc->customer_id===$request->user()->id,403);
        return sendSuccess('Original invoice',['url'=>$doc->link()]);
    }

    public function revoke(Request $request,int $id)
    {
        $doc = CustomerDocument::where('customer_id',$request->user()->id)->findOrFail($id);
        $doc->increment('generation');
        return sendSuccess('Previous links disabled',['url'=>$doc->refresh()->link()]);
    }

    private function action(Request $request,CustomerDocument $doc)
    {
        $input = $request->validate(['action'=>'required|in:link,email,revoke','attach'=>'sometimes|boolean']);
        if ($input['action']==='revoke') {
            $doc->increment('generation');
            $doc->refresh();
        }
        if ($input['action']==='email') {
            $sent=$this->delivery->send($doc,$input['attach'] ?? false);
            abort_unless($sent || config('preview.workspace'),503,'Email could not be sent.');
        }
        return sendSuccess('Document ready',['url'=>$doc->link(),'can_email'=>(bool)$this->delivery->recipient($doc),
            'preview'=>(bool)config('preview.workspace'),'reference'=>$doc->reference]);
    }

    public function booking(Request $request,int $id)
    {
        $booking = Booking::findOrFail($id);
        abort_unless(AccessScope::canReadBooking($request->user(),$booking),403);
        return $this->action($request,$this->docs->invoice($this->docs->issue($booking,false)));
    }

    public function payment(Request $request,int $id,string $kind)
    {
        $payment = app(PaymentDetailService::class)->find($request->user(),$id);
        $refund = null;
        if ($kind==='refund') {
            $request->validate(['refund_id'=>'sometimes|required|integer|min:1']);
            $refund = $request->has('refund_id')
                ? \App\Models\PaymentRefund::where('source_payment_id',$payment->id)->where('portion','>',0)
                    ->findOrFail($request->integer('refund_id'))
                : $payment->paymentRefund;
            abort_unless($refund && $refund->status==='succeeded',404);
            $payment = app(PaymentDetailService::class)->find($request->user(),$refund->source_payment_id);
        }
        return $this->action($request,$this->docs->payment($payment,$refund));
    }

    public function member(Request $request,int $id,int $payment)
    {
        $member = MembershipFinancialAccess::financeQuery($request->user())->findOrFail($id);
        $receipt = $member->payments()->findOrFail($payment);
        abort_unless(app(TransactionRecords::class)->canReadReceipt($request->user(),$receipt,$member),403);
        return $this->action($request,$this->docs->member($receipt));
    }
}
