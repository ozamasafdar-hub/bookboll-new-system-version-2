<?php
namespace App\Http\Controllers;
use App\Models\{ClassProgram, ProviderMember, ProviderMemberPayment, ProviderMemberPlan};
use App\Services\ProviderMemberLedger;
use App\Support\MembershipListingPolicy as Policy;
use App\Support\MembershipBillingQuote;
use App\Support\MembershipFinancialAccess as Finance;
use App\Support\PrepaidMembershipAccess;
use App\Support\DatedMembershipPayments;
use App\Support\Money;
use App\Support\MemberActivity;
use App\Models\ProviderMemberClass;
use App\Support\StaffMembershipTerms;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Private provider register. Never charges a customer, creates a platform payment or grants public visibility. */
class ProviderMemberController extends Controller {
    private function programs(Request $r) { return Policy::scope(ClassProgram::query(), $r->user()); }
    private function members(Request $r) { return ProviderMember::whereIn('program_id', $this->programs($r)->select('id')); }
    private function member(Request $r, int $id) { return Finance::readQuery($r->user())->findOrFail($id); }
    private function financialMember(Request $r,int $id) { $m=Finance::financeQuery($r->user())->lockForUpdate()->findOrFail($id);abort_unless(Finance::canCollect($r->user(),$m),403,'This membership collection belongs to its recorded financial owner.');return $m; }
    private function map(ProviderMember $m): array {
        if (!Finance::canReadMoney(auth()->user(),$m)) return $m->only(['id','program_id','name','phone','email','guardian_name','emergency_phone','starts_on','ends_on','status']) + ['fulfillment_only'=>true,'history_readonly'=>false,'can_collect'=>false,'effective_status'=>$m->effectiveStatus(),'program_name'=>$m->program?->name,'venue_name'=>$m->program?->venue?->name];
        if (!Finance::canCollect(auth()->user(),$m)) return $m->only(['id','program_id','name','phone','email','starts_on','ends_on','status','currency']) + ['financial_history_only'=>true,'history_readonly'=>true,'can_collect'=>false,'charges'=>[],'effective_status'=>$m->effectiveStatus(),'program_name'=>$m->program?->name,'venue_name'=>$m->program?->venue?->name];
        $trial = $m->trialEnrollment;
        $ledger=app(ProviderMemberLedger::class); $m=$ledger->sync($m); $money=$ledger->summary($m);
        $rates=\App\Support\CommissionPolicy::membershipRates($m->program);
        $offline=app(\App\Services\MembershipOfflineFees::class)->terms($m);
        $rates['fee_rates']['offline']=$offline['rate'];
        $rates['fee_sources']['offline']=$offline['source'];
        $limit = $m->access_terms['session_count'] ?? null;
        return array_merge($m->toArray(), $money, ['history_readonly'=>!Finance::canOperate(auth()->user(),$m),'can_collect'=>Finance::canCollect(auth()->user(),$m),'trial_policy'=>$trial ? 'expires' : null, 'effective_status'=>$m->effectiveStatus($trial?->terms['sale_quote']['timezone'] ?? null),
            'sessions_remaining'=>$limit ? max(0, $limit - $m->presentVisits()) : null,
            'venue_timezone'=>$m->program?->venue?->timezone_override ?: config('app.timezone'), 'program_name'=>$m->program?->name,'venue_name'=>$m->program?->venue?->name], $rates);
    }
    public function index(Request $r) {
        $d=$r->validate(['search'=>'nullable|string|max:150','program_id'=>'nullable|integer','status'=>'nullable|in:active,paused,cancelled,upcoming,expired,exhausted,awaiting_payment','payment_status'=>'nullable|in:due,overdue,paid','page'=>'nullable|integer|min:1']);
        $q=(!empty($d['payment_status'])?Finance::financeQuery($r->user()):Finance::readQuery($r->user()))->with(['program.venue','trialEnrollment:id,member_id,terms'])->withSum(['payments as received'=>fn($p)=>$p->whereNull('voided_at')],DB::raw('amount - reversed_amount'))->withCount('attendance');
        if (!empty($d['program_id'])) $q->where('program_id',$d['program_id']);
        if (!empty($d['search'])) $q->where(fn($w)=>$w->where('name','like','%'.$d['search'].'%')->orWhere('phone','like','%'.$d['search'].'%')->orWhere('email','like','%'.$d['search'].'%'));
        if ($s=$d['status']??null) {
            if ($s === 'awaiting_payment') $q->where('status','active')->where('access_payment_pending',true);
            elseif ($s === 'cancelled') $q->where('status','cancelled');
            else {
                $zone = 'access_terms->timezone';
                $dates = (clone $q)->toBase()->whereNotNull($zone)->select($zone.' as pass_zone')->distinct()->get()
                    ->pluck('pass_zone')->groupBy(fn ($value) => now($value)->toDateString());
                $q->where(function ($groups) use ($s, $dates, $zone) {
                    $groups->where(function ($rows) use ($s, $zone) {
                        $this->filterStatus($rows->whereNull($zone), $s, now()->toDateString(), false);
                    });
                    foreach ($dates as $day=>$zones) $groups->orWhere(function ($rows) use ($zone, $zones, $s, $day) {
                        $this->filterStatus($rows->whereIn($zone,$zones), $s, $day, true);
                    });
                });
            }
        }
        // Materialize due periods before filtering so collections include every matching member.
        if (!empty($d['payment_status'])) {
            $q->whereIn('id',Finance::collectionQuery($r->user())->select('id'));
            $ledger=app(ProviderMemberLedger::class);
            (clone $q)->reorder()->chunkById(100,fn($members)=>$members->each(fn($m)=>$ledger->sync($m)));
            $open=fn($w)=>$w->whereRaw('provider_member_charges.amount > COALESCE((SELECT SUM(p.amount) FROM provider_member_payments p WHERE p.charge_id=provider_member_charges.id AND p.voided_at IS NULL),0)');
            if ($d['payment_status']==='paid') $q->whereDoesntHave('charges',$open);
            else $q->whereHas('charges',function($w)use($open,$d){$open($w);if($d['payment_status']==='overdue')$w->where('due_on','<',now()->toDateString());});
        }
        $page=$q->latest('id')->paginate(30);
        return sendSuccess('Member register loaded',['members'=>$page->getCollection()->map(fn($m)=>$this->map($m)), 'total'=>$page->total(),'page'=>$page->currentPage(),'last_page'=>$page->lastPage(),
            'programs'=>$this->programs($r)->with('venue.country')->orderBy('name')->get()->map(fn($p)=>['id'=>$p->id,'name'=>$p->name,'venue_name'=>$p->venue?->name,'currency'=>$p->currency ?: 'QAR','country_iso'=>($p->venue?->country?->iso2 ?: $p->venue?->country?->iso_code)] +
                StaffMembershipTerms::options($p) + $this->programTerms($p) + \App\Support\CommissionPolicy::membershipRates($p)),
            'plans'=>ProviderMemberPlan::whereIn('program_id',$this->programs($r)->select('id'))->orderBy('name')->get()]);
    }
    private function filterStatus($rows, string $status, string $today, bool $prepaid): void {
        $rows->where('access_payment_pending',false);
        if ($status === 'paused') {
            $rows->where('status','paused');
            if ($prepaid) $rows->where(fn ($w) => $w->whereNull('ends_on')->orWhere('ends_on','>=',$today));
        } elseif ($status === 'expired') {
            $rows->whereIn('status', $prepaid ? ['active','paused'] : ['active'])->where('ends_on','<',$today);
        } else {
            $rows->where('status','active');
            if ($status === 'upcoming') $rows->where('starts_on','>',$today);
            else $rows->where('starts_on','<=',$today)->where(fn ($w) => $w->whereNull('ends_on')->orWhere('ends_on','>=',$today))
                ->visitBalance($status === 'exhausted');
        }
    }
    private function programTerms(ClassProgram $program): array {
        $terms = $program->listing_details ?? [];
        if (($terms['promotion'] ?? '') === 'package') {
            $zone = $program->venue?->timezone_override ?: config('app.timezone');
            return DatedMembershipPayments::choices($terms, $zone) + PrepaidMembershipAccess::window($terms, $zone) +
                \Illuminate\Support\Arr::only($terms, ['package_months','package_payments','package_monthly_price','package_upfront_price','package_cancel']);
        }
        $type = PrepaidMembershipAccess::type($terms, $program->billing_interval);
        if (!$type) return [];
        $regular = Money::toMinor($program->monthly_price, $program->currency);
        $price = ($terms['promotion'] ?? null) === 'offer' ? MembershipBillingQuote::offerMinor($regular, $program->currency, $terms) : $regular;
        return PrepaidMembershipAccess::window($terms, $program->venue?->timezone_override ?: config('app.timezone')) +
            \Illuminate\Support\Arr::only($terms, ['duration_count','duration_unit','session_count']) + [
            'access_type'=>$type, 'price'=>Money::toMajor($price, $program->currency), 'cancel_mode'=>$terms['cancel_mode'] ?? 'immediate',
        ];
    }
    public function show(Request $r, int $id) {
        $m=$this->member($r,$id); $m->load('program.venue');
        if (!Finance::canReadMoney($r->user(),$m)) return sendSuccess('Membership fulfillment',['member'=>$this->map($m),'contact'=>$m->only(['name','phone','email']),'attendance'=>$m->attendance()->orderByDesc('attended_on')->get(),'payments'=>[],'activity'=>[]]);
        if ($r->boolean('refresh_payments') && Finance::canCollect($r->user(),$m)) app(\App\Services\MembershipCollections::class)->refreshMember($m);
        $staff = $m->offline_listing_terms || DB::table('provider_member_activity')->where('member_id',$id)->where('action','Member added')->exists();
        $channel = $staff ? 'dashboard' : \App\Models\MembershipCollection::where('member_id',$id)
            ->whereIn('channel',['marketplace','provider_site'])->where(function($q) use ($m) {
                $q->whereNotNull('terms->sale_quote')->orWhere('status','trial');
                if ($m->automatic_contract_id) $q->orWhere('id',$m->automatic_contract_id);
            })->oldest('id')->value('channel');
        $hasTimetable = ProviderMemberClass::where('program_id', $m->program_id)
            ->where(fn ($q) => $q->whereNull('plan_id')->orWhere('plan_id', $m->plan_id))
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $m->starts_on))
            ->when($m->ends_on, fn ($q) => $q->where('starts_on', '<=', $m->ends_on))->exists();
        $allowsVisits = !$hasTimetable && !in_array($m->program->listing_details['type'] ?? null, ['course','camp'], true);
        $records = app(\App\Services\TransactionRecords::class);
        $buyer = \App\Models\MembershipCollection::where('member_id',$id)->where('program_id',$m->program_id)
            ->whereIn('channel',['marketplace','provider_site'])->whereNotNull('customer_id')
            ->where('customer_id',$m->created_by)->value('customer_id');
        $activityRestricted=!\App\Support\AccessScope::isPlatform($r->user()) && \App\Models\FinancialContract::where('subject_type','member')->where('subject_id',$m->id)
            ->whereHas('assignments',fn($q)=>$q->where('terms->scope','financial_handover')->where('effective_at','<=',now()))->exists();
        return sendSuccess('Member loaded',['member'=>$this->map($m)+['enrolment_channel'=>$channel,'allows_drop_in'=>$allowsVisits,'activity_restricted'=>$activityRestricted],
            'contact'=>$records->member($r->user(),$m,$buyer),
            'attendance'=>$m->attendance()->orderByDesc('attended_on')->orderByDesc('id')->get(),
            'payments'=>$records->receipts($r->user(),$m),
            'activity'=>!$activityRestricted && Finance::canCollect($r->user(),$m) ? DB::table('provider_member_activity as a')->leftJoin('users as u','u.id','=','a.actor_id')->where('a.member_id',$id)->orderByDesc('a.id')->select('a.*','u.name as actor_name')->get() : []]);
    }
    public function offlineReceipts(Request $r)
    {
        $d = $r->validate(['search'=>'nullable|string|max:150','page'=>'nullable|integer|min:1']);
        $rows = DB::table('provider_member_payments as p')->join('provider_members as m','m.id','=','p.member_id')
            ->join('class_programs as program','program.id','=','m.program_id')
            ->whereIn('m.id',Finance::financeQuery($r->user())->select('id'))->where('p.method','!=','stripe');
        if (!\App\Support\AccessScope::isPlatform($r->user())) {
            $business=\App\Support\AccessScope::businessId($r->user())??-1;
            // Receipt ownership is fixed when collected. Member-level access may span
            // both parties after a reviewed transfer of future collection rights.
            $rows->whereRaw(<<<'SQL'
                (CASE
                    WHEN JSON_CONTAINS_PATH(COALESCE(p.financial_context, '{}'), 'one', '$.business_id')
                        THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(p.financial_context, '$.business_id')) AS UNSIGNED)
                    WHEN EXISTS (SELECT 1 FROM business_wallet_debts d WHERE d.event_key = CONCAT('member-offline:', p.id))
                        THEN (SELECT d.business_id FROM business_wallet_debts d WHERE d.event_key = CONCAT('member-offline:', p.id) LIMIT 1)
                    WHEN EXISTS (SELECT 1 FROM financial_contracts c WHERE c.subject_type = 'member' AND c.subject_id = p.member_id)
                        THEN (SELECT CASE
                            WHEN EXISTS (SELECT 1 FROM financial_contract_assignments a WHERE a.contract_id = c.id AND a.effective_at <= p.created_at)
                                THEN (SELECT CASE WHEN JSON_UNQUOTE(JSON_EXTRACT(a.terms, '$.scope')) = 'future_obligations'
                                    THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(a.terms, '$.financial_snapshot.business_id')) AS UNSIGNED)
                                    ELSE a.business_id END
                                    FROM financial_contract_assignments a WHERE a.contract_id = c.id AND a.effective_at <= p.created_at ORDER BY a.version DESC LIMIT 1)
                            ELSE c.original_business_id END
                            FROM financial_contracts c WHERE c.subject_type = 'member' AND c.subject_id = p.member_id LIMIT 1)
                    ELSE ? END) = ?
                SQL,[$business,$business]);
        }
        if ($search = trim($d['search'] ?? '')) {
            $rows->where(function($query) use ($search) {
                $query->where('m.name','like','%'.$search.'%');
                if (ctype_digit(ltrim($search,'#'))) $query->orWhere('p.id',(int)ltrim($search,'#'));
            });
        }
        return sendSuccess('Offline membership receipts',$rows->select('p.id','p.member_id','p.method','p.amount','p.paid_on','p.voided_at',
            'm.currency','m.name as member_name','program.name as program_name')->orderByDesc('p.paid_on')->orderByDesc('p.id')->paginate(25)->toArray());
    }

    public function receipt(Request $r, int $id, int $payment)
    {
        $member = Finance::financeQuery($r->user())->findOrFail($id);
        $receipt = $member->payments()->findOrFail($payment);
        abort_unless(app(\App\Services\TransactionRecords::class)->canReadReceipt($r->user(),$receipt,$member),403,'This receipt belongs to another financial owner.');
        $period = $member->charges()->find($receipt->charge_id);
        return \Barryvdh\DomPDF\Facade\Pdf::loadView('pdfs.member-receipt',compact('member','receipt','period'))
            ->download('membership-receipt-'.$receipt->id.'.pdf')->header('Cache-Control','private, no-store');
    }

    private function validated(Request $r): array {
        $listing = !$r->route('id') && $r->input('terms_source') === 'listing';
        $d=$r->validate(['program_id'=>'required|integer','name'=>'required|string|max:150','phone'=>'nullable|string|max:40','email'=>'nullable|email|max:190','guardian_name'=>'nullable|string|max:150','emergency_phone'=>'nullable|string|max:40','starts_on'=>'required|date_format:Y-m-d','ends_on'=>'nullable|date_format:Y-m-d|after_or_equal:starts_on','notes'=>'nullable|string|max:3000','agreed_fee'=>[$listing ? 'exclude' : 'required','numeric','min:0','max:1000000'],'currency'=>[$listing ? 'exclude' : 'required','regex:/^[A-Z]{3}$/']]);
        $program = $this->programs($r)->findOrFail($d['program_id']);
        $terms=$r->validate(['plan_id'=>'nullable|integer','billing_interval'=>'sometimes|in:once,weekly,monthly,yearly']);
        $d=array_merge($d,$terms);
        foreach (['phone','emergency_phone'] as $field) if (!empty($d[$field])) {
            $d[$field]=\App\Support\BusinessPhone::normalize($d[$field]);
            abort_unless(preg_match('/^\+[1-9][0-9]{7,14}$/',$d[$field]),422,'Use an international phone number with its country calling code.');
        }
        if ($listing) {
            $choice = $r->validate(['payment_option'=>'nullable|in:upfront,monthly','terms_fingerprint'=>'required|string|size:64']);
            abort_if(!empty($d['plan_id']), 422, 'Choose a payment option from this listing.');
            $quote = StaffMembershipTerms::quote($program, $choice['payment_option'] ?? null);
            abort_unless(hash_equals($quote['fingerprint'], $choice['terms_fingerprint']), 409, 'This listing has changed. Reopen enrolment to review its current price and dates.');
            $d['offline_listing_terms'] = $quote;
            if (empty($quote['access_type']) && !empty($quote['session_count'])) {
                $d['access_terms'] = ['access_type'=>'membership', 'session_count'=>$quote['session_count'], 'timezone'=>$quote['timezone'],
                    'cancel_mode'=>$quote['cancel_mode'], 'pause_mode'=>$quote['pause_mode']];
            }
            $d['agreed_fee'] = $quote['first_amount'];
            $d['currency'] = $quote['currency'];
            $d['billing_interval'] = $quote['interval'];
            $d['ends_on'] = PrepaidMembershipAccess::endOn($d['starts_on'], $quote['duration_unit'] ?? null, $quote['duration_count'] ?? null, $quote['timezone']);
        }
        if (!empty($d['plan_id'])) {
            $plan=ProviderMemberPlan::where('program_id',$d['program_id'])->findOrFail($d['plan_id']);
            if (!$r->route('id')) {
                abort_if(PrepaidMembershipAccess::fixed($program->listing_details ?? []), 422, 'This membership is sold for its listed dates and price.');
                abort_unless($plan->active,422,'Choose an active plan.');
                $d=array_merge($d,['agreed_fee'=>$plan->amount,'currency'=>$plan->currency,'billing_interval'=>$plan->interval,'plan_name'=>$plan->name]);
            }
        }
        if (!$r->route('id') && empty($d['plan_id']) && ($program->listing_details['promotion'] ?? null) === 'package') {
            $option = $r->validate(['payment_option'=>'nullable|in:monthly,upfront'])['payment_option'] ?? null;
            $quote = \App\Support\MembershipBillingQuote::for($program, null, false, $option);
            abort_if($quote['sales_closed'] ?? false, 422, 'Enrolment for this payment schedule has ended.');
            abort_if($program->listing_details['package_payments'] === 'both' && !$option && count($quote['available_payment_options'] ?? ['upfront','monthly']) > 1, 422, 'Choose how this member will pay for the package.');
            if (PrepaidMembershipAccess::fixed($quote)) {
                $d['starts_on'] = $quote['term_starts_on'];
                $d['access_terms'] = PrepaidMembershipAccess::snapshot($quote);
                $end = \Carbon\CarbonImmutable::parse($quote['term_ends_on'], $quote['timezone'])->addDay();
            } else {
                $end = \Carbon\CarbonImmutable::parse($d['starts_on'])->addMonthsNoOverflow($quote['package_months']);
            }
            $d['package_terms'] = \Illuminate\Support\Arr::only($quote, ['package_months','payment_option','package_cancel','package_total','installment_dates','first_charge_on','first_amount']) + ['package_ends_on'=>$end->toDateString()];
            $d['ends_on'] = $end->subDay()->toDateString();
            $d['agreed_fee'] = $quote['first_amount'];
            $d['currency'] = $quote['currency'];
            $d['billing_interval'] = $quote['payment_option'] === 'upfront' ? 'once' : $quote['interval'];
        } elseif (!$r->route('id') && empty($d['plan_id']) && PrepaidMembershipAccess::type($program->listing_details ?? [], $program->billing_interval)) {
            $quote = MembershipBillingQuote::for($program, null, false);
            $d['access_terms'] = PrepaidMembershipAccess::snapshot($quote);
            if (PrepaidMembershipAccess::fixed($quote)) {
                abort_if(empty($quote['term_starts_on']) || empty($quote['term_ends_on']) || $quote['term_ends_on'] < now($quote['timezone'])->toDateString(), 422,
                    'Enrolment for these membership dates has ended.');
                $d['starts_on'] = $quote['term_starts_on'];
                $d['ends_on'] = $quote['term_ends_on'];
            } else {
                $d['ends_on'] = PrepaidMembershipAccess::endOn($d['starts_on'], $quote['duration_unit'], $quote['duration_count'], $quote['timezone']);
            }
            $d['agreed_fee'] = $quote['first_amount'];
            $d['currency'] = $quote['currency'];
            $d['billing_interval'] = 'once';
        }
        return $d;
    }
    public function store(Request $r) {
        return DB::transaction(function() use($r) {
            $programId=$r->validate(['program_id'=>'required|integer'])['program_id'];
            // Serialize every enrolment, including manually agreed terms, with an
            // operating-business cutover before resolving its financial owner.
            $this->programs($r)->lockForUpdate()->findOrFail($programId);
            if ($r->input('terms_source') === 'listing') {
                $input = $r->validate(['program_id'=>'required|integer','enrolment_reference'=>'required|uuid']);
                $existing = ProviderMember::where('enrolment_reference',$input['enrolment_reference'])->first();
                if ($existing) {
                    abort_unless($existing->program_id == $input['program_id'] && $existing->created_by == $r->user()->id &&
                        $existing->name === $r->input('name') && ($existing->offline_listing_terms['fingerprint'] ?? null) === $r->input('terms_fingerprint'),
                        409,'This enrolment reference has already been used.');
                    return sendSuccess('Member already added',['member'=>$this->map($existing)]);
                }
            }
            $d = $this->validated($r);
            $access = $r->validate(['access_policy'=>'sometimes|in:collect_later,after_payment']);
            $d['access_payment_pending'] = ($access['access_policy'] ?? 'collect_later') === 'after_payment';
            if (isset($access['access_policy'], $d['offline_listing_terms'])) $d['offline_listing_terms']['collection_version'] = 1;
            if (isset($input)) $d['enrolment_reference'] = $input['enrolment_reference'];
            $m=ProviderMember::create($d+['status'=>'active','created_by'=>$r->user()->id]);
            MemberActivity::dashboard($r,$m,'Member added');
            return sendSuccess('Member added',['member'=>$this->map($m)]);
        });
    }
    public function update(Request $r, int $id) {
        $d=$this->validated($r);
        return DB::transaction(function() use($r,$id,$d){
            $m=$this->members($r)->lockForUpdate()->findOrFail($id);
            abort_unless(Finance::canCollect($r->user(),$m),403,'Use fulfillment access for this transferred membership.');
            abort_if((int)$d['program_id']!==$m->program_id,422,'Add a separate membership to change programmes.');
            abort_if($d['currency']!==$m->currency && $m->payments()->exists(),422,'Currency cannot change after recording a payment.');
            $trial = $m->trialEnrollment()->exists();
            if (($m->automatic_contract_id || $m->package_terms || $m->access_terms || $m->offline_listing_terms || $trial) && array_key_exists('ends_on', $d) && $d['ends_on'] != $m->ends_on) {
                abort(422, 'Access dates follow the terms agreed at enrolment.');
            }
            if ($m->automatic_contract_id || $m->billing_initialized || $m->access_terms || $trial) foreach (['agreed_fee','currency','billing_interval','plan_id','starts_on'] as $key) {
                abort_if(array_key_exists($key,$d) && $d[$key]!=$m->$key,422,'Billing terms are already recorded. Add a new membership for a new plan or price; existing periods keep their amounts.');
            }
            $before=$m->only(array_keys($d)); $m->update($d); MemberActivity::dashboard($r,$m,'Details updated',['before'=>$before,'after'=>$d]);
            return sendSuccess('Member updated',['member'=>$this->map($m)]);
        });
    }
    public function state(Request $r, int $id) {
        $d=$r->validate(['status'=>'required|in:active,paused,cancelled','reason'=>'required|string|max:500']);
        return DB::transaction(function() use($r,$id,$d){
            $m=$this->members($r)->lockForUpdate()->findOrFail($id);abort_unless(Finance::canCollect($r->user(),$m),403,'Billing changes require the recorded financial owner.');abort_if($m->automatic_contract_id,409,'The member manages this subscription in My memberships.');$ledger=app(ProviderMemberLedger::class);$m=$ledger->sync($m);$old=$m->status;
            if ($d['status'] !== 'cancelled') {
                abort_if($m->trialEnrollment()->exists(), 422, 'A free trial can be cancelled. Its dates are fixed at signup.');
            }
            $terms = $m->offline_listing_terms;
            if ($terms && empty($terms['access_type']) && !$m->package_terms) {
                if ($d['status'] === 'paused' || $d['status'] === 'active') {
                    abort_unless(($terms['pause_mode'] ?? null) === 'allowed' &&
                        (($d['status'] === 'paused' && $old === 'active') || ($d['status'] === 'active' && $old === 'paused')), 422,
                        'This membership cannot be paused or resumed under its listing policy.');
                } elseif ($terms['cancel_mode'] === 'period_end') {
                    abort_if($old === 'cancelled', 422, 'This membership is already cancelled.');
                    $through = $m->charges()->where('period_start','<=',$ledger->today($m))->max('period_end');
                    if (!empty($terms['commitment_months'])) {
                        $committed = \Carbon\CarbonImmutable::parse($m->starts_on)->addMonthsNoOverflow($terms['commitment_months'])->subDay()->toDateString();
                        $through = max($through ?? '', $committed);
                    }
                    if ($through && $through >= $ledger->today($m)) $m->ends_on = min($m->ends_on ?? $through, $through);
                    else $m->status = 'cancelled';
                    $m->save();
                    MemberActivity::dashboard($r,$m,'Cancellation recorded',['access_through'=>$m->ends_on,'reason'=>$d['reason']]);
                    return sendSuccess('Cancellation recorded.');
                }
            }
            if ($m->access_terms && ($m->access_terms['access_type'] ?? null) !== 'membership' && !$m->package_terms) {
                $status = $m->effectiveStatus();
                $allowed = match ($d['status']) {
                    'cancelled' => in_array($status, ['active','paused','upcoming','awaiting_payment'], true) && $m->access_terms['cancel_mode'] === 'immediate',
                    'paused' => $status === 'active' && ($m->access_terms['pause_mode'] ?? null) === 'allowed',
                    'active' => $status === 'paused' && ($m->access_terms['pause_mode'] ?? null) === 'allowed',
                };
                abort_unless($allowed, 422, 'This prepaid pass follows the access dates and policy agreed at enrolment.');
            }
            if ($terms = $m->package_terms) {
                abort_unless($d['status'] === 'cancelled' && $m->status === 'active', 422, 'A fixed-term package cannot be paused or restarted.');
                if ($terms['payment_option'] === 'monthly' && $terms['package_cancel'] === 'period_end') {
                    $currentEnd = $m->charges()->where('period_start','<=',$ledger->today($m))->max('period_end');
                    if ($currentEnd) {
                        $m->ends_on = min($m->ends_on, $currentEnd);
                        if ($m->ends_on < $m->starts_on) $m->status = 'cancelled';
                    }
                    else $m->status = 'cancelled';
                    $m->save();
                }
                MemberActivity::dashboard($r,$m,'Package cancellation recorded',['access_through'=>$m->ends_on,'reason'=>$d['reason']]);
                return sendSuccess('The package ends on its recorded access date.');
            }
            if ($old!=='active' && $d['status']==='active' && $m->billing_interval!=='once' && $m->next_due_on && $m->next_due_on<$ledger->today($m)) {
                $m->next_due_on=$ledger->today($m); $m->billing_anchor=$m->next_due_on;
            }
            $m->status=$d['status'];$m->save();MemberActivity::dashboard($r,$m,'Status changed',['from'=>$old,'to'=>$d['status'],'reason'=>$d['reason']]);return sendSuccess('Membership status updated');
        });
    }
    public function attendance(Request $r, int $id) {
        $d=$r->validate(['attended_on'=>'required|date_format:Y-m-d','session'=>'required|string|max:100','status'=>'required|in:present,absent,excused','note'=>'nullable|string|max:500']);
        return DB::transaction(function() use($r,$id,$d){
            $m=$this->members($r)->lockForUpdate()->findOrFail($id);
            $zone = $m->access_terms['timezone'] ?? ($m->program?->venue?->timezone_override ?: config('app.timezone'));
            abort_if($d['attended_on'] > now($zone)->toDateString(), 422, 'Attendance can be recorded on or after the class date.');
            abort_if($d['attended_on']<$m->starts_on || ($m->ends_on && $d['attended_on']>$m->ends_on),422,'Attendance must be within the membership dates.');
            if ($d['status']==='present') {
                $m->requireActiveAttendance();
                $m->checkSessionLimit(['attended_on'=>$d['attended_on'],'session'=>trim($d['session'])]);
            }
            $log=$m->attendance()->updateOrCreate(['attended_on'=>$d['attended_on'],'session'=>trim($d['session'])],array_merge($d,['session'=>trim($d['session']),'recorded_by'=>$r->user()->id]));
            MemberActivity::dashboard($r,$m,'Attendance recorded',$d);return sendSuccess('Attendance saved',['attendance'=>$log]);
        });
    }
    public function payment(Request $r, int $id) {
        $expected = $r->validate(['expected_offline_fee_rate'=>'sometimes|numeric|between:0,100|decimal:0,2'])['expected_offline_fee_rate'] ?? null;
        $d=$r->validate(['request_id'=>'required|uuid','charge_id'=>'nullable|integer','amount'=>'required|numeric|decimal:0,2|gt:0|max:1000000','method'=>'required|in:cash,bank_transfer,card_terminal,cheque,other','paid_on'=>'required|date_format:Y-m-d|before_or_equal:today','reference'=>'nullable|string|max:150','note'=>'nullable|string|max:500']);
        return DB::transaction(function() use($r,$id,$d,$expected){
            $m=$this->financialMember($r,$id);
            abort_if($m->automatic_contract_id, 409, 'This membership bills the saved card through Stripe.');
            $m=app(ProviderMemberLedger::class)->sync($m);
            $existing=ProviderMemberPayment::where('request_id',$d['request_id'])->first();
            abort_if($existing && $existing->member_id!==$m->id,409,'This payment reference has already been used.');
            abort_if($existing && ((float)$existing->amount!==(float)$d['amount'] || $existing->method!==$d['method'] || $existing->paid_on!==$d['paid_on'] || (!empty($d['charge_id']) && $existing->charge_id!=$d['charge_id'])),409,'This receipt was already saved with different details. Refresh the member before recording another payment.');
            if (!$existing) {
                $charge=!empty($d['charge_id'])?$m->charges()->findOrFail($d['charge_id']):($m->billing_interval==='once'?$m->charges()->first():null);
                abort_unless($charge,422,'Select the fee period this payment covers.');
                $remaining=round((float)$charge->amount-(float)$charge->payments()->whereNull('voided_at')->sum(DB::raw('amount - reversed_amount')),2);
                abort_if(round((float)$d['amount'],2)>$remaining,422,'The amount exceeds this period’s outstanding fee.');
                abort_if(\App\Models\MembershipCollection::where('charge_id',$charge->id)->where('status','open')->exists(),409,'An online link is open for this period. Close the link before collecting offline.');
                $d['charge_id']=$charge->id;
                $receipt=$m->payments()->create($d+['recorded_by'=>$r->user()->id]);
                app(\App\Services\MembershipOfflineFees::class)->record($m,$receipt,$expected);
                $m->activateAfterInitialPayment();
                MemberActivity::dashboard($r,$m,'Offline payment recorded',$d);
            }
            return sendSuccess('Offline payment recorded.');
        });
    }
    public function voidPayment(Request $r, int $id, int $payment) {
        $d=$r->validate(['reason'=>'required|string|max:500']);
        return DB::transaction(function() use($r,$id,$payment,$d){
            $m=Finance::financeQuery($r->user())->lockForUpdate()->findOrFail($id);$p=$m->payments()->findOrFail($payment);
            abort_unless(app(\App\Services\TransactionRecords::class)->canReadReceipt($r->user(),$p,$m),403,'This receipt belongs to another financial owner.');
            abort_if($p->method==='stripe',422,'Online payments cannot be voided as offline receipts.');
            if (!$p->voided_at) { app(\App\Services\MembershipOfflineFees::class)->void($m,$p); $p->update(['voided_at'=>now(),'void_reason'=>$d['reason']]);MemberActivity::dashboard($r,$m,'Offline payment voided',['payment_id'=>$payment,'reason'=>$d['reason']]); }
            return sendSuccess('Record voided. This does not refund any money.');
        });
    }
}
