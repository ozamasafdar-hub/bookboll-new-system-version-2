<?php

namespace App\Services;

use App\Models\User;
use App\Support\AccessScope;
use App\Support\WhatsappRecipientNumber;

final class WhatsappCampaignAudience
{
    public const SELECTION_LIMIT = 20000;

    /** Use the same customer visibility as the Customers page, including jurisdiction and business links. */
    public static function review(User $caller, array $customerIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $customerIds)));
        $customers = AccessScope::applyCustomerScope(User::query(), $caller)
            ->whereHas('roles', fn ($q) => $q->where('name', 'customer'))
            ->whereIntegerInRaw('users.id', $ids)->leftJoin('countries', 'countries.id', '=', 'users.country_id')
            ->toBase()->get(['users.id','users.name','users.phone','users.marketing_whatsapp','countries.iso2'])->keyBy('id');
        $result = ['selected_count'=>count($ids), 'recipients'=>[], 'skipped_unavailable'=>0, 'skipped_no_consent'=>0,
            'skipped_no_phone'=>0, 'skipped_duplicate'=>0, 'over_limit'=>0];
        $seen = [];
        foreach ($ids as $id) {
            $customer = $customers->get($id);
            if (!$customer) { $result['skipped_unavailable']++; continue; }
            if (!$customer->marketing_whatsapp) { $result['skipped_no_consent']++; continue; }
            $phone = WhatsappRecipientNumber::normalize($customer->phone, $customer->iso2);
            if ($phone === '') { $result['skipped_no_phone']++; continue; }
            if (isset($seen[$phone])) { $result['skipped_duplicate']++; continue; }
            $seen[$phone] = true;
            if (count($result['recipients']) >= WhatsappService::CAMPAIGN_CAP) { $result['over_limit']++; continue; }
            $result['recipients'][] = ['id'=>(string)$id, 'full_name'=>$customer->name, 'phone'=>$phone];
        }
        return $result;
    }

    /** Take only message substitutions from the client. Always resolve current consent and destination afresh. */
    public static function forDispatch(User $caller, array $requested): array
    {
        $byCustomer = [];
        foreach ($requested as $entry) {
            if (is_array($entry) && !empty($entry['customerId'])) $byCustomer[(int)$entry['customerId']] ??= $entry;
        }
        $review = self::review($caller, array_keys($byCustomer));
        return array_map(fn ($customer) => [
            'customerId'=>(int)$customer['id'], 'to'=>$customer['phone'],
            'variables'=>$byCustomer[(int)$customer['id']]['variables'] ?? [],
        ], $review['recipients']);
    }
}
