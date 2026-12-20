<?php

namespace App\Services;

use App\Models\{Booking, CustomerDocument, Invoice, MembershipCollection, Payment, PaymentRefund, ProviderMember, ProviderMemberPayment};
use App\Support\{BookingDate, BookingPaymentSync, CustomerServiceTerms, Money, SaleTax};
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\{DB, Storage};
use Illuminate\Support\Str;

final class CustomerDocuments
{
    // A claimed walk-in keeps its original financial facts. Old links stop working.
    public function claim(Booking $booking, int $prior): void
    {
        $payments = $booking->payments()->select('id');
        foreach (['invoice'=>$booking->invoices()->select('id'),'payment'=>$payments,
            'refund'=>PaymentRefund::whereIn('source_payment_id',$payments)->select('id')] as $kind=>$sources) {
            CustomerDocument::where('customer_id',$prior)->where('kind',$kind)->whereIn('source_id',$sources)
                ->update(['customer_id'=>$booking->user_id,'generation'=>DB::raw('generation + 1')]);
        }
    }

    private function record(string $kind, int $id, ?int $owner, string $reference, array $data): CustomerDocument
    {
        return CustomerDocument::firstOrCreate(['kind'=>$kind,'source_id'=>$id],[
            'customer_id'=>$owner,'reference'=>$reference,'snapshot'=>$data+['version'=>1],
        ]);
    }

    private function amount($amount, string $currency): string
    {
        return $this->minor(Money::toMinor($amount ?? 0,$currency),$currency);
    }

    private function minor(int $minor, string $currency): string
    {
        return $currency.' '.number_format(Money::toMajor($minor,$currency),Money::exponent($currency));
    }

    private function method(?string $method): string
    {
        return match ($method) {
            'account_credit','booking_credit','bookboll_credit'=>'Bookboll credit',
            'stripe','online'=>'Online payment',
            default=>Str::headline($method ?: 'Payment'),
        };
    }

    public function issue(Booking $booking, bool $replace=true): Invoice
    {
        return DB::transaction(function () use ($booking,$replace) {
            $b = Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();
            $b->load('listing','venue','user','addOns');
            $previous = $b->invoices()->whereNull('payment_id')->latest('id')->first();
            if (!$replace && $previous && ($previous->document || $this->legacyExists($previous))) return $previous;
            $currency = strtoupper($b->currency ?: Booking::currencyForVenue($b->venue_id));
            $subtotal = Money::toMinor($b->subtotal ?? $b->total_price,$currency);
            $total = Money::toMinor($b->total_price ?? 0,$currency);
            $extras = [];
            foreach ($b->addOns as $extra) {
                $price = Money::toMinor($extra->price ?? 0,$currency);
                $subtotal -= $price;
                $extras[] = [$extra->name ?: 'Add-on',$this->minor($price,$currency)];
            }
            $items = [[$b->listing?->name ?: 'Booking',$this->minor($subtotal,$currency)],...$extras];
            $snapshot = $b->payment_breakdown['tax'] ?? $b->financial_context['tax'] ?? null;
            $tax = ($snapshot['total_minor'] ?? null) === $total ? SaleTax::slice($snapshot, $currency, $total) : null;
            $added = $tax ? $snapshot['added_minor'] : 0;
            $difference = $total - $added - Money::toMinor($b->subtotal ?? $b->total_price,$currency);
            if ($difference) $items[] = [$difference < 0 ? (isset($b->loyalty_policy['provider_rule_id']) ? 'Provider rewards' : 'Discount') : 'Adjustment',$this->minor($difference,$currency)];
            if ($added) $items[] = ['Tax added',$this->minor($added,$currency)];
            $paid = Money::toMinor(BookingPaymentSync::collected($b),$currency);
            $payments = $b->payments()->whereIn('type',BookingPaymentSync::CUSTOMER_TYPES)
                ->whereIn('status',['paid','refunded'])->orderBy('id')->get()->map(fn($p)=>[
                    $this->method($p->method).' · '.BookingDate::labelOrUnknown($p->paid_at ?? $p->date)
                        .($p->status==='refunded'?' · Refunded':''),
                    $this->amount($p->amount,$p->currency ?: $currency),
                ])->all();
            $number = generateInvoiceId();
            if ($previous) $previous->update(['status'=>'re_generated']);
            $invoice = $b->invoices()->create(['user_id'=>$b->user_id,'status'=>'generated','invoice_number'=>$number]);
            $this->record('invoice',$invoice->id,$b->user_id,$number,[
                'title'=>'Booking invoice','date'=>now()->toDateString(),'name'=>$b->user?->name,
                'email'=>$b->user?->email,'business'=>$b->financial_context['business_name'] ?? $b->venue?->name,
                'subject'=>$b->listing?->name,'booking'=>$b->booking_id,
                'status'=>$b->status,'payment_status'=>$b->payment_status,
                ...($tax ? ['tax'=>$tax] : []),
                'items'=>$items,'payments'=>$payments,'total'=>$this->minor($total,$currency),
                'details'=>['Venue'=>$b->venue?->name,'Booking'=>$b->booking_id,
                    'Date'=>BookingDate::labelOrUnknown($b->date),'Time'=>BookingDate::rangeOrUnknown($b->start_time,$b->end_time),
                    'Payment status'=>Str::headline($b->payment_status ?: 'pending'),
                    'Cancellation'=>$b->status==='cancelled' ? null : CustomerServiceTerms::booking($b),
                    'Paid at issue'=>$this->minor($paid,$currency),
                    'Balance at issue'=>$b->status==='cancelled' ? null : $this->minor(max(0,$total-$paid),$currency)],
            ]);
            app(BookingPaymentSync::class)->markInvoiced($b);
            $booking->unsetRelation('latestInvoice');
            return $invoice;
        },3);
    }

    public function legacyExists(Invoice $invoice): bool
    {
        $path = $invoice->path;
        return $path && preg_match('~^invoices/[a-zA-Z0-9_.-]+\.pdf$~D',$path)
            && Storage::disk('public')->exists($path) && Storage::disk('public')->size($path)>0;
    }

    public function invoice(Invoice $invoice): CustomerDocument
    {
        if ($invoice->document) return $invoice->document;
        // Old rows lack immutable item details. Never reconstruct the original from today's prices.
        abort_unless($this->legacyExists($invoice),404,'Original invoice is unavailable.');
        return $this->record('invoice',$invoice->id,$invoice->user_id,$invoice->invoice_number ?: 'INV-'.$invoice->id,[
            'title'=>'Booking invoice','legacy'=>$invoice->path,'date'=>$invoice->created_at->toDateString(),
            'email'=>$invoice->user?->email,'subject'=>'Original invoice','details'=>[],
        ]);
    }

    public function eligible(Payment $p): bool
    {
        return in_array($p->status,['paid','refunded'],true) && (float)$p->amount > 0
            && in_array($p->type,BookingPaymentSync::CUSTOMER_TYPES,true)
            && ($p->booking_id || $p->subscription_id || in_array($p->source_type,['membership','event_join'],true));
    }

    public function payment(Payment $p, ?PaymentRefund $refund=null): CustomerDocument
    {
        $kind = $refund ? 'refund' : 'payment';
        $id = $refund?->id ?? $p->id;
        if ($refund) abort_unless($refund->status==='succeeded' && (int)$refund->source_payment_id===$p->id,404);
        else abort_unless($this->eligible($p),404);
        if ($existing = CustomerDocument::where(['kind'=>$kind,'source_id'=>$id])->first()) return $existing;
        $ctx = $p->financial_context ?? [];
        $b = $p->booking;
        $member = $p->source_type==='membership' || $p->subscription_id;
        $owner = $member && array_key_exists('customer_id',$ctx) ? $ctx['customer_id'] : ($b?->user_id ?? $p->user_id);
        $user = $b?->user ?? ($owner && $owner==$p->user_id ? $p->user : null);
        $currency = strtoupper($p->currency ?: $b?->currency ?: $ctx['currency'] ?? '');
        $ref = 'PAY-'.str_pad($p->id,6,'0',STR_PAD_LEFT);
        $details = ['Booking'=>$b?->booking_id,'Venue'=>$b?->venue?->name ?? $ctx['venue_name'] ?? null,
            'Date'=>$b ? BookingDate::labelOrUnknown($b->date) : null,
            'Time'=>$b ? BookingDate::rangeOrUnknown($b->start_time,$b->end_time) : null,
            'Payment method'=>$this->method($p->method)];
        if (!$refund && $b && $b->status !== 'cancelled') $details['Cancellation'] = CustomerServiceTerms::booking($b, true);
        if (!$refund && $p->source_type === 'event_join' && isset($ctx['leaving_terms'])) {
            $details['Cancellation'] = $ctx['leaving_terms'].' If the host or Bookboll cancels, online payments including deposits are refundable.';
        }
        if ($sale = RewardSettlement::forPayment($p)) {
            foreach (['original'=>'Original price','promo'=>'Promotion','discount'=>'Provider rewards','added_tax'=>'Tax added','net'=>'Discounted sale','credit'=>'Bookboll credit','card'=>'Card payment'] as $key=>$label) {
                if ($sale[$key]) $details[$label]=$this->minor($sale[$key],$currency);
            }
        }
        if (!$refund && $p->source_type==='event_join' && !empty($ctx['arrival_due_minor'])) {
            $details['Due on arrival at issue']=$this->minor((int)$ctx['arrival_due_minor'],$currency);
        }
        if (!$refund && $p->source_type==='membership' && !empty($ctx['member_id'])) {
            $order=MembershipCollection::where('payment_id',$p->id)->where('member_id',$ctx['member_id'])->first();
            $enrolment = ProviderMember::find($ctx['member_id']);
            $details['Cancellation'] = CustomerServiceTerms::membership($enrolment, $order);
            if ($order) {
                $parts=ProviderMemberPayment::where('member_id',$order->member_id)
                    ->where('collection_reference',$order->reference)
                    ->where('method',$p->method==='account_credit'?'account_credit':'stripe')->get();
                $charges=$enrolment?->charges()->whereIn('id',$parts->pluck('charge_id'))->get()->keyBy('id');
                foreach ($parts as $i=>$part) {
                    $charge=$charges[$part->charge_id] ?? null;
                    if ($charge) $details['Period '.($i+1).' · '.substr($charge->period_start,0,10)]=$this->amount($part->amount,$currency);
                }
            }
        }
        if ($refund) {
            $details['Original payment']=$ref;
            $details += $this->destination($refund);
        }
        $subject = $ctx['event_title'] ?? $ctx['membership_title'] ?? $b?->listing?->name
            ?? $p->subscription?->program?->name ?? $ctx['listing_name'] ?? ($member?'Membership':'Event admission');
        $tax = $this->receiptTax($p, $refund);
        return $this->record($kind,$id,$owner,$refund?'REF-'.$id:$ref,[
            ...($tax ? ['tax'=>$tax] : []),
            'title'=>$refund?'Refund receipt':($member?'Membership receipt':($b?'Booking receipt':'Event receipt')),
            'subject'=>$subject,'name'=>$user?->name ?? $ctx['member_name'] ?? null,
            'email'=>$user?->email ?? $ctx['member_email'] ?? null,
            'business'=>$ctx['business_name'] ?? $b?->venue?->name,'details'=>$details,
            'date'=>($refund?->synced_at ?? $refund?->updated_at ?? $p->paid_at ?? $p->date ?? $p->created_at)->toDateString(),
            'total'=>$refund?$this->minor($refund->amount_minor,$refund->currency):$this->amount($p->amount,$currency),
        ]);
    }

    public function member(ProviderMemberPayment $r): CustomerDocument
    {
        if ($existing = CustomerDocument::where(['kind'=>'member','source_id'=>$r->id])->first()) return $existing;
        $member = ProviderMember::findOrFail($r->member_id);
        $period = $member->charges()->find($r->charge_id);
        $order = $r->collection_reference ? MembershipCollection::where('reference',$r->collection_reference)
            ->where('member_id',$member->id)->first() : null;
        $discount = $order ? (int)DB::table('provider_reward_sales')->where('kind','memberships')->where('source_id',$order->id)->value('discount_minor') : 0;
        $tax = null;
        if (isset($order->terms['tax'])) {
            $offset = ProviderMemberPayment::where('member_id',$r->member_id)->where('collection_reference',$r->collection_reference)
                ->where('id','<',$r->id)->sum('amount');
            $tax = SaleTax::slice($order->terms['tax'], $member->currency, Money::toMinor($r->amount,$member->currency), Money::toMinor($offset,$member->currency));
        }
        return $this->record('member',$r->id,$order?->customer_id,'MEM-'.$r->id,[
            ...($tax ? ['tax'=>$tax] : []),
            'title'=>'Membership receipt','date'=>substr((string)$r->paid_on,0,10),
            'business'=>$member->program?->venue?->name,'subject'=>$member->program?->name,
            'name'=>$member->name,'email'=>$member->email,'total'=>$this->amount($r->amount,$member->currency),
            'details'=>['Payment method'=>$this->method($r->method),
                'Cancellation'=>CustomerServiceTerms::membership($member, $order),
                'Provider rewards on order'=>$discount ? $this->minor($discount,$member->currency) : null,
                'Discounted order total'=>$discount ? $this->minor($order->amount_minor,$member->currency) : null,
                'Period'=>$period ? substr($period->period_start,0,10).($period->period_end?' – '.substr($period->period_end,0,10):'') : null],
        ]);
    }

    public function status(CustomerDocument $doc): ?string
    {
        if ($doc->kind==='invoice' && Invoice::whereKey($doc->source_id)->value('status')==='re_generated') return 'Superseded invoice';
        if ($doc->kind==='member') {
            $row = ProviderMemberPayment::find($doc->source_id);
            if ($row?->voided_at) return 'Voided on '.$row->voided_at->toDateString();
            if ($row?->reversed_amount>0) return 'Reversal recorded';
        }
        if ($doc->kind==='payment') {
            $payment = Payment::find($doc->source_id);
            if ($payment?->status==='refunded' || $payment?->paymentRefund?->status==='succeeded') return 'Refund recorded';
            if ($payment?->status!=='paid') return 'Payment no longer active';
        }
        return null;
    }

    private function destination(PaymentRefund $refund): array
    {
        return match (\App\Support\PaymentActionEvidence::refund($refund)['decision_state']) {
            'awaiting_decision' => ['Refund method'=>'Choose in My Wallet'],
            'credit_accepted' => ['Returned to'=>'Bookboll credit'],
            'card_returned' => ['Returned to'=>'Original payment method'],
            'card_and_credit' => ['Returned to'=>'Original payment method and Bookboll credit'],
            'card_requested','card_processing' => ['Refund status'=>'Card refund in progress'],
            'card_failed','needs_review' => ['Refund status'=>'Check My Wallet'],
            default => ['Returned to'=>$refund->delivery_method === 'bookboll_credit' ? 'Bookboll credit' : 'Original payment method'],
        };
    }

    private function receiptTax(Payment $payment, ?PaymentRefund $refund): ?array
    {
        if (!$refund) return SaleTax::payment($payment);
        if ($refund->portion) return $refund->credit_context['partial']['tax'] ?? null;
        $payments = Payment::whereIn('id', $refund->payment_ids ?: [$payment->id])->with('booking')->get();
        $tax = SaleTax::receipts($payments);
        return $tax && $tax['total_minor'] === (int)$refund->amount_minor && $tax['currency'] === $refund->currency ? $tax : null;
    }

    // Existing links keep their issued amounts. Supplement only from matching recorded checkout facts.
    public function display(CustomerDocument $doc): array
    {
        $data = $doc->snapshot;
        if ($doc->kind === 'refund' && ($refund = PaymentRefund::find($doc->source_id)) && isset($refund->credit_context['decision'])) {
            unset($data['details']['Returned to'], $data['details']['Refund method'], $data['details']['Refund status']);
            $data['details'] += $this->destination($refund);
        }
        if (isset($data['tax']) || isset($data['legacy'])) return $data;
        $tax = null;
        if ($doc->kind === 'invoice') {
            $booking = Invoice::find($doc->source_id)?->booking;
            $snapshot = $booking?->payment_breakdown['tax'] ?? null;
            if ($snapshot && $booking->currency) $tax = SaleTax::slice($snapshot, $booking->currency, $snapshot['total_minor']);
        } elseif (in_array($doc->kind, ['payment','refund'], true)) {
            $refund = $doc->kind === 'refund' ? PaymentRefund::find($doc->source_id) : null;
            $payment = Payment::find($doc->kind === 'refund' ? $refund?->source_payment_id : $doc->source_id);
            if ($payment) $tax = $this->receiptTax($payment, $refund);
        }
        if (!$tax || ($data['total'] ?? '') !== $this->minor($tax['total_minor'],$tax['currency'])) return $data;
        $data['tax'] = $tax;
        if ($doc->kind === 'invoice' && !empty($snapshot['added_minor']) && !empty($data['items'])) {
            // Older invoices netted discounts and exclusive tax into one line.
            $discount = array_sum(array_column($snapshot['lines'] ?? [], 'discount_minor'));
            $added = $snapshot['added_minor'];
            $index = array_key_last($data['items']);
            [$label,$value] = $data['items'][$index];
            $match = in_array($label,['Provider rewards','Discount','Adjustment'],true)
                && $value === $this->minor($added-$discount,$tax['currency']);
            if ($match || $added === $discount) {
                if ($match) array_pop($data['items']);
                if ($discount) $data['items'][] = [$label === 'Provider rewards' ? $label : 'Discount',$this->minor(-$discount,$tax['currency'])];
                $data['items'][] = ['Tax added',$this->minor($added,$tax['currency'])];
            }
        }
        if ($doc->kind === 'payment' && isset($data['details']['Original price']) && ($sale = RewardSettlement::forPayment($payment))
            && !empty($sale['added_tax']) && $data['details']['Original price'] === $this->minor($sale['original']+$sale['added_tax'],$tax['currency'])) {
            $data['details']['Original price'] = $this->minor($sale['original'],$tax['currency']);
            $data['details']['Tax added'] = $this->minor($sale['added_tax'],$tax['currency']);
        }
        return $data;
    }

    public function bytes(CustomerDocument $doc): string
    {
        if (isset($doc->snapshot['legacy'])) {
            $invoice = Invoice::findOrFail($doc->source_id);
            abort_unless($this->legacyExists($invoice) && $invoice->path===$doc->snapshot['legacy'],404);
            return Storage::disk('public')->get($invoice->path);
        }
        return Pdf::loadView('documents.show',['doc'=>$doc,'d'=>$this->display($doc),'notice'=>$this->status($doc),'pdf'=>true])->output();
    }

    public function download(CustomerDocument $doc)
    {
        return response($this->bytes($doc),200,['Content-Type'=>'application/pdf','Cache-Control'=>'private, no-store',
            'Content-Disposition'=>'attachment; filename="'.Str::slug($doc->reference).'.pdf"']);
    }
}
