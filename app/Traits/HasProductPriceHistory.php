<?php

namespace App\Traits;

use App\Models\Product;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

trait HasProductPriceHistory
{
    #[Locked]
    public ?int $priceHistoryProductId = null;

    public ?int $priceHistoryCustomerId = null;

    public bool $showPriceHistory = false;

    /** The tab shown first when the dialog opens. */
    #[Locked]
    public string $priceHistoryTab = 'costs';

    #[On('open-product-price-history')]
    public function openPriceHistory(int $productId, ?int $customerId = null, ?string $tab = null): void
    {
        abort_unless(auth()->check() && $this->tenantId(), 403);
        Product::query()->where('tenant_id', $this->tenantId())->findOrFail($productId);
        $this->priceHistoryProductId = $productId;
        $this->priceHistoryCustomerId = $customerId;
        $this->priceHistoryTab = in_array($tab, ['sales', 'customerSales', 'costs', 'branchPrices'], true)
            ? $tab
            : ($customerId ? 'customerSales' : 'costs');
        $this->showPriceHistory = true;
        $this->resetPage('priceSalesPage');
        $this->resetPage('priceCustomerPage');
        $this->resetPage('priceCostsPage');
        unset($this->productPriceHistory);
    }

    public function updatedPriceHistoryCustomerId(): void
    {
        $this->resetPage('priceCustomerPage');
    }

    /** @return array{product: Product, branchPrices: Collection, customers: Collection, customerSales: ?LengthAwarePaginator, sales: LengthAwarePaginator, costs: LengthAwarePaginator} */
    #[Computed]
    public function productPriceHistory(): array
    {
        abort_unless(auth()->check() && $this->tenantId(), 403);
        $tenantId = $this->tenantId();
        $product = Product::query()->where('tenant_id', $tenantId)->findOrFail($this->priceHistoryProductId);
        $sales = DB::table('order_items as items')
            ->join('orders', 'orders.id', '=', 'items.order_id')
            ->leftJoin('parties as customers', function (JoinClause $join) use ($tenantId): void {
                $join->on('customers.id', '=', 'orders.customer_id')->where('customers.tenant_id', $tenantId);
            })
            ->where('orders.tenant_id', $tenantId)
            ->where('items.tenant_id', $tenantId)
            ->where('items.product_id', $product->id)
            ->whereNull('orders.deleted_at')
            ->where('orders.status', 'completed')
            ->where('orders.type', '!=', 'return')
            ->select('items.id', 'items.unit_price as price', 'items.quantity', 'items.bonus_quantity as bonus', 'items.discount', 'orders.invoice_number as invoice', 'orders.created_at as date')
            ->selectRaw("COALESCE(customers.name, NULLIF(orders.customer_name, '')) as party")
            ->orderByDesc('orders.created_at')->orderByDesc('items.id');
        $costs = DB::table('purchase_items as items')
            ->join('purchases', 'purchases.id', '=', 'items.purchase_id')
            ->leftJoin('parties', function (JoinClause $join) use ($tenantId): void {
                $join->on('parties.id', '=', 'purchases.supplier_id')->where('parties.tenant_id', $tenantId);
            })
            ->where('purchases.tenant_id', $tenantId)->where('items.product_id', $product->id)
            ->whereNull('purchases.deleted_at')
            ->select('items.id', 'items.unit_cost as price', 'items.quantity', 'items.bonus_quantity as bonus', 'parties.name as party', 'purchases.reference_number as invoice', 'purchases.created_at as date')
            ->orderByDesc('purchases.created_at')->orderByDesc('items.id');

        $branchPrices = DB::table('branch_products')
            ->join('branches', 'branches.id', '=', 'branch_products.branch_id')
            ->where('branch_products.tenant_id', $tenantId)
            ->where('branches.tenant_id', $tenantId)
            ->where('branch_products.product_id', $product->id)
            ->orderBy('branches.name')
            ->get(['branches.name as branch', 'branch_products.retail_price', 'branch_products.wholesale_price', 'branch_products.stock_quantity']);

        return [
            'product' => $product,
            'branchPrices' => $branchPrices,
            'customers' => DB::table('parties')->where('tenant_id', $tenantId)->whereNull('deleted_at')->whereIn('type', ['customer', 'supplier', 'both'])->orderBy('name')->get(['id', 'name']),
            'customerSales' => $this->priceHistoryCustomerId ? (clone $sales)->where('orders.customer_id', $this->priceHistoryCustomerId)->paginate(10, ['*'], 'priceCustomerPage') : null,
            'sales' => $sales->paginate(10, ['*'], 'priceSalesPage'),
            'costs' => $costs->paginate(10, ['*'], 'priceCostsPage'),
        ];
    }
}
