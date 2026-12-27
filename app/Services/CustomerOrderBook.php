<?php

namespace App\Services;

use App\Models\BranchProduct;
use App\Models\CustomerOrder;
use App\Models\CustomerOrderItem;
use App\Models\Order;
use App\Models\Party;
use App\Models\TenantSetting;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Orders a staff member takes for a customer («طلبية»): saved without touching stock or the customer's
 * balance, and «بانتظار البضاعة» while the branch does not hold what is left of it, «جاهزة للتجهيز» once it
 * does. It becomes a sale through sales invoices: all of it at once, or in parts (what is in stock now),
 * each invoice's share kept in customer_order_deliveries until nothing is left.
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
                app(DeviceRecords::class)->assertCustomerOrderWaits($order);
                $order->update($columns);
                $order->items()->delete();
            } else {
                // Born waiting or ready, so a new order is never announced as «أصبحت جاهزة».
                $delivered = [];
                $order = CustomerOrder::query()->create($columns + [
                    'tenant_id' => $tenantId,
                    'branch_id' => $branchId,
                    'source' => 'staff',
                    'created_by' => $user->id,
                    'reference' => DocumentNumber::customerOrder($tenantId),
                    'tracking_token' => Str::random(48),
                    'price_list' => 'wholesale',
                    'status' => $this->isShort($tenantId, $branchId, array_map(fn (array $line): float => $line['quantity'], $lines), $delivered)
                        ? 'waiting' : 'ready',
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

            $order = $this->refresh($order->fresh());
            // On a desktop device it waits in the local operations table until it is uploaded.
            app(DeviceRecords::class)->queueCustomerOrder($order);

            return $order;
        });
    }

    /**
     * A saved sale's goods as a new order for the customer («تحويل إلى عرض سعر»), each product at the average
     * price it was sold for. Free bonus units, the invoice discount and the delivery are not part of it.
     */
    public function fromInvoice(User $user, Order $invoice, int $customerId): CustomerOrder
    {
        $items = array_values($invoice->items()->get()->groupBy('product_id')
            ->map(fn (Collection $lines): array => ['quantity' => (float) $lines->sum('quantity'), 'total' => (float) $lines->sum('total_price')])
            ->filter(fn (array $line): bool => $line['quantity'] > 0)
            ->map(fn (array $line, int $productId): array => ['product_id' => $productId, 'quantity' => $line['quantity'],
                'price' => round(max(0, $line['total']) / $line['quantity'], 2)])
            ->all());

        return $this->save($user, [
            'branch_id' => (int) $invoice->branch_id,
            'customer_id' => $customerId,
            'notes' => trim(Str::before((string) $invoice->notes, 'ملاحظة التوصيل: ')),
            'items' => $items,
        ]);
    }

    /** The reference of the order the invoice was made from, or null. */
    public function sourceOf(Order $invoice): ?string
    {
        return CustomerOrder::query()->where('tenant_id', $invoice->tenant_id)
            ->where(fn ($query) => $query->where('order_id', $invoice->id)->orWhereIn('id', DB::table('customer_order_deliveries')
                ->where('tenant_id', $invoice->tenant_id)->where('order_id', $invoice->id)->select('customer_order_id')))
            ->value('reference');
    }

    /**
     * Every line of the order with what was already invoiced, what is left, what the branch holds now
     * and what is still missing of what is left.
     *
     * @return Collection<int, covariant array{id: int, product_id: int, name: string, product_number: ?string, quantity: float,
     *     price: float, total: float, delivered: float, remaining: float, available: float, short: float}>
     */
    public function lines(CustomerOrder $order): Collection
    {
        $items = $order->relationLoaded('items') ? $order->items : $order->items()->get();
        $items->loadMissing('product:id,name,product_number');
        $productIds = array_values($items->pluck('product_id')->map(fn ($id): int => (int) $id)->all());
        $available = $this->available((int) $order->tenant_id, (int) $order->branch_id, $productIds);
        $delivered = $this->delivered($order);

        return $items->map(function (CustomerOrderItem $item) use ($available, $delivered): array {
            $quantity = (float) $item->quantity;
            $taken = $delivered[(int) $item->product_id] ?? 0.0;
            $remaining = round(max(0, $quantity - $taken), 3);
            $held = $available[(int) $item->product_id] ?? 0.0;

            return [
                'id' => (int) $item->id,
                'product_id' => (int) $item->product_id,
                'name' => (string) ($item->product->name ?? $item->product_name ?? 'صنف'),
                'product_number' => $item->product?->product_number,
                'quantity' => $quantity,
                'price' => (float) $item->unit_price,
                'total' => (float) $item->total,
                'delivered' => round($taken, 3),
                'remaining' => $remaining,
                'available' => $held,
                'short' => round(max(0, $remaining - $held), 3),
            ];
        })->values();
    }

    /**
     * The invoices made from the order so far, oldest first.
     *
     * @return list<array{id: int, invoice_number: ?string}>
     */
    public function invoices(CustomerOrder $order): array
    {
        $ids = DB::table('customer_order_deliveries')->where('tenant_id', $order->tenant_id)->where('customer_order_id', $order->id)
            ->distinct()->pluck('order_id')->map(fn ($id): int => (int) $id);
        if ($order->order_id) {
            $ids->push((int) $order->order_id);
        }

        return array_values(Order::withoutGlobalScopes()->whereIn('id', $ids->unique()->all())->orderBy('id')->get(['id', 'invoice_number'])
            ->map(fn (Order $invoice): array => ['id' => (int) $invoice->id, 'invoice_number' => $invoice->invoice_number])->all());
    }

    /**
     * Records what a new sales invoice took from the order, line by line (never more than is left of a line).
     * The order is closed («تمت الفوترة») once nothing is left; otherwise it waits for the rest.
     */
    public function recordInvoice(int $tenantId, int $customerOrderId, Order $invoice): void
    {
        $order = CustomerOrder::query()->where('tenant_id', $tenantId)->whereNull('order_id')
            ->whereIn('status', CustomerOrder::OPEN)->lockForUpdate()->with('items')->find($customerOrderId);
        if (! $order) {
            return;
        }
        // Bonus units are free goods, not the quantity the customer ordered.
        $invoiced = DB::table('order_items')->where('order_id', $invoice->id)->groupBy('product_id')
            ->selectRaw('product_id, SUM(quantity) AS quantity')->pluck('quantity', 'product_id')
            ->map(fn ($quantity): float => (float) $quantity)->all();
        $left = 0.0;
        foreach ($this->lines($order) as $line) {
            $take = round(min($line['remaining'], $invoiced[$line['product_id']] ?? 0), 3);
            if ($take > 0) {
                DB::table('customer_order_deliveries')->insert(['tenant_id' => $tenantId, 'customer_order_id' => $order->id,
                    'order_id' => $invoice->id, 'product_id' => $line['product_id'], 'quantity' => $take,
                    'created_at' => now(), 'updated_at' => now()]);
                $invoiced[$line['product_id']] -= $take;
            }
            $left += max(0, $line['remaining'] - $take);
        }
        if ($left <= 0.0005) {
            $order->forceFill(['status' => 'invoiced', 'order_id' => $invoice->id])->save();

            return;
        }
        // Partly invoiced: a staff order waits for the rest; an online order stays being prepared.
        if ($order->source === 'staff' && $order->status === 'processing') {
            $order->forceFill(['status' => 'waiting'])->save();
        }
        $this->refresh($order->unsetRelation('items'));
    }

    /** A waiting staff order whose remaining goods are all in becomes ready, and back when they are sold elsewhere. */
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
     * Gives the orders a deleted invoice was made from their share back (call it once the invoice's stock is
     * back): an online order goes back to «قيد التجهيز», a staff order to waiting or ready by its stock.
     */
    public function reopen(int $tenantId, int $invoiceId): void
    {
        $orderIds = DB::table('customer_order_deliveries')->where('tenant_id', $tenantId)->where('order_id', $invoiceId)
            ->distinct()->pluck('customer_order_id')->map(fn ($id): int => (int) $id)->all();
        DB::table('customer_order_deliveries')->where('tenant_id', $tenantId)->where('order_id', $invoiceId)->delete();
        CustomerOrder::query()->where('tenant_id', $tenantId)
            ->where(fn ($query) => $query->where('order_id', $invoiceId)->orWhereIn('id', $orderIds))->get()
            ->each(function (CustomerOrder $order) use ($invoiceId): void {
                if ((int) $order->order_id === $invoiceId || $order->status === 'invoiced') {
                    $order->forceFill(['order_id' => null, 'status' => $order->source === 'staff' ? 'waiting' : 'processing'])->save();
                }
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

    /** Re-checks every store that has staff orders waiting for their goods (the scheduler, every few minutes). */
    public function refreshAll(): void
    {
        CustomerOrder::query()->where('source', 'staff')->where('status', 'waiting')->distinct()->pluck('tenant_id')
            ->each(fn ($tenantId) => $this->refreshOpen((int) $tenantId));
    }

    /** Ready orders still waiting to be prepared: the count shown as a notice. */
    public function readyCount(int $tenantId): int
    {
        return CustomerOrder::query()->where('tenant_id', $tenantId)->where('source', 'staff')->where('status', 'ready')->count();
    }

    /**
     * What was already invoiced of each product of the order.
     *
     * @return array<int, float>
     */
    private function delivered(CustomerOrder $order): array
    {
        if (! $order->exists) {
            return [];
        }

        return DB::table('customer_order_deliveries')->where('tenant_id', $order->tenant_id)->where('customer_order_id', $order->id)
            ->groupBy('product_id')->selectRaw('product_id, SUM(quantity) AS quantity')->pluck('quantity', 'product_id')
            ->mapWithKeys(fn ($quantity, $productId): array => [(int) $productId => (float) $quantity])->all();
    }

    /**
     * @param  array<int, float>  $quantities  product id => quantity still wanted
     * @param  array<int, float>  $delivered
     */
    private function isShort(int $tenantId, int $branchId, array $quantities, array $delivered): bool
    {
        $available = $this->available($tenantId, $branchId, array_keys($quantities));
        foreach ($quantities as $productId => $quantity) {
            if ($quantity - ($delivered[$productId] ?? 0) > ($available[$productId] ?? 0) + 0.0005) {
                return true;
            }
        }

        return false;
    }

    /**
     * What the branch holds of each product (every branch's stock when the store shares one stock).
     *
     * @param  list<int>  $productIds
     * @return array<int, float>
     */
    private function available(int $tenantId, int $branchId, array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }
        $shared = TenantSetting::getBool($tenantId, 'unified_stock');

        return BranchProduct::withoutGlobalScopes()->where('tenant_id', $tenantId)
            ->whereIn('product_id', $productIds)
            ->when(! $shared, fn ($query) => $query->where('branch_id', $branchId))
            ->get(['product_id', 'stock_quantity'])->groupBy('product_id')
            ->map(fn ($rows): float => round((float) $rows->sum(fn ($row) => max(0, (float) $row->stock_quantity)), 3))
            ->all();
    }
}
