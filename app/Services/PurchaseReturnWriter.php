<?php

namespace App\Services;

use App\Models\BranchProduct;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Product;
use App\Models\TenantSetting;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Saves a new purchase return to a supplier («مردود مشتريات» of the returns page): the return, its lines, the
 * goods out of stock, the moving average cost, the supplier's balance and the money received back. Used by the
 * returns page, and by the central server for a return saved on a desktop device without internet.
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
            $lines = array_map(fn (array $line): array => [
                'product_id' => (int) $line['product_id'],
                'quantity' => round((float) $line['quantity'], 2),
                'bonus' => round(max(0, (float) ($line['bonus'] ?? 0)), 2),
                'price' => round((float) $line['price'], 2),
            ], $data['lines']);
            $taxPercent = TenantSetting::getBool($tenantId, 'show_tax', true) ? (float) $data['tax_percent'] : 0;
            $totals = SalesReturnWriter::amounts($lines, $data['discount_type'], (float) $data['discount_rate'], $taxPercent);
            $paid = round(max(0, (float) $data['paid']), 2);
            if ($paid > $totals['total'] || ($data['discount_type'] === 'percentage' && (float) $data['discount_rate'] > 100)
                || ($data['discount_type'] === 'fixed' && (float) $data['discount_rate'] > $totals['subtotal'])) {
                throw new DomainException('الدفعة أو الخصم أكبر من قيمة الفاتورة.');
            }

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
            foreach ($lines as $line) {
                DB::table('purchase_return_items')->insert([
                    'tenant_id' => $tenantId, 'purchase_return_id' => $id, 'product_id' => $line['product_id'],
                    'quantity' => $line['quantity'], 'bonus_quantity' => $line['bonus'], 'unit_cost' => $line['price'],
                    'subtotal' => round($line['quantity'] * $line['price'], 2), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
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
     * For the moving average cost, goods returned to the supplier leave at their return price; bonus units
     * leave with the paid ones, so the line value is spread over all of them.
     *
     * @param  list<array{product_id: int, quantity: float, bonus: float, price: float}>  $lines
     * @return array{stock: array<int, float>, moves: array<int, list<array{0: float, 1: float}>>}|null
     */
    private function costPlan(int $tenantId, array $lines): ?array
    {
        $averageCost = app(MovingAverageCost::class);
        if (! $averageCost->enabled($tenantId)) {
            return null;
        }
        $plan = [];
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
