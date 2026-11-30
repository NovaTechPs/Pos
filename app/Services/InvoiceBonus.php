<?php

namespace App\Services;

use App\Models\TenantSetting;

/**
 * Which branches leave the bonus (free units) out of their invoices.
 *
 * In such a branch the bonus field is hidden from sales, purchase and return invoices
 * and their prints. An invoice that already carries a bonus still shows it, so no
 * recorded quantity is ever hidden.
 */
class InvoiceBonus
{
    public const SETTING = 'bonus_hidden_branches';

    /** @return list<int> */
    public static function hiddenBranchIds(int $tenantId): array
    {
        $ids = json_decode((string) TenantSetting::get($tenantId, self::SETTING, '[]'), true);

        return is_array($ids) ? array_values(array_unique(array_map('intval', array_filter($ids, 'is_numeric')))) : [];
    }

    /** @param  array<int, int|string>  $branchIds */
    public static function setHiddenBranchIds(int $tenantId, array $branchIds): void
    {
        $ids = array_values(array_unique(array_map('intval', array_filter($branchIds, 'is_numeric'))));
        sort($ids);

        TenantSetting::set($tenantId, self::SETTING, $ids === [] ? null : json_encode($ids));
    }

    public static function hiddenFor(?int $tenantId, ?int $branchId): bool
    {
        return $tenantId && $branchId && in_array($branchId, self::hiddenBranchIds($tenantId), true);
    }

    /**
     * Whether an invoice of this branch shows the bonus: always, unless the branch hides it
     * and none of the invoice's lines carries a bonus.
     *
     * @param  iterable<int, float|int|string|null>  $bonusQuantities
     */
    public static function shows(?int $tenantId, ?int $branchId, iterable $bonusQuantities = []): bool
    {
        if (! self::hiddenFor($tenantId, $branchId)) {
            return true;
        }

        foreach ($bonusQuantities as $quantity) {
            if (abs((float) $quantity) > 0) {
                return true;
            }
        }

        return false;
    }
}
