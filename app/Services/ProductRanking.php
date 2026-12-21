<?php

namespace App\Services;

use App\Models\BranchProduct;
use App\Models\OrderItem;
use Illuminate\Support\Collection;

/**
 * What the app needs to list products in a search: how much each one sold lately
 * (best sellers first) and its stock across every branch (none anywhere goes last).
 */
class ProductRanking
{
    public const SALES_DAYS = 90;

    /**
     * Quantity sold per product id in all branches over the last SALES_DAYS days.
     *
     * @return Collection<int|string, mixed>
     */
    public static function soldQuantities(int $tenantId): Collection
    {
        return OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('order_items.tenant_id', $tenantId)
            ->where('orders.tenant_id', $tenantId)
            ->whereNull('orders.deleted_at')
            ->whereIn('orders.type', ['pos', 'wholesale', 'online'])
            ->where('orders.status', 'completed')
            ->where('orders.created_at', '>=', now()->subDays(self::SALES_DAYS))
            ->groupBy('order_items.product_id')
            ->selectRaw('order_items.product_id, SUM(order_items.quantity) AS quantity')
            ->pluck('quantity', 'product_id');
    }

    /**
     * Stock per product id summed over every branch of the tenant.
     *
     * @return Collection<int|string, mixed>
     */
    public static function totalStock(int $tenantId): Collection
    {
        return BranchProduct::query()
            ->where('tenant_id', $tenantId)
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(stock_quantity) AS quantity')
            ->pluck('quantity', 'product_id');
    }

    /**
     * Adds sold_quantity and total_stock_quantity to each product array (keyed by 'id').
     *
     * @param  array<int, array<string, mixed>>  $products
     */
    public static function annotate(int $tenantId, array &$products): void
    {
        $sold = self::soldQuantities($tenantId);
        $stock = self::totalStock($tenantId);
        foreach ($products as &$product) {
            $product['sold_quantity'] = (float) $sold->get($product['id'], 0);
            $product['total_stock_quantity'] = (float) $stock->get($product['id'], 0);
        }
        unset($product);
    }
}
