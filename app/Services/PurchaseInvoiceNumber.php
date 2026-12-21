<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Short running numbers for purchase invoices the store does not number itself: P1, P2, P3…
 * A desktop device numbers its own as «PK7QX-1», with its code, so they never repeat a number given
 * meanwhile by the website or another device. A number typed by the user (usually the supplier's own)
 * is kept as it is.
 */
class PurchaseInvoiceNumber
{
    private const PATTERN = '/^P(\d{1,9})$/';

    private const DEVICE_PATTERN = '/^P[A-Z2-9]{4}-\d{1,9}$/';

    public static function next(int $tenantId): string
    {
        $device = app(DeviceRecords::class);
        if ($device->enabled()) {
            $prefix = 'P'.$device->code($tenantId).'-';
            $sequence = DB::table('purchases')->where('tenant_id', $tenantId)->where('reference_number', 'like', $prefix.'%')
                ->pluck('reference_number')->max(fn (string $number): int => (int) substr($number, strlen($prefix))) ?? 0;
            do {
                $number = $prefix.(++$sequence);
            } while (DB::table('purchases')->where('tenant_id', $tenantId)->where('reference_number', $number)->exists());

            return $number;
        }

        $sequence = DB::table('purchases')
            ->where('tenant_id', $tenantId)
            ->where('reference_number', 'like', 'P%')
            ->whereRaw('LENGTH(reference_number) <= 10')
            ->pluck('reference_number')
            ->map(fn (string $number): int => preg_match(self::PATTERN, $number, $matches) ? (int) $matches[1] : 0)
            ->max() ?? 0;

        do {
            $number = 'P'.(++$sequence);
        } while (DB::table('purchases')->where('tenant_id', $tenantId)->where('reference_number', $number)->exists());

        return $number;
    }

    /** Whether the number was made by the system (old long numbers or the short running ones), so it may be replaced when taken. */
    public static function isGenerated(string $number): bool
    {
        return str_starts_with($number, 'PUR-') || preg_match(self::PATTERN, $number) === 1
            || preg_match(self::DEVICE_PATTERN, $number) === 1;
    }
}
