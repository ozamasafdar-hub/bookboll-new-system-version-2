<?php

namespace App\Services;

use App\Models\WhatsappInbound;
use App\Models\WhatsappOutbound;
use Illuminate\Http\Request;
use App\Models\Business;
use App\Support\BusinessMembershipSync;

/**
 * Meta's side of the conversation — the Laravel replacement for the
 * `whatsapp-webhook` edge function's transport layer.
 *
 * Meta talks to this endpoint two ways:
 *   GET  — the one-time verification handshake performed when you save the webhook.
 *   POST — every inbound message and every delivery/read receipt.
 *
 * The endpoint is necessarily public, so the X-Hub-Signature-256 header is the only
 * thing that proves a POST really came from Meta. It is enforced whenever the app
 * secret is configured. A provider app can authenticate receipts only for its own sender.
 *
 * NOT ported: the menu-driven booking bot that the edge function also ran from here.
 * It is a state machine over whatsapp_sessions plus live slot availability, and it is
 * its own piece of work.
 */
class WhatsappWebhookService
{
    /** Bound the write so one oversized payload cannot flood the table. */
    protected const MAX_ROWS = 200;

    /** Receipts only ever move forward: sent < delivered < read. */
    protected const STATUS_RANK = ['sent' => 1, 'failed' => 2, 'delivered' => 3, 'read' => 4];

    public function __construct(protected WhatsappService $whatsapp)
    {}

    /**
     * The handshake. Meta echoes back hub.challenge only when our verify token
     * matches, which is how it proves we own the endpoint.
     */
    public function verify(Request $request)
    {
        $mode      = $request->query('hub_mode', $request->query('hub.mode'));
        $token     = $request->query('hub_verify_token', $request->query('hub.verify_token'));
        $challenge = $request->query('hub_challenge', $request->query('hub.challenge'));

        if ($mode === 'subscribe' && is_string($token) && $token !== '' && strlen($token) <= 191) {
            $expected = $this->verifyToken();
            $matches = $expected !== '' && hash_equals($expected, $token);
            if (!$matches) {
                $matches = Business::where('whatsapp_config->verify_token', $token)->get(['whatsapp_config'])
                    ->contains(fn ($b) => hash_equals((string) ($b->whatsapp_config['verify_token'] ?? ''), $token));
            }
            if ($matches) return response((string) ($challenge ?? ''), 200)->header('Content-Type', 'text/plain');
        }

        return response('Forbidden', 403);
    }

    /** Every inbound message and receipt Meta pushes at us. */
    public function handle(Request $request)
    {
        $raw = $request->getContent();

        $payload = json_decode($raw, true);
        $rows = is_array($payload) ? $this->extractRows($payload) : [];
        $scopes = $this->signatureScopes($raw, $request->header('X-Hub-Signature-256'), $rows);
        if ($scopes === null) return response('Forbidden', 403);

        // An early signed receipt can be replayed after its outbound batch is inserted.
        foreach (array_chunk($rows, self::MAX_ROWS) as $chunk) {
            $now = now();
            $records = [];
            foreach ($chunk as $row) {
                $row['signature_scope'] = $scopes['*'] ?? $scopes[$row['phone_number_id']];
                $records[] = array_merge([
                    'wa_message_id' => null, 'from_number' => null, 'from_name' => null,
                    'phone_number_id' => null, 'message_type' => null, 'body' => null, 'status' => null,
                ], $row, ['raw' => json_encode($row['raw'], JSON_THROW_ON_ERROR), 'received_at' => $now,
                    'created_at' => $now, 'updated_at' => $now]);
            }
            WhatsappInbound::insert($records);
            foreach ($chunk as $row) {
                $this->applyReceipt($row, $scopes['*'] ?? $scopes[$row['phone_number_id']]);
            }
        }

        return response('EVENT_RECEIVED', 200);
    }

    /**
     * Flatten Meta's entry → changes → value shape into rows.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function extractRows(array $payload): array
    {
        $rows = [];

        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $value         = $change['value'] ?? [];
                $phoneNumberId = $value['metadata']['phone_number_id'] ?? null;

                $nameByWaId = [];
                foreach ($value['contacts'] ?? [] as $contact) {
                    if (! empty($contact['wa_id'])) {
                        $nameByWaId[$contact['wa_id']] = $contact['profile']['name'] ?? '';
                    }
                }

                foreach ($value['messages'] ?? [] as $m) {
                    $from = $m['from'] ?? null;
                    $rows[] = [
                        'kind'            => 'message',
                        'wa_message_id'   => $m['id'] ?? null,
                        'from_number'     => $from,
                        'from_name'       => $from ? ($nameByWaId[$from] ?? null) : null,
                        'phone_number_id' => $phoneNumberId,
                        'message_type'    => $m['type'] ?? null,
                        'body'            => self::messageBody($m),
                        'raw'             => $change,
                    ];
                }

                foreach ($value['statuses'] ?? [] as $s) {
                    $rows[] = [
                        'kind'            => 'status',
                        'wa_message_id'   => $s['id'] ?? null,
                        'from_number'     => $s['recipient_id'] ?? null,
                        'phone_number_id' => $phoneNumberId,
                        'status'          => $s['status'] ?? null,
                        'raw'             => $change,
                    ];
                }
            }
        }

        return $rows;
    }

    /** Reconcile signed receipts that arrived while a dispatch batch was being logged. */
    public function reconcileLogged(array $messageIds): void
    {
        if (!$messageIds) return;
        $receipts = WhatsappInbound::query()->useWritePdo()->where('kind', 'status')
            ->whereNotNull('signature_scope')->whereIn('wa_message_id', $messageIds)->get();
        foreach ($receipts as $receipt) $this->applyReceipt($receipt->toArray(), $receipt->signature_scope);
    }

    private function applyReceipt(array $row, string $scope): void
    {
        $status = $row['status'] ?? '';
        if ($row['kind'] !== 'status' || empty($row['wa_message_id']) || !isset(self::STATUS_RANK[$status])) return;

        $query = WhatsappOutbound::where('wa_message_id', $row['wa_message_id']);
        if ($scope !== 'shared') $query->where('owner_user_id', (int) $scope);
        if (!empty($row['phone_number_id'])) {
            $query->where(fn ($q) => $q->whereNull('sender_phone_number_id')
                ->orWhere('sender_phone_number_id', $row['phone_number_id']));
        }

        if (in_array($status, ['sent', 'delivered', 'read'], true)) {
            // An out-of-order sent receipt can establish acceptance even after the failure is terminal.
            (clone $query)->where(fn ($q) => $q->whereNull('accepted_by_meta')->orWhere('accepted_by_meta', false))
                ->update(['accepted_by_meta' => true]);
        }
        $code = null;
        $error = null;
        if ($status === 'failed') {
            $event = collect($row['raw']['value']['statuses'] ?? [])
                ->first(fn ($s) => ($s['id'] ?? null) === $row['wa_message_id'] && ($s['status'] ?? null) === 'failed');
            $reason = $event['errors'][0] ?? [];
            $code = isset($reason['code']) && is_numeric($reason['code']) ? (int) $reason['code'] : null;
            $error = $reason['message'] ?? $reason['title'] ?? null;
        }
        // A duplicate failure can supply a missing error code. Confirmed delivery always wins.
        $atOrAbove = array_keys(array_filter(self::STATUS_RANK, fn ($rank) => $rank >= self::STATUS_RANK[$status]));
        $query->where(function ($q) use ($atOrAbove, $code) {
            $q->whereNotIn('status', $atOrAbove);
            if ($code !== null) $q->orWhere(fn ($duplicate) => $duplicate->where('status', 'failed')->whereNull('error_code'));
        })->update(['status' => $status, 'error_code' => $code, 'error' => $error]);
    }

    /** Best-effort plain text for the inbound log. */
    public static function messageBody(array $m): ?string
    {
        return match ($m['type'] ?? null) {
            'text'        => $m['text']['body'] ?? null,
            'button'      => $m['button']['text'] ?? null,
            'interactive' => $m['interactive']['button_reply']['title'] ?? $m['interactive']['list_reply']['title'] ?? null,
            'image'       => $m['image']['caption'] ?? '[image]',
            'video'       => $m['video']['caption'] ?? '[video]',
            'audio'       => '[audio]',
            'document'    => $m['document']['filename'] ?? '[document]',
            'location'    => '[location]',
            'reaction'    => $m['reaction']['emoji'] ?? '[reaction]',
            default       => ! empty($m['type']) ? '['.$m['type'].']' : null,
        };
    }

    /** The token Meta must echo — the dashboard's value first, then the env fallback. */
    protected function verifyToken(): string
    {
        $cfg = $this->whatsapp->platformConfig();

        return (string) ($cfg['verify_token'] ?: config('services.whatsapp.verify_token', ''));
    }

    /** An app signature authenticates either Bookboll's shared app or a specific provider and phone. */
    private function signatureScopes(string $raw, ?string $header, array $rows): ?array
    {
        if (!is_string($header) || !preg_match('/^sha256=[0-9a-f]{64}$/D', $header)) return null;
        $matches = static fn ($secret) => is_string($secret) && $secret !== ''
            && hash_equals('sha256='.hash_hmac('sha256', $raw, $secret), $header);
        $config = $this->whatsapp->platformConfig();
        if ($matches($config['app_secret'] ?: config('services.whatsapp.app_secret'))) return ['*' => 'shared'];

        $phones = array_values(array_unique(array_column($rows, 'phone_number_id')));
        if (!$phones || in_array(null, $phones, true) || in_array('', $phones, true)) return null;
        $scopes = [];
        $businesses = Business::whereIn('whatsapp_config->phone_number_id', $phones)->get(['id', 'whatsapp_config']);
        foreach ($businesses as $business) {
            $cfg = $business->whatsapp_config;
            if (!$matches($cfg['app_secret'] ?? null)) continue;
            $phone = $cfg['phone_number_id'];
            $owner = BusinessMembershipSync::ownerUserIdForBusiness($business->id);
            if ($owner === null || isset($scopes[$phone])) return null;
            $scopes[$phone] = (string) $owner;
        }
        return count($scopes) === count($phones) ? $scopes : null;
    }
}
