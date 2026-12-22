<?php

namespace App\Services;

use App\Models\BranchProduct;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Product;
use App\Models\TenantSetting;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Saves, changes and deletes purchase returns to a supplier («مردود مشتريات» of the returns page): the return, its
 * lines, the goods out of stock, the moving average cost, the supplier's balance and the money received back. Used by
 * the returns page and the apps, and by the central server for a return saved on a desktop device without internet.
 */
class PurchaseReturnWriter
{
    /**
     * @param  array{reference_number: string, date: string, party_id: int, discount_type: string, discount_rate: float,
     *     tax_percent: float, paid: float, payment_method: string, notes: ?string,
     *     lines: list<array{product_id: int, quantity: float, bonus?: float, price: float}>}  $data
     *
     * @throws DomainException when the payment or discount exceeds the return, or stock does not hold its goods.
     */
    public function create(int $tenantId, int $branchId, ?int $createdBy, array $data): int
    {
        return DB::transaction(function () use ($tenantId, $branchId, $createdBy, $data): int {
            $lines = $this->lines($data['lines']);
            $totals = $this->totals($tenantId, $lines, $data);
            $paid = round(max(0, (float) $data['paid']), 2);

            $party = Party::query()->where('tenant_id', $tenantId)->where('is_active', true)->lockForUpdate()->findOrFail($data['party_id']);
            $products = Product::query()->where('tenant_id', $tenantId)->whereIn('id', array_column($lines, 'product_id'))->get()->keyBy('id');
            $leaving = [];
            foreach ($lines as $line) {
                $products->get($line['product_id']) ?? throw new DomainException('أحد أصناف المردود غير موجود.');
                $leaving[$line['product_id']] = ($leaving[$line['product_id']] ?? 0) + $line['quantity'] + $line['bonus'];
            }
            $stocks = [];
            foreach ($leaving as $productId => $quantity) {
                $stock = BranchProduct::query()->where('tenant_id', $tenantId)->where('branch_id', $branchId)
                    ->where('product_id', $productId)->lockForUpdate()->first();
                if (! $stock || (float) $stock->stock_quantity - $quantity < -0.00001) {
                    throw new DomainException('المخزون غير كافٍ لتنفيذ مردود المشتريات.');
                }
                $stocks[$productId] = $stock;
            }
            $costPlan = $this->costPlan($tenantId, $lines);

            $id = DB::table('purchase_returns')->insertGetId([
                'tenant_id' => $tenantId, 'branch_id' => $branchId, 'supplier_id' => $party->id,
                'reference_number' => $data['reference_number'], 'payment_method' => $data['payment_method'],
                'discount_type' => $data['discount_type'], 'discount_rate' => (float) $data['discount_rate'], 'discount' => $totals['discount'],
                'subtotal' => $totals['subtotal'], 'total' => $totals['total'], 'tax_amount' => $totals['tax'], 'paid_amount' => $paid,
                'notes' => $data['notes'] ?: null, 'created_by' => $createdBy,
                'created_at' => Carbon::parse($data['date'])->startOfDay(), 'updated_at' => now(),
            ]);
            $this->insertLines($tenantId, $id, $lines);
            foreach ($leaving as $productId => $quantity) {
                if ($quantity > 0.00001) {
                    StockMovementContext::reference('purchase_return', $id,
                        fn () => $stocks[$productId]->decrement('stock_quantity', $quantity), $data['reference_number']);
                }
            }
            $this->applyCostPlan($tenantId, $costPlan);

            app(PartyBalance::class)->applyPurchase($party->refresh(), -($totals['total'] - $paid));
            if ($paid > 0) {
                Payment::query()->create([
                    'tenant_id' => $tenantId, 'branch_id' => $branchId, 'party_id' => $party->id, 'purchase_return_id' => $id,
                    'type' => 'receipt', 'amount' => $paid, 'payment_method' => $data['payment_method'],
                    'payment_date' => $data['date'], 'notes' => 'دفعة مردود '.$data['reference_number'],
                    'created_by' => $createdBy, 'voucher_number' => DocumentNumber::voucher($tenantId, 'receipt'),
                ]);
            }

            return $id;
        });
    }

    /**
     * Replaces a saved return with $data (as in create(), its number included): what it did to the stock, the
     * cost, the supplier's balance and the money received is undone, then done again with the new lines.
     *
     * @param  object  $old  its purchase_returns row
     * @param  array{reference_number: string, date: string, party_id: int, discount_type: string, discount_rate: float,
     *     tax_percent: float, paid: float, payment_method: string, notes: ?string,
     *     lines: list<array{product_id: int, quantity: float, bonus?: float, price: float}>}  $data
     *
     * @throws DomainException when the payment or discount exceeds the return, or stock does not hold its goods.
     */
    public function update(object $old, int $branchId, ?int $userId, array $data): void
    {
        $tenantId = (int) $old->tenant_id;
        DB::transaction(function () use ($old, $tenantId, $branchId, $userId, $data): void {
            $old = DB::table('purchase_returns')->where('tenant_id', $tenantId)->where('id', $old->id)->lockForUpdate()->first()
                ?? throw new DomainException('المردود غير موجود.');
            $lines = $this->lines($data['lines']);
            $totals = $this->totals($tenantId, $lines, $data);
            $paid = round(max(0, (float) $data['paid']), 2);
            $party = Party::query()->where('tenant_id', $tenantId)->where('is_active', true)->lockForUpdate()->findOrFail($data['party_id']);
            $oldLines = $this->savedLines($tenantId, (int) $old->id);
            $changes = $this->stockChanges($tenantId, $old, $oldLines, $branchId, $lines);
            $costPlan = $this->costPlan($tenantId, $lines, $oldLines);
            $this->reverseBalance($old);

            DB::table('purchase_returns')->where('id', $old->id)->update([
                'branch_id' => $branchId, 'supplier_id' => $party->id,
                'reference_number' => $data['reference_number'], 'payment_method' => $data['payment_method'],
                'discount_type' => $data['discount_type'], 'discount_rate' => (float) $data['discount_rate'], 'discount' => $totals['discount'],
                'subtotal' => $totals['subtotal'], 'total' => $totals['total'], 'tax_amount' => $totals['tax'], 'paid_amount' => $paid,
                'notes' => $data['notes'] ?: null, 'created_at' => Carbon::parse($data['date'])->startOfDay(), 'updated_at' => now(),
            ]);
            DB::table('purchase_return_items')->where('tenant_id', $tenantId)->where('purchase_return_id', $old->id)->delete();
            $this->insertLines($tenantId, (int) $old->id, $lines);
            $this->moveStock($changes, (int) $old->id, $data['reference_number']);
            $this->applyCostPlan($tenantId, $costPlan);
            app(PartyBalance::class)->applyPurchase($party->refresh(), -($totals['total'] - $paid));

            $payments = Payment::query()->where('tenant_id', $tenantId)->where('purchase_return_id', $old->id);
            if ($paid <= 0) {
                $payments->delete();

                return;
            }
            $payment = ['tenant_id' => $tenantId, 'branch_id' => $branchId, 'party_id' => $party->id, 'purchase_return_id' => (int) $old->id,
                'type' => 'receipt', 'amount' => $paid, 'payment_method' => $data['payment_method'], 'payment_date' => $data['date'],
                'notes' => 'دفعة مردود '.$data['reference_number']];
            if ($saved = $payments->first()) {
                $saved->update($payment);
            } else {
                Payment::query()->create($payment + ['created_by' => $userId, 'voucher_number' => DocumentNumber::voucher($tenantId, 'receipt')]);
            }
        });
    }

    /**
     * Deletes a saved return and undoes what it did; the bin of deleted invoices keeps it to restore or copy.
     *
     * @param  object  $old  its purchase_returns row
     */
    public function delete(object $old, ?int $userId): void
    {
        $tenantId = (int) $old->tenant_id;
        DB::transaction(function () use ($old, $tenantId, $userId): void {
            $old = DB::table('purchase_returns')->where('tenant_id', $tenantId)->where('id', $old->id)->lockForUpdate()->first()
                ?? throw new DomainException('المردود غير موجود.');
            $lines = $this->savedLines($tenantId, (int) $old->id);
            $changes = $this->stockChanges($tenantId, $old, $lines, (int) $old->branch_id, []);
            $costPlan = $this->costPlan($tenantId, [], $lines);
            $this->reverseBalance($old);
            $this->moveStock($changes, (int) $old->id, (string) $old->reference_number);
            $this->applyCostPlan($tenantId, $costPlan);
            Payment::query()->where('tenant_id', $tenantId)->where('purchase_return_id', $old->id)->delete();
            Payment::withTrashed()->where('tenant_id', $tenantId)->where('purchase_return_id', $old->id)->update(['purchase_return_id' => null]);
            // A purchase return leaves its table, so the bin keeps its lines to restore or copy it later.
            app(DeletedInvoiceBin::class)->keepPurchaseReturn($old, $lines, $userId);
            DB::table('purchase_return_items')->where('tenant_id', $tenantId)->where('purchase_return_id', $old->id)->delete();
            DB::table('purchase_returns')->where('id', $old->id)->delete();
        });
    }

    /**
     * What of each product bought from the party has not been returned to it yet, bonus units included.
     * Null when the store accepts returns without history: nothing is limited then.
     *
     * @param  list<int>|null  $productIds  every product bought from the party when null
     * @param  ?int  $except  a return being edited, not counted
     * @return Collection<int, float>|null product id => quantity
     */
    public function returnable(int $tenantId, int $partyId, ?array $productIds = null, ?int $except = null): ?Collection
    {
        if (TenantSetting::getBool($tenantId, 'returns_without_history')) {
            return null;
        }
        $purchased = DB::table('purchase_items')->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->where('purchases.tenant_id', $tenantId)->where('purchases.supplier_id', $partyId)->whereNull('purchases.deleted_at')
            ->when($productIds !== null, fn ($query) => $query->whereIn('purchase_items.product_id', $productIds))
            ->groupBy('purchase_items.product_id')
            ->selectRaw('purchase_items.product_id, SUM(purchase_items.quantity + purchase_items.bonus_quantity) as units')->pluck('units', 'product_id');
        $returned = DB::table('purchase_return_items')->join('purchase_returns', 'purchase_returns.id', '=', 'purchase_return_items.purchase_return_id')
            ->where('purchase_returns.tenant_id', $tenantId)->where('purchase_returns.supplier_id', $partyId)
            ->when($productIds !== null, fn ($query) => $query->whereIn('purchase_return_items.product_id', $productIds))
            ->when($except, fn ($query) => $query->where('purchase_returns.id', '!=', $except))
            ->groupBy('purchase_return_items.product_id')
            ->selectRaw('purchase_return_items.product_id, SUM(purchase_return_items.quantity + purchase_return_items.bonus_quantity) as units')->pluck('units', 'product_id');

        return $purchased->map(fn ($units, $productId): float => max(0, round((float) $units - (float) ($returned[$productId] ?? 0), 3)));
    }

    /**
     * The unit cost each product was last bought at from the party.
     *
     * @param  list<int>|null  $productIds
     * @return Collection<int, float> product id => cost
     */
    public function latestCosts(int $tenantId, int $partyId, ?array $productIds = null): Collection
    {
        return DB::table('purchase_items as pi')->join('purchases as p', 'p.id', '=', 'pi.purchase_id')
            ->where('p.tenant_id', $tenantId)->where('p.supplier_id', $partyId)->whereNull('p.deleted_at')
            ->when($productIds !== null, fn ($query) => $query->whereIn('pi.product_id', $productIds))
            // The latest comes last, so it is the one kept for its product.
            ->orderBy('p.created_at')->orderBy('pi.id')
            ->get(['pi.product_id', 'pi.subtotal', 'pi.quantity'])
            ->filter(fn (object $line): bool => abs((float) $line->quantity) > 0.000001)
            ->mapWithKeys(fn (object $line): array => [(int) $line->product_id => round((float) $line->subtotal / (float) $line->quantity, 2)]);
    }

    /**
     * @param  list<array{product_id: int, quantity: float, bonus?: float, price: float}>  $lines
     * @return list<array{product_id: int, quantity: float, bonus: float, price: float}>
     */
    private function lines(array $lines): array
    {
        return array_map(fn (array $line): array => [
            'product_id' => (int) $line['product_id'],
            'quantity' => round((float) $line['quantity'], 2),
            'bonus' => round(max(0, (float) ($line['bonus'] ?? 0)), 2),
            'price' => round((float) $line['price'], 2),
        ], $lines);
    }

    /**
     * @param  list<array{product_id: int, quantity: float, bonus: float, price: float}>  $lines
     * @param  array<string, mixed>  $data
     * @return array{subtotal: float, discount: float, total: float, tax: float}
     */
    private function totals(int $tenantId, array $lines, array $data): array
    {
        $taxPercent = TenantSetting::getBool($tenantId, 'show_tax', true) ? (float) $data['tax_percent'] : 0;
        $totals = SalesReturnWriter::amounts($lines, $data['discount_type'], (float) $data['discount_rate'], $taxPercent);
        if (round(max(0, (float) $data['paid']), 2) > $totals['total'] || ($data['discount_type'] === 'percentage' && (float) $data['discount_rate'] > 100)
            || ($data['discount_type'] === 'fixed' && (float) $data['discount_rate'] > $totals['subtotal'])) {
            throw new DomainException('الدفعة أو الخصم أكبر من قيمة الفاتورة.');
        }

        return $totals;
    }

    /** @return Collection<int, object> */
    private function savedLines(int $tenantId, int $returnId): Collection
    {
        return DB::table('purchase_return_items')->where('tenant_id', $tenantId)->where('purchase_return_id', $returnId)->get();
    }

    /** @param  list<array{product_id: int, quantity: float, bonus: float, price: float}>  $lines */
    private function insertLines(int $tenantId, int $returnId, array $lines): void
    {
        foreach ($lines as $line) {
            DB::table('purchase_return_items')->insert([
                'tenant_id' => $tenantId, 'purchase_return_id' => $returnId, 'product_id' => $line['product_id'],
                'quantity' => $line['quantity'], 'bonus_quantity' => $line['bonus'], 'unit_cost' => $line['price'],
                'subtotal' => round($line['quantity'] * $line['price'], 2), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /**
     * The old lines come back into the branch they left, the new ones leave theirs.
     *
     * @param  Collection<int, object>  $oldLines
     * @param  list<array{product_id: int, quantity: float, bonus: float, price: float}>  $lines
     * @return array<string, array{stock: BranchProduct, delta: float}>
     */
    private function stockChanges(int $tenantId, object $old, Collection $oldLines, int $branchId, array $lines): array
    {
        $changes = [];
        $add = function (int $branch, int $product, float $delta) use (&$changes, $tenantId): void {
            $key = $branch.':'.$product;
            $changes[$key] ??= ['delta' => 0.0, 'stock' => BranchProduct::query()->where('tenant_id', $tenantId)->where('branch_id', $branch)
                ->where('product_id', $product)->lockForUpdate()->first() ?? throw new DomainException('المخزون غير كافٍ لتنفيذ تعديل أو حذف هذا المردود.')];
            $changes[$key]['delta'] += $delta;
        };
        foreach ($oldLines as $line) {
            $add((int) $old->branch_id, (int) $line->product_id, abs((float) $line->quantity) + abs((float) ($line->bonus_quantity ?? 0)));
        }
        foreach ($lines as $line) {
            $add($branchId, $line['product_id'], -($line['quantity'] + $line['bonus']));
        }
        foreach ($changes as $change) {
            if ((float) $change['stock']->stock_quantity + $change['delta'] < -0.00001) {
                throw new DomainException('المخزون غير كافٍ لتنفيذ تعديل أو حذف هذا المردود.');
            }
        }

        return $changes;
    }

    /** @param  array<string, array{stock: BranchProduct, delta: float}>  $changes */
    private function moveStock(array $changes, int $returnId, string $number): void
    {
        foreach ($changes as $change) {
            if (abs($change['delta']) > 0.00001) {
                StockMovementContext::reference('purchase_return', $returnId,
                    fn () => $change['stock']->increment('stock_quantity', $change['delta']), $number);
            }
        }
    }

    private function reverseBalance(object $old): void
    {
        $party = Party::query()->where('tenant_id', $old->tenant_id)->lockForUpdate()->findOrFail($old->supplier_id);
        app(PartyBalance::class)->applyPurchase($party, abs((float) $old->total) - abs((float) $old->paid_amount));
    }

    /**
     * For the moving average cost, goods returned to the supplier leave at their return price, and the lines of
     * an edited or deleted return come back in at theirs; bonus units leave with the paid ones, so the line
     * value is spread over all of them. Read before stock moves.
     *
     * @param  list<array{product_id: int, quantity: float, bonus: float, price: float}>  $lines
     * @param  iterable<object>  $oldLines
     * @return array{stock: array<int, float>, moves: array<int, list<array{0: float, 1: float}>>}|null
     */
    private function costPlan(int $tenantId, array $lines, iterable $oldLines = []): ?array
    {
        $averageCost = app(MovingAverageCost::class);
        if (! $averageCost->enabled($tenantId)) {
            return null;
        }
        $plan = [];
        foreach ($oldLines as $line) {
            $units = abs((float) $line->quantity) + abs((float) ($line->bonus_quantity ?? 0));
            $plan[(int) $line->product_id][] = [$units, $units > 0 ? abs((float) $line->quantity) * (float) $line->unit_cost / $units : (float) $line->unit_cost];
        }
        foreach ($lines as $line) {
            $units = $line['quantity'] + $line['bonus'];
            $plan[$line['product_id']][] = [-$units, $units > 0 ? $line['quantity'] * $line['price'] / $units : $line['price']];
        }

        return ['stock' => $averageCost->stockOnHand($tenantId, array_keys($plan)), 'moves' => $plan];
    }

    /** @param  array{stock: array<int, float>, moves: array<int, list<array{0: float, 1: float}>>}|null  $plan */
    private function applyCostPlan(int $tenantId, ?array $plan): void
    {
        foreach ($plan['moves'] ?? [] as $productId => $moves) {
            $product = Product::query()->where('tenant_id', $tenantId)->lockForUpdate()->find($productId);
            if ($product) {
                app(MovingAverageCost::class)->apply($product, $plan['stock'][$productId] ?? 0.0, $moves);
            }
        }
    }
}
