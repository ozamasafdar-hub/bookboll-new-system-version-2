<?php
namespace App\Support;

/** Readable alias of the original receipt ID; never replaces processor/ledger identifiers. */
final class PaymentReference
{
    public static function sourceId(array $row): ?int
    {
        $receipts = array_filter($row['source_receipt_ids'] ?? [], fn ($id) => ctype_digit((string)$id) && (int)$id > 0);
        if ($receipts) return (int)min($receipts);
        $id = $row['source_payment_id'] ?? $row['id'] ?? null;
        return ctype_digit((string)$id) && (int)$id > 0 ? (int)$id : null;
    }

    public static function format(int $id): string
    {
        return 'PAY-'.str_pad((string)$id, 6, '0', STR_PAD_LEFT);
    }

    public static function forRow(array $row): ?string
    {
        $id = self::sourceId($row);
        return $id ? self::format($id) : null;
    }
}
