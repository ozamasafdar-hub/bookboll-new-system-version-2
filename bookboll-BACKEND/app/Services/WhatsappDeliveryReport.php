<?php

namespace App\Services;

use App\Models\WhatsappOutbound;
use App\Support\PreviewWhatsappRecipient;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class WhatsappDeliveryReport
{
    public const STATES = ['pending', 'sent', 'delivered', 'read', 'failed'];

    public function campaigns(?int $owner, int $perPage, int $page): array
    {
        $result = $this->history($owner)->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        return [
            'campaigns' => $this->summaries($owner, $result->getCollection())->values(),
            'pagination' => $this->pagination($result),
        ];
    }

    public function outbound(?int $owner, int $perPage, int $page, ?int $campaignId, ?string $status): array
    {
        $campaign = null;
        $query = WhatsappOutbound::where('owner_user_id', $owner);
        if ($campaignId !== null) {
            $record = $this->history($owner)->where('id', $campaignId)->first();
            abort_if(!$record, 404, 'WhatsApp campaign not found.');
            $campaign = $this->summaries($owner, collect([$record]))->first();
            $query->where('campaign_id', $campaignId);
        }
        if ($status === 'unknown') {
            $query->whereNotIn('status', self::STATES);
        } elseif ($status !== null) {
            $query->where('status', $status);
        }

        $result = $query->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($perPage, ['id', 'owner_user_id', 'customer_id', 'campaign_id', 'to_number', 'kind', 'template_name',
                'body', 'status', 'error', 'error_code', 'created_at'], 'page', $page);
        $masked = PreviewWhatsappRecipient::displayForRows($result->getCollection());

        return [
            'outbound' => $result->getCollection()->map(function (WhatsappOutbound $row) use ($masked) {
                $number = ltrim($row->to_number, '+');

                return [
                    'id' => $row->id, 'campaign_id' => $row->campaign_id, 'to_number' => $row->to_number,
                    'recipient_display' => $masked[$row->id] ?? ($number !== '' ? '+'.$number : null),
                    'recipient_masked' => isset($masked[$row->id]), 'kind' => $row->kind,
                    'template_name' => $row->template_name, 'body' => $row->body,
                    'status' => in_array($row->status, self::STATES, true) ? $row->status : 'unknown',
                    'error' => $row->error, 'error_code' => $row->error_code,
                    'created_at' => $row->created_at?->toIso8601String(),
                ];
            }),
            'pagination' => $this->pagination($result), 'campaign' => $campaign,
        ];
    }

    private function history(?int $owner): Builder
    {
        $ledger = DB::table('marketing_campaigns')->where('channel', 'whatsapp')->where('owner_user_id', $owner)
            ->select('id', 'subject', 'audience', 'recipient_count', 'created_at')->selectRaw('0 AS historical');

        // Imported sends sometimes retain an explicit campaign ID without its original ledger row.
        $imported = DB::table('whatsapp_outbound')->where('owner_user_id', $owner)->whereNotNull('campaign_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('marketing_campaigns')
                ->whereColumn('marketing_campaigns.id', 'whatsapp_outbound.campaign_id'))
            ->groupBy('campaign_id')->selectRaw('campaign_id AS id,
                CASE WHEN COUNT(DISTINCT template_name) = 1 THEN MIN(template_name) END AS subject,
                NULL AS audience, NULL AS recipient_count, MIN(created_at) AS created_at, 1 AS historical');

        return DB::query()->fromSub($ledger->unionAll($imported), 'campaign_history');
    }

    private function summaries(?int $owner, Collection $campaigns): Collection
    {
        $counts = DB::table('whatsapp_outbound')->where('owner_user_id', $owner)
            ->whereIn('campaign_id', $campaigns->pluck('id'))
            ->groupBy('campaign_id', 'status', 'error_code')
            ->select('campaign_id', 'status', 'error_code')->selectRaw("COUNT(*) AS attempts, SUM(CASE WHEN accepted_by_meta = 1
                OR (accepted_by_meta IS NULL AND wa_message_id IS NOT NULL AND status = 'failed')
                THEN 1 ELSE 0 END) AS accepted")
            ->get()->groupBy('campaign_id');

        return $campaigns->map(function ($c) use ($counts) {
            $delivery = array_fill_keys(['total', ...self::STATES, 'unknown', 'blocked_by_business', 'opted_out'], 0);
            $previouslyAccepted = 0;
            foreach ($counts->get($c->id, []) as $row) {
                $n = (int) $row->attempts;
                $status = in_array($row->status, self::STATES, true) ? $row->status : 'unknown';
                $delivery['total'] += $n;
                $delivery[$status] += $n;
                if (!in_array($status, ['sent', 'delivered', 'read'], true)) $previouslyAccepted += (int) $row->accepted;
                if ($status === 'failed') {
                    if ((int) $row->error_code === 130403) $delivery['blocked_by_business'] += $n;
                    if ((int) $row->error_code === 131050) $delivery['opted_out'] += $n;
                }
            }
            $delivery['delivered'] += $delivery['read'];
            $delivery['awaiting_delivery'] = $delivery['sent'];
            $delivery['sent'] += $delivery['delivered'] + $previouslyAccepted;
            $delivery['recipient_blocked'] = null;
            $delivery['untracked'] = $c->recipient_count === null ? null : max(0, (int) $c->recipient_count - $delivery['total']);

            return [
                'id' => (int) $c->id, 'subject' => $c->subject, 'audience' => $c->audience,
                'created_at' => $c->created_at === null ? null : Carbon::parse($c->created_at)->toIso8601String(),
                'historical' => (bool) $c->historical,
                'recipient_count' => $c->recipient_count === null ? null : (int) $c->recipient_count,
                'delivery' => $delivery,
            ];
        });
    }

    private function pagination(LengthAwarePaginator $result): array
    {
        return ['current_page' => $result->currentPage(), 'per_page' => $result->perPage(),
            'last_page' => $result->lastPage(), 'total' => $result->total()];
    }
}
