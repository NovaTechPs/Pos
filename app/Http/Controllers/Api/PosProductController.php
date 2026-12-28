<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductOffer;
use App\Models\Tenant;
use App\Models\WebCategory;
use App\Services\StockMovementContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PosProductController extends Controller
{
    /**
     * The web «تعديل المنتج» form for the app: the current branch first, then the other branches whose
     * retail price this user may set and where the product is already stocked.
     */
    public function edit(Request $request, int $product): JsonResponse
    {
        $request->validate(['branch_id' => ['required', 'integer']]);
        $user = $this->staffUser($request);
        $tenantId = (int) $user->tenant_id;
        $branchId = $request->integer('branch_id');
        $model = Product::query()->where('tenant_id', $tenantId)->with('barcodes')->findOrFail($product);
        $editable = $user->priceEditableBranchIds($tenantId);
        $rows = BranchProduct::query()->where('tenant_id', $tenantId)->where('product_id', $model->id)->get()->keyBy('branch_id');
        $branches = [];
        foreach ($this->formBranches($tenantId, $branchId, $editable, $rows->keys()->all()) as $branch) {
            $row = $rows->get($branch->id);
            $branches[] = ['id' => (int) $branch->id, 'name' => $branch->name, 'current' => (int) $branch->id === $branchId,
                'editable' => in_array((int) $branch->id, $editable, true),
                'retail_price' => $row?->retail_price, 'wholesale_price' => $row?->wholesale_price,
                'min_wholesale_quantity' => (int) ($row->min_wholesale_quantity ?? 1)];
        }
        $current = $rows->get($branchId);
        $offers = ProductOffer::query()->where('tenant_id', $tenantId)->where('branch_id', $branchId)
            ->where('product_id', $model->id)->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('end_at')->orWhere('end_at', '>=', now()))
            ->orderBy('start_at')->get(['id', 'offer_quantity', 'offer_price', 'start_at', 'end_at']);

        return response()->json([
            'product' => ['id' => $model->id, 'name' => $model->name, 'category_id' => $model->category_id,
                'web_category_id' => $model->web_category_id, 'cost_price' => $model->cost_price,
                'show_in_website' => (bool) ($model->show_in_website ?? true),
                'barcodes' => $model->barcodes->pluck('barcode')->values()],
            'branch_id' => $branchId,
            'branches' => $branches,
            'stock_quantity' => (float) ($current->stock_quantity ?? 0),
            'alert_quantity' => (float) ($current->alert_quantity ?? 5),
            'can_adjust_stock' => $user->can('products.stock.adjust'),
            'offers' => $offers,
            'categories' => Category::query()->where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name']),
            'web_categories' => WebCategory::query()->where('tenant_id', $tenantId)->orderBy('sort_order')->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /**
     * Saves the «تعديل المنتج» form with the same rules as the web: the current branch keeps its full prices,
     * alert and stock; the other branches the user may price change their retail price only; the rest stay as they are.
     * Without «stock_quantity» the stock is left alone, so an edit kept without internet never undoes sales made meanwhile.
     */
    public function update(Request $request, int $product): JsonResponse
    {
        $user = $this->staffUser($request);
        $tenantId = (int) $user->tenant_id;
        if ($request->boolean('changes_only')) {
            $this->fillUnchanged($request, $tenantId, $product);
        }
        $data = $request->validate([
            'branch_id' => ['required', 'integer'],
            'name' => ['required', 'string', 'max:255'],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('tenant_id', $tenantId)],
            'web_category_id' => ['nullable', 'integer', Rule::exists('web_categories', 'id')->where('tenant_id', $tenantId)],
            'cost_price' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'show_in_website' => ['required', 'boolean'],
            'barcodes' => ['nullable', 'array', 'max:50'],
            'barcodes.*' => ['nullable', 'string', 'max:100'],
            'branch_prices' => ['required', 'array'],
            'branch_prices.*.retail_price' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'branch_prices.*.wholesale_price' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'branch_prices.*.min_wholesale_quantity' => ['nullable', 'integer', 'min:1', 'max:999999999'],
            'stock_quantity' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'alert_quantity' => ['required', 'numeric', 'min:0', 'max:9999999999.99'],
            'offer' => ['nullable', 'array'],
            'offer.quantity' => ['required_with:offer', 'numeric', 'gt:0', 'max:999999999'],
            'offer.price' => ['required_with:offer', 'numeric', 'min:0', 'max:999999999'],
            'offer.start_at' => ['required_with:offer', 'date'],
            'offer.end_at' => ['nullable', 'date', 'after_or_equal:offer.start_at'],
        ]);
        $branchId = (int) $data['branch_id'];
        $model = Product::query()->where('tenant_id', $tenantId)->findOrFail($product);
        $editable = $user->priceEditableBranchIds($tenantId);
        $submitted = collect((array) $data['branch_prices'])->mapWithKeys(fn ($prices, $id): array => [(int) $id => $prices]);
        $currentPrices = $submitted->get($branchId) ?? [];
        if (! filled($currentPrices['retail_price'] ?? null)) {
            throw ValidationException::withMessages(['branch_prices' => 'أدخل سعر التجزئة للفرع الحالي.']);
        }

        $barcodes = array_values(array_filter(array_map(fn ($barcode): string => trim((string) $barcode), $data['barcodes'] ?? []),
            fn (string $barcode): bool => $barcode !== ''));
        $lower = array_map('mb_strtolower', $barcodes);
        $duplicates = array_values(array_unique(array_diff_assoc($lower, array_unique($lower))));
        if ($duplicates !== []) {
            throw ValidationException::withMessages(['barcodes' => 'يوجد باركود مكرر ضمن المنتج: '.implode('، ', $duplicates)]);
        }

        $rows = BranchProduct::query()->where('tenant_id', $tenantId)->where('product_id', $model->id)->get()->keyBy('branch_id');
        $current = $rows->get($branchId);
        $stockQuantity = (float) ($data['stock_quantity'] ?? $current->stock_quantity ?? 0);
        $stockChanged = abs($stockQuantity - (float) ($current->stock_quantity ?? 0)) >= 0.005;
        abort_if($stockChanged && ! $user->can('products.stock.adjust'), 403, 'لا تملك صلاحية تعديل كمية المخزون.');

        if (! in_array($branchId, $editable, true)) {
            $changed = abs((float) $currentPrices['retail_price'] - (float) ($current->retail_price ?? 0)) >= 0.005
                || abs((float) ($currentPrices['wholesale_price'] ?? 0) - (float) ($current->wholesale_price ?? 0)) >= 0.005
                || (int) ($currentPrices['min_wholesale_quantity'] ?? 1) !== (int) ($current->min_wholesale_quantity ?? 1);
            abort_if($changed || ! empty($data['offer']), 403, 'لا تملك صلاحية تعديل أسعار هذا الفرع.');
        }

        // Other branches: only the ones this user may price, where the product is already stocked.
        $otherBranchIds = collect($editable)->filter(fn (int $id): bool => $id !== $branchId && $rows->has($id) && $submitted->has($id))->values();

        DB::transaction(function () use ($tenantId, $data, $model, $barcodes, $branchId, $currentPrices, $current, $stockQuantity, $stockChanged, $otherBranchIds, $submitted): void {
            Tenant::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail();
            $conflicts = ProductBarcode::query()->where('tenant_id', $tenantId)->where('product_id', '!=', $model->id)
                ->whereIn(DB::raw('LOWER(barcode)'), array_map('mb_strtolower', $barcodes))->pluck('barcode')->unique()->values();
            if ($conflicts->isNotEmpty()) {
                throw ValidationException::withMessages(['barcodes' => 'الباركود مستخدم مسبقاً في منتج آخر: '.$conflicts->implode('، ')]);
            }

            $model->update(['name' => trim($data['name']), 'category_id' => $data['category_id'] ?? null,
                'web_category_id' => $data['web_category_id'] ?? null, 'cost_price' => $data['cost_price'],
                'is_price_unified' => false, 'show_in_website' => (bool) $data['show_in_website']]);

            $payload = ['retail_price' => $currentPrices['retail_price'],
                'wholesale_price' => filled($currentPrices['wholesale_price'] ?? null) ? $currentPrices['wholesale_price'] : 0,
                'min_wholesale_quantity' => (int) ($currentPrices['min_wholesale_quantity'] ?? 1),
                'alert_quantity' => round((float) $data['alert_quantity'], 2), 'updated_at' => now()];
            if ($current) {
                if ($stockChanged) {
                    $payload = array_merge($payload, ['stock_quantity' => $stockQuantity], StockMovementContext::attributes());
                }
                DB::table('branch_products')->where('tenant_id', $tenantId)->where('branch_id', $branchId)
                    ->where('product_id', $model->id)->update($payload);
            } else {
                DB::table('branch_products')->insert(array_merge(['tenant_id' => $tenantId, 'branch_id' => $branchId,
                    'product_id' => $model->id, 'stock_quantity' => $stockQuantity, 'created_at' => now()],
                    $stockQuantity > 0 ? array_merge(StockMovementContext::attributes(), ['stock_source_type' => 'opening']) : [],
                    $payload));
            }

            foreach ($otherBranchIds as $otherBranchId) {
                $retail = $submitted->get($otherBranchId)['retail_price'] ?? null;
                DB::table('branch_products')->where('tenant_id', $tenantId)->where('branch_id', $otherBranchId)
                    ->where('product_id', $model->id)->update(['retail_price' => filled($retail) ? $retail : 0, 'updated_at' => now()]);
            }

            ProductBarcode::query()->where('tenant_id', $tenantId)->where('product_id', $model->id)->delete();
            foreach (array_values(array_unique($barcodes)) as $barcode) {
                ProductBarcode::create(['tenant_id' => $tenantId, 'product_id' => $model->id, 'barcode' => $barcode]);
            }

            if (! empty($data['offer'])) {
                ProductOffer::query()->create(['tenant_id' => $tenantId, 'branch_id' => $branchId, 'product_id' => $model->id,
                    'offer_quantity' => $data['offer']['quantity'], 'offer_price' => $data['offer']['price'],
                    'start_at' => Carbon::parse($data['offer']['start_at']),
                    'end_at' => filled($data['offer']['end_at'] ?? null) ? Carbon::parse($data['offer']['end_at']) : null,
                    'is_active' => true, 'created_by' => auth()->id()]);
            }
        });

        return response()->json(['product' => $model->fresh()->load(['barcodes', 'branches']), 'message' => 'تم تحديث بيانات المنتج بنجاح.']);
    }

    /**
     * An edit kept without internet («changes_only») names only the fields it changed; the others take the
     * product's values of now, so it never puts back what someone else changed meanwhile.
     */
    private function fillUnchanged(Request $request, int $tenantId, int $productId): void
    {
        $branchId = (int) $request->validate(['branch_id' => ['required', 'integer'],
            'branch_prices' => ['nullable', 'array'], 'branch_prices.*' => ['array']])['branch_id'];
        $product = Product::query()->where('tenant_id', $tenantId)->with('barcodes')->findOrFail($productId);
        $stock = BranchProduct::query()->where('tenant_id', $tenantId)->where('branch_id', $branchId)->where('product_id', $product->id)->first();
        $prices = (array) $request->input('branch_prices', []);
        $prices[$branchId] = ($prices[$branchId] ?? []) + ['retail_price' => (float) ($stock?->retail_price ?? 0),
            'wholesale_price' => (float) ($stock?->wholesale_price ?? 0),
            'min_wholesale_quantity' => max(1, (int) ($stock?->min_wholesale_quantity ?? 1))];
        $request->merge(['branch_prices' => $prices] + $request->all() + [
            'name' => $product->name, 'category_id' => $product->category_id, 'web_category_id' => $product->web_category_id,
            'cost_price' => (float) $product->cost_price, 'show_in_website' => (bool) ($product->show_in_website ?? true),
            'barcodes' => $product->barcodes->pluck('barcode')->all(), 'alert_quantity' => (float) ($stock?->alert_quantity ?? 5),
        ]);
    }

    /**
     * @param  list<int>  $editable
     * @param  array<int, int|string>  $stockedBranchIds
     * @return Collection<int, Branch>
     */
    private function formBranches(int $tenantId, int $branchId, array $editable, array $stockedBranchIds): Collection
    {
        $ids = collect([$branchId])->merge(collect($editable)->filter(fn (int $id): bool => in_array($id, array_map('intval', $stockedBranchIds), true)))
            ->unique()->values()->all();

        return Branch::query()->where('tenant_id', $tenantId)->whereIn('id', $ids)->get()
            ->sortBy(fn (Branch $branch): int => (int) array_search((int) $branch->id, $ids, true))->values();
    }

    public function store(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;
        $data = $request->validate([
            'branch_id' => ['required', 'integer'],
            'barcode' => ['nullable', 'string', 'max:100'],
            'name' => ['required', 'string', 'max:255'],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('tenant_id', $tenantId)],
            'cost_price' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'retail_price' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'wholesale_price' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'stock_quantity' => ['required', 'numeric', 'min:0', 'max:999999999'],
        ]);
        $barcode = trim((string) ($data['barcode'] ?? ''));
        $product = DB::transaction(function () use ($data, $barcode, $tenantId): Product {
            Tenant::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail();
            if ($barcode !== '' && $this->barcode($tenantId, $barcode)) {
                throw ValidationException::withMessages(['barcode' => 'الباركود مسجل بالفعل. حدّث الأصناف وأعد مسحه.']);
            }
            $product = Product::create(['tenant_id' => $tenantId, 'name' => trim($data['name']),
                'category_id' => $data['category_id'] ?? null, 'cost_price' => $data['cost_price'], 'is_price_unified' => false]);
            if ($barcode !== '') {
                ProductBarcode::create(['tenant_id' => $tenantId, 'product_id' => $product->id, 'barcode' => $barcode]);
            }
            foreach (Branch::query()->where('tenant_id', $tenantId)->pluck('id') as $branchId) {
                $isAddingBranch = (int) $branchId === (int) $data['branch_id'];
                BranchProduct::create(['tenant_id' => $tenantId, 'branch_id' => $branchId, 'product_id' => $product->id,
                    'retail_price' => $isAddingBranch ? $data['retail_price'] : 0,
                    'wholesale_price' => $isAddingBranch ? $data['wholesale_price'] : 0,
                    'stock_quantity' => $isAddingBranch ? $data['stock_quantity'] : 0]);
            }

            return $product->load(['barcodes', 'branches']);
        });

        return response()->json(['product' => $product, 'message' => $barcode === '' ? 'تمت إضافة الصنف دون باركود.' : 'تمت إضافة الصنف. امسح الباركود لإضافته للفاتورة.'], 201);
    }

    public function attach(Request $request): JsonResponse
    {
        $data = $request->validate(['branch_id' => ['required', 'integer'], 'product_id' => ['required', 'integer'],
            'barcode' => ['required', 'string', 'max:100']]);
        $tenantId = $request->user()->tenant_id;
        $barcode = trim($data['barcode']);
        $product = DB::transaction(function () use ($data, $barcode, $tenantId): Product {
            Tenant::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail();
            $product = Product::query()->where('tenant_id', $tenantId)->whereKey($data['product_id'])->firstOrFail();
            $existing = $this->barcode($tenantId, $barcode);
            if ($existing && (int) $existing->product_id !== (int) $product->id) {
                throw ValidationException::withMessages(['barcode' => 'تم تسجيل هذا الباركود لصنف آخر. حدّث الأصناف وأعد مسحه.']);
            }
            if (! $existing) {
                ProductBarcode::create(['tenant_id' => $tenantId, 'product_id' => $product->id, 'barcode' => $barcode]);
            }

            return $product->load(['barcodes', 'branches']);
        });

        return response()->json(['product' => $product, 'message' => 'تم ربط الباركود. امسحه مرة أخرى لإضافته للفاتورة.']);
    }

    private function barcode(int $tenantId, string $barcode): ?ProductBarcode
    {
        return ProductBarcode::query()->where('tenant_id', $tenantId)
            ->whereRaw('LOWER(barcode) = ?', [mb_strtolower($barcode)])->first();
    }
}
