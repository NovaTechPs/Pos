<?php

namespace App\Services;

use App\Models\BranchProduct;
use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use App\Models\TenantSetting;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Deletes a saved sales return of any kind (a POS cash return, a return of an invoice, a return from the
 * apps) and undoes what it did: the goods it put back on the shelf leave again, what it credited to the
 * customer's account is owed again, and its cash refund vouchers are deleted with it.
 */
class SalesReturnDeletion
{
    public function __construct(private PartyBalance $partyBalance) {}

    /**
     * @param  list<array{product_id: int, name: string, stock: float, returned: float, after: float}>  $approvedShortages  the shortages the user agreed to
     *
     * @throws ReturnStockShortage when it would put stock below zero without that approval
     */
    public function delete(Order $return, array $approvedShortages = []): void
    {
        if ($return->type !== 'return') {
            throw new DomainException('هذا المستند ليس مردود مبيعات.');
        }

        DB::transaction(function () use ($return, $approvedShortages): void {
            if ($return->status === 'completed') {
                $this->takeBackStock($return, $approvedShortages);
                $this->restoreCustomerBalance($return);
            }
            Payment::query()->where('tenant_id', $return->tenant_id)->where('order_id', $return->id)
                ->lockForUpdate()->get()->each(fn (Payment $payment) => $payment->delete());
            $return->delete();
        });
    }

    /**
     * Brings a deleted sales return back exactly as it was, under its number and date: its goods come back
     * on the shelf, the customer's account is credited again and its cash refund vouchers return. A return
     * of a closed shift, or of an invoice that was deleted or has since been returned in full, stays deleted.
     */
    public function restore(Order $return): void
    {
        if ($return->type !== 'return' || ! $return->trashed()) {
            throw new DomainException('المرتجع غير موجود في سلة المحذوفات.');
        }

        DB::transaction(function () use ($return): void {
            $return = Order::onlyTrashed()->where('tenant_id', $return->tenant_id)->lockForUpdate()->findOrFail($return->id);
            if ($return->shift_id && DB::table('shifts')->where('tenant_id', $return->tenant_id)->where('id', $return->shift_id)->value('status') !== 'open') {
                throw new DomainException('لا يمكن استرجاع مرتجع من شفت مغلق، لأن ذلك يغيّر صندوق الشفت بعد إغلاقه.');
            }
            $this->ensureInvoiceCanTakeItBack($return);
            $deletedAt = $return->deleted_at;
            $return->restore();
            if ($return->status === 'completed') {
                $this->returnStockToShelf($return);
                $credit = round(abs((float) $return->total) - abs((float) $return->paid_amount), 2);
                $customer = $return->customer_id && $credit >= 0.005
                    ? Party::query()->where('tenant_id', $return->tenant_id)->lockForUpdate()->find($return->customer_id) : null;
                if ($customer) {
                    $this->partyBalance->applySale($customer, -$credit);
                }
            }
            // Only the vouchers deleted with the return come back, not one removed earlier by an edit.
            Payment::onlyTrashed()->where('tenant_id', $return->tenant_id)->where('order_id', $return->id)
                ->when($deletedAt, fn ($query) => $query->where('deleted_at', '>=', $deletedAt->copy()->subMinute()))
                ->lockForUpdate()->get()->each(fn (Payment $payment) => $payment->restore());
        });
    }

    /** A return of an invoice may come back only while the invoice is there and still has those units left to return. */
    private function ensureInvoiceCanTakeItBack(Order $return): void
    {
        if (! $return->original_order_id) {
            return;
        }
        $invoice = Order::query()->where('tenant_id', $return->tenant_id)->whereKey($return->original_order_id)->with('items')->first();
        if (! $invoice) {
            throw new DomainException('فاتورة هذا المرتجع محذوفة، لذا لا يمكن استرجاعه.');
        }
        $returnedByOthers = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.tenant_id', $return->tenant_id)->where('orders.original_order_id', $invoice->id)
            ->where('orders.type', 'return')->where('orders.status', 'completed')->whereNull('orders.deleted_at')
            ->whereNotNull('order_items.original_order_item_id')
            ->groupBy('order_items.original_order_item_id')
            ->selectRaw('order_items.original_order_item_id AS line_id, SUM(ABS(order_items.quantity)) AS quantity')
            ->pluck('quantity', 'line_id');
        foreach ($return->items()->whereNotNull('original_order_item_id')->get() as $item) {
            $line = $invoice->items->firstWhere('id', $item->original_order_item_id);
            $sold = $line === null ? 0.0 : abs((float) $line->quantity);
            if (abs((float) $item->quantity) + (float) ($returnedByOthers[$item->original_order_item_id] ?? 0) > $sold + 0.00001) {
                throw new DomainException('أصناف هذا المرتجع أُرجعت من الفاتورة بمرتجع آخر بعد حذفه، لذا لا يمكن استرجاعه.');
            }
        }
    }

    private function returnStockToShelf(Order $return): void
    {
        foreach ($this->restockedQuantities($return) as $productId => $quantity) {
            $stock = BranchProduct::query()->where('tenant_id', $return->tenant_id)->where('branch_id', $return->branch_id)
                ->where('product_id', $productId)->lockForUpdate()->firstOrFail();
            StockMovementContext::forDocument($return, fn () => $stock->increment('stock_quantity', $quantity));
        }
    }

    /**
     * The units of each product the return put back in stock (damaged goods never entered it).
     *
     * @return Collection<int, float>
     */
    private function restockedQuantities(Order $return): Collection
    {
        return $return->items()->get()
            ->filter(fn ($item): bool => (bool) ($item->returned_to_stock ?? true))
            ->groupBy('product_id')
            ->map(fn ($items): float => (float) $items->sum(fn ($item): float => abs((float) $item->quantity) + abs((float) ($item->bonus_quantity ?? 0))))
            ->filter(fn (float $quantity): bool => $quantity >= 0.00001)
            ->sortKeys();
    }

    /** @param  list<array{product_id: int, name: string, stock: float, returned: float, after: float}>  $approvedShortages */
    private function takeBackStock(Order $return, array $approvedShortages): void
    {
        $removals = [];
        foreach ($this->restockedQuantities($return) as $productId => $quantity) {
            $stock = BranchProduct::query()->where('tenant_id', $return->tenant_id)->where('branch_id', $return->branch_id)
                ->where('product_id', $productId)->lockForUpdate()->firstOrFail();
            $removals[] = ['stock' => $stock, 'quantity' => $quantity];
        }
        if (! TenantSetting::getBool((int) $return->tenant_id, 'allow_negative_stock')) {
            ReturnStockShortage::refuseUnlessApproved($removals, $approvedShortages);
        }
        foreach ($removals as ['stock' => $stock, 'quantity' => $quantity]) {
            StockMovementContext::forDocument($return, fn () => $stock->decrement('stock_quantity', $quantity));
        }
    }

    /** What the return took off the customer's account (its value less the cash paid out) is owed again. */
    private function restoreCustomerBalance(Order $return): void
    {
        $credit = round(abs((float) $return->total) - abs((float) $return->paid_amount), 2);
        if (! $return->customer_id || $credit < 0.005) {
            return;
        }
        $customer = Party::query()->where('tenant_id', $return->tenant_id)->lockForUpdate()->find($return->customer_id);
        if ($customer) {
            $this->partyBalance->applySale($customer, $credit);
        }
    }
}
