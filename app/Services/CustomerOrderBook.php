<?php

namespace App\Services;

use App\Models\BranchProduct;
use App\Models\CustomerOrder;
use App\Models\Party;
use App\Models\TenantSetting;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Orders a staff member takes for a customer («طلبية»): saved without touching stock or the customer's
 * balance, and «بانتظار البضاعة» while the branch does not hold every line, «جاهزة للتجهيز» once it does.
 * The order becomes a sale only when it is turned into a sales invoice.
 */
class CustomerOrderBook
{
    /**
     * Creates the order, or changes it when $data['order_id'] names an open staff order.
     *
     * @param  array{branch_id: int, order_id?: int|null, customer_id: int, visit_date?: string|null, notes?: string|null,
     *     items: list<array{product_id: int, quantity: float|int|string, price: float|int|string}>}  $data
     */
    public function save(User $user, array $data): CustomerOrder
    {
        $tenantId = (int) $user->tenant_id;
        $branchId = (int) $data['branch_id'];
        $lines = [];
        foreach ($data['items'] as $item) {
            $quantity = round((float) $item['quantity'], 3);
            if ($quantity <= 0) {
                continue;
            }
            $productId = (int) $item['product_id'];
            // The same product twice is one line, at the last price typed.
            $lines[$productId] = ['quantity' => round(($lines[$productId]['quantity'] ?? 0) + $quantity, 3),
                'price' => round(max(0, (float) $item['price']), 2)];
        }
        if ($lines === []) {
            throw ValidationException::withMessages(['items' => 'أضف صنفاً واحداً على الأقل إلى الطلبية.']);
        }
        $customer = Party::query()->where('tenant_id', $tenantId)->whereIn('type', ['customer', 'both'])
            ->where('is_active', true)->find((int) $data['customer_id']);
        if (! $customer) {
            throw ValidationException::withMessages(['customer_id' => 'اختر زبون الطلبية.']);
        }
        $products = BranchProduct::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('branch_id', $branchId)
            ->whereIn('product_id', array_keys($lines))->with('product:id,name')->get()->keyBy('product_id');
        if ($products->count() !== count($lines)) {
            throw ValidationException::withMessages(['items' => 'أحد أصناف الطلبية غير موجود في هذا الفرع.']);
        }

        return DB::transaction(function () use ($user, $tenantId, $branchId, $data, $lines, $customer, $products): CustomerOrder {
            $columns = [
                'party_id' => $customer->id,
                'customer_name' => $customer->name,
                'customer_phone' => (string) ($customer->phone ?? ''),
                'notes' => trim((string) ($data['notes'] ?? '')) ?: null,
                'visit_date' => ! empty($data['visit_date']) ? $data['visit_date'] : null,
                'total' => round(array_sum(array_map(fn (array $line): float => $line['quantity'] * $line['price'], $lines)), 2),
            ];
            if (! empty($data['order_id'])) {
                $order = CustomerOrder::query()->where('tenant_id', $tenantId)->where('source', 'staff')
                    ->lockForUpdate()->find((int) $data['order_id']);
                if (! $order || $order->order_id || ! in_array($order->status, CustomerOrder::OPEN, true)) {
                    throw ValidationException::withMessages(['order_id' => 'لا يمكن تعديل هذه الطلبية؛ ربما تمت فوترتها أو إلغاؤها.']);
                }
                $order->update($columns);
                $order->items()->delete();
            } else {
                $order = CustomerOrder::query()->create($columns + [
                    'tenant_id' => $tenantId,
                    'branch_id' => $branchId,
                    'source' => 'staff',
                    'created_by' => $user->id,
                    'reference' => 'ORD-'.now()->format('ymd').'-'.Str::upper(Str::random(5)),
                    'tracking_token' => Str::random(48),
                    'price_list' => 'wholesale',
                    'status' => 'waiting',
                ]);
            }
            foreach ($lines as $productId => $line) {
                $order->items()->create([
                    'tenant_id' => $tenantId,
                    'product_id' => $productId,
                    'product_name' => $products[$productId]->product?->name,
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['price'],
                    'total' => round($line['quantity'] * $line['price'], 2),
                ]);
            }

            return $this->refresh($order->fresh());
        });
    }

    /**
     * Every line of the order with what the branch holds of it now and what is still missing.
     *
     * @return Collection<int, array{id: int, product_id: int, name: string, product_number: ?string, quantity: float,
     *     price: float, total: float, available: float, short: float}>
     */
    public function lines(CustomerOrder $order): Collection
    {
        $items = $order->relationLoaded('items') ? $order->items : $order->items()->get();
        $items->loadMissing('product:id,name,product_number');
        $available = $this->available($order, $items->pluck('product_id')->map(fn ($id): int => (int) $id)->all());

        return $items->map(function ($item) use ($available): array {
            $quantity = (float) $item->quantity;
            $held = $available[(int) $item->product_id] ?? 0.0;

            return [
                'id' => (int) $item->id,
                'product_id' => (int) $item->product_id,
                'name' => (string) ($item->product?->name ?? $item->product_name ?? 'صنف'),
                'product_number' => $item->product?->product_number,
                'quantity' => $quantity,
                'price' => (float) $item->unit_price,
                'total' => (float) $item->total,
                'available' => $held,
                'short' => round(max(0, $quantity - $held), 3),
            ];
        })->values();
    }

    /** A waiting staff order whose goods are all in becomes ready, and back when they are sold elsewhere. */
    public function refresh(CustomerOrder $order): CustomerOrder
    {
        if ($order->source !== 'staff' || ! in_array($order->status, ['waiting', 'ready'], true)) {
            return $order;
        }
        $status = $this->lines($order)->contains(fn (array $line): bool => $line['short'] > 0) ? 'waiting' : 'ready';
        if ($status !== $order->status) {
            $order->forceFill(['status' => $status])->save();
        }

        return $order;
    }

    /**
     * Opens again the order a deleted invoice was made from (call it once the invoice's stock is back):
     * an online order goes back to «قيد التجهيز», a staff order to waiting or ready by its stock.
     */
    public function reopen(int $tenantId, int $invoiceId): void
    {
        CustomerOrder::query()->where('tenant_id', $tenantId)->where('order_id', $invoiceId)->get()
            ->each(function (CustomerOrder $order): void {
                $order->forceFill(['order_id' => null, 'status' => $order->source === 'staff' ? 'waiting' : 'processing'])->save();
                $this->refresh($order);
            });
    }

    /** Re-checks the store's waiting and ready staff orders against the stock as it is now. */
    public function refreshOpen(int $tenantId): void
    {
        CustomerOrder::query()->where('tenant_id', $tenantId)->where('source', 'staff')
            ->whereIn('status', ['waiting', 'ready'])->with('items')->get()
            ->each(fn (CustomerOrder $order) => $this->refresh($order));
    }

    /** Ready orders still waiting to be prepared: the count shown as a notice. */
    public function readyCount(int $tenantId): int
    {
        return CustomerOrder::query()->where('tenant_id', $tenantId)->where('source', 'staff')->where('status', 'ready')->count();
    }

    /**
     * What the order's branch holds of each product (every branch's stock when the store shares one stock).
     *
     * @param  list<int>  $productIds
     * @return array<int, float>
     */
    private function available(CustomerOrder $order, array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }
        $shared = TenantSetting::getBool((int) $order->tenant_id, 'unified_stock');

        return BranchProduct::withoutGlobalScopes()->where('tenant_id', $order->tenant_id)
            ->whereIn('product_id', $productIds)
            ->when(! $shared, fn ($query) => $query->where('branch_id', $order->branch_id))
            ->get(['product_id', 'stock_quantity'])->groupBy('product_id')
            ->map(fn ($rows): float => round((float) $rows->sum(fn ($row) => max(0, (float) $row->stock_quantity)), 3))
            ->all();
    }
}
