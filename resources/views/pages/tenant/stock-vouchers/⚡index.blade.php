<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockVoucher;
use App\Models\StockVoucherItem;
use App\Services\PosProductSearch;
use App\Services\StockMovementContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    public string $type = 'in';
    public ?int $branchId = null;
    public string $notes = '';
    public string $productSearch = '';
    public ?int $editingVoucherId = null;
    public ?string $editingVoucherNumber = null;
    public ?int $selectedProductId = null;
    public string $selectedProductName = '';
    public float $selectedQuantity = 1.0;
    public float $selectedUnitCost = 0.0;
    public float $selectedStock = 0.0;
    /** @var list<array{product_id: string, quantity: float|int|string, unit_cost: float|int|string}> */
    public array $lines = [];
    public ?string $successMessage = null;
    public ?string $errorMessage = null;
    public string $historySearch = '';
    public string $historyType = '';
    public ?int $historyBranchId = null;
    public ?string $historyDateFrom = null;
    public ?string $historyDateTo = null;
    public bool $showHistoryModal = false;

    public function mount(): void
    {
        $this->authorize('products.stock.adjust');
        $this->branchId = auth()->user()?->activeBranchId();
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['historySearch', 'historyType', 'historyBranchId', 'historyDateFrom', 'historyDateTo'], true)) {
            $this->resetPage(pageName: 'stock-voucher-history');
        }
    }

    public function clearHistoryFilters(): void
    {
        $this->reset('historySearch', 'historyType', 'historyBranchId', 'historyDateFrom', 'historyDateTo');
        $this->resetPage(pageName: 'stock-voucher-history');
    }

    /** @return list<int> */
    private function accessibleBranchIds(int $tenantId): array
    {
        $user = auth()->user();

        return Branch::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->when(
                $user?->branch_id && ! $user->isTenantOwner() && ! $user->isSaaSAdmin(),
                fn (Builder $query) => $query->whereKey($user->branch_id),
            )
            ->pluck('id')
            ->map(fn (int|string $branchId): int => (int) $branchId)
            ->all();
    }

    private function stockVoucherQuery(int $tenantId): Builder
    {
        return StockVoucher::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('branch_id', $this->accessibleBranchIds($tenantId));
    }

    public function addLine(): void
    {
        $this->authorize('products.stock.adjust');
        $this->lines[] = ['product_id' => '', 'quantity' => 1, 'unit_cost' => 0];
    }

    public function selectLineProduct(int $index, int $productId): void
    {
        $this->authorize('products.stock.adjust');
        $tenantId = auth()->user()?->tenant_id;
        $product = Product::withoutGlobalScopes()->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')->find($productId);

        if (! isset($this->lines[$index]) || ! $product) {
            $this->errorMessage = 'الصنف المحدد غير متاح.';

            return;
        }

        $this->lines[$index]['product_id'] = (string) $product->id;
        $this->lines[$index]['unit_cost'] = (float) $product->cost_price;
        $this->errorMessage = null;
    }

    public function selectProduct(int $productId): void
    {
        $this->authorize('products.stock.adjust');
        $tenantId = auth()->user()?->tenant_id;
        $product = Product::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->with(['branchProducts' => fn ($query) => $query
                ->where('tenant_id', $tenantId)
                ->when($this->branchId, fn ($branchQuery) => $branchQuery->where('branch_id', $this->branchId))])
            ->find($productId);

        if (! $product) {
            $this->errorMessage = 'الصنف المحدد غير متاح.';

            return;
        }

        $this->selectedProductId = $product->id;
        $this->selectedProductName = $product->name;
        $this->selectedQuantity = 1.0;
        $this->selectedUnitCost = (float) $product->cost_price;
        $this->selectedStock = (float) ($product->branchProducts->first()?->stock_quantity ?? 0);
        $this->productSearch = $product->name;
        $this->errorMessage = null;
        $this->dispatch('stock-voucher-product-selected');
        $this->dispatch('stock-voucher-focus-quantity');
    }

    public function updatedProductSearch(string $value): void
    {
        if ($this->selectedProductId && trim($value) !== $this->selectedProductName) {
            $this->selectedProductId = null;
            $this->selectedProductName = '';
            $this->selectedQuantity = 1.0;
            $this->selectedUnitCost = 0.0;
            $this->selectedStock = 0.0;
        }
    }

    public function selectProductByBarcode(string $barcode): bool
    {
        $barcode = trim($barcode);
        $tenantId = auth()->user()?->tenant_id;

        if ($barcode === '' || mb_strlen($barcode) > 100 || ! $tenantId) {
            return false;
        }

        $productId = Product::withoutGlobalScopes()->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->where(function ($query) use ($barcode, $tenantId): void {
                $query->where('product_number', $barcode)
                    ->orWhereHas('barcodes', fn ($barcodeQuery) => $barcodeQuery
                        ->where('tenant_id', $tenantId)->where('barcode', $barcode));
            })->value('id');

        if (! $productId) {
            return false;
        }

        $this->selectProduct((int) $productId);

        return true;
    }

    public function addSelectedProduct(): void
    {
        $this->authorize('products.stock.adjust');
        $this->validate([
            'selectedProductId' => ['required', 'integer'],
            'selectedQuantity' => ['required', 'numeric', 'gt:0', 'max:999999999.999'],
            'selectedUnitCost' => ['required', 'numeric', 'gte:0', 'max:999999999.99'],
        ]);

        $tenantId = auth()->user()?->tenant_id;
        $product = Product::withoutGlobalScopes()->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')->find($this->selectedProductId);

        if (! $product) {
            $this->errorMessage = 'الصنف المحدد غير متاح.';

            return;
        }

        $emptyIndex = collect($this->lines)->search(fn (array $line): bool => blank($line['product_id']));
        $newLine = [
            'product_id' => (string) $product->id,
            'quantity' => round((float) $this->selectedQuantity, 3),
            'unit_cost' => round((float) $this->selectedUnitCost, 2),
        ];

        if ($emptyIndex === false) {
            $this->lines[] = $newLine;
        } else {
            $this->lines[$emptyIndex] = $newLine;
        }

        $this->selectedProductId = null;
        $this->selectedProductName = '';
        $this->selectedQuantity = 1.0;
        $this->selectedUnitCost = 0.0;
        $this->selectedStock = 0.0;
        $this->productSearch = '';
        $this->errorMessage = null;
        $this->dispatch('stock-voucher-focus-product-search');
    }

    public function addProduct(int $productId): void
    {
        $this->selectProduct($productId);

        if (! $this->selectedProductId) {
            return;
        }

        $this->addSelectedProduct();
    }

    public function removeLine(int $index): void
    {
        $this->authorize('products.stock.adjust');
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
    }

    public function editVoucher(int $voucherId): void
    {
        $this->authorize('products.stock.adjust');
        $tenantId = (int) auth()->user()?->tenant_id;
        abort_unless($tenantId, 403);

        $voucher = $this->stockVoucherQuery($tenantId)->with('items')->findOrFail($voucherId);
        $this->editingVoucherId = $voucher->id;
        $this->editingVoucherNumber = $voucher->voucher_number;
        $this->type = $voucher->type;
        $this->branchId = $voucher->branch_id;
        $this->notes = (string) ($voucher->notes ?? '');
        $this->lines = $voucher->items->map(fn (StockVoucherItem $item): array => [
            'product_id' => (string) $item->product_id,
            'quantity' => (float) $item->quantity,
            'unit_cost' => (float) $item->unit_cost,
        ])->all();
        $this->successMessage = null;
        $this->errorMessage = null;
        $this->showHistoryModal = false;
        $this->dispatch('stock-voucher-editing');
        $this->dispatch('stock-voucher-focus-product-search');
    }

    public function cancelEditing(): void
    {
        $this->authorize('products.stock.adjust');

        $this->editingVoucherId = null;
        $this->editingVoucherNumber = null;
        $this->notes = '';
        $this->lines = [];
        $this->resetValidation();
    }

    /** Shift+F2: an empty voucher, leaving any voucher being edited unchanged. */
    public function newVoucher(): void
    {
        $this->cancelEditing();
        $this->selectedProductId = null;
        $this->selectedProductName = '';
        $this->selectedQuantity = 1.0;
        $this->selectedUnitCost = 0.0;
        $this->selectedStock = 0.0;
        $this->productSearch = '';
        $this->successMessage = null;
        $this->errorMessage = null;
        $this->dispatch('stock-voucher-focus-product-search');
    }

    public function deleteVoucher(int $voucherId): void
    {
        $this->authorize('products.stock.adjust');
        $tenantId = auth()->user()?->tenant_id;

        DB::transaction(function () use ($tenantId, $voucherId): void {
            $voucher = $this->stockVoucherQuery((int) $tenantId)->lockForUpdate()->with('items')->findOrFail($voucherId);
            $direction = $voucher->type === 'in' ? -1 : 1;
            $stocks = BranchProduct::query()->where('tenant_id', $tenantId)->where('branch_id', $voucher->branch_id)
                ->whereIn('product_id', $voucher->items->pluck('product_id'))->lockForUpdate()->get()->keyBy('product_id');
            $costPlan = $this->costPlan((int) $tenantId, $voucher, []);

            foreach ($voucher->items as $item) {
                $stock = $stocks->get($item->product_id);
                abort_unless($stock, 422, 'تعذر العثور على مخزون أحد أصناف السند.');
                $delta = $direction * (float) $item->quantity;
                abort_if((float) $stock->stock_quantity + $delta < -0.0005, 422, 'لا يمكن حذف السند لأن الرصيد الحالي لا يسمح بعكس كمية الإخراج.');
                StockMovementContext::voucher('stock_voucher_reversal', $voucher->voucher_number, fn () => $stock->increment('stock_quantity', $delta));
            }

            $this->applyCostPlan((int) $tenantId, $costPlan);
            $voucher->delete();
        });

        if ($this->editingVoucherId === $voucherId) {
            $this->cancelEditing();
        }
        $this->resetPage(pageName: 'stock-voucher-history');
        $this->successMessage = 'تم حذف السند وعكس أثره من رصيد المخزون.';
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
        $averageCost = app(\App\Services\MovingAverageCost::class);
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
                app(\App\Services\MovingAverageCost::class)->apply($product, $plan['stock'][$productId] ?? 0.0, $moves);
            }
        }
    }

    public function save(): void
    {
        $this->authorize('products.stock.adjust');
        $this->successMessage = null;
        $this->errorMessage = null;
        $this->validate([
            'type' => ['required', 'in:in,out'],
            'branchId' => ['required', 'integer'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.product_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999999.999'],
            'lines.*.unit_cost' => ['required', 'numeric', 'gte:0', 'max:999999999.99'],
        ]);

        $user = Auth::user();
        $tenantId = $user?->tenant_id;
        abort_unless($tenantId && $user, 403);
        abort_unless(in_array((int) $this->branchId, $this->accessibleBranchIds((int) $tenantId), true), 404);
        $productIds = array_map(fn (array $line): int => (int) $line['product_id'], $this->lines);
        abort_unless(Product::withoutGlobalScopes()->where('tenant_id', $tenantId)->whereNull('deleted_at')->whereIn('id', $productIds)->count() === count($productIds), 404);

        $voucherNumber = strtoupper($this->type === 'in' ? 'SIN' : 'SOUT').'-'.now()->format('YmdHis').'-'.Str::upper(Str::random(5));
        $sourceType = $this->type === 'in' ? 'stock_in' : 'stock_out';

        DB::transaction(function () use ($tenantId, $user, $voucherNumber, $sourceType): void {
            $existingVoucher = $this->editingVoucherId
                ? $this->stockVoucherQuery((int) $tenantId)->lockForUpdate()->with('items')->findOrFail($this->editingVoucherId)
                : null;
            abort_if($existingVoucher && (int) $existingVoucher->branch_id !== (int) $this->branchId, 422, 'لا يمكن نقل السند إلى فرع آخر أثناء تعديله.');
            $productIds = array_values(array_unique(array_merge(
                array_map(fn (array $line): int => (int) $line['product_id'], $this->lines),
                $existingVoucher?->items->pluck('product_id')->map(fn ($id): int => (int) $id)->all() ?? [],
            )));
            $stocks = BranchProduct::query()->where('tenant_id', $tenantId)->where('branch_id', $this->branchId)
                ->whereIn('product_id', $productIds)->lockForUpdate()->get()->keyBy('product_id');
            $costPlan = $this->costPlan((int) $tenantId, $existingVoucher, $this->type === 'in' ? $this->lines : []);

            if ($existingVoucher) {
                $reversalDirection = $existingVoucher->type === 'in' ? -1 : 1;
                foreach ($existingVoucher->items as $oldItem) {
                    $stock = $stocks->get($oldItem->product_id);
                    abort_unless($stock, 422, 'تعذر العثور على مخزون أحد أصناف السند.');
                    $delta = $reversalDirection * (float) $oldItem->quantity;
                    abort_if((float) $stock->stock_quantity + $delta < -0.0005, 422, 'لا يمكن تعديل السند لأن الرصيد الحالي لا يسمح بعكس كمية الإخراج.');
                    StockMovementContext::voucher('stock_voucher_reversal', $existingVoucher->voucher_number, fn () => $stock->increment('stock_quantity', $delta));
                }
                $existingVoucher->update(['type' => $this->type, 'notes' => trim($this->notes) ?: null]);
                $existingVoucher->items()->delete();
            }

            foreach ($this->lines as $line) {
                $productId = (int) $line['product_id'];
                $quantity = (float) $line['quantity'];
                $stock = $stocks->get($productId);

                if (! $stock && $this->type === 'out') {
                    throw \Illuminate\Validation\ValidationException::withMessages(['lines' => ['لا يمكن إخراج صنف غير موجود في مخزون الفرع.']]);
                }
                if (! $stock) {
                    $stock = BranchProduct::create([
                        'tenant_id' => $tenantId, 'branch_id' => $this->branchId, 'product_id' => $productId,
                        'stock_quantity' => 0, 'created_by' => $user->id,
                    ]);
                    $stocks->put($productId, $stock);
                }
                if ($this->type === 'out' && (float) $stock->stock_quantity + .0005 < $quantity) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['lines' => ['كمية الإخراج أكبر من المتبقي للصنف المحدد.']]);
                }

                $stockVoucher ??= $existingVoucher ?? StockVoucher::create([
                    'tenant_id' => $tenantId, 'branch_id' => $this->branchId, 'voucher_number' => $voucherNumber,
                    'type' => $this->type, 'notes' => trim($this->notes) ?: null, 'created_by' => $user->id,
                ]);
                StockVoucherItem::create([
                    'tenant_id' => $tenantId, 'stock_voucher_id' => $stockVoucher->id,
                    'product_id' => $productId, 'quantity' => $quantity,
                    'unit_cost' => round((float) $line['unit_cost'], 2),
                ]);
                StockMovementContext::reference($sourceType, $stockVoucher->id, function () use ($stock, $quantity): void {
                    $this->type === 'in'
                        ? $stock->increment('stock_quantity', $quantity)
                        : $stock->decrement('stock_quantity', $quantity);
                }, $existingVoucher?->voucher_number ?? $voucherNumber);
            }

            $this->applyCostPlan((int) $tenantId, $costPlan);
        });

        $this->successMessage = $this->editingVoucherId
            ? 'تم تعديل السند '.$this->editingVoucherNumber.' بنجاح.'
            : 'تم حفظ سند '.($this->type === 'in' ? 'الإدخال' : 'الإخراج').' بنجاح: '.$voucherNumber;
        $this->editingVoucherId = null;
        $this->editingVoucherNumber = null;
        $this->notes = '';
        $this->lines = [];
        $this->selectedProductId = null;
        $this->selectedProductName = '';
        $this->selectedQuantity = 1.0;
        $this->selectedUnitCost = 0.0;
        $this->selectedStock = 0.0;
        $this->productSearch = '';
        $this->resetPage(pageName: 'stock-voucher-history');
        $this->resetValidation();
        $this->dispatch('stock-voucher-focus-product-search');
    }

    public function render(): mixed
    {
        $this->authorize('products.stock.adjust');
        $tenantId = auth()->user()?->tenant_id;
        abort_unless($tenantId, 403);
        $user = auth()->user();
        $branches = Branch::withoutGlobalScopes()->where('tenant_id', $tenantId)
            ->when($user?->branch_id && ! $user->isTenantOwner() && ! $user->isSaaSAdmin(), fn ($query) => $query->whereKey($user->branch_id))
            ->orderBy('name')->get(['id', 'name']);
        $search = trim($this->productSearch);
        $normalizedSearch = app(PosProductSearch::class)->normalize($search);
        $searchWords = array_slice(array_filter(explode(' ', $normalizedSearch)), 0, 8);
        $productQuery = Product::withoutGlobalScopes()->where('tenant_id', $tenantId)->whereNull('deleted_at');
        if ($normalizedSearch !== '') {
            $productQuery->where(function ($query) use ($searchWords, $normalizedSearch, $tenantId): void {
                $query->where(function ($nameQuery) use ($searchWords): void {
                    foreach ($searchWords as $word) {
                        $nameQuery->where(function ($wordQuery) use ($word): void {
                            $wordQuery->where('search_name', 'like', '%'.$word.'%')
                                ->orWhere('name', 'like', '%'.$word.'%');
                        });
                    }
                })
                    ->orWhere('product_number', 'like', '%'.$normalizedSearch.'%')
                    ->orWhereHas('barcodes', fn ($barcodeQuery) => $barcodeQuery
                        ->where('tenant_id', $tenantId)->where('barcode', 'like', '%'.$normalizedSearch.'%'));
            });
        }
        $products = $productQuery->with(['branchProducts' => fn ($query) => $query
            ->where('tenant_id', $tenantId)
            ->when($this->branchId, fn ($branchQuery) => $branchQuery->where('branch_id', $this->branchId))])
            ->orderBy('name')->limit($search === '' ? 30 : 50)->get(['id', 'name', 'product_number', 'cost_price']);
        $selectedProductIds = collect($this->lines)->pluck('product_id')->filter()->map(fn (string|int $id): int => (int) $id)->unique();
        $lineProducts = $selectedProductIds->isEmpty() ? collect() : Product::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)->whereNull('deleted_at')->whereIn('id', $selectedProductIds)
            ->with(['branchProducts' => fn ($query) => $query->where('tenant_id', $tenantId)->when($this->branchId, fn ($branchQuery) => $branchQuery->where('branch_id', $this->branchId))])
            ->get(['id', 'name', 'product_number', 'cost_price']);
        $lineOptions = $products->concat($lineProducts)->unique('id')->values();
        $historySearch = trim($this->historySearch);
        $voucherHistory = StockVoucher::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('branch_id', $branches->modelKeys())
            ->when($this->historyBranchId, fn (Builder $query) => $query->where('branch_id', $this->historyBranchId))
            ->when($this->historyType, fn (Builder $query) => $query->where('type', $this->historyType))
            ->when($this->historyDateFrom, fn (Builder $query) => $query->whereDate('created_at', '>=', $this->historyDateFrom))
            ->when($this->historyDateTo, fn (Builder $query) => $query->whereDate('created_at', '<=', $this->historyDateTo))
            ->when($historySearch !== '', function (Builder $query) use ($historySearch): void {
                $query->where(function (Builder $searchQuery) use ($historySearch): void {
                    $searchQuery->where('voucher_number', 'like', '%'.$historySearch.'%')
                        ->orWhereHas('items.product', function (Builder $productQuery) use ($historySearch): void {
                            $productQuery->where('name', 'like', '%'.$historySearch.'%')
                                ->orWhere('product_number', 'like', '%'.$historySearch.'%');
                        });
                });
            })
            ->with([
                'branch:id,name',
                'items:id,stock_voucher_id,product_id,quantity',
                'items.product:id,name,product_number',
            ])
            ->latest('id')
            ->paginate(15, pageName: 'stock-voucher-history');

        return $this->view(compact('branches', 'products', 'lineOptions', 'voucherHistory'))->layout('layouts::tenant');
    }
};
?>

@php
    $selectedLineCount = collect($lines)->filter(fn ($line): bool => filled($line['product_id'] ?? null))->count();
    $totalLineQuantity = collect($lines)->filter(fn ($line): bool => filled($line['product_id'] ?? null))->sum(fn ($line): float => (float) ($line['quantity'] ?? 0));
    $estimatedTotalCost = collect($lines)->filter(fn ($line): bool => filled($line['product_id'] ?? null))->sum(fn ($line): float => (float) ($line['quantity'] ?? 0) * (float) ($line['unit_cost'] ?? 0));
@endphp

<flux:main dir="rtl" class="space-y-4 bg-wp-bg" x-data="stockVoucherKeyboard" x-on:keydown.window="handleKey($event)">
    <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-wp-navy px-4 py-3 text-white shadow">
        <div class="flex items-center gap-3">
            <div class="flex size-10 items-center justify-center rounded-lg bg-white/10 text-xl">📦</div>
            <div>
                <h1 class="text-lg font-black leading-tight">سند إدخال وإخراج بضاعة</h1>
                <p class="mt-0.5 text-xs text-slate-300">اختر الصنف، أدخل الكمية والتكلفة، ثم احفظ السند.</p>
            </div>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <button type="button" wire:click="$set('showHistoryModal', true)" aria-keyshortcuts="F7" class="inline-flex items-center gap-1.5 rounded-lg border border-white/20 bg-white/10 px-3 py-2 text-sm font-bold text-white transition hover:bg-white/20">سجل السندات <kbd class="wp-kbd">F7</kbd></button>
            <a href="{{ route('tenant.stock-movements') }}" wire:navigate class="inline-flex items-center rounded-lg border border-white/20 bg-white/10 px-3 py-2 text-sm font-bold text-white transition hover:bg-white/20">سجل حركات المخزون</a>
        </div>
    </div>

    @if ($successMessage)<div role="status" class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-bold text-emerald-800">{{ $successMessage }}</div>@endif
    @if ($errorMessage)<div role="alert" class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm font-bold text-rose-800">{{ $errorMessage }}</div>@endif

    <div id="stock-voucher-form" x-data x-on:stock-voucher-editing.window="$el.scrollIntoView({ behavior: 'smooth', block: 'start' })" class="space-y-4 rounded-lg border border-wp-border bg-white p-4 shadow-sm dark:border-slate-700 dark:bg-slate-900">
        @if ($editingVoucherId)
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-wp-primary/40 bg-wp-primary-soft px-3 py-2 dark:border-indigo-900 dark:bg-indigo-950/40">
                <p class="text-sm font-black text-wp-navy dark:text-white">تعديل سند سابق: <span dir="ltr" class="font-mono">{{ $editingVoucherNumber }}</span> <span class="text-xs font-semibold text-wp-primary dark:text-indigo-200">— سيُعكس الأثر القديم ثم يُحفظ التعديل.</span></p>
                <button type="button" wire:click="cancelEditing" class="rounded-lg border border-wp-primary/40 bg-white px-3 py-1.5 text-xs font-black text-wp-primary transition hover:bg-wp-primary-soft dark:border-indigo-800 dark:bg-slate-900 dark:text-indigo-200">إلغاء التعديل</button>
            </div>
        @endif

        <section class="flex flex-wrap items-end gap-3">
            <div class="w-full sm:w-56"><flux:select id="stock-voucher-type" label="نوع السند (F8)" wire:model.live="type" aria-keyshortcuts="F8"><option value="in">إدخال بضاعة</option><option value="out">إخراج بضاعة</option></flux:select></div>
            @if (!auth()->user()->isTenantOwner() && !auth()->user()->isSaaSAdmin())
                <div class="w-full sm:w-56"><flux:select label="الفرع / المخزن" wire:model="branchId" :disabled="$editingVoucherId !== null"><option value="">اختر الفرع</option>@foreach ($branches as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach</flux:select></div>
            @endif
            <div class="ms-auto flex flex-wrap gap-2 text-sm">
                <div class="rounded-lg border border-wp-border bg-slate-50 px-3 py-2 dark:border-slate-700 dark:bg-slate-800"><span class="text-xs font-bold text-slate-500">الأصناف</span> <span class="ms-1 font-black tabular-nums text-slate-900 dark:text-white">{{ $selectedLineCount }}</span></div>
                <div class="rounded-lg border border-wp-border bg-slate-50 px-3 py-2 dark:border-slate-700 dark:bg-slate-800"><span class="text-xs font-bold text-slate-500">الكميات</span> <span class="ms-1 font-mono font-black tabular-nums text-slate-900 dark:text-white">{{ number_format($totalLineQuantity, 3) }}</span></div>
                <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 dark:border-emerald-900 dark:bg-emerald-950/40"><span class="text-xs font-bold text-emerald-700 dark:text-emerald-300">إجمالي التكلفة</span> <span class="ms-1 font-mono font-black tabular-nums text-emerald-900 dark:text-white">{{ number_format($estimatedTotalCost, 2) }}</span></div>
            </div>
        </section>

        <section class="rounded-lg border border-wp-primary/30 bg-wp-primary-soft/40 p-3 dark:border-indigo-900 dark:bg-indigo-950/20" x-data="{ productSearchOpen: false }" x-on:stock-voucher-product-selected.window="productSearchOpen = false" x-on:stock-voucher-focus-product-search.window="$nextTick(() => $refs.productSearch?.focus())" x-on:stock-voucher-focus-quantity.window="$nextTick(() => $refs.quantity?.focus())" x-on:focusout="if (!$el.contains($event.relatedTarget)) productSearchOpen = false" x-on:click.outside="productSearchOpen = false" x-on:keydown.escape.stop="productSearchOpen = false">
            <h2 class="mb-2 flex items-center gap-2 text-sm font-black text-slate-900 dark:text-white"><span class="flex size-5 items-center justify-center rounded-full bg-wp-primary text-[11px] text-white">1</span> إضافة صنف</h2>
            <div class="grid items-end gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(0,1fr)_8rem_9rem_8rem_auto]">
                <div class="relative sm:col-span-2 lg:col-span-1">
                    <label for="stock-voucher-product-search" class="mb-1 block text-xs font-bold text-slate-600 dark:text-slate-300">الصنف / الباركود <kbd class="wp-kbd">F9</kbd></label>
                    <input id="stock-voucher-product-search" x-ref="productSearch" data-stock-voucher-product-search aria-keyshortcuts="F9" type="text" wire:model.live.debounce.120ms="productSearch" maxlength="120" autocomplete="off" x-on:input="productSearchOpen = true" x-on:focus="productSearchOpen = true" x-on:keydown.arrow-down.prevent="$nextTick(() => $el.parentElement.querySelector('[data-stock-voucher-product-result]')?.focus())" x-on:keydown.enter.prevent="$wire.selectProductByBarcode($el.value).then((selected) => { if (!selected) $nextTick(() => $el.closest('section')?.querySelector('[data-stock-voucher-product-result]')?.click()) })" placeholder="اسم الصنف أو رقمه أو امسح الباركود..." class="h-10 w-full rounded-lg border border-wp-border bg-white px-3 text-sm font-bold text-slate-900 outline-none transition focus:border-wp-primary focus:ring-2 focus:ring-wp-primary/20 dark:border-slate-700 dark:bg-slate-800 dark:text-white" />
                    @if (trim($productSearch) !== '' && ! $selectedProductId)
                        <div x-cloak x-show="productSearchOpen" class="absolute right-0 top-full z-50 mt-1 w-full min-w-[28rem] overflow-hidden rounded-lg border border-wp-primary/40 bg-white shadow-2xl dark:border-slate-700 dark:bg-slate-900">
                            @if ($products->isNotEmpty())
                                <div class="max-h-80 overflow-auto">
                                    <table class="w-full text-right text-sm">
                                        <thead data-wp-table-head class="sticky top-0 text-xs text-white bg-wp-navy font-bold"><tr><th class="p-2">رقم الصنف</th><th class="p-2">اسم الصنف</th><th class="p-2 text-center">التكلفة</th><th class="p-2 text-center">المخزون</th></tr></thead>
                                        <tbody>
                                            @foreach ($products as $product)
                                                @php $stock = (float) ($product->branchProducts->first()?->stock_quantity ?? 0); @endphp
                                                <tr wire:key="stock-voucher-search-{{ $product->id }}" class="border-t border-slate-100 dark:border-slate-800">
                                                    <td colspan="4" class="p-0"><button type="button" data-stock-voucher-product-result wire:click="selectProduct({{ $product->id }})" wire:loading.attr="disabled" wire:target="selectProduct({{ $product->id }})" class="grid w-full grid-cols-[1fr_2fr_1fr_1fr] items-center gap-2 px-3 py-2 text-right transition hover:bg-wp-primary-soft focus:bg-wp-primary-soft focus:outline-none dark:hover:bg-indigo-950 dark:focus:bg-indigo-950">
                                                        <span class="font-mono text-xs">{{ $product->product_number ?: '#'.$product->id }}</span><span class="font-bold">{{ $product->name }}</span><span class="text-center font-mono">{{ number_format((float) $product->cost_price, 2) }}</span><span class="text-center font-mono tabular-nums">{{ number_format($stock, 3) }}</span>
                                                    </button></td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @else
                                <p role="status" class="p-4 text-center text-sm font-semibold text-slate-500">لا توجد أصناف مطابقة للبحث.</p>
                            @endif
                        </div>
                    @endif
                </div>
                <div><label for="voucher-selected-quantity" class="mb-1 block text-xs font-bold text-slate-600 dark:text-slate-300">الكمية</label><input id="voucher-selected-quantity" x-ref="quantity" type="number" min="0.001" step="0.001" inputmode="decimal" wire:model.live.debounce.200ms="selectedQuantity" x-on:focus="$event.target.select()" x-on:keydown.enter.prevent="$refs.unitCost?.focus(); $refs.unitCost?.select()" class="h-10 w-full rounded-lg border border-wp-border bg-white px-2 text-center font-mono text-sm font-black tabular-nums outline-none focus:border-wp-primary dark:border-slate-700 dark:bg-slate-800 dark:text-white" />@error('selectedQuantity')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror</div>
                <div><label for="voucher-selected-cost" class="mb-1 block text-xs font-bold text-slate-600 dark:text-slate-300">تكلفة الوحدة</label><input id="voucher-selected-cost" x-ref="unitCost" type="number" min="0" step="0.01" inputmode="decimal" wire:model.live.debounce.200ms="selectedUnitCost" x-on:focus="$event.target.select()" x-on:keydown.enter.prevent="$wire.addSelectedProduct()" class="h-10 w-full rounded-lg border border-amber-200 bg-amber-50 px-2 text-center font-mono text-sm font-black tabular-nums text-amber-900 outline-none focus:border-amber-500 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-100" />@error('selectedUnitCost')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror</div>
                <div><span class="mb-1 block text-xs font-bold text-slate-600 dark:text-slate-300">الإجمالي</span><div class="flex h-10 items-center justify-center rounded-lg border border-wp-border bg-slate-50 font-mono text-sm font-black tabular-nums text-slate-900 dark:border-slate-700 dark:bg-slate-800 dark:text-white">{{ number_format(max(0, $selectedQuantity * $selectedUnitCost), 2) }}</div></div>
                <button type="button" wire:click="addSelectedProduct" wire:loading.attr="disabled" wire:target="addSelectedProduct" @disabled(!$selectedProductId) class="h-10 rounded-lg bg-wp-primary px-5 text-sm font-black text-white shadow-sm transition hover:bg-wp-primary-hover disabled:cursor-not-allowed disabled:opacity-40">+ إضافة</button>
            </div>
            @if ($selectedProductId)
                <p role="status" class="mt-2 text-xs font-bold text-wp-primary dark:text-indigo-300">الصنف المختار: «{{ $selectedProductName }}» — المتوفر بالفرع: <span class="font-mono tabular-nums">{{ number_format($selectedStock, 3) }}</span></p>
            @else
                <p class="mt-2 text-xs text-slate-500">ابحث عن الصنف واضغط Enter لاختياره، ثم أدخل الكمية والتكلفة.</p>
            @endif
        </section>

        <section class="space-y-2">
            <div class="flex flex-wrap items-center justify-between gap-2"><h2 class="flex items-center gap-2 text-sm font-black text-slate-900 dark:text-white"><span class="flex size-5 items-center justify-center rounded-full bg-wp-primary text-[11px] text-white">2</span> أصناف السند <span class="text-xs font-semibold text-slate-500">— يمكنك تعديل الكمية والتكلفة مباشرة</span></h2><button type="button" wire:click="addLine" class="rounded-lg border border-wp-primary/40 bg-wp-primary-soft px-3 py-1.5 text-xs font-black text-wp-primary transition hover:bg-wp-primary-soft dark:border-indigo-900 dark:bg-indigo-950 dark:text-indigo-200">+ إضافة سطر</button></div>
            <div class="overflow-x-auto rounded-lg border border-wp-border dark:border-slate-700">
                <table class="w-full min-w-[760px] text-right text-sm">
                    <thead data-wp-table-head class="text-white bg-wp-navy text-xs font-bold"><tr><th class="w-12 px-2 py-1.5 text-center">#</th><th class="min-w-64 px-2 py-1.5">الصنف</th><th class="w-36 px-2 py-1.5 text-center">الكمية</th><th class="w-40 px-2 py-1.5 text-center">تكلفة الوحدة</th><th class="w-40 px-2 py-1.5 text-center">إجمالي التكلفة</th><th class="w-20 px-2 py-1.5 text-center">حذف</th></tr></thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        @foreach ($lines as $index => $line)
                            @php
                                $lineProduct = $lineOptions->firstWhere('id', (int) ($line['product_id'] ?? 0));
                                $lineTotal = (float) ($line['quantity'] ?? 0) * (float) ($line['unit_cost'] ?? 0);
                            @endphp
                            <tr wire:key="voucher-line-{{ $index }}" data-voucher-line="{{ $index }}" class="bg-white transition hover:bg-wp-primary-soft/50 dark:bg-slate-900 dark:hover:bg-slate-800/70">
                                <td class="px-2 py-1.5 text-center font-mono text-xs font-black text-slate-400">{{ $index + 1 }}</td>
                                <td class="min-w-64 px-2 py-1.5">
                                    <select data-voucher-line-field data-col="0" aria-label="صنف السطر {{ $index + 1 }}" wire:change="selectLineProduct({{ $index }}, $event.target.value)" class="w-full rounded-lg border border-wp-border bg-white px-3 py-1.5 text-sm font-bold text-slate-800 outline-none focus:border-wp-primary dark:border-slate-700 dark:bg-slate-800 dark:text-white"><option value="">اختر الصنف</option>@foreach ($lineOptions as $product)<option value="{{ $product->id }}" @selected((int) ($line['product_id'] ?? 0) === $product->id)>{{ $product->product_number ? $product->product_number.' — ' : '' }}{{ $product->name }}</option>@endforeach</select>
                                    @if ($lineProduct)<div class="mt-1.5 flex flex-wrap gap-x-3 text-xs font-semibold text-slate-500"><span>رقم: {{ $lineProduct->product_number ?: '#'.$lineProduct->id }}</span><span>المتوفر: {{ number_format((float) ($lineProduct->branchProducts->first()?->stock_quantity ?? 0), 3) }}</span></div>@endif
                                    @error('lines.'.$index.'.product_id')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
                                </td>
                                <td class="px-2 py-1.5 text-center"><input data-voucher-line-field data-col="1" aria-label="كمية السطر {{ $index + 1 }}" wire:model.live.debounce.250ms="lines.{{ $index }}.quantity" type="number" min="0.001" step="0.001" inputmode="decimal" class="w-full rounded-lg border border-wp-border bg-white px-2 py-1.5 text-center font-mono font-black tabular-nums outline-none focus:border-wp-primary dark:border-slate-700 dark:bg-slate-800 dark:text-white">@error('lines.'.$index.'.quantity')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror</td>
                                <td class="px-2 py-1.5 text-center"><input data-voucher-line-field data-col="2" wire:model.live.debounce.250ms="lines.{{ $index }}.unit_cost" type="number" min="0" step="0.01" inputmode="decimal" aria-label="تكلفة الوحدة للصنف {{ $index + 1 }}" class="w-full rounded-lg border border-amber-200 bg-amber-50 px-2 py-1.5 text-center font-mono font-black tabular-nums text-amber-900 outline-none focus:border-amber-500 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-100">@error('lines.'.$index.'.unit_cost')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror</td>
                                <td class="px-2 py-1.5 text-center font-mono font-black tabular-nums text-slate-900 dark:text-white">{{ number_format($lineTotal, 2) }}</td>
                                <td class="px-2 py-1.5 text-center"><button type="button" data-voucher-line-remove wire:click="removeLine({{ $index }})" aria-keyshortcuts="Control+Delete" aria-label="حذف السطر {{ $index + 1 }}" class="rounded-lg bg-rose-50 px-2.5 py-1 text-sm font-black text-rose-700 transition hover:bg-rose-100 dark:bg-rose-950/50 dark:text-rose-300">×</button></td>
                            </tr>
                        @endforeach
                        @if ($selectedLineCount === 0)<tr><td colspan="6" class="p-6 text-center text-sm font-semibold text-slate-400">لم تتم إضافة أصناف بعد. اختر صنفاً من نتائج البحث أعلاه.</td></tr>@endif
                    </tbody>
                    <tfoot data-wp-table-foot class="border-t-2 border-wp-primary/40 bg-wp-primary-soft font-black text-wp-navy dark:border-slate-700 dark:bg-slate-800 dark:text-white"><tr><td colspan="2" class="p-3">الإجمالي</td><td class="px-2 py-1.5 text-center font-mono tabular-nums">{{ number_format($totalLineQuantity, 3) }}</td><td></td><td class="px-2 py-1.5 text-center font-mono tabular-nums">{{ number_format($estimatedTotalCost, 2) }}</td><td></td></tr></tfoot>
                </table>
            </div>
            @error('lines')<p class="text-sm font-bold text-rose-600">{{ $message }}</p>@enderror
        </section>

        <section class="space-y-2 border-t border-slate-100 pt-3 dark:border-slate-800">
            <h2 class="flex items-center gap-2 text-sm font-black text-slate-900 dark:text-white"><span class="flex size-5 items-center justify-center rounded-full bg-wp-primary text-[11px] text-white">3</span> الحفظ</h2>
            <div class="grid gap-3 md:grid-cols-[minmax(0,1fr)_auto] md:items-end">
            <flux:textarea id="stock-voucher-notes" rows="2" label="سبب السند أو ملاحظات (F4)" wire:model="notes" placeholder="مثال: بضاعة وصلت دون فاتورة / تلف / استعمال داخلي" />
            <div class="flex gap-2">
                @if ($editingVoucherId)
                    <flux:button variant="ghost" wire:click="newVoucher" aria-keyshortcuts="Shift+F2">إلغاء التعديل <kbd class="wp-kbd">Shift+F2</kbd></flux:button>
                @endif
                <flux:button variant="primary" data-wp-save wire:click="save" wire:loading.attr="disabled" wire:target="save" aria-keyshortcuts="F3">{{ $editingVoucherId ? 'حفظ تعديل السند' : 'حفظ سند '.($type === 'in' ? 'الإدخال' : 'الإخراج') }} <kbd class="wp-kbd">F3</kbd></flux:button>
            </div>
            </div>
        </section>
    </div>

    <flux:modal wire:model="showHistoryModal" class="w-full !p-0 md:max-w-6xl">
    <section id="stock-voucher-history" data-search-nav class="overflow-hidden">
        <div class="border-b border-slate-100 p-4 dark:border-slate-800">
            <div class="flex flex-wrap items-start justify-between gap-3 pe-8">
                <div><h2 class="font-black text-slate-900 dark:text-white">سجل سندات الإدخال والإخراج</h2><p class="mt-1 text-xs text-slate-500">ابحث عن أي سند قديم، افتحه للتعديل ثم احفظه، أو احذفه لعكس أثره من المخزون.</p></div>
                <span class="rounded-lg bg-slate-100 px-3 py-1.5 text-xs font-black text-slate-700 dark:bg-slate-800 dark:text-slate-200">{{ number_format($voucherHistory->total()) }} سند</span>
            </div>
            <div class="mt-4 grid gap-3 md:grid-cols-2 xl:grid-cols-[minmax(15rem,1.5fr)_minmax(9rem,0.7fr)_minmax(10rem,0.8fr)_minmax(9rem,0.7fr)_minmax(9rem,0.7fr)_auto]">
                <label class="block"><span class="mb-1.5 block text-xs font-black text-slate-600 dark:text-slate-300">بحث</span><input type="search" data-search-input data-stock-voucher-history-search wire:model.live.debounce.300ms="historySearch" placeholder="رقم السند أو اسم/رقم الصنف..." class="w-full rounded-xl border border-wp-border bg-white px-3 py-2.5 text-sm font-semibold text-slate-800 outline-none transition focus:border-wp-primary dark:border-slate-700 dark:bg-slate-800 dark:text-white" /></label>
                <label class="block"><span class="mb-1.5 block text-xs font-black text-slate-600 dark:text-slate-300">النوع</span><select wire:model.live="historyType" class="w-full rounded-xl border border-wp-border bg-white px-3 py-2.5 text-sm font-semibold text-slate-800 outline-none focus:border-wp-primary dark:border-slate-700 dark:bg-slate-800 dark:text-white"><option value="">الكل</option><option value="in">إدخال</option><option value="out">إخراج</option></select></label>
                <label class="block"><span class="mb-1.5 block text-xs font-black text-slate-600 dark:text-slate-300">الفرع</span><select wire:model.live="historyBranchId" class="w-full rounded-xl border border-wp-border bg-white px-3 py-2.5 text-sm font-semibold text-slate-800 outline-none focus:border-wp-primary dark:border-slate-700 dark:bg-slate-800 dark:text-white"><option value="">كل الفروع المتاحة</option>@foreach ($branches as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach</select></label>
                <label class="block"><span class="mb-1.5 block text-xs font-black text-slate-600 dark:text-slate-300">من تاريخ</span><input type="date" wire:model.live="historyDateFrom" class="w-full rounded-xl border border-wp-border bg-white px-3 py-2.5 text-sm font-semibold text-slate-800 outline-none focus:border-wp-primary dark:border-slate-700 dark:bg-slate-800 dark:text-white" /></label>
                <label class="block"><span class="mb-1.5 block text-xs font-black text-slate-600 dark:text-slate-300">إلى تاريخ</span><input type="date" wire:model.live="historyDateTo" class="w-full rounded-xl border border-wp-border bg-white px-3 py-2.5 text-sm font-semibold text-slate-800 outline-none focus:border-wp-primary dark:border-slate-700 dark:bg-slate-800 dark:text-white" /></label>
                <button type="button" wire:click="clearHistoryFilters" class="self-end rounded-xl border border-wp-border bg-white px-4 py-2.5 text-sm font-black text-slate-700 transition hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200">إعادة التعيين</button>
            </div>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full min-w-[900px] text-right text-sm">
                <thead data-wp-table-head class="text-xs bg-wp-navy font-bold text-white"><tr><th class="p-3">التاريخ</th><th class="p-3">رقم السند</th><th class="p-3">النوع</th><th class="p-3">الفرع</th><th class="p-3">الأصناف</th><th class="p-3 text-center">الكمية</th><th class="p-3 text-center">الإجراءات</th></tr></thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                    @forelse ($voucherHistory as $voucher)
                        <tr data-search-option wire:key="stock-voucher-history-{{ $voucher->id }}" class="transition hover:bg-wp-primary-soft/60 dark:hover:bg-slate-800/60">
                            <td class="p-3 whitespace-nowrap font-mono text-xs tabular-nums">{{ $voucher->created_at->format('Y-m-d H:i') }}</td>
                            <td class="p-3 font-mono text-xs font-black" dir="ltr">{{ $voucher->voucher_number }}</td>
                            <td class="p-3"><span @class(['rounded-lg px-2.5 py-1 text-xs font-black', 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/50 dark:text-emerald-300' => $voucher->type === 'in', 'bg-amber-50 text-amber-700 dark:bg-amber-950/50 dark:text-amber-300' => $voucher->type === 'out'])>{{ $voucher->type === 'in' ? 'إدخال' : 'إخراج' }}</span></td>
                            <td class="p-3 font-semibold">{{ $voucher->branch?->name }}</td>
                            <td class="max-w-md p-3 font-semibold text-slate-700 dark:text-slate-200">{{ $voucher->items->map(fn ($item) => $item->product?->name)->filter()->implode('، ') }}</td>
                            <td class="p-3 text-center font-mono font-black tabular-nums">{{ number_format((float) $voucher->items->sum('quantity'), 3) }}</td>
                            <td class="p-3"><div class="flex justify-center gap-2"><button type="button" data-search-open wire:click="editVoucher({{ $voucher->id }})" wire:loading.attr="disabled" wire:target="editVoucher({{ $voucher->id }})" class="rounded-lg bg-wp-primary px-3 py-2 text-xs font-black text-white transition hover:bg-wp-primary-hover">فتح وتعديل</button><button type="button" data-search-delete aria-keyshortcuts="Delete" wire:click="deleteVoucher({{ $voucher->id }})" wire:loading.attr="disabled" wire:target="deleteVoucher({{ $voucher->id }})" wire:confirm="هل تريد حذف السند وعكس أثره من المخزون؟" class="rounded-lg bg-rose-50 px-3 py-2 text-xs font-black text-rose-700 transition hover:bg-rose-100 dark:bg-rose-950/50 dark:text-rose-300">حذف</button></div></td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="p-10 text-center text-sm font-semibold text-slate-500">لا توجد سندات مطابقة للفلاتر الحالية.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($voucherHistory->hasPages())
            <div class="border-t border-slate-100 px-4 py-3 dark:border-slate-800">{{ $voucherHistory->links(data: ['scrollTo' => '#stock-voucher-history']) }}</div>
        @endif
    </section>
    </flux:modal>

    {{-- اختصارات لوحة المفاتيح --}}
    <div data-wp-shortcuts data-stock-voucher-shortcuts class="flex flex-wrap items-center gap-x-4 gap-y-1.5 rounded-lg border border-wp-border bg-white px-3 py-2 text-xs font-semibold text-slate-600 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-300">
        <span class="inline-flex items-center gap-1.5 font-black text-wp-primary"><flux:icon.question-mark-circle class="size-4" /> اختصارات لوحة المفاتيح</span>
        <span><kbd class="wp-kbd">F9</kbd> الصنف</span>
        <span><kbd class="wp-kbd">Enter</kbd> اختيار / التالي / إضافة</span>
        <span><kbd class="wp-kbd">↑ ↓</kbd> النتائج والأسطر</span>
        <span><kbd class="wp-kbd">← →</kbd> خانات السطر</span>
        <span><kbd class="wp-kbd">Ctrl+Delete</kbd> حذف السطر</span>
        <span><kbd class="wp-kbd">F8</kbd> نوع السند</span>
        <span><kbd class="wp-kbd">F4</kbd> الملاحظات</span>
        <span><kbd class="wp-kbd">F3</kbd> حفظ</span>
        <span><kbd class="wp-kbd">Shift+F2</kbd> سند جديد</span>
        <span><kbd class="wp-kbd">F7</kbd> سجل السندات</span>
        <span><kbd class="wp-kbd">Delete</kbd> حذف السند المحدد في السجل</span>
        <span><kbd class="wp-kbd">Esc</kbd> إغلاق</span>
    </div>
</flux:main>

@script
<script>
    Alpine.data('stockVoucherKeyboard', () => ({
        /** Focuses a field and selects its text, so typing replaces it. */
        focusField(field) {
            if (!field) return;
            field.focus();
            field.scrollIntoView({ block: 'nearest' });
            if (field instanceof HTMLInputElement && !['date', 'search'].includes(field.type)) {
                try { field.select(); } catch { /* not selectable */ }
            }
        },

        lineField(row, column) {
            return row?.querySelector(`[data-voucher-line-field][data-col="${column}"]`) ?? null;
        },

        closeHistory() {
            if (this.$wire.showHistoryModal) this.$wire.set('showHistoryModal', false);
        },

        productSearch() {
            return this.$root.querySelector('[data-stock-voucher-product-search]');
        },

        handleKey(event) {
            if (event.isComposing || event.defaultPrevented) return;
            const key = event.key;
            const target = event.target instanceof HTMLElement ? event.target : null;
            const root = this.$root;
            const inHistory = Boolean(target?.closest('#stock-voucher-history'));

            if (key === 'F3' && !event.shiftKey) {
                event.preventDefault();
                this.$wire.save();
                return;
            }
            if (key === 'F2' && event.shiftKey) {
                event.preventDefault();
                this.closeHistory();
                this.$wire.newVoucher();
                return;
            }
            if (key === 'F7') {
                event.preventDefault();
                this.$wire.set('showHistoryModal', true).then(() => setTimeout(() => this.focusField(document.querySelector('[data-stock-voucher-history-search]')), 80));
                return;
            }
            if (['F4', 'F8', 'F9'].includes(key)) {
                event.preventDefault();
                this.closeHistory();
                const field = key === 'F9' ? this.productSearch()
                    : key === 'F8' ? root.querySelector('#stock-voucher-type')
                    : root.querySelector('textarea#stock-voucher-notes, #stock-voucher-notes textarea');
                setTimeout(() => this.focusField(field), 30);
                return;
            }

            // Delete in the history: removes the highlighted voucher, after the confirmation dialog.
            if (key === 'Delete' && !event.ctrlKey && inHistory) {
                const active = target.closest('[data-search-option]') ?? document.querySelector('#stock-voucher-history [data-search-option].search-result-active');
                if (active) {
                    event.preventDefault();
                    active.querySelector('[data-search-delete]')?.click();
                }
                return;
            }

            // The voucher lines: a grid of product, quantity and unit cost.
            const field = target?.closest('[data-voucher-line-field]');
            if (!field || event.altKey || event.metaKey) return;
            const row = field.closest('[data-voucher-line]');
            const column = Number(field.dataset.col);
            const rows = [...root.querySelectorAll('[data-voucher-line]')];
            const rowIndex = rows.indexOf(row);

            if (key === 'Delete' && event.ctrlKey) {
                event.preventDefault();
                const neighbour = rows[rowIndex + 1] ?? rows[rowIndex - 1];
                row.querySelector('[data-voucher-line-remove]')?.click();
                if (!neighbour) this.focusField(this.productSearch());
                return;
            }
            if (event.ctrlKey || event.shiftKey) return;

            if (key === 'ArrowDown' || key === 'ArrowUp') {
                // A product list keeps its own arrows for choosing the product.
                if (field.tagName === 'SELECT') return;
                event.preventDefault();
                this.focusField(this.lineField(rows[rowIndex + (key === 'ArrowDown' ? 1 : -1)], column));
                return;
            }
            if (key === 'ArrowLeft' || key === 'ArrowRight') {
                // Right to left: ArrowLeft moves to the next column. Number fields have no caret position, so they always move.
                const next = this.lineField(row, column + (key === 'ArrowLeft' ? 1 : -1));
                if (next && field.tagName !== 'SELECT') {
                    event.preventDefault();
                    this.focusField(next);
                }
                return;
            }
            if (key === 'Enter') {
                event.preventDefault();
                const next = this.lineField(row, column + 1) ?? this.lineField(rows[rowIndex + 1], 1);
                this.focusField(next ?? this.productSearch());
            }
        },
    }));

    $wire.on('stock-voucher-focus-product-search', () => {
        setTimeout(() => {
            const search = document.querySelector('[data-stock-voucher-product-search]');
            search?.focus();
            search?.select();
        }, 50);
    });
</script>
@endscript
