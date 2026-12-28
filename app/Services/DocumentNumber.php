<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Short running numbers for receipt vouchers (RC-1, RC-2…), payment vouchers (PY-1, PY-2…) and
 * purchase returns (PR1, PR2…) and customer orders (ORD-1… from staff, WEB-1… from the online shop), one sequence per store. Older long numbers stay as they are.
 * The Windows desktop app numbers its vouchers with its own device code instead.
 */
class DocumentNumber
{
    public const RECEIPT_PREFIX = 'RC-';

    public const PAYMENT_PREFIX = 'PY-';

    public const PURCHASE_RETURN_PREFIX = 'PR';

    public const CUSTOMER_ORDER_PREFIX = 'ORD-';

    public const ONLINE_ORDER_PREFIX = 'WEB-';

    /** The next number of a receipt («receipt») or payment («payment») voucher. */
    public static function voucher(int $tenantId, string $type): string
    {
        $device = app(DeviceRecords::class);
        if ($device->enabled()) {
            return $device->nextVoucherNumber($tenantId, $type);
        }

        return self::next('payments', 'voucher_number', $tenantId, $type === 'receipt' ? self::RECEIPT_PREFIX : self::PAYMENT_PREFIX);
    }

    /** The next purchase return number, with the device's code on the desktop app so it never repeats one of the website. */
    public static function purchaseReturn(int $tenantId): string
    {
        $device = app(DeviceRecords::class);

        return self::next('purchase_returns', 'reference_number', $tenantId,
            self::PURCHASE_RETURN_PREFIX.($device->enabled() ? $device->code($tenantId).'-' : ''));
    }

    /** The next staff customer order number: ORD-1, ORD-2… or ORD-{device code}-1… on the desktop app. */
    public static function customerOrder(int $tenantId): string
    {
        $device = app(DeviceRecords::class);
        $prefix = self::CUSTOMER_ORDER_PREFIX.($device->enabled() ? $device->code($tenantId).'-' : '');

        return self::next('customer_orders', 'reference', $tenantId, $prefix);
    }

    /** The next online shop order number: WEB-1, WEB-2… */
    public static function onlineOrder(int $tenantId): string
    {
        return self::next('customer_orders', 'reference', $tenantId, self::ONLINE_ORDER_PREFIX);
    }

    /**
     * The prefix followed by one more than the highest running number saved under it, deleted documents included.
     *
     * @param  literal-string  $column
     */
    private static function next(string $table, string $column, int $tenantId, string $prefix): string
    {
        $pattern = '/^'.preg_quote($prefix, '/').'(\d{1,9})$/';
        $sequence = (int) DB::table($table)
            ->where('tenant_id', $tenantId)
            ->where($column, 'like', $prefix.'%')
            ->where(DB::raw('LENGTH('.$column.')'), '<=', strlen($prefix) + 9)
            ->pluck($column)
            ->map(fn (string $number): int => preg_match($pattern, $number, $matches) ? (int) $matches[1] : 0)
            ->max();

        do {
            $number = $prefix.(++$sequence);
        } while (DB::table($table)->where('tenant_id', $tenantId)->where($column, $number)->exists());

        return $number;
    }
}
