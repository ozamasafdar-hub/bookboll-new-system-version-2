<?php
namespace App\Support;

use Illuminate\Support\Facades\DB;

final class WhatsappRecipientNumber
{
    public static function normalize(mixed $phone, ?string $countryIso = null): string
    {
        if (!is_string($phone) && !is_int($phone)) return '';
        $raw = trim((string)$phone);
        // Accept common presentation separators, but do not turn URLs, extensions or preview aliases into destinations.
        if (!preg_match('/^\+?[\d\s().-]+$/D',$raw)) return '';
        $digits = preg_replace('/\D/','',$raw);
        $international = str_starts_with($raw,'+') || str_starts_with($digits,'00');
        if (str_starts_with($digits,'00')) $digits = substr($digits,2);
        if (!preg_match('/^[1-9]\d{7,14}$/D',$digits)) return '';
        return !$international && $countryIso === 'QA' && strlen($digits) === 8 ? '974'.$digits : $digits;
    }

    /** Look up destination countries together and only for possibly local numbers on linked customer records. */
    public static function contacts(array $recipients): array
    {
        $ids = [];
        foreach ($recipients as $recipient) {
            $raw = $recipient['to'] ?? '';
            if (isset($recipient['customerId']) && self::normalize($raw,'QA') !== self::normalize($raw))
                $ids[] = (int)$recipient['customerId'];
        }
        if (!$ids) return [];
        return DB::table('users as u')->join('countries as c','c.id','=','u.country_id')->where('c.iso2','QA')
            ->whereIn('u.id',array_unique($ids))->get(['u.id','u.phone'])->keyBy('id')->all();
    }

    public static function destination(array $recipient, array $contacts): string
    {
        $raw = $recipient['to'] ?? '';
        $number = self::normalize($raw);
        if ($number === self::normalize($raw,'QA')) return $number;
        $contact = $contacts[$recipient['customerId'] ?? ''] ?? null;
        if ($contact && $number === self::normalize($contact->phone)) return self::normalize($contact->phone,'QA');
        return $number;
    }
}
