<?php

namespace App\Services;

use App\Models\{BusinessWalletEntry,BookbollTreasuryEntry,BookbollTreasuryAccount,PaymentRefund};
use App\Support\{AccessScope,Capabilities as C,Money,PaymentReference,PaymentReportTotals,ReceiptRefundEvidence};
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\{Cache,Crypt,DB};

/** Project the same scoped, sorted checkout groups used by the dashboard. */
final class PaymentExport extends ReportAccess
{
    public const DEFAULTS = ['reference','date','bookings','membership','method','status','currency','amount','paid','provider','refunded','allocation','recipient','refund_id','delivery'];
    public const NUMBERS = ['amount','paid','provider','pending','commission','gateway','net','fx','refund_fee','card','credit','returned','remaining','refunded','decision','base','tax','tax_returned','tax_net'];
    private array $batch = [];
    public bool $stage = false;

    /** Large reports reuse the sorted groups. Recheck the full scope before releasing a file. */
    public function stagePages($query,string $key,int $size,$expires): void
    {
        foreach ($query->chunk($size) as $n=>$page) {
            $sources = [];
            foreach ($page as $id=>$info) {
                $parent = $info['parent'] ?? $id;
                $sources[$parent] = $this->batch[$parent];
            }
            $data = Crypt::encrypt([$page->all(),$sources]);
            abort_unless(Cache::put("$key:source:$n",$data,$expires),503);
        }
        $this->batch=[];
    }

    public function page(string $key,int $n)
    {
        $data = Cache::get("$key:source:$n");
        abort_unless($data,410,'Export expired. Start again.');
        [$rows,$sources] = Crypt::decrypt($data);
        foreach ($sources as $id=>$source) $this->batch[$id] = unserialize(gzuncompress($source),['allowed_classes'=>false]);
        return collect($rows);
    }

    public function groups(): array
    {
        $u = auth()->user();
        $groups = ['Payment'=>['reference'=>'Payment reference','payments'=>'Payment IDs','checkout'=>'Checkout reference',
            'date'=>'Payment date','created'=>'Record created (UTC)','method'=>'Payment method','status'=>'Payment status',
            'channel'=>'Sales channel','creator'=>'Created by','source'=>'Payment for','collection'=>'Collection type',
            'seller'=>'Seller','currency'=>'Currency']];
        if ($this->internal()) $groups['Payment'] += ['charge'=>'Gateway charge ID','intent'=>'Payment intent ID'];
        if ($this->layout==='refunds') {
            $groups['Refunds'] = ['refund_id'=>'Refund ID','delivery'=>'Refund route','amount'=>'Refund amount',
                'portion'=>'Refund portion','refund_date'=>'Refund recorded (UTC)'];
        } elseif ($this->layout!=='payments') {
            $groups['Allocation'] = ['allocation'=>'Allocation ID','record'=>'Allocation record','category'=>'Allocation type',
                'recipient'=>'Recipient','rate'=>'Fee rate (%)','rule'=>'Fee rule','amount'=>'Allocation amount'];
        } else {
            $groups['Amounts'] = ['amount'=>'Payment amount','paid'=>'Collected after refunds','card'=>'Card payment',
                'credit'=>'Bookboll credit used','provider'=>'Provider share','pending'=>'Provider pending',
                'commission'=>'Bookboll fees','gateway'=>'Gateway cost','payer'=>'Gateway fee payer',
                'fx'=>'Exchange adjustment (settlement currency)','refund_fee'=>'Refund fee (settlement currency)','settlement'=>'Settlement currency'];
            if ($this->internal()) $groups['Amounts']['net']='Bookboll net earnings';
            $groups['Refunds'] = ['returned'=>'Returned to card','remaining'=>'Remaining refund credit',
                'decision'=>'Awaiting customer choice','refunded'=>'Total refunded','refund_for'=>'Refund origin'];
            $groups['Price and discounts'] = ['promo'=>'Promo code','discount_type'=>'Discount type',
                'sale'=>'Discounted sale reference','original'=>'Original price per sale','discount'=>'Promotion per sale',
                'loyalty'=>'Loyalty discount per sale','discounted'=>'Discounted total per sale',
                'base'=>'Excluding tax','tax'=>'Provider tax collected','tax_returned'=>'Provider tax refunded','tax_net'=>'Net provider tax'];
        }
        if ($this->contacts()) $groups['Customer'] = ['customer'=>'Customer name','customer_id'=>'Customer ID','email'=>'Email','phone'=>'Phone'];
        $groups['Related records'] = ['bookings'=>'Booking references','booking_id'=>'Booking IDs','booking_status'=>'Booking status',
            'membership'=>'Membership','member_id'=>'Member ID','subscription'=>'Subscription ID','program'=>'Membership ID',
            'event'=>'Event IDs','venue'=>'Venue','listing'=>'Listing','service'=>'Service date and time','zone'=>'Time zone',
            'resources'=>'Resources','extras'=>'Add-ons'];
        $whole = AccessScope::isPlatform($u) ? AccessScope::isGlobal($u) :
            (!AccessScope::pinnedVenueIds($u) && !AccessScope::pinnedListingIds($u) && !AccessScope::pinnedProgramIds($u));
        if ($whole && $u->hasCapability(C::VIEW_WALLET)) {
            $groups['Wallets'] = ['wallet'=>'Provider wallet IDs','entries'=>'Provider wallet entry IDs'];
            if ($this->internal()) $groups['Wallets'] += ['treasury'=>'Bookboll balance IDs','treasury_entries'=>'Bookboll balance entry IDs','treasury_refs'=>'Bookboll transaction references'];
        }
        return $groups;
    }

    private function parts(array $entry): array
    {
        return $entry['allocations'] ?? (isset($entry['bookings']) ? array_merge(...array_column($entry['bookings'],'allocations')) : [$entry]);
    }

    private function sources(array $parts): array
    {
        return collect($parts)->flatMap(fn($part)=>($part['source_receipt_ids'] ?? []) ?: [PaymentReference::sourceId($part)])
            ->filter(fn($id)=>ctype_digit((string)$id))->map(fn($id)=>(int)$id)->unique()->values()->all();
    }

    public function query(array $filters,array $selected=[],array $wanted=[])
    {
        $platform = AccessScope::isPlatform(auth()->user());
        $request = $this->request(['presentation'=>$this->layout==='fees' ? 'fees' : ($platform ? 'receipts':'payments'),
            'group_by'=>'stripe','page'=>1]+Arr::except($filters,['records_per_page','reward_export','refresh','export']));
        $keep = array_flip($wanted);
        // A receipt group may contain a pipe. Strip only the two appended refund identifiers.
        if ($this->layout==='refunds') foreach ($wanted as $id) {
            $parent = implode('|',array_slice(explode('|',$id),0,-2));
            $keep['parent:'.$parent] = true;
        }
        $service = app(PaymentReportService::class);
        $parents = $service->dashboard($request,false,false,function($entry) use ($keep) {
            $parts = $this->parts($entry);
            $rows = [];
            foreach ($this->layout==='allocations' ? $parts : [$entry] as $item) {
                $id = $this->layout==='allocations' ? $entry['id'].'/'.$item['id'] : $entry['id'];
                $children = $this->layout==='allocations' ? [$item] : $parts;
                $sources = $this->sources($children);
                $rows[$id] = ['currency'=>$item['currency'],'amount'=>$item['amount'],'sources'=>$sources,
                    'stamp'=>hash('sha256',serialize(Arr::only($item,['status','amount','paid_amount','refunded_amount','payment_date','booking_id','member_id'])))];
                if ($this->stage) {
                    $this->batch[$id] = gzcompress(serialize([Arr::except($entry,['bookings','allocations','anchor']),$children]),1);
                } elseif (isset($keep[$id]) || ($keep && $this->layout==='refunds' && isset($keep['parent:'.$id]))) {
                    $this->batch[$id] = [$entry,$children];
                }
            }
            return Arr::only($entry,['id','sort_id','payment_date','amount','method','status'])+['rows'=>$rows];
        });
        $index = collect();
        foreach ($parents as $parent) foreach ($parent['rows'] as $id=>$info) {
            abort_if($index->has($id),409,'A duplicate payment reference needs review.');
            $index->put($id,$info);
        }
        if ($this->layout==='refunds') $index = $this->refundIndex($index,$service);
        return $selected ? $index->only($selected) : $index;
    }

    private function refundIndex($index,$service)
    {
        $rows = collect();
        $seen = [];
        foreach ($index->chunk(250) as $page) {
            $ids = $page->pluck('sources')->flatten()->unique()->all();
            $receipts = $service->authorizedQuery(auth()->user())->whereKey($ids)->where('method','online')
                ->whereIn('type',['full','remaining','deposit','commission'])->with('paymentRefund')->get()->keyBy('id');
            $portions = PaymentRefund::whereIn('source_payment_id',$receipts->keys())->where('portion','>',0)
                ->where('status','succeeded')->orderBy('id')->get()->groupBy('source_payment_id');
            foreach ($page as $parent=>$info) foreach ($info['sources'] as $source) {
                if (isset($seen[$source]) || !($payment=$receipts->get($source))) continue;
                $seen[$source] = true;
                $parts = $portions->get($source);
                if (!$parts && !($evidence=ReceiptRefundEvidence::forPayment($payment))) continue;
                foreach ($parts ?? [$payment->paymentRefund] as $refund) {
                    $id = $parent.'|'.$source.'|'.($refund?->id ?? 'gateway');
                    $rows->put($id,['currency'=>$payment->currency,'sources'=>[$source],'parent'=>$parent,
                        'amount'=>$parts ? Money::toMajor($refund->amount_minor,$payment->currency) : $evidence['amount'],
                        'refund_id'=>$refund?->id,'portion'=>$refund?->portion,'delivery'=>$refund?->delivery_method ?? 'online',
                        'refund_date'=>$refund?->created_at?->utc()->toDateTimeString()]);
                }
            }
        }
        return $rows;
    }

    public function totals($query): array
    {
        return $query->groupBy('currency')->map(fn($rows,$currency)=>Money::toMajor(
            $rows->sum(fn($row)=>Money::toMinor($row['amount'],$currency)),$currency))->all();
    }

    public function rows($query,array $ids,array $columns): array
    {
        $page = $query->only($ids);
        abort_unless($page->count()===count($ids),409);
        $actor = auth()->user();
        $platform = AccessScope::isPlatform($actor);
        $sources = $page->pluck('sources')->flatten()->unique()->all();
        $payments = app(PaymentReportService::class)->authorizedQuery($actor)->whereKey($sources)
            ->with(['paymentRefund','booking.venue'])
            ->when(in_array('promo',$columns) || in_array('discount_type',$columns),fn($q)=>$q->with('booking.promocode'))
            ->when(in_array('resources',$columns),fn($q)=>$q->with('booking.resourcesAllocated'))
            ->when(in_array('extras',$columns),fn($q)=>$q->with('booking.addOns'))
            ->when(in_array('phone',$columns),fn($q)=>$q->with('user'))->get()->keyBy('id');
        $wallet = array_intersect($columns,['entries','wallet']) ? BusinessWalletEntry::whereIn('payment_id',$payments->keys())
            ->when(!$platform,fn($q)=>$q->whereHas('wallet',fn($w)=>$w->where('business_id',AccessScope::businessId($actor))))
            ->get(['id','payment_id','wallet_id','booking_id'])->toBase()->groupBy('payment_id') : collect();
        $account = null;
        $treasury = $projected = collect();
        if ($this->internal() && array_intersect($columns,['treasury','treasury_entries','treasury_refs'])) {
            $account = BookbollTreasuryAccount::where('mode','recorded')->value('id');
            $projected = app(BookbollEarnings::class)->query()->withoutEagerLoads()->whereKey($payments->keys())->pluck('id','id');
            if ($account) $treasury = BookbollTreasuryEntry::where('account_id',$account)->whereIn('payment_id',$payments->keys())
                ->get(['id','payment_id','booking_id','metadata'])->toBase()->groupBy('payment_id');
        }
        $fx = array_intersect($columns,['fx','refund_fee']) ? DB::table('stripe_reversal_movements')
            ->whereIn('charge_id',$payments->pluck('charge_id')->filter()->unique())->whereNotNull('allocations')
            ->get(['id','charge_id','kind','currency','allocations'])->groupBy('charge_id') : collect();
        $rows = [];
        foreach ($ids as $id) {
            $info = $page[$id];
            $parent = $info['parent'] ?? $id;
            abort_unless(isset($this->batch[$parent]),409);
            [$entry,$parts] = $this->batch[$parent];
            $part = $parts[0] ?? $entry;
            $receipts = $payments->only($info['sources'])->keyBy('id');
            $bookings = $receipts->pluck('booking')->filter()->unique('id');
            $items = collect($parts);
            $list = fn($items,$key)=>$items->pluck($key)->filter()->unique()->implode(' | ');
            $values = fn($key)=>$list($items,$key);
            $extras = fn($key)=>$bookings->filter(fn($b)=>$b->relationLoaded($key))->flatMap(fn($b)=>$b->$key->map(fn($v)=>$v->name.' × '.($v->pivot->quantity ?? 1)))->implode(' | ');
            $belongs = fn($e)=>!($booking=$e->booking_id ?? $e->metadata['booking_id'] ?? null) || $bookings->contains('id',$booking);
            $entries = $wallet->only($receipts->keys()->all())->flatten(1)->filter($belongs);
            $ledger = $treasury->only($receipts->keys()->all())->flatten(1)->filter($belongs);
            $refs = $projected->only($receipts->keys()->all())->map(fn($id)=>'payment:'.$id);
            $created = $entry['created_at'] ?? $part['created_at'] ?? null;
            $row = ['reference'=>$entry['display_reference'] ?? $part['display_reference'] ?? PaymentReference::forRow($part) ?? $parent,
                'payments'=>$receipts->keys()->implode(' | '),'checkout'=>$values('checkout_reference'),
                'date'=>$entry['payment_date'] ?? null,'created'=>$created ? \Carbon\Carbon::parse($created)->utc()->toDateTimeString():null,
                'method'=>$entry['fee_method'] ?? $entry['method'],'status'=>$entry['fee_status'] ?? $entry['status'],'source'=>$values('source'),
                'channel'=>$values('sales_origin'),'creator'=>$values('created_by_kind'),'collection'=>$values('collection_kind'),
                'seller'=>$values('business_name') ?: $values('operator'),'charge'=>$list($receipts,'charge_id'),
                'intent'=>$list($receipts,'payment_intent_id'),'bookings'=>$values('booking_ref'),'booking_id'=>$values('booking_id'),
                'booking_status'=>$list($bookings,'status'),'membership'=>$values('membership_name'),'program'=>$values('program_id'),
                'member_id'=>$values('member_id'),'subscription'=>$values('subscription_id'),
                'event'=>$receipts->map(fn($p)=>$p->financial_context['hosted_game_id'] ?? $p->financial_context['event_id'] ?? $p->financial_context['game_id'] ?? $p->booking?->game_id)->filter()->unique()->implode(' | '),
                'venue'=>$values('venue_name'),'listing'=>$values('listing_name'),'zone'=>$bookings->map(fn($b)=>$b->venue?->timezone_override ?: config('app.timezone'))->unique()->implode(' | '),
                'service'=>$bookings->map(fn($b)=>substr($b->date,0,10).' '.substr($b->start_time,0,5))->implode(' | '),
                'resources'=>$extras('resourcesAllocated'),'extras'=>$extras('addOns'),'customer'=>$values('customer_name'),
                'customer_id'=>$values('customer_id'),'email'=>$values('customer_email'),'phone'=>in_array('phone',$columns) ? $list($receipts,'user.phone') : '',
                'allocation'=>$part['allocation_id'] ?? null,'record'=>$part['id'],'recipient'=>$part['recipient_label'] ?? null,
                'category'=>$part['category'] ?? null,'rate'=>$part['fee_rate'] ?? null,'rule'=>$part['fee_type'] ?? null,
                'wallet'=>$list($entries,'wallet_id'),'entries'=>$list($entries,'id'),'treasury'=>$ledger->count() || $refs->count() ? $account : null,
                'treasury_entries'=>$list($ledger,'id'),'treasury_refs'=>$refs->implode(' | ')] + $info;
            if ($this->layout==='payments') {
                $row += $this->amounts($entry,$items,$receipts,$fx,$columns);
                $row['refund_for']=$values('refund_for');
                if (in_array('promo',$columns)) $row['promo']=$list($bookings,'promocode.code');
                if (in_array('discount_type',$columns)) $row['discount_type']=$list($bookings,'promocode.discount_type');
            }
            $rows[] = $this->project($row,$columns);
        }
        return $rows;
    }

    private function amounts($entry,$items,$receipts,$fx,$columns): array
    {
        $currency = $entry['currency'];
        $minor = fn($value)=>Money::toMinor($value,$currency);
        $major = fn($value)=>$value===null ? null : Money::toMajor($value,$currency);
        $totals = new PaymentReportTotals;
        foreach ($items as $item) $totals->add($item);
        $summary = $totals->result()[0] ?? [];
        $provider = !empty($entry['provider_payment']);
        $costs = $items->pluck('processing_cost')->filter()->when($provider,fn($c)=>$c->where('payer','provider'));
        $paid = $items->whereIn('status',['paid','refunded']);
        $taxes = $paid->unique('id')->pluck('tax')->filter();
        $tax = fn($key)=>$taxes->count() ? $major($taxes->sum($key)) : null;
        $refund = array_intersect($columns,['returned','remaining','decision','refunded','paid']) ? ReceiptRefundEvidence::summary($receipts) : null;
        $refunded = $major($refund['total_minor'] ?? null) ?? $entry['refunded_amount'] ?? 0;
        // Match the payment drawer. The wallet posts the net movement, which may include a refund fee.
        $settlements = $receipts->pluck('processing_cost.settlement_currency')->filter()->unique();
        $settlement = $settlements->count()===1 ? $settlements->first() : null;
        $exchange = $fees = 0;
        $feeKnown = false;
        foreach ($receipts as $receipt) {
            if (!$settlement || !$fx->has($receipt->charge_id) || !$receipt->processing_cost) continue;
            if ($provider && ($receipt->processing_cost['payer'] ?? '')!=='provider') continue;
            $components = PaymentCostDetails::components($receipt->processing_cost,[],
                $fx[$receipt->charge_id]->map(fn($m)=>(array)$m)->all(),$receipt->id,$currency,$minor($receipt->amount));
            foreach ($components as $cost) {
                if (str_starts_with($cost['key'],'fx:')) $exchange -= $cost['settlement_amount_minor'];
                if (str_starts_with($cost['key'],'refund-fee:') && isset($cost['settlement_amount_minor'])) {
                    $fees += $cost['settlement_amount_minor'];
                    $feeKnown = true;
                }
            }
        }
        $row = ['card'=>$major($paid->whereIn('method',['online','card'])->sum(fn($r)=>$minor($r['amount']))),
            'credit'=>$major($paid->where('method','account_credit')->sum(fn($r)=>$minor($r['amount']))),
            'paid'=>$major(max(0,$paid->sum(fn($r)=>$minor($r['amount']))-$minor($refunded))),
            'provider'=>$provider ? $entry['net_amount'] : ($summary['provider_received'] ?? null),
            'pending'=>$provider ? $entry['pending_amount'] : ($summary['provider_pending'] ?? null),
            'commission'=>$entry['fee_amount'] ?? $summary['commission_fees'] ?? null,
            'net'=>$items->contains('category','unclassified') ? null : ($summary['bookboll_net_received'] ?? $summary['bookboll_received'] ?? null),
            'gateway'=>$provider ? ($entry['processing_pending'] ? null : $entry['processing_amount']) : ($summary['bank_charges'] ?? null),
            'payer'=>$costs->pluck('payer')->unique()->implode(' | '),'fx'=>$settlement ? Money::toMajor($exchange,$settlement) : null,
            'refund_fee'=>$feeKnown ? Money::toMajor($fees,$settlement) : null,
            'settlement'=>$settlements->implode(' | '),
            'returned'=>$major($refund['card_minor'] ?? null),'remaining'=>$major($refund['remaining_minor'] ?? null),
            'decision'=>$major($refund['decision_minor'] ?? null),'refunded'=>$refunded,'base'=>$tax('net_minor'),
            'tax'=>$tax('tax_minor'),'tax_returned'=>$tax('returned_minor'),
            'tax_net'=>$taxes->count() ? $major($taxes->sum('tax_minor')-$taxes->sum('returned_minor')) : null];
        // A sale can span several tenders. Show labelled text per sale, never add it to this payment.
        if (array_intersect($columns,['original','discount','loyalty','discounted','sale'])) {
            $sales = [];
            foreach ($receipts as $payment) {
                $key = $payment->booking_id ? 'Booking '.$payment->booking_id : 'Membership '.($payment->financial_context['membership_reference'] ?? $payment->id);
                if (!isset($sales[$key]) && ($sale=RewardSettlement::forPayment($payment))) $sales[$key]=$sale;
            }
            $row['sale']=implode(' | ',array_keys($sales));
            foreach (['original'=>'original','discount'=>'promo','loyalty'=>'discount','discounted'=>'net'] as $key=>$source) {
                $row[$key]=implode(' | ',array_map(fn($s)=>$s['currency'].' '.number_format($s[$source]/$s['factor'],(int)log10($s['factor']),'.',''),$sales));
            }
        }
        return $row;
    }
}
