<?php

namespace App\Services;

use App\Models\BranchProduct;
use App\Models\Product;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Approves and cancels stock transfers between branches, for the web page and the apps alike. */
class StockTransferWriter
{
    /** Moves the goods of a waiting transfer from its source branch to its destination. */
    public function approve(int $tenantId, int $transferId, int $userId): StockTransfer
    {
        return DB::transaction(function () use ($tenantId, $transferId, $userId): StockTransfer {
            $transfer = $this->lockedTransfer($tenantId, $transferId);
            if ($transfer->status !== 'pending') {
                $this->refuse('لا يمكن اعتماد هذا التحويل لأن حالته الحالية ليست بانتظار الاعتماد.');
            }
            if ((int) $transfer->from_branch_id === (int) $transfer->to_branch_id) {
                $this->refuse('الفرع المصدر والمستلم لا يمكن أن يكونا متطابقين.');
            }
            $items = StockTransferItem::query()->where('tenant_id', $tenantId)->where('stock_transfer_id', $transfer->id)
                ->orderBy('product_id')->get();
            if ($items->isEmpty()) {
                $this->refuse('لا توجد أصناف في هذا التحويل.');
            }

            foreach ($items as $item) {
                $source = $this->lockedStock($tenantId, (int) $transfer->from_branch_id, (int) $item->product_id);
                $destination = $this->lockedStock($tenantId, (int) $transfer->to_branch_id, (int) $item->product_id);
                $name = $this->productName($tenantId, (int) $item->product_id);
                if (! $source) {
                    $this->refuse("المنتج {$name} غير مرتبط بالفرع المصدر.");
                }
                if (! $destination) {
                    $this->refuse("المنتج {$name} غير مرتبط بالفرع المستلم.");
                }
                $quantity = (float) $item->quantity;
                $available = (float) $source->stock_quantity;
                if ($available < $quantity) {
                    $this->refuse("المخزون غير كافٍ للمنتج {$name}. المتوفر في الفرع المصدر: {$available}، المطلوب: {$quantity}.");
                }
                StockMovementContext::forDocument($transfer, fn () => $source->decrement('stock_quantity', $quantity));
                StockMovementContext::forDocument($transfer, fn () => $destination->increment('stock_quantity', $quantity));
            }

            $transfer->update(['status' => 'completed', 'approved_by' => $userId, 'approved_at' => now()]);

            return $transfer;
        });
    }

    /** Cancels a waiting transfer, or returns the goods of an approved one to its source branch. */
    public function cancel(int $tenantId, int $transferId, int $userId): StockTransfer
    {
        return DB::transaction(function () use ($tenantId, $transferId, $userId): StockTransfer {
            $transfer = $this->lockedTransfer($tenantId, $transferId);
            if ($transfer->status === 'cancelled') {
                $this->refuse('التحويل ملغى بالفعل.');
            }
            if (! in_array($transfer->status, ['pending', 'completed'], true)) {
                $this->refuse('لا يمكن إلغاء التحويل بالحالة الحالية.');
            }

            if ($transfer->status === 'completed') {
                $items = StockTransferItem::query()->where('tenant_id', $tenantId)->where('stock_transfer_id', $transfer->id)
                    ->orderBy('product_id')->get();
                foreach ($items as $item) {
                    $destination = $this->lockedStock($tenantId, (int) $transfer->to_branch_id, (int) $item->product_id);
                    $source = $this->lockedStock($tenantId, (int) $transfer->from_branch_id, (int) $item->product_id);
                    if (! $destination || ! $source) {
                        $this->refuse('المنتج غير مرتبط بأحد فرعي التحويل، ولا يمكن عكس التحويل.');
                    }
                    $quantity = (float) $item->quantity;
                    if ((float) $destination->stock_quantity < $quantity) {
                        $name = $this->productName($tenantId, (int) $item->product_id);
                        $this->refuse("لا يمكن إلغاء التحويل لأن المخزون الحالي في الفرع المستلم من المنتج {$name} أقل من الكمية المحولة.");
                    }
                    StockMovementContext::forDocument($transfer, fn () => $destination->decrement('stock_quantity', $quantity), 'transfer_reversal');
                    StockMovementContext::forDocument($transfer, fn () => $source->increment('stock_quantity', $quantity), 'transfer_reversal');
                }
            }

            $transfer->update(['status' => 'cancelled', 'cancelled_by' => $userId, 'cancelled_at' => now()]);

            return $transfer;
        });
    }

    private function lockedTransfer(int $tenantId, int $transferId): StockTransfer
    {
        return StockTransfer::query()->where('tenant_id', $tenantId)->whereKey($transferId)->lockForUpdate()->first()
            ?? $this->refuse('التحويل غير موجود.');
    }

    private function lockedStock(int $tenantId, int $branchId, int $productId): ?BranchProduct
    {
        return BranchProduct::query()->where('tenant_id', $tenantId)->where('branch_id', $branchId)
            ->where('product_id', $productId)->lockForUpdate()->first();
    }

    private function productName(int $tenantId, int $productId): string
    {
        return (string) (Product::query()->where('tenant_id', $tenantId)->whereKey($productId)->value('name') ?? $productId);
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['transfer' => $message]);
    }
}
