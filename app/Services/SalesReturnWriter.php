<?php

namespace App\Services;

use App\Models\BranchProduct;
use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Product;
use App\Models\TenantSetting;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Saves a new sales return to a customer («مردود مبيعات» of the returns page): the return, its lines, the goods
 * back in stock, the customer's balance and the money paid back. Used by the returns page, and by the central
 * server for a return saved on a desktop device without internet.
 */
class SalesReturnWriter
{
    /**
     * The amounts of a return; tax is included in the prices.
     *
     * @param  list<array{quantity: float|int|string, price: float|int|string}>  $lines
     * @return array{subtotal: float, discount: float, total: float, tax: float}
     */
    public static function amounts(array $lines, string $discountType, float $discountRate, float $taxPercent): array
    {
        $subtotal = round(collect($lines)->sum(fn (array $line): float => round(max(0, round((float) $line['quantity'], 2)) * max(0, round((float) $line['price'], 2)), 2)), 2);
        $discount = round(min($subtotal, max(0, $discountRate) * ($discountType === 'percentage' ? $subtotal / 100 : 1)), 2);
        $total = round($subtotal - $discount, 2);
        $rate = max(0, $taxPercent);

        return ['subtotal' => $subtotal, 'discount' => $discount, 'total' => $total, 'tax' => round($total * $rate / (100 + $rate), 2)];
    }

    /**
     * @param  array{invoice_number: string, date: string, party_id: int, discount_type: string, discount_rate: float,
     *     tax_percent: float, paid: float, payment_method: string, notes: ?string, sync_uuid?: ?string,
     *     lines: list<array{product_id: int, quantity: float, bonus?: float, price: float, returned_to_stock?: bool}>}  $data
     *
     * @throws DomainException when the payment or discount exceeds the return.
     */
    public function create(int $tenantId, int $branchId, ?int $createdBy, array $data): Order
    {
        return DB::transaction(function () use ($tenantId, $branchId, $createdBy, $data): Order {
            $lines = array_map(fn (array $line): array => [
                'product_id' => (int) $line['product_id'],
                'quantity' => round((float) $line['quantity'], 2),
                'bonus' => round(max(0, (float) ($line['bonus'] ?? 0)), 2),
                'price' => round((float) $line['price'], 2),
                'returned_to_stock' => (bool) ($line['returned_to_stock'] ?? true),
            ], $data['lines']);
            $taxPercent = TenantSetting::getBool($tenantId, 'show_tax', true) ? (float) $data['tax_percent'] : 0;
            $totals = self::amounts($lines, $data['discount_type'], (float) $data['discount_rate'], $taxPercent);
            $paid = round(max(0, (float) $data['paid']), 2);
            if ($paid > $totals['total'] || ($data['discount_type'] === 'percentage' && (float) $data['discount_rate'] > 100)
                || ($data['discount_type'] === 'fixed' && (float) $data['discount_rate'] > $totals['subtotal'])) {
                throw new DomainException('الدفعة أو الخصم أكبر من قيمة الفاتورة.');
            }

            $party = Party::query()->where('tenant_id', $tenantId)->where('is_active', true)->lockForUpdate()->findOrFail($data['party_id']);
            $products = Product::query()->where('tenant_id', $tenantId)->whereIn('id', array_column($lines, 'product_id'))->get()->keyBy('id');
            $cost = 0.0;
            foreach ($lines as $line) {
                $product = $products->get($line['product_id']) ?? throw new DomainException('أحد أصناف المردود غير موجود.');
                $cost += (float) $product->cost_price * ($line['quantity'] + $line['bonus']);
            }

            $order = Order::query()->create([
                'tenant_id' => $tenantId, 'branch_id' => $branchId, 'created_by' => $createdBy, 'source' => 'web',
                'sync_uuid' => $data['sync_uuid'] ?? null,
                'customer_id' => $party->id, 'customer_name' => $party->name, 'customer_phone' => $party->phone, 'customer_address' => $party->address,
                'invoice_number' => $data['invoice_number'], 'type' => 'return', 'status' => 'completed',
                'discount_type' => $data['discount_type'], 'discount_rate' => (float) $data['discount_rate'], 'discount' => $totals['discount'],
                'subtotal' => -$totals['subtotal'], 'total' => -$totals['total'], 'tax_amount' => -$totals['tax'], 'paid_amount' => -$paid,
                'total_cost' => -$cost, 'total_profit' => -$totals['total'] + $totals['tax'] + $cost, 'delivery_fee' => 0,
                'payment_status' => $paid >= $totals['total'] ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid'),
                'notes' => $data['notes'] ?: null, 'created_at' => Carbon::parse($data['date'])->startOfDay(), 'updated_at' => now(),
            ]);

            $restock = [];
            foreach ($lines as $line) {
                $product = $products->get($line['product_id']);
                DB::table('order_items')->insert([
                    'tenant_id' => $tenantId, 'order_id' => $order->id, 'product_id' => $product->id,
                    'quantity' => -$line['quantity'], 'bonus_quantity' => -$line['bonus'], 'unit_price' => $line['price'],
                    'total_price' => -round($line['quantity'] * $line['price'], 2), 'cost_price' => $product->cost_price,
                    'total_cost' => -($line['quantity'] + $line['bonus']) * (float) $product->cost_price, 'discount' => 0,
                    'returned_to_stock' => $line['returned_to_stock'], 'created_at' => now(), 'updated_at' => now(),
                ]);
                if ($line['returned_to_stock']) {
                    $restock[$product->id] = ($restock[$product->id] ?? 0) + $line['quantity'] + $line['bonus'];
                }
            }
            foreach ($restock as $productId => $quantity) {
                $stock = BranchProduct::query()->where('tenant_id', $tenantId)->where('branch_id', $branchId)
                    ->where('product_id', $productId)->lockForUpdate()->firstOrFail();
                if ($quantity > 0.00001) {
                    StockMovementContext::reference('sales_return', (int) $order->id,
                        fn () => $stock->increment('stock_quantity', $quantity), $data['invoice_number']);
                }
            }

            app(PartyBalance::class)->applySale($party->refresh(), -($totals['total'] - $paid));
            if ($paid > 0) {
                Payment::query()->create([
                    'tenant_id' => $tenantId, 'branch_id' => $branchId, 'party_id' => $party->id, 'order_id' => $order->id,
                    'type' => 'payment', 'amount' => $paid, 'payment_method' => $data['payment_method'],
                    'payment_date' => $data['date'], 'notes' => 'دفعة مردود '.$data['invoice_number'],
                    'created_by' => $createdBy, 'voucher_number' => DocumentNumber::voucher($tenantId, 'payment'),
                ]);
            }

            return $order;
        });
    }
}
