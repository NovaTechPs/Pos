<?php

namespace App\Services;

use App\Models\Order;

/**
 * One running number per branch for every sales invoice, whichever screen or app creates it
 * (POS, sales invoices, wholesale or the mobile/desktop API): A{branch}-{n}. Returns use R{branch}-{n}, and
 * the cash returns recorded straight from the POS without an invoice RN{branch}-{n}.
 * The Windows desktop app adds its device code: A{branch}{code}-{n}.
 */
class SalesInvoiceNumber
{
    /** Numbers of POS cash returns: the short RN{branch}-{n}, and the older RET-CASH-{uuid}. */
    private const CASH_RETURN_PATTERN = '/^(RN\d+[A-Z0-9]*-\d+|RET-CASH-.+)$/';

    public static function next(int $tenantId, int $branchId, bool $isReturn = false): string
    {
        return self::nextWithLetter($tenantId, $branchId, $isReturn ? 'R' : 'A');
    }

    /** The next number of a cash return recorded straight from the POS, without an invoice. */
    public static function nextCashReturn(int $tenantId, int $branchId): string
    {
        return self::nextWithLetter($tenantId, $branchId, 'RN');
    }

    public static function isCashReturn(string $number): bool
    {
        return preg_match(self::CASH_RETURN_PATTERN, $number) === 1;
    }

    /**
     * Limits a query on orders to the POS cash returns by their number.
     *
     * @template TQuery of \Illuminate\Contracts\Database\Query\Builder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function whereCashReturn($query)
    {
        $query->where(fn ($match) => $match->where('invoice_number', 'like', 'RET-CASH-%')->orWhere('invoice_number', 'like', 'RN%'));

        return $query;
    }

    private static function nextWithLetter(int $tenantId, int $branchId, string $letter): string
    {
        // A desktop device sells without seeing the numbers given meanwhile elsewhere, so it has its own sequence.
        $device = app(DeviceRecords::class);
        $prefix = $letter.$branchId.($device->enabled() ? $device->code($tenantId) : '').'-';

        // Older invoices carry nine random digits after the prefix, so only shorter numbers count towards the sequence.
        $latest = Order::withTrashed()
            ->where('tenant_id', $tenantId)
            ->where('invoice_number', 'like', $prefix.'%')
            ->whereRaw('LENGTH(invoice_number) < ?', [strlen($prefix) + 9])
            ->orderByRaw('LENGTH(invoice_number) DESC')
            ->orderByDesc('invoice_number')
            ->value('invoice_number');
        $sequence = max(0, (int) substr((string) $latest, strlen($prefix)));

        do {
            $number = $prefix.(++$sequence);
        } while (Order::withTrashed()->where('tenant_id', $tenantId)->where('invoice_number', $number)->exists());

        return $number;
    }
}
