<?php

namespace App\Concerns;

use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use Livewire\Attributes\Locked;

/**
 * Asks, before saving an invoice moved to another customer, what happens to its receipt vouchers: they are
 * put in the new customer's name, or deleted so the invoice stays unpaid on the new customer's account.
 */
trait AsksAboutInvoiceReceipts
{
    public bool $showReceiptCustomerModal = false;

    /** @var array{count?: int, amount?: float, from?: string, to?: string, mode?: string} */
    #[Locked]
    public array $receiptCustomerChange = [];

    /** The answer, for the save of this request only: true deletes the receipts, false moves them. */
    private ?bool $deleteReceiptsOfPreviousCustomer = null;

    /** Saves the invoice again the way it was being saved ($mode) when the question was asked. */
    abstract protected function resumeInvoiceSave(string $mode): mixed;

    /** True when the save must stop and wait for the answer. */
    protected function asksAboutReceipts(?int $orderId, ?Party $customer, string $mode): bool
    {
        $order = $orderId && $customer ? Order::query()->where('tenant_id', $customer->tenant_id)->find($orderId) : null;
        $receipts = $order && $order->customer_id && (int) $order->customer_id !== (int) $customer->id
            ? Payment::query()->where('tenant_id', $order->tenant_id)->where('order_id', $order->id)->where('type', 'receipt')->pluck('amount')
            : collect();
        if ($receipts->isEmpty()) {
            $this->deleteReceiptsOfPreviousCustomer = null;

            return false;
        }
        if ($this->deleteReceiptsOfPreviousCustomer !== null) {
            return false;
        }
        $this->receiptCustomerChange = [
            'count' => $receipts->count(),
            'amount' => round((float) $receipts->sum(), 2),
            'from' => (string) Party::withTrashed()->where('tenant_id', $order->tenant_id)->whereKey($order->customer_id)->value('name'),
            'to' => (string) $customer->name,
            'mode' => $mode,
        ];
        $this->showReceiptCustomerModal = true;

        return true;
    }

    public function answerReceiptCustomer(bool $deleteReceipts): mixed
    {
        if (! $this->showReceiptCustomerModal) {
            return null;
        }
        if ($deleteReceipts) {
            $this->authorize('accounting.receipt.delete');
        }
        $this->showReceiptCustomerModal = false;
        $this->deleteReceiptsOfPreviousCustomer = $deleteReceipts;

        return $this->resumeInvoiceSave($this->receiptCustomerChange['mode'] ?? 'save');
    }

    /** Applies the answer to the invoice's receipts, inside the transaction that saves the invoice. */
    protected function settleInvoiceReceipts(Order $order, ?Party $customer): void
    {
        $receipts = Payment::query()->where('tenant_id', $order->tenant_id)->where('order_id', $order->id)->where('type', 'receipt');
        if ($this->deleteReceiptsOfPreviousCustomer === true) {
            $receipts->lockForUpdate()->get()->each(fn (Payment $receipt) => $receipt->delete());
        } elseif ($customer) {
            $receipts->where(fn ($query) => $query->whereNull('party_id')->orWhere('party_id', '!=', $customer->id))
                ->update(['party_id' => $customer->id]);
        }
    }
}
