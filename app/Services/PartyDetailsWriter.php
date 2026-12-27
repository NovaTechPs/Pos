<?php

namespace App\Services;

use App\Models\Party;
use Illuminate\Support\Facades\DB;

/**
 * Saves a customer's or supplier's details from the parties page and the reports alike.
 * Changing the opening balance moves the stored balance by the same difference, so the
 * statement keeps matching it; the stored balance is never set directly here.
 */
class PartyDetailsWriter
{
    /**
     * @param  array{name: string, phone?: ?string, email?: ?string, address?: ?string, tax_number?: ?string, type: string, opening_balance?: float|int|string|null, current_balance?: mixed, tenant_id?: mixed}  $details  the last two are ignored
     */
    public function update(int $tenantId, int $partyId, array $details): Party
    {
        unset($details['current_balance'], $details['tenant_id']);

        return DB::transaction(function () use ($tenantId, $partyId, $details): Party {
            $party = Party::query()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($partyId);

            $openingBalance = round((float) ($details['opening_balance'] ?? 0), 2);
            $difference = round($openingBalance - (float) $party->opening_balance, 2);
            $details['opening_balance'] = $openingBalance;

            if (abs($difference) >= 0.005) {
                $details['current_balance'] = round((float) $party->current_balance + $difference, 2);
            }

            $party->update($details);

            return $party;
        });
    }
}
