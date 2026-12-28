<?php

namespace App\Services;

use App\Models\Party;
use App\Models\Payment;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * Saves a new receipt or payment voucher for a branch, on the writer's open shift there, and moves the
 * account's balance with it. Shared by the apps' API and the Telegram bot.
 */
class VoucherWriter
{
    public function __construct(private PartyBalance $balances) {}

    /**
     * A receipt from an account, or from nobody in particular. With an account, the returned voucher also
     * carries its balance before and after («previous_balance», «current_balance») for printing.
     */
    public function receipt(User $user, int $branchId, ?int $partyId, float|string $amount, string $method, DateTimeInterface|string $date, ?string $notes): Payment
    {
        return DB::transaction(function () use ($user, $branchId, $partyId, $amount, $method, $date, $notes): Payment {
            $shift = ApiShiftLedger::activeForWrite((int) $user->tenant_id, $branchId, $user->id);
            $party = $partyId ? $this->lockedParty($user, $partyId) : null;
            $previous = $party ? (float) $party->current_balance : null;
            $payment = Payment::create([
                'tenant_id' => $user->tenant_id, 'branch_id' => $branchId, 'created_by' => $user->id,
                'party_id' => $party?->id, 'shift_id' => $shift?->id, 'type' => 'receipt',
                'voucher_number' => DocumentNumber::voucher((int) $user->tenant_id, 'receipt'),
                'amount' => $amount, 'payment_method' => $method, 'payment_date' => $date, 'notes' => $notes,
            ]);
            if ($party) {
                $this->balances->applySale($party, -((float) $amount));
                $payment->load('party:id,name,type,current_balance')
                    ->setAttribute('previous_balance', $previous)
                    ->setAttribute('current_balance', $party->fresh()?->current_balance);
            }

            return $payment;
        });
    }

    /** A payment to an account or, without one, an expense of the given category, which moves no balance. */
    public function payment(User $user, int $branchId, ?int $partyId, ?string $expenseCategory, float|string $amount, string $method, DateTimeInterface|string $date, ?string $notes): Payment
    {
        return DB::transaction(function () use ($user, $branchId, $partyId, $expenseCategory, $amount, $method, $date, $notes): Payment {
            $shift = ApiShiftLedger::activeForWrite((int) $user->tenant_id, $branchId, $user->id);
            $party = $partyId ? $this->lockedParty($user, $partyId) : null;
            $payment = Payment::create([
                'tenant_id' => $user->tenant_id, 'branch_id' => $branchId, 'created_by' => $user->id,
                'party_id' => $party?->id, 'type' => 'payment', 'shift_id' => $shift?->id,
                'voucher_number' => DocumentNumber::voucher((int) $user->tenant_id, 'payment'),
                'amount' => $amount, 'payment_method' => $method, 'payment_date' => $date, 'notes' => $notes,
                'expense_category' => $party ? null : $expenseCategory,
            ]);
            if ($party) {
                $this->balances->applyPurchase($party, -((float) $amount));
            }

            // The account with its balance after the payment, for the printed voucher.
            return $payment->load('party:id,name,type,current_balance');
        });
    }

    private function lockedParty(User $user, int $partyId): Party
    {
        return Party::query()->where('tenant_id', $user->tenant_id)->whereIn('type', ['customer', 'supplier', 'both'])
            ->where('is_active', true)->lockForUpdate()->findOrFail($partyId);
    }
}
