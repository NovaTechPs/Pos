<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Short running numbers for receipt vouchers (RC-1, RC-2…), payment vouchers (PY-1, PY-2…) and
 * purchase returns (PR1, PR2…), one sequence per store. Older long numbers stay as they are.
 * The Windows desktop app numbers its vouchers with its own device code instead.
 */
class DocumentNumber
{
    public const RECEIPT_PREFIX = 'RC-';

    public const PAYMENT_PREFIX = 'PY-';

    public const PURCHASE_RETURN_PREFIX = 'PR';

    /** The next number of a receipt («receipt») or payment («payment») voucher. */
    public static function voucher(int $tenantId, string $type): string
    {
        $device = app(DeviceRecords::class);
        if ($device->enabled()) {
            return $device->nextVoucherNumber($tenantId, $type);
        }

        return self::next('payments', 'voucher_number', $tenantId, $type === 'receipt' ? self::RECEIPT_PREFIX : self::PAYMENT_PREFIX);
    }

    public static function purchaseReturn(int $tenantId): string
    {
        return self::next('purchase_returns', 'reference_number', $tenantId, self::PURCHASE_RETURN_PREFIX);
    }

    /** The prefix followed by one more than the highest running number saved under it, deleted documents included. */
    private static function next(string $table, string $column, int $tenantId, string $prefix): string
    {
        $pattern = '/^'.preg_quote($prefix, '/').'(\d{1,9})$/';
        $sequence = (int) DB::table($table)
            ->where('tenant_id', $tenantId)
            ->where($column, 'like', $prefix.'%')
            ->where(DB::raw($column === 'voucher_number' ? 'LENGTH(voucher_number)' : 'LENGTH(reference_number)'), '<=', strlen($prefix) + 9)
            ->pluck($column)
            ->map(fn (string $number): int => preg_match($pattern, $number, $matches) ? (int) $matches[1] : 0)
            ->max();

        do {
            $number = $prefix.(++$sequence);
        } while (DB::table($table)->where('tenant_id', $tenantId)->where($column, $number)->exists());

        return $number;
    }
}
