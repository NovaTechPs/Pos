<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use App\Models\User;
use App\Services\PartyBalance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A saved receipt («سند قبض») or payment voucher («سند صرف» / expense) opened from a report or an
 * account statement in the app, and changed there: its amount, date, method and notes, with the
 * party's balance corrected by the difference and a linked sales invoice's paid amount kept in step,
 * as the web voucher pages do when they edit a voucher (its party stays as it is).
 */
class VoucherEditController extends Controller
{
    private const METHODS = ['cash' => 'نقداً', 'card' => 'بطاقة', 'bank_transfer' => 'تحويل بنكي', 'cheque' => 'شيك'];

    public function show(Request $request, int $voucher): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $payment = $this->find($user, $voucher);
        abort_unless($user->can($this->viewPermission($payment)), 403);

        return response()->json(['voucher' => $this->present($user, $payment)]);
    }

    public function update(Request $request, int $voucher): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'payment_date' => ['required', 'date'],
            'payment_method' => ['required', 'in:'.implode(',', array_keys(self::METHODS))],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);
        $payment = $this->find($user, $voucher);
        abort_unless($user->can($this->editPermission($payment)), 403, 'لا تملك صلاحية تعديل هذا السند.');
        if ($refusal = $this->refusal($user, $payment)) {
            throw ValidationException::withMessages(['voucher' => $refusal]);
        }

        DB::transaction(function () use ($user, $voucher, $data): void {
            $payment = Payment::query()->visibleTo($user)->where('tenant_id', $user->tenant_id)
                ->whereIn('type', ['receipt', 'payment'])->lockForUpdate()->findOrFail($voucher);
            $oldAmount = (float) $payment->amount;
            $newAmount = round((float) $data['amount'], 2);
            if ($accountPartyId = $payment->accountPartyId()) {
                $party = Party::query()->withTrashed()->where('tenant_id', $user->tenant_id)->lockForUpdate()->findOrFail($accountPartyId);
                // A receipt lowers what the customer owes; a payment lowers what the store owes the supplier.
                $payment->type === 'receipt'
                    ? app(PartyBalance::class)->applySale($party, $oldAmount - $newAmount)
                    : app(PartyBalance::class)->applyPurchase($party, $oldAmount - $newAmount);
            }
            $payment->update([
                'party_id' => $accountPartyId,
                'payment_date' => $data['payment_date'],
                'payment_method' => $data['payment_method'],
                'amount' => $newAmount,
                'notes' => trim((string) ($data['notes'] ?? '')) ?: null,
            ]);
            if ($payment->type === 'receipt' && $payment->order_id) {
                $this->syncLinkedOrder((int) $user->tenant_id, (int) $payment->order_id);
            }
        });

        $payment = $this->find($user, $voucher);

        return response()->json([
            'message' => ($payment->type === 'receipt' ? 'تم تحديث سند القبض ' : 'تم تحديث سند الصرف ').$payment->voucher_number.'.',
            'voucher' => $this->present($user, $payment),
        ]);
    }

    private function find(User $user, int $id): Payment
    {
        return Payment::query()->visibleTo($user)->where('tenant_id', $user->tenant_id)
            ->whereIn('type', ['receipt', 'payment'])->with(['party:id,name', 'order:id,invoice_number,type', 'purchase:id,reference_number'])
            ->findOrFail($id);
    }

    private function viewPermission(Payment $payment): string
    {
        return $payment->type === 'receipt' ? 'accounting.receipt.view' : 'accounting.voucher.view';
    }

    private function editPermission(Payment $payment): string
    {
        return $payment->type === 'receipt' ? 'accounting.receipt.edit' : 'accounting.voucher.edit';
    }

    /** Why this voucher cannot be changed here, as the web voucher pages refuse it, or null. */
    private function refusal(User $user, Payment $payment): ?string
    {
        if ($payment->purchase_return_id || ($payment->order_id && $payment->order?->type === 'return')) {
            return 'عدّل أو احذف الدفعة من فاتورة المردود المرتبطة بها.';
        }
        if (! $payment->mayBeChangedBy($user)) {
            return 'لا تملك صلاحية تعديل هذا السند في هذا الفرع.';
        }

        return null;
    }

    /** A receipt linked to a sales invoice sets what the invoice shows as paid. */
    private function syncLinkedOrder(int $tenantId, int $orderId): void
    {
        $order = Order::query()->where('tenant_id', $tenantId)->withTrashed()->lockForUpdate()->find($orderId);
        if (! $order || $order->trashed() || $order->type === 'return') {
            return;
        }
        $receipts = (float) Payment::query()->where('tenant_id', $tenantId)->where('order_id', $order->id)->where('type', 'receipt')->sum('amount');
        $paid = min(max(0, (float) $order->total), $receipts + (float) $order->delivery_fee);
        $order->update(['paid_amount' => $paid, 'payment_status' => $paid >= (float) $order->total ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid')]);
    }

    /** @return array<string, mixed> */
    private function present(User $user, Payment $payment): array
    {
        $refusal = $user->can($this->editPermission($payment)) ? $this->refusal($user, $payment) : 'لا تملك صلاحية تعديل هذا السند.';

        return [
            'id' => (int) $payment->id,
            'type' => $payment->type,
            'title' => match (true) {
                $payment->type === 'receipt' => 'سند قبض',
                $payment->expense_category !== null => 'سند مصروف',
                default => 'سند صرف',
            },
            'voucher_number' => $payment->voucher_number,
            'party' => $payment->party->name ?? Party::withTrashed()->where('tenant_id', $payment->tenant_id)->find($payment->accountPartyId())->name ?? $payment->expense_category,
            'amount' => round((float) $payment->amount, 2),
            'payment_date' => optional($payment->payment_date)->format('Y-m-d') ?? substr((string) $payment->created_at, 0, 10),
            'payment_method' => array_key_exists((string) $payment->payment_method, self::METHODS) ? $payment->payment_method : 'cash',
            'notes' => $payment->notes,
            'linked' => $payment->order->invoice_number ?? $payment->purchase?->reference_number,
            'editable' => $refusal === null,
            'refusal' => $refusal,
        ];
    }
}
