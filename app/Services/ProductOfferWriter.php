<?php

namespace App\Services;

use App\Models\BranchProduct;
use App\Models\Product;
use App\Models\ProductOffer;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/** Saves quantity offers, for the web page and the apps alike. */
class ProductOfferWriter
{
    /** Whether another active offer of the product in this branch covers part of the period. */
    public function overlaps(int $tenantId, int $branchId, int $productId, CarbonInterface $startAt, ?CarbonInterface $endAt, ?int $exceptId = null): bool
    {
        return ProductOffer::query()->where('tenant_id', $tenantId)->where('branch_id', $branchId)
            ->where('product_id', $productId)->where('is_active', true)
            ->when($exceptId, fn ($query) => $query->where('id', '!=', $exceptId))
            ->where('start_at', '<=', $endAt ?? now()->addYears(100))
            ->where(fn ($query) => $query->whereNull('end_at')->orWhere('end_at', '>=', $startAt))
            ->exists();
    }

    /**
     * Saves a new offer or changes [$offer]; a given retail price becomes the product's price in the branch.
     *
     * @param  array{branch_id: int, product_id: int, offer_quantity: float|string, offer_price: float|string, start_at: CarbonInterface, end_at: CarbonInterface|null, is_active: bool}  $data
     */
    public function save(int $tenantId, int $userId, array $data, ?ProductOffer $offer = null, float|string|null $retailPrice = null): ProductOffer
    {
        return DB::transaction(function () use ($tenantId, $userId, $data, $offer, $retailPrice): ProductOffer {
            if ($offer) {
                $offer->update($data);
            } else {
                $offer = ProductOffer::query()->create($data + ['tenant_id' => $tenantId, 'created_by' => $userId]);
            }
            if ($retailPrice !== null) {
                BranchProduct::query()->updateOrCreate(['tenant_id' => $tenantId, 'branch_id' => $data['branch_id'],
                    'product_id' => $data['product_id']], ['retail_price' => $retailPrice]);
                Product::query()->where('tenant_id', $tenantId)->whereKey($data['product_id'])->update(['is_price_unified' => false]);
            }

            return $offer;
        });
    }
}
