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
                $legacy[$id] = self::label($id, '971');
            }
        }
        return $legacy && self::isQatarSnapshot() ? $masked + $legacy : $masked;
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
        if (str_starts_with($digits,'00')) $digits = substr($digits,2);
        if (ctype_digit($digits) && (strlen($digits)>8 || str_starts_with(trim($to),'+') || str_starts_with(trim($to),'00'))) {
            foreach ($dialCodes as $dial) {
                if (str_starts_with($digits,$dial)) { $code=$dial; break; }
            }
        }
        $code ??= ltrim((string)$contactCode,'+');
        return 'sample:'.(preg_match('/^[1-9]\d{0,3}$/D',$code) ? $code : 'unknown').':'.str_pad((string)$id,8,'0',STR_PAD_LEFT);
    }
}
