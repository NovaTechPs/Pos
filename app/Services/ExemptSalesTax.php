<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Takes the tax out of a tax-exempt store's past sales invoices and returns. Their prices stay
 * the same; the amount that was recorded as included tax becomes part of the profit.
 */
class ExemptSalesTax
{
    /** Invoices of the store that still record a tax. */
    public function taxedInvoices(int $tenantId): Builder
    {
        return DB::table('orders')->where('tenant_id', $tenantId)
            ->whereIn('type', ['pos', 'wholesale', 'online', 'return'])
            ->where(fn (Builder $query): Builder => $query->where('tax_amount', '!=', 0)->orWhere('tax_percent', '!=', 0));
    }

    /**
     * Sets the tax to zero and recalculates the profit as the invoice total, less the delivery fee
     * on a sale, minus its cost.
     *
     * @return int The number of invoices corrected.
     */
    public function remove(int $tenantId): int
    {
        return DB::transaction(fn (): int => $this->taxedInvoices($tenantId)->update([
            'total_profit' => DB::raw("ROUND(CASE WHEN type = 'return' THEN COALESCE(total, 0) - COALESCE(total_cost, 0) ELSE COALESCE(total, 0) - COALESCE(delivery_fee, 0) - COALESCE(total_cost, 0) END, 2)"),
            'tax_amount' => 0,
            'tax_percent' => 0,
            'updated_at' => now(),
        ]));
    }
}
