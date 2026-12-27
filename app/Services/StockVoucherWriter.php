<?php

namespace App\Services;

use App\Models\BranchProduct;
use App\Models\Product;
use App\Models\StockVoucher;
use App\Models\StockVoucherItem;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Saves stock in/out vouchers («سند إدخال / إخراج») with their effect on branch stock and on the moving
 * average cost: from the stock vouchers page, and on the central server for vouchers saved on a device.
 */
class StockVoucherWriter
{
    public static function newNumber(string $type): string
    {
        return ($type === 'in' ? 'SIN' : 'SOUT').'-'.now()->format('YmdHis').'-'.Str::upper(Str::random(5));
    }

    /**
     * Saves a new voucher, or replaces the lines of one being edited after reversing its old effect.
     *
     * @param  list<array{product_id: int|string, quantity: float|int|string, unit_cost: float|int|string}>  $lines
     */
    public function save(User $user, int $branchId, string $type, ?string $notes, array $lines, ?StockVoucher $editing = null,
        ?string $voucherNumber = null, ?DateTimeInterface $createdAt = null): StockVoucher
    {
        $tenantId = (int) $user->tenant_id;
        $voucherNumber ??= self::newNumber($type);
        $sourceType = $type === 'in' ? 'stock_in' : 'stock_out';
        $notes = trim((string) $notes) ?: null;

        return DB::transaction(function () use ($tenantId, $user, $branchId, $type, $notes, $lines, $editing, $voucherNumber, $sourceType, $createdAt): StockVoucher {
            $existingVoucher = $editing ? StockVoucher::query()->lockForUpdate()->with('items')->findOrFail($editing->id) : null;
            abort_if($existingVoucher && (int) $existingVoucher->branch_id !== $branchId, 422, 'لا يمكن نقل السند إلى فرع آخر أثناء تعديله.');
            $productIds = array_values(array_unique(array_merge(
                array_map(fn (array $line): int => (int) $line['product_id'], $lines),
                $existingVoucher?->items->pluck('product_id')->map(fn ($id): int => (int) $id)->all() ?? [],
            )));
            $stocks = BranchProduct::query()->where('tenant_id', $tenantId)->where('branch_id', $branchId)
                ->whereIn('product_id', $productIds)->lockForUpdate()->get()->keyBy('product_id');
            $costPlan = $this->costPlan($tenantId, $existingVoucher, $type === 'in' ? $lines : []);

            if ($existingVoucher) {
                $reversalDirection = $existingVoucher->type === 'in' ? -1 : 1;
                foreach ($existingVoucher->items as $oldItem) {
                    $stock = $stocks->get($oldItem->product_id);
                    abort_unless($stock !== null, 422, 'تعذر العثور على مخزون أحد أصناف السند.');
                    $delta = $reversalDirection * (float) $oldItem->quantity;
                    abort_if((float) $stock->stock_quantity + $delta < -0.0005, 422, 'لا يمكن تعديل السند لأن الرصيد الحالي لا يسمح بعكس كمية الإخراج.');
                    StockMovementContext::voucher('stock_voucher_reversal', $existingVoucher->voucher_number, fn () => $stock->increment('stock_quantity', $delta));
                }
                $existingVoucher->update(['type' => $type, 'notes' => $notes]);
                $existingVoucher->items()->delete();
            }

            $stockVoucher = $existingVoucher;
            foreach ($lines as $line) {
                $productId = (int) $line['product_id'];
                $quantity = (float) $line['quantity'];
                $stock = $stocks->get($productId);

                if (! $stock && $type === 'out') {
                    throw ValidationException::withMessages(['lines' => ['لا يمكن إخراج صنف غير موجود في مخزون الفرع.']]);
                }
                if (! $stock) {
                    $stock = BranchProduct::create([
                        'tenant_id' => $tenantId, 'branch_id' => $branchId, 'product_id' => $productId,
                        'stock_quantity' => 0, 'created_by' => $user->id,
                    ]);
                    $stocks->put($productId, $stock);
                }
                if ($type === 'out' && (float) $stock->stock_quantity + .0005 < $quantity) {
                    throw ValidationException::withMessages(['lines' => ['كمية الإخراج أكبر من المتبقي للصنف المحدد.']]);
                }

                if (! $stockVoucher) {
                    $stockVoucher = new StockVoucher([
                        'tenant_id' => $tenantId, 'branch_id' => $branchId, 'voucher_number' => $voucherNumber,
                        'type' => $type, 'notes' => $notes, 'created_by' => $user->id,
                    ]);
                    if ($createdAt) {
                        $stockVoucher->created_at = CarbonImmutable::instance($createdAt);
                    }
                    $stockVoucher->save();
                }
                StockVoucherItem::create([
                    'tenant_id' => $tenantId, 'stock_voucher_id' => $stockVoucher->id,
                    'product_id' => $productId, 'quantity' => $quantity,
                    'unit_cost' => round((float) $line['unit_cost'], 2),
                ]);
                StockMovementContext::reference($sourceType, $stockVoucher->id, function () use ($stock, $quantity, $type): void {
                    $type === 'in'
                        ? $stock->increment('stock_quantity', $quantity)
                        : $stock->decrement('stock_quantity', $quantity);
                }, $existingVoucher->voucher_number ?? $voucherNumber);
            }

            $this->applyCostPlan($tenantId, $costPlan);

            return $stockVoucher;
        });
    }

    /** Deletes a voucher and reverses its effect on stock and on the moving average cost. */
    public function delete(StockVoucher $voucher): void
    {
        DB::transaction(function () use ($voucher): void {
            $voucher = StockVoucher::query()->lockForUpdate()->with('items')->findOrFail($voucher->id);
            $tenantId = (int) $voucher->tenant_id;
            $direction = $voucher->type === 'in' ? -1 : 1;
            $stocks = BranchProduct::query()->where('tenant_id', $tenantId)->where('branch_id', $voucher->branch_id)
                ->whereIn('product_id', $voucher->items->pluck('product_id'))->lockForUpdate()->get()->keyBy('product_id');
            $costPlan = $this->costPlan($tenantId, $voucher, []);

            foreach ($voucher->items as $item) {
                $stock = $stocks->get($item->product_id);
                abort_unless($stock !== null, 422, 'تعذر العثور على مخزون أحد أصناف السند.');
                $delta = $direction * (float) $item->quantity;
                abort_if((float) $stock->stock_quantity + $delta < -0.0005, 422, 'لا يمكن حذف السند لأن الرصيد الحالي لا يسمح بعكس كمية الإخراج.');
                StockMovementContext::voucher('stock_voucher_reversal', $voucher->voucher_number, fn () => $stock->increment('stock_quantity', $delta));
            }

            $this->applyCostPlan($tenantId, $costPlan);
            $voucher->delete();
        });
    }

    /**
     * For the moving average cost: an in-voucher receives its lines at their unit cost, and the in-voucher
     * being edited or deleted gives its old lines back at theirs. Out-vouchers leave at the average.
     *
     * @param  list<array{product_id: string|int, quantity: float|int|string, unit_cost: float|int|string}>  $receivedLines
     * @return array{stock: array<int, float>, moves: array<int, list<array{0: float, 1: float}>>}|null
     */
    private function costPlan(int $tenantId, ?StockVoucher $previous, array $receivedLines): ?array
    {
        $averageCost = app(MovingAverageCost::class);
        if (! $averageCost->enabled($tenantId)) {
            return null;
        }
        $moves = [];
        if ($previous?->type === 'in') {
            foreach ($previous->items as $item) {
                $moves[(int) $item->product_id][] = [-(float) $item->quantity, (float) $item->unit_cost];
            }
        }
        foreach ($receivedLines as $line) {
            $moves[(int) $line['product_id']][] = [(float) $line['quantity'], (float) $line['unit_cost']];
        }

        return ['stock' => $averageCost->stockOnHand($tenantId, array_keys($moves)), 'moves' => $moves];
    }

    /** @param  array{stock: array<int, float>, moves: array<int, list<array{0: float, 1: float}>>}|null  $plan */
    private function applyCostPlan(int $tenantId, ?array $plan): void
    {
        foreach ($plan['moves'] ?? [] as $productId => $moves) {
            $product = Product::withoutGlobalScopes()->where('tenant_id', $tenantId)->lockForUpdate()->find($productId);
            if ($product) {
                app(MovingAverageCost::class)->apply($product, $plan['stock'][$productId] ?? 0.0, $moves);
            }
        }
    }
}
