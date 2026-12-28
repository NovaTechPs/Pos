<?php

namespace App\Services;

use App\Models\BranchProduct;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Saves a purchase invoice for the cashier app exactly as the web «فواتير المشتريات» page does
 * (saveInvoice): stock follows the invoice's stock movements, the moving average cost is applied
 * when the store uses it, a new invoice's payment becomes a payment voucher, and the supplier's
 * balance changes by what stays unpaid.
 */
class PurchaseWriter
{
    /**
     * @param  array{branch_id: int, supplier_id: int, purchase_id?: int|null, restore_purchase_id?: int|null, reference_number?: string|null,
     *     invoice_date?: string|null, discount?: float|null, discount_type?: string|null, paid_amount?: float|null,
     *     payment_method?: string|null, notes?: string|null, sync_uuid?: string|null,
     *     items: list<array{product_id: int, quantity: float, price: float, bonus?: float|null, discount?: float|null,
     *     total?: float|null, expiry_date?: string|null}>}  $data
     */
    public function save(User $user, array $data, ?\DateTimeInterface $createdAt = null): int
    {
        $tenantId = (int) $user->tenant_id;
        $branchId = (int) $data['branch_id'];
        $editingId = ! empty($data['purchase_id']) ? (int) $data['purchase_id'] : null;
        $cart = array_values(array_filter($data['items'], fn (array $item): bool => (float) $item['quantity'] > 0));
        if ($cart === []) {
            throw ValidationException::withMessages(['items' => 'أضف مادة واحدة على الأقل إلى الفاتورة.']);
        }
        $invoiceDate = Date::parse($data['invoice_date'] ?? ($createdAt ?? now()))->toDateString();
        $notes = trim((string) ($data['notes'] ?? ''));
        $paymentMethod = $data['payment_method'] ?? 'cash';

        $supplier = Party::query()->where('tenant_id', $tenantId)
            ->whereIn('type', ['customer', 'supplier', 'both'])->where('is_active', true)->find((int) $data['supplier_id']);
        if (! $supplier) {
            throw ValidationException::withMessages(['supplier_id' => 'المورد المحدد غير صالح.']);
        }

        $totals = $this->totals($cart, (float) ($data['discount'] ?? 0), (string) ($data['discount_type'] ?? 'fixed'),
            (float) ($data['paid_amount'] ?? 0));

        return DB::transaction(function () use ($user, $data, $tenantId, $branchId, $editingId, $cart, $invoiceDate, $notes,
            $paymentMethod, $supplier, $totals, $createdAt): int {
            if (! $editingId && ! empty($data['restore_purchase_id'])) {
                // The deleted original leaves the bin first, which frees its number for the restored invoice.
                $bin = app(DeletedInvoiceBin::class);
                if (! $bin->trashedPurchase($user, $tenantId, (int) $data['restore_purchase_id'])) {
                    throw ValidationException::withMessages(['restore_purchase_id' => 'فاتورة المشتريات المحذوفة استُرجعت من قبل أو لم تعد في سلة المحذوفات.']);
                }
                $bin->forgetRestored('purchase', $tenantId, (int) $data['restore_purchase_id']);
            }
            $number = $this->invoiceNumber($tenantId, (string) ($data['reference_number'] ?? ''), $editingId);
            $previousQuantities = [];
            $previousBranchId = null;
            $previousLines = collect();
            $oldSupplierId = null;
            $oldOutstanding = 0.0;
            $newPaidAmount = $totals['paid'];

            if ($editingId) {
                $purchase = DB::table('purchases')->where('tenant_id', $tenantId)->whereNull('deleted_at')
                    ->where('id', $editingId)->lockForUpdate()->first();
                if (! $purchase) {
                    throw ValidationException::withMessages(['purchase_id' => 'فاتورة المشتريات المطلوب تعديلها غير موجودة.']);
                }
                abort_unless(app(DataScope::class)->canChange($user, 'purchases',
                    $purchase->branch_id ? (int) $purchase->branch_id : null,
                    $purchase->created_by ? (int) $purchase->created_by : null), 403, DataScope::refusal('purchases'));
                if (DB::table('purchase_returns')->where('tenant_id', $tenantId)->where('purchase_id', $purchase->id)->exists()) {
                    throw ValidationException::withMessages(['purchase_id' => 'لا يمكن تعديل فاتورة عليها مرتجعات مسجلة؛ سجّل مرتجعاً إضافياً عند الحاجة.']);
                }

                $oldSupplierId = $purchase->supplier_id;
                $linkedPayments = (float) Payment::query()->where('tenant_id', $tenantId)
                    ->where('purchase_id', $purchase->id)->where('type', 'payment')->sum('amount');
                $oldPaidAmount = $linkedPayments > 0 ? min((float) $purchase->total, $linkedPayments) : (float) $purchase->paid_amount;
                $oldOutstanding = round((float) $purchase->total - $oldPaidAmount, 2);
                $newPaidAmount = $linkedPayments > 0
                    ? min($totals['total'], $linkedPayments)
                    : min($totals['total'], (float) $purchase->paid_amount);

                $previousQuantities = DB::table('purchase_items')->where('purchase_id', $purchase->id)
                    ->selectRaw('product_id, SUM(quantity + bonus_quantity) as quantity')->groupBy('product_id')
                    ->pluck('quantity', 'product_id')->map(fn ($quantity): float => (float) $quantity)->all();
                $previousBranchId = (int) $purchase->branch_id;
                $previousLines = DB::table('purchase_items')->where('purchase_id', $purchase->id)
                    ->get(['product_id', 'quantity', 'bonus_quantity', 'unit_cost', 'subtotal']);
                DB::table('purchase_items')->where('purchase_id', $purchase->id)->delete();
                DB::table('purchases')->where('id', $purchase->id)->where('tenant_id', $tenantId)->update([
                    'branch_id' => $branchId, 'supplier_id' => $supplier->id, 'reference_number' => $number,
                    'invoice_date' => $invoiceDate, 'total' => $totals['total'], 'tax_amount' => 0, 'tax_percent' => 0,
                    'paid_amount' => $newPaidAmount,
                    'payment_status' => $newPaidAmount >= $totals['total'] ? 'paid' : ($newPaidAmount > 0 ? 'partial' : 'unpaid'),
                    'notes' => $notes !== '' ? $notes : null, 'updated_at' => now(),
                ]);
                $purchaseId = (int) $purchase->id;
            } else {
                $purchaseId = (int) DB::table('purchases')->insertGetId([
                    'tenant_id' => $tenantId, 'branch_id' => $branchId, 'supplier_id' => $supplier->id,
                    'created_by' => $user->id, 'created_device' => DeviceLabel::fromRequest(),
                    'reference_number' => $number, 'invoice_date' => $invoiceDate,
                    'total' => $totals['total'], 'tax_amount' => 0, 'tax_percent' => 0,
                    'paid_amount' => $totals['paid'], 'payment_status' => $totals['payment_status'],
                    'notes' => $notes !== '' ? $notes : null, 'sync_uuid' => $data['sync_uuid'] ?? (string) Str::uuid(),
                    'created_at' => $createdAt ?? now(), 'updated_at' => now(),
                ]);
            }

            // The moving average needs the stock before this invoice moved it: the edited
            // invoice's old lines leave at their cost and the new lines come in at theirs.
            $averageCost = app(MovingAverageCost::class);
            $costLines = [];
            if ($averageCost->enabled($tenantId)) {
                foreach ($previousLines as $line) {
                    $lineQuantity = (float) $line->quantity + (float) ($line->bonus_quantity ?? 0);
                    $costLines[(int) $line->product_id][] = [-$lineQuantity, $lineQuantity > 0 ? (float) $line->subtotal / $lineQuantity : (float) $line->unit_cost];
                }
                foreach ($cart as $item) {
                    $received = (float) $item['quantity'] + max(0, (float) ($item['bonus'] ?? 0));
                    $costLines[(int) $item['product_id']][] = [$received, $this->lineTotal($item) / $received];
                }
            }
            $stockBeforeInvoice = $averageCost->stockOnHand($tenantId, array_keys($costLines));

            $this->synchronizeStock($user, $tenantId, $purchaseId, $branchId, $cart, $previousQuantities, $previousBranchId);

            foreach ($cart as $item) {
                $product = Product::query()->where('tenant_id', $tenantId)->whereKey((int) $item['product_id'])->lockForUpdate()->first();
                if (! $product) {
                    throw ValidationException::withMessages(['items' => 'أحد المنتجات غير موجود في المتجر.']);
                }
                DB::table('purchase_items')->insert([
                    'purchase_id' => $purchaseId, 'product_id' => $product->id,
                    'quantity' => (float) $item['quantity'],
                    'bonus_quantity' => round(max(0, (float) ($item['bonus'] ?? 0)), 2),
                    'unit_cost' => max(0, (float) $item['price']), 'subtotal' => $this->lineTotal($item),
                    'expiry_date' => $item['expiry_date'] ?? null, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            foreach ($costLines as $productId => $moves) {
                $costProduct = Product::query()->where('tenant_id', $tenantId)->lockForUpdate()->find($productId);
                if ($costProduct) {
                    $averageCost->apply($costProduct, $stockBeforeInvoice[$productId] ?? 0.0, $moves);
                }
            }

            if (! $editingId && $totals['payment'] > 0) {
                Payment::query()->create([
                    'tenant_id' => $tenantId, 'branch_id' => $branchId, 'shift_id' => null,
                    'created_by' => $user->id, 'party_id' => $supplier->id, 'type' => 'payment',
                    'voucher_number' => DocumentNumber::voucher((int) $tenantId, 'payment'),
                    'amount' => $totals['payment'], 'payment_method' => $paymentMethod, 'purchase_id' => $purchaseId,
                    'notes' => 'دفعة على فاتورة المشتريات رقم: '.$number,
                    // Dated like the invoice: today keeps the current time, another day its start.
                    'payment_date' => Date::parse($invoiceDate)->isToday() ? ($createdAt ?? now()) : Date::parse($invoiceDate)->startOfDay(),
                ]);
            }

            // Only the debt this invoice itself leaves changes the supplier's balance: total - paid.
            $newOutstanding = $editingId ? round($totals['total'] - $newPaidAmount, 2) : $totals['outstanding'];
            $balances = app(PartyBalance::class);
            if ($oldSupplierId && $oldOutstanding != 0.0) {
                $oldParty = Party::query()->where('tenant_id', $tenantId)->whereKey($oldSupplierId)->lockForUpdate()->first();
                if ($oldParty) {
                    $balances->applyPurchase($oldParty, -$oldOutstanding);
                }
            }
            if ($newOutstanding != 0.0) {
                $lockedSupplier = Party::query()->where('tenant_id', $tenantId)->whereKey($supplier->id)->lockForUpdate()->first();
                if ($lockedSupplier) {
                    $balances->applyPurchase($lockedSupplier, $newOutstanding);
                }
            }

            return $purchaseId;
        });
    }

    /**
     * Deletes a saved purchase invoice as the web page does (deleteInvoice): its stock goes back
     * out, the moving average cost takes its lines back, its payment vouchers are removed and the
     * supplier's balance drops by what the invoice left unpaid. Returns the invoice's number.
     */
    public function delete(User $user, int $purchaseId): string
    {
        $tenantId = (int) $user->tenant_id;

        return DB::transaction(function () use ($user, $tenantId, $purchaseId): string {
            $purchase = DB::table('purchases')->where('tenant_id', $tenantId)->where('id', $purchaseId)
                ->whereNull('deleted_at')->lockForUpdate()->first();
            if (! $purchase) {
                throw ValidationException::withMessages(['purchase_id' => 'الفاتورة غير موجودة أو حُذفت من قبل.']);
            }
            abort_unless(app(DataScope::class)->canChange($user, 'purchases',
                $purchase->branch_id ? (int) $purchase->branch_id : null,
                $purchase->created_by ? (int) $purchase->created_by : null), 403, DataScope::refusal('purchases'));
            if (DB::table('purchase_returns')->where('tenant_id', $tenantId)->where('purchase_id', $purchase->id)->exists()) {
                throw ValidationException::withMessages(['purchase_id' => 'لا يمكن حذف فاتورة مشتريات مرتبطة بمرتجعات.']);
            }

            $lines = DB::table('purchase_items')->where('purchase_id', $purchase->id)
                ->get(['product_id', 'quantity', 'bonus_quantity', 'unit_cost', 'subtotal']);
            $previousQuantities = [];
            $costLines = [];
            foreach ($lines as $line) {
                $units = (float) $line->quantity + (float) ($line->bonus_quantity ?? 0);
                $previousQuantities[(int) $line->product_id] = ($previousQuantities[(int) $line->product_id] ?? 0) + $units;
                $costLines[(int) $line->product_id][] = [-$units, $units > 0 ? (float) $line->subtotal / $units : (float) $line->unit_cost];
            }

            $averageCost = app(MovingAverageCost::class);
            $stockBefore = $averageCost->enabled($tenantId) ? $averageCost->stockOnHand($tenantId, array_keys($costLines)) : [];

            // With no lines wanted, the stock sync takes back everything this purchase brought in.
            $this->synchronizeStock($user, $tenantId, (int) $purchase->id, (int) $purchase->branch_id, [],
                $previousQuantities, (int) $purchase->branch_id);

            if ($averageCost->enabled($tenantId)) {
                foreach ($costLines as $productId => $moves) {
                    $product = Product::query()->where('tenant_id', $tenantId)->lockForUpdate()->find($productId);
                    if ($product) {
                        $averageCost->apply($product, $stockBefore[$productId] ?? 0.0, $moves);
                    }
                }
            }

            $payments = Payment::query()->where('tenant_id', $tenantId)->where('purchase_id', $purchase->id)->lockForUpdate()->get();
            $linkedPaid = (float) $payments->where('type', 'payment')->sum(fn (Payment $payment): float => (float) $payment->amount)
                - (float) $payments->where('type', 'receipt')->sum(fn (Payment $payment): float => (float) $payment->amount);
            $paid = $payments->isNotEmpty() ? $linkedPaid : (float) $purchase->paid_amount;
            $outstanding = round((float) $purchase->total - $paid, 2);

            if ($purchase->supplier_id) {
                $supplier = Party::query()->where('tenant_id', $tenantId)->lockForUpdate()->find((int) $purchase->supplier_id);
                if ($supplier && abs($outstanding) >= 0.005) {
                    app(PartyBalance::class)->applyPurchase($supplier, -$outstanding);
                }
            }

            $payments->each(fn (Payment $payment) => $payment->delete());
            Purchase::query()->where('tenant_id', $tenantId)->whereKey($purchase->id)->delete();

            return (string) $purchase->reference_number;
        });
    }

    /** @param list<array<string, mixed>> $cart
     * @return array{subtotal: float, discount: float, total: float, paid: float, payment: float, outstanding: float, payment_status: string}
     */
    private function totals(array $cart, float $discount, string $discountType, float $payment): array
    {
        $base = max(0, array_sum(array_map(fn (array $item): float => $this->lineTotal($item), $cart)));
        $invoiceDiscount = $discountType === 'percentage'
            ? min($base, $base * (max(0, $discount) / 100))
            : min($base, max(0, $discount));
        $total = round(max(0, $base - $invoiceDiscount), 2);
        $payment = round(max(0, $payment), 2);
        $paid = round(min($payment, $total), 2);
        $remaining = max(0, round($total - $paid, 2));

        return [
            'subtotal' => round($base, 2), 'discount' => round($invoiceDiscount, 2), 'total' => $total,
            'paid' => $paid, 'payment' => $payment, 'outstanding' => round($total - $payment, 2),
            'payment_status' => $remaining <= 0.009 ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid'),
        ];
    }

    /**
     * A line's total: its price times its quantity less its discount, or the total typed for it.
     *
     * @param  array<string, mixed>  $item
     */
    private function lineTotal(array $item): float
    {
        if (isset($item['total'])) {
            return round(max(0, (float) $item['total']), 2);
        }

        return round(max(0, max(0, (float) $item['price']) * (float) $item['quantity'] - max(0, (float) ($item['discount'] ?? 0))), 2);
    }

    /** A number typed by the user is never replaced silently; a generated one is renewed when taken. */
    private function invoiceNumber(int $tenantId, string $typed, ?int $editingId): string
    {
        $number = mb_substr(trim($typed), 0, 255);
        if ($number === '') {
            $number = PurchaseInvoiceNumber::next($tenantId);
        }
        $taken = fn (string $value): bool => DB::table('purchases')->where('tenant_id', $tenantId)->whereNull('deleted_at')
            ->where('reference_number', $value)->when($editingId, fn ($query) => $query->where('id', '!=', $editingId))->exists();
        if ($taken($number)) {
            if (! PurchaseInvoiceNumber::isGenerated($number)) {
                throw ValidationException::withMessages(['reference_number' => 'رقم فاتورة المشتريات «'.$number.'» مستخدم في فاتورة أخرى. غيّر الرقم ثم احفظ.']);
            }
            do {
                $number = PurchaseInvoiceNumber::next($tenantId);
            } while ($taken($number));
        }

        return $number;
    }

    /**
     * Moves branch stock by the difference between what this purchase already added (its stock
     * movements, or its saved lines when it has none) and what it should add now.
     *
     * @param  list<array<string, mixed>>  $cart
     * @param  array<int, float>  $previousQuantities
     */
    private function synchronizeStock(User $user, int $tenantId, int $purchaseId, int $branchId, array $cart,
        array $previousQuantities, ?int $previousBranchId): void
    {
        $desired = [];
        foreach ($cart as $item) {
            $quantity = (float) $item['quantity'] + max(0, (float) ($item['bonus'] ?? 0));
            $desired[$branchId.':'.(int) $item['product_id']] = ($desired[$branchId.':'.(int) $item['product_id']] ?? 0) + $quantity;
        }
        $movements = DB::table('stock_movements')->where('tenant_id', $tenantId)->where('source_type', 'purchase')
            ->where('source_id', $purchaseId)->get(['branch_id', 'product_id', 'quantity']);
        $recorded = [];
        foreach ($movements as $movement) {
            $key = $movement->branch_id.':'.$movement->product_id;
            $recorded[$key] = ($recorded[$key] ?? 0) + (float) $movement->quantity;
        }
        if ($movements->isEmpty() && $previousQuantities !== []) {
            foreach ($previousQuantities as $productId => $quantity) {
                $recorded[($previousBranchId ?? $branchId).':'.$productId] = (float) $quantity;
            }
        }

        foreach (array_unique(array_merge(array_keys($recorded), array_keys($desired))) as $location) {
            [$movementBranchId, $productId] = array_map('intval', explode(':', $location, 2));
            $desiredQuantity = (float) ($desired[$location] ?? 0);
            $delta = $desiredQuantity - (float) ($recorded[$location] ?? 0);
            if (abs($delta) < 0.000001) {
                continue;
            }
            $stock = DB::table('branch_products')->where('tenant_id', $tenantId)->where('branch_id', $movementBranchId)
                ->where('product_id', $productId)->lockForUpdate()->first();
            if (! $stock && $desiredQuantity > 0) {
                if (! Product::query()->where('tenant_id', $tenantId)->whereKey($productId)->exists()) {
                    throw ValidationException::withMessages(['items' => 'أحد المنتجات غير موجود في المتجر.']);
                }
                BranchProduct::query()->firstOrCreate(
                    ['tenant_id' => $tenantId, 'branch_id' => $movementBranchId, 'product_id' => $productId],
                    ['stock_quantity' => 0, 'created_by' => $user->id],
                );
                $stock = DB::table('branch_products')->where('tenant_id', $tenantId)->where('branch_id', $movementBranchId)
                    ->where('product_id', $productId)->lockForUpdate()->first();
            }
            if (! $stock) {
                throw ValidationException::withMessages(['items' => 'تعذر العثور على مخزون صنف مرتبط بفاتورة المشتريات.']);
            }
            $newStock = (float) $stock->stock_quantity + $delta;
            if ($newStock < -0.000001) {
                throw ValidationException::withMessages(['items' => 'لا يمكن تقليل كمية الصنف في فاتورة المشتريات؛ الكمية المراد سحبها غير متوفرة حالياً في المخزون.']);
            }
            DB::table('branch_products')->where('id', $stock->id)->update([
                'stock_quantity' => max(0, $newStock), 'updated_at' => now(),
            ] + StockMovementContext::referenceAttributes('purchase', $purchaseId));
        }
    }
}
