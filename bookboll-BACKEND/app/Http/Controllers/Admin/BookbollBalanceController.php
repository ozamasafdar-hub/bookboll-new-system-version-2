<?php
namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{BookbollTreasuryAccount, BookbollTreasuryTransfer, BusinessWalletDebt};
use App\Services\{BookbollEarnings, BookbollTreasury, BookbollWallet, WiseTreasuryGateway};
use App\Support\{AccountAdministration, BusinessSupport};
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class BookbollBalanceController extends Controller
{
    private function authorizeActor(Request $r): void
    {
        $read = $r->isMethod('GET') && preg_match('~/bookboll-balance(?:/(?:coverage|statement|earnings(?:/[^/]+)?|activity|transfers(?:/[0-9]+)?))?$~',$r->path());
        $permitted = AccountAdministration::isSuperAdmin($r->user())
            || ($read && \App\Support\PaymentRefundAccess::allows($r->user()));
        abort_unless($permitted && !BusinessSupport::session(),403,'Only a superadmin can access Bookboll’s company balance.');
    }

    private function filters(Request $r): array
    {
        return $r->validate(['mode'=>'nullable|in:recorded,simulation,wise_sandbox','search'=>'nullable|string|max:100',
            'from'=>'nullable|date_format:Y-m-d','to'=>'nullable|date_format:Y-m-d'.($r->filled('from')?'|after_or_equal:from':''),
            'sort'=>'nullable|in:date,amount,transaction,balance,status','direction'=>'nullable|in:asc,desc','page'=>'nullable|integer|min:1','channel'=>'nullable|in:marketplace,site,admin','status'=>'nullable|string|max:40']);
    }

    public function home(Request $r, BookbollWallet $wallet)
    {
        $this->authorizeActor($r);
        abort_unless(\App\Services\PayoutNotifications::approver($r->user()), 403);

        // Receipts can predate the first visit to the treasury page. Keep this read-only.
        $account = BookbollTreasuryAccount::firstOrNew(['mode' => 'recorded'], ['currency' => 'AUD', 'reserve_minor' => 0]);
        abort_unless($account->currency === 'AUD', 409, 'Unexpected balance currency.');
        $balances = $wallet->recordedBalances($account);

        // Company transfers are manual. Stripe's next settlement is not a payout date.
        return sendSuccess('Bookboll balance', [
            'currency' => 'AUD',
            'available_minor' => $balances['available_minor'],
            'under_process_minor' => $balances['under_process_minor'],
            'request_date' => null,
            'reason' => null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $r, BookbollTreasury $service, BookbollEarnings $earnings)
    {
        $this->authorizeActor($r); $this->filters($r);
        $a = $service->account($r->input('mode','recorded'));
        $rows = collect();
        $balances = $service->balances($a);
        $review = null;
        if ($a->mode === 'recorded' && AccountAdministration::isSuperAdmin($r->user())) {
            $checks = app(\App\Services\PayoutReconciliation::class);
            $cash = $r->boolean('check_bank') ? $checks->sandboxCash() : null;
            $review = $checks->review($cash, 0, $balances);
            $review['max_debit_minor'] = $cash === null ? null : ($review['blocked_reason'] ? 0
                : min($balances['available_minor'], max(0, $review['remaining_minor'])));
        }
        if (!\App\Support\CustomerWalletScope::canViewPool($r->user())) unset($balances['customer_credit_pool']);
        // Advances and historic offline fees are different receivables. Never mix currencies.
        $recoveries = $a->mode !== 'recorded' ? collect() : BusinessWalletDebt::query()
            ->whereNull('voided_at')->whereNull('conversion->collected_at')
            ->get(['type','currency','amount_minor','conversion'])
            ->groupBy(fn($debt) => $debt->type.'|'.$debt->currency)
            ->map(function ($group) {
                $remaining = $group->map(fn($debt) => max(0, $debt->amount_minor - (int)($debt->conversion['collected_minor'] ?? 0)));
                return ['type'=>$group->first()->type, 'currency'=>$group->first()->currency,
                    'count'=>$remaining->filter()->count(), 'remaining_minor'=>$remaining->sum()];
            })->where('remaining_minor','>',0)->values();
        return sendSuccess('Bookboll balance', [
            'payout_review' => $review,
            'can_pay_out'=>AccountAdministration::isSuperAdmin($r->user()) && (bool)config('preview.workspace') && (bool)config('bookboll_balance.wallet_payouts_enabled'), 'account'=>$a, 'bank'=>($a->bank['removed'] ?? false) ? null : $a->bank, 'real_transfers_enabled'=>false,
            'can_simulate'=>AccountAdministration::isSuperAdmin($r->user()) && (bool)config('preview.workspace'), 'wise_sandbox_configured'=>app(WiseTreasuryGateway::class)->configured(),
            'wise_sandbox_has_destination'=>(bool) config('bookboll_balance.sandbox_recipient_id')
                || ((bool) config('preview.workspace') && BookbollTreasuryAccount::where('mode','wise_sandbox')->whereNotNull('bank')->exists()),
            'balances'=>$balances + ['awaiting_minor'=>$rows->where('state','Awaiting Wise reconciliation')->sum('amount_minor'),
                'pending_evidence_count'=>$rows->where('state','Awaiting Stripe evidence')->count(), 'review_count'=>$rows->where('state','Refund / adjustment review')->count(),
                'provider_recoveries'=>$recoveries,
                'offline_debt_count'=>$recoveries->whereIn('type',['offline_fee','membership_fee'])->sum('count')],
            'checked_at'=>now()->toIso8601String(), 'connection_status'=>$a->mode === 'simulation' ? 'simulation' : ($a->mode === 'wise_sandbox' && $a->bank ? 'sandbox_connected' : 'not_connected'),
        ]);
    }

    public function coverage(Request $r, BookbollTreasury $service, BookbollWallet $wallet)
    {
        $this->authorizeActor($r);
        return sendSuccess('Bookboll balance breakdown', $wallet->balances($service->account('recorded'),null,true)['coverage']);
    }

    public function payoutBanks(Request $r, BookbollTreasury $service)
    {
        $this->authorizeActor($r);
        return sendSuccess('Company payout banks', $service->payoutBanks($service->account('recorded')));
    }

    public function recipientRequirements(Request $r, WiseTreasuryGateway $wise)
    {
        $this->authorizeActor($r);
        $data = $r->validate(['currency'=>['required','regex:/^[A-Z]{3}$/D'], 'type'=>'nullable|string|max:60',
            'fields'=>'nullable|array|max:80', 'fields.*'=>'nullable|string|max:512']);
        return sendSuccess('Recipient requirements', ['routes'=>$wise->recipientRoutes($data['currency'], $data['type'] ?? null, $data['fields'] ?? [])]);
    }

    public function bankCountries(Request $r)
    {
        $this->authorizeActor($r);
        $countries=\Nnjeim\World\Models\Country::with('currency')->orderBy('name')->get()
            ->filter(fn($c)=>$c->iso2 && $c->currency?->code)
            ->map(fn($c)=>['code'=>strtoupper($c->iso2),'name'=>$c->name,'currency'=>strtoupper($c->currency->code)])->values();
        return sendSuccess('Bank account countries',['countries'=>$countries]);
    }

    public function addPayoutBank(Request $r, BookbollTreasury $service)
    {
        $this->authorizeActor($r);
        if ($r->has('recipient_id')) {
            $data = $r->validate(['recipient_id'=>'required|integer|min:1','review'=>'required|string|size:64','confirmed'=>'accepted']);
        } else {
            $data = $this->validateNewBank($r);
        }
        $account = $service->account('recorded');
        \Illuminate\Support\Facades\DB::transaction(function () use ($r, $service, $account, $data) {
            $bank = $service->addPayoutBank($account, $data);
            AccountAdministration::audit($r, isset($data['recipient_id']) ? 'treasury.bank_linked' : 'treasury.bank_added', 'treasury', $account->id, ['bank_id'=>$bank['id']]);
        });
        return sendSuccess('Company payout bank saved', $service->payoutBanks($account->refresh()));
    }

    private function validateNewBank(Request $r): array
    {
        $data = $r->filled('currency') ? $r->validate([
            'bank_name'=>'required|string|max:150', 'currency'=>['required','regex:/^[A-Z]{3}$/D'],
            'type'=>'required|string|max:60', 'fields'=>'required|array|max:80', 'fields.*'=>'nullable|string|max:512',
        ]) : $r->validate([
            'bank_name'=>'required|string|max:150', 'holder'=>'required|string|max:150',
            'legal_type'=>'sometimes|required|in:PRIVATE,BUSINESS',
            'routing'=>['required','string','regex:/^[0-9]{3}-?[0-9]{3}$/D'],
            'account'=>['required','string','regex:/^[0-9]{5,10}$/D'],
        ], ['routing.regex'=>'Enter a six-digit BSB.', 'account.regex'=>'Enter a bank account number with 5 to 10 digits.']);
        if ($r->has('bank_country')) {
            $r->validate(['bank_country'=>['required','regex:/^[A-Z]{2}$/D']]);
            $country=\Nnjeim\World\Models\Country::with('currency')->where('iso2',$r->input('bank_country'))->first();
            abort_unless($country && strtoupper((string)$country->currency?->code)===($data['currency']??'AUD'),422,'The receiving currency must match the selected bank account country.');
            abort_if(!$r->filled('currency') && $country->iso2!=='AU',422,'Australian bank details require an Australian bank account.');
        }
        return $data;
    }

    public function removePayoutBank(Request $r, string $bank, BookbollTreasury $service)
    {
        $this->authorizeActor($r);
        $account = $service->account('recorded');
        \Illuminate\Support\Facades\DB::transaction(function () use ($r, $service, $account, $bank) {
            $service->removePayoutBank($account, $bank);
            AccountAdministration::audit($r, 'treasury.bank_removed', 'treasury', $account->id, ['bank_id'=>$bank]);
        });
        return sendSuccess('Payout bank removed', $service->payoutBanks($account->refresh()));
    }

    public function selectPayoutBank(Request $r, string $bank, BookbollTreasury $service)
    {
        $this->authorizeActor($r);
        $account = $service->account('recorded');
        \Illuminate\Support\Facades\DB::transaction(function () use ($r, $service, $account, $bank) {
            $service->selectPayoutBank($account, $bank);
            AccountAdministration::audit($r, 'treasury.default_bank_changed', 'treasury', $account->id, ['bank_id'=>$bank]);
        });
        return sendSuccess('Default payout bank saved', $service->payoutBanks($account->refresh()));
    }

    public function sandboxRecipients(Request $r, WiseTreasuryGateway $wise)
    {
        $this->authorizeActor($r);
        $d=$r->validate(['seek'=>'nullable|integer|min:1','recipient_id'=>'sometimes|required|integer|min:1|prohibits:seek']);
        if (isset($d['recipient_id'])) return sendSuccess('Verified Wise recipient', $wise->companyRecipient((int)$d['recipient_id']));
        $page = $wise->sandboxRecipients(isset($d['seek']) ? (int)$d['seek'] : null);
        $account = BookbollTreasuryAccount::where('mode','recorded')->first();
        $linked = collect($account?->payout_banks ?? [])
            ->where('sandbox_profile_id', $page['profile_id'])->pluck('sandbox_recipient_id')->filter();
        foreach ($page['recipients'] as $i => $recipient) {
            $page['recipients'][$i]['linked'] = $linked->contains($recipient['id']);
        }
        return sendSuccess('Sandbox recipient setup', $page);
    }

    public function sandboxAccountStatus(Request $r, WiseTreasuryGateway $wise)
    {
        $this->authorizeActor($r);
        return sendSuccess('Wise sandbox account status', $wise->sandboxAccountStatus());
    }

    private function matchesPaymentSearch(array $row, ?string $search): bool
    {
        $term = trim((string) $search);
        if ($term === '') return true;

        // Statement links fall back to "Payment #123" when there is no public reference.
        // Compare the full ID, including other allocations of the same checkout.
        if ($paymentId = \App\Support\WalletSearch::paymentId($term)) {
            $ids = [$row['payment_id'] ?? null, $row['source_payment_id'] ?? null, $row['credit_payment_id'] ?? null,
                ...($row['allocation_payment_ids'] ?? [])];
            foreach ($ids as $id) {
                if ((int) $id === $paymentId) return true;
            }
        }

        $fields = ['description', 'payment_ref', 'booking_ref', 'listing_name', 'venue_name', 'provider_name', 'checkout_search'];
        $text = implode(' ', array_map(fn($key) => $row[$key] ?? '', $fields));
        return str_contains(mb_strtolower($text), mb_strtolower($term));
    }

    public function statement(Request $r, BookbollTreasury $service, BookbollWallet $wallet)
    {
        $this->authorizeActor($r); $d=$this->filters($r);
        $d+=$r->validate(['movement'=>'nullable|in:credit,issued,spent,returned,bank,advance,adjusted,evidence']);
        $pool=in_array($d['movement']??null,['credit','issued','spent','returned','bank'],true);
        if ($pool) abort_unless(\App\Support\CustomerWalletScope::canViewPool($r->user()), 403);
        // The balance counts individual payments. A checkout can combine several of them.
        $movement = $d['movement'] ?? '';
        $individual = in_array($movement, ['adjusted','evidence'], true);
        $source = $individual ? $wallet->rows() : $wallet->statement($service->account('recorded'),$pool);
        $rows=$source->filter(function ($x) use ($d, $movement, $individual) {
            if ($movement==='adjusted' && $x['reversal_minor']<=0) return false;
            if ($movement==='evidence' && $x['amount_minor']!==null) return false;
            if (!$individual && !empty($d['movement']) && (empty($x['credit_kind']) || ($d['movement']!=='credit' && $x['credit_kind']!==$d['movement']))) return false;
            $date=\Carbon\CarbonImmutable::parse($x['created_at'])->toDateString();
            return $this->matchesPaymentSearch($x, $d['search'] ?? null)
                && (empty($d['from']) || $date >= $d['from']) && (empty($d['to']) || $date <= $d['to'])
                && (empty($d['channel']) || $x['channel'] === $d['channel'])
                && (empty($d['status']) || ($d['status']==='held' ? $x['under_process_minor'] > 0 : ($x['state']===$d['status'] || ($x['refund_status']??null)===$d['status'] || ($individual && $x['adjustment_reason']===$d['status']))));
        })->values();
        $sort=['date'=>'created_at','amount'=>'amount_minor','transaction'=>'description','balance'=>'balance_after_minor','status'=>'state'][$d['sort']??'date'];
        $direction=$d['direction']??'desc';
        if ($individual && $sort==='balance') $sort='reversal_minor';
        if ($movement==='adjusted' && $sort==='state') $sort='adjustment_reason';
        $rows=$rows->sortBy([[$sort,$direction],['key',$direction]])->values();
        $page=(int)($d['page']??1);
        return sendSuccess('Bookboll wallet transactions',['entries'=>new LengthAwarePaginator($rows->forPage($page,25)->values(),$rows->count(),25,$page)]);
    }

    public function preparePayout(Request $r, BookbollTreasury $service)
    {
        $this->authorizeActor($r);
        $d=$r->validate(['bank_id'=>'required|uuid']);
        $account = $service->prepareRecordedBank($d['bank_id']);
        AccountAdministration::audit($r,'treasury.payout_bank_selected','treasury',$account->id,['bank_id'=>$d['bank_id']]);
        return sendSuccess('Payout bank selected');
    }

    public function earnings(Request $r, BookbollEarnings $service)
    {
        $this->authorizeActor($r); $d = $this->filters($r);
        $rows = $service->rows()->filter(function ($x) use ($d) {
            $date = $x['created_at']->toDateString();
            return $this->matchesPaymentSearch($x, $d['search'] ?? null)
                && (empty($d['from']) || $date >= $d['from']) && (empty($d['to']) || $date <= $d['to'])
                && (empty($d['channel']) || $x['channel'] === $d['channel']);
        })->values();
        $page = (int)($d['page'] ?? 1);
        return sendSuccess('Bookboll earnings', ['entries'=>new LengthAwarePaginator($rows->forPage($page,25)->values(),$rows->count(),25,$page)]);
    }

    public function activity(Request $r, BookbollTreasury $service)
    {
        $this->authorizeActor($r); $d = $this->filters($r); $a = $service->account($d['mode'] ?? 'recorded');
        $running = $a->cashEntries()->selectRaw('COALESCE(SUM(amount_minor), 0)')->whereColumn('id', '<=', 'outer_entry.id');
        $q = \App\Models\BookbollTreasuryEntry::from('bookboll_treasury_entries as outer_entry')
            ->whereIn('outer_entry.id', $a->cashEntries()->select('id'))
            ->select('outer_entry.*')->addSelect(['balance_after_minor'=>$running->getQuery()]);
        if (!empty($d['search'])) $q->where('description','like','%'.addcslashes($d['search'],'%_\\').'%');
        if (!empty($d['from'])) $q->whereDate('created_at','>=',$d['from']);
        if (!empty($d['to'])) $q->whereDate('created_at','<=',$d['to']);
        return sendSuccess('Company cash activity',['entries'=>$q->orderBy(['date'=>'created_at','amount'=>'amount_minor','transaction'=>'description','balance'=>'balance_after_minor','status'=>'type'][$d['sort']??'date'],$d['direction']??'desc')->orderBy('id',$d['direction']??'desc')->paginate(25)]);
    }

    public function earning(Request $r, int $id, BookbollEarnings $service)
    {
        $this->authorizeActor($r);
        $payment = $service->query()->find($id);
        abort_unless($payment, 404, 'This payment has no settlement record in Bookboll balance. Its original record is still available in Payments.');
        $entry = app(BookbollWallet::class)->receipt($payment);
        if ($entry['refund_status'] && $entry['refund_status'] !== 'Refund pending') {
            $entry['refund_evidence'] = \App\Support\ReceiptRefundEvidence::breakdown($payment);
        }
        return sendSuccess('Bookboll earnings detail', ['entry'=>$entry+['records'=>app(\App\Services\TransactionRecords::class)->payment($r->user(),$payment)]]);
    }

    public function earningLink(Request $r, int $id, BookbollEarnings $service)
    {
        $this->authorizeActor($r);
        return sendSuccess('Earnings link', ['available'=>$service->query()->whereKey($id)->exists()]);
    }

    public function transfers(Request $r, BookbollTreasury $service)
    {
        $this->authorizeActor($r); $d=$this->filters($r); $a=$service->account($d['mode'] ?? 'recorded');
        $q=$a->transfers();
        if(!empty($d['status'])) $q->where('status',$d['status']);
        if(!empty($d['from'])) $q->whereDate('created_at','>=',$d['from']);
        if(!empty($d['to'])) $q->whereDate('created_at','<=',$d['to']);
        if(!empty($d['search'])) $q->where(fn($q)=>$q->where('id',$d['search'])->orWhere('external_id',$d['search'])->orWhere('notes','like','%'.addcslashes($d['search'],'%_\\').'%'));
        $sent=(int)(clone $q)->where('status','sent')->sum(\Illuminate\Support\Facades\DB::raw('debit_minor-fee_minor'));
        return sendSuccess('Company bank transfers',['sent_minor'=>$sent,'entries'=>$q->orderBy(['date'=>'created_at','amount'=>'debit_minor','transaction'=>'id','balance'=>'debit_minor','status'=>'status'][$d['sort']??'date'],$d['direction']??'desc')->orderBy('id',$d['direction']??'desc')->paginate(25)]);
    }

    public function simulate(Request $r, BookbollTreasury $service)
    {
        $this->authorizeActor($r); $a=$service->startSimulation();
        AccountAdministration::audit($r,'treasury.simulation_opened','treasury',$a->id,[]);
        return sendSuccess('Isolated simulation ready',['account'=>$a]);
    }

    public function quote(Request $r, BookbollTreasury $service)
    {
        $this->authorizeActor($r);
        $d=$r->validate(['mode'=>'required|in:recorded,simulation,wise_sandbox','amount_minor'=>'required|integer|min:100|max:100000000','notes'=>'nullable|string|max:500','bank_id'=>'nullable|uuid']);
        $account = $service->account($d['mode']);
        if (in_array($d['mode'],['wise_sandbox','recorded'],true) && ($account->bank['saved_bank_id'] ?? null)) {
            abort_unless(($account->bank['saved_bank_id'] ?? null) === ($d['bank_id'] ?? null), 409, 'The selected payout bank changed. Select the recipient again.');
        }
        $t=$service->quote($account,(int)$d['amount_minor'],$r->user()->id,$d['notes'] ?? null);
        AccountAdministration::audit($r,'treasury.quoted','treasury_transfer',$t->id,['mode'=>$d['mode'],'debit_minor'=>$t->debit_minor]);
        return sendSuccess('Review transfer',$this->transferData($t,$service));
    }

    public function sandbox(Request $r, BookbollTreasury $service)
    {
        $this->authorizeActor($r);
        $data = $r->validate(['recipient_id'=>'nullable|integer|min:1|prohibits:bank_id', 'bank_id'=>'nullable|uuid']);
        $a=$service->startSandbox(isset($data['recipient_id']) ? (int)$data['recipient_id'] : null, $data['bank_id'] ?? null);
        AccountAdministration::audit($r,'treasury.sandbox_opened','treasury',$a->id,['recipient_id'=>$a->bank['recipient_id']]);
        return sendSuccess('Wise sandbox ready',['account'=>$a]);
    }

    private function transfer(Request $r, int $id): BookbollTreasuryTransfer
    {
        $this->authorizeActor($r);
        return BookbollTreasuryTransfer::findOrFail($id);
    }

    private function transferData(BookbollTreasuryTransfer $t, BookbollTreasury $service): array
    {
        return ['transfer'=>$t,'bank'=>$t->bank_snapshot,'mode'=>$t->account->mode,'fingerprint'=>$service->fingerprint($t),
            'payout_review'=>AccountAdministration::isSuperAdmin(request()->user()) ? ($t->quote['payout_review'] ?? null) : null,
            'reported_target_minor'=>$t->quote['wise_reported_target_minor'] ?? null,
            'target_factor'=>\App\Support\Money::factor($t->target_currency),
            'transfer_fields'=>$t->status === 'quoted' ? ($t->quote['transfer_fields'] ?? []) : [],
            'transfer_values'=>\Illuminate\Support\Arr::dot($t->quote['transfer_details'] ?? []),
            'swift'=>str_starts_with(strtoupper($t->quote['payOut'] ?? ''), 'SWIFT'),
            'fee_source'=>$t->account->mode === 'simulation' ? 'Test fee — not a Wise quote' : 'Wise sandbox quote',
            'wise_url'=>in_array($t->account->mode,['wise_sandbox','recorded'],true) && ctype_digit((string)$t->external_id) ? 'https://wise-sandbox.com/transactions/activities/by-resource/TRANSFER/'.$t->external_id : null,
            'has_receipt'=>(bool)$t->sent_at, 'real_transfers_enabled'=>false,
            'can_cancel'=>in_array($t->account->mode,['wise_sandbox','recorded'],true) && ($t->status==='quoted' || (!$t->sent_at && !in_array($t->status,['cancelled','refunded'],true) && ($t->quote['wise_status'] ?? '')==='incoming_payment_waiting')),
            'wise_status'=>$t->quote['wise_status'] ?? null,'cancel_reason'=>$t->quote['cancel_reason'] ?? null,
            'cancel_requested_at'=>$t->quote['cancel_requested_at'] ?? null,
            'return_error'=>$t->quote['return_error'] ?? null,'checked_at'=>$t->quote['synced_at'] ?? null];
    }

    public function show(Request $r, int $id, BookbollTreasury $service)
    {
        return sendSuccess('Bank transfer',$this->transferData($this->transfer($r,$id),$service));
    }

    public function transferDetails(Request $r, int $id, BookbollTreasury $service)
    {
        $t = $this->transfer($r, $id);
        $data = $r->validate(['fingerprint'=>'required|string|size:64', 'fields'=>'present|array|max:40', 'fields.*'=>'nullable|string|max:512']);
        $t = $service->updateTransferDetails($t, $data['fingerprint'], $data['fields']);
        return sendSuccess('Transfer details checked', $this->transferData($t, $service));
    }

    public function submit(Request $r, int $id, BookbollTreasury $service)
    {
        $t=$this->transfer($r,$id); $d=$r->validate(['confirmed'=>'accepted','fingerprint'=>'required|string|size:64']);
        $t=$service->submit($t,$d['fingerprint']);
        AccountAdministration::audit($r,'treasury.test_transfer_submitted','treasury_transfer',$t->id,['mode'=>$t->account->mode]);
        return sendSuccess('Test transfer reserved',$this->transferData($t,$service));
    }

    public function simulateStatus(Request $r, int $id, BookbollTreasury $service)
    {
        $t=$this->transfer($r,$id); $service->testOnly(); abort_unless($t->account->mode === 'simulation',403);
        $d=$r->validate(['status'=>'required|in:sent,failed,bounced_back,refunded,cancelled','returned_minor'=>'nullable|integer|min:0']);
        $t=$service->transition($t,$d['status'],$d['returned_minor'] ?? null);
        AccountAdministration::audit($r,'treasury.simulated_status','treasury_transfer',$t->id,['status'=>$t->status,'returned_minor'=>$t->returned_minor]);
        return sendSuccess('Simulated outcome saved',$this->transferData($t,$service));
    }

    public function refresh(Request $r, int $id, BookbollTreasury $service)
    {
        $t=$service->refresh($this->transfer($r,$id));
        return sendSuccess('Wise sandbox status',$this->transferData($t,$service));
    }

    public function cancel(Request $r, int $id, BookbollTreasury $service)
    {
        $t=$this->transfer($r,$id);
        $d=$r->validate(['confirmed'=>'accepted','notes'=>'required|string|min:5|max:2000']);
        AccountAdministration::audit($r,'treasury.cancellation_requested','treasury_transfer',$t->id,['reason'=>$d['notes']]);
        $t=$service->cancel($t,$r->user()->id,$d['notes']);
        return sendSuccess('Cancellation checked against Wise records.',$this->transferData($t,$service));
    }

    public function wiseEvidence(Request $r, int $id, WiseTreasuryGateway $wise)
    {
        return sendSuccess('Wise sandbox evidence',$wise->sandboxEvidence($this->transfer($r,$id)));
    }

    public function wiseTest(Request $r, int $id, WiseTreasuryGateway $wise)
    {
        $t=$this->transfer($r,$id);
        $d=$r->validate(['confirmed'=>'accepted','action'=>'required|in:verify_profile,verify_review,processing,funds_converted,outgoing_payment_sent,bounced_back,funds_refunded','review_id'=>'required_if:action,verify_review|nullable|uuid']);
        $result=$wise->sandboxTest($t,$d['action'],$d['review_id'] ?? null);
        AccountAdministration::audit($r,'treasury.wise_sandbox_test','treasury_transfer',$t->id,['action'=>$d['action'],'review_id'=>$d['review_id'] ?? null,'external_id'=>$t->external_id]);
        return sendSuccess('Wise sandbox test requested',$result);
    }

    public function wiseReviews(Request $r, int $id, WiseTreasuryGateway $wise)
    {
        return sendSuccess('Wise sandbox review status',$wise->sandboxReviews($this->transfer($r,$id)));
    }

    public function receipt(Request $r, int $id, WiseTreasuryGateway $gateway)
    {
        $t=$this->transfer($r,$id); abort_unless($t->status === 'sent',409,'A receipt is available after the transfer is sent.');
        if($t->account->mode === 'simulation') {
            return Pdf::loadView('pdfs.bookboll-transfer',['transfer'=>$t,'bank'=>$t->bank_snapshot])->download('SIMULATION-transfer-'.$t->id.'.pdf');
        }
        return response($gateway->receipt($t))->header('Content-Type','application/pdf')->header('Content-Disposition','attachment; filename="wise-sandbox-transfer-'.$t->id.'.pdf"')->header('Cache-Control','private, no-store');
    }

    public function sendLive(Request $r)
    {
        $this->authorizeActor($r);
        abort(423,'Real Wise transfers are disabled in this release. No funds were sent.');
    }
}
