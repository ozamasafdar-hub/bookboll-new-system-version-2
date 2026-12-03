<?php
namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Display-only recipient aliases for copied WhatsApp history. Never use an alias for delivery. */
final class PreviewWhatsappRecipient
{
    // Stable outbound IDs, campaign IDs and their exact anonymizer values identify the bundled Qatar import.
    private const IMPORTED_CAMPAIGNS = [1=>null, 432=>11, 868=>15];
    private const LAST_IMPORTED_ID = 868;

    public static function displayForRows(iterable $rows): array
    {
        if (!config('preview.enabled') || !config('preview.workspace')) return [];
        $masked = []; $legacy = [];
        foreach ($rows as $row) {
            $id = (int)data_get($row, 'id');
            $to = (string)data_get($row, 'to_number');
            $suffix = str_pad((string)$id, 8, '0', STR_PAD_LEFT);
            if (preg_match('/^sample:(\d{1,4}|unknown):(\d+)$/D', $to, $m) && $m[2] === $suffix) {
                $masked[$id] = self::label($id, $m[1]);
            } elseif ($id >= 1 && $id <= self::LAST_IMPORTED_ID && $to === '9715'.$suffix) {
                $legacy[$id] = $row;
            }
        }
        if (!$legacy || !self::isQatarSnapshot()) return $masked;

        $countryCodes = self::contactCodes(collect($legacy)->pluck('customer_id')->filter()->unique()->all());
        $owners = collect($legacy)->pluck('owner_user_id')->filter()->unique()->all();
        $ownerCodes = self::contactCodes($owners);
        if ($owners) $ownerCodes = DB::table('businesses as b')->join('countries as c','c.id','=','b.country_id')
            ->whereIn('b.owner_id',$owners)->whereNotNull('c.phone_code')->pluck('c.phone_code','b.owner_id')->all() + $ownerCodes;
        foreach ($legacy as $id=>$row) {
            $code = $countryCodes[data_get($row,'customer_id')] ?? $ownerCodes[data_get($row,'owner_user_id')] ?? '974';
            $masked[$id] = self::label($id, ltrim((string)$code, '+'));
        }
        return $masked;
    }

    private static function contactCodes(array $ids): array
    {
        if (!$ids) return [];
        return DB::table('users as u')->join('countries as c','c.id','=','u.country_id')->whereIn('u.id',$ids)
            ->whereNotNull('c.phone_code')->pluck('c.phone_code','u.id')->all();
    }

    private static function isQatarSnapshot(): bool
    {
        if (!Schema::hasTable('preview_import_marker') || !DB::table('preview_import_marker')->exists()) return false;
        $sample = DB::table('whatsapp_outbound')->whereIn('id',array_keys(self::IMPORTED_CAMPAIGNS))->get(['id','campaign_id','to_number']);
        if ($sample->count() !== count(self::IMPORTED_CAMPAIGNS)) return false;
        foreach ($sample as $row) {
            $campaign = $row->campaign_id === null ? null : (int)$row->campaign_id;
            if ($campaign !== self::IMPORTED_CAMPAIGNS[(int)$row->id]
                || $row->to_number !== '9715'.str_pad((string)$row->id,8,'0',STR_PAD_LEFT)) return false;
        }
        return true;
    }

    private static function label(int $id, string $code): string
    {
        $tail = str_pad((string)($id % 10000),4,'0',STR_PAD_LEFT);
        if ($code === '974') return '+974 5••• '.$tail;
        if ($code === '971') return '+971 5•••• '.$tail;
        return preg_match('/^[1-9]\d{0,3}$/D',$code) ? '+'.$code.' •••• '.$tail : '•••• '.$tail;
    }

    /** Produces an intentionally non-dialable fixture value when the local anonymizer imports raw history. */
    public static function marker(int $id, string $to, ?string $contactCode, array $dialCodes): string
    {
        if (preg_match('/^sample:(\d{1,4}|unknown):\d+$/D',$to)) return $to;
        $digits = preg_replace('/[\s()+.\-]/', '', $to);
        $code = null;
        // Old snapshot placeholders do not carry geographic information.
        if ($digits !== '9715'.str_pad((string)($id % 100000000),8,'0',STR_PAD_LEFT)) {
            if (str_starts_with($digits,'00')) $digits = substr($digits,2);
            if (ctype_digit($digits) && (strlen($digits)>8 || str_starts_with(trim($to),'+') || str_starts_with(trim($to),'00'))) {
                foreach ($dialCodes as $dial) {
                    if (str_starts_with($digits,$dial)) { $code=$dial; break; }
                }
            }
        }
        $code ??= ltrim((string)$contactCode,'+');
        return 'sample:'.(preg_match('/^[1-9]\d{0,3}$/D',$code) ? $code : 'unknown').':'.str_pad((string)$id,8,'0',STR_PAD_LEFT);
    }
}
