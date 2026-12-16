<?php
namespace App\Services;

use App\Models\BookbollTreasuryTransfer;
use App\Models\ProviderWiseTransfer;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use App\Support\Money;

/** Sandbox only. No configuration or request parameter can select the production host. */
class WiseTreasuryGateway
{
    private const BASE = 'https://api.wise-sandbox.com/2026Q4/';

    public function configured(): bool
    {
        return (bool) config('bookboll_balance.sandbox_token') && (int) config('bookboll_balance.sandbox_profile_id') > 0
            && (int) config('bookboll_balance.sandbox_balance_id') > 0;
    }

    protected function request(string $method, string $path, array $body = [], bool $pdf = false, bool $setup = false, bool $empty = false)
    {
        abort_unless($setup ? (config('preview.workspace') && config('bookboll_balance.sandbox_token') && (int)config('bookboll_balance.sandbox_profile_id') > 0) : $this->configured(), 409, 'Wise is not connected. Bank transfers are currently unavailable.');
        try {
            $r = Http::withToken(config('bookboll_balance.sandbox_token'))->timeout(20)->connectTimeout(8)
                ->withOptions(['allow_redirects'=>false])->accept($pdf ? 'application/pdf' : 'application/json')
                ->withHeaders(str_contains($path, 'account-requirements') ? ['Accept-Minor-Version'=>'1'] : [])
                ->send($method, self::BASE.$path, $body ? ['json'=>$body] : []);
        } catch (ConnectionException $e) {
            abort(502, 'Wise did not confirm the request. Funds remain reserved for submitted transfers. Refresh the status before retrying.');
        }
        $codes=collect($r->json('errors',[]))->pluck('code')->push($r->json('errorCode'),$r->json('error'))
            ->filter(fn($c)=>is_string($c) && preg_match('/^[a-z][a-z0-9._-]{1,80}$/Di',$c))->unique()->take(3)->implode(', ');
        $sca = $r->status() === 403 && strtoupper((string)$r->header('x-2fa-approval-result')) === 'REJECTED';
        if ($sca) throw new \App\Exceptions\WiseAuthorizationRequired();
        abort_if($method === 'POST' && $path === 'accounts' && in_array($r->status(), [400, 422], true), 422,
            'Wise could not validate this recipient. Check the recipient name, bank details and address.'.($codes ? ' Wise code: '.$codes.'.' : ''));
        abort_if($r->clientError() && (str_ends_with($path, '/quotes') || str_contains($path, 'account-requirements')), 422,
            'Wise cannot offer this route for the selected currency, amount or recipient.'.($codes ? ' Wise code: '.$codes.'.' : ''));
        abort_unless($r->successful(), 502, (in_array($r->status(),[401,403],true)
            ? 'Wise could not authorize the connection. Check the Wise connection settings. Submitted transfers remain reserved; refresh before retrying.'
            : 'Wise could not complete this request. Refresh the transfer status before retrying.').($codes ? ' Wise code: '.$codes.'.' : ''));
        if ($pdf) return $r->body();
        if ($empty && trim($r->body()) === '') return [];
        abort_unless(is_array($r->json()),502,'Wise could not confirm the transfer status. Refresh before retrying.');
        return $r->json();
    }

    /** Read-only, masked setup diagnosis; no identity documents or authentication tokens leave the server. */
    public function sandboxAccountStatus(): array
    {
        abort_unless(config('preview.workspace'), 423, 'Sandbox diagnostics are available only in preview.');
        $id = (int)config('bookboll_balance.sandbox_profile_id');
        $p = $this->request('GET', 'profiles/'.$id, setup:true);
        abort_unless((int)($p['id'] ?? 0) === $id, 409, 'Wise returned a different profile.');
        $result = ['profile_id'=>$id, 'profile_type'=>$p['type'] ?? null, 'profile_state'=>$p['currentState'] ?? null,
            'country'=>data_get($p,'address.countryIso2Code') ?? data_get($p,'details.address.country'), 'real_transfers_enabled'=>false];
        try {
            $reviews = $this->request('GET', 'profiles/'.$id.'/kyc-reviews', setup:true);
            $result['reviews'] = collect($reviews)->map(fn($r)=>['id'=>$r['id'] ?? null, 'status'=>$r['status'] ?? null,
                'requirements'=>collect($r['requirements'] ?? [])->flatten(1)->map(fn($v)=>['key'=>$v['key'] ?? null,'state'=>$v['state'] ?? null])->values()->all()])->values()->all();
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $result['review_access_error'] = $e->getMessage();
        }
        return $result;
    }

    /** Read-only setup evidence; never expose the token, full bank number or contact details. */
    public function sandboxRecipients(?int $seek = null): array
    {
        abort_unless(config('preview.workspace'), 423, 'Sandbox setup is available only in the preview workspace.');
        $query = ['profileId'=>(int)config('bookboll_balance.sandbox_profile_id'),'currency'=>'AUD','size'=>20];
        if ($seek !== null) $query['seekPosition'] = $seek;
        $r = $this->request('GET','accounts?'.http_build_query($query),setup:true);
        abort_unless(is_array($r['content'] ?? null),502,'Wise did not return a recipient list.');
        $providerRecipients = $this->providerRecipients($query['profileId'], array_column($r['content'], 'id'));
        return ['profile_id'=>$query['profileId'], 'recipients'=>collect($r['content'])->filter(fn($a)=>
            isset($a['id']) && !in_array((int)$a['id'], $providerRecipients, true) &&
            ($a['profileId'] ?? null) === $query['profileId'] && ($a['currency'] ?? '') === 'AUD'
            && ($a['country'] ?? 'AU') === 'AU' && ($a['active'] ?? false) && !($a['isInternal'] ?? true))->map(fn($a)=>[
                'id'=>$a['id'],'holder'=>data_get($a,'name.fullName'), 'currency'=>'AUD',
                'country'=>$a['country'] ?? 'AU', 'bank_name'=>data_get($a,'details.bankName') ?: 'Australian bank',
                'last4'=>substr((string)data_get($a,'details.accountNumber',''),-4),
            ])->values()->all(), 'next'=>$r['seekPositionForNext'] ?? null];
    }

    /** Only expose a masked preview. The directory response alone cannot authorize a link. */
    public function companyRecipient(int $id, ?string $review = null): array
    {
        abort_unless($this->configured() && config('preview.workspace'), 423, 'Connect Wise sandbox first.');
        $profile = (int)config('bookboll_balance.sandbox_profile_id');
        abort_if($this->providerRecipients($profile, [$id]), 409, 'This recipient is reserved for provider payouts.');
        $r = $this->request('GET', "accounts/$id");
        $number = (string)data_get($r, 'details.accountNumber');
        $routing = str_replace('-', '', (string)(data_get($r, 'details.bsbCode') ?? data_get($r, 'details.abartn')));
        $holder = trim((string)data_get($r, 'name.fullName'));
        abort_unless(($r['id'] ?? null) === $id && ($r['profileId'] ?? null) === $profile
            && ($r['active'] ?? false) === true && ($r['isInternal'] ?? true) === false
            && ($r['currency'] ?? '') === 'AUD' && ($r['country'] ?? 'AU') === 'AU'
            && preg_match('/^[0-9]{6}$/D', $routing) && preg_match('/^[0-9]{5,10}$/D', $number) && $holder !== '',
            409, 'Wise could not verify this external Australian account. Choose another recipient.');
        $summary = ['holder'=>$holder, 'bank_name'=>trim((string)data_get($r,'details.bankName')) ?: 'Australian bank',
            'country'=>'AU', 'currency'=>'AUD', 'last4'=>substr($number,-4)];
        $proof = hash_hmac('sha256', json_encode([$profile,$id,$summary,$routing,$number,$r['hash'] ?? null], JSON_THROW_ON_ERROR), config('app.key'));
        if ($review === null) return $summary + ['id'=>$id,'review'=>$proof];
        abort_unless(hash_equals($proof, $review), 409, 'The recipient changed. Check the account again.');
        return $summary + ['account'=>$number,'routing'=>$routing,'sandbox_profile_id'=>$profile,'sandbox_recipient_id'=>$id,
            'linked'=>true,'identity'=>$this->recipientIdentity($r)];
    }

    private function providerRecipients(int $profileId, array $recipientIds): array
    {
        return ProviderWiseTransfer::where('profile_id', $profileId)->whereIn('recipient_id', $recipientIds)
            ->distinct()->pluck('recipient_id')->map(fn ($id) => (int) $id)->all();
    }

    /** Use Wise's profile-specific routes and re-query fields that depend on earlier answers. */
    public function recipientRoutes(string $currency, ?string $type = null, array $answers = []): array
    {
        abort_unless(config('preview.workspace') && $this->configured(), 409, 'Connect Wise sandbox to add an international recipient.');
        $profile = (int) config('bookboll_balance.sandbox_profile_id');
        $quoteId = Cache::remember("treasury.wise.form.$profile.$currency", now()->addMinutes(4), function () use ($profile, $currency) {
            $quote = $this->request('POST', "profiles/$profile/quotes", [
                'sourceCurrency'=>'AUD', 'targetCurrency'=>$currency, 'sourceAmount'=>1000, 'preferredPayIn'=>'BALANCE',
            ]);
            abort_unless(($quote['sourceCurrency'] ?? null) === 'AUD' && ($quote['targetCurrency'] ?? null) === $currency
                && \Illuminate\Support\Str::isUuid($quote['id'] ?? ''), 409, 'Wise did not offer a quote for this currency.');
            return $quote['id'];
        });
        $path = "quotes/$quoteId/account-requirements";
        $routes = $this->request('GET', $path);
        if ($type && $answers) {
            $route = collect($routes)->firstWhere('type', $type);
            abort_unless($route, 422, 'Select a bank route offered by Wise.');
            Cache::put("treasury.wise.requirements.$profile.$quoteId", true, now()->addMinutes(5));
            $routes = $this->request('POST', $path, $this->recipientBody($currency, $route, $answers, false));
        }
        // A bank route must ask for bank details. Email, card and mobile wallet payouts have different delivery rules.
        return collect($routes)->filter(function ($route) {
            $keys = collect($route['fields'] ?? [])->pluck('group')->collapse()->pluck('key');
            return $keys->contains(fn ($key) => preg_match('/(?:accountNumber|iban|clabe|swiftCode|bankCode|bankAccount|bban|sortCode|ifscCode|routingNumber|bic|bankgiro|plusgiro)/i', $key));
        })->values()->all();
    }

    private function recipientBody(string $currency, array $route, array $answers, bool $validate): array
    {
        $body = ['profile'=>(int) config('bookboll_balance.sandbox_profile_id'), 'currency'=>$currency,
            'type'=>$route['type'], 'ownedByCustomer'=>false, 'details'=>[]];
        foreach (collect($route['fields'])->pluck('group')->collapse() as $field) {
            $key = $field['key'];
            $value = $answers[$key] ?? null;
            if ($value === null || $value === '') {
                abort_if($validate && ($field['required'] ?? false), 422, 'Enter '.$field['name'].'.');
                continue;
            }
            abort_unless(is_scalar($value) && strlen((string) $value) <= 512, 422, 'Invalid recipient detail.');
            if ($validate && !empty($field['valuesAllowed'])) {
                abort_unless(collect($field['valuesAllowed'])->contains(fn ($v) => (string)$v['key'] === (string)$value), 422, 'Select a valid '.$field['name'].'.');
            }
            if (in_array($key, ['accountHolderName','email'], true)) $body[$key] = $value;
            else data_set($body['details'], $key, $value);
        }
        return $body;
    }

    public function registerInternationalBank(array $input): array
    {
        $currency = $input['currency'];
        $type = $input['type'];
        $routes = $this->recipientRoutes($currency, $type, $input['fields']);
        $route = collect($routes)->firstWhere('type', $type);
        abort_unless($route, 422, 'Choose a supported bank route.');
        $body = $this->recipientBody($currency, $route, $input['fields'], true);
        $profile = $body['profile'];
        Cache::put("treasury.wise.bank-route.$profile.$currency.$type", true, now()->addMinutes(2));
        $created = $this->request('POST', 'accounts', $body);
        abort_unless((int)($created['id'] ?? 0) > 0, 502, 'Wise did not confirm the new recipient.');
        $id = (int)$created['id'];
        $recipient = $this->request('GET', "accounts/$id");
        abort_unless(($recipient['id'] ?? null) === $id && ($recipient['profileId'] ?? null) === $profile
            && ($recipient['currency'] ?? null) === $currency && ($recipient['active'] ?? false)
            && !($recipient['isInternal'] ?? true), 409, 'Wise could not verify the new bank recipient.');
        $details = $recipient['details'] ?? [];
        $number = $details['iban'] ?? $details['IBAN'] ?? $details['accountNumber'] ?? $details['clabe'] ?? '';
        return ['currency'=>$currency, 'country'=>$recipient['country'] ?? null, 'type'=>$type,
            'holder'=>data_get($recipient,'name.fullName') ?? $body['accountHolderName'], 'bank_name'=>$input['bank_name'],
            'last4'=>substr((string)$number, -4), 'sandbox_profile_id'=>$profile, 'sandbox_recipient_id'=>$id,
            'identity'=>$this->recipientIdentity($recipient)];
    }

    private function recipientIdentity(array $recipient): string
    {
        $details = $recipient['details'] ?? [];
        ksort($details);
        return hash('sha256', json_encode([$recipient['currency'],data_get($recipient,'name.fullName'),$details]));
    }

    public function quote(int $targetMinor, ?int $recipientId = null, string $currency = 'AUD', bool $sourceFixed = false): array
    {
        $international = $currency !== 'AUD' || $sourceFixed;
        if (!$international) return $this->bankQuote($targetMinor, $recipientId, $currency, false, 'BANK_TRANSFER');

        $budgetQuote = $this->bankQuote($targetMinor, $recipientId, $currency, true);
        // Pin the receiving amount where the corridor permits it. A source-fixed order can show
        // a different provisional target while it waits for the BALANCE funding method in Wise.
        try {
            $fixed = $this->bankQuote($budgetQuote['target_minor'], $recipientId, $currency, false, $budgetQuote['quote']['payOut'] ?? null);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            if ($e->getStatusCode() !== 422) throw $e;
            return $budgetQuote;
        }
        return $fixed['debit_minor'] <= $targetMinor ? $fixed : $budgetQuote;
    }

    private function bankQuote(int $minor, ?int $recipientId, string $currency, bool $sourceFixed, ?string $rail = null): array
    {
        $body = ['sourceCurrency'=>'AUD','targetCurrency'=>$currency,
            'targetAccount'=>$recipientId ?? (int)config('bookboll_balance.sandbox_recipient_id'),
            'payIn'=>'BALANCE','preferredPayIn'=>'BALANCE'];
        if ($rail) $body['payOut'] = $rail;
        if ($sourceFixed) $body['sourceAmount'] = Money::toMajor($minor, 'AUD');
        else $body['targetAmount'] = Money::toMajor($minor, $currency);
        if ($currency !== 'AUD' || $sourceFixed) {
            $body['payInMethod'] = 'BALANCE';
            $body['preferredPayInId'] = (string)config('bookboll_balance.sandbox_balance_id');
        }
        $q = $this->request('POST', 'profiles/'.(int)config('bookboll_balance.sandbox_profile_id').'/quotes', $body);
        $option = collect($q['paymentOptions'] ?? [])->first(fn ($o) => ($o['payIn'] ?? '') === 'BALANCE'
            && ($o['payOut'] ?? '') === ($q['payOut'] ?? 'BANK_TRANSFER') && !($o['disabled'] ?? true));
        abort_unless($option && ($q['sourceCurrency'] ?? '') === 'AUD' && ($q['targetCurrency'] ?? '') === $currency
            && (!isset($q['targetAccount']) || (int)$q['targetAccount'] === ($recipientId ?? (int)config('bookboll_balance.sandbox_recipient_id'))), 409, 'Wise has no balance-funded quote for this bank and currency.');
        $price = data_get($option, 'price.total.value');
        abort_unless(is_array($price) && is_numeric($price['amount'] ?? null) && ($price['currency'] ?? '') === 'AUD'
            && is_numeric($option['sourceAmount'] ?? null) && is_numeric($option['targetAmount'] ?? null), 409, 'Wise did not return a complete fee breakdown.');
        $fee = (int) round($price['amount']*100);
        $debit = (int) round($option['sourceAmount']*100);
        $target = Money::toMinor($option['targetAmount'], $currency);
        abort_unless($fee >= 0 && $debit > $fee && $target > 0 && ($sourceFixed ? $debit === $minor : $target === $minor)
            && ($currency !== 'AUD' || $debit === $target + $fee), 409, 'The Wise quote amounts do not reconcile.');
        abort_unless(is_string($q['id'] ?? null) && $q['id'] !== '' && is_numeric($q['rate'] ?? null) && (float)$q['rate'] > 0 && ($currency !== 'AUD' || (float)$q['rate'] === 1.0)
            && is_string($q['expirationTime'] ?? null),409,'Wise did not return a complete AUD transfer quote.');
        try { $expires = CarbonImmutable::parse($q['expirationTime']); }
        catch (\Throwable $e) { abort(409,'Wise returned an invalid quote expiry. Request a new quote.'); }
        abort_unless($expires->isFuture(),409,'The Wise quote expired. Request a new quote.');
        return ['quote_id'=>$q['id'], 'debit_minor'=>$debit, 'fee_minor'=>$fee, 'target_minor'=>$target,
            'target_currency'=>$currency, 'exchange_rate'=>$q['rate'], 'expires_at'=>$expires->setTimezone(config('app.timezone'))->toIso8601String(), 'quote'=>$q];
    }

    public function createBankRecipient(array $bank): int
    {
        abort_unless(config('preview.workspace') && $this->configured(), 409, 'Wise sandbox is unavailable.');
        $response = $this->request('POST', 'accounts', [
            'profile'=>(int) config('bookboll_balance.sandbox_profile_id'), 'type'=>'australian',
            'currency'=>'AUD', 'ownedByCustomer'=>false, 'accountHolderName'=>$bank['holder'],
            'details'=>['legalType'=>$bank['legal_type'] ?? 'BUSINESS', 'bsbCode'=>$bank['routing'], 'accountNumber'=>$bank['account']],
        ]);
        abort_unless(is_numeric($response['id'] ?? null) && (int) $response['id'] > 0, 502, 'Wise did not confirm the recipient.');
        return (int) $response['id'];
    }

    private function sandboxCash(int $profile, int $balanceId): int
    {
        $balance = $this->request('GET',"profiles/$profile/balances/$balanceId");
        abort_unless(($balance['id'] ?? null) === $balanceId && ($balance['currency'] ?? '') === 'AUD'
            && data_get($balance,'amount.currency') === 'AUD' && is_numeric(data_get($balance,'amount.value')),
            409, 'Wise did not return the configured AUD balance.');
        return max(0, (int) round(data_get($balance,'amount.value') * 100));
    }

    public function connection(?int $selectedRecipient = null, ?array $savedBank = null): array
    {
        $profile = (int)config('bookboll_balance.sandbox_profile_id');
        $balanceId = (int)config('bookboll_balance.sandbox_balance_id');
        $recipientId = $selectedRecipient ?? (int)config('bookboll_balance.sandbox_recipient_id');
        abort_unless($this->configured() && $recipientId > 0, 409, 'Connect Wise sandbox and select an AUD test bank.');
        abort_if($this->providerRecipients($profile, [$recipientId]) !== [], 409,
            'This bank is used for provider payouts. Select a company test bank.');
        $available = $this->sandboxCash($profile, $balanceId);
        $recipient = $this->request('GET',"accounts/$recipientId");
        abort_unless(($recipient['id'] ?? null) === $recipientId && ($recipient['profileId'] ?? null) === $profile
            && ($recipient['currency'] ?? '') === ($savedBank['currency'] ?? 'AUD') && ($recipient['active'] ?? false) && !($recipient['isInternal'] ?? true),409,'Wise requires an active external recipient in the selected currency.');
        $number = (string)data_get($recipient,'details.accountNumber','');
        if ($savedBank['linked'] ?? false) {
            abort_unless(($recipient['country'] ?? 'AU') === 'AU' && ($recipient['active'] ?? false) === true
                && ($recipient['isInternal'] ?? true) === false, 409, 'The linked bank is no longer eligible.');
        }
        if (isset($savedBank['identity'])) {
            abort_unless($savedBank['sandbox_profile_id'] === $profile && $savedBank['sandbox_recipient_id'] === $recipientId
                && hash_equals($savedBank['identity'], $this->recipientIdentity($recipient)), 409, 'The saved Wise recipient changed. Add and review the recipient again.');
        } elseif ($savedBank !== null) {
            $routing = data_get($recipient, 'details.bsbCode') ?? data_get($recipient, 'details.abartn');
            abort_unless($savedBank['sandbox_profile_id'] === $profile && $savedBank['sandbox_recipient_id'] === $recipientId
                && ($recipient['country'] ?? 'AU') === 'AU' && $number === $savedBank['account']
                && preg_replace('/\D/', '', (string) $routing) === $savedBank['routing']
                && trim((string) data_get($recipient, 'name.fullName')) === trim($savedBank['holder']),
                409, 'The recipient returned by Wise differs from the saved bank details. Check the recipient before transferring.');
        }
        return ['available_minor'=>$available, 'bank'=>[
            'profile_id'=>$profile,'balance_id'=>$balanceId,'recipient_id'=>$recipientId,
            'holder'=>data_get($recipient,'name.fullName','Configured company recipient'),
            'bank_name'=>$savedBank['bank_name'] ?? data_get($recipient,'details.bankName','External AUD bank'), 'currency'=>$recipient['currency'],
            'country'=>$recipient['country'] ?? ($recipient['currency'] === 'AUD' ? 'AU' : null),'last4'=>$savedBank['last4'] ?? ($number ? substr($number,-4) : 'Not supplied'),
            'recipient_hash'=>$recipient['hash'] ?? null,
        ] + (isset($savedBank['type']) ? ['wise_route'=>$savedBank['type']] : []) + ($selectedRecipient === null ? [] : ['selected_in_dashboard'=>true]) + ($savedBank ? ['saved_bank_id'=>$savedBank['id']] : [])];
    }

    public function guardSnapshot(array $bank): void
    {
        abort_unless(($bank['profile_id'] ?? null) === (int)config('bookboll_balance.sandbox_profile_id')
            && ($bank['balance_id'] ?? null) === (int)config('bookboll_balance.sandbox_balance_id')
            && ($bank['recipient_id'] ?? 0) > 0
            && (($bank['selected_in_dashboard'] ?? false) || $bank['recipient_id'] === (int)config('bookboll_balance.sandbox_recipient_id')),409,'The sandbox configuration changed. This transfer remains tied to its original account.');
    }

    /** Ask Wise for purpose, funding source or other details specific to this bank and amount. */
    public function transferRequirements(int $recipient, string $quoteId, string $requestKey, array $details): array
    {
        $profile = (int) config('bookboll_balance.sandbox_profile_id');
        Cache::put("treasury.wise.transfer-form.$profile.$quoteId", $recipient, now()->addMinutes(2));
        $result = $this->request('POST', 'transfer-requirements', [
            'targetAccount'=>$recipient, 'quoteUuid'=>$quoteId, 'customerTransactionId'=>$requestKey, 'details'=>(object)$details,
        ]);
        $schema = collect($result)->firstWhere('type', 'transfer');
        abort_unless(is_array($schema['fields'] ?? null), 409, 'Wise did not return the transfer requirements. Request a fresh quote.');
        return collect($schema['fields'])->pluck('group')->collapse()->values()->all();
    }

    public function reviewTransferDetails(BookbollTreasuryTransfer $transfer, array $answers): array
    {
        $quote = $transfer->quote;
        $details = [];
        foreach ($quote['transfer_fields'] as $field) {
            $path = $field['key'];
            $key = str_starts_with($path, 'details.') ? substr($path, 8) : $path;
            $value = $answers[$path] ?? null;
            if ($value === null || $value === '') continue;
            if (!empty($field['valuesAllowed'])) {
                abort_unless(collect($field['valuesAllowed'])->contains(fn ($item) => (string)$item['key'] === (string)$value), 422,
                    'Select a valid '.$field['name'].'.');
            }
            data_set($details, $key, $value);
        }
        $fields = $this->transferRequirements($transfer->bank_snapshot['recipient_id'], $transfer->quote_id, $transfer->request_key, $details);
        return array_replace($quote, ['transfer_fields'=>$fields, 'transfer_details'=>$details]);
    }

    private function sandboxTransfer(BookbollTreasuryTransfer $t): bool
    {
        return $t->account->mode === 'wise_sandbox'
            || ($t->account->mode === 'recorded' && config('bookboll_balance.wallet_payouts_enabled')
                && (config('preview.workspace') || app()->environment('testing')));
    }

    public function create(BookbollTreasuryTransfer $t): string
    {
        abort_unless($this->sandboxTransfer($t), 423, 'Real transfers are disabled.');
        $this->guardSnapshot($t->bank_snapshot);
        $r = $this->request('POST', 'transfers', ['targetAccount'=>(int)$t->bank_snapshot['recipient_id'], 'quoteUuid'=>$t->quote_id,
            'customerTransactionId'=>$t->request_key, 'details'=>(object)($t->quote['transfer_details'] ?? ['reference'=>'Bookboll test '.$t->id])]);
        abort_unless(isset($r['id']) && (int) ($r['targetAccount'] ?? 0) === (int) $t->bank_snapshot['recipient_id'], 409, 'Wise returned an unexpected recipient.');
        return (string)$r['id'];
    }

    public function fund(BookbollTreasuryTransfer $t): void
    {
        abort_unless($this->sandboxTransfer($t), 423, 'Real transfers are disabled.');
        $this->guardSnapshot($t->bank_snapshot);
        $r = $this->request('POST', 'profiles/'.(int)config('bookboll_balance.sandbox_profile_id').'/transfers/'.$t->external_id.'/payments',
            ['type'=>'BALANCE', 'balanceId'=>(int)config('bookboll_balance.sandbox_balance_id')]);
        abort_unless(in_array($r['status'] ?? '', ['COMPLETED','CREATED'], true), 409, 'Wise has not confirmed funding. Keep this transfer reserved and refresh its status.');
    }

    private function transferRecord(BookbollTreasuryTransfer $t): array
    {
        abort_unless($this->sandboxTransfer($t) && ctype_digit((string)$t->external_id), 423);
        $this->guardSnapshot($t->bank_snapshot);
        $r = $this->request('GET', 'transfers/'.$t->external_id);
        abort_unless((string)($r['id'] ?? '') === (string)$t->external_id
            && (int)($r['targetAccount'] ?? 0) === (int)$t->bank_snapshot['recipient_id']
            && (!isset($r['quoteUuid']) || $r['quoteUuid'] === $t->quote_id)
            && ($r['sourceCurrency'] ?? '') === 'AUD' && ($r['targetCurrency'] ?? '') === $t->target_currency,
            409, 'Wise returned a different transfer, quote or receiving bank. Refresh the original transfer.');
        return $r;
    }

    public function status(BookbollTreasuryTransfer $t): array
    {
        $r = $this->transferRecord($t);
        $source = is_numeric($r['sourceValue'] ?? null) ? Money::toMinor($r['sourceValue'], 'AUD') : null;
        $target = is_numeric($r['targetValue'] ?? null) ? Money::toMinor($r['targetValue'], $t->target_currency) : null;
        $matchesPrincipal = $t->target_currency !== 'AUD' && ($r['quoteUuid'] ?? null) === $t->quote_id
            && $source === $t->debit_minor - $t->fee_minor;
        // A quote-bound SWIFT transfer can report provisional conversion amounts before its funding method settles.
        // Waiting/cancelled states post no debit; only balance evidence can release an existing reservation.
        $unfunded = ($r['quoteUuid'] ?? null) === $t->quote_id && $t->target_currency !== 'AUD'
            && in_array($r['status'] ?? '', ['incoming_payment_waiting','cancelled'], true);
        abort_unless(($unfunded || $source === $t->debit_minor || $matchesPrincipal)
            && (in_array($r['status'] ?? '', ['incoming_payment_waiting','cancelled','funds_refunded'], true)
                || $target === $t->target_minor), 409, 'Wise returned different transfer amounts. The balance has not been changed.');
        return $r;
    }

    /** Fetch only this transfer's balance movements. Never infer a return from the overall balance. */
    protected function balanceReturnEvidence(int $profile, int $balance, string $transfer, int $debitMinor, $submitted): array
    {
        $start = CarbonImmutable::parse($submitted)->subDay()->utc();
        abort_if($start->lt(CarbonImmutable::now()->subDays(468)),409,'This older transfer needs statement reconciliation through Bookboll support.');
        $query = ['currency'=>'AUD', 'intervalStart'=>$start->toIso8601String(),
            'intervalEnd'=>CarbonImmutable::now()->utc()->toIso8601String(), 'type'=>'COMPACT'];
        $r = $this->request('GET', 'profiles/'.$profile.'/balance-statements/'.$balance.'/statement.json?'.http_build_query($query));
        abort_unless(data_get($r,'query.currency') === 'AUD' && (int)data_get($r,'query.accountId') === $balance
            && is_array($r['transactions'] ?? null),409,'Wise did not confirm the payout balance statement. Funds have not been released.');
        $reference = 'TRANSFER-'.$transfer;
        $rows = []; $credit = 0; $debit = 0;
        foreach ($r['transactions'] as $row) {
            if (($row['referenceNumber'] ?? '') !== $reference) continue;
            abort_unless(in_array($row['type'] ?? '',['CREDIT','DEBIT'],true) && data_get($row,'amount.currency') === 'AUD'
                && is_numeric(data_get($row,'amount.value'))
                && ($row['type'] !== 'CREDIT' || (float)data_get($row,'amount.value') > 0),409,'Wise returned incomplete transfer movements. Nothing has been credited.');
            $minor = (int) round(abs((float)data_get($row,'amount.value')) * 100);
            if ($row['type'] === 'CREDIT') $credit += $minor; else $debit += $minor;
            $rows[] = ['reference'=>$reference,'type'=>$row['type'],'date'=>$row['date'] ?? null,'amount_minor'=>$minor,'currency'=>'AUD'];
        }
        abort_if($credit > $debitMinor || $debit > $debitMinor,409,'The returned amount does not reconcile with this payout. Nothing has been credited.');
        $payments = $this->request('GET', 'transfers/'.$transfer.'/payments');
        abort_unless(array_is_list($payments),502,'Wise has not confirmed the transfer funding records.');
        $funded = count($payments) === 1 && ($payments[0]['method'] ?? '') === 'BALANCE'
            && ($payments[0]['currency'] ?? '') === 'AUD' && is_numeric($payments[0]['amount'] ?? null)
            && (int)round($payments[0]['amount']*100) === $debitMinor;
        return ['returned_minor'=>$credit, 'debit_confirmed'=>$debit === $debitMinor || $funded,
            'unfunded'=>!$payments && !$debit && !$credit, 'movements'=>$rows, 'checked_at'=>now()->toIso8601String(),
            'profile_id'=>$profile,'balance_id'=>$balance,'transfer_id'=>$transfer];
    }

    public function companyReturnEvidence(BookbollTreasuryTransfer $t): array
    {
        $this->guardSnapshot($t->bank_snapshot);
        return $this->balanceReturnEvidence($t->bank_snapshot['profile_id'],$t->bank_snapshot['balance_id'],$t->external_id,$t->debit_minor,$t->created_at);
    }

    public function cancelCompany(BookbollTreasuryTransfer $t): void
    {
        $r = $this->status($t);
        abort_unless(($r['status'] ?? '') === 'incoming_payment_waiting',409,'Wise is already processing this transfer. Open it in Wise to ask whether support can stop it.');
        $r = $this->request('PUT','transfers/'.$t->external_id.'/cancel');
        abort_unless((string)($r['id'] ?? '') === $t->external_id && ($r['status'] ?? '') === 'cancelled',409,'Wise has not confirmed cancellation. Refresh before taking another action.');
    }

    public function receipt(BookbollTreasuryTransfer $t): string
    {
        abort_unless($this->sandboxTransfer($t) && $t->sent_at && ctype_digit((string)$t->external_id), 409);
        $this->guardSnapshot($t->bank_snapshot);
        $pdf = $this->request('GET', 'transfers/'.$t->external_id.'/receipt.pdf', [], true);
        abort_unless(str_starts_with($pdf, '%PDF-'), 502, 'Wise has not returned a PDF receipt yet.');
        return $pdf;
    }

    public function sandboxEvidence(BookbollTreasuryTransfer $t): array
    {
        abort_unless(config('preview.workspace'),423,'Sandbox diagnostics are disabled outside preview.');
        $r=$this->transferRecord($t);
        $payments=$this->request('GET','transfers/'.$t->external_id.'/payments');
        abort_unless(array_is_list($payments),502,'Wise returned unreadable funding evidence.');
        return ['status'=>$r['status'] ?? null,'has_active_issues'=>(bool)($r['hasActiveIssues'] ?? false),
            'source_currency'=>$r['sourceCurrency'] ?? null,'source_amount'=>$r['sourceValue'] ?? null,
            'target_currency'=>$r['targetCurrency'] ?? null,'target_amount'=>$r['targetValue'] ?? null, 'matches_quote'=>($r['quoteUuid'] ?? null) === $t->quote_id,
            'wise_cash_minor'=>$this->sandboxCash($t->bank_snapshot['profile_id'], $t->bank_snapshot['balance_id']),
            'payments'=>array_map(fn($p)=>['id'=>$p['id'] ?? null,'method'=>$p['method'] ?? null,
                'amount'=>$p['amount'] ?? null,'currency'=>$p['currency'] ?? null],$payments)];
    }

    public function sandboxReviews(BookbollTreasuryTransfer $t): array
    {
        abort_unless(config('preview.workspace'),423,'Sandbox diagnostics are disabled outside preview.');
        $this->status($t);
        $reviews=$this->request('GET','profiles/'.(int)config('bookboll_balance.sandbox_profile_id').'/kyc-reviews');
        abort_unless(array_is_list($reviews),502,'Wise returned unreadable review evidence.');
        return array_map(fn($r)=>['id'=>$r['id'] ?? null,'status'=>$r['status'] ?? null,
            'requirements'=>collect($r['requirements'] ?? [])->flatten(1)->map(fn($q)=>['key'=>$q['key'] ?? null,'state'=>$q['state'] ?? null])->values()->all()],$reviews);
    }

    /** Wise's documented external sandbox simulator, never a real verification or payout. */
    public function sandboxTest(BookbollTreasuryTransfer $t, string $action, ?string $reviewId = null): array
    {
        abort_unless(config('preview.workspace'),423,'Wise sandbox tests are disabled outside preview.');
        $this->status($t);
        $before=$this->sandboxEvidence($t);
        if ($action === 'verify_profile') {
            $this->request('POST','simulation/profiles/'.(int)config('bookboll_balance.sandbox_profile_id').'/verifications',empty:true);
        } elseif ($action === 'verify_review') {
            abort_unless(is_string($reviewId) && \Illuminate\Support\Str::isUuid($reviewId),422,'Choose a valid sandbox review.');
            $review=collect($this->sandboxReviews($t))->firstWhere('id',$reviewId);
            abort_unless($review && in_array($review['status'],['PROCESSING','PASSED_WITH_REQUIREMENTS'],true),409,'This review must belong to the configured sandbox business and have submitted information awaiting verification.');
            $this->request('POST','simulation/profiles/'.(int)config('bookboll_balance.sandbox_profile_id').'/kyc-reviews/'.$reviewId.'/verify',['requestedAction'=>'APPROVE'],empty:true);
        } else {
            abort_unless(in_array($action,['processing','funds_converted','outgoing_payment_sent','bounced_back','funds_refunded'],true),422,'Unsupported sandbox state.');
            abort_unless(count($before['payments']) === 1 && ($before['payments'][0]['method'] ?? '') === 'BALANCE'
                && ($before['payments'][0]['currency'] ?? '') === 'AUD' && is_numeric($before['payments'][0]['amount'] ?? null)
                && (int)round($before['payments'][0]['amount']*100) === $t->debit_minor,409,'Fund this sandbox transfer first; its completed funding must match the reviewed AUD debit.');
            $this->request('GET','simulation/transfers/'.$t->external_id.'/'.$action,empty:true);
        }
        return ['requested'=>$action,'before'=>$before,'message'=>'Wise sandbox processes test transitions asynchronously. Wait at least five seconds, then refresh.'];
    }
}
