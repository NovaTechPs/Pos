<?php

namespace App\Services;

use App\Http\Controllers\Api\PosController;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Party;
use App\Models\Product;
use App\Models\TenantSetting;
use App\Models\User;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Brings a deleted invoice back from the bin for the app in one step, with the same writers its own screen
 * uses: «restore» saves it again under its number and takes it out of the bin, «copy» saves a new invoice
 * dated today and leaves the deleted one there. As on the web, the money paid on it is entered again, except
 * for a POS return, which comes back exactly as it was.
 */
class DeletedInvoiceRestorer
{
    public function __construct(private DeletedInvoiceBin $bin, private DataScope $scope) {}

    /**
     * The deleted invoice with its lines, or null when it is not in the bin or not the user's to see.
     *
     * @return array<string, mixed>|null
     */
    public function document(User $user, string $kind, int $id): ?array
    {
        $tenantId = (int) $user->tenant_id;

        return match ($kind) {
            'purchase' => $this->purchase($user, $tenantId, $id),
            'purchase_return' => $this->purchaseReturn($user, $tenantId, $id),
            default => ($order = $this->bin->trashedOrder($user, $tenantId, $id, $kind)) ? $this->order($order, $kind) : null,
        };
    }

    /**
     * @param  array{date?: ?string, paid?: float|int|string|null, payment_method?: ?string}  $choices
     * @return array{id: int, number: string}
     *
     * @throws DomainException when it cannot come back; the message says why.
     */
    public function save(User $user, string $kind, int $id, bool $restore, array $choices): array
    {
        return DB::transaction(function () use ($user, $kind, $id, $restore, $choices): array {
            $document = $this->document($user, $kind, $id)
                ?? throw new DomainException('الفاتورة المحذوفة استُرجعت من قبل أو لم تعد في سلة المحذوفات.');
            if ($kind === 'pos_return') {
                if (! $restore) {
                    throw new DomainException('مرتجع نقطة البيع يُسترجع كما كان، ونسخه من شاشة نقطة البيع.');
                }
                $return = $this->bin->trashedOrder($user, (int) $user->tenant_id, $id, $kind);
                app(SalesReturnDeletion::class)->restore($return);

                return ['id' => $id, 'number' => $document['number']];
            }
            $branchId = (int) $document['branch_id'];
            if (! DataScope::unrestricted($user) && ! in_array($branchId, $this->scope->creatableBranchIds($user, DeletedInvoiceBin::SCOPES[$kind]), true)) {
                throw new DomainException(DataScope::refusal(DeletedInvoiceBin::SCOPES[$kind]));
            }
            foreach ($document['lines'] as $line) {
                if ($line['name'] === null) {
                    throw new DomainException('أحد أصناف الفاتورة حُذف من المتجر. افتحها من الويب لاستبداله.');
                }
            }
            $choices = [
                'date' => $choices['date'] ?? ($restore ? $document['date'] : null) ?? now()->toDateString(),
                'paid' => $choices['paid'] ?? null,
                'payment_method' => $choices['payment_method'] ?? 'cash',
            ];

            return match ($kind) {
                'sale' => $this->saveSale($user, $document, $restore, $choices),
                'pos' => $this->savePos($user, $document, $restore, $choices),
                'purchase' => $this->savePurchase($user, $document, $restore, $choices),
                default => $this->saveReturn($user, $document, $restore, $choices),
            };
        });
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  array{date: string, paid: mixed, payment_method: string}  $choices
     * @return array{id: int, number: string}
     */
    private function saveSale(User $user, array $document, bool $restore, array $choices): array
    {
        $order = app(SalesInvoiceWriter::class)->save($user, [
            'branch_id' => $document['branch_id'], 'customer_id' => (int) $document['party_id'], 'invoice_date' => $choices['date'],
            'restore_order_id' => $restore ? $document['id'] : null,
            'discount' => $document['discount'], 'tax_percent' => $document['tax_percent'], 'notes' => $document['notes'],
            'paid_amount' => (float) $choices['paid'], 'payment_method' => $choices['payment_method'],
            'items' => array_values(array_map(fn (array $line): array => ['product_id' => $line['product_id'], 'quantity' => $line['quantity'], 'price' => $line['price'],
                'cost' => $line['cost'], 'bonus' => $line['bonus'], 'discount' => $line['discount'], 'total' => $line['total']], $document['lines'])),
        ]);

        return ['id' => (int) $order->id, 'number' => (string) $order->invoice_number];
    }

    /**
     * A POS invoice is sold again now, in the cashier's open shift, by the same rules as any POS sale.
     *
     * @param  array<string, mixed>  $document
     * @param  array{date: string, paid: mixed, payment_method: string}  $choices
     * @return array{id: int, number: string}
     */
    private function savePos(User $user, array $document, bool $restore, array $choices): array
    {
        $delivery = $document['delivery'];
        $sale = Request::create('/api/pos/orders', 'POST', array_filter([
            'branch_id' => $document['branch_id'], 'customer_id' => $document['party_id'],
            'restore_order_id' => $restore ? $document['id'] : null,
            'customer_name' => $document['party'] !== null ? mb_substr((string) $document['party'], 0, 255) : null,
            'discount' => $document['discount'], 'notes' => $document['notes'] ? mb_substr((string) $document['notes'], 0, 500) : null,
            'payment_method' => $choices['payment_method'], 'paid_amount' => $choices['paid'],
            'delivery_fee' => $delivery['fee'], 'delivery_party_id' => $delivery['party_id'],
            'delivery_customer_name' => $delivery['party_id'] ? $document['party'] : null,
            'delivery_customer_phone' => $delivery['party_id'] ? $delivery['phone'] : null,
            'delivery_customer_address' => $delivery['party_id'] ? $delivery['address'] : null,
            'items' => array_map(fn (array $line): array => ['product_id' => $line['product_id'], 'quantity' => $line['quantity'], 'price' => $line['price'],
                'is_gift' => $line['is_gift'], 'use_offer' => $line['use_offer']], $document['lines']),
        ], fn (mixed $value): bool => $value !== null));
        $sale->setUserResolver(fn (): User => $user);
        $order = app(PosController::class)->storeOrder($sale)->getData()->order;

        return ['id' => (int) $order->id, 'number' => (string) $order->invoice_number];
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  array{date: string, paid: mixed, payment_method: string}  $choices
     * @return array{id: int, number: string}
     */
    private function savePurchase(User $user, array $document, bool $restore, array $choices): array
    {
        $id = app(PurchaseWriter::class)->save($user, [
            'branch_id' => $document['branch_id'], 'supplier_id' => (int) $document['party_id'], 'invoice_date' => $choices['date'],
            'restore_purchase_id' => $restore ? $document['id'] : null, 'reference_number' => $restore ? $document['number'] : null,
            'discount' => $document['discount'], 'notes' => $document['notes'],
            'paid_amount' => (float) $choices['paid'], 'payment_method' => $choices['payment_method'],
            'items' => array_values(array_map(fn (array $line): array => ['product_id' => $line['product_id'], 'quantity' => $line['quantity'], 'price' => $line['price'],
                'bonus' => $line['bonus'], 'total' => $line['total'], 'expiry_date' => $line['expiry_date']], $document['lines'])),
        ]);

        return ['id' => $id, 'number' => (string) DB::table('purchases')->where('id', $id)->value('reference_number')];
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  array{date: string, paid: mixed, payment_method: string}  $choices
     * @return array{id: int, number: string}
     */
    private function saveReturn(User $user, array $document, bool $restore, array $choices): array
    {
        $tenantId = (int) $user->tenant_id;
        $isSale = $document['kind'] === 'sale_return';
        $partyId = (int) $document['party_id'];
        if (! Party::query()->where('tenant_id', $tenantId)->where('is_active', true)->lockForUpdate()->find($partyId)) {
            throw new DomainException('حساب الزبون أو المورد غير موجود أو موقوف.');
        }
        $ids = array_values(array_unique(array_column($document['lines'], 'product_id')));
        $remaining = $isSale ? $this->returnableSales($tenantId, $partyId, $ids)
            : app(PurchaseReturnWriter::class)->returnable($tenantId, $partyId, $ids)?->all();
        foreach ($remaining === null ? [] : $ids as $productId) {
            $units = array_sum(array_map(fn (array $line): float => $line['product_id'] === $productId ? $line['quantity'] + $line['bonus'] : 0.0, $document['lines']));
            if ($units > (float) ($remaining[$productId] ?? 0) + 0.00001) {
                throw new DomainException('كمية المرتجع تتجاوز الكمية التي تعامل بها هذا الزبون أو المورد سابقاً.');
            }
        }
        if ($restore) {
            $this->bin->forgetRestored($document['kind'], $tenantId, (int) $document['id']);
        }
        $number = $restore ? $document['number'] : ($isSale ? SalesInvoiceNumber::next($tenantId, $document['branch_id'], true) : DocumentNumber::purchaseReturn($tenantId));
        $data = ['date' => $choices['date'], 'party_id' => $partyId, 'discount_type' => $document['discount_type'],
            'discount_rate' => $document['discount_rate'], 'tax_percent' => $document['tax_percent'], 'paid' => (float) $choices['paid'],
            'payment_method' => $choices['payment_method'], 'notes' => $document['notes'], 'lines' => $document['lines']];
        $id = $isSale
            ? (int) app(SalesReturnWriter::class)->create($tenantId, $document['branch_id'], (int) $user->id, ['invoice_number' => $number] + $data)->id
            : app(PurchaseReturnWriter::class)->create($tenantId, $document['branch_id'], (int) $user->id, ['reference_number' => $number] + $data);

        return ['id' => $id, 'number' => (string) $number];
    }

    /**
     * What the customer bought and has not returned yet; null when the store does not limit returns.
     *
     * @param  list<int>  $productIds
     * @return array<int, float>|null
     */
    private function returnableSales(int $tenantId, int $partyId, array $productIds): ?array
    {
        if (TenantSetting::getBool($tenantId, 'returns_without_history')) {
            return null;
        }
        $units = fn (array $types) => DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.tenant_id', $tenantId)->where('orders.customer_id', $partyId)->whereIn('orders.type', $types)
            ->whereNull('orders.deleted_at')->whereIn('order_items.product_id', $productIds)->groupBy('order_items.product_id')
            ->selectRaw('order_items.product_id, SUM(order_items.quantity + order_items.bonus_quantity) as units');
        $sold = $units(['pos', 'wholesale', 'online'])->where('orders.status', 'completed')->pluck('units', 'product_id');
        $returned = $units(['return'])->pluck('units', 'product_id');

        return $sold->map(fn ($quantity, $productId): float => max(0, (float) $quantity - abs((float) ($returned[$productId] ?? 0))))->all();
    }

    /** @return array<string, mixed> */
    private function order(Order $order, string $kind): array
    {
        $isReturn = $order->type === 'return';
        $tax = abs((float) $order->tax_amount);
        $net = abs((float) $order->total) - $tax;

        return [
            'kind' => $kind, 'id' => (int) $order->id, 'number' => (string) $order->invoice_number,
            'party_id' => $order->customer_id ? (int) $order->customer_id : null, 'party' => $order->customer_name,
            'branch_id' => (int) $order->branch_id,
            'date' => (($isReturn ? null : $order->invoice_date) ?? $order->created_at)?->format('Y-m-d'),
            'notes' => $order->notes, 'discount' => abs((float) $order->discount),
            'discount_type' => $order->discount_type, 'discount_rate' => (float) $order->discount_rate,
            'tax_percent' => $isReturn ? ($net > 0 ? round($tax / $net * 100, 2) : 0.0) : (float) $order->tax_percent,
            'total' => abs((float) $order->total),
            'delivery' => ['fee' => (float) $order->delivery_fee, 'party_id' => $order->delivery_party_id ? (int) $order->delivery_party_id : null,
                'phone' => $order->customer_phone, 'address' => $order->customer_address],
            'lines' => $order->items->map(fn (OrderItem $item): array => [
                'product_id' => (int) $item->product_id, 'name' => $item->product?->name,
                'quantity' => abs((float) $item->quantity), 'bonus' => abs((float) ($item->bonus_quantity ?? 0)),
                'price' => (float) $item->unit_price, 'discount' => (float) $item->discount, 'total' => abs((float) $item->total_price),
                'cost' => (float) $item->cost_price, 'is_gift' => (bool) $item->is_gift, 'use_offer' => (float) ($item->offer_quantity ?? 0) > 0,
                'returned_to_stock' => (bool) ($item->returned_to_stock ?? true),
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed>|null */
    private function purchase(User $user, int $tenantId, int $id): ?array
    {
        $purchase = $this->bin->trashedPurchase($user, $tenantId, $id);
        if (! $purchase) {
            return null;
        }
        $items = DB::table('purchase_items')->where('purchase_id', $id)->orderBy('id')->get();
        $names = $this->names($tenantId, $items->pluck('product_id')->all());

        return [
            'kind' => 'purchase', 'id' => $id, 'number' => (string) $purchase->reference_number,
            'party_id' => $purchase->supplier_id ? (int) $purchase->supplier_id : null, 'party' => $this->partyName($tenantId, $purchase->supplier_id),
            'branch_id' => (int) $purchase->branch_id, 'date' => substr((string) ($purchase->invoice_date ?? $purchase->created_at), 0, 10),
            // The invoice discount is not stored: it is what the lines add up to above the total.
            'notes' => $purchase->notes, 'discount' => max(0, round((float) $items->sum('subtotal') - (float) $purchase->total, 2)),
            'total' => (float) $purchase->total,
            'lines' => $items->map(fn (object $item): array => [
                'product_id' => (int) $item->product_id, 'name' => $names[$item->product_id] ?? null,
                'quantity' => (float) $item->quantity, 'bonus' => (float) ($item->bonus_quantity ?? 0),
                'price' => (float) $item->unit_cost, 'total' => (float) $item->subtotal,
                'expiry_date' => $item->expiry_date ? substr((string) $item->expiry_date, 0, 10) : null,
            ])->all(),
        ];
    }

    /** @return array<string, mixed>|null */
    private function purchaseReturn(User $user, int $tenantId, int $id): ?array
    {
        $return = $this->bin->deletedPurchaseReturn($user, $tenantId, $id);
        if (! $return) {
            return null;
        }
        $payload = json_decode((string) $return->payload, true) ?: [];
        $lines = $payload['lines'] ?? [];
        $names = $this->names($tenantId, array_column($lines, 'product_id'));
        $total = abs((float) $return->total);
        $tax = abs((float) ($payload['tax_amount'] ?? 0));

        return [
            'kind' => 'purchase_return', 'id' => $id, 'number' => (string) $return->reference_number,
            'party_id' => $return->supplier_id ? (int) $return->supplier_id : null, 'party' => $this->partyName($tenantId, $return->supplier_id),
            'branch_id' => (int) $return->branch_id, 'date' => $return->invoice_date ? substr((string) $return->invoice_date, 0, 10) : null,
            'notes' => $payload['notes'] ?? null, 'discount_type' => $payload['discount_type'] ?? 'fixed',
            'discount_rate' => (float) ($payload['discount_rate'] ?? 0),
            'tax_percent' => $total > $tax ? round($tax / ($total - $tax) * 100, 2) : 0.0, 'total' => $total,
            'lines' => array_map(fn (array $line): array => [
                'product_id' => (int) $line['product_id'], 'name' => $names[$line['product_id']] ?? null,
                'quantity' => abs((float) $line['quantity']), 'bonus' => abs((float) ($line['bonus_quantity'] ?? 0)),
                'price' => (float) $line['unit_cost'], 'total' => round(abs((float) $line['quantity']) * (float) $line['unit_cost'], 2),
            ], $lines),
        ];
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return array<int, string>
     */
    private function names(int $tenantId, array $ids): array
    {
        return Product::query()->where('tenant_id', $tenantId)->whereIn('id', array_unique($ids))->pluck('name', 'id')->all();
    }

    private function partyName(int $tenantId, mixed $id): ?string
    {
        return $id ? Party::withTrashed()->where('tenant_id', $tenantId)->whereKey($id)->value('name') : null;
    }
}
