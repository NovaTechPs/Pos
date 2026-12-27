<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * «حركة الصنف»: a product's sales, returns and purchases in a branch (or every branch), newest first,
 * limited to the kinds of invoices the user may see.
 */
class ProductMovement
{
    /** Whether the user may see any product's movement. */
    public static function allowed(User $user): bool
    {
        return $user->can('pos.view') || $user->can('sales_invoices.view') || $user->can('purchases.view');
    }

    public static function query(User $user, int $tenantId, ?int $branchId, int $productId): Builder
    {
        $sales = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->leftJoin('parties as customers', fn ($join) => $join->on('customers.id', '=', 'orders.customer_id')->where('customers.tenant_id', $tenantId))
            ->where('orders.tenant_id', $tenantId)->where('order_items.tenant_id', $tenantId)
            ->whereNull('orders.deleted_at')->where('orders.status', 'completed')
            ->whereIn('orders.type', ['pos', 'wholesale', 'return'])
            ->where('order_items.product_id', $productId)
            ->when($branchId, fn ($query) => $query->where('orders.branch_id', $branchId))
            ->where(fn ($query) => $query
                ->whereIn('orders.type', $user->can('pos.view') ? ['pos', 'return'] : [])
                ->orWhereIn('orders.type', $user->can('sales_invoices.view') ? ['wholesale'] : []))
            ->selectRaw("orders.id as invoice_id, orders.invoice_number as reference, orders.created_at as event_date, COALESCE(customers.name, NULLIF(orders.customer_name, '')) as party_name, order_items.quantity, order_items.unit_price as price, orders.type as kind, order_items.returned_to_stock as returned_to_stock");

        $purchases = DB::table('purchase_items')->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->leftJoin('parties', fn ($join) => $join->on('parties.id', '=', 'purchases.supplier_id')->where('parties.tenant_id', $tenantId))
            ->where('purchases.tenant_id', $tenantId)->whereNull('purchases.deleted_at')
            ->where('purchase_items.product_id', $productId)
            ->when($branchId, fn ($query) => $query->where('purchases.branch_id', $branchId))
            ->when(! $user->can('purchases.view'), fn ($query) => $query->whereRaw('1 = 0'))
            ->selectRaw("purchases.id as invoice_id, purchases.reference_number as reference, purchases.created_at as event_date, parties.name as party_name, purchase_items.quantity, purchase_items.unit_cost as price, 'purchase' as kind, NULL as returned_to_stock");

        return DB::query()->fromSub($sales->unionAll($purchases), 'history')
            ->orderByDesc('event_date')->orderByDesc('invoice_id');
    }

    /** The word the movement list shows for a row's kind. */
    public static function label(string $kind, mixed $returnedToStock): string
    {
        return match ($kind) {
            'purchase' => 'شراء',
            'return' => $returnedToStock ? 'مرتجع سليم' : 'مرتجع تالف',
            default => 'بيع',
        };
    }
}
