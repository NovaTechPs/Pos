<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Product;
use App\Models\TenantSetting;
use App\Services\MovingAverageCost;
use App\Services\PartyBalance;
use App\Services\DeviceRecords;
use App\Services\PdfFilename;
use App\Services\PurchaseReturnWriter;
use App\Services\SalesReturnWriter;
use App\Services\StockMovementContext;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    use \App\Concerns\ConfirmsReturnStockShortage;

    #[Locked]
    public ?int $currentReturnId = null;

    #[Locked]
    public bool $editing = false;

    /** The deleted return being restored from the bin: saving brings it back under its old number. */
    #[Locked]
    public ?int $restoringReturnId = null;

    public string $returnSearch = '';

    public bool $showReturnSearch = false;

    public string $discountType = 'fixed';

    public $discountRate = 0;

    public $taxPercent = 16;

    public $paidAmount = 0;

    public string $paymentMethod = 'cash';

    public bool $showPrint = false;

    #[Locked]
    public array $printData = [];

    /** The return saved last on this screen, after which a new one was opened. */
    public ?int $lastSavedReturnId = null;

    public string $lastSavedNumber = '';

    public string $kind = 'sale';

    public string $invoiceNumber = '';

    public string $invoiceDate = '';

    public ?int $selectedBranchId = null;

    public array $branches = [];

    public string $partySearch = '';

    public array $partyResults = [];

    public ?int $selectedPartyId = null;

    public string $selectedPartyName = '';

    public string $productSearch = '';

    /** The product number or barcode typed in its own box, like the sales invoice entry row. */
    public string $productLookup = '';

    public array $productResults = [];

    public ?int $selectedProductId = null;

    public string $selectedProductName = '';

    public float $selectedProductAvailable = 0;

    public float $selectedQuantity = 1;

    /** Free (bonus) units returned with the line: they move stock but carry no value. */
    public float $selectedBonus = 0;

    public float $selectedPrice = 0;

    public array $lines = [];

    public string $notes = '';

    public ?string $errorMessage = null;

    public ?string $successMessage = null;

    public function mount(): void
    {
        if (request()->routeIs('tenant.sales-returns')) {
            $this->kind = 'sale';
        } elseif (request()->routeIs('tenant.purchase-returns')) {
            $this->kind = 'purchase';
        }

        $this->branches = Branch::query()
            ->where('tenant_id', $this->tenantId())
            ->orderBy('name')
            ->get(['id', 'name'])
            ->toArray();
        $this->selectedBranchId = $this->branchId();
        $this->startNewReturn(false);

        $returnId = request()->integer('return');
        if ($returnId > 0) {
            $this->loadReturn($returnId);
        }

        if (request()->integer('restore') > 0) {
            $this->openDeletedReturn(request()->integer('restore'), true);
        } elseif (request()->integer('copy') > 0) {
            $this->openDeletedReturn(request()->integer('copy'), false);
        }
    }

    /**
     * Opens a deleted return from the bin as a new, unsaved return whose date can be changed. Restoring
     * keeps its number and date; copying gives it a new number and today's date. What was paid on it is
     * entered again.
     */
    public function openDeletedReturn(int $id, bool $restore): void
    {
        Gate::authorize('returns.create');
        if ($this->refusedOnDevice('استرجاع المردودات المحذوفة ونسخها من النظام المركزي.')) {
            return;
        }
        $bin = app(\App\Services\DeletedInvoiceBin::class);
        if ($this->kind === 'sale') {
            $deleted = $bin->trashedOrder(auth()->user(), $this->tenantId(), $id, 'sale_return');
            $deletedReturn = $deleted ? (object) [
                'branch_id' => $deleted->branch_id, 'party_id' => $deleted->customer_id, 'number' => $deleted->invoice_number,
                'date' => $deleted->created_at?->toDateString(), 'notes' => $deleted->notes,
                'discount_type' => $deleted->discount_type, 'discount_rate' => $deleted->discount_rate,
                'tax_amount' => abs((float) $deleted->tax_amount), 'total' => abs((float) $deleted->total),
                'lines' => $deleted->items->map(fn ($item): array => ['product_id' => (int) $item->product_id, 'quantity' => abs((float) $item->quantity),
                    'bonus' => abs((float) ($item->bonus_quantity ?? 0)), 'price' => (float) $item->unit_price, 'returned_to_stock' => (bool) ($item->returned_to_stock ?? true)])->all(),
            ] : null;
        } else {
            $deleted = $bin->deletedPurchaseReturn(auth()->user(), $this->tenantId(), $id);
            $payload = $deleted ? json_decode((string) $deleted->payload, true) : [];
            $deletedReturn = $deleted ? (object) [
                'branch_id' => $deleted->branch_id, 'party_id' => $deleted->supplier_id, 'number' => $deleted->reference_number,
                'date' => $deleted->invoice_date, 'notes' => $payload['notes'] ?? null,
                'discount_type' => $payload['discount_type'] ?? 'fixed', 'discount_rate' => $payload['discount_rate'] ?? 0,
                'tax_amount' => abs((float) ($payload['tax_amount'] ?? 0)), 'total' => abs((float) $deleted->total),
                'lines' => collect($payload['lines'] ?? [])->map(fn (array $line): array => ['product_id' => (int) $line['product_id'], 'quantity' => abs((float) $line['quantity']),
                    'bonus' => abs((float) ($line['bonus_quantity'] ?? 0)), 'price' => (float) $line['unit_cost'], 'returned_to_stock' => true])->all(),
            ] : null;
        }

        if (! $deletedReturn) {
            $this->errorMessage = 'المردود المحذوف غير موجود أو ليس ضمن نطاقك.';

            return;
        }

        $this->startNewReturn(false);
        $this->selectedBranchId = $deletedReturn->branch_id ? (int) $deletedReturn->branch_id : $this->selectedBranchId;
        $this->selectedPartyId = $deletedReturn->party_id ? (int) $deletedReturn->party_id : null;
        $this->selectedPartyName = (string) Party::query()->where('tenant_id', $this->tenantId())->whereKey($this->selectedPartyId)->value('name');
        $this->partySearch = $this->selectedPartyName;
        $this->notes = (string) ($deletedReturn->notes ?? '');
        $this->discountType = $deletedReturn->discount_type ?: 'fixed';
        $this->discountRate = (float) $deletedReturn->discount_rate;
        $net = $deletedReturn->total - $deletedReturn->tax_amount;
        $this->taxPercent = $net > 0 ? round($deletedReturn->tax_amount / $net * 100, 2) : 0;
        foreach ($deletedReturn->lines as $line) {
            $product = Product::query()->where('tenant_id', $this->tenantId())->find($line['product_id']);
            if (! $product) {
                continue;
            }
            $this->lines[] = [
                'id' => $product->id, 'name' => $product->name, 'product_number' => $product->product_number,
                'quantity' => $line['quantity'], 'bonus' => $line['bonus'], 'price' => $line['price'],
                'available' => $this->remainingQuantity($product->id, $this->selectedPartyId),
                'returned_to_stock' => $line['returned_to_stock'],
            ];
        }
        $this->restoringReturnId = $restore ? $id : null;
        if ($restore) {
            $this->invoiceNumber = (string) $deletedReturn->number;
            $this->invoiceDate = $deletedReturn->date ? Carbon::parse($deletedReturn->date)->toDateString() : now()->toDateString();
        }
        $this->successMessage = $restore
            ? 'تم فتح المردود المحذوف '.$deletedReturn->number.' للاسترجاع. غيّر التاريخ إن أردت ثم احفظه.'
            : 'تم نسخ المردود المحذوف '.$deletedReturn->number.' إلى مردود جديد. راجعه ثم احفظه.';
    }

    public function startNewReturn(bool $showMessage = true): void
    {
        $this->currentReturnId = null;
        $this->restoringReturnId = null;
        $this->editing = false;
        $this->discountType = 'fixed';
        $this->discountRate = 0;
        $this->taxPercent = $this->kind === 'sale' ? 16 : 0;
        $this->paidAmount = 0;
        $this->paymentMethod = 'cash';
        $this->showPrint = false;
        $this->resetValidation();
        $this->invoiceDate = now()->toDateString();
        $this->invoiceNumber = $this->generateInvoiceNumber();
        $this->selectedPartyId = null;
        $this->selectedPartyName = '';
        $this->partySearch = '';
        $this->partyResults = [];
        $this->productSearch = '';
        $this->productLookup = '';
        $this->productResults = [];
        $this->resetProductSelection();
        $this->lines = [];
        $this->notes = '';
        $this->errorMessage = null;
        $this->successMessage = $showMessage ? 'تم بدء فاتورة مردود جديدة.' : null;
    }

    private function generateInvoiceNumber(): string
    {
        $tenantId = $this->tenantId();

        return $this->kind === 'sale'
            ? \App\Services\SalesInvoiceNumber::next($tenantId, (int) ($this->branchId() ?? 0), true)
            : \App\Services\DocumentNumber::purchaseReturn($tenantId);
    }

    private function tenantId(): int
    {
        return (int) (session('active_tenant_id') ?? auth()->user()?->tenant_id ?? 0);
    }

    private function branchId(): ?int
    {
        $tenantId = $this->tenantId();
        $branchId = auth()->user()?->activeBranchId() ?: $this->selectedBranchId;

        $branch = Branch::query()->where('tenant_id', $tenantId)->when($branchId, fn ($query) => $query->whereKey($branchId))->first();

        return $branch?->id ? (int) $branch->id : null;
    }

    public function updatedKind(): void
    {
        $this->selectedPartyId = null;
        $this->selectedPartyName = '';
        $this->partySearch = '';
        $this->partyResults = [];
        $this->productSearch = '';
        $this->productLookup = '';
        $this->productResults = [];
        $this->resetProductSelection();
        $this->lines = [];
        $this->errorMessage = null;
        $this->successMessage = null;
        $this->startNewReturn(false);
    }

    public function toggleReturnSearch(): void
    {
        $this->showReturnSearch = ! $this->showReturnSearch;
    }

    public function updatedSelectedBranchId(): void
    {
        $this->selectedBranchId = $this->branchId();

        $this->productSearch = '';

        $this->productLookup = '';
        $this->productResults = [];
        $this->resetProductSelection();
        $this->lines = [];
        $this->errorMessage = null;
    }

    public function updatedPartySearch(): void
    {
        if ($this->selectedPartyId && trim($this->partySearch) === $this->selectedPartyName) {
            return;
        }

        $this->selectedPartyId = null;
        $this->selectedPartyName = '';
        $this->resetProductSelection();
        $this->lines = [];
        $this->productResults = [];

        $search = trim($this->partySearch);
        if ($search === '') {
            $this->partyResults = [];

            return;
        }

        $types = ['customer', 'supplier', 'both'];
        $this->partyResults = Party::query()->where('tenant_id', $this->tenantId())->whereIn('type', $types)
            ->where('is_active', true)->where(function ($query) use ($search): void {
                $query->whereLike('name', "%{$search}%")->orWhereLike('phone', "%{$search}%");
            })->orderBy('name')->limit(10)->get(['id', 'name', 'phone', 'current_balance'])->toArray();
    }

    public function selectParty(int $partyId): void
    {
        $types = ['customer', 'supplier', 'both'];
        $party = Party::query()->where('tenant_id', $this->tenantId())->whereIn('type', $types)
            ->where('is_active', true)->find($partyId);

        if (! $party) {
            $this->errorMessage = 'الزبون أو المورد المحدد غير صالح.';

            return;
        }

        $this->selectedPartyId = (int) $party->id;
        $this->selectedPartyName = $party->name;
        $this->partySearch = $party->name;
        $this->partyResults = [];
        $this->productSearch = '';
        $this->productLookup = '';
        $this->productResults = [];
        $this->resetProductSelection();
        $this->lines = [];
        $this->errorMessage = null;
    }

    public function selectFirstParty(): void
    {
        $this->updatedPartySearch();
        $party = $this->partyResults[0] ?? null;

        if ($party) {
            $this->selectParty((int) $party['id']);
        }
    }

    public function clearParty(): void
    {
        $this->selectedPartyId = null;
        $this->selectedPartyName = '';
        $this->partySearch = '';
        $this->partyResults = [];
        $this->productSearch = '';
        $this->productLookup = '';
        $this->productResults = [];
        $this->resetProductSelection();
        $this->lines = [];
    }

    public function updatedProductSearch(): void
    {
        if ($this->selectedProductId && trim($this->productSearch) !== $this->selectedProductName) {
            $this->resetProductSelection();
            $this->productLookup = '';
        }

        $this->searchProducts();
    }

    public function searchProducts(): void
    {
        $this->productResults = [];
        if (! $this->selectedPartyId || trim($this->productSearch) === '' || $this->selectedProductId) {
            $this->productResults = [];

            return;
        }

        $tenantId = $this->tenantId();
        $branchId = $this->branchId();
        $search = trim($this->productSearch);
        $this->productResults = Product::query()->where('tenant_id', $tenantId)
            ->whereHas('branchProducts', fn ($query) => $query->where('branch_id', $branchId))
            ->where(function ($query) use ($search): void {
                $query->whereLike('name', "%{$search}%")
                    ->orWhereLike('product_number', "%{$search}%")
                    ->orWhereHas('barcodes', fn ($barcodeQuery) => $barcodeQuery->whereLike('barcode', "{$search}%"));
            })->with(['branchProducts' => fn ($query) => $query->where('branch_id', $branchId)])
            ->orderBy('name')->limit(40)->get()->map(function (Product $product): array {
                $stock = $product->branchProducts->first();
                $available = $this->remainingQuantity((int) $product->id, $this->selectedPartyId);
                if ($this->kind === 'purchase') {
                    $available = min($available, (float) ($stock?->stock_quantity ?? 0) + $this->savedPurchaseQuantity((int) $product->id));
                }

                return [
                    'id' => (int) $product->id,
                    'name' => $product->name,
                    'product_number' => $product->product_number,
                    'stock' => (float) ($stock?->stock_quantity ?? 0),
                    'available' => $available,
                    'product' => $product,
                ];
            })->filter(fn (array $product): bool => $product['available'] > 0)
            ->take(12)
            // The price the line would get (the party's last price), shown in the results like the invoice search.
            ->map(fn (array $product): array => array_merge(\Illuminate\Support\Arr::except($product, 'product'), [
                'price' => $this->latestPrice($product['id'], (int) $this->selectedPartyId, $product['product']),
            ]))
            ->values()
            ->all();
    }

    /**
     * The number/barcode box: Enter picks the product whose barcode or product number matches exactly,
     * then moves on to its quantity, like the sales invoice entry row.
     */
    public function selectProductByCode(): void
    {
        $code = trim(strtr(trim($this->productLookup), array_combine(mb_str_split('٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹'), str_split('01234567890123456789'))));
        if ($code === '') {
            return;
        }
        $productId = Product::query()->where('tenant_id', $this->tenantId())
            ->whereHas('branchProducts', fn ($query) => $query->where('branch_id', $this->branchId()))
            ->where(fn ($query) => $query->where('product_number', $code)
                ->orWhereHas('barcodes', fn ($barcodes) => $barcodes->where('tenant_id', $this->tenantId())->where('barcode', $code)))
            ->value('id');
        if (! $productId) {
            $this->errorMessage = 'لا يوجد صنف بهذا الرقم أو الباركود في هذا الفرع.';

            return;
        }

        $this->selectProduct((int) $productId);
    }

    public function addFirstProduct(): void
    {
        $barcode = trim($this->productSearch);

        if ($barcode !== '') {
            $exactBarcodeProduct = Product::query()
                ->where('tenant_id', $this->tenantId())
                ->whereHas('barcodes', fn ($query) => $query->where('tenant_id', $this->tenantId())->where('barcode', $barcode))
                ->whereHas('branchProducts', fn ($query) => $query->where('branch_id', $this->branchId()))
                ->value('id');

            if ($exactBarcodeProduct) {
                $this->addProduct((int) $exactBarcodeProduct);

                return;
            }
        }

        $this->searchProducts();
        $product = $this->productResults[0] ?? null;

        if ($product && count($this->productResults) === 1) {
            $this->addProduct((int) $product['id']);
        }
    }

    public function selectProduct(int $productId): void
    {
        $this->errorMessage = null;
        if (! $this->selectedPartyId) {
            $this->errorMessage = 'اختر الزبون أو المورد أولاً.';

            return;
        }

        $product = Product::query()->where('tenant_id', $this->tenantId())->whereKey($productId)->first();
        $branchProduct = BranchProduct::query()->where('tenant_id', $this->tenantId())
            ->where('branch_id', $this->branchId())->where('product_id', $productId)->first();
        if (! $product || ! $branchProduct) {
            $this->errorMessage = 'الصنف غير مرتبط بالفرع الحالي.';

            return;
        }

        $available = $this->remainingQuantity($productId, $this->selectedPartyId);
        if ($this->kind === 'purchase') {
            $available = min($available, (float) $branchProduct->stock_quantity + $this->savedPurchaseQuantity($productId));
        }
        if ($available <= 0) {
            $this->errorMessage = 'لا توجد كمية متاحة للإرجاع لهذا الصنف مع هذا الطرف.';

            return;
        }

        $this->selectedProductId = $productId;
        $this->selectedProductName = $product->name;
        $this->selectedProductAvailable = $available;
        $this->selectedQuantity = 1;
        $this->selectedPrice = $this->latestPrice($productId, $this->selectedPartyId, $product);
        $this->productSearch = $product->name;
        $this->productLookup = (string) ($product->product_number ?? '');
        $this->productResults = [];
        $this->dispatch('return-product-selected');
    }

    public function addSelectedProduct(): void
    {
        if (! $this->selectedProductId) {
            $this->errorMessage = 'اختر صنفاً من نتائج البحث أولاً.';

            return;
        }

        $this->addProduct($this->selectedProductId, $this->selectedQuantity, $this->selectedPrice, $this->selectedBonus);
    }

    /**
     * Stores moving over from another program return goods whose invoices were never entered here,
     * so the limit of what the party bought or sold before is lifted while the setting is on.
     */
    private function remainingQuantity(int $productId, int $partyId): float
    {
        // A device holds only part of the customer's history, so the limit is not checked there.
        if (TenantSetting::getBool($this->tenantId(), 'returns_without_history') || app(DeviceRecords::class)->enabled()) {
            return 99999999.0;
        }

        if ($this->kind === 'sale') {
            $sold = (float) DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->where('orders.tenant_id', $this->tenantId())->where('orders.customer_id', $partyId)
                ->whereIn('orders.type', ['pos', 'wholesale', 'online'])->where('orders.status', 'completed')
                ->whereNull('orders.deleted_at')->where('order_items.product_id', $productId)->sum(DB::raw('order_items.quantity + order_items.bonus_quantity'));
            $returned = (float) DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->where('orders.tenant_id', $this->tenantId())->where('orders.customer_id', $partyId)
                ->where('orders.type', 'return')->whereNull('orders.deleted_at')
                ->when($this->currentReturnId, fn ($query) => $query->where('orders.id', '!=', $this->currentReturnId))
                ->where('order_items.product_id', $productId)->sum(DB::raw('ABS(order_items.quantity) + ABS(order_items.bonus_quantity)'));

            return max(0, $sold - $returned);
        }

        $purchased = (float) DB::table('purchase_items')->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->where('purchases.tenant_id', $this->tenantId())->where('purchases.supplier_id', $partyId)
            ->whereNull('purchases.deleted_at')->where('purchase_items.product_id', $productId)->sum(DB::raw('purchase_items.quantity + purchase_items.bonus_quantity'));
        $returned = (float) DB::table('purchase_return_items')->join('purchase_returns', 'purchase_returns.id', '=', 'purchase_return_items.purchase_return_id')
            ->where('purchase_returns.tenant_id', $this->tenantId())->where('purchase_returns.supplier_id', $partyId)
            ->when($this->currentReturnId, fn ($query) => $query->where('purchase_returns.id', '!=', $this->currentReturnId))
            ->where('purchase_return_items.product_id', $productId)->sum(DB::raw('purchase_return_items.quantity + purchase_return_items.bonus_quantity'));

        return max(0, $purchased - $returned);
    }

    private function latestPrice(int $productId, int $partyId, Product $product): float
    {
        if ($this->kind === 'sale') {
            $last = DB::table('order_items as oi')->join('orders as o', 'o.id', '=', 'oi.order_id')
                ->where('o.tenant_id', $this->tenantId())->where('o.customer_id', $partyId)
                ->whereIn('o.type', ['pos', 'wholesale', 'online'])->where('o.status', 'completed')
                ->whereNull('o.deleted_at')->where('oi.product_id', $productId)
                ->orderByDesc('o.created_at')->orderByDesc('oi.id')
                ->first(['oi.quantity', 'oi.total_price', 'o.subtotal', 'o.discount']);

            if ($last && abs((float) $last->quantity) > 0.000001) {
                $discountFactor = (float) $last->subtotal > 0
                    ? max(0, (float) $last->subtotal - (float) $last->discount) / (float) $last->subtotal
                    : 1;

                return round(abs((float) $last->total_price / (float) $last->quantity) * $discountFactor, 2);
            }

            $branchProduct = BranchProduct::query()->where('tenant_id', $this->tenantId())
                ->where('branch_id', $this->branchId())->where('product_id', $productId)->first();

            // A customer with no invoice for the product is priced at wholesale, or retail when no wholesale price is set.
            return (float) $branchProduct?->wholesale_price > 0 ? (float) $branchProduct->wholesale_price : (float) ($branchProduct?->retail_price ?? 0);
        }

        $lastCost = DB::table('purchase_items as pi')->join('purchases as p', 'p.id', '=', 'pi.purchase_id')
            ->where('p.tenant_id', $this->tenantId())->where('p.supplier_id', $partyId)
            ->whereNull('p.deleted_at')->where('pi.product_id', $productId)
            ->orderByDesc('p.created_at')->orderByDesc('pi.id')->value(DB::raw('pi.subtotal / NULLIF(pi.quantity, 0)'));

        return $lastCost !== null ? round((float) $lastCost, 2) : (float) $product->cost_price;
    }

    public function addProduct(int $productId, ?float $quantity = null, ?float $price = null, ?float $bonus = null): void
    {
        $this->errorMessage = null;
        $tenantId = $this->tenantId();
        $branchId = $this->branchId();

        if (! $this->selectedPartyId || ! $branchId) {
            $this->errorMessage = 'اختر الزبون أو المورد وحدد الفرع أولاً.';

            return;
        }

        $product = Product::query()->where('tenant_id', $tenantId)->whereKey($productId)->first();
        $branchProduct = BranchProduct::query()->where('tenant_id', $tenantId)->where('branch_id', $branchId)
            ->where('product_id', $productId)->first();
        if (! $product || ! $branchProduct) {
            $this->errorMessage = 'الصنف غير مرتبط بالفرع الحالي.';

            return;
        }

        $available = $this->remainingQuantity($productId, $this->selectedPartyId);
        if ($this->kind === 'purchase') {
            $available = min($available, (float) $branchProduct->stock_quantity + $this->savedPurchaseQuantity($productId));
        }
        if ($available <= 0) {
            $this->errorMessage = 'لا توجد كمية متاحة للإرجاع لهذا الصنف مع هذا الطرف.';

            return;
        }

        $quantity ??= 1;
        $price ??= $this->latestPrice($productId, $this->selectedPartyId, $product);
        $bonus = round(max(0, (float) ($bonus ?? 0)), 2);
        if (! is_finite($quantity) || $quantity <= 0 || ! is_finite($price) || $price < 0 || ! is_finite($bonus)) {
            $this->errorMessage = 'أدخل كمية وسعراً صالحين للصنف.';

            return;
        }
        if ($quantity + $bonus > $available + 0.00001) {
            $this->errorMessage = 'الكمية مع البونص أكبر من الكمية المتاحة للإرجاع.';

            return;
        }

        $lineIndex = collect($this->lines)->search(fn (array $line): bool => (int) $line['id'] === $productId);
        if ($lineIndex !== false) {
            if ((float) $this->lines[$lineIndex]['quantity'] + (float) ($this->lines[$lineIndex]['bonus'] ?? 0) + $quantity + $bonus > $available + 0.00001) {
                $this->errorMessage = 'الكمية المطلوب إرجاعها أكبر من الكمية المتاحة.';

                return;
            }
            $this->lines[$lineIndex]['quantity'] = (float) $this->lines[$lineIndex]['quantity'] + $quantity;
            $this->lines[$lineIndex]['bonus'] = (float) ($this->lines[$lineIndex]['bonus'] ?? 0) + $bonus;
        } else {
            $this->lines[] = [
                'id' => $productId,
                'returned_to_stock' => true,
                'name' => $product->name,
                'product_number' => $product->product_number,
                'available' => $available,
                'quantity' => $quantity,
                'bonus' => $bonus,
                'price' => $price,
            ];
        }

        $this->productSearch = '';

        $this->productLookup = '';
        $this->productResults = [];
        $this->resetProductSelection();
        $this->dispatch('return-product-added');
    }

    private function resetProductSelection(): void
    {
        $this->selectedProductId = null;
        $this->selectedProductName = '';
        $this->selectedProductAvailable = 0;
        $this->selectedQuantity = 1;
        $this->selectedBonus = 0;
        $this->selectedPrice = 0;
    }

    public function removeLine(int $index): void
    {
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
    }

    public function shareInvoicePdf(): void
    {
        Gate::authorize('returns.view');
        abort_unless($this->currentReturnId && $this->returnQuery()->where('id', $this->currentReturnId)->exists(), 404);
        $this->dispatch('share-return-pdf', url: route('tenant.returns.pdf', ['kind' => $this->kind, 'returnId' => $this->currentReturnId]), filename: PdfFilename::forDocument($this->selectedPartyName, $this->invoiceNumber, $this->kind === 'sale' ? 'زبون' : 'مورد', $this->kind === 'sale' ? 'مردود مبيعات' : 'مردود مشتريات'));
    }

    public function copyReturn(): void
    {
        Gate::authorize('returns.create');
        $this->currentReturnId = null;
        $this->editing = false;
        $this->invoiceNumber = $this->generateInvoiceNumber();
        $this->invoiceDate = now()->toDateString();
        $this->paidAmount = 0;
        $this->showPrint = false;
        foreach ($this->lines as &$line) {
            $line['available'] = $this->remainingQuantity((int) $line['id'], $this->selectedPartyId);
        }
        unset($line);
        $this->successMessage = 'تم نسخ الأصناف إلى مردود جديد. راجع الكميات المتاحة ثم احفظ.';
    }

    private function savedPurchaseQuantity(int $productId): float
    {
        if (! $this->currentReturnId || $this->kind !== 'purchase') {
            return 0;
        }
        $old = $this->returnQuery()->where('id', $this->currentReturnId)->first();
        if (! $old || (int) $old->branch_id !== $this->branchId()) {
            return 0;
        }

        return (float) $this->savedLines($this->currentReturnId)->where('product_id', $productId)->sum(fn ($line): float => (float) $line->quantity + (float) ($line->bonus_quantity ?? 0));
    }

    /** Editing and deleting a saved return: «full» in its branch, or «own» when the employee created it. */
    /**
     * On a desktop device (edge mode) only new sales returns are saved, then uploaded; changing saved ones and
     * purchase returns stay on the central system, like saved invoices.
     */
    private function refusedOnDevice(string $message): bool
    {
        if (! app(DeviceRecords::class)->enabled()) {
            return false;
        }
        $this->errorMessage = $message;

        return true;
    }

    private function mayChangeReturn(object $return): bool
    {
        return app(\App\Services\DataScope::class)->canChange(auth()->user(), 'returns',
            $return->branch_id ? (int) $return->branch_id : null, $return->created_by ? (int) $return->created_by : null);
    }

    private function returnQuery(): Builder
    {
        $query = $this->returnsInScope($this->kind === 'sale' ? 'orders' : 'purchase_returns');
        if ($this->kind === 'sale') {
            $query->where('type', 'return')->whereNull('deleted_at')->where('source', 'web')
                ->whereNull('original_order_id')->whereNull('shift_id');
        } else {
            $query->whereNull('purchase_id');
        }

        return $query;
    }

    /** The number searched for when it belongs to a deleted return and to no saved one, otherwise null. */
    private function deletedReturnNumber(): ?string
    {
        $search = $this->normalizedReturnSearch();
        if ($search === '') {
            return null;
        }
        $numberColumn = $this->kind === 'sale' ? 'invoice_number' : 'reference_number';
        $sameNumber = fn (Builder $query): Builder => $query->whereRaw("LOWER({$numberColumn}) IN (LOWER(?), LOWER(?))", [$search, \App\Services\ScannedCode::documentNumber($search)]);
        if ($sameNumber($this->returnQuery())->exists()) {
            return null;
        }
        $deleted = $this->returnsInScope($this->kind === 'sale' ? 'orders' : 'deleted_purchase_returns');
        if ($this->kind === 'sale') {
            app(\App\Services\DeletedInvoiceBin::class)->constrainOrderKind($deleted->whereNotNull('deleted_at'), 'sale_return');
        }

        return $sameNumber($deleted)->value($numberColumn);
    }

    /** The rows of a returns table that the user may browse. */
    private function returnsInScope(string $table): Builder
    {
        $query = DB::table($table)->where('tenant_id', $this->tenantId());
        // The owner works in the branch chosen at the top; an employee sees what their data scope allows.
        if (\App\Services\DataScope::unrestricted(auth()->user())) {
            $query->where('branch_id', $this->branchId());
        } else {
            app(\App\Services\DataScope::class)->apply($query, auth()->user(), 'returns');
        }

        return $query;
    }

    private function savedLines(int $id): Collection
    {
        return DB::table($this->kind === 'sale' ? 'order_items' : 'purchase_return_items')
            ->where('tenant_id', $this->tenantId())
            ->where($this->kind === 'sale' ? 'order_id' : 'purchase_return_id', $id)->get();
    }

    public function loadReturn(int $id): void
    {
        Gate::authorize('returns.view');
        $return = $this->returnQuery()->where('id', $id)->first();
        abort_unless($return, 404);
        $this->startNewReturn(false);
        $this->showReturnSearch = false;
        $this->currentReturnId = $id;
        $this->selectedBranchId = (int) $return->branch_id;
        $this->selectedPartyId = (int) ($this->kind === 'sale' ? $return->customer_id : $return->supplier_id);
        $this->selectedPartyName = (string) Party::query()->where('tenant_id', $this->tenantId())->whereKey($this->selectedPartyId)->value('name');
        $this->partySearch = $this->selectedPartyName;
        $this->invoiceNumber = $this->kind === 'sale' ? $return->invoice_number : $return->reference_number;
        $this->invoiceDate = Carbon::parse($return->created_at)->toDateString();
        $this->notes = $return->notes ?? '';
        $this->discountType = $return->discount_type ?? 'fixed';
        $this->discountRate = (float) ($return->discount_rate ?? 0);
        $savedTax = abs((float) ($return->tax_amount ?? 0));
        $net = abs((float) $return->total) - $savedTax;
        $this->taxPercent = $net > 0 ? round($savedTax / $net * 100, 2) : 0;
        $this->paidAmount = abs((float) ($return->paid_amount ?? 0));
        $this->paymentMethod = $return->payment_method ?? Payment::query()->where('tenant_id', $this->tenantId())->where('order_id', $id)->value('payment_method') ?? 'cash';
        foreach ($this->savedLines($id) as $line) {
            $product = Product::query()->where('tenant_id', $this->tenantId())->findOrFail($line->product_id);
            $this->lines[] = [
                'id' => $product->id, 'name' => $product->name, 'product_number' => $product->product_number,
                'quantity' => abs((float) $line->quantity),
                'bonus' => abs((float) ($line->bonus_quantity ?? 0)),
                'price' => (float) ($this->kind === 'sale' ? $line->unit_price : $line->unit_cost),
                'available' => $this->remainingQuantity($product->id, $this->selectedPartyId),
                'returned_to_stock' => (bool) ($line->returned_to_stock ?? true),
            ];
        }
    }

    public function editLoadedInvoice(): void
    {
        Gate::authorize('returns.create');
        if ($this->refusedOnDevice('عدّل المردود من النظام المركزي بعد ترحيله، مثل الفواتير المحفوظة.')) {
            return;
        }
        $return = $this->currentReturnId ? $this->returnQuery()->where('id', $this->currentReturnId)->first() : null;
        abort_unless($return, 404);
        if (! $this->mayChangeReturn($return)) {
            $this->errorMessage = \App\Services\DataScope::refusal('returns');

            return;
        }
        $this->editing = true;
        $this->successMessage = 'عدّل الفاتورة ثم اضغط حفظ التعديلات.';
    }

    /** The search text with Arabic and Persian digits turned into Western ones, like the invoice search. */
    private function normalizedReturnSearch(): string
    {
        return trim(strtr(trim($this->returnSearch), array_combine(mb_str_split('٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹'), str_split('01234567890123456789'))));
    }

    /** Saved returns matching the search by number, or by the customer's / supplier's name or phone, like the invoice search. */
    private function matchingReturns(): Builder
    {
        $search = $this->normalizedReturnSearch();
        $numberColumn = $this->kind === 'sale' ? 'invoice_number' : 'reference_number';
        $partyColumn = $this->kind === 'sale' ? 'customer_id' : 'supplier_id';

        return $this->returnQuery()->when($search !== '', function (Builder $query) use ($search, $numberColumn, $partyColumn): void {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search);
            $query->where(function (Builder $matches) use ($search, $escaped, $numberColumn, $partyColumn): void {
                $matches->whereRaw("LOWER({$numberColumn}) LIKE LOWER(?) ESCAPE '!'", ['%'.$escaped.'%'])
                    ->orWhereLike($numberColumn, '%'.\App\Services\ScannedCode::documentNumber($search).'%')
                    ->orWhereIn($partyColumn, DB::table('parties')->select('id')->where('tenant_id', $this->tenantId())
                        ->where(fn (Builder $party) => $party->whereRaw("LOWER(name) LIKE LOWER(?) ESCAPE '!'", ['%'.$escaped.'%'])
                            ->orWhereRaw("LOWER(phone) LIKE LOWER(?) ESCAPE '!'", ['%'.$escaped.'%'])));
                if (ctype_digit($search)) {
                    $matches->orWhere('id', (int) $search);
                }
            })->orderByRaw("CASE WHEN {$numberColumn} = ? THEN 0 ELSE 1 END", [\App\Services\ScannedCode::documentNumber($search)])
                ->orderByRaw("CASE WHEN LOWER({$numberColumn}) = LOWER(?) THEN 0 ELSE 1 END", [\App\Services\ScannedCode::documentNumber($search)]);
        })->orderByDesc('created_at')->orderByDesc('id');
    }

    public function searchReturn(): void
    {
        Gate::authorize('returns.view');
        if ($this->normalizedReturnSearch() === '') {
            return;
        }
        $deletedNumber = $this->deletedReturnNumber();
        if ($deletedNumber !== null) {
            $this->errorMessage = 'المردود '.$deletedNumber.' محذوف.';

            return;
        }
        $id = $this->matchingReturns()->value('id');
        if ($id) {
            $this->loadReturn((int) $id);
            $this->returnSearch = '';
        } else {
            $this->errorMessage = $this->kind === 'sale' ? 'لم يتم العثور على مردود مبيعات مطابق.' : 'لم يتم العثور على مردود مشتريات مطابق.';
        }
    }

    public function previousInvoice(): void
    {
        $id = $this->returnQuery()->when($this->currentReturnId, fn ($query) => $query->where('id', '<', $this->currentReturnId))->orderByDesc('id')->value('id');
        if ($id) {
            $this->loadReturn((int) $id);
        }
    }

    public function nextInvoice(): void
    {
        $id = $this->returnQuery()->where('id', '>', $this->currentReturnId ?? 0)->orderBy('id')->value('id');
        if ($id) {
            $this->loadReturn((int) $id);
        }
    }

    /** @return array{subtotal: float, discount: float, tax: float, total: float, paid: float, balance: float} */
    public function totals(): array
    {
        $rate = TenantSetting::getBool($this->tenantId(), 'show_tax', true) ? (float) $this->taxPercent : 0;
        ['subtotal' => $subtotal, 'discount' => $discount, 'total' => $total, 'tax' => $tax] = SalesReturnWriter::amounts(
            array_map(fn ($line): array => ['quantity' => $line['quantity'] ?? 0, 'price' => $line['price'] ?? 0], array_values($this->lines)),
            $this->discountType, (float) $this->discountRate, $rate);
        $paid = max(0, (float) $this->paidAmount);
        $party = Party::query()->where('tenant_id', $this->tenantId())->find($this->selectedPartyId);
        $direction = $party ? ($this->kind === 'sale' ? $party->saleBalanceDirection() : $party->purchaseBalanceDirection()) : 1;
        $balance = (float) ($party?->current_balance ?? 0);
        if ($this->currentReturnId) {
            $old = $this->returnQuery()->where('id', $this->currentReturnId)->first();
            $oldParty = $old ? ($this->kind === 'sale' ? $old->customer_id : $old->supplier_id) : null;
            if ((int) $oldParty === $this->selectedPartyId) {
                $balance += $direction * (abs((float) $old->total) - abs((float) $old->paid_amount));
            }
        }

        return ['subtotal' => $subtotal, 'discount' => $discount, 'tax' => $tax, 'total' => $total, 'paid' => $paid, 'balance' => round($balance - $direction * ($total - $paid), 2)];
    }

    /**
     * @param  list<array{product_id: int, name: string, stock: float, returned: float, after: float}>|null  $approvedShortages  given when a sales return is being deleted, which may put stock below zero once the user agrees
     * @return array<string, array{stock: BranchProduct, delta: float}>
     */
    private function stockChanges(?object $old, array $items, int $branchId, ?array $approvedShortages = null): array
    {
        $changes = [];
        $add = function (int $branch, int $product, float $delta) use (&$changes): void {
            $key = $branch.':'.$product;
            if (! isset($changes[$key])) {
                $stock = BranchProduct::query()->where('tenant_id', $this->tenantId())->where('branch_id', $branch)->where('product_id', $product)->lockForUpdate()->firstOrFail();
                $changes[$key] = ['stock' => $stock, 'delta' => 0.0];
            }
            $changes[$key]['delta'] += $delta;
        };
        $direction = $this->kind === 'sale' ? 1 : -1;
        if ($old) {
            foreach ($this->savedLines((int) $old->id) as $line) {
                if ($this->kind !== 'sale' || ($line->returned_to_stock ?? true)) {
                    $add((int) $old->branch_id, (int) $line->product_id, -$direction * (abs((float) $line->quantity) + abs((float) ($line->bonus_quantity ?? 0))));
                }
            }
        }
        foreach ($items as $line) {
            if ($this->kind !== 'sale' || ($line['returned_to_stock'] ?? true)) {
                $add($branchId, (int) $line['id'], $direction * ((float) $line['quantity'] + max(0, (float) ($line['bonus'] ?? 0))));
            }
        }
        if ($approvedShortages !== null) {
            if (! TenantSetting::getBool($this->tenantId(), 'allow_negative_stock')) {
                \App\Services\ReturnStockShortage::refuseUnlessApproved(
                    array_map(fn (array $change): array => ['stock' => $change['stock'], 'quantity' => -$change['delta']], array_values($changes)),
                    $approvedShortages,
                );
            }

            return $changes;
        }
        foreach ($changes as $change) {
            if ((float) $change['stock']->stock_quantity + $change['delta'] < -0.00001) {
                throw new DomainException('المخزون غير كافٍ لتنفيذ تعديل أو حذف هذا المردود.');
            }
        }

        return $changes;
    }

    /**
     * For the moving average cost, goods returned to the supplier leave at their return price, and the
     * lines of an edited or deleted return come back in at theirs. Captured before stock moves.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array{stock: array<int, float>, moves: array<int, list<array{0: float, 1: float}>>}|null
     */
    private function purchaseReturnCostPlan(?object $old, array $lines): ?array
    {
        $averageCost = app(MovingAverageCost::class);
        if ($this->kind !== 'purchase' || ! $averageCost->enabled($this->tenantId())) {
            return null;
        }
        $plan = [];
        foreach ($old ? $this->savedLines((int) $old->id) : [] as $line) {
            $units = abs((float) $line->quantity) + abs((float) ($line->bonus_quantity ?? 0));
            $plan[(int) $line->product_id][] = [$units, $units > 0 ? abs((float) $line->quantity) * (float) $line->unit_cost / $units : (float) $line->unit_cost];
        }
        foreach ($lines as $line) {
            // Bonus units leave with the paid ones, so the line value is spread over all of them.
            $units = (float) $line['quantity'] + max(0, (float) ($line['bonus'] ?? 0));
            $plan[(int) $line['id']][] = [-$units, $units > 0 ? (float) $line['quantity'] * (float) $line['price'] / $units : (float) $line['price']];
        }

        return ['stock' => $averageCost->stockOnHand($this->tenantId(), array_keys($plan)), 'moves' => $plan];
    }

    /** @param  array{stock: array<int, float>, moves: array<int, list<array{0: float, 1: float}>>}|null  $plan */
    private function applyCostPlan(?array $plan): void
    {
        foreach ($plan['moves'] ?? [] as $productId => $moves) {
            $product = Product::query()->where('tenant_id', $this->tenantId())->lockForUpdate()->find($productId);
            if ($product) {
                app(MovingAverageCost::class)->apply($product, $plan['stock'][$productId] ?? 0.0, $moves);
            }
        }
    }

    private function reverseBalance(object $old): void
    {
        $partyId = $this->kind === 'sale' ? $old->customer_id : $old->supplier_id;
        $party = Party::query()->where('tenant_id', $this->tenantId())->lockForUpdate()->findOrFail($partyId);
        $unsettled = abs((float) $old->total) - abs((float) $old->paid_amount);
        $this->kind === 'sale'
            ? app(PartyBalance::class)->applySale($party, $unsettled)
            : app(PartyBalance::class)->applyPurchase($party, $unsettled);
    }

    /**
     * A new return whose number is already taken was usually saved by an earlier click whose
     * reply never reached the browser. That return is opened instead of being saved twice;
     * any other clash gets a fresh number.
     *
     * @return bool Whether the save should stop because the return is already saved.
     */
    private function resolveTakenNumber(): bool
    {
        $numberColumn = $this->kind === 'sale' ? 'invoice_number' : 'reference_number';
        $partyColumn = $this->kind === 'sale' ? 'customer_id' : 'supplier_id';
        $table = $this->kind === 'sale' ? 'orders' : 'purchase_returns';
        if (! DB::table($table)->where('tenant_id', $this->tenantId())->where($numberColumn, $this->invoiceNumber)->exists()) {
            return false;
        }
        $saved = $this->returnQuery()->where($numberColumn, $this->invoiceNumber)
            ->where($partyColumn, $this->selectedPartyId)->first(['id']);
        if (! $saved) {
            $this->invoiceNumber = $this->generateInvoiceNumber();

            return false;
        }

        $number = $this->invoiceNumber;
        $this->loadReturn((int) $saved->id);
        $this->lastSavedReturnId = (int) $saved->id;
        $this->lastSavedNumber = $number;
        $this->startNewReturn(false);
        $this->successMessage = 'هذا المردود محفوظ مسبقاً برقم '.$number.'، ولم يُحفظ مرة ثانية. يمكنك فتحه من البحث.';

        return true;
    }

    /**
     * Readable Arabic names for each line's fields, so a validation error names the product and row.
     *
     * @return array<string, string>
     */
    protected function lineAttributeNames(): array
    {
        $names = [];
        foreach (array_values($this->lines) as $index => $line) {
            $label = '«'.($line['name'] ?? '').'» (السطر '.($index + 1).')';
            $names["lines.{$index}.id"] = 'الصنف '.$label;
            $names["lines.{$index}.quantity"] = 'كمية الصنف '.$label;
            $names["lines.{$index}.bonus"] = 'بونص الصنف '.$label;
            $names["lines.{$index}.price"] = 'سعر الصنف '.$label;
        }

        return $names;
    }

    public function saveReturn(bool $print = false): void
    {
        if ($this->currentReturnId && ! $this->editing && $print) {
            $this->printCurrentInvoice();

            return;
        }
        Gate::authorize('returns.create');
        if ($this->currentReturnId && ! $this->editing) {
            $this->errorMessage = 'اضغط تعديل أولاً لتعديل الفاتورة المحفوظة.';

            return;
        }
        if ($this->currentReturnId
            && $this->refusedOnDevice('على هذا الجهاز يُسجَّل المردود الجديد فقط. تعديل المرتجعات المحفوظة من النظام المركزي.')) {
            return;
        }
        if (! $this->currentReturnId && ! $this->restoringReturnId && $this->resolveTakenNumber()) {
            return;
        }
        $this->validate([
            'kind' => ['required', 'in:sale,purchase'],
            'selectedPartyId' => ['required', 'integer'], 'invoiceDate' => ['required', 'date'],
            'invoiceNumber' => ['required', 'string', 'max:100', Rule::unique($this->kind === 'sale' ? 'orders' : 'purchase_returns', $this->kind === 'sale' ? 'invoice_number' : 'reference_number')->where('tenant_id', $this->tenantId())->ignore($this->currentReturnId ?? ($this->kind === 'sale' ? $this->restoringReturnId : null))], 'notes' => ['nullable', 'string', 'max:5000'],
            'lines' => ['required', 'array', 'min:1'], 'lines.*.id' => ['required', 'integer', 'distinct'],
            'lines.*.quantity' => ['required', 'numeric', 'min:0.01'], 'lines.*.bonus' => ['nullable', 'numeric', 'min:0'], 'lines.*.price' => ['required', 'numeric', 'min:0'],
            'lines.*.returned_to_stock' => ['sometimes', 'boolean'],
            'discountType' => ['required', 'in:fixed,percentage'], 'discountRate' => ['required', 'numeric', 'min:0'],
            'taxPercent' => ['required', 'numeric', 'min:0'], 'paidAmount' => ['required', 'numeric', 'min:0'],
            'paymentMethod' => ['required', 'in:cash,card,bank_transfer,cheque'],
        ], [], ['invoiceNumber' => 'رقم الفاتورة', 'selectedPartyId' => 'الزبون / المورد'] + $this->lineAttributeNames());
        foreach ($this->lines as &$line) {
            $line['quantity'] = round((float) $line['quantity'], 2);
            $line['bonus'] = round(max(0, (float) ($line['bonus'] ?? 0)), 2);
            $line['price'] = round((float) $line['price'], 2);
        }
        unset($line);
        $totals = $this->totals();
        if ((float) $this->paidAmount > $totals['total'] || ($this->discountType === 'percentage' && (float) $this->discountRate > 100) || ($this->discountType === 'fixed' && (float) $this->discountRate > $totals['subtotal'])) {
            $this->errorMessage = 'الدفعة أو الخصم أكبر من قيمة الفاتورة.';

            return;
        }
        $this->errorMessage = null;
        try {
            $id = DB::transaction(function () use ($totals): int {
                $tenantId = $this->tenantId();
                $branchId = $this->branchId();
                abort_unless($branchId, 422);
                $old = $this->currentReturnId ? $this->returnQuery()->where('id', $this->currentReturnId)->lockForUpdate()->first() : null;
                abort_if($this->currentReturnId && ! $old, 404);
                abort_if($old && ! $this->mayChangeReturn($old), 403, \App\Services\DataScope::refusal('returns'));
                // A new return needs a branch where the employee works (data scope «own» or «full»).
                abort_if(! $old && ! \App\Services\DataScope::unrestricted(auth()->user())
                    && ! in_array((int) $branchId, app(\App\Services\DataScope::class)->creatableBranchIds(auth()->user(), 'returns'), true),
                    403, \App\Services\DataScope::refusal('returns'));
                $party = Party::query()->where('tenant_id', $tenantId)->where('is_active', true)->lockForUpdate()->findOrFail($this->selectedPartyId);
                $cost = 0;
                foreach ($this->lines as $line) {
                    $product = Product::query()->where('tenant_id', $tenantId)->findOrFail($line['id']);
                    if ((float) $line['quantity'] + (float) ($line['bonus'] ?? 0) > $this->remainingQuantity($product->id, $party->id) + 0.00001) {
                        throw new DomainException('كمية المرتجع تتجاوز الكمية التي تعامل بها هذا الزبون أو المورد سابقاً.');
                    }
                    $cost += (float) $product->cost_price * ((float) $line['quantity'] + (float) ($line['bonus'] ?? 0));
                }
                if (! $old && $this->restoringReturnId) {
                    $stillDeleted = $this->kind === 'sale'
                        ? Order::onlyTrashed()->where('tenant_id', $tenantId)->whereKey($this->restoringReturnId)->exists()
                        : DB::table('deleted_purchase_returns')->where('tenant_id', $tenantId)->where('id', $this->restoringReturnId)->exists();
                    if (! $stillDeleted) {
                        throw new DomainException('المردود المحذوف استُرجع من قبل أو لم يعد في سلة المحذوفات.');
                    }
                    app(\App\Services\DeletedInvoiceBin::class)->forgetRestored($this->kind === 'sale' ? 'sale_return' : 'purchase_return', $tenantId, (int) $this->restoringReturnId);
                }
                if ($this->kind === 'sale' && ! $old) {
                    $device = app(DeviceRecords::class);
                    $data = [
                        'invoice_number' => $this->invoiceNumber, 'date' => $this->invoiceDate, 'party_id' => (int) $party->id,
                        'discount_type' => $this->discountType, 'discount_rate' => (float) $this->discountRate,
                        'tax_percent' => (float) $this->taxPercent, 'paid' => (float) $this->paidAmount,
                        'payment_method' => $this->paymentMethod, 'notes' => $this->notes ?: null,
                        'lines' => array_map(fn (array $line): array => ['product_id' => (int) $line['id'], 'quantity' => (float) $line['quantity'],
                            'bonus' => (float) ($line['bonus'] ?? 0), 'price' => (float) $line['price'],
                            'returned_to_stock' => (bool) ($line['returned_to_stock'] ?? true)], array_values($this->lines)),
                    ];
                    $order = app(SalesReturnWriter::class)->create($tenantId, $branchId, auth()->id(), $data);
                    $device->queueSalesReturn($order, $data, auth()->id());

                    return (int) $order->id;
                }
                if (! $old) {
                    $data = [
                        'reference_number' => $this->invoiceNumber, 'date' => $this->invoiceDate, 'party_id' => (int) $party->id,
                        'discount_type' => $this->discountType, 'discount_rate' => (float) $this->discountRate,
                        'tax_percent' => (float) $this->taxPercent, 'paid' => (float) $this->paidAmount,
                        'payment_method' => $this->paymentMethod, 'notes' => $this->notes ?: null,
                        'lines' => array_map(fn (array $line): array => ['product_id' => (int) $line['id'], 'quantity' => (float) $line['quantity'],
                            'bonus' => (float) ($line['bonus'] ?? 0), 'price' => (float) $line['price']], array_values($this->lines)),
                    ];
                    $id = app(PurchaseReturnWriter::class)->create($tenantId, $branchId, auth()->id(), $data);
                    app(DeviceRecords::class)->queuePurchaseReturn($id, $data, auth()->id());

                    return $id;
                }
                $changes = $this->stockChanges($old, $this->lines, $branchId);
                $costPlan = $this->purchaseReturnCostPlan($old, $this->lines);
                if ($old) {
                    $this->reverseBalance($old);
                }
                $common = ['tenant_id' => $tenantId, 'branch_id' => $branchId,
                    'discount_type' => $this->discountType, 'discount_rate' => (float) $this->discountRate,
                    'discount' => $totals['discount'], 'paid_amount' => $this->kind === 'sale' ? -$totals['paid'] : $totals['paid'],
                    'notes' => $this->notes ?: null, 'created_at' => Carbon::parse($this->invoiceDate)->startOfDay(), 'updated_at' => now()];
                if ($this->kind === 'sale') {
                    $data = $common + ['customer_id' => $party->id, 'customer_name' => $party->name,
                        'customer_phone' => $party->phone, 'customer_address' => $party->address,
                        'invoice_number' => $this->invoiceNumber, 'type' => 'return', 'status' => 'completed',
                        'subtotal' => -$totals['subtotal'], 'total' => -$totals['total'], 'tax_amount' => -$totals['tax'],
                        'total_cost' => -$cost, 'total_profit' => -$totals['total'] + $totals['tax'] + $cost, 'delivery_fee' => 0,
                        'payment_status' => $totals['paid'] >= $totals['total'] ? 'paid' : ($totals['paid'] > 0 ? 'partial' : 'unpaid')];
                    if ($old) {
                        Order::query()->where('tenant_id', $tenantId)->whereKey($old->id)->update($data);
                        $id = (int) $old->id;
                    } else {
                        $id = Order::create($data + ['created_by' => auth()->id(), 'source' => 'web'])->id;
                    }
                } else {
                    $data = $common + ['payment_method' => $this->paymentMethod, 'supplier_id' => $party->id, 'reference_number' => $this->invoiceNumber,
                        'subtotal' => $totals['subtotal'], 'total' => $totals['total'], 'tax_amount' => $totals['tax']];
                    if ($old) {
                        DB::table('purchase_returns')->where('tenant_id', $tenantId)->where('id', $old->id)->update($data);
                        $id = (int) $old->id;
                    } else {
                        $id = DB::table('purchase_returns')->insertGetId($data + ['created_by' => auth()->id()]);
                    }
                }
                $table = $this->kind === 'sale' ? 'order_items' : 'purchase_return_items';
                $foreign = $this->kind === 'sale' ? 'order_id' : 'purchase_return_id';
                DB::table($table)->where('tenant_id', $tenantId)->where($foreign, $id)->delete();
                foreach ($this->lines as $line) {
                    $product = Product::query()->where('tenant_id', $tenantId)->findOrFail($line['id']);
                    $item = ['tenant_id' => $tenantId, $foreign => $id, 'product_id' => $product->id, 'created_at' => now(), 'updated_at' => now()];
                    $quantity = round((float) $line['quantity'], 2);
                    $price = round((float) $line['price'], 2);
                    $bonus = round(max(0, (float) ($line['bonus'] ?? 0)), 2);
                    $item += $this->kind === 'sale'
                        ? ['quantity' => -$quantity, 'bonus_quantity' => -$bonus, 'unit_price' => $price, 'total_price' => -round($quantity * $price, 2), 'cost_price' => $product->cost_price, 'total_cost' => -($quantity + $bonus) * (float) $product->cost_price, 'discount' => 0, 'returned_to_stock' => (bool) ($line['returned_to_stock'] ?? true)]
                        : ['quantity' => $quantity, 'bonus_quantity' => $bonus, 'unit_cost' => $price, 'subtotal' => round($quantity * $price, 2)];
                    DB::table($table)->insert($item);
                }
                foreach ($changes as $change) {
                    if (abs($change['delta']) > 0.00001) {
                        StockMovementContext::reference($this->kind === 'sale' ? 'sales_return' : 'purchase_return', $id,
                            fn () => $change['stock']->increment('stock_quantity', $change['delta']), $this->invoiceNumber);
                    }
                }
                $this->applyCostPlan($costPlan);
                $unsettled = $totals['total'] - $totals['paid'];
                $this->kind === 'sale'
                    ? app(PartyBalance::class)->applySale($party->refresh(), -$unsettled)
                    : app(PartyBalance::class)->applyPurchase($party->refresh(), -$unsettled);
                $payments = Payment::query()->where('tenant_id', $tenantId)->where($foreign, $id);
                $payment = $payments->first();
                if ($totals['paid'] > 0) {
                    $paymentData = ['tenant_id' => $tenantId, 'branch_id' => $branchId, 'party_id' => $party->id, $foreign => $id,
                        'type' => $this->kind === 'sale' ? 'payment' : 'receipt', 'amount' => $totals['paid'],
                        'payment_method' => $this->paymentMethod, 'payment_date' => $this->invoiceDate,
                        'notes' => 'دفعة مردود '.$this->invoiceNumber];
                    if ($payment) {
                        $payment->update($paymentData);
                    } else {
                        Payment::create($paymentData + ['created_by' => auth()->id(), 'voucher_number' => \App\Services\DocumentNumber::voucher($tenantId, $paymentData['type'])]);
                    }
                } else {
                    $payments->delete();
                }

                return $id;
            });
            $this->loadReturn($id);
            $this->lastSavedReturnId = $id;
            $this->lastSavedNumber = $this->invoiceNumber;
            if ($print) {
                $this->printCurrentInvoice();
            }
            // The saved return stays reachable from the search and arrows; the screen is ready for the next one.
            $this->startNewReturn(false);
            $this->showPrint = $print;
            $this->successMessage = $this->kind === 'sale' ? 'تم تسجيل مردود المبيعات وحفظ المخزون والرصيد.' : 'تم تسجيل مردود المشتريات وحفظ المخزون والرصيد.';
        } catch (DomainException $exception) {
            $this->errorMessage = $exception->getMessage();
        }
    }

    public function deleteShortReturn(): void
    {
        if ($this->shortReturnId !== null && $this->shortReturnId === $this->currentReturnId) {
            $this->deleteReturn();
        } else {
            $this->cancelShortReturnDeletion();
        }
    }

    public function deleteReturn(): void
    {
        Gate::authorize('returns.create');
        $this->errorMessage = null;
        $approvedShortages = $this->takeApprovedReturnShortages($this->currentReturnId);
        if ($this->refusedOnDevice('احذف المردود من النظام المركزي بعد ترحيله، مثل الفواتير المحفوظة.')) {
            return;
        }
        abort_unless($this->currentReturnId, 404);
        try {
            DB::transaction(function () use ($approvedShortages): void {
                $old = $this->returnQuery()->where('id', $this->currentReturnId)->lockForUpdate()->first();
                abort_unless($old, 404);
                abort_unless($this->mayChangeReturn($old), 403, \App\Services\DataScope::refusal('returns'));
                $changes = $this->stockChanges($old, [], (int) $old->branch_id, $this->kind === 'sale' ? $approvedShortages : null);
                $costPlan = $this->purchaseReturnCostPlan($old, []);
                $this->reverseBalance($old);
                foreach ($changes as $change) {
                    StockMovementContext::reference($this->kind === 'sale' ? 'sales_return' : 'purchase_return', $old->id,
                        fn () => $change['stock']->increment('stock_quantity', $change['delta']), $this->invoiceNumber);
                }
                $this->applyCostPlan($costPlan);
                $foreign = $this->kind === 'sale' ? 'order_id' : 'purchase_return_id';
                Payment::query()->where('tenant_id', $this->tenantId())->where($foreign, $old->id)->delete();
                if ($this->kind === 'sale') {
                    Order::query()->where('tenant_id', $this->tenantId())->whereKey($old->id)->delete();
                } else {
                    Payment::withTrashed()->where('tenant_id', $this->tenantId())->where($foreign, $old->id)->update([$foreign => null]);
                    // A purchase return leaves its table, so the bin keeps its lines to restore or copy it later.
                    app(\App\Services\DeletedInvoiceBin::class)->keepPurchaseReturn($old, $this->savedLines((int) $old->id), auth()->id());
                    DB::table('purchase_return_items')->where('tenant_id', $this->tenantId())->where($foreign, $old->id)->delete();
                    $this->returnQuery()->where('id', $old->id)->delete();
                }
            });
            $this->startNewReturn(false);
            $this->successMessage = 'تم حذف المردود وعكس أثره على المخزون والرصيد.';
        } catch (\App\Services\ReturnStockShortage $shortage) {
            $this->askAboutReturnShortage((int) $this->currentReturnId, $shortage);
        } catch (DomainException $exception) {
            $this->errorMessage = $exception->getMessage();
        }
    }

    /**
     * «PDF» saves the return being written or edited, then downloads the saved return's PDF;
     * a return opened only for viewing is downloaded as it is.
     */
    public function saveAndDownloadPdf(): void
    {
        Gate::authorize('returns.view');
        $returnId = $this->currentReturnId && ! $this->editing ? $this->currentReturnId : null;
        if (! $returnId) {
            $previousSavedReturnId = $this->lastSavedReturnId;
            $this->lastSavedReturnId = null;
            $this->saveReturn();
            $returnId = $this->lastSavedReturnId;
            if (! $returnId) {
                $this->lastSavedReturnId = $previousSavedReturnId;

                return;
            }
        }

        $this->redirect(route('tenant.returns.pdf', ['kind' => $this->kind, 'returnId' => $returnId]));
    }

    /** Prints the saved return; with $thermal on the small receipt roll, like a point-of-sale invoice. */
    public function printCurrentInvoice(bool $thermal = false): void
    {
        Gate::authorize('returns.view');
        if (! $this->currentReturnId) {
            $this->errorMessage = 'احفظ المردود أولاً قبل الطباعة.';

            return;
        }
        $return = $this->returnQuery()->where('id', $this->currentReturnId)->first();
        abort_unless($return, 404);
        $party = Party::query()->where('tenant_id', $this->tenantId())->find($this->kind === 'sale' ? $return->customer_id : $return->supplier_id);
        $this->printData = [
            'title' => $this->kind === 'sale' ? 'مردود مبيعات' : 'مردود مشتريات',
            'number' => $this->kind === 'sale' ? $return->invoice_number : $return->reference_number,
            'date' => Carbon::parse($return->created_at)->toDateString(), 'party' => $party?->name ?? '-',
            'branch' => Branch::query()->where('tenant_id', $this->tenantId())->whereKey($return->branch_id)->value('name'),
            'subtotal' => abs((float) $return->subtotal), 'discount' => (float) $return->discount,
            'tax' => abs((float) $return->tax_amount), 'total' => abs((float) $return->total),
            'paid' => abs((float) $return->paid_amount), 'balance' => (float) ($party?->current_balance ?? 0),
            'notes' => $return->notes, 'lines' => $this->savedLines($return->id)->map(function ($line): array {
                return ['name' => Product::query()->where('tenant_id', $this->tenantId())->whereKey($line->product_id)->value('name'),
                    'quantity' => abs((float) $line->quantity), 'bonus' => abs((float) ($line->bonus_quantity ?? 0)), 'price' => (float) ($this->kind === 'sale' ? $line->unit_price : $line->unit_cost),
                    'total' => abs((float) ($this->kind === 'sale' ? $line->total_price : $line->subtotal))];
            })->all(),
        ];
        $this->showPrint = true;
        $this->dispatch('print-pdf', url: route('tenant.returns.pdf', ['kind' => $this->kind, 'returnId' => $return->id] + ($thermal ? ['paper' => \App\Services\PrintPaper::thermalFor((int) $this->tenantId())] : [])),
            title: Str::beforeLast(PdfFilename::forDocument($party?->name, $this->printData['number'], $this->kind === 'sale' ? 'زبون' : 'مورد', $this->kind === 'sale' ? 'مردود مبيعات' : 'مردود مشتريات'), '.pdf'));
    }

    public function render(): View
    {
        $recentReturns = $this->showReturnSearch ? $this->matchingReturns()->limit(100)->get() : collect();
        $partyColumn = $this->kind === 'sale' ? 'customer_id' : 'supplier_id';
        $returnPartyNames = Party::query()->where('tenant_id', $this->tenantId())
            ->whereIn('id', $recentReturns->pluck($partyColumn)->filter()->unique())->pluck('name', 'id');
        $returnBranchNames = \App\Models\Branch::query()->where('tenant_id', $this->tenantId())
            ->whereIn('id', $recentReturns->pluck('branch_id')->filter()->unique())->pluck('name', 'id');
        $selectedParty = $this->selectedPartyId
            ? Party::query()->where('tenant_id', $this->tenantId())->find($this->selectedPartyId, ['id', 'name', 'phone', 'current_balance'])
            : null;

        return $this->view([
            'recentReturns' => $recentReturns,
            'deletedReturnNumber' => $this->showReturnSearch ? $this->deletedReturnNumber() : null,
            'returnPartyNames' => $returnPartyNames,
            'returnBranchNames' => $returnBranchNames,
            'partyColumn' => $partyColumn,
            'selectedParty' => $selectedParty,
            'totals' => $this->totals(),
            'showTax' => TenantSetting::getBool($this->tenantId(), 'show_tax', true),
            'showBonus' => \App\Services\InvoiceBonus::shows($this->tenantId(), $this->branchId(), array_column($this->lines, 'bonus')),
        ])->layout('layouts::tenant');
    }
}; ?>

@php
    $isSale = $kind === 'sale';
    $partyLabel = $isSale ? 'الزبون' : 'المورد';
    $viewOnly = $currentReturnId && ! $editing;
    $showBranchField = ! auth()->user()->isTenantOwner() && ! auth()->user()->isSaaSAdmin();
    $returnQuantity = collect($lines)->sum(fn ($line) => (float) $line['quantity']);
    $accent = $isSale ? 'rose' : 'amber';
@endphp

<flux:main class="bg-wp-bg p-2! sm:p-3! xl:h-[var(--invoice-fit-height,calc(100dvh-4rem))] xl:overflow-y-auto" dir="rtl">
    <div class="mx-auto max-w-[1700px] xl:flex xl:h-full xl:flex-col"
        x-data="{
            {{-- Sizes the page to the visible window on desktop so only the items table grows, like the invoice screens. --}}
            fitToViewport() {
                const main = this.$el?.closest?.('[data-flux-main]');
                if (!main) return;
                const top = main.getBoundingClientRect().top + window.scrollY;
                document.documentElement.style.setProperty('--invoice-fit-height', Math.max(520, window.innerHeight - top) + 'px');
            },
        }"
        x-init="$nextTick(() => fitToViewport())"
        x-on:resize.window.debounce.150ms="fitToViewport()"
        x-on:keydown.f3.window.prevent="$wire.saveReturn()"
        x-on:keydown.f6.window.prevent="$wire.saveReturn(true)"
        x-on:keydown.f7.window.prevent="$wire.toggleReturnSearch()"
        x-on:keydown.f9.window.prevent="document.getElementById('return-product-code')?.focus()"
        x-on:keydown.shift.f2.window.prevent="$wire.startNewReturn()">

        {{-- ================================================================
             شريط الأدوات الرئيسي
        ================================================================= --}}
        <div data-wp-toolbar class="mb-2 shrink-0 rounded-lg border border-(--ui-border) bg-(--ui-surface) px-3 py-2 shadow-sm">
            <div class="flex flex-col gap-3 xl:flex-row xl:items-center xl:justify-between">
                <div class="flex min-w-0 items-center gap-3">
                    <span class="grid size-10 shrink-0 place-items-center rounded-lg {{ $isSale ? 'bg-wp-danger-soft text-wp-danger' : 'bg-wp-warning-soft text-wp-warning' }}"><flux:icon.arrow-uturn-left class="size-6" /></span>
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <h1 class="text-lg font-bold text-wp-text">{{ $isSale ? 'فاتورة مردود مبيعات' : 'فاتورة مردود مشتريات' }}</h1>
                            @if ($currentReturnId)
                                @if ($editing)
                                    <span class="wp-badge wp-badge-warning">تعديل مردود</span>
                                @else
                                    <span class="wp-badge wp-badge-neutral">محفوظ</span>
                                @endif
                            @else
                                <span class="wp-badge wp-badge-success">مردود جديد</span>
                            @endif
                        </div>
                        <div class="mt-0.5 font-mono text-xs font-bold text-(--ui-text-muted)">{{ $invoiceNumber }}</div>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <div class="relative" x-data="{ toolsOpen: false }" x-on:click.outside="toolsOpen = false" x-on:keydown.escape.stop="toolsOpen = false">
                        <button type="button" x-on:click="toolsOpen = ! toolsOpen" x-bind:aria-expanded="toolsOpen" aria-haspopup="menu" class="wp-btn wp-btn-secondary">
                            أدوات <flux:icon.chevron-down class="size-4" />
                        </button>
                        <div x-cloak x-show="toolsOpen" x-transition.origin.top x-on:click="toolsOpen = false" role="menu" class="absolute right-0 top-full z-50 mt-1 w-64 rounded-lg border border-(--ui-border) bg-(--ui-surface) p-1.5 text-sm font-bold text-(--ui-text-secondary) shadow-xl">
                            <button type="button" role="menuitem" x-on:click="document.getElementById('return-notes')?.focus()" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-right hover:bg-(--ui-surface-alt)">
                                <flux:icon.chat-bubble-left-ellipsis class="size-4 text-(--ui-text-muted)" /> ملاحظات المردود
                            </button>
                            @if ($viewOnly || ($lines !== [] && $selectedPartyId))
                                <button type="button" role="menuitem" data-save-and-pdf wire:click="saveAndDownloadPdf" wire:loading.attr="disabled" wire:target="saveAndDownloadPdf" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-right hover:bg-(--ui-surface-alt)">
                                    <flux:icon.document-arrow-down class="size-4 text-(--ui-text-muted)" /> {{ $viewOnly ? 'تنزيل PDF' : 'حفظ وتنزيل PDF' }}
                                </button>
                            @endif
                            @if ($currentReturnId)
                                <button type="button" role="menuitem" wire:click="printCurrentInvoice" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-right hover:bg-(--ui-surface-alt)">
                                    <flux:icon.printer class="size-4 text-(--ui-text-muted)" /> طباعة المردود المحفوظ
                                </button>
                                <button type="button" role="menuitem" data-print-thermal wire:click="printCurrentInvoice(true)" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-right hover:bg-(--ui-surface-alt)">
                                    <flux:icon.receipt-percent class="size-4 text-(--ui-text-muted)" /> طباعة حرارية (حجم نقطة البيع)
                                </button>
                                <button type="button" role="menuitem" wire:click="shareInvoicePdf" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-right text-(--ui-success-text) hover:bg-(--ui-success-soft)">
                                    <flux:icon.share class="size-4" /> مشاركة / واتساب
                                </button>
                                <button type="button" role="menuitem" wire:click="copyReturn" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-right hover:bg-(--ui-surface-alt)">
                                    <flux:icon.document-duplicate class="size-4 text-(--ui-text-muted)" /> نسخ لفاتورة جديدة
                                </button>
                            @endif
                            @if ($selectedPartyId && \App\Services\ReportingService::canSeeStatement(auth()->user(), $isSale ? 'customer' : 'supplier'))
                                <div class="my-1 border-t border-(--ui-border)"></div>
                                <a role="menuitem" href="{{ route('tenant.reports', ['report' => 'statement', 'party_id' => $selectedPartyId, 'party_type' => $isSale ? 'customer' : 'supplier']) }}" target="_blank" rel="noopener" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-right text-(--ui-primary-text) hover:bg-(--ui-primary-soft)">
                                    <flux:icon.arrow-top-right-on-square class="size-4" /> كشف حساب {{ $partyLabel }}
                                </a>
                            @endif
                            @if ($currentReturnId)
                                <div class="my-1 border-t border-(--ui-border)"></div>
                                <button type="button" role="menuitem" wire:click="deleteReturn" wire:confirm="حذف المردود وعكس أثره على المخزون والرصيد؟" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-right text-(--ui-danger-text) hover:bg-(--ui-danger-soft)">
                                    <flux:icon.trash class="size-4" /> حذف المردود
                                </button>
                            @endif
                        </div>
                    </div>

                    <div class="inline-flex overflow-hidden rounded-md border border-wp-border-strong bg-(--ui-surface)">
                        <button type="button" wire:click="previousInvoice" title="المردود السابق" class="wp-btn rounded-none border-0 text-wp-text hover:bg-wp-primary-soft hover:text-wp-primary">
                            <flux:icon.chevron-right class="size-4" /> السابقة
                        </button>
                        <button type="button" wire:click="nextInvoice" title="المردود التالي" class="wp-btn rounded-none border-0 border-r border-wp-border-strong text-wp-text hover:bg-wp-primary-soft hover:text-wp-primary">
                            التالية <flux:icon.chevron-left class="size-4" />
                        </button>
                    </div>

                    <button type="button" wire:click="toggleReturnSearch" aria-keyshortcuts="F7" class="wp-btn wp-btn-secondary">
                        <flux:icon.magnifying-glass class="size-4" /> استعلام <kbd class="wp-kbd">F7</kbd>
                    </button>

                    <a href="{{ route('tenant.deleted-invoices', ['kind' => $kind === 'sale' ? 'sale_return' : 'purchase_return']) }}" wire:navigate data-deleted-invoices-link class="wp-btn wp-btn-secondary">
                        <flux:icon.trash class="size-4" /> المحذوفات
                    </a>

                    @if ($viewOnly)
                        <button type="button" wire:click="editLoadedInvoice" class="wp-btn wp-btn-warning-soft">
                            <flux:icon.pencil-square class="size-4" /> تعديل
                        </button>
                    @endif
                    @if ($currentReturnId)
                        @can('returns.create')
                            <button type="button" data-delete-return wire:click="deleteReturn" wire:confirm="حذف المردود وعكس أثره على المخزون والرصيد؟" wire:loading.attr="disabled" wire:target="deleteReturn" class="wp-btn wp-btn-secondary text-(--ui-danger-text) hover:bg-(--ui-danger-soft)">
                                <flux:icon.trash class="size-4" /> حذف
                            </button>
                        @endcan
                    @endif

                    <button type="button" wire:click="startNewReturn" aria-keyshortcuts="Shift+F2" class="wp-btn wp-btn-secondary">
                        <flux:icon.plus-circle class="size-4 text-wp-primary" /> جديد <kbd class="wp-kbd">Shift+F2</kbd>
                    </button>

                    <button type="button" wire:click="saveReturn(true)" wire:loading.attr="disabled" wire:target="saveReturn" @disabled(! $viewOnly && (empty($lines) || ! $selectedPartyId)) aria-keyshortcuts="F6" class="wp-btn wp-btn-secondary">
                        <flux:icon.printer class="size-4" /> {{ $viewOnly ? 'طباعة' : 'حفظ وطباعة' }} <kbd class="wp-kbd">F6</kbd>
                    </button>

                    <button type="button" wire:click="saveReturn" wire:loading.attr="disabled" wire:target="saveReturn" @disabled($viewOnly || empty($lines) || ! $selectedPartyId) aria-keyshortcuts="F3" class="wp-btn wp-btn-save px-5">
                        <flux:icon.check-circle class="size-5" />
                        <span wire:loading.remove wire:target="saveReturn">{{ $currentReturnId ? 'حفظ التعديلات' : 'حفظ الفاتورة' }}</span>
                        <span wire:loading wire:target="saveReturn">جاري الحفظ...</span>
                        <kbd class="wp-kbd">F3</kbd>
                    </button>
                </div>
            </div>
        </div>

        {{-- ================================================================
             الرسائل
        ================================================================= --}}
        @if ($errors->any())
            <div class="mb-3 rounded-lg border border-(--ui-danger)/30 bg-(--ui-danger-soft) px-4 py-3 text-sm font-bold text-(--ui-danger-text)">{{ $errors->first() }}</div>
        @endif
        @if ($errorMessage)
            <div class="mb-3 flex items-center justify-between gap-3 rounded-lg border border-(--ui-danger)/30 bg-(--ui-danger-soft) px-4 py-3 text-sm font-bold text-(--ui-danger-text)">
                <div class="flex items-center gap-2"><span class="flex h-7 w-7 items-center justify-center rounded-lg bg-(--ui-danger-soft)">!</span><span>{{ $errorMessage }}</span></div>
                <button type="button" wire:click="$set('errorMessage', null)" class="rounded-lg px-2 py-1 hover:bg-(--ui-danger-soft)">✕</button>
            </div>
        @endif
        <x-flash-notice :message="$successMessage" />
        <x-return-shortage-dialog :shortages="$returnShortages" />

        {{-- ================================================================
             الاستعلام عن المردودات السابقة
        ================================================================= --}}
        @if ($showReturnSearch)
            <div class="fixed inset-0 z-[80] flex items-center justify-center bg-(--ui-overlay) p-2 sm:p-5" role="dialog" aria-modal="true" aria-labelledby="return-search-title" x-on:keydown.escape.window="$wire.set('showReturnSearch', false)">
                {{-- The same look, search and columns as the invoice search. --}}
                <div data-return-search class="flex max-h-[94vh] w-full max-w-5xl flex-col overflow-hidden rounded-lg border border-(--ui-border) bg-(--ui-surface) shadow-2xl">
                    <div class="flex items-center justify-between gap-3 border-b border-(--ui-border) bg-(--ui-surface-alt) px-4 py-3 sm:px-5">
                        <div>
                            <h2 id="return-search-title" class="text-base font-black text-(--ui-text)">{{ $isSale ? 'استعلام عن مردودات المبيعات السابقة' : 'استعلام عن مردودات المشتريات السابقة' }}</h2>
                            <p class="mt-1 text-xs font-semibold text-(--ui-text-muted)">{{ $isSale ? 'اختر مردوداً من النتائج لفتحه في شاشة مردودات المبيعات.' : 'اختر مردوداً من النتائج لفتحه في شاشة مردودات المشتريات.' }}</p>
                        </div>
                        <button type="button" wire:click="$set('showReturnSearch', false)" class="rounded-lg border border-(--ui-border) bg-(--ui-surface) px-3 py-2 text-sm font-black text-(--ui-text-secondary) hover:bg-(--ui-surface-sunken)" aria-label="إغلاق">✕</button>
                    </div>
                    <div class="grid gap-2 border-b border-(--ui-border) p-3 sm:grid-cols-[1fr_auto] sm:p-4">
                        <input id="return-search-input" type="search" x-init="$nextTick(() => $el.focus())" wire:model.live.debounce.250ms="returnSearch" wire:keydown.enter="searchReturn" placeholder="{{ $isSale ? 'ابحث برقم المردود أو اسم الزبون أو هاتفه...' : 'ابحث برقم المردود أو اسم المورد أو هاتفه...' }}" class="w-full rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) px-4 py-3 text-sm font-bold text-(--ui-text) outline-none focus:border-(--ui-primary) focus:bg-(--ui-surface)" />
                        <button type="button" wire:click="searchReturn" class="wp-btn wp-btn-primary wp-btn-lg">فتح المطابقة الأولى</button>
                    </div>
                    <div class="min-h-0 flex-1 overflow-y-auto p-3 sm:p-4">
                        @if ($deletedReturnNumber !== null)
                            <x-deleted-number-notice class="mb-3" :message="'المردود '.$deletedReturnNumber.' محذوف.'" :kind="$isSale ? 'sale_return' : 'purchase_return'" />
                        @endif
                        <div class="mb-2 text-xs font-bold text-(--ui-text-muted)">أحدث {{ $recentReturns->count() }} مردود (حتى 100 نتيجة)</div>
                        <div class="space-y-2">
                            @forelse ($recentReturns as $savedReturn)
                                <button type="button" data-return-result wire:key="return-result-{{ $savedReturn->id }}" wire:click="loadReturn({{ $savedReturn->id }})" class="grid w-full grid-cols-2 items-center gap-x-3 gap-y-1 rounded-lg border border-(--ui-border) bg-(--ui-surface) p-3 text-right transition hover:border-(--ui-primary)/30 hover:bg-(--ui-primary-soft) sm:grid-cols-[1.1fr_1.3fr_1fr_0.8fr_1fr_auto] sm:gap-4">
                                    <span class="font-mono text-sm font-black text-(--ui-primary-text)">{{ $isSale ? $savedReturn->invoice_number : $savedReturn->reference_number }}</span>
                                    <span class="truncate text-sm font-bold text-(--ui-text)">{{ $returnPartyNames[$savedReturn->{$partyColumn}] ?? '—' }}</span>
                                    <span class="text-xs font-semibold text-(--ui-text-muted)">{{ \Illuminate\Support\Carbon::parse($savedReturn->created_at)->format('Y-m-d') }}</span>
                                    <span class="hidden truncate text-xs font-semibold text-(--ui-text-muted) sm:block">{{ $returnBranchNames[$savedReturn->branch_id] ?? '—' }}</span>
                                    <span class="text-xs font-bold text-(--ui-text-secondary)">الإجمالي: {{ number_format(abs((float) $savedReturn->total), 2) }}</span>
                                    <span class="hidden rounded-lg bg-(--ui-primary-soft) px-3 py-2 text-xs font-black text-(--ui-primary-text) sm:inline-flex">فتح</span>
                                </button>
                            @empty
                                <div class="rounded-lg border border-dashed border-(--ui-border-strong) p-8 text-center text-sm font-bold text-(--ui-text-muted)">لا توجد مردودات مطابقة للبحث.</div>
                            @endforelse
                        </div>
                    </div>
                </div>
            </div>
        @endif

        <fieldset @disabled($viewOnly) class="min-w-0 xl:flex xl:min-h-0 xl:flex-1 xl:flex-col">
            {{-- ================================================================
                 بيانات رأس الفاتورة
            ================================================================= --}}
            <div data-wp-invoice-header class="relative z-40 mb-2 shrink-0 rounded-lg border border-(--ui-border) bg-(--ui-surface) p-3 shadow-sm">
                <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-12">
                    <div class="xl:col-span-2">
                        <label for="return-number" class="wp-label mb-1 block">رقم الفاتورة</label>
                        <input id="return-number" type="text" value="{{ $invoiceNumber }}" readonly tabindex="-1" class="wp-input bg-wp-surface-alt font-mono font-bold" />
                    </div>

                    <div class="xl:col-span-2">
                        <label for="return-date" class="wp-label mb-1 block">التاريخ</label>
                        <input id="return-date" type="date" wire:model="invoiceDate" class="wp-input font-bold" />
                    </div>

                    <div data-search-nav class="relative {{ $showBranchField ? 'xl:col-span-4' : 'xl:col-span-6' }}" x-data="{ partyOpen: true }" x-on:click.outside="partyOpen = false" x-on:keydown.escape.stop="partyOpen = false">
                        <label for="return-party-search" class="wp-label mb-1 block">{{ $partyLabel }}</label>
                        @if ($selectedPartyId)
                            <div class="flex h-[var(--wp-control-height)] items-center gap-2 rounded-md border border-(--ui-success)/30 bg-wp-success-soft px-3">
                                <flux:icon.user class="size-4 shrink-0 text-(--ui-success-text)" />
                                <div class="min-w-0 flex-1 truncate text-sm">
                                    <span class="font-black text-(--ui-success-text)">{{ $selectedPartyName }}</span>
                                    <span class="mr-1 text-xs font-semibold text-(--ui-success-text)">{{ $selectedParty?->phone ?: ($isSale ? 'فاتورة مرتبطة بحساب الزبون' : 'فاتورة مرتبطة بحساب المورد') }}</span>
                                </div>
                                <button type="button" wire:click="clearParty" title="تغيير {{ $partyLabel }}" class="shrink-0 rounded-md px-2 py-1 text-xs font-black text-(--ui-success-text) hover:bg-(--ui-success-soft)">تغيير</button>
                            </div>
                        @else
                            <div class="relative">
                                <flux:icon.user class="pointer-events-none absolute right-3 top-1/2 size-4 -translate-y-1/2 text-(--ui-text-muted)" />
                                <input id="return-party-search" type="text" autofocus wire:model.live.debounce.180ms="partySearch" wire:keydown.enter.prevent="selectFirstParty" x-on:focus="partyOpen = true" x-on:input="partyOpen = true" autocomplete="off" placeholder="ابحث باسم {{ $partyLabel }} أو الهاتف..." class="wp-input pl-3 pr-9 font-bold" />
                            </div>
                            @if ($partySearch !== '' || count($partyResults))
                                <div x-show="partyOpen" class="absolute right-0 top-full z-40 mt-1 w-full overflow-hidden rounded-lg border border-(--ui-border) bg-(--ui-surface) shadow-2xl">
                                    <div class="max-h-64 overflow-y-auto p-1.5">
                                        @forelse ($partyResults as $party)
                                            <button type="button" data-search-option wire:key="return-party-{{ $party['id'] }}" wire:click="selectParty({{ $party['id'] }})" class="flex w-full items-center justify-between gap-3 rounded-lg px-3 py-2.5 text-right transition hover:bg-(--ui-surface-alt)">
                                                <div class="min-w-0">
                                                    <div class="truncate text-sm font-black text-(--ui-text)">{{ $party['name'] }}</div>
                                                    <div class="mt-0.5 text-xs font-semibold text-wp-text-muted">{{ $party['phone'] ?: 'بدون هاتف' }}</div>
                                                </div>
                                                <div class="text-left">
                                                    <div class="font-mono text-xs font-black text-(--ui-text-secondary)">{{ number_format((float) ($party['current_balance'] ?? 0), 2) }}</div>
                                                    <div class="text-xs font-bold text-wp-text-muted">الرصيد الحالي</div>
                                                </div>
                                            </button>
                                        @empty
                                            <div class="px-3 py-6 text-center text-xs font-bold text-(--ui-text-muted)">لا توجد نتائج مطابقة.</div>
                                        @endforelse
                                    </div>
                                </div>
                            @endif
                        @endif
                    </div>

                    @if ($showBranchField)
                        <div class="xl:col-span-2">
                            <label for="return-branch" class="wp-label mb-1 block">الفرع / المخزن</label>
                            <select id="return-branch" wire:model.live="selectedBranchId" @disabled(auth()->user()?->branch_id) class="wp-select font-bold">
                                @foreach ($branches as $branch)
                                    <option wire:key="return-branch-{{ $branch['id'] }}" value="{{ $branch['id'] }}">{{ $branch['name'] }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif

                    <div class="xl:col-span-2">
                        <div class="wp-label mb-1 block">الرصيد الحالي</div>
                        <div class="flex h-[var(--wp-control-height)] items-center justify-between rounded-md border border-wp-border-strong bg-wp-surface-alt px-3">
                            <span class="font-mono text-sm font-black {{ $selectedParty && (float) $selectedParty->current_balance < 0 ? 'text-(--ui-danger-text)' : 'text-(--ui-text)' }}">{{ $selectedParty ? number_format((float) $selectedParty->current_balance, 2) : '—' }}</span>
                            <flux:icon.wallet class="size-4 text-(--ui-text-muted)" />
                        </div>
                    </div>
                </div>
            </div>

            {{-- ================================================================
                 جدول المردود مع سطر الإدخال
            ================================================================= --}}
            {{-- On desktop the card keeps room for several lines (the page scrolls on short screens), and the newest line is scrolled into view above the sticky entry row. --}}
            <div data-return-lines-card class="relative z-30 mb-2 flex flex-col rounded-lg border border-wp-border bg-(--ui-surface) shadow-sm focus-within:z-50 xl:min-h-96 xl:flex-1"
                x-data="{ active: 0, dropUp: false, offset: 0, maxHeight: 320,
                    /* Opens the suggestions under the name box, or above it when there is more room there, like the sales invoice. */
                    place(input) { const rect = input.getBoundingClientRect(); const card = this.$el.getBoundingClientRect(); const header = this.$el.querySelector('thead')?.getBoundingClientRect().height ?? 0; const bottom = window.innerWidth >= 1280 ? card.bottom : window.innerHeight; const below = bottom - rect.bottom - 8; const above = rect.top - card.top - header - 8; this.dropUp = above > below; this.maxHeight = Math.max(80, Math.min(360, this.dropUp ? above : below)); this.offset = this.dropUp ? card.bottom - rect.top + 4 : rect.bottom - card.top + 4; },
                    rows() { return [...(this.$refs.returnResults?.querySelectorAll('[data-return-product]') ?? [])] }, move(direction) { const rows = this.rows(); if (!rows.length) return; this.active = Math.max(0, Math.min(rows.length - 1, this.active + direction)); rows[this.active]?.scrollIntoView({ block: 'nearest' }); }, choose() { this.rows()[this.active]?.click() }, scrollLinesToNewest() { const area = this.$refs.returnLinesScroll; area?.scrollTo({ top: area.scrollHeight }); } }"
                x-on:return-product-selected.window="$nextTick(() => { $refs.returnQuantity?.focus(); $refs.returnQuantity?.select() })"
                x-on:return-product-added.window="$nextTick(() => { scrollLinesToNewest(); $refs.returnProductSearch?.focus({ preventScroll: true }) })">
                <div x-ref="returnLinesScroll" data-return-lines-scroll class="app-table-scroll max-h-[62vh] min-h-0 flex-1 overflow-auto rounded-lg xl:max-h-none" role="region" aria-label="جدول البيانات — اسحب لعرض بقية الأعمدة" tabindex="0">
                    <table class="w-full min-w-[900px] border-collapse text-right">
                        <thead class="sticky top-0 z-20">
                            <tr data-wp-table-head class="bg-wp-navy text-xs font-bold text-white">
                                <th class="w-12 border-l border-wp-navy-soft px-3 py-2.5 text-center">#</th>
                                <th class="w-32 border-l border-wp-navy-soft px-3 py-2.5 text-center">رقم الصنف</th>
                                <th class="border-l border-wp-navy-soft px-3 py-2.5">اسم الصنف</th>
                                <th class="w-32 border-l border-wp-navy-soft px-3 py-2.5 text-center">المتاح للإرجاع</th>
                                <th class="w-36 border-l border-wp-navy-soft px-3 py-2.5 text-center">الكمية</th>
                                @if ($showBonus)<th class="w-28 border-l border-wp-navy-soft px-3 py-2.5 text-center">بونص</th>@endif
                                <th class="w-36 border-l border-wp-navy-soft px-3 py-2.5 text-center">{{ $isSale ? 'سعر البيع' : 'تكلفة الشراء' }}</th>
                                <th class="w-36 border-l border-wp-navy-soft px-3 py-2.5 text-center">المجموع</th>
                                <th class="w-24 px-3 py-2.5 text-center">حذف</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-(--ui-border)">
                            @foreach ($lines as $index => $line)
                                <tr wire:key="return-line-{{ $line['id'] }}" class="group transition hover:bg-wp-primary-soft focus-within:bg-(--ui-primary-soft)">
                                    <td class="border-l border-(--ui-border) px-3 py-2 text-center text-sm font-black text-(--ui-text)">{{ $loop->iteration }}</td>
                                    <td class="border-l border-(--ui-border) px-3 py-2 text-center font-mono text-sm font-semibold text-(--ui-text-secondary)">{{ $line['product_number'] ?? $line['id'] }}</td>
                                    <td class="border-l border-(--ui-border) px-3 py-2">
                                        <div class="flex items-center justify-between gap-2">
                                            <span class="min-w-0 truncate text-sm font-black text-(--ui-text)">{{ $line['name'] }}</span>
                                            <div class="flex shrink-0 items-center gap-0.5 text-xs font-bold opacity-0 transition group-hover:opacity-100 group-focus-within:opacity-100">
                                                <button type="button" wire:click="$dispatch('show-product-history', { productId: {{ $line['id'] }} })" class="rounded px-1.5 py-0.5 text-(--ui-primary-text) hover:bg-(--ui-primary-soft)">حركة الصنف</button>
                                                <button type="button" x-on:click.stop="$dispatch('open-product-price-history', { productId: {{ $line['id'] }}, customerId: {{ $selectedPartyId ?? 'null' }} })" title="سجل الأسعار والتكلفة" aria-label="سجل الأسعار والتكلفة" class="rounded p-0.5 text-(--ui-primary-text) hover:bg-(--ui-primary-soft)"><flux:icon.currency-dollar class="size-4" /></button>
                                            </div>
                                        </div>
                                        @if ($isSale)
                                            <select wire:model.live="lines.{{ $index }}.returned_to_stock" aria-label="حالة الصنف المرتجع" class="mt-1.5 h-8 rounded-md border border-(--ui-border) bg-(--ui-surface) px-2 text-xs font-bold {{ ($line['returned_to_stock'] ?? true) ? 'text-(--ui-success-text)' : 'text-(--ui-danger-text)' }}">
                                                <option value="1">سليم — يعود للمخزون</option>
                                                <option value="0">مرتجع تالف — لا يعود للمخزون</option>
                                            </select>
                                        @endif
                                    </td>
                                    <td class="border-l border-(--ui-border) px-3 py-2 text-center"><span class="rounded-full border border-(--ui-border) bg-(--ui-surface-alt) px-2.5 py-1 font-mono text-xs font-black text-(--ui-text-secondary)">{{ $line['available'] >= 99999999 ? 'مفتوح' : number_format($line['available'], 2) }}</span></td>
                                    <td class="border-l border-(--ui-border) px-3 py-2"><input type="number" min="0.01" max="{{ $line['available'] >= 99999999 ? '' : $line['available'] }}" step="0.01" aria-label="الكمية" wire:model.live.debounce.400ms="lines.{{ $index }}.quantity" class="mx-auto block h-9 w-28 rounded-md border border-(--ui-border-strong) bg-(--ui-surface) px-2 text-center text-sm font-black text-(--ui-text) outline-none focus:border-(--ui-primary) focus:ring-2 focus:ring-(--ui-primary)/30"></td>
                                    @if ($showBonus)<td class="border-l border-(--ui-border) px-3 py-2"><input type="number" min="0" step="0.01" aria-label="بونص" title="كمية مجانية ترجع مع الصنف بدون قيمة" data-bonus-input wire:model.live.debounce.400ms="lines.{{ $index }}.bonus" class="mx-auto block h-9 w-20 rounded-md border border-(--ui-success)/30 bg-(--ui-success-soft)/50 px-2 text-center text-sm font-bold text-(--ui-success-text) outline-none focus:border-(--ui-success) focus:ring-2 focus:ring-(--ui-success)/30"></td>@endif
                                    <td class="border-l border-(--ui-border) px-3 py-2"><input type="number" min="0" step="0.01" aria-label="السعر" wire:model.live.debounce.400ms="lines.{{ $index }}.price" class="mx-auto block h-9 w-28 rounded-md border border-(--ui-border-strong) bg-(--ui-surface) px-2 text-center text-sm font-black text-(--ui-text) outline-none focus:border-(--ui-primary) focus:ring-2 focus:ring-(--ui-primary)/30"></td>
                                    <td class="border-l border-(--ui-border) px-3 py-2 text-center font-mono text-sm font-black text-(--ui-text)">{{ number_format((float) $line['quantity'] * (float) $line['price'], 2) }}</td>
                                    <td class="px-3 py-2 text-center"><button type="button" wire:click="removeLine({{ $index }})" aria-label="حذف السطر" class="inline-flex size-8 items-center justify-center rounded-lg text-(--ui-danger-text) hover:bg-(--ui-danger-soft)"><flux:icon.trash class="size-4" /></button></td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot class="sticky bottom-0 z-20">
                            <tr data-invoice-entry-row class="bg-wp-primary-soft [&>td]:shadow-[inset_0_2px_0_0_var(--color-wp-primary)]">
                                <td class="px-2 py-2 text-center">
                                    <button type="button" x-on:click="$refs.returnProductLookup?.focus(); $refs.returnProductLookup?.select()" title="إضافة صنف (F9)" aria-label="إضافة صنف" class="wp-btn wp-btn-primary wp-btn-icon size-9"><flux:icon.plus class="size-5" /></button>
                                </td>
                                {{-- Like the sales invoice: the number or barcode in its own box, the name in the next one. --}}
                                <td class="px-2 py-2">
                                    <div class="relative">
                                        <flux:icon.magnifying-glass class="pointer-events-none absolute right-3 top-1/2 z-10 size-4 -translate-y-1/2 text-(--ui-text-muted)" />
                                        <input id="return-product-code" x-ref="returnProductLookup" type="text" wire:model="productLookup" maxlength="100" dir="ltr" autocomplete="off"
                                            x-on:keydown.enter.prevent="if ($el.value.trim() === '') { $refs.returnProductSearch?.focus(); $refs.returnProductSearch?.select() } else { $wire.selectProductByCode() }"
                                            @disabled(! $selectedPartyId) aria-label="رقم الصنف أو الباركود" placeholder="الرقم أو الباركود"
                                            class="h-9 w-full rounded-md border border-wp-border-strong bg-(--ui-surface) px-3 pr-8 text-center text-sm font-bold text-(--ui-text) outline-none transition focus:border-(--ui-primary) focus:ring-2 focus:ring-(--ui-primary)/30 disabled:cursor-not-allowed disabled:bg-(--ui-surface-sunken)" />
                                    </div>
                                </td>
                                <td class="px-2 py-2">
                                    <div class="relative">
                                        <flux:icon.magnifying-glass class="pointer-events-none absolute right-3 top-1/2 z-10 size-5 -translate-y-1/2 text-(--ui-text-muted)" />
                                        <button type="button" aria-label="أسعار الصنف والتكلفة (F2)" title="أسعار الصنف والتكلفة (F2)" @disabled(! $selectedProductId) x-on:click.stop="$dispatch('open-product-price-history', { productId: {{ $selectedProductId ?? 'null' }}, customerId: {{ $selectedPartyId ?? 'null' }} })" class="absolute left-1.5 top-1/2 z-10 -translate-y-1/2 rounded-md border border-(--ui-primary)/30 bg-(--ui-primary-soft) px-2 py-1 text-xs font-bold text-(--ui-primary-text) hover:bg-(--ui-primary-soft) disabled:cursor-not-allowed disabled:opacity-40">الأسعار F2</button>
                                        <input id="return-product-search" x-ref="returnProductSearch" type="text" wire:model.live.debounce.120ms="productSearch"
                                            x-on:keydown.arrow-down.prevent="move(1)" x-on:keydown.arrow-up.prevent="move(-1)"
                                            x-on:keydown.enter.prevent="rows().length ? choose() : $wire.addFirstProduct()" x-on:input="active = 0; place($el)" x-on:focus="place($el)"
                                            @disabled(! $selectedPartyId) autocomplete="off" aria-label="اسم الصنف"
                                            placeholder="{{ $selectedPartyId ? 'اسم الصنف ثم Enter...' : 'اختر '.$partyLabel.' أولاً' }}"
                                            class="h-9 w-full rounded-md border border-wp-border-strong bg-(--ui-surface) pl-24 pr-10 text-sm font-bold text-(--ui-text) outline-none transition focus:border-(--ui-primary) focus:ring-2 focus:ring-(--ui-primary)/30 disabled:cursor-not-allowed disabled:bg-(--ui-surface-sunken)" />
                                    </div>
                                </td>
                                <td class="px-2 py-2 text-center font-mono text-sm font-semibold text-(--ui-text-secondary)">{{ $selectedProductId ? ($selectedProductAvailable >= 99999999 ? 'مفتوح' : number_format($selectedProductAvailable, 2)) : '—' }}</td>
                                <td class="px-2 py-2">
                                    <input x-ref="returnQuantity" type="number" min="0.01" max="{{ $selectedProductAvailable >= 99999999 ? '' : ($selectedProductAvailable ?: '') }}" step="0.01" wire:model="selectedQuantity" aria-label="كمية الصنف المختار" x-on:focus="$event.target.select()" x-on:keydown.enter.prevent="($refs.returnBonus ?? $refs.returnPrice)?.focus(); ($refs.returnBonus ?? $refs.returnPrice)?.select()" class="mx-auto block h-9 w-32 rounded-md border border-(--ui-border-strong) bg-(--ui-surface) px-2 text-center text-sm font-black text-(--ui-text) outline-none focus:border-(--ui-primary) focus:ring-2 focus:ring-(--ui-primary)/30" />
                                </td>
                                @if ($showBonus)<td class="px-2 py-2">
                                    <input x-ref="returnBonus" data-entry-bonus type="number" min="0" step="0.01" wire:model="selectedBonus" aria-label="بونص" title="كمية مجانية ترجع مع الصنف بدون قيمة" x-on:focus="$event.target.select()" x-on:keydown.enter.prevent="$refs.returnPrice?.focus(); $refs.returnPrice?.select()" class="mx-auto block h-9 w-20 rounded-md border border-(--ui-success)/30 bg-(--ui-surface) px-2 text-center text-sm font-black text-(--ui-success-text) outline-none focus:border-(--ui-success) focus:ring-2 focus:ring-(--ui-success)/30" />
                                </td>@endif
                                <td class="px-2 py-2">
                                    <input x-ref="returnPrice" type="number" min="0" step="0.01" wire:model="selectedPrice" aria-label="سعر الصنف المختار" x-on:focus="$event.target.select()" x-on:keydown.enter.prevent="$refs.returnTotal?.focus(); $refs.returnTotal?.select()" class="mx-auto block h-9 w-28 rounded-md border border-(--ui-border-strong) bg-(--ui-surface) px-2 text-center text-sm font-black text-(--ui-text) outline-none focus:border-(--ui-primary) focus:ring-2 focus:ring-(--ui-primary)/30" />
                                </td>
                                <td class="px-2 py-2">
                                    <input x-ref="returnTotal" type="number" min="0" step="0.01" aria-label="إجمالي الصنف"
                                        data-entry-total
                                        x-effect="if (document.activeElement !== $el) $el.value = $wire.selectedProductId ? Math.max(0, Number($wire.selectedPrice) * Number($wire.selectedQuantity)).toFixed(2) : ''"
                                        x-on:blur="$el.value = $wire.selectedProductId ? Math.max(0, Number($wire.selectedPrice) * Number($wire.selectedQuantity)).toFixed(2) : ''"
                                        x-on:input="const total = Number($event.target.value); const quantity = Number($wire.selectedQuantity); if ($event.target.value !== '' && Number.isFinite(total) && total >= 0 && Number.isFinite(quantity) && quantity > 0) { $wire.selectedPrice = Math.round(total / quantity * 100) / 100; }"
                                        x-on:focus="$event.target.select()" x-on:keydown.enter.prevent="$wire.addSelectedProduct()"
                                        class="mx-auto block h-9 w-28 rounded-md border border-(--ui-border-strong) bg-(--ui-surface) px-2 text-center font-mono text-sm font-black text-(--ui-text) outline-none focus:border-(--ui-primary) focus:ring-2 focus:ring-(--ui-primary)/30" />
                                </td>
                                <td class="px-2 py-2 text-center">
                                    <button type="button" wire:click="addSelectedProduct" wire:loading.attr="disabled" wire:target="addSelectedProduct" title="إضافة السطر (Enter)" class="wp-btn wp-btn-save h-9 px-3 text-xs">
                                        <flux:icon.plus-circle class="size-4" /> إضافة
                                    </button>
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                @if ($productSearch !== '' && ! $selectedProductId)
                    {{-- Like the sales invoice: the suggestions float under the name box (or above it when there is no room below) over the lines. --}}
                    <div data-return-results x-bind:style="dropUp ? { bottom: offset + 'px' } : { top: offset + 'px' }" class="absolute right-12 z-50 w-[min(46rem,calc(100%-3rem))] overflow-hidden rounded-lg border border-(--ui-border) bg-(--ui-surface) shadow-2xl">
                        <div x-ref="returnResults" class="overflow-auto" x-bind:style="{ maxHeight: maxHeight + 'px' }">
                            @if (empty($productResults))
                                <div class="p-4 text-center text-sm font-bold text-(--ui-text-muted)">لا توجد أصناف مطابقة أو لا توجد كمية متاحة لهذا الطرف.</div>
                            @else
                                <table class="w-full text-right text-sm">
                                    <thead data-wp-table-head class="sticky top-0 bg-wp-navy text-xs text-white"><tr><th class="p-2">رقم الصنف</th><th class="p-2">اسم الصنف</th><th class="p-2">السعر</th><th class="p-2">المتاح للإرجاع</th></tr></thead>
                                    <tbody>
                                        @foreach ($productResults as $product)
                                            <tr data-product-result data-return-product wire:key="return-search-{{ $product['id'] }}" x-on:mouseenter="active = {{ $loop->index }}" x-bind:class="active === {{ $loop->index }} ? 'search-result-active' : ''" x-on:mousedown.prevent wire:click="selectProduct({{ $product['id'] }})" class="cursor-pointer border-t border-(--ui-border) hover:bg-(--ui-primary-soft)">
                                                <td class="p-2 font-mono">{{ $product['product_number'] ?: $product['id'] }}</td>
                                                <td class="p-2 font-bold">{{ $product['name'] }}</td>
                                                <td class="p-2 font-mono">{{ number_format((float) ($product['price'] ?? 0), 2) }}</td>
                                                <td class="p-2 tabular-nums">{{ ($product['available'] ?? 0) >= 99999999 ? 'مفتوح' : number_format($product['available'] ?? $product['stock'], 2) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            @endif
                        </div>
                    </div>
                @endif
            </div>

            {{-- ================================================================
                 الملاحظات والإجماليات
            ================================================================= --}}
            @php
                $summaryCell = 'flex min-w-0 flex-col justify-center px-3 py-1.5';
                $summaryLabel = 'truncate text-xs font-bold text-wp-text-muted';
                $summaryValue = 'font-mono text-base font-black tabular-nums text-wp-text';
                $summaryInput = 'h-7 w-full min-w-16 rounded-md border border-wp-border-strong bg-(--ui-surface) px-1.5 text-center font-mono text-sm font-black outline-none focus:border-wp-primary focus:ring-2 focus:ring-wp-primary/20 [appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none';
                $summarySelect = 'h-7 w-full rounded-md border border-wp-border-strong bg-(--ui-surface) px-1 text-xs font-bold outline-none focus:border-wp-primary';
            @endphp
            <div data-return-invoice-summary class="shrink-0 space-y-1 xl:mt-auto">
                <div class="flex flex-col overflow-hidden rounded-lg border border-wp-border bg-(--ui-surface) shadow-sm sm:flex-row">
                    {{-- الأرقام وحقول الخصم والضريبة والدفعة --}}
                    <div class="grid flex-1 grid-cols-2 divide-y divide-(--ui-border) sm:grid-cols-4 sm:divide-y-0 sm:divide-x sm:divide-x-reverse {{ $showTax ? 'xl:grid-cols-5' : 'xl:grid-cols-8' }}">
                        <div class="{{ $summaryCell }}">
                            <span class="{{ $summaryLabel }}">عدد الأصناف</span>
                            <span class="{{ $summaryValue }}">{{ count($lines) }}</span>
                        </div>
                        <div class="{{ $summaryCell }}">
                            <span class="{{ $summaryLabel }}">إجمالي الكمية</span>
                            <span class="{{ $summaryValue }}">{{ number_format($returnQuantity, 2) }}</span>
                        </div>
                        <div class="{{ $summaryCell }}">
                            <span class="{{ $summaryLabel }}">المجموع الفرعي</span>
                            <span class="{{ $summaryValue }}">{{ number_format($totals['subtotal'], 2) }}</span>
                        </div>
                        <div class="{{ $summaryCell }}">
                            <span class="{{ $summaryLabel }}">الخصم</span>
                            <div class="flex gap-1">
                                <input type="number" min="0" step="0.01" wire:model.live.debounce.400ms="discountRate" aria-label="الخصم" class="{{ $summaryInput }} text-(--ui-danger-text)" />
                                <select wire:model.live="discountType" aria-label="نوع الخصم" class="h-7 shrink-0 rounded-md border border-wp-border-strong bg-(--ui-surface) px-1 text-xs font-bold outline-none focus:border-wp-primary"><option value="fixed">مبلغ</option><option value="percentage">%</option></select>
                            </div>
                        </div>
                        <div class="{{ $summaryCell }} bg-(--ui-danger-soft)/60">
                            <span class="truncate text-xs font-bold text-(--ui-danger-text)">الخصم الإجمالي</span>
                            <span class="font-mono text-base font-black tabular-nums text-(--ui-danger-text)">{{ number_format($totals['discount'], 2) }}</span>
                        </div>
                        @if ($showTax)
                            <label class="{{ $summaryCell }}">
                                <span class="{{ $summaryLabel }}">نسبة الضريبة المضمنة %</span>
                                <input type="number" min="0" step="0.01" wire:model.live.debounce.400ms="taxPercent" class="{{ $summaryInput }} text-(--ui-text)" />
                            </label>
                            <div class="{{ $summaryCell }}">
                                <span class="{{ $summaryLabel }}">الضريبة المضمنة</span>
                                <span class="{{ $summaryValue }}">{{ number_format($totals['tax'], 2) }}</span>
                            </div>
                        @endif
                        <label class="{{ $summaryCell }}" title="{{ $isSale ? 'الدفعة المعادة للزبون' : 'الدفعة المستردة من المورد' }}">
                            <span class="{{ $summaryLabel }}">{{ $isSale ? 'الدفعة المعادة للزبون' : 'الدفعة المستردة من المورد' }}</span>
                            <input type="number" min="0" step="0.01" wire:model.live.debounce.800ms="paidAmount" class="{{ $summaryInput }} text-(--ui-text)" />
                        </label>
                        <label class="{{ $summaryCell }}">
                            <span class="{{ $summaryLabel }}">طريقة الدفع</span>
                            <select wire:model="paymentMethod" class="{{ $summarySelect }}"><option value="cash">نقدي</option><option value="card">بطاقة</option><option value="bank_transfer">تحويل بنكي</option><option value="cheque">شيك</option></select>
                        </label>
                        <label for="return-notes" class="{{ $summaryCell }}">
                            <span class="{{ $summaryLabel }}">ملاحظات</span>
                            <input id="return-notes" type="text" wire:model="notes" placeholder="سبب المردود..." class="h-7 w-full rounded-md border border-wp-border-strong bg-(--ui-surface) px-2 text-xs font-semibold text-wp-text outline-none focus:border-wp-primary focus:ring-2 focus:ring-wp-primary/20" />
                        </label>
                    </div>

                    {{-- إجمالي المردود --}}
                    <div data-wp-grand-total class="flex shrink-0 flex-col justify-center border-s-[3px] border-(--ui-primary) bg-(--ui-primary-soft) px-4 py-1.5 text-(--ui-text) sm:min-w-52">
                        <div class="flex items-baseline justify-between gap-3">
                            <span class="text-xs font-black text-(--ui-primary-text)">إجمالي المردود</span>
                            <span class="font-mono text-xl font-black tabular-nums">{{ number_format($totals['total'], 2) }}</span>
                        </div>
                        @if ($selectedPartyId)
                            <div class="return-balance-summary flex w-full justify-between gap-3 text-xs font-bold text-(--ui-text-secondary)" style="position: static !important; inset: auto !important; width: 100% !important;">
                                <span>الرصيد بعد الدفعة</span><strong class="font-mono text-(--ui-text)">{{ number_format($totals['balance'], 2) }}</strong>
                            </div>
                        @endif
                    </div>
                </div>
                <div class="px-1 text-xs font-bold text-wp-warning">سيُسجل المبلغ على حساب {{ $isSale ? 'الزبون ويعاد الصنف السليم إلى المخزون' : 'المورد ويخصم الصنف من المخزون' }}.</div>
            </div>

        </fieldset>

        {{-- ================================================================
             اختصارات لوحة المفاتيح
        ================================================================= --}}
        <div data-wp-shortcuts class="mt-2 flex shrink-0 flex-wrap items-center gap-x-4 gap-y-1.5 rounded-lg border border-(--ui-border) bg-(--ui-surface) px-3 py-1.5 text-xs font-semibold text-(--ui-text-secondary)">
            <span class="inline-flex items-center gap-1.5 text-(--ui-primary-text)"><flux:icon.question-mark-circle class="size-4" /> اختصارات لوحة المفاتيح</span>
            <span><kbd class="wp-kbd">Enter</kbd> اختيار / إضافة السطر</span>
            <span><kbd class="wp-kbd">↑ ↓</kbd> التنقل في النتائج</span>
            <span><kbd class="wp-kbd">F3</kbd> حفظ</span>
            <span><kbd class="wp-kbd">F6</kbd> حفظ وطباعة</span>
            <span><kbd class="wp-kbd">Shift+F2</kbd> جديد</span>
            <span><kbd class="wp-kbd">F7</kbd> استعلام</span>
            <span><kbd class="wp-kbd">F9</kbd> الصنف</span>
        </div>
    </div>
    {{-- Fixed keys keep these child components attached across the page re-renders. --}}
    <livewire:product-history :key="'returns-product-history-singleton'" />
    <livewire:product-price-history-modal :key="'returns-price-history-singleton'" />
</flux:main>

@script
<script>
    $wire.on('share-return-pdf', async ({ url, filename }) => {
        try {
            const response = await fetch(url, { credentials: 'same-origin' });
            if (!response.ok) throw new Error('PDF download failed');
            const file = new File([await response.blob()], filename, { type: 'application/pdf' });
            if (navigator.canShare?.({ files: [file] })) {
                await navigator.share({ files: [file], title: 'فاتورة مردود' });
            } else {
                const download = URL.createObjectURL(file);
                const link = document.createElement('a');
                link.href = download;
                link.download = filename;
                link.click();
                setTimeout(() => URL.revokeObjectURL(download), 10000);
                $wire.set('successMessage', 'تم تنزيل PDF. يمكنك إرفاق الملف في واتساب.');
            }
        } catch (error) {
            if (error.name !== 'AbortError') $wire.set('errorMessage', 'تعذرت المشاركة. استخدم زر تنزيل PDF.');
        }
    });
</script>
@endscript
