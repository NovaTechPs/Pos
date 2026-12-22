<?php

namespace App\Services;

use App\Models\BranchProduct;
use App\Models\Product;
use App\Models\StockCount;
use App\Models\StockMovement;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Saves and approves stocktakes, for the web page and the apps alike. */
class StockCountWriter
{
    public function __construct(private DeviceRecords $deviceRecords) {}

    public function start(int $tenantId, int $branchId, int $userId): StockCount
    {
        return StockCount::query()->create([
            'tenant_id' => $tenantId, 'branch_id' => $branchId, 'status' => 'draft', 'created_by' => $userId,
            'count_number' => 'CNT-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4)),
        ]);
    }

    /**
     * Replaces the counted lines and notes of an open count.
     *
     * @param  array<int, array{product_id: int|string, counted_quantity: float|int|string}>  $items
     */
    public function replaceLines(StockCount $count, array $items, ?string $notes): StockCount
    {
        return DB::transaction(function () use ($count, $items, $notes): StockCount {
            $count = $this->lockedDraft($count);
            $productIds = array_map(fn (array $item): int => (int) $item['product_id'], $items);
            $known = Product::query()->where('tenant_id', $count->tenant_id)->whereIn('id', $productIds)->count();
            if ($known !== count($productIds)) {
                throw ValidationException::withMessages(['items' => 'أحد أصناف الجرد غير موجود. حدّث الأصناف وأعد المحاولة.']);
            }
            $count->items()->delete();
            foreach ($items as $item) {
                $count->items()->create(['tenant_id' => $count->tenant_id, 'product_id' => (int) $item['product_id'],
                    'counted_quantity' => round((float) $item['counted_quantity'], 3)]);
            }
            $count->update(['notes' => trim((string) $notes) ?: null]);
            $count->touch();

            return $count;
        });
    }

    /**
     * Sets each counted product's branch stock to the counted quantity and keeps the system quantity it
     * replaced. Products that were not counted keep their stock.
     *
     * A count made without internet arrives later: it is compared with the stock at the time it was made,
     * so what was sold or received since then stays counted.
     *
     * @param  CarbonInterface|null  $countedAt  when it was counted, for a count that arrives later
     * @param  array<int, float>  $pendingQuantities  what the app had sold (negative) or received before the
     *                                                count and had not sent yet, by product
     */
    public function approve(StockCount $count, int $userId, ?string $notes, ?CarbonInterface $countedAt = null, array $pendingQuantities = []): StockCount
    {
        return DB::transaction(function () use ($count, $userId, $notes, $countedAt, $pendingQuantities): StockCount {
            $count = $this->lockedDraft($count);
            $items = $count->items()->with('product:id,cost_price')->get();
            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['items' => 'أضف الأصناف المعدودة قبل اعتماد الجرد.']);
            }
            $stocks = BranchProduct::query()->where('tenant_id', $count->tenant_id)->where('branch_id', $count->branch_id)
                ->whereIn('product_id', $items->pluck('product_id'))->lockForUpdate()->get()->keyBy('product_id');
            $movedSince = $countedAt ? $this->movedSince($count, $countedAt) : collect();

            foreach ($items as $item) {
                $stock = $stocks->get($item->product_id) ?? BranchProduct::query()->create([
                    'tenant_id' => $count->tenant_id, 'branch_id' => $count->branch_id, 'product_id' => $item->product_id, 'stock_quantity' => 0,
                ]);
                $systemQuantity = (float) $stock->stock_quantity;
                if ($countedAt) {
                    $systemQuantity = round($systemQuantity - (float) ($movedSince[$item->product_id] ?? 0)
                        + ($pendingQuantities[(int) $item->product_id] ?? 0), 3);
                }
                $difference = round((float) $item->counted_quantity - $systemQuantity, 3);
                $item->update(['system_quantity' => $systemQuantity, 'unit_cost' => (float) ($item->product?->cost_price ?? 0)]);
                if (abs($difference) >= 0.0005) {
                    StockMovementContext::reference('stock_count', $count->id, fn () => $stock->increment('stock_quantity', $difference), $count->count_number);
                }
            }

            $count->update(['status' => 'approved', 'approved_by' => $userId, 'approved_at' => now(), 'notes' => trim((string) $notes) ?: null]);
            $this->deviceRecords->queueStockCount($count);

            return $count;
        });
    }

    /**
     * What the stock ledger recorded for the counted products after the count was made. The ledger is
     * written with the database's own clock, so the time is taken as an age and measured on that clock.
     *
     * @return Collection<int|string, mixed>
     */
    private function movedSince(StockCount $count, CarbonInterface $countedAt): Collection
    {
        $databaseNow = Date::parse(substr((string) DB::scalar('select CURRENT_TIMESTAMP'), 0, 19));
        $since = $databaseNow->subSeconds((int) abs($countedAt->diffInSeconds(now())));

        return StockMovement::query()->where('tenant_id', $count->tenant_id)->where('branch_id', $count->branch_id)
            ->whereIn('product_id', $count->items()->select('product_id'))
            ->where('created_at', '>', $since->format('Y-m-d H:i:s'))
            ->groupBy('product_id')->selectRaw('product_id, SUM(quantity) AS moved')->pluck('moved', 'product_id');
    }

    private function lockedDraft(StockCount $count): StockCount
    {
        $locked = StockCount::query()->lockForUpdate()->findOrFail($count->id);
        if ($locked->isApproved()) {
            throw ValidationException::withMessages(['count' => 'هذا الجرد معتمد ولا يمكن تعديله.']);
        }

        return $locked;
    }
}
