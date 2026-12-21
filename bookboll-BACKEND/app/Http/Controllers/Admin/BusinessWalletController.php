<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\BusinessWalletDebt;
use App\Models\BusinessWalletPayout;
use App\Models\User;
use App\Services\BusinessWalletDirectory;
use App\Services\BusinessWalletLedger;
use App\Services\PayoutNotifications;
use App\Services\BusinessWalletStatement;
use App\Services\ProviderWalletReport;
use App\Services\ProviderPayoutSchedule;
use App\Services\ProviderWisePayouts;
use App\Services\TransactionRecords;
use App\Services\WiseProviderGateway;
use App\Support\AccessScope;
use App\Support\AccountAdministration;
use App\Support\BusinessBankDetails;
use App\Support\BusinessOwnership;
use App\Support\BusinessSupport;
use App\Support\Money;
use App\Support\PaymentRefundAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Nnjeim\World\Models\Country;

class BusinessWalletController extends Controller
{
    private function business(Request $r, int $id): Business
    {
        $b = Business::findOrFail($id);
        abort_unless(PaymentRefundAccess::allows($r->user()) || (AccessScope::isProviderScoped($r->user()) && AccessScope::businessId($r->user()) === $b->id), 403);

        return $b;
    }

    private function wallet(Request $r, int $id): BusinessWallet
    {
        $w = BusinessWallet::findOrFail($id);
        $this->business($r, $w->business_id);

        return $w;
    }

    public function home(Request $r, BusinessWalletDirectory $directory)
    {
        $actor = $r->user();
        abort_if(AccessScope::isPlatform($actor) || !PayoutNotifications::provider($actor), 403);
        $businessId = AccessScope::businessId($actor);
        abort_unless($businessId, 403);
        if ($support = BusinessSupport::session()) {
            // BusinessSupportAccess authenticates the superadmin and effective
            // owner. Keep this read bound to the business they opened.
            $admin = $r->attributes->get('business_support_actor');
            abort_unless($admin && PayoutNotifications::approver($admin)
                && (int) $support->effective_user_id === (int) $actor->id
                && (int) $support->business_id === (int) $businessId, 403);
        }

        $wallets = BusinessWallet::where('business_id', $businessId)->where('currency', 'AUD')->get();
        $wallet = $wallets->first();
        $balances = $next = null;
        if ($wallet) {
            $now = CarbonImmutable::now();
            $balances = $directory->summaries($wallets, $now)->get($wallet->id)['balances'];
            $next = PayoutNotifications::schedule($wallet, [
                'available_minor' => $balances['month_end_minor'],
                'awaiting_payout_minor' => $balances['awaiting_payout_minor'],
                'payout_schedule' => app(ProviderPayoutSchedule::class)->periods($wallet, $now),
            ]);
        }

        return sendSuccess('Wallet and payouts', [
            'currency' => 'AUD',
            'available_minor' => $balances['month_end_minor'] ?? 0,
            'under_process_minor' => $balances['under_process_minor'] ?? 0,
            'request_date' => $next['date'] ?? null,
            'reason' => $next['reason'] ?? null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $r, BusinessWalletLedger $ledger)
    {
        $admin = PaymentRefundAccess::allows($r->user());
        abort_unless($admin || AccessScope::isProviderScoped($r->user()), 403);
        $r->validate(['business_id'=>'nullable|integer|min:1', 'directory'=>'nullable|boolean']);
        $businesses = Business::query()->when(! $admin, fn ($q) => $q->whereKey(AccessScope::businessId($r->user()) ?: 0))->with('country.currency')->orderBy('name')->get();
        $selected = $r->filled('business_id') ? (int)$r->input('business_id') : null;
        abort_if($selected && !$businesses->contains('id',$selected),404);
        $businessIds = $selected ? [$selected] : $businesses->modelKeys();
        $wallets = BusinessWallet::whereIn('business_id', $businessIds)->orderBy('currency')->get();
        $owned = BusinessSupport::session() ? collect() : $businesses
            ->filter(fn ($business) => BusinessOwnership::owns($r->user(), $business))->keyBy('id');
        $recipient = static fn ($bank) => array_intersect_key($bank ?? [], ['bank_name'=>true,'holder'=>true]);
        $directory = $admin && !$selected && $r->boolean('directory')
            ? app(\App\Services\BusinessWalletDirectory::class)->summaries($wallets) : null;
        $settling = \App\Models\Payment::whereIn('financial_context->business_id', $businessIds)
            ->where('financial_context->wallet_version', 2)->where('method', 'online')->whereNotNull('charge_id')
            ->whereIn('type', ['full', 'remaining'])->whereIn('status', ['paid', 'refunded'])
            ->where(fn ($q) => $q->whereNull('processing_cost')->orWhereNull('processing_cost->settlement_payment_minor'))
            ->get(['id', 'booking_id', 'amount', 'currency', 'financial_context']);

        $debts = BusinessWalletDebt::whereIn('business_id', $businessIds)->whereNull('wallet_entry_id')
            ->whereNull('voided_at')->with('booking:id,booking_id')->get();
        $receiptIds = $debts->mapWithKeys(fn ($debt) => [$debt->id => str_starts_with($debt->event_key, 'member-offline:') ? (int) substr($debt->event_key, strlen('member-offline:')) : null]);
        $receiptMembers = app(TransactionRecords::class)->offlineReceiptMembers($r->user(), $receiptIds);

        return sendSuccess('Business wallets', [
            'preview_workspace' => (bool) config('preview.workspace'),
            'can_manage_payouts' => $admin && ! BusinessSupport::session(),
            'can_edit_schedule' => $admin && $r->user()->hasRole('super_admin') && !BusinessSupport::session(),
            'pending_settlements'=>$settling->map(fn ($p) => ['payment_id'=>$p->id, 'business_id'=>$p->financial_context['business_id'],
                'booking_id'=>$p->booking_id, 'amount'=>$p->amount, 'currency'=>$p->currency]),
            'businesses' => $businesses->map(fn ($b) => ['id' => $b->id, 'name' => $b->name, 'currency' => $b->country?->currency?->code ?: 'QAR',
                'bank_last4' => substr($b->wallet_bank_profile['bank']['iban'] ?? $b->wallet_bank_profile['bank']['account'] ?? '', -4),
                'bank_country' => $b->wallet_bank_profile['bank']['country'] ?? null, 'auto_payout' => $b->wallet_bank_profile['auto_payout'] ?? true,
                'can_edit_bank' => $owned->has($b->id),
                'recipient' => $owned->has($b->id) ? $recipient($b->wallet_bank_profile['bank'] ?? []) : null]),
            'pending_debts' => $debts->map(fn ($d) => ['id'=>$d->id, 'business_id'=>$d->business_id, 'booking_id'=>$d->booking_id, 'member_id'=>$receiptMembers->get($receiptIds->get($d->id)), 'receipt_id'=>$receiptMembers->has($receiptIds->get($d->id)) ? $receiptIds->get($d->id) : null, 'booking_ref'=>$d->type==='membership_fee'?'Offline membership collection':$d->booking?->booking_id, 'currency'=>$d->currency, 'amount_minor'=>$d->amount_minor, 'minor_factor'=>Money::factor($d->currency), 'created_at'=>$d->created_at]),
            'wallets' => $wallets->map(fn ($w) => array_merge($w->toArray(),
                ['recipient'=>$owned->has($w->business_id) ? $recipient($w->bank_details) : null],
                $directory?->get($w->id) ?? ['basis'=>$w->entries()->where('metadata->settlement_version', 2)->exists() ? 'stripe_settlement' : 'original_records', 'balances' => $ledger->balances($w)], ['minor_factor' => Money::factor($w->currency)])),
            'pending_payouts' => $admin ? BusinessWalletPayout::with('wiseTransfer')->whereIn('wallet_id', $wallets->modelKeys())
                ->where(fn($q)=>$q->where('status','pending')->orWhereHas('wiseTransfer',fn($q)=>$q->whereIn('status',['return_pending','needs_review','cancellation_pending'])->whereNull('resolved_at')))
                ->oldest('id')->get()->map(function ($p) use ($wallets, $businesses) {
                $w = $wallets->find($p->wallet_id);

                return ['id' => $p->id, 'wallet_id' => $w->id, 'business_id' => $w->business_id, 'business_name' => $businesses->find($w->business_id)?->name, 'currency' => $w->currency, 'minor_factor' => Money::factor($w->currency), 'amount_minor' => $p->amount_minor, 'cycle' => $p->cycle,
                    'period_label'=>$p->period_label,'status'=>$p->status,'wise'=>app(ProviderWisePayouts::class)->view($p->wiseTransfer)];
            }) : [],
            'countries' => Country::orderBy('name')->get(['iso2', 'name'])->map(fn ($c) => ['code' => $c->iso2, 'name' => $c->name, 'mode' => BusinessBankDetails::mode($c->iso2)]),
        ]);
    }

    private function scheduleScope(Request $r): array
    {
        abort_unless($r->user()->hasRole('super_admin') && PaymentRefundAccess::allows($r->user()) && !BusinessSupport::session(),403);
        $d = $r->validate(['business_id'=>'required|integer|min:0']);
        $id = (int)$d['business_id'];
        if ($id) $this->business($r,$id);
        return [$id, $id ? (BusinessWallet::where('business_id',$id)->where('currency','AUD')->value('timezone') ?: 'Asia/Qatar') : 'Asia/Qatar'];
    }

    public function schedule(Request $r, ProviderPayoutSchedule $schedule)
    {
        [$id,$timezone] = $this->scheduleScope($r);
        return sendSuccess('Provider payout schedule',$schedule->settings($id,$timezone));
    }

    public function saveSchedule(Request $r, ProviderPayoutSchedule $schedule)
    {
        [$id,$timezone] = $this->scheduleScope($r);
        $values = $r->validate(['frequency'=>'required|in:monthly,twice_monthly,inherit',
            'minimum_minor'=>'required|integer|min:0|max:99999999','paused'=>'required|boolean',
            'effective_month'=>'required|date_format:Y-m']);
        return sendSuccess('Payout schedule saved',$schedule->save($id,$timezone,$values,$r->user()->id));
    }

    public function open(Request $r, BusinessWalletLedger $ledger)
    {
        abort_if(config('business_wallet.settlement_currency', true), 409, 'Wallet currency is set automatically by the actual Stripe settlement. You can add bank details before your first payment.');
        $d = $r->validate(['business_id' => 'required|integer', 'currency' => 'required|string|size:3']);
        $b = $this->business($r, $d['business_id']);
        abort_unless(BusinessOwnership::owns($r->user(), $b) || PaymentRefundAccess::allows($r->user()), 403);
        abort_if(BusinessSupport::session(), 403);

        return sendSuccess('Wallet opened', ['wallet' => $ledger->wallet($b->id, strtoupper($d['currency']))]);
    }

    public function forBooking(Request $r, int $id)
    {
        $admin = PaymentRefundAccess::allows($r->user());
        abort_unless($admin || AccessScope::isProviderScoped($r->user()),403);
        $wallet = BusinessWallet::when(!$admin,fn($q)=>$q->where('business_id',AccessScope::businessId($r->user())?:0))
            ->whereHas('entries',fn($q)=>$q->where('booking_id',$id))->latest('id')->first();
        return sendSuccess('Booking wallet',['wallet'=>$wallet?['id'=>$wallet->id,'business_id'=>$wallet->business_id,'currency'=>$wallet->currency]:null]);
    }

    public function records(Request $r, int $id, int $entry)
    {
        $row = $this->wallet($r,$id)->entries()->findOrFail($entry);
        return sendSuccess('Transaction records',app(\App\Services\TransactionRecords::class)->walletEntry($r->user(),$row));
    }

    public function forPayment(Request $r, int $id)
    {
        $admin = PaymentRefundAccess::allows($r->user());
        abort_unless($admin || AccessScope::isProviderScoped($r->user()),403);
        $entries = \App\Models\BusinessWalletEntry::with('wallet:id,business_id,currency')
            ->when(!$admin,fn($q)=>$q->whereHas('wallet',fn($w)=>$w->where('business_id',AccessScope::businessId($r->user()) ?: 0)))
            ->where(function($q) use ($id) {
                $q->where('payment_id',$id)->orWhere('metadata->charge_record_id',$id)->orWhere('metadata->credit_payment_id',$id)
                    ->orWhereIn('id',\App\Models\BusinessWalletDebt::where('charge_record_id',$id)->select('wallet_entry_id'));
            })->orderByRaw("CASE WHEN type = 'online_payment' THEN 0 ELSE 1 END")->oldest('id')->get();
        $entry = $entries->first();
        $labels = ['refund'=>'Refund adjustment','refund_failed'=>'Refund reversal','retained_fee'=>'Cancellation fee adjustment',
            'processor_reversal'=>'Processor adjustment','processor_recovery'=>'Processor recovery','dispute_fee'=>'Dispute fee adjustment','adjustment'=>'Wallet adjustment'];
        return sendSuccess('Payment wallet',['wallet'=>$entry ? ['id'=>$entry->wallet_id,'entry'=>$entry->id,'business_id'=>$entry->wallet->business_id,'currency'=>$entry->wallet->currency] : null,
            'adjustments'=>$entries->filter(fn($row)=>isset($labels[$row->type]))->map(fn($row)=>[
                'entry'=>$row->id,'id'=>$row->wallet_id,'business_id'=>$row->wallet->business_id,'currency'=>$row->wallet->currency,'label'=>$labels[$row->type],
            ])->values()->all()]);
    }

    public function entries(Request $r, int $id, BusinessWalletLedger $ledger)
    {
        $w = $this->wallet($r, $id);
        $d = $r->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d'.($r->filled('from') ? '|after_or_equal:from' : ''), 'type' => 'nullable|string|max:40', 'channel' => 'nullable|in:marketplace,site,admin', 'state' => 'nullable|in:held,available,next_month', 'page' => 'nullable|integer|min:1', 'search' => 'nullable|string|max:100', 'booking_id' => 'nullable|integer|min:1', 'payment_id'=>'nullable|integer|min:1', 'entry_id'=>'nullable|integer|min:1', 'payout_id'=>'nullable|integer|min:1', 'sort'=>'nullable|in:date,amount,transaction,balance','direction'=>'nullable|in:asc,desc','statement'=>'nullable|boolean']);
        $q = $w->entries()->with(['booking:id,booking_id,listing_id,venue_id,date,start_time,end_time,status,financial_context', 'booking.listing:id,name', 'booking.venue:id,name', 'payment:id,payment_id,processing_cost,financial_context,amount,currency'])->orderByDesc('id');
        if (! empty($d['booking_id'])) {
            $q->where('booking_id', $d['booking_id']);
        }
        if (!empty($d['entry_id'])) $q->whereKey($d['entry_id']);
        if (!empty($d['payment_id'])) $q->where(fn($q)=>$q->where('payment_id', $d['payment_id'])->orWhere('metadata->credit_payment_id',$d['payment_id']));
        $search = trim($d['search'] ?? '');
        if ($search !== '') {
            $like = \App\Support\WalletSearch::like($search);
            $paymentId = \App\Support\WalletSearch::paymentId($search);
            $q->where(function ($q) use ($like, $paymentId) {
                if ($paymentId) {
                    $q->where('payment_id', $paymentId)->orWhere('metadata->credit_payment_id', $paymentId);
                }
                $q->orWhere('description', 'like', $like)
                    ->orWhereHas('booking', fn ($b) => $b->where('booking_id', 'like', $like))
                    ->orWhereHas('payment', fn ($p) => $p->where('payment_id', 'like', $like))
                    ->orWhereHas('booking.listing', fn ($l) => $l->where('name', 'like', $like))
                    ->orWhereHas('booking.venue', fn ($v) => $v->where('name', 'like', $like));
            });
        }
        $statementSummary = null;
        if ($r->boolean('statement')) {
            $entries = app(BusinessWalletStatement::class)->paginate($w,$d,$q,$statementSummary);
        } else {
        if (! empty($d['from'])) {
            $q->where('created_at', '>=', CarbonImmutable::parse($d['from'], $w->timezone)->startOfDay()->setTimezone(config('app.timezone')));
        }
        if (! empty($d['to'])) {
            $q->where('created_at', '<=', CarbonImmutable::parse($d['to'], $w->timezone)->endOfDay()->setTimezone(config('app.timezone')));
        }
        foreach (['type', 'channel'] as $field) {
            if (! empty($d[$field])) {
                $q->where($field, $d[$field]);
            }
        }
        if (($d['state'] ?? '') === 'next_month') {
            $q->processingAt(now());
        } elseif (! empty($d['state'])) {
            $d['state'] === 'held' ? $q->processingAt(now()) : $q->releasedBy(now());
        }
        $entries = $q->paginate(50);
        }
        $payoutRows = $w->payouts()->with('wiseTransfer')->when($d['payout_id'] ?? null, fn ($q, $id) => $q->whereKey($id))->latest('id')->limit(100)->get();
        $replacements = BusinessWalletPayout::whereIn('replacement_of',$payoutRows->modelKeys())->pluck('id','replacement_of');
        $payouts = $payoutRows->map(fn ($p) => $p->makeHidden('wiseTransfer')->toArray() + [
            'bank_country' => $p->bank_snapshot['country'] ?? null, 'bank_name' => $p->bank_snapshot['bank_name'] ?? null,
            'bank_last4' => substr($p->bank_snapshot['iban'] ?? $p->bank_snapshot['account'] ?? '', -4), 'has_receipt' => (bool) ($p->receipt_path || $p->wiseTransfer?->sent_at),
            'wise'=>app(ProviderWisePayouts::class)->view($p->wiseTransfer),
            'replacement_id'=>$replacements->get($p->id)]);

        app(TransactionRecords::class)->attachWalletLinks($r->user(), $entries->getCollection());
        $venues = AccessScope::allowedVenueIds($r->user());
        $listings = AccessScope::pinnedListingIds($r->user());
        $platform = AccessScope::isPlatform($r->user());
        $entries->getCollection()->each(function ($e) use ($r, $w, $venues, $listings, $platform) {
            if ($creditPayment=$e->metadata['credit_payment_id']??null) {
                // Show the venue's booking tender, not the unrelated event joiner's receipt.
                $e->setRelation('payment', \App\Models\Payment::find($creditPayment,['id','payment_id','financial_context','amount','currency','method','status']));
                $e->setAttribute('refund',null);
                if (!$platform) {
                    $e->setAttribute('metadata', \Illuminate\Support\Arr::except($e->metadata??[],['source_payment_id']));
                    $e->setAttribute('payment_id',$creditPayment);
                    $e->setAttribute('allocation_payment_ids',[$creditPayment]);
                }
            }
            $e->setAttribute('original_minor_factor', Money::factor($e->metadata['original_currency'] ?? $e->payment?->currency ?? $w->currency));
            $b = $e->booking;
            $e->setAttribute('can_view_booking', $b && AccessScope::canReadBooking($r->user(), $b)
                && (! $listings || in_array((int) $b->listing_id, $listings, true))
                && ($platform || empty($b->financial_context) || (($b->financial_context['operator'] ?? '') === 'provider' && (int) ($b->financial_context['business_id'] ?? 0) === (int) $w->business_id)));
            $e->setAttribute('related_bookings',collect($e->related_bookings??[])->filter(fn($booking)=>AccessScope::canReadBooking($r->user(),$booking)
                && (!$listings || in_array((int)$booking->listing_id,$listings,true))
                && ($platform || empty($booking->financial_context) || (($booking->financial_context['operator']??'')==='provider' && (int)($booking->financial_context['business_id']??0)===(int)$w->business_id)))
                ->map(fn($booking)=>['id'=>$booking->id,'booking_id'=>$booking->booking_id,'date'=>$booking->date,'start_time'=>$booking->start_time,'end_time'=>$booking->end_time,'status'=>$booking->status,'listing'=>$booking->listing?->only(['id','name']),'venue'=>$booking->venue?->only(['id','name'])])->values());
            // The wallet needs a booking summary, not the internal financial snapshot.
            $b?->makeHidden('financial_context');
        });
        $balances = $ledger->balances($w);
        return sendSuccess('Wallet ledger', ['entries' => $entries, 'statement_summary'=>$statementSummary, 'payouts' => $payouts,
            'balances'=>$balances,'overview'=>$r->boolean('overview') ? app(ProviderWalletReport::class)->overview($w,$balances) : null]);
    }

    public function report(Request $r, int $id, ProviderWalletReport $reports)
    {
        $w = $this->wallet($r,$id);
        $d = $r->validate(['month'=>'required_without:payout_id|date_format:Y-m','payout_id'=>'required_without:month|integer|min:1','format'=>'sometimes|in:pdf,csv,detailed']);
        if (isset($d['format'])) abort_unless($r->user()->hasCapability(\App\Support\Capabilities::EXPORT_PAYMENTS),403);
        $payout = isset($d['payout_id']) ? $w->payouts()->findOrFail($d['payout_id']) : null;
        if (($d['format']??null)==='detailed') {
            abort_unless($payout,422,'Select a payout for a detailed report.');
            return $reports->pdf($w,$payout,true)->download('wallet-'.$id.'-payout-'.$payout->id.'-detailed.pdf');
        }
        $report = ($payout ? $reports->payout($w,$payout) : $reports->month($w,$d['month']))
            + ['currency'=>$w->currency,'timezone'=>$w->timezone,'wallet'=>$w->id];
        $name = 'wallet-'.$id.'-'.($payout ? 'payout-'.$payout->id : $d['month']);
        if (($d['format']??null)==='pdf') {
            return \Barryvdh\DomPDF\Facade\Pdf::loadView('pdfs.provider-wallet',$report)->download($name.'.pdf');
        }
        if (($d['format']??null)==='csv') {
            return response()->streamDownload(function () use ($report) {
                $out = fopen('php://output','w');
                fputcsv($out,[$report['title'],$report['estimated']?'Reconstructed history':'Recorded statement'],',', '"', '');
                fputcsv($out,['Entry','Date ('.$report['timezone'].')','Movement',$report['currency']],',','"','');
                foreach ($report['rows'] as $row) fputcsv($out,[$row['entry'],$row['date'],$row['label'].(empty($row['reference'])?'':' · '.$row['reference']),number_format($row['amount']/100,2,'.','')],',','"','');
                foreach ($report['adjustments'] as $label=>$value) fputcsv($out,['','',$label,number_format($value/100,2,'.','')],',','"','');
                fputcsv($out,['','','Total',number_format($report['total']/100,2,'.','')],',','"','');
                if ($t=$report['transfer'] ?? null) {
                    // Transfer metadata is separate from the signed statement amounts.
                    fputcsv($out,['Wise #'.$t['reference'],$t['status'],'Transfer fee / bank amount / returned ('.$report['currency'].')',''],',','"','');
                    fputcsv($out,['','',implode(' / ',array_map(fn($n)=>number_format($n/100,2,'.',''),[$t['fee'],$t['target'],$t['returned']])),''],',','"','');
                }
                fclose($out);
            },$name.'.csv',['Content-Type'=>'text/csv']);
        }
        return sendSuccess('Wallet report',$report);
    }

    public function businessBank(Request $r, int $id)
    {
        $b = $this->business($r, $id);
        abort_unless(!BusinessSupport::session() && BusinessOwnership::owns($r->user(), $b), 403, 'Only an active business owner may change bank details.');
        $r->validate(['bank'=>'required|array', 'confirmed'=>'accepted', 'auto_payout'=>'required|boolean']);
        $bank = BusinessBankDetails::validate($r->input('bank'));
        DB::transaction(function () use ($r, $b, $bank) {
            $b = Business::whereKey($b->id)->lockForUpdate()->firstOrFail();
            $this->requireLockedBankOwner($r, $b);
            $b->forceFill(['wallet_bank_profile'=>['bank'=>$bank, 'auto_payout'=>$r->boolean('auto_payout'), 'updated_by'=>$r->user()->id, 'updated_at'=>now()->toIso8601String()]])->save();
            AccountAdministration::audit($r, 'business.wallet_bank_changed', 'business', $b->id, ['future_wallets'=>true, 'last4'=>substr($bank['iban'] ?? $bank['account'], -4), 'country'=>$bank['country']]);
        });
        return sendSuccess('Bank details saved for future settlement wallets. Existing payout requests are unchanged.');
    }

    public function bank(Request $r, int $id)
    {
        $w = $this->wallet($r, $id);
        $b = $this->business($r, $w->business_id);
        abort_unless(! BusinessSupport::session() && BusinessOwnership::owns($r->user(), $b), 403, 'Only an active business owner may change bank details.');
        $r->validate(['bank' => 'required|array', 'confirmed' => 'accepted', 'auto_payout' => 'required|boolean']);
        $bank = BusinessBankDetails::validate($r->input('bank'));
        DB::transaction(function () use ($w, $b, $r, $bank) {
            $b = Business::whereKey($b->id)->lockForUpdate()->firstOrFail();
            $this->requireLockedBankOwner($r, $b);
            $b->forceFill(['wallet_bank_profile'=>['bank'=>$bank, 'auto_payout'=>$r->boolean('auto_payout'), 'updated_by'=>$r->user()->id, 'updated_at'=>now()->toIso8601String()]])->save();
            $w = BusinessWallet::whereKey($w->id)->lockForUpdate()->firstOrFail();
            $before = ['last4' => $w->bank_last4, 'country' => $w->bank_country, 'auto_payout' => $w->auto_payout];
            $w->update(['bank_details' => $bank, 'bank_country' => $bank['country'], 'bank_last4' => substr($bank['iban'] ?? $bank['account'], -4),
                'bank_updated_by' => $r->user()->id, 'bank_updated_at' => now(), 'auto_payout' => $r->boolean('auto_payout')]);
            AccountAdministration::audit($r, 'business.wallet_bank_changed', 'business', $w->business_id, ['wallet_id' => $w->id, 'before' => $before, 'after' => ['last4' => $w->bank_last4, 'country' => $w->bank_country, 'auto_payout' => $w->auto_payout]]);
        });

        return sendSuccess('Bank details saved. Existing payout requests keep their reviewed bank details.');
    }

    /** The business lock serializes bank changes against team membership changes. */
    private function requireLockedBankOwner(Request $r, Business $b): void
    {
        $actor = User::whereKey($r->user()->id)->lockForUpdate()->firstOrFail();
        $membership = $actor->businessMemberships()->where('business_id', $b->id)->lockForUpdate()->first();
        $owns = $membership ? $membership->manages() : ($b->owner_id === $actor->id && $actor->hasRole('provider_admin'));
        abort_unless($actor->status === User::ACTIVE && $owns && !BusinessSupport::session(), 403,
            'Only an active business owner may change bank details.');
    }

    public function payout(Request $r, int $id, BusinessWalletLedger $ledger)
    {
        $p = BusinessWalletPayout::findOrFail($id);
        $w = $this->wallet($r, $p->wallet_id);
        abort_unless(PaymentRefundAccess::allows($r->user()) && ! BusinessSupport::session(), 403);

        $super = AccountAdministration::isSuperAdmin($r->user());
        $wise = $super && app(ProviderWisePayouts::class)->eligible($p);
        $pending = !$p->wiseTransfer?->submitted_at && $p->status === 'pending';
        $canPay = $pending && $p->amount_minor > 0 && $ledger->balances($w)['available_minor'] >= 0
            && $ledger->pendingProcessingCosts($w) === 0;
        $review = null;
        if ($pending) {
            $checks = app(\App\Services\PayoutReconciliation::class);
            $balances = app(\App\Services\CustomerBookingCredit::class)->payoutBalances();
            $cash = $super && $p->sandbox_only && $w->currency === 'AUD' ? $checks->sandboxCash() : null;
            $review = $checks->review($cash, $w->currency === 'AUD' ? $p->amount_minor : 0, $balances);
            if (!$canPay) $review['blocked_reason'] = 'Check the provider balance and pending fees before paying out.';
            if (($wise || $review['total_minor'] > 0) && $cash === null && !$review['blocked_reason']) {
                $review['blocked_reason'] = 'Bank balance unavailable. Verify coverage of protected funds before approving.';
            }
            $canPay = !$review['blocked_reason'];
        }
        return sendSuccess('Review payout', ['payout' => $p->withoutRelations()->toArray(), 'bank' => $p->bank_snapshot,
            'payout_review' => $super ? $review : null,
            'replacement_id'=>BusinessWalletPayout::where('replacement_of',$p->id)->value('id'),
            'can_replace'=>$r->user()->hasRole('super_admin') && in_array($p->status,['cancelled','returned'],true)
                && (!$p->wiseTransfer?->submitted_at || $p->wiseTransfer?->resolved_at)
                && !BusinessWalletPayout::where('replacement_of',$p->id)->exists(),
            'wise'=>app(ProviderWisePayouts::class)->view($p->wiseTransfer),
            'can_use_wise'=> $wise,
            'can_pay' => $canPay,
            'fingerprint' => hash('sha256', json_encode([$p->id, $p->amount_minor, $p->bank_snapshot, $p->status]))]);
    }

    public function paid(Request $r, int $id, BusinessWalletLedger $ledger)
    {
        $p = BusinessWalletPayout::findOrFail($id);
        $this->wallet($r, $p->wallet_id);
        abort_unless(PaymentRefundAccess::allows($r->user()) && ! BusinessSupport::session(), 403);
        $d = $r->validate(['fingerprint' => 'required|string|size:64', 'confirmed' => 'accepted', 'notes' => 'nullable|string|max:2000', 'receipt' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120']);
        abort_unless(hash_equals(hash('sha256', json_encode([$p->id, $p->amount_minor, $p->bank_snapshot, $p->status])), $d['fingerprint']), 409, 'This payout changed. Review it again.');
        $path = $r->hasFile('receipt') ? $r->file('receipt')->store('business-payout-receipts', 'local') : null;
        abort_if($r->hasFile('receipt') && ! $path, 500, 'The receipt could not be stored. The payout was not marked paid.');
        try {
            $paid = $ledger->markPaid($p, $r->user()->id, $d['notes'] ?? '', $path);
        } catch (\Throwable $e) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }throw $e;
        }

        return sendSuccess('Payout marked paid', ['payout' => $paid]);
    }

    public function cancel(Request $r, int $id)
    {
        $p = BusinessWalletPayout::findOrFail($id);
        $this->wallet($r, $p->wallet_id);
        abort_unless(PaymentRefundAccess::allows($r->user()) && ! BusinessSupport::session(), 403);
        $d = $r->validate(['notes' => 'required|string|min:5|max:2000']);
        DB::transaction(function () use ($p, $d, $r) {
            BusinessWallet::whereKey($p->wallet_id)->lockForUpdate()->firstOrFail();
            $p = BusinessWalletPayout::whereKey($p->id)->lockForUpdate()->firstOrFail();
            abort_unless($p->status === 'pending', 409, 'Only pending requests can be cancelled.');
            abort_if($p->wiseTransfer()->whereNotNull('submitted_at')->exists(), 409, 'This payout is with Wise. Refresh its status; a submitted transfer cannot be cancelled as a manual request.');
            $p->update(['status' => 'cancelled', 'notes' => $d['notes']]);
            \App\Services\PayoutNotifications::changed($p);
            AccountAdministration::audit($r, 'business.payout_cancelled', 'business', $p->wallet->business_id, ['payout_id' => $p->id, 'reason' => $d['notes']]);
        });

        return sendSuccess('Request cancelled. Its reservation is released. This month will not be retried automatically.');
    }

    public function replacement(Request $r, int $id, BusinessWalletLedger $ledger)
    {
        abort_unless($r->user()->hasRole('super_admin') && !BusinessSupport::session(),403);
        $r->validate(['confirmed'=>'accepted','notes'=>'required|string|min:5|max:2000']);
        $p = BusinessWalletPayout::findOrFail($id); $this->wallet($r,$p->wallet_id);
        $replacement = $ledger->replacement($p);
        AccountAdministration::audit($r,'business.payout_replacement','business',$p->wallet->business_id,
            ['original_id'=>$p->id,'payout_id'=>$replacement->id,'reason'=>$r->input('notes'),'amount_minor'=>$replacement->amount_minor]);
        return sendSuccess('Replacement request created. Review the recalculated amount and saved bank account before approval.',['payout'=>$replacement]);
    }

    public function receipt(Request $r,int $id)
    {
        $p = BusinessWalletPayout::findOrFail($id);
        $this->wallet($r,$p->wallet_id);
        if ($p->wiseTransfer?->sent_at) {
            return response(app(WiseProviderGateway::class)->providerReceipt($p->wiseTransfer), 200,
                ['Content-Type'=>'application/pdf', 'Content-Disposition'=>'attachment; filename="wise-sandbox-payout-'.$p->id.'.pdf"', 'Cache-Control'=>'private, no-store']);
        }
        abort_unless($p->receipt_path && Storage::disk('local')->exists($p->receipt_path),404);

        return Storage::disk('local')->download($p->receipt_path);
    }

    public function wise(Request $r, int $id, ProviderWisePayouts $service)
    {
        $p = BusinessWalletPayout::findOrFail($id);
        $this->wallet($r, $p->wallet_id);
        return sendSuccess('Bank transfer', ['wise'=>$service->view($p->wiseTransfer), 'real_transfers_enabled'=>false]);
    }

    public function wiseAction(Request $r, int $id, string $action, ProviderWisePayouts $service)
    {
        abort_unless($r->user()->hasRole('super_admin') && !BusinessSupport::session(), 403);
        $p = BusinessWalletPayout::findOrFail($id);
        $this->wallet($r, $p->wallet_id);
        if ($action === 'quote') $t = $service->quote($p, $r->user()->id);
        elseif ($action === 'submit') {
            $d = $r->validate(['confirmed'=>'accepted', 'fingerprint'=>'required|string|size:64']);
            $t = $service->submit($p, $d['fingerprint']);
        } elseif ($action === 'refresh') $t = $service->refresh($p->wiseTransfer()->firstOrFail());
        elseif ($action === 'cancel') {
            $d = $r->validate(['confirmed'=>'accepted','notes'=>'required|string|min:5|max:2000']);
            AccountAdministration::audit($r,'business.payout_cancellation_requested','business',$p->wallet->business_id,['payout_id'=>$p->id,'reason'=>$d['notes']]);
            $t = $service->requestCancellation($p,$r->user()->id,$d['notes']);
        }
        elseif (in_array($action, ['evidence','sandbox-test'], true)) {
            $t = $p->wiseTransfer()->firstOrFail();
            $gateway = app(\App\Services\WiseProviderGateway::class);
            if ($action === 'evidence') return sendSuccess('Wise sandbox evidence', $gateway->providerEvidence($t));
            $d = $r->validate(['confirmed'=>'accepted', 'state'=>'required|in:processing,funds_converted,outgoing_payment_sent']);
            $result = $gateway->providerSimulation($t, $d['state']);
            AccountAdministration::audit($r, 'business.wise_sandbox_test', 'business', $p->wallet->business_id,
                ['payout_id'=>$p->id, 'transfer_id'=>$t->external_id, 'requested_state'=>$d['state']]);
            return sendSuccess('Wise sandbox test requested', $result);
        }
        else abort(404);
        AccountAdministration::audit($r, 'business.wise_sandbox_'.$action, 'business', $p->wallet->business_id,
            ['payout_id'=>$p->id, 'transfer_id'=>$t->external_id, 'status'=>$t->status]);
        return sendSuccess('Bank transfer updated', ['wise'=>$service->view($t), 'real_transfers_enabled'=>false]);
    }
}
