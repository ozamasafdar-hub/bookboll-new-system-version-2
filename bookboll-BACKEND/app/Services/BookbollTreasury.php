<?php
namespace App\Services;

use App\Models\{BookbollTreasuryAccount, BookbollTreasuryEntry, BookbollTreasuryTransfer};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BookbollTreasury
{
    public function __construct(private WiseTreasuryGateway $wise) {}

    public function account(string $mode): BookbollTreasuryAccount
    {
        abort_unless(in_array($mode, ['recorded', 'simulation', 'wise_sandbox'], true), 422);
        if ($mode !== 'recorded') $this->testOnly();
        return BookbollTreasuryAccount::firstOrCreate(['mode'=>$mode], ['currency'=>'AUD']);
    }

    public function testOnly(): void
    {
        abort_unless(config('preview.workspace') || app()->environment('testing'), 403, 'Transfer testing is only available in the isolated preview workspace.');
    }

    private function bankSummary(array $bank): array
    {
        return [
            'id'=>$bank['id'], 'holder'=>$bank['holder'], 'bank_name'=>$bank['bank_name'], 'linked'=>$bank['linked'] ?? false,
            'country'=>$bank['country'] ?? (isset($bank['routing']) ? 'AU' : null), 'currency'=>$bank['currency'] ?? 'AUD',
            'last4'=>$bank['last4'] ?? substr($bank['account'], -4),
        ];
    }

    public function payoutBanks(BookbollTreasuryAccount $account): array
    {
        return [
            'banks'=>array_map(fn ($bank) => $this->bankSummary($bank), $account->payout_banks ?? []),
            'default_id'=>$account->bank['saved_bank_id'] ?? $account->bank['id'] ?? null,
        ];
    }

    public function addPayoutBank(BookbollTreasuryAccount $account, array $input): array
    {
        return DB::transaction(function () use ($account, $input) {
            $account = BookbollTreasuryAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
            $banks = $account->payout_banks ?? [];
            if (isset($input['recipient_id'])) {
                $input = $this->wise->companyRecipient((int)$input['recipient_id'], $input['review']);
                foreach ($banks as $index => $bank) {
                    $sameAccount = ($bank['routing'] ?? null) === $input['routing'] && ($bank['account'] ?? null) === $input['account'];
                    if ($sameAccount && empty($bank['sandbox_recipient_id'])) {
                        abort_unless(trim($bank['holder']) === $input['holder'], 409, 'Check the account holder on the saved bank before linking.');
                        $linked = $input + ['id'=>$bank['id']];
                        $banks[$index] = $linked;
                        $account->payout_banks = $banks;
                        if (($account->bank['id'] ?? null) === $bank['id']) $this->useBank($account, $linked);
                        $account->save();
                        return $this->bankSummary($linked);
                    }
                    abort_if((($bank['sandbox_profile_id'] ?? null) === $input['sandbox_profile_id']
                        && ($bank['sandbox_recipient_id'] ?? null) === $input['sandbox_recipient_id'])
                        || ($bank['identity'] ?? null) === $input['identity']
                        || $sameAccount,
                        422, 'This recipient is already saved. Choose it from Saved banks.');
                }
            } elseif (isset($input['type'])) {
                $input = $this->wise->registerInternationalBank($input);
                foreach ($banks as $bank) {
                    abort_if(($bank['identity'] ?? null) === $input['identity'], 422, 'This bank account has already been saved.');
                }
            } else {
                $input['routing'] = str_replace('-', '', $input['routing']);
                foreach ($banks as $bank) {
                    abort_if(($bank['routing'] ?? null) === $input['routing'] && $bank['account'] === $input['account'],
                        422, 'This bank account has already been saved.');
                }
            }
            $bank = $input + ['id'=>(string) Str::uuid()];
            $banks[] = $bank;
            $account->payout_banks = $banks;
            if (count($banks) === 1) $this->useBank($account, $bank);
            $account->save();

            return $this->bankSummary($bank);
        });
    }

    public function selectPayoutBank(BookbollTreasuryAccount $account, string $id): void
    {
        DB::transaction(function () use ($account, $id) {
            $account = BookbollTreasuryAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
            $bank = collect($account->payout_banks)->firstWhere('id', $id);
            abort_unless($bank, 404, 'This company bank account could not be found.');
            $this->useBank($account, $bank);
            $account->save();
        });
    }

    public function removePayoutBank(BookbollTreasuryAccount $account, string $id): void
    {
        DB::transaction(function () use ($account, $id) {
            $account = BookbollTreasuryAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
            $banks = collect($account->payout_banks);
            abort_unless($banks->contains('id', $id), 404, 'This bank account has already been removed.');
            $banks = $banks->where('id', '!=', $id)->values();
            $account->payout_banks = $banks->all();
            if (($account->bank['saved_bank_id'] ?? $account->bank['id'] ?? null) === $id) {
                if ($banks->isNotEmpty()) $this->useBank($account, $banks->first());
                else {
                    $account->bank = null;
                    $simulation = BookbollTreasuryAccount::where('mode', 'simulation')->lockForUpdate()->first();
                    if (($simulation?->bank['id'] ?? null) === $id) $simulation->update(['bank'=>null]);
                }
            }
            $account->save();
            $sandbox = BookbollTreasuryAccount::where('mode','wise_sandbox')->lockForUpdate()->first();
            if (($sandbox?->bank['saved_bank_id'] ?? null) === $id) {
                $sandbox->update(['bank'=>$sandbox->bank + ['removed'=>true]]);
            }
        });
    }

    private function useBank(BookbollTreasuryAccount $account, array $bank): void
    {
        $account->bank = $this->bankSummary($bank);
        $simulation = BookbollTreasuryAccount::where('mode', 'simulation')->lockForUpdate()->first();
        if ($simulation) $simulation->update(['bank'=>$account->bank['currency'] === 'AUD' ? $account->bank : null]);
    }

    public function startSimulation(): BookbollTreasuryAccount
    {
        $this->testOnly();
        $recorded = $this->account('recorded');
        $a = $this->account('simulation');
        return DB::transaction(function () use ($recorded, $a) {
            $recorded = BookbollTreasuryAccount::whereKey($recorded->id)->lockForUpdate()->firstOrFail();
            $a = BookbollTreasuryAccount::whereKey($a->id)->lockForUpdate()->firstOrFail();
            if (($recorded->bank['currency'] ?? null) === 'AUD') $a->update(['bank'=>$recorded->bank]);
            elseif (!$a->bank) $a->update(['bank'=>['holder'=>'Bookboll QA company', 'bank_name'=>'Simulated destination bank', 'country'=>'AU', 'currency'=>'AUD', 'last4'=>'0000'], 'synced_at'=>now()]);
            $a->entries()->firstOrCreate(['event_key'=>'simulation-opening'], ['type'=>'opening', 'amount_minor'=>100000, 'description'=>'Simulated opening balance — no real money']);
            return $a;
        });
    }

    public function balances(BookbollTreasuryAccount $a): array
    {
        if ($a->mode === 'recorded') return app(BookbollWallet::class)->balances($a);
        $cash = (int)$a->entries()->sum('amount_minor');
        $reserved = (int)$a->transfers()->whereIn('status',['reserved','processing','bounced_back','needs_review'])
            ->whereNotIn('id', BookbollTreasuryEntry::where('account_id',$a->id)->where('type','bank_transfer')->select('transfer_id'))->sum('debit_minor');
        // Provider transfers use the same external TEST pool, but never company earnings entries.
        $providerReserved = 0; $providerSent = 0;
        if (in_array($a->mode, ['wise_sandbox','recorded'], true)) {
            $providers = \App\Models\ProviderWiseTransfer::where('profile_id', (int)config('bookboll_balance.sandbox_profile_id'))
                ->where('balance_id', (int)config('bookboll_balance.sandbox_balance_id'))->whereNotNull('submitted_at');
            $providerReserved = (int)(clone $providers)->whereNull('sent_at')->whereNull('resolved_at')->sum('debit_minor');
            $providerSent = (int)(clone $providers)->whereNotNull('sent_at')->sum('debit_minor');
            $reserved += $providerReserved;
        }
        // Real earnings never become cash simply because a Stripe charge exists.
        $available = max(0, $cash - $reserved - $a->reserve_minor);
        return ['cash_minor'=>$cash, 'available_minor'=>$available, 'reserved_minor'=>$reserved, 'reserve_minor'=>$a->reserve_minor,
            'provider_reserved_minor'=>$providerReserved, 'provider_sent_minor'=>$providerSent,
            'sent_minor'=>(int)$a->transfers()->where('status','sent')->sum(DB::raw('debit_minor - fee_minor')),
            'transfer_fees_minor'=>-(int)$a->entries()->where('type','transfer_fee')->sum('amount_minor')];
    }

    public static function poolReservations(?int $except = null): int
    {
        return self::reservations(null, $except)['total_minor'];
    }

    public static function reservations(?array $creditPool = null, ?int $except = null): array
    {
        $company = BookbollTreasuryTransfer::whereHas('account',fn($q)=>$q->whereIn('mode',['recorded','wise_sandbox']))
            ->whereIn('status',['reserved','processing','bounced_back','needs_review'])
            ->whereNotIn('id',BookbollTreasuryEntry::where('type','bank_transfer')->whereNotNull('transfer_id')->select('transfer_id'));
        if ($except) $company->where('id','!=',$except);
        $provider = \App\Models\ProviderWiseTransfer::where('profile_id',(int)config('bookboll_balance.sandbox_profile_id'))
            ->where('balance_id',(int)config('bookboll_balance.sandbox_balance_id'))->whereNotNull('submitted_at')
            ->whereNull('sent_at')->whereNull('resolved_at');
        // Both transfer routes draw from one bank balance. Preserve the entire
        // customer obligation, including checkout and unsettled card returns.
        $companyHeld = (int)$company->sum('debit_minor');
        $providerHeld = (int)$provider->sum('debit_minor');
        $pool = $creditPool ?? app(CustomerBookingCredit::class)->protectedPool();
        $credit = $pool['protected_minor'];
        $refunds = app(PayoutReconciliation::class)->pendingRefunds();
        return [
            'company_held_minor' => $companyHeld,
            'provider_held_minor' => $providerHeld,
            'credit_minor' => $credit,
            'awaiting_decision_minor' => $pool['awaiting_decision_minor'] ?? 0,
            'card_requested_minor' => $pool['card_requested_minor'] ?? 0,
            'pending_refund_minor' => $refunds['pending_refund_minor'],
            'unverified_refunds' => $refunds['unverified_refunds'] + ($pool['unverified_reserves'] ?? 0),
            'total_minor' => $companyHeld + $providerHeld + $credit + $refunds['pending_refund_minor'],
        ];
    }

    private function savedBank(string $id, bool $register = false): array
    {
        $account = $this->account('recorded');
        return DB::transaction(function () use ($id, $register, $account) {
            $account = BookbollTreasuryAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
            $banks = $account->payout_banks ?? [];
            $index = array_search($id, array_column($banks, 'id'), true);
            abort_if($index === false, 404, 'This saved payout bank is unavailable.');
            $bank = $banks[$index];
            $profile = (int) config('bookboll_balance.sandbox_profile_id');
            if (($bank['sandbox_profile_id'] ?? null) !== $profile || empty($bank['sandbox_recipient_id'])) {
                abort_unless($register, 409, 'Select the receiving bank again to verify its details.');
                abort_if(isset($bank['identity']), 409, 'The Wise profile changed. Add this bank to the connected profile.');
                $bank['sandbox_recipient_id'] = $this->wise->createBankRecipient($bank);
                $bank['sandbox_profile_id'] = $profile;
                $banks[$index] = $bank;
                $account->update(['payout_banks'=>$banks]);
            }
            return $bank;
        });
    }

    public function startSandbox(?int $recipientId = null, ?string $bankId = null): BookbollTreasuryAccount
    {
        $this->testOnly();
        $a = $this->account('wise_sandbox');
        $previous = $a->bank;
        $bankId ??= $recipientId === null ? ($previous['saved_bank_id'] ?? null) : null;
        $bank = $bankId ? $this->savedBank($bankId, true) : null;
        $selected = $bank['sandbox_recipient_id'] ?? $recipientId ?? $this->selectedSandboxRecipient($previous);
        $snapshot = $this->wise->connection($selected, $bank);
        return DB::transaction(function () use ($a, $snapshot, $previous, $recipientId, $bankId) {
            $a = BookbollTreasuryAccount::whereKey($a->id)->lockForUpdate()->firstOrFail();
            abort_unless($a->bank === $previous, 409, 'The test destination changed. Review the bank again.');
            if ($previous) {
                $sameSource = $previous['profile_id'] === $snapshot['bank']['profile_id']
                    && $previous['balance_id'] === $snapshot['bank']['balance_id'];
                abort_unless($sameSource && ($recipientId !== null || $bankId !== null || $previous === $snapshot['bank']), 409,
                    'The configured sandbox account changed. Existing transfers retain their original destination.');
            }
            $a->update(['bank'=>$snapshot['bank'],'synced_at'=>now()]);
            $a->entries()->firstOrCreate(['event_key'=>'wise-sandbox-opening'], ['type'=>'opening','amount_minor'=>$snapshot['available_minor'],
                'description'=>'Wise sandbox opening balance — test funds only', 'metadata'=>['balance_id'=>$snapshot['bank']['balance_id']]]);
            return $a;
        });
    }

    public function prepareRecordedBank(string $id): BookbollTreasuryAccount
    {
        $this->testOnly();
        abort_unless(config('bookboll_balance.wallet_payouts_enabled'),423,'Bookboll payouts are not enabled in this workspace.');
        $bank = $this->savedBank($id,true);
        $snapshot = $this->wise->connection($bank['sandbox_recipient_id'],$bank);
        $a = $this->account('recorded');
        return DB::transaction(function () use ($a,$snapshot) {
            $a = BookbollTreasuryAccount::whereKey($a->id)->lockForUpdate()->firstOrFail();
            $a->update(['bank'=>$snapshot['bank'],'synced_at'=>now()]);
            return $a;
        });
    }

    private function transferAllowed(BookbollTreasuryAccount $a): void
    {
        $this->testOnly();
        abort_if($a->mode === 'recorded' && !config('bookboll_balance.wallet_payouts_enabled'),423,'Bookboll payouts are not enabled in this workspace.');
    }

    public function refreshRecordedEvidence(): void
    {
        $this->testOnly();
        // Before a new reservation, confirm all receipts contributing to available funds.
        $rows = app(BookbollWallet::class)->rows()->filter(fn ($r) => $r['available_minor'] > 0);
        $credits=\App\Models\CustomerBookingCredit::whereNull('revoked_at')->with('payment')->get();
        $creditCharges=$credits->pluck('payment.charge_id')->filter();
        foreach ($rows->pluck('charge_id')->merge($creditCharges)->unique() as $charge) app(StripeWalletAvailability::class)->syncCharge($charge);
        $creditStates=app(StripeWalletAvailability::class)->paymentStates($credits->pluck('payment_id')->unique()->all());
        foreach ($rows->pluck('stripe_availability.payout_id')->merge(collect($creditStates)->pluck('payout_id'))->filter()->unique() as $payout) app(StripeWalletAvailability::class)->syncPayout($payout);
        app(SystemFeeCollections::class)->reconcile();
    }

    private function verifiedConnection(array $snapshot): array
    {
        $bank = isset($snapshot['saved_bank_id']) ? $this->savedBank($snapshot['saved_bank_id']) : null;
        return $this->wise->connection($this->selectedSandboxRecipient($snapshot), $bank);
    }

    private function selectedSandboxRecipient(?array $bank): ?int
    {
        return ($bank['selected_in_dashboard'] ?? false) ? $bank['recipient_id'] : null;
    }

    public function quote(BookbollTreasuryAccount $a, int $amount, int $actor, ?string $notes): BookbollTreasuryTransfer
    {
        $this->transferAllowed($a);
        if ($a->mode === 'recorded') $this->refreshRecordedEvidence();
        abort_unless($amount <= $this->balances($a)['available_minor'], 422, 'The amount plus transfer fee exceeds the available balance.');
        abort_unless($a->bank, 409, 'Add a test destination before reviewing a transfer.');
        if (in_array($a->mode, ['wise_sandbox','recorded'], true)) {
            $this->wise->guardSnapshot($a->bank);
            $connection = $this->verifiedConnection($a->bank);
            abort_unless($a->bank === $connection['bank'],409,'The Wise destination changed. Reconnect and review the destination before transferring.');
            abort_unless($amount <= $connection['available_minor'],422,'The Wise sandbox balance is too low.');
        }
        $key = (string)Str::uuid();
        $quote = $a->mode === 'simulation'
            ? ['quote_id'=>'SIM-'.$key, 'debit_minor'=>$amount+200, 'fee_minor'=>200, 'target_minor'=>$amount,
                'target_currency'=>'AUD', 'exchange_rate'=>1, 'expires_at'=>now()->addMinutes(10), 'quote'=>['source'=>'simulation', 'fee_note'=>'AUD 2 is a test fee, not a Wise quote.']]
            : $this->wise->quote($amount, $a->bank['recipient_id'], $a->bank['currency'], isset($a->bank['wise_route']));
        $balances = $this->balances($a);
        if (isset($connection)) {
            $quote['quote']['payout_review'] = app(PayoutReconciliation::class)
                ->requireCoverage($connection['available_minor'], $quote['debit_minor'], 422, $balances);
        }
        abort_unless($quote['debit_minor'] <= $balances['available_minor'], 422, 'The amount plus transfer fee exceeds the available balance.');
        if (in_array($a->mode, ['wise_sandbox','recorded'], true) && isset($a->bank['wise_route'])) {
            $quote['quote']['transfer_fields'] = $this->wise->transferRequirements($a->bank['recipient_id'], $quote['quote_id'], $key, []);
            $quote['quote']['transfer_details'] = [];
        }
        return $a->transfers()->create($quote + ['status'=>'quoted', 'request_key'=>$key, 'created_by'=>$actor, 'bank_snapshot'=>$a->bank, 'notes'=>$notes,
            'history'=>[['status'=>'quoted','at'=>now()->toIso8601String()]]]);
    }

    public function fingerprint(BookbollTreasuryTransfer $t): string
    {
        $fx = $t->target_currency === 'AUD' && (float)$t->exchange_rate === 1.0 ? [] : [$t->target_currency,(string)$t->exchange_rate];
        if (!empty($t->quote['transfer_details'])) $fx[] = $t->quote['transfer_details'];
        return hash('sha256', json_encode([...$fx,$t->id,$t->request_key,$t->debit_minor,$t->fee_minor,$t->target_minor,$t->bank_snapshot,$t->quote_id,$t->expires_at->toIso8601String()]));
    }

    public function updateTransferDetails(BookbollTreasuryTransfer $transfer, string $fingerprint, array $answers): BookbollTreasuryTransfer
    {
        return DB::transaction(function () use ($transfer, $fingerprint, $answers) {
            $transfer = BookbollTreasuryTransfer::whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($transfer->account->mode, ['wise_sandbox','recorded'], true) && $transfer->status === 'quoted'
                && isset($transfer->quote['transfer_fields']) && $transfer->expires_at->isFuture()
                && hash_equals($this->fingerprint($transfer), $fingerprint), 409, 'This transfer changed. Reopen the quote.');
            $transfer->update(['quote'=>$this->wise->reviewTransferDetails($transfer, $answers)]);
            return $transfer;
        });
    }

    public function submit(BookbollTreasuryTransfer $t, string $fingerprint): BookbollTreasuryTransfer
    {
        $t = $t->fresh();
        $this->testOnly();
        abort_if($t->quote['cancel_requested_at'] ?? null,409,'Cancellation has been requested. This transfer cannot be funded again.');
        $this->transferAllowed($t->account);
        if ($t->account->mode === 'recorded' && $t->status === 'quoted') $this->refreshRecordedEvidence();
        abort_unless(hash_equals($this->fingerprint($t),$fingerprint), 409, 'The reviewed transfer changed. Request a fresh quote.');
        if ($t->status === 'quoted' && in_array($t->account->mode, ['wise_sandbox','recorded'], true)) {
            $this->wise->guardSnapshot($t->bank_snapshot);
            $connection = $this->verifiedConnection($t->bank_snapshot);
            abort_unless($t->bank_snapshot === $connection['bank'],409,'The Wise destination changed after this review. No transfer was submitted.');
            abort_unless($connection['available_minor'] >= $t->debit_minor,409,'The Wise balance changed. Review a smaller transfer.');
        }
        $t = DB::transaction(function () use ($t, $fingerprint) {
            if ($t->account->mode !== 'simulation') {
                BookbollTreasuryAccount::where('mode','recorded')->lockForUpdate()->first();
                BookbollTreasuryAccount::where('mode','wise_sandbox')->lockForUpdate()->first();
            }
            $a = BookbollTreasuryAccount::whereKey($t->account_id)->lockForUpdate()->firstOrFail();
            $t = BookbollTreasuryTransfer::whereKey($t->id)->lockForUpdate()->firstOrFail();
            if ($t->status !== 'quoted') return $t;
            abort_unless(hash_equals($this->fingerprint($t), $fingerprint), 409, 'The transfer details changed. Review the quote again.');
            foreach ($t->quote['transfer_fields'] ?? [] as $field) {
                $key = preg_replace('/^details\./', '', $field['key']);
                $value = data_get($t->quote['transfer_details'] ?? [], $key);
                abort_if(($field['required'] ?? false) && ($value === null || $value === ''), 422, 'Complete '.$field['name'].' before confirming.');
            }
            abort_if($t->expires_at->isPast(), 409, 'This quote expired. Review a new quote.');
            abort_unless($t->bank_snapshot === $a->bank, 409, 'The destination changed. Review a new quote.');
            $balances = $this->balances($a);
            abort_unless($balances['available_minor'] >= $t->debit_minor, 409, 'The available balance changed. Review a smaller transfer.');
            if ($a->mode !== 'simulation') {
                $connection = $this->verifiedConnection($t->bank_snapshot);
                app(PayoutReconciliation::class)->requireCoverage($connection['available_minor'], $t->debit_minor, 409, $balances);
            }
            $this->setState($t,'processing');
            return $t;
        });
        // Simulation never contacts Wise. Sandbox creation uses the persisted request UUID.
        // A timeout stays reserved; never retry using a new id or release unconfirmed funds.
        if (in_array($t->account->mode, ['wise_sandbox','recorded'], true) && $t->status === 'processing') {
            DB::transaction(function () use ($t) {
                $t = BookbollTreasuryTransfer::whereKey($t->id)->lockForUpdate()->firstOrFail();
                if ($t->status !== 'processing') return;
                if (!$t->external_id) $t->update(['external_id'=>$this->wise->create($t)]);
            });
            // Persist the funding attempt before calling Wise. An ambiguous timeout must
            // be reconciled by status; a repeated confirmation cannot fund it twice.
            $attempt = DB::transaction(function () use ($t) {
                app(FinancialHandoverAccounting::class)->lockPayoutOwner();
                $t = BookbollTreasuryTransfer::whereKey($t->id)->lockForUpdate()->firstOrFail();
                abort_if($t->quote['cancel_requested_at'] ?? null,409,'This transfer is being cancelled and cannot be funded.');
                if ($t->status!=='processing' || ($t->quote['funding_attempted_at'] ?? null)) return false;
                // This processing transfer is already included in both reservations.
                if ($t->account->mode==='recorded') {
                    abort_if($this->balances($t->account)['negative_minor']<0,409,'The payout balance changed. Review this transfer.');
                }
                $connection=$this->verifiedConnection($t->bank_snapshot);
                abort_unless($connection['bank'] === $t->bank_snapshot, 409, 'The approved recipient changed. Funding is on hold.');
                app(PayoutReconciliation::class)->requireCoverage($connection['available_minor'], 0, 409,
                    app(CustomerBookingCredit::class)->payoutBalances());
                $t->update(['quote'=>($t->quote ?? []) + ['funding_attempted_at'=>now()->toIso8601String()]]);
                return true;
            });
            if ($attempt) {
                try {
                    $this->wise->fund($t->fresh());
                } catch (\App\Exceptions\WiseAuthorizationRequired $e) {
                    // Wise created the transfer, but has yet to debit the balance.
                    DB::transaction(function () use ($t) {
                        $current = BookbollTreasuryTransfer::whereKey($t->id)->lockForUpdate()->firstOrFail();
                        $current->update(['quote'=>array_replace($current->quote, ['funding_approval_required'=>true])]);
                    });
                }
            }
        }
        return $t->fresh();
    }

    public function transition(BookbollTreasuryTransfer $t, string $status, ?int $returnedMinor = null): BookbollTreasuryTransfer
    {
        return DB::transaction(function () use ($t,$status,$returnedMinor) {
            BookbollTreasuryAccount::whereKey($t->account_id)->lockForUpdate()->firstOrFail();
            $t = BookbollTreasuryTransfer::whereKey($t->id)->lockForUpdate()->firstOrFail();
            if ($t->status === $status) return $t;
            $allowed = ['quoted'=>['cancelled'], 'processing'=>['sent','failed','bounced_back','needs_review'], 'sent'=>['bounced_back','needs_review'],
                'bounced_back'=>['refunded','sent','needs_review'], 'needs_review'=>['sent','refunded','bounced_back']];
            abort_unless(in_array($status, $allowed[$t->status] ?? [], true),409,'This transfer cannot move to that status.');
            if ($status === 'sent') {
                $this->entry($t,'principal','bank_transfer',-($t->debit_minor-$t->fee_minor),'Transfer to company bank');
                $this->entry($t,'fee','transfer_fee',-$t->fee_minor,'Bank transfer fee');
                $t->sent_at ??= now();
            }
            if ($status === 'refunded') {
                abort_unless($returnedMinor !== null && $returnedMinor >= 0 && $returnedMinor <= $t->debit_minor,422,'Confirm the amount actually returned.');
                // If the cash debit was not yet recorded, record it before crediting the actual return.
                $this->entry($t,'principal','bank_transfer',-($t->debit_minor-$t->fee_minor),'Returned bank transfer');
                $this->entry($t,'fee','transfer_fee',-$t->fee_minor,'Bank transfer fee');
                $this->entry($t,'return','transfer_return',$returnedMinor,'Bank transfer returned');
                $t->returned_minor = $returnedMinor;
            }
            $this->setState($t,$status);
            return $t;
        });
    }

    private function entry(BookbollTreasuryTransfer $t, string $key, string $type, int $amount, string $description): void
    {
        BookbollTreasuryEntry::firstOrCreate(['event_key'=>'transfer:'.$t->id.':'.$key], ['account_id'=>$t->account_id,'transfer_id'=>$t->id,
            'type'=>$type,'amount_minor'=>$amount,'description'=>$description,'metadata'=>['external_id'=>$t->external_id,'mode'=>$t->account->mode]]);
    }

    private function setState(BookbollTreasuryTransfer $t, string $state): void
    {
        $t->status = $state;
        $t->history = [...($t->history ?? []), ['status'=>$state,'at'=>now()->toIso8601String()]];
        $t->save();
    }

    public function refresh(BookbollTreasuryTransfer $t): BookbollTreasuryTransfer
    {
        abort_unless(in_array($t->account->mode, ['wise_sandbox','recorded'], true),409,'Simulation statuses are changed using the test controls.');
        $r = $this->wise->status($t);
        $evidence=null; $error=null; $status=$r['status'] ?? '';
        if (in_array($status,['cancelled','funds_refunded'],true)) {
            try { $evidence=$this->wise->companyReturnEvidence($t); }
            catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $error=$e->getMessage(); }
        }
        return DB::transaction(function () use ($t,$r,$status,$evidence,$error) {
            BookbollTreasuryAccount::whereKey($t->account_id)->lockForUpdate()->firstOrFail();
            $t=BookbollTreasuryTransfer::whereKey($t->id)->lockForUpdate()->firstOrFail();
            if (in_array($t->status,['cancelled','refunded'],true) && !in_array($status,['cancelled','funds_refunded'],true)) return $t;
            $quote=$t->quote; $quote['wise_status']=$status; $quote['synced_at']=now()->toIso8601String(); $quote['return_error']=$error;
            if (is_numeric($r['targetValue'] ?? null) && $r['targetValue'] > 0) {
                $quote['wise_reported_target_minor'] = \App\Support\Money::toMinor($r['targetValue'], $t->target_currency);
            }
            if ($evidence && $status==='cancelled' && $evidence['unfunded'] && !$t->sent_at && !$t->returned_minor) {
                $quote['return_evidence']=$evidence; $t->quote=$quote;
                if ($t->status!=='cancelled') $this->setState($t,'cancelled'); else $t->save();
                return $t;
            }
            if ($evidence && $evidence['debit_confirmed'] && $evidence['returned_minor']>0) {
                abort_if($evidence['returned_minor']<$t->returned_minor,409,'Wise return evidence changed. The previous credit is preserved.');
                $this->entry($t,'principal','bank_transfer',-($t->debit_minor-$t->fee_minor),'Returned bank transfer');
                $this->entry($t,'fee','transfer_fee',-$t->fee_minor,'Bank transfer fee');
                $delta=$evidence['returned_minor']-$t->returned_minor;
                if ($delta>0) $this->entry($t,'return:'.$evidence['returned_minor'],'transfer_return',$delta,'Bank transfer returned');
                $t->returned_minor=$evidence['returned_minor']; $quote['return_evidence']=$evidence; $t->quote=$quote;
                if ($t->status!=='refunded') $this->setState($t,'refunded'); else $t->save();
                return $t;
            }
            $t->quote=$quote; $t->save();
            if (in_array($t->status,['cancelled','refunded'],true)) return $t;
            $state=['outgoing_payment_sent'=>'sent','bounced_back'=>'bounced_back','funds_refunded'=>'needs_review','cancelled'=>'needs_review'][$status] ?? null;
            if (($r['hasActiveIssues'] ?? false) && in_array($t->status,['processing','needs_review'],true)) $state='needs_review';
            return $state ? $this->transition($t,$state) : $t;
        });
    }

    public function cancel(BookbollTreasuryTransfer $t, int $actor, string $reason): BookbollTreasuryTransfer
    {
        $this->testOnly();
        abort_unless(in_array($t->account->mode,['wise_sandbox','recorded'],true),423);
        if ($t->status==='quoted' && !$t->external_id) {
            return DB::transaction(function () use ($t,$actor,$reason) {
                BookbollTreasuryAccount::whereKey($t->account_id)->lockForUpdate()->firstOrFail();
                $t=BookbollTreasuryTransfer::whereKey($t->id)->lockForUpdate()->firstOrFail();
                abort_unless($t->status==='quoted' && !$t->external_id,409,'This transfer changed. Refresh before cancelling.');
                $t->quote=array_replace($t->quote,['cancel_requested_at'=>now()->toIso8601String(),'cancel_requested_by'=>$actor,'cancel_reason'=>$reason]);
                $this->setState($t,'cancelled'); return $t;
            });
        }
        $t=$this->refresh($t);
        abort_unless(!$t->sent_at && ($t->quote['wise_status'] ?? '')==='incoming_payment_waiting',409,'Open the transfer in Wise to ask whether it can still be stopped.');
        DB::transaction(function () use ($t,$actor,$reason) {
            $t=BookbollTreasuryTransfer::whereKey($t->id)->lockForUpdate()->firstOrFail();
            abort_if($t->sent_at || in_array($t->status,['cancelled','refunded'],true),409,'This transfer has already completed.');
            $t->update(['quote'=>array_replace($t->quote,['cancel_requested_at'=>now()->toIso8601String(),'cancel_requested_by'=>$actor,'cancel_reason'=>$reason]),
                'history'=>[...($t->history ?? []),['status'=>'cancellation_requested','at'=>now()->toIso8601String(),'actor_id'=>$actor,'reason'=>$reason]]]);
        });
        $this->wise->cancelCompany($t->fresh());
        return $this->refresh($t->fresh());
    }
}
