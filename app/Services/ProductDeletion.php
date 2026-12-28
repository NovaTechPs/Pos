<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\StockMovement;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Moves a product to the trash with its branch prices, barcodes and pictures. A product with stock
 * movements stays: the stock ledger keeps its history, so its rows cannot be removed.
 */
class ProductDeletion
{
    public function delete(int $tenantId, int $productId): void
    {
        DB::transaction(function () use ($tenantId, $productId): void {
            $product = Product::query()->where('tenant_id', $tenantId)->findOrFail($productId);
            if (StockMovement::query()->where('tenant_id', $tenantId)->where('product_id', $product->id)->exists()) {
                throw new DomainException('لا يمكن حذف المنتج لأن له حركات مخزون مسجلة.');
            }
            DB::table('branch_products')->where('tenant_id', $tenantId)->where('product_id', $product->id)->delete();
            ProductBarcode::query()->where('tenant_id', $tenantId)->where('product_id', $product->id)->delete();
            $product->delete();

            $saved = $product->getAttribute('images');
            $images = is_array($saved) ? $saved : (json_decode($saved ?? '[]', true) ?: []);
            // Files do not come back with a rollback, so they go only once the deletion is saved.
            DB::afterCommit(fn () => Storage::disk('public')->delete(array_values(array_filter([$product->image, ...$images]))));
        });
    }
}
