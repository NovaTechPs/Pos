<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\DeviceRecords;
use App\Services\PosProductSearch;
use App\Services\ProductDeletion;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The products page for the apps: products are added and edited through PosProductController. */
class ProductController extends Controller
{
    /** Products with their price and stock in the branch, with the filters of the web page. */
    public function index(Request $request, PosProductSearch $productSearch): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => ['required', 'integer'],
            'search' => ['nullable', 'string', 'max:120'],
            'category_id' => ['nullable', 'integer'],
            'stock' => ['nullable', 'in:available,empty,low,unpriced'],
            'sort' => ['nullable', 'in:number,number_desc,name,latest'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $user = $this->staffUser($request);
        $tenantId = (int) $user->tenant_id;
        $branchId = (int) $data['branch_id'];
        $search = $productSearch->normalize((string) ($data['search'] ?? ''));
        $stockFilter = $data['stock'] ?? null;
        $seesCost = $user->hasPermission('products.cost.view') || $user->hasPermission('products.edit');

        $query = Product::query()->where('tenant_id', $tenantId)
            ->with(['category:id,name', 'barcodes:id,product_id,barcode',
                'branchProducts' => fn ($stock) => $stock->where('tenant_id', $tenantId)->where('branch_id', $branchId)])
            ->when($search !== '', fn ($products) => $products->where(function ($matches) use ($productSearch, $search, $tenantId): void {
                $productSearch->apply($matches->getQuery(), $search, $tenantId);
                $matches->orWhere(fn ($names) => $productSearch->applyContains($names->getQuery(), $search));
            }))
            ->when($data['category_id'] ?? null, fn ($products, $categoryId) => $products->where('category_id', $categoryId))
            ->when($stockFilter, fn ($products) => $products->whereHas('branchProducts', function ($stock) use ($tenantId, $branchId, $stockFilter): void {
                $stock->where('tenant_id', $tenantId)->where('branch_id', $branchId);
                match ($stockFilter) {
                    'available' => $stock->where('stock_quantity', '>', 0),
                    'empty' => $stock->where('stock_quantity', '<=', 0),
                    'low' => $stock->whereColumn('stock_quantity', '<=', 'alert_quantity'),
                    default => $stock->where('retail_price', '<=', 0), // unpriced
                };
            }));

        match ($data['sort'] ?? 'number') {
            'name' => $query->orderBy('name')->orderBy('id'),
            'latest' => $query->latest('id'),
            default => $query->orderByRaw("CASE WHEN product_number IS NULL OR TRIM(product_number) = '' THEN 1 ELSE 0 END")
                ->orderByRaw("NULLIF(TRIM(product_number), '') ".(($data['sort'] ?? '') === 'number_desc' ? 'desc' : 'asc'))->orderBy('id'),
        };

        $products = $query->paginate((int) ($data['per_page'] ?? 24))->through(function (Product $product) use ($seesCost): array {
            $stock = $product->branchProducts->first();

            return ['id' => $product->id, 'name' => $product->name, 'product_number' => $product->product_number,
                'category_id' => $product->category_id, 'category_name' => $product->category?->name,
                'barcodes' => $product->barcodes->pluck('barcode')->values(),
                'cost_price' => $seesCost ? (float) $product->cost_price : null,
                'show_in_website' => (bool) ($product->show_in_website ?? true),
                'retail_price' => (float) ($stock->retail_price ?? 0), 'wholesale_price' => (float) ($stock->wholesale_price ?? 0),
                'stock_quantity' => (float) ($stock->stock_quantity ?? 0), 'alert_quantity' => (float) ($stock->alert_quantity ?? 0)];
        });

        return response()->json(['products' => $products, 'can_view_cost' => $seesCost]);
    }

    public function destroy(Request $request, int $product, ProductDeletion $deletion): JsonResponse
    {
        abort_if(app(DeviceRecords::class)->enabled(), 422, 'على هذا الجهاز تُضاف الأصناف وتُعدَّل أسعارها فقط؛ احذف الأصناف من النظام المركزي.');
        try {
            $deletion->delete((int) $this->staffUser($request)->tenant_id, $product);
        } catch (DomainException $exception) {
            abort(422, $exception->getMessage());
        }

        return response()->json(['message' => 'تم نقل المنتج إلى سلة المهملات.']);
    }
}
