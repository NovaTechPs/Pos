<?php

use Livewire\Component;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Payment;
use App\Models\Party;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\Product;
use App\Services\DataScope;
use App\Services\DeviceRecords;
use App\Services\ScannedCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

new class extends Component {

    /*
    |--------------------------------------------------------------------------
    | الفاتورة
    |--------------------------------------------------------------------------
    */

    public ?int $currentPurchaseId = null;

    public bool $invoiceEditMode = true;

    public string $invoiceNumber = '';

    public string $invoiceDate = '';

    /** The deleted purchase invoice being restored from the bin: saving brings it back under its old number. */
    #[\Livewire\Attributes\Locked]
    public ?int $restoringPurchaseId = null;

    public ?int $selectedBranchId = null;

    public ?int $purchaseBranchFilter = null;

    public ?int $selectedSupplierId = null;

    public string $supplierSearch = '';

    public string $rowSearch = '';

    /** الرقم أو الباركود الذي يُدخل مباشرةً لاختيار الصنف. */
    public string $productLookup = '';

    public ?int $selectedProductId = null;

    #[\Livewire\Attributes\Locked]
    public ?string $editingCartKey = null;

    public string $selectedProductName = '';

    public float $selectedPurchasePrice = 0.0;

    public float $selectedRetailPrice = 0.0;

    public float $selectedStock = 0.0;

    public float $selectedQuantity = 1.0;

    /** Free (bonus) units received with the line: they enter stock and spread the line cost. */
    public float $selectedBonus = 0.0;

    public float $selectedDiscount = 0.0;

    public array $cart = [];

    /** The purchase saved during this request, so «PDF» can download it after the screen moves to a new invoice. */
    private ?int $justSavedPurchaseId = null;

    public float $discount = 0.0;

    public string $discountType = 'fixed';

    public ?float $paidAmount = 0.0;

    public string $paymentMethod = 'cash';

    public string $settlementAmount = '';

    public string $settlementNotes = '';

    public string $settlementDate = '';

    public bool $showSettlementModal = false;

    public bool $showNewInvoiceModal = false;

    public string $notes = '';

    /*
    |--------------------------------------------------------------------------
    | البحث والتنقل بين الفواتير
    |--------------------------------------------------------------------------
    */

    public string $searchPurchaseQuery = '';

    public bool $showPurchaseSearch = false;

    public bool $showPriceUpdateModal = false;

    /** With the moving average on, the cost is recalculated on save instead of offered in the price prompt. */
    public bool $movingAverageCost = false;

    #[\Livewire\Attributes\Locked]
    public ?int $priceUpdateBranchId = null;

    /** @var array<int, array{name: string, purchase_cost: float, current_cost: float, retail_price: float}> */
    #[\Livewire\Attributes\Locked]
    public array $priceUpdateCandidates = [];

    /** @var array<int, array{cost: bool, retail: bool}> */
    public array $priceUpdateSelections = [];

    /** @var array<int, float|string> */
    public array $priceUpdateRetailPrices = [];

    /*
    |--------------------------------------------------------------------------
    | رسائل
    |--------------------------------------------------------------------------
    */

    public ?string $errorMessage = null;

    public ?string $successMessage = null;

    /*
    |--------------------------------------------------------------------------
    | Mount
    |--------------------------------------------------------------------------
    */

    /** Stores that sell goods that expire record the expiry date of each purchased line. */
    public bool $trackExpiry = false;

    public function mount(): void
    {
        $this->trackExpiry = TenantSetting::getBool((int) $this->tenantId(), 'track_expiry');
        $this->selectedBranchId = $this->resolveBranchId();
        $this->purchaseBranchFilter = null;
        $this->startNewInvoice(false);

        $purchaseId = request()->integer('purchase');
        if ($purchaseId > 0) {
            $this->loadPurchase($purchaseId);
        }

        if (request()->integer('restore') > 0) {
            $this->openDeletedInvoice(request()->integer('restore'), true);
        } elseif (request()->integer('copy') > 0) {
            $this->openDeletedInvoice(request()->integer('copy'), false);
        }
    }

    /**
     * Opens a deleted purchase invoice from the bin as a new, unsaved invoice whose date can be changed.
     * Restoring keeps its number and date; copying gives it a new number and today's date. Its payment
     * vouchers are not brought back, so what was paid is entered again.
     */
    public function openDeletedInvoice(int $purchaseId, bool $restore): void
    {
        $this->authorize('purchases.create');
        if ($this->refusedOnDevice('استرجاع فواتير المشتريات المحذوفة ونسخها من النظام المركزي.')) {
            return;
        }
        $purchase = app(\App\Services\DeletedInvoiceBin::class)->trashedPurchase(auth()->user(), (int) $this->tenantId(), $purchaseId);
        if (! $purchase) {
            $this->errorMessage = 'فاتورة المشتريات المحذوفة غير موجودة أو ليست ضمن نطاقك.';

            return;
        }

        $this->startNewInvoice(false);
        $this->selectedBranchId = $purchase->branch_id;
        $this->selectedSupplierId = $purchase->supplier_id;
        $this->supplierSearch = $purchase->supplier_id
            ? (string) Party::query()->where('tenant_id', $this->tenantId())->whereKey($purchase->supplier_id)->value('name')
            : '';
        $this->notes = (string) ($purchase->notes ?? '');
        $this->cart = $this->cartFromPurchase((int) $purchase->id);
        $this->restoringPurchaseId = $restore ? (int) $purchase->id : null;
        if ($restore) {
            $this->invoiceNumber = (string) $purchase->reference_number;
            $this->invoiceDate = \Carbon\Carbon::parse($purchase->invoice_date ?? $purchase->created_at ?? now())->format('Y-m-d');
        }
        $this->successMessage = $restore
            ? "تم فتح فاتورة المشتريات المحذوفة {$purchase->reference_number} للاسترجاع. غيّر التاريخ إن أردت ثم احفظها."
            : "تم نسخ فاتورة المشتريات المحذوفة {$purchase->reference_number} إلى فاتورة جديدة. راجعها ثم احفظها.";
    }

    /*
    |--------------------------------------------------------------------------
    | Tenant / Branch
    |--------------------------------------------------------------------------
    */

    private function tenantId(): ?int
    {
        $user = auth()->user();

        $tenantId = session('active_tenant_id');

        if ($tenantId) {
            return (int) $tenantId;
        }

        if ($user?->tenant_id) {
            return (int) $user->tenant_id;
        }

        if ($user && method_exists($user, 'tenants')) {
            $tenant = $user->tenants()->first();

            if ($tenant) {
                return (int) $tenant->id;
            }
        }

        return null;
    }

    private function resolveBranchId(): ?int
    {
        $tenantId = $this->tenantId();
        $user = auth()->user();

        if (!$tenantId) {
            return null;
        }

        if ($user?->isTenantOwner() || $user?->isSaaSAdmin()) {
            $activeBranchId = $user->activeBranchId();

            if ($activeBranchId && Branch::query()->where('tenant_id', $tenantId)->whereKey($activeBranchId)->exists()) {
                return $activeBranchId;
            }
        } elseif ($user?->branch_id) {
            return (int) $user->branch_id;
        }

        $sessionBranchId = session('active_branch_id');

        if ($sessionBranchId && Branch::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($sessionBranchId)
            ->exists()) {
            return (int) $sessionBranchId;
        }

        return Branch::query()
            ->where('tenant_id', $tenantId)
            ->orderBy('id')
            ->value('id');
    }

    public function updatedSelectedBranchId($value): void
    {
        $tenantId = $this->tenantId();
        $user = auth()->user();

        if (!$tenantId) {
            $this->selectedBranchId = null;
            return;
        }

        if ($user?->branch_id && ! $user->isTenantOwner() && ! $user->isSaaSAdmin()) {
            $this->selectedBranchId = (int) $user->branch_id;
            return;
        }

        if ($user?->isTenantOwner() || $user?->isSaaSAdmin()) {
            $this->selectedBranchId = $user->activeBranchId();
            return;
        }

        $branchId = (int) $value;

        $valid = Branch::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($branchId)
            ->exists();

        if (!$valid) {
            $this->selectedBranchId = $this->resolveBranchId();
            $this->errorMessage = 'الفرع المحدد غير صالح لهذا المتجر.';
            return;
        }

        session(['active_branch_id' => $branchId]);

        $this->selectedProductId = null;
        $this->selectedProductName = '';
        $this->selectedPurchasePrice = 0;
        $this->selectedRetailPrice = 0;
        $this->selectedStock = 0;
        $this->productLookup = '';
        $this->rowSearch = '';
    }

    public function updatedPurchaseBranchFilter($value): void
    {
        $branchId = $value === '' || $value === null ? null : (int) $value;
        $allowed = $this->purchaseBranchChoices();
        if ($branchId && (($allowed !== null && ! in_array($branchId, $allowed, true)) || ! Branch::query()->where('tenant_id', $this->tenantId())->whereKey($branchId)->exists())) {
            $this->purchaseBranchFilter = null;
            $this->errorMessage = 'الفرع المحدد غير صالح لهذا المتجر.';
            return;
        }

        $this->purchaseBranchFilter = $branchId;
    }

    private function dataScope(): DataScope
    {
        return app(DataScope::class);
    }

    /**
     * Purchases the user may see under their data scope («فواتير المشتريات»: per branch, all or only their
     * own), narrowed to the branch chosen in the purchase list.
     */
    private function visiblePurchases($query, string $prefix = '')
    {
        // These queries read the table directly, so nothing else leaves the deleted invoices out.
        return $this->purchasesInScope($query->whereNull($prefix.'deleted_at'), $prefix);
    }

    /** Saved and deleted purchases alike, within the user's data scope and the chosen branch. */
    private function purchasesInScope($query, string $prefix = '')
    {
        $this->dataScope()->apply($query, auth()->user(), 'purchases', $prefix.'branch_id', $prefix.'created_by');

        return $query->when($this->purchaseBranchFilter, fn ($query, $branchId) => $query->where($prefix.'branch_id', $branchId));
    }

    /** Editing, deleting and adding payments to a saved purchase. */
    /**
     * On a desktop device (edge mode) purchase invoices are saved, then uploaded, and may change until then;
     * changing uploaded ones, settlement vouchers and selling prices stay on the central system, like saved sales invoices.
     */
    private function refusedOnDevice(string $message): bool
    {
        if (! app(DeviceRecords::class)->enabled()) {
            return false;
        }
        $this->errorMessage = $message;
        $this->dispatch('toast', type: 'error', message: $message);

        return true;
    }

    /** On a device the open invoice may change only until it is sent to the server; tells the user when it was. */
    private function purchaseAlreadySent(): bool
    {
        $device = app(DeviceRecords::class);

        return $this->currentPurchaseId && $device->enabled() && ! $device->waitingPurchase((int) $this->currentPurchaseId)
            && $this->refusedOnDevice(DeviceRecords::PURCHASE_SENT);
    }

    private function mayChangePurchase(object $purchase): bool
    {
        return $this->dataScope()->canChange(auth()->user(), 'purchases', $purchase->branch_id ? (int) $purchase->branch_id : null, $purchase->created_by ? (int) $purchase->created_by : null);
    }

    /** Branches the user may browse purchases in; null means every branch. @return list<int>|null */
    private function purchaseBranchChoices(): ?array
    {
        $user = auth()->user();

        return $user ? $this->dataScope()->visibleBranchIds($user, 'purchases') : null;
    }

    /*
    |--------------------------------------------------------------------------
    | فاتورة جديدة
    |--------------------------------------------------------------------------
    */

    /**
     * «جديد» / Shift+F2 / Esc: a saved invoice opened only for viewing, or an empty one, moves on at once;
     * otherwise the user chooses to save it, empty it, or go back.
     */
    public function requestNewInvoice(): void
    {
        if ($this->showSettlementModal || $this->showPriceUpdateModal) {
            return;
        }

        $viewingSavedInvoice = $this->currentPurchaseId && ! $this->invoiceEditMode;
        $hasUnsavedWork = $this->cart !== [] || $this->selectedSupplierId || trim($this->notes) !== '' || $this->discount > 0;
        if ($viewingSavedInvoice || (! $this->currentPurchaseId && ! $hasUnsavedWork)) {
            $this->startNewInvoice(false);

            return;
        }

        $this->showNewInvoiceModal = true;
    }

    public function discardAndStartNewInvoice(): void
    {
        if (! $this->showNewInvoiceModal) {
            return;
        }

        $this->startNewInvoice(false);
    }

    public function saveAndStartNewInvoice(): void
    {
        if (! $this->showNewInvoiceModal) {
            return;
        }

        $this->showNewInvoiceModal = false;
        $this->saveInvoice();
    }

    public function cancelNewInvoiceDialog(): void
    {
        $this->showNewInvoiceModal = false;
    }

    public function startNewInvoice(bool $showMessage = true): void
    {
        $this->showNewInvoiceModal = false;
        $this->invoiceEditMode = true;
        $this->currentPurchaseId = null;
        $this->restoringPurchaseId = null;
        $this->invoiceNumber = $this->makeInvoiceNumber();
        $this->invoiceDate = now()->format('Y-m-d');

        $this->selectedSupplierId = null;
        $this->supplierSearch = '';

        $this->productLookup = '';
        $this->rowSearch = '';
        $this->selectedProductId = null;
        $this->selectedProductName = '';
        $this->selectedPurchasePrice = 0.0;
        $this->selectedRetailPrice = 0.0;
        $this->selectedStock = 0.0;
        $this->selectedQuantity = 1.0;
        $this->selectedDiscount = 0.0;
        $this->selectedBonus = 0.0;
        $this->editingCartKey = null;

        $this->cart = [];
        $this->discount = 0.0;
        $this->discountType = 'fixed';
        $this->paidAmount = 0.0;
        $this->paymentMethod = 'cash';
        $this->notes = '';
        $this->searchPurchaseQuery = '';
        $this->showPurchaseSearch = false;
        $this->errorMessage = null;

        if ($showMessage) {
            $this->successMessage = 'تم فتح فاتورة مشتريات جديدة.';
        } else {
            $this->successMessage = null;
        }

        $this->dispatch('focus-supplier-search');
    }

    private function makeInvoiceNumber(): string
    {
        $tenantId = $this->tenantId();

        return $tenantId ? \App\Services\PurchaseInvoiceNumber::next((int) $tenantId) : '';
    }

    /*
    |--------------------------------------------------------------------------
    | المورد
    |--------------------------------------------------------------------------
    */

    public function selectSupplier(int $supplierId): void
    {
        $tenantId = $this->tenantId();

        if (!$tenantId) {
            $this->errorMessage = 'لم يتم تحديد المتجر الحالي.';
            return;
        }

        $supplier = Party::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('type', ['customer', 'supplier', 'both'])
            ->where('is_active', true)
            ->find($supplierId);

        if (!$supplier) {
            $this->errorMessage = 'المورد المحدد غير صالح.';
            return;
        }

        $this->selectedSupplierId = $supplier->id;
        $this->supplierSearch = $supplier->name;
        $this->errorMessage = null;

        $this->dispatch('focus-product-search');
    }

    public function clearSupplier(): void
    {
        $this->selectedSupplierId = null;
        $this->supplierSearch = '';
        $this->dispatch('focus-supplier-search');
    }

    /*
    |--------------------------------------------------------------------------
    | المنتج
    |--------------------------------------------------------------------------
    */

    private function ensureInvoiceEditable(): bool
    {
        if ($this->currentPurchaseId && ! $this->invoiceEditMode) {
            $this->errorMessage = 'الفاتورة محفوظة للعرض فقط. اضغط «تعديل» قبل تغيير الأصناف.';

            return false;
        }

        return true;
    }

    /**
     * Sets the invoice discount from what was typed, accepting «5,5» and Arabic digits.
     */
    public function setInvoiceDiscount(mixed $value): void
    {
        if (! $this->ensureInvoiceEditable()) {
            return;
        }

        $number = \App\Services\DecimalInput::parse($value);
        if ($number === null || $number < 0) {
            $this->errorMessage = 'أدخل قيمة خصم صحيحة.';

            return;
        }

        $this->discount = round($number, 2);
    }

    public function selectProduct(int $productId): void
    {
        if (! $this->ensureInvoiceEditable()) {
            return;
        }

        $tenantId = $this->tenantId();
        $branchId = $this->selectedBranchId ?: $this->resolveBranchId();

        if (!$tenantId) {
            $this->errorMessage = 'لم يتم تحديد المتجر الحالي.';
            return;
        }

        $product = Product::query()
            ->where('tenant_id', $tenantId)
            ->with([
                'branchProducts' => fn ($query) => $query->where('branch_id', $branchId),
            ])
            ->find($productId);

        if (!$product) {
            $this->errorMessage = 'المادة المحددة غير متاحة.';
            return;
        }

        $branchProduct = $product->branchProducts->first();

        $this->selectedProductId = $product->id;
        $this->selectedProductName = $product->name;
        $this->selectedPurchasePrice = (float) ($product->cost_price ?? 0);
        $this->selectedRetailPrice = (float) ($branchProduct?->retail_price ?? 0);
        $this->selectedStock = (float) ($branchProduct?->stock_quantity ?? 0);
        $this->selectedQuantity = $this->editingCartKey !== null
            ? (float) ($this->cart[$this->editingCartKey]['quantity'] ?? 1)
            : 1.0;
        $this->productLookup = (string) ($product->product_number ?? '');
        $this->rowSearch = $product->name;
        $this->errorMessage = null;

        $this->dispatch('purchase-product-selected');
        $this->dispatch('focus-quantity');
    }

    public function addProductFromSearch(int $productId): void
    {
        if (! $this->ensureInvoiceEditable()) {
            return;
        }

        $this->selectProduct($productId);
    }

    public function updatedRowSearch(string $value): void
    {
        if (
            trim($value) !== ''
            && (! $this->currentPurchaseId || $this->invoiceEditMode)
            && $this->selectProductByBarcode($value)
        ) {
            return;
        }

        if ($this->selectedProductId && trim($value) !== $this->selectedProductName) {
            $this->selectedProductId = null;
            $this->selectedProductName = '';
            $this->productLookup = '';
            $this->selectedPurchasePrice = 0;
            $this->selectedRetailPrice = 0;
            $this->selectedStock = 0;
            $this->selectedQuantity = 1;
            $this->selectedBonus = 0.0;
        $this->selectedBonus = 0.0;
            $this->selectedDiscount = 0.0;
        $this->selectedBonus = 0.0;
        }
    }

    public function selectProductByBarcode(string $barcode, bool $allowShortProductNumber = false): bool
    {
        if (! $this->ensureInvoiceEditable()) {
            return false;
        }

        $barcode = trim($barcode);
        $tenantId = $this->tenantId();

        if ($barcode === '' || mb_strlen($barcode) > 100 || ! $tenantId) {
            return false;
        }

        $productId = Product::query()
            ->where('tenant_id', $tenantId)
            ->where(function ($query) use ($barcode, $tenantId): void {
                $query->where('product_number', $barcode)
                    ->orWhereHas('barcodes', fn ($barcodeQuery) => $barcodeQuery
                        ->where('tenant_id', $tenantId)
                        ->where('barcode', $barcode));
            })
            ->value('id');

        if (! $productId) {
            $shortProductNumbers = $allowShortProductNumber ? $this->shortGeneratedProductNumbers($barcode) : [];

            if ($shortProductNumbers !== []) {
                $matchingProductIds = Product::query()
                    ->where('tenant_id', $tenantId)
                    ->whereIn(DB::raw('LOWER(product_number)'), $shortProductNumbers)
                    ->limit(2)
                    ->pluck('id');

                $productId = $matchingProductIds->count() === 1 ? $matchingProductIds->first() : null;
            }

            if (! $productId) {
                return false;
            }
        }

        $this->selectProduct((int) $productId);

        return true;
    }

    /**
     * @return array<int, string>
     */
    private function shortGeneratedProductNumbers(string $value): array
    {
        $digits = strtr(trim($value), [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);

        if (preg_match('/^\d{1,8}$/', $digits) !== 1) {
            return [];
        }

        $number = ltrim($digits, '0') ?: '0';

        return collect(range(strlen($number), 8))
            ->map(fn (int $length): string => 'i'.str_pad($number, $length, '0', STR_PAD_LEFT))
            ->all();
    }

    public function scanBarcodeToCart(string $barcode, bool $allowShortProductNumber = false): bool
    {
        if (! $this->ensureInvoiceEditable()) return false;
        $tenantId = $this->tenantId();
        $barcode = trim($barcode);
        if (! $tenantId || $barcode === '' || mb_strlen($barcode) > 100) return false;

        // A scan only fills the entry row and moves to the quantity; the line is added
        // after the quantity and cost are confirmed, like a product picked by name.
        if ($this->selectProductByBarcode($barcode, $allowShortProductNumber)) {
            return true;
        }

        // A scanner on an Arabic keyboard layout types the code as Arabic letters; read them as the English keys.
        $englishBarcode = ScannedCode::toEnglishLayout($barcode);
        if ($englishBarcode !== $barcode && $this->selectProductByBarcode($englishBarcode, $allowShortProductNumber)) {
            return true;
        }

        // The live search may already have picked the scanned product before Enter arrived.
        if ($this->selectedProductId && trim($this->rowSearch) === $this->selectedProductName) {
            $this->dispatch('focus-quantity');

            return true;
        }

        return false;
    }

    // Pass current DOM values in one request so blur/morphing cannot lose edits.
    public function commitRowWithValues($quantity, $price, $discount = 0, $bonus = null): void
    {
        if (! $this->ensureInvoiceEditable()) {
            return;
        }

        if (! is_numeric($quantity) || ! is_numeric($price)
            || ! is_finite((float) $quantity) || ! is_finite((float) $price)
            || (float) $quantity <= 0 || (float) $price < 0) {
            $this->errorMessage = 'تحقق من الكمية وسعر التكلفة.';
            return;
        }

        $discount = $discount === null || $discount === '' ? 0 : $discount;
        if (! is_numeric($discount) || ! is_finite((float) $discount) || (float) $discount < 0) {
            $this->errorMessage = 'الخصم يجب ألا يكون سالباً.';
            return;
        }

        $this->selectedQuantity = round((float) $quantity, 2);
        $this->selectedPurchasePrice = round((float) $price, 2);
        $this->selectedDiscount = round((float) $discount, 2);
        if ($bonus !== null && $bonus !== '') {
            if (! is_numeric($bonus) || ! is_finite((float) $bonus) || (float) $bonus < 0) {
                $this->errorMessage = 'البونص يجب ألا يكون سالباً.';
                return;
            }
            $this->selectedBonus = round((float) $bonus, 2);
        }
        if ($this->selectedQuantity <= 0) {
            $this->errorMessage = 'الكمية يجب أن تكون أكبر من صفر.';
            return;
        }
        $this->commitRowToCart();
    }

    public function commitRowToCart(): void
    {
        if (! $this->ensureInvoiceEditable()) {
            return;
        }

        if (!$this->selectedProductId) {
            $this->dispatch('focus-product-search');
            return;
        }

        if ($this->selectedPurchasePrice < 0) {
            $this->errorMessage = 'سعر التكلفة غير صالح.';
            return;
        }

        if ($this->selectedQuantity <= 0) {
            $this->errorMessage = 'الكمية يجب أن تكون أكبر من صفر.';
            return;
        }

        if ($this->selectedBonus < 0) {
            $this->errorMessage = 'البونص يجب ألا يكون سالباً.';
            return;
        }

        $wasEditingCartItem = $this->editingCartKey !== null;
        if ($wasEditingCartItem && ! isset($this->cart[$this->editingCartKey])) {
            $this->errorMessage = 'تعذر العثور على سطر الفاتورة المراد تعديله.';
            $this->editingCartKey = null;
            return;
        }

        $cartKey = $this->editingCartKey ?? ($this->selectedProductId . '-' . Str::uuid()->toString());

        $this->cart[$cartKey] = [
            'id' => $this->selectedProductId,
            'name' => $this->selectedProductName,
            'price' => round((float) $this->selectedPurchasePrice, 2),
            'retail_price' => round((float) $this->selectedRetailPrice, 2),
            'quantity' => round((float) $this->selectedQuantity, 2),
            'discount' => round(min(max(0, (float) $this->selectedDiscount), (float) $this->selectedPurchasePrice * (float) $this->selectedQuantity), 2),
            'bonus' => round(max(0, (float) $this->selectedBonus), 2),
            'stock' => round((float) $this->selectedStock, 2),
            // Replacing a line keeps the expiry date already entered for it.
            'expiry_date' => $wasEditingCartItem ? ($this->cart[$cartKey]['expiry_date'] ?? null) : null,
        ];

        $productId = $this->selectedProductId;
        $purchaseCost = $this->unitCostWithBonus($this->cart[$cartKey]);
        $branchId = $this->selectedBranchId ?: $this->resolveBranchId();

        $this->selectedProductId = null;
        $this->selectedProductName = '';
        $this->selectedPurchasePrice = 0.0;
        $this->selectedRetailPrice = 0.0;
        $this->selectedStock = 0.0;
        $this->selectedQuantity = 1.0;
        $this->selectedDiscount = 0.0;
        $this->selectedBonus = 0.0;
        $this->productLookup = '';
        $this->rowSearch = '';
        $this->editingCartKey = null;
        $this->errorMessage = null;

        $this->preparePriceUpdateCandidate($productId, $purchaseCost, $branchId);

        $this->dispatch('toast', type: 'success', message: $wasEditingCartItem ? 'تم استبدال الصنف في الفاتورة.' : 'تمت إضافة الصنف إلى الفاتورة.');
        $this->dispatch('focus-product-search');
    }

    public function removeItem(string $cartKey): void
    {
        if (! $this->ensureInvoiceEditable()) {
            return;
        }

        if (!isset($this->cart[$cartKey])) {
            return;
        }

        unset($this->cart[$cartKey]);

        if ($this->editingCartKey === $cartKey) {
            $this->cancelCartItemEdit();
        }
    }

    public function editCartItem(string $cartKey): void
    {
        if (! $this->ensureInvoiceEditable() || ! isset($this->cart[$cartKey])) {
            return;
        }

        $this->editingCartKey = $cartKey;
        $this->selectedProductId = null;
        $this->selectedProductName = '';
        $this->selectedPurchasePrice = 0.0;
        $this->selectedRetailPrice = 0.0;
        $this->selectedStock = 0.0;
        $this->selectedQuantity = (float) $this->cart[$cartKey]['quantity'];
        $this->selectedBonus = (float) ($this->cart[$cartKey]['bonus'] ?? 0);
        $this->productLookup = '';
        $this->rowSearch = '';
        $this->errorMessage = null;
        $this->dispatch('focus-product-search');
    }

    public function cancelCartItemEdit(): void
    {
        $this->editingCartKey = null;
        $this->selectedProductId = null;
        $this->selectedProductName = '';
        $this->selectedPurchasePrice = 0.0;
        $this->selectedRetailPrice = 0.0;
        $this->selectedStock = 0.0;
        $this->selectedQuantity = 1.0;
        $this->selectedDiscount = 0.0;
        $this->selectedBonus = 0.0;
        $this->productLookup = '';
        $this->rowSearch = '';
        $this->dispatch('focus-product-search');
    }

    public function updateItemQuantity(string $cartKey, $quantity): void
    {
        if (! $this->ensureInvoiceEditable()) {
            return;
        }

        if (!isset($this->cart[$cartKey])) {
            return;
        }

        $quantity = (float) $quantity;

        if ($quantity <= 0) {
            unset($this->cart[$cartKey]);
            return;
        }

        $this->cart[$cartKey]['quantity'] = round($quantity, 2);
        unset($this->cart[$cartKey]['total_override']);
    }

    public function incrementItem(string $cartKey): void
    {
        if (! $this->ensureInvoiceEditable()) {
            return;
        }

        if (!isset($this->cart[$cartKey])) {
            return;
        }

        $this->cart[$cartKey]['quantity'] = round(
            (float) $this->cart[$cartKey]['quantity'] + 1,
            2
        );
        unset($this->cart[$cartKey]['total_override']);
    }

    public function decrementItem(string $cartKey): void
    {
        if (! $this->ensureInvoiceEditable()) {
            return;
        }

        if (!isset($this->cart[$cartKey])) {
            return;
        }

        $quantity = round(
            (float) $this->cart[$cartKey]['quantity'] - 1,
            2
        );

        if ($quantity <= 0) {
            unset($this->cart[$cartKey]);
            return;
        }

        $this->cart[$cartKey]['quantity'] = $quantity;
        unset($this->cart[$cartKey]['total_override']);
    }

    public function updateItemExpiry(string $cartKey, ?string $date): void
    {
        if (! $this->ensureInvoiceEditable() || ! isset($this->cart[$cartKey])) {
            return;
        }
        $date = trim((string) $date);
        $valid = $date !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
        $this->cart[$cartKey]['expiry_date'] = $valid ? $date : null;
    }

    public function updateItemPrice(string $cartKey, $price): void
    {
        if (! $this->ensureInvoiceEditable()) {
            return;
        }

        if (!isset($this->cart[$cartKey])) {
            return;
        }

        $updatedPrice = max(0, round((float) $price, 2));
        $priceChanged = abs((float) $this->cart[$cartKey]['price'] - $updatedPrice) >= 0.005;
        $this->cart[$cartKey]['price'] = $updatedPrice;
        unset($this->cart[$cartKey]['total_override']);

        if ($priceChanged) {
            $this->preparePriceUpdateCandidate((int) $this->cart[$cartKey]['id'], $this->unitCostWithBonus($this->cart[$cartKey]), $this->selectedBranchId ?: $this->resolveBranchId());
        }
    }

    public function updateItemTotal(string $cartKey, mixed $total): void
    {
        if (! $this->ensureInvoiceEditable()) {
            return;
        }

        if (!isset($this->cart[$cartKey])) {
            return;
        }

        $quantity = (float) $this->cart[$cartKey]['quantity'];
        if (! is_numeric($total) || ! is_finite((float) $total) || (float) $total < 0 || ! is_finite($quantity) || $quantity <= 0) {
            return;
        }

        $lineTotal = round((float) $total, 2);
        $discount = max(0, (float) ($this->cart[$cartKey]['discount'] ?? 0));
        $this->updateItemPrice($cartKey, ($lineTotal + $discount) / $quantity);
        $this->cart[$cartKey]['total_override'] = $lineTotal;
    }

    public function updateItemBonus(string $cartKey, mixed $bonus): void
    {
        if (! $this->ensureInvoiceEditable() || ! isset($this->cart[$cartKey])) {
            return;
        }

        $this->cart[$cartKey]['bonus'] = is_numeric($bonus) && is_finite((float) $bonus) ? max(0, round((float) $bonus, 2)) : 0.0;
    }

    /**
     * Cost of one received unit: the line total spread over the bought and the bonus units.
     *
     * @param  array<string, mixed>  $item
     */
    private function unitCostWithBonus(array $item): float
    {
        $quantity = max(0, (float) ($item['quantity'] ?? 0));
        $received = $quantity + max(0, (float) ($item['bonus'] ?? 0));
        if ($received <= 0) {
            return round(max(0, (float) ($item['price'] ?? 0)), 2);
        }
        $lineTotal = isset($item['total_override'])
            ? max(0, (float) $item['total_override'])
            : max(0, max(0, (float) ($item['price'] ?? 0)) * $quantity - max(0, (float) ($item['discount'] ?? 0)));

        return round($lineTotal / $received, 2);
    }

    public function updateItemDiscount(string $cartKey, $discount): void
    {
        if (! $this->ensureInvoiceEditable()) {
            return;
        }

        if (!isset($this->cart[$cartKey])) {
            return;
        }

        $this->cart[$cartKey]['discount'] = max(0, round((float) $discount, 2));
        unset($this->cart[$cartKey]['total_override']);
    }

    /*
    |--------------------------------------------------------------------------
    | الحسابات
    |--------------------------------------------------------------------------
    */

    private function calculateTotals(): array
    {
        $subtotal = 0.0;
        $totalQuantity = 0.0;

        foreach ($this->cart as $item) {
            $price = max(0, (float) ($item['price'] ?? 0));
            $quantity = max(0, (float) ($item['quantity'] ?? 0));
            $lineDiscount = max(0, (float) ($item['discount'] ?? 0));

            $lineTotal = isset($item['total_override'])
                ? max(0, (float) $item['total_override'])
                : max(0, ($price * $quantity) - $lineDiscount);

            $subtotal += $lineTotal;
            $totalQuantity += $quantity;
        }

        $base = max(0, $subtotal);

        $invoiceDiscount = $this->discountType === 'percentage'
            ? min($base, $base * (max(0, $this->discount) / 100))
            : min($base, max(0, $this->discount));

        $grandTotal = max(0, $base - $invoiceDiscount);

        $payment = max(0, (float) $this->paidAmount);
        $paid = min($payment, $grandTotal);

        $remaining = max(0, round($grandTotal - $paid, 2));

        $paymentStatus = $remaining <= 0.009
            ? 'paid'
            : ($paid > 0 ? 'partial' : 'unpaid');

        return [
            'subtotal' => round($base, 2),
            'discount' => round($invoiceDiscount, 2),
            'tax' => 0.0,
            'total' => round($grandTotal, 2),
            'paid' => round($paid, 2),
            'payment' => round($payment, 2),
            'outstanding' => round($grandTotal - $payment, 2),
            'remaining' => round($remaining, 2),
            'payment_status' => $paymentStatus,
            'total_quantity' => round($totalQuantity, 2),
        ];
    }

    /**
     * Moves branch stock by the difference between what this purchase already added and what it should add now.
     * What it already added comes from its stock movements; a purchase saved before stock movements were recorded
     * (or imported) has none, so its previously saved lines are used instead, never counting them as zero.
     *
     * @param  array<int, float>  $previousQuantities  product id => quantity saved on the purchase before this edit
     */
    private function synchronizePurchaseStock(int $tenantId, int $purchaseId, int $branchId, array $previousQuantities = [], ?int $previousBranchId = null): void
    {
        $desiredQuantities = [];

        foreach ($this->cart as $item) {
            $productId = (int) ($item['id'] ?? 0);
            $quantity = max(0, (float) ($item['quantity'] ?? 0)) + max(0, (float) ($item['bonus'] ?? 0));

            if ($productId > 0 && $quantity > 0) {
                $desiredQuantities[$productId] = ($desiredQuantities[$productId] ?? 0) + $quantity;
            }
        }

        $recordedMovements = DB::table('stock_movements')
            ->where('tenant_id', $tenantId)
            ->where('source_type', 'purchase')
            ->where('source_id', $purchaseId)
            ->get(['branch_id', 'product_id', 'quantity']);

        $recordedQuantities = [];

        foreach ($recordedMovements as $movement) {
            $key = $movement->branch_id.':'.$movement->product_id;
            $recordedQuantities[$key] = ($recordedQuantities[$key] ?? 0) + (float) $movement->quantity;
        }

        if ($recordedMovements->isEmpty() && $previousQuantities !== []) {
            foreach ($previousQuantities as $productId => $quantity) {
                $recordedQuantities[($previousBranchId ?? $branchId).':'.$productId] = (float) $quantity;
            }
        }

        $desiredByLocation = [];

        foreach ($desiredQuantities as $productId => $quantity) {
            $desiredByLocation[$branchId.':'.$productId] = $quantity;
        }

        $locations = array_unique(array_merge(array_keys($recordedQuantities), array_keys($desiredByLocation)));

        foreach ($locations as $location) {
            [$movementBranchId, $productId] = array_map('intval', explode(':', $location, 2));
            $recordedQuantity = (float) ($recordedQuantities[$location] ?? 0);
            $desiredQuantity = (float) ($desiredByLocation[$location] ?? 0);
            $quantityDelta = $desiredQuantity - $recordedQuantity;

            if (abs($quantityDelta) < 0.000001) {
                continue;
            }

            $branchProduct = DB::table('branch_products')
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $movementBranchId)
                ->where('product_id', $productId)
                ->lockForUpdate()
                ->first();

            if (! $branchProduct && $desiredQuantity > 0) {
                $product = Product::query()
                    ->where('tenant_id', $tenantId)
                    ->whereKey($productId)
                    ->first();

                if (! $product) {
                    throw new \RuntimeException('أحد المنتجات غير موجود في المتجر.');
                }

                BranchProduct::query()->firstOrCreate(
                    [
                        'tenant_id' => $tenantId,
                        'branch_id' => $movementBranchId,
                        'product_id' => $productId,
                    ],
                    [
                        'stock_quantity' => 0,
                        'created_by' => auth()->id(),
                    ]
                );

                $branchProduct = DB::table('branch_products')
                    ->where('tenant_id', $tenantId)
                    ->where('branch_id', $movementBranchId)
                    ->where('product_id', $productId)
                    ->lockForUpdate()
                    ->first();
            }

            if (! $branchProduct) {
                throw new \RuntimeException('تعذر العثور على مخزون صنف مرتبط بفاتورة المشتريات.');
            }

            $newStock = (float) $branchProduct->stock_quantity + $quantityDelta;

            if ($newStock < -0.000001) {
                throw new \DomainException(
                    'لا يمكن تقليل كمية الصنف في فاتورة المشتريات؛ الكمية المراد سحبها غير متوفرة حالياً في المخزون.'
                );
            }

            DB::table('branch_products')
                ->where('id', $branchProduct->id)
                ->update([
                    'stock_quantity' => max(0, $newStock),
                    'updated_at' => now(),
                ] + \App\Services\StockMovementContext::referenceAttributes('purchase', $purchaseId));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | حفظ الفاتورة
    |--------------------------------------------------------------------------
    */

    public function saveInvoice(bool $shouldPrint = false, bool $openSettlementModal = false): void
    {
        if ($this->restoringPurchaseId && $this->refusedOnDevice('استرجاع فواتير المشتريات المحذوفة ونسخها من النظام المركزي.')) {
            return;
        }
        if ($this->purchaseAlreadySent()) {
            return;
        }
        if ($openSettlementModal && $this->refusedOnDevice('على هذا الجهاز اكتب المبلغ المدفوع في الفاتورة نفسها، أو سجّل سند الصرف من صفحة سندات الصرف.')) {
            return;
        }
        if ($this->currentPurchaseId && ! $this->invoiceEditMode) {
            $this->errorMessage = 'هذه فاتورة محفوظة للعرض فقط. اضغط «تعديل» أولاً لتغييرها.';
            $this->dispatch('toast', type: 'error', message: $this->errorMessage);

            return;
        }

        try {
            $this->authorize($this->currentPurchaseId ? 'purchases.edit' : 'purchases.create');
            if (! $this->currentPurchaseId && ! DataScope::unrestricted(auth()->user())
                && ! in_array((int) $this->selectedBranchId, $this->dataScope()->creatableBranchIds(auth()->user(), 'purchases'), true)) {
                $this->errorMessage = DataScope::refusal('purchases');
                $this->dispatch('toast', type: 'error', message: $this->errorMessage);

                return;
            }
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->errorMessage = 'لا تملك صلاحية حفظ أو تعديل فاتورة المشتريات.';
            $this->dispatch('toast', type: 'error', message: $this->errorMessage);

            return;
        }

        $this->errorMessage = null;
        $this->successMessage = null;

        try {
            $this->validate(['invoiceDate' => ['required', 'date']]);
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->errorMessage = $exception->validator->errors()->first() ?: 'تحقق من تاريخ الفاتورة.';
            $this->dispatch('toast', type: 'error', message: $this->errorMessage);

            return;
        }

        if (empty($this->cart)) {
            $this->errorMessage = 'أضف مادة واحدة على الأقل إلى الفاتورة.';
            $this->dispatch('toast', type: 'error', message: $this->errorMessage);
            $this->dispatch('focus-product-search');
            return;
        }

        // A purchase invoice number identifies one invoice in the store. A number typed by the user
        // (usually the supplier's own invoice number) is never replaced silently.
        $this->invoiceNumber = mb_substr(trim($this->invoiceNumber), 0, 255);
        if ($this->invoiceNumber === '') {
            $this->invoiceNumber = $this->makeInvoiceNumber();
        }
        $numberTaken = fn (): bool => DB::table('purchases')->where('tenant_id', $this->tenantId())->whereNull('deleted_at')
            ->where('reference_number', $this->invoiceNumber)
            ->when($this->currentPurchaseId, fn ($query) => $query->where('id', '!=', $this->currentPurchaseId))->exists();
        if ($numberTaken()) {
            if (! \App\Services\PurchaseInvoiceNumber::isGenerated($this->invoiceNumber)) {
                $this->errorMessage = 'رقم فاتورة المشتريات «'.$this->invoiceNumber.'» مستخدم في فاتورة أخرى. غيّر الرقم ثم احفظ.';
                $this->dispatch('toast', type: 'error', message: $this->errorMessage);

                return;
            }
            do {
                $this->invoiceNumber = $this->makeInvoiceNumber();
            } while ($numberTaken());
        }

        $tenantId = $this->tenantId();

        if (!$tenantId) {
            $this->errorMessage = 'لم يتم تحديد المتجر الحالي.';
            $this->dispatch('toast', type: 'error', message: $this->errorMessage);
            return;
        }

        if (!$this->selectedBranchId) {
            $this->errorMessage = 'يرجى تحديد الفرع قبل حفظ الفاتورة.';
            $this->dispatch('toast', type: 'error', message: $this->errorMessage);
            return;
        }

        $supplier = null;

        if ($this->selectedSupplierId) {
            $supplier = Party::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('type', ['customer', 'supplier', 'both'])
                ->where('is_active', true)
                ->find($this->selectedSupplierId);

            if (!$supplier) {
                $this->errorMessage = 'المورد المحدد غير صالح.';
                $this->dispatch('toast', type: 'error', message: $this->errorMessage);
                return;
            }
        }

        if (! $supplier) {
            $this->errorMessage = 'لا يمكن حفظ فاتورة المشتريات بدون اسم المورد.';
            $this->dispatch('toast', type: 'error', message: $this->errorMessage);

            return;
        }

        if ($openSettlementModal && !$supplier) {
            $this->errorMessage = 'اختر مورداً للفاتورة قبل تسجيل سند الصرف.';
            $this->dispatch('toast', type: 'error', message: $this->errorMessage);
            return;
        }

        $totals = $this->calculateTotals();
        $enteredPaidAmount = (float) ($this->paidAmount ?? 0);
        if (! is_finite($enteredPaidAmount) || $enteredPaidAmount < 0) {
            $this->errorMessage = 'المبلغ المدفوع يجب أن يكون صفراً أو أكثر.';
            $this->dispatch('toast', type: 'error', message: $this->errorMessage);

            return;
        }

        $wasEditingInvoice = $this->currentPurchaseId !== null;

        try {
            $savesAsNew = ! $wasEditingInvoice || app(DeviceRecords::class)->enabled();
            $purchaseId = DB::transaction(function () use ($tenantId, $supplier, $totals, $wasEditingInvoice, $savesAsNew) {

                $purchase = null;

                $oldSupplierId = null;
                $oldOutstanding = 0.0;

                if ($this->currentPurchaseId) {
                    $purchase = DB::table('purchases')
                        ->where('tenant_id', $tenantId)
                        ->where('id', $this->currentPurchaseId)
                        ->whereNull('deleted_at')
                        ->lockForUpdate()
                        ->first();

                    if (!$purchase) {
                        throw new \RuntimeException('فاتورة المشتريات المطلوب تعديلها غير موجودة.');
                    }
                    if (! $this->mayChangePurchase($purchase)) {
                        throw new \DomainException(DataScope::refusal('purchases'));
                    }

                    if (DB::table('purchase_returns')->where('tenant_id', $tenantId)
                        ->where('purchase_id', $purchase->id)->exists()) {
                        throw new \DomainException('لا يمكن تعديل فاتورة عليها مرتجعات مسجلة؛ سجّل مرتجعاً إضافياً عند الحاجة.');
                    }

                    $oldSupplierId = $purchase->supplier_id;
                    $linkedPayments = (float) Payment::query()->where('tenant_id', $tenantId)
                        ->where('purchase_id', $purchase->id)->where('type', 'payment')->sum('amount');
                    $oldPaidAmount = $linkedPayments > 0
                        ? min((float) $purchase->total, $linkedPayments)
                        : (float) $purchase->paid_amount;
                    $oldOutstanding = round((float) $purchase->total - $oldPaidAmount, 2);
                    $newPaidAmount = $linkedPayments > 0
                        ? min((float) $totals['total'], $linkedPayments)
                        : min((float) $totals['total'], (float) $purchase->paid_amount);
                    if ($savesAsNew) {
                        // The server has not seen it and will save it once, as a new invoice with the amount
                        // paid written on it: the payment is made again here the same way.
                        $oldOutstanding = round((float) $purchase->total - $linkedPayments, 2);
                        $newPaidAmount = $totals['paid'];
                        Payment::query()->where('tenant_id', $tenantId)->where('purchase_id', $purchase->id)
                            ->lockForUpdate()->get()->each(fn (Payment $payment) => $payment->delete());
                    }

                    $previousQuantities = DB::table('purchase_items')->where('purchase_id', $purchase->id)
                        ->selectRaw('product_id, SUM(quantity + bonus_quantity) as quantity')->groupBy('product_id')
                        ->pluck('quantity', 'product_id')->map(fn ($quantity): float => (float) $quantity)->all();
                    $previousBranchId = (int) $purchase->branch_id;
                    $previousLines = DB::table('purchase_items')->where('purchase_id', $purchase->id)
                        ->get(['product_id', 'quantity', 'bonus_quantity', 'unit_cost', 'subtotal']);

                    DB::table('purchase_items')
                        ->where('purchase_id', $purchase->id)
                        ->delete();

                    DB::table('purchases')
                        ->where('id', $purchase->id)
                        ->where('tenant_id', $tenantId)
                        ->update([
                            'branch_id' => $this->selectedBranchId,
                            'supplier_id' => $supplier?->id,
                            'reference_number' => $this->invoiceNumber,
                            'invoice_date' => $this->invoiceDate,
                            'total' => $totals['total'],
                            'tax_amount' => 0,
                            'tax_percent' => 0,
                            'paid_amount' => $newPaidAmount,
                            'payment_status' => $newPaidAmount >= $totals['total'] ? 'paid' : ($newPaidAmount > 0 ? 'partial' : 'unpaid'),
                            'notes' => trim($this->notes) !== '' ? trim($this->notes) : null,
                            'updated_at' => now(),
                        ]);
                } else {
                    if ($this->restoringPurchaseId) {
                        if (! DB::table('purchases')->where('tenant_id', $tenantId)->whereNotNull('deleted_at')->where('id', $this->restoringPurchaseId)->exists()) {
                            throw new \DomainException('فاتورة المشتريات المحذوفة استُرجعت من قبل أو لم تعد في سلة المحذوفات.');
                        }
                        app(\App\Services\DeletedInvoiceBin::class)->forgetRestored('purchase', (int) $tenantId, (int) $this->restoringPurchaseId);
                    }

                    $exists = DB::table('purchases')
                        ->where('tenant_id', $tenantId)
                        ->where('reference_number', $this->invoiceNumber)
                        ->exists();

                    if ($exists) {
                        $this->invoiceNumber = $this->makeInvoiceNumber();
                    }

                    $purchaseId = DB::table('purchases')->insertGetId([
                        'tenant_id' => $tenantId,
                        'branch_id' => $this->selectedBranchId,
                        'supplier_id' => $supplier?->id,
                        'created_by' => auth()->id(),
                        'created_device' => \App\Services\DeviceLabel::fromRequest(),
                        'reference_number' => $this->invoiceNumber,
                        'invoice_date' => $this->invoiceDate,
                        'total' => $totals['total'],
                        'tax_amount' => 0,
                        'tax_percent' => 0,
                        'paid_amount' => $totals['paid'],
                        'payment_status' => $totals['payment_status'],
                        'notes' => trim($this->notes) !== '' ? trim($this->notes) : null,
                        'sync_uuid' => (string) Str::uuid(),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    $purchase = DB::table('purchases')
                        ->where('id', $purchaseId)
                        ->where('tenant_id', $tenantId)
                        ->lockForUpdate()
                        ->first();
                }

                $purchaseId = $purchase->id;

                // The moving average needs the stock before this invoice moved it: the edited
                // invoice's old lines leave at their cost and the new lines come in at theirs.
                $averageCost = app(\App\Services\MovingAverageCost::class);
                $costLines = [];
                if ($averageCost->enabled($tenantId)) {
                    foreach ($previousLines ?? [] as $line) {
                        $lineQuantity = (float) $line->quantity + (float) ($line->bonus_quantity ?? 0);
                        $costLines[(int) $line->product_id][] = [-$lineQuantity, $lineQuantity > 0 ? (float) $line->subtotal / $lineQuantity : (float) $line->unit_cost];
                    }
                    foreach ($this->cart as $item) {
                        $lineQuantity = max(0, (float) ($item['quantity'] ?? 0));
                        if ($lineQuantity <= 0) {
                            continue;
                        }
                        $lineTotal = isset($item['total_override'])
                            ? max(0, (float) $item['total_override'])
                            : max(0, max(0, (float) ($item['price'] ?? 0)) * $lineQuantity - max(0, (float) ($item['discount'] ?? 0)));
                        // Bonus units come in free, so the line total is spread over every unit received.
                        $receivedQuantity = $lineQuantity + max(0, (float) ($item['bonus'] ?? 0));
                        $costLines[(int) ($item['id'] ?? 0)][] = [$receivedQuantity, $lineTotal / $receivedQuantity];
                    }
                }
                $stockBeforeInvoice = $averageCost->stockOnHand($tenantId, array_keys($costLines));

                $this->synchronizePurchaseStock($tenantId, (int) $purchaseId, (int) $this->selectedBranchId, $previousQuantities ?? [], $previousBranchId ?? null);

                foreach ($this->cart as $item) {
                    $quantity = max(0, (float) ($item['quantity'] ?? 0));
                    $unitCost = max(0, (float) ($item['price'] ?? 0));
                    $lineDiscount = max(0, (float) ($item['discount'] ?? 0));
                    $lineTotal = isset($item['total_override'])
                        ? max(0, (float) $item['total_override'])
                        : max(0, ($unitCost * $quantity) - $lineDiscount);

                    if ($quantity <= 0) {
                        continue;
                    }

                    $productId = (int) ($item['id'] ?? 0);

                    $product = Product::query()
                        ->where('tenant_id', $tenantId)
                        ->whereKey($productId)
                        ->lockForUpdate()
                        ->first();

                    if (!$product) {
                        throw new \RuntimeException('أحد المنتجات غير موجود في المتجر.');
                    }

                    DB::table('purchase_items')->insert([
                        'purchase_id' => $purchaseId,
                        'product_id' => $productId,
                        'quantity' => $quantity,
                        'bonus_quantity' => round(max(0, (float) ($item['bonus'] ?? 0)), 2),
                        'unit_cost' => $unitCost,
                        'subtotal' => $lineTotal,
                        'expiry_date' => $item['expiry_date'] ?? null,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                }

                foreach ($costLines as $costProductId => $moves) {
                    $costProduct = Product::query()->where('tenant_id', $tenantId)->lockForUpdate()->find($costProductId);
                    if ($costProduct) {
                        $averageCost->apply($costProduct, $stockBeforeInvoice[$costProductId] ?? 0.0, $moves);
                    }
                }

                if ($savesAsNew && $totals['payment'] > 0) {
                    Payment::query()->create([
                        'tenant_id' => $tenantId,
                        'branch_id' => $this->selectedBranchId,
                        'shift_id' => null,
                        'created_by' => auth()->id(),
                        'party_id' => $supplier?->id,
                        'type' => 'payment',
                        'voucher_number' => \App\Services\DocumentNumber::voucher((int) $tenantId, 'payment'),
                        'amount' => $totals['payment'],
                        'payment_method' => $this->paymentMethod,
                        'purchase_id' => $purchaseId,
                        'notes' => 'دفعة على فاتورة المشتريات رقم: '.$this->invoiceNumber,
                        // Dated like the invoice: today keeps the current time, another day its start.
                        'payment_date' => \Illuminate\Support\Facades\Date::parse($this->invoiceDate ?: 'today')->isToday() ? now() : \Illuminate\Support\Facades\Date::parse($this->invoiceDate)->startOfDay(),
                    ]);
                }

                /*
                | لا نعدل رصيد المورد إلا بالنسبة لصافي المديونية الناتجة
                | عن الفاتورة نفسها: total - paid_amount.
                */
                $newOutstanding = ! $savesAsNew
                    ? round($totals['total'] - (float) ($newPaidAmount ?? $totals['paid']), 2)
                    : $totals['outstanding'];

                if ($oldSupplierId && $oldOutstanding != 0.0) {
                    $oldParty = Party::query()
                        ->where('tenant_id', $tenantId)
                        ->whereKey($oldSupplierId)
                        ->lockForUpdate()
                        ->first();

                    if ($oldParty) {
                        app(\App\Services\PartyBalance::class)->applyPurchase($oldParty, -($oldOutstanding));
                    }
                }

                if ($supplier && $newOutstanding != 0.0) {
                    $supplier = Party::query()
                        ->where('tenant_id', $tenantId)
                        ->whereKey($supplier->id)
                        ->lockForUpdate()
                        ->first();

                    if ($supplier) {
                        app(\App\Services\PartyBalance::class)->applyPurchase($supplier, $newOutstanding);
                    }
                }

                if (! $wasEditingInvoice) {
                    app(DeviceRecords::class)->queuePurchase((int) $purchaseId, (float) $totals['payment'], $this->paymentMethod,
                        (float) $this->discount, $this->discountType);
                } elseif ($savesAsNew) {
                    app(DeviceRecords::class)->requeuePurchase((int) $purchaseId, (float) $totals['payment'], $this->paymentMethod,
                        (float) $this->discount, $this->discountType);
                }

                return $purchaseId;
            });

            $this->currentPurchaseId = $purchaseId;
            $this->justSavedPurchaseId = $purchaseId;

            $this->successMessage = 'تم حفظ فاتورة المشتريات بنجاح.';

            if ($shouldPrint) {
                $this->printCurrentInvoice();
            }

            if ($openSettlementModal) {
                $this->loadPurchase($purchaseId);
                $this->openSettlementModal();
                $this->successMessage = $wasEditingInvoice
                    ? 'تم تعديل فاتورة المشتريات. أدخل مبلغ سند الصرف.'
                    : 'تم حفظ الفاتورة. أدخل مبلغ سند الصرف.';

                return;
            }

            $this->startNewInvoice(false);
            $this->successMessage = $wasEditingInvoice ? 'تم تعديل فاتورة المشتريات بنجاح وفتح فاتورة جديدة.' : 'تم حفظ فاتورة المشتريات بنجاح وفتح فاتورة جديدة.';
            $this->dispatch('toast', type: 'success', message: $wasEditingInvoice ? 'تم تعديل فاتورة المشتريات بنجاح.' : 'تم حفظ فاتورة المشتريات بنجاح.');

        } catch (\Throwable $e) {
            report($e);
            $this->errorMessage = $e instanceof \DomainException
                ? $e->getMessage()
                : 'تعذر حفظ فاتورة المشتريات. تأكد من البيانات والجداول المطلوبة ثم حاول مرة أخرى.';
            $this->dispatch('toast', type: 'error', message: $this->errorMessage);
        }
    }

    private function openSettlementModal(): void
    {
        if ($this->refusedOnDevice('على هذا الجهاز اكتب المبلغ المدفوع في الفاتورة نفسها، أو سجّل سند الصرف من صفحة سندات الصرف.')) {
            return;
        }
        if (!$this->currentPurchaseId || !$this->selectedSupplierId) {
            $this->errorMessage = 'تعذر فتح سند الصرف بدون مورد مرتبط بالفاتورة.';
            return;
        }

        $purchase = DB::table('purchases')->where('tenant_id', $this->tenantId())->where('id', $this->currentPurchaseId)->whereNull('deleted_at')->first();
        abort_unless($purchase, 404);
        abort_unless($this->mayChangePurchase($purchase), 403, DataScope::refusal('purchases'));
        $linkedPayments = (float) Payment::query()
            ->where('tenant_id', $this->tenantId())
            ->where('purchase_id', $purchase->id)
            ->where('type', 'payment')
            ->sum('amount');
        $settled = max((float) $purchase->paid_amount, $linkedPayments);

        $this->settlementAmount = (string) max(0, (float) $purchase->total - $settled);
        $this->settlementNotes = '';
        $this->settlementDate = $purchase->invoice_date ? \Carbon\Carbon::parse($purchase->invoice_date)->format('Y-m-d') : now()->format('Y-m-d');
        $this->resetValidation(['settlementNotes', 'settlementDate']);
        $this->showSettlementModal = true;
    }

    public function saveSettlementVoucher(): void
    {
        $this->authorize('accounting.voucher.create');
        if ($this->refusedOnDevice('على هذا الجهاز اكتب المبلغ المدفوع في الفاتورة نفسها، أو سجّل سند الصرف من صفحة سندات الصرف.')) {
            return;
        }

        $validated = $this->validate([
            'settlementAmount' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999999'],
            'settlementNotes' => ['nullable', 'string', 'max:5000'],
            'paymentMethod' => ['required', 'in:cash,card,bank_transfer,cheque'],
            'settlementDate' => ['required', 'date'],
        ]);

        $tenantId = $this->tenantId();
        abort_unless($tenantId && $this->currentPurchaseId, 404);

        DB::transaction(function () use ($tenantId, $validated): void {
            $purchase = DB::table('purchases')
                ->where('tenant_id', $tenantId)
                ->where('id', $this->currentPurchaseId)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->first();
            abort_unless($purchase && $purchase->supplier_id, 422);
            abort_unless($this->mayChangePurchase($purchase), 403, DataScope::refusal('purchases'));

            $supplier = Party::query()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($purchase->supplier_id);
            $amount = round((float) $validated['settlementAmount'], 2);
            $payment = Payment::query()->create([
                'tenant_id' => $tenantId,
                'branch_id' => $purchase->branch_id,
                'created_by' => auth()->id(),
                'party_id' => $supplier->id,
                'type' => 'payment',
                'voucher_number' => \App\Services\DocumentNumber::voucher((int) $tenantId, 'payment'),
                'amount' => $amount,
                'payment_method' => $validated['paymentMethod'],
                'purchase_id' => $purchase->id,
                'notes' => trim($validated['settlementNotes'] ?? '') !== ''
                    ? trim($validated['settlementNotes'])
                    : 'سند صرف مرتبط بفاتورة المشتريات '.$purchase->reference_number,
                // A voucher dated today keeps the current time; another day is saved at its start.
                'payment_date' => \Illuminate\Support\Facades\Date::parse($validated['settlementDate'])->isToday()
                    ? now() : \Illuminate\Support\Facades\Date::parse($validated['settlementDate'])->startOfDay(),
            ]);

            $linkedPayments = (float) Payment::query()
                ->where('tenant_id', $tenantId)
                ->where('purchase_id', $purchase->id)
                ->where('type', 'payment')
                ->sum('amount');
            $paidAmount = min((float) $purchase->total, max((float) $purchase->paid_amount, $linkedPayments));
            DB::table('purchases')->where('tenant_id', $tenantId)->where('id', $purchase->id)->update([
                'paid_amount' => $paidAmount,
                'payment_status' => $paidAmount >= (float) $purchase->total ? 'paid' : ($paidAmount > 0 ? 'partial' : 'unpaid'),
                'updated_at' => now(),
            ]);

            app(\App\Services\PartyBalance::class)->applyPurchase($supplier, -($amount));
        });

        $this->showSettlementModal = false;
        $this->startNewInvoice(false);
        $this->dispatch('toast', type: 'success', message: 'تم حفظ سند الصرف وربطه بفاتورة المشتريات.');
    }

    /** The settlement voucher only opens right after saving, so closing it moves on to a new invoice too. */
    public function updatedShowSettlementModal(bool $isOpen): void
    {
        if (! $isOpen) {
            $this->startNewInvoice(false);
        }
    }

    private function preparePriceUpdateCandidate(int $productId, float $purchaseCost, ?int $branchId): void
    {
        $this->priceUpdateBranchId = null;
        $this->priceUpdateCandidates = [];
        $this->priceUpdateSelections = [];
        $this->priceUpdateRetailPrices = [];
        $this->showPriceUpdateModal = false;
        // Selling prices come from the central catalog; a device does not change them.
        if (app(DeviceRecords::class)->enabled()) {
            return;
        }

        if (! auth()->user()?->can('products.price.edit')) {
            return;
        }

        $tenantId = $this->tenantId();
        if (! $tenantId || ! $branchId) {
            return;
        }

        $product = Product::query()->where('tenant_id', $tenantId)->find($productId);
        if (! $product || abs($purchaseCost - (float) $product->cost_price) < 0.005) {
            return;
        }

        $branchProduct = BranchProduct::query()
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->where('product_id', $productId)
            ->first();
        $retailPrice = (float) ($branchProduct?->retail_price ?? 0);
        $this->priceUpdateCandidates[$productId] = [
            'name' => (string) $product->name,
            'purchase_cost' => $purchaseCost,
            'current_cost' => (float) $product->cost_price,
            'retail_price' => $retailPrice,
        ];
        $this->movingAverageCost = app(\App\Services\MovingAverageCost::class)->enabled($tenantId);
        $this->priceUpdateSelections[$productId] = ['cost' => ! $this->movingAverageCost, 'retail' => false];
        $this->priceUpdateRetailPrices[$productId] = $retailPrice;
        $this->priceUpdateBranchId = $branchId;
        $this->showPriceUpdateModal = true;
    }

    public function applyPurchasePriceUpdates(): void
    {
        $this->authorize('products.price.edit');
        if ($this->refusedOnDevice('غيّر أسعار البيع من النظام المركزي.')) {
            $this->dismissPriceUpdateModal();

            return;
        }

        if (! $this->priceUpdateBranchId || $this->priceUpdateCandidates === []) {
            $this->dismissPriceUpdateModal();
            return;
        }

        $tenantId = $this->tenantId();
        $branchExists = Branch::query()->where('tenant_id', $tenantId)->whereKey($this->priceUpdateBranchId)->exists();
        if (! $tenantId || ! $branchExists) {
            $this->addError('priceUpdateCandidates', 'الفرع المحدد غير صالح لهذا المتجر.');
            return;
        }

        $retailSelected = collect($this->priceUpdateSelections)->contains(fn ($selection): bool => ! empty($selection['retail']));
        abort_if(
            $retailSelected && ! auth()->user()?->canEditBranchPrice((int) $this->priceUpdateBranchId, $tenantId),
            403,
            'لا تملك صلاحية تعديل أسعار هذا الفرع.'
        );

        DB::transaction(function () use ($tenantId): void {
            foreach ($this->priceUpdateCandidates as $productId => $candidate) {
                $productId = (int) $productId;
                $product = Product::query()
                    ->where('tenant_id', $tenantId)
                    ->whereKey($productId)
                    ->lockForUpdate()
                    ->first();

                if (! $product) {
                    continue;
                }

                $selection = $this->priceUpdateSelections[$productId] ?? [];
                if (! empty($selection['cost']) && ! app(\App\Services\MovingAverageCost::class)->enabled($tenantId)) {
                    $product->cost_price = max(0, (float) $candidate['purchase_cost']);
                    $product->save();
                }

                if (! empty($selection['retail'])) {
                    $this->validate([
                        'priceUpdateRetailPrices.'.$productId => ['required', 'numeric', 'min:0', 'max:999999999'],
                    ]);

                    $branchProduct = BranchProduct::query()
                        ->where('tenant_id', $tenantId)
                        ->where('branch_id', $this->priceUpdateBranchId)
                        ->where('product_id', $productId)
                        ->lockForUpdate()
                        ->first();

                    if (! $branchProduct) {
                        $branchProduct = BranchProduct::query()->create([
                            'tenant_id' => $tenantId,
                            'branch_id' => $this->priceUpdateBranchId,
                            'product_id' => $productId,
                            'stock_quantity' => 0,
                            'retail_price' => 0,
                        ]);
                    }

                    $branchProduct->retail_price = (float) $this->priceUpdateRetailPrices[$productId];
                    $branchProduct->save();
                }
            }
        });

        $this->dismissPriceUpdateModal();
        $this->dispatch('toast', type: 'success', message: 'تم تحديث أسعار الأصناف المحددة.');
    }

    public function dismissPriceUpdateModal(): void
    {
        $this->showPriceUpdateModal = false;
        $this->priceUpdateBranchId = null;
        $this->priceUpdateCandidates = [];
        $this->priceUpdateSelections = [];
        $this->priceUpdateRetailPrices = [];
        $this->resetValidation('priceUpdateCandidates');
    }

    public function saveAndPrint(): void
    {
        if ($this->currentPurchaseId && ! $this->invoiceEditMode) {
            $this->printCurrentInvoice();

            return;
        }

        $this->saveInvoice(true);
    }

    /*
    |--------------------------------------------------------------------------
    | البحث والتنقل
    |--------------------------------------------------------------------------
    */

    public function togglePurchaseSearch(): void
    {
        $this->showPurchaseSearch = !$this->showPurchaseSearch;

        if ($this->showPurchaseSearch) {
            $this->dispatch('focus-purchase-search');
        }
    }

    /** The number searched for when it belongs to a deleted invoice and to no saved one, otherwise null. */
    private function deletedPurchaseNumber(string $search): ?string
    {
        if ($search === '' || ! $this->tenantId()) {
            return null;
        }
        $matches = DB::table('purchases')->where('tenant_id', $this->tenantId())
            ->whereRaw('LOWER(reference_number) IN (LOWER(?), LOWER(?))', [$search, ScannedCode::documentNumber($search)])
            ->tap(fn ($query) => $this->purchasesInScope($query))
            ->get(['reference_number', 'deleted_at']);

        return $matches->contains(fn (object $purchase): bool => $purchase->deleted_at === null)
            ? null
            : $matches->first()?->reference_number;
    }

    public function searchPurchase(): void
    {
        $search = trim($this->searchPurchaseQuery);
        $tenantId = $this->tenantId();

        if ($search === '' || !$tenantId) {
            return;
        }

        $deletedNumber = $this->deletedPurchaseNumber($search);
        if ($deletedNumber !== null) {
            $this->errorMessage = 'الفاتورة '.$deletedNumber.' محذوفة.';
            return;
        }

        $query = DB::table('purchases')
            ->where('tenant_id', $tenantId)
            ->tap(fn ($query) => $this->visiblePurchases($query))
            ->where(function ($q) use ($search) {
                $q->whereLike('reference_number', "%{$search}%")
                    ->orWhereLike('reference_number', '%'.ScannedCode::documentNumber($search).'%');
                $supplierIds = Party::query()
                    ->where('tenant_id', $this->tenantId())
                    ->where(function ($partyQuery) use ($search): void {
                        $partyQuery->whereLike('name', "%{$search}%")
                            ->orWhereLike('phone', "%{$search}%");
                    })
                    ->select('id');
                $q->orWhereIn('supplier_id', $supplierIds);

                if (is_numeric($search)) {
                    $q->orWhere('id', (int) $search);
                }
            });

        $purchaseId = $query
            ->orderByRaw('CASE WHEN reference_number = ? THEN 0 ELSE 1 END', [ScannedCode::documentNumber($search)])
            ->orderByRaw('CASE WHEN LOWER(reference_number) = LOWER(?) THEN 0 ELSE 1 END', [ScannedCode::documentNumber($search)])
            ->orderByDesc('id')
            ->value('id');

        if (!$purchaseId) {
            $this->errorMessage = 'لم يتم العثور على فاتورة مشتريات مطابقة.';
            return;
        }

        $this->loadPurchase((int) $purchaseId);
        $this->searchPurchaseQuery = '';
        $this->showPurchaseSearch = false;
    }

    public function openPurchaseFromSearch(int $purchaseId): void
    {
        $tenantId = $this->tenantId();
        if (! $tenantId) {
            $this->errorMessage = 'لم يتم تحديد المتجر الحالي.';
            return;
        }

        $exists = DB::table('purchases')
            ->where('tenant_id', $tenantId)
            ->tap(fn ($query) => $this->visiblePurchases($query))
            ->where('id', $purchaseId)
            ->exists();

        if (! $exists) {
            $this->errorMessage = 'الفاتورة غير موجودة أو ليست ضمن نطاقك.';
            return;
        }

        $this->loadPurchase($purchaseId);
        if ($this->currentPurchaseId === $purchaseId) {
            $this->showPurchaseSearch = false;
        }
    }

    public function loadPurchase(int $purchaseId): void
    {
        $tenantId = $this->tenantId();

        if (!$tenantId) {
            $this->errorMessage = 'لم يتم تحديد المتجر الحالي.';
            return;
        }

        $purchase = DB::table('purchases')
            ->where('tenant_id', $tenantId)
            ->tap(fn ($query) => $this->visiblePurchases($query))
            ->where('id', $purchaseId)
            ->first();

        if (!$purchase) {
            $this->errorMessage = 'فاتورة المشتريات غير موجودة.';
            return;
        }

        $this->currentPurchaseId = $purchase->id;
        $this->invoiceEditMode = false;
        $this->invoiceNumber = $purchase->reference_number;
        $this->invoiceDate = $purchase->invoice_date
            ? \Carbon\Carbon::parse($purchase->invoice_date)->format('Y-m-d')
            : ($purchase->created_at
                ? \Carbon\Carbon::parse($purchase->created_at)->format('Y-m-d')
                : now()->format('Y-m-d'));
        $this->selectedBranchId = $purchase->branch_id;
        $this->selectedSupplierId = $purchase->supplier_id;
        $this->discount = 0.0;
        $this->discountType = 'fixed';
        $this->paidAmount = (float) $purchase->paid_amount;
        $this->notes = (string) ($purchase->notes ?? '');

        if ($this->selectedSupplierId) {
            $supplier = Party::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($this->selectedSupplierId)
                ->first();

            $this->supplierSearch = $supplier?->name ?? '';
        } else {
            $this->supplierSearch = '';
        }

        $this->cart = $this->cartFromPurchase((int) $purchase->id);

        $this->selectedProductId = null;
        $this->selectedProductName = '';
        $this->selectedPurchasePrice = 0;
        $this->selectedRetailPrice = 0;
        $this->selectedStock = 0;
        $this->selectedQuantity = 1;
        $this->selectedBonus = 0.0;
        $this->selectedDiscount = 0.0;
        $this->selectedBonus = 0.0;
        $this->productLookup = '';
        $this->rowSearch = '';

        $this->successMessage = "تم تحميل فاتورة المشتريات {$purchase->reference_number}.";
        $this->errorMessage = null;
    }

    /** The lines of a saved or deleted purchase invoice as cart rows. @return array<string, array<string, mixed>> */
    private function cartFromPurchase(int $purchaseId): array
    {
        $items = DB::table('purchase_items as pi')
            ->leftJoin('products as p', 'p.id', '=', 'pi.product_id')
            ->where('pi.purchase_id', $purchaseId)
            ->orderBy('pi.id')
            ->get([
                'pi.id as item_id',
                'pi.product_id',
                'pi.quantity',
                'pi.bonus_quantity',
                'pi.unit_cost',
                'pi.subtotal',
                'pi.expiry_date',
                'p.name as product_name',
            ]);

        $cart = [];

        foreach ($items as $item) {
            $key = $item->product_id . '-' . Str::uuid()->toString();

            $cart[$key] = [
                'id' => (int) $item->product_id,
                'name' => $item->product_name ?? 'مادة محذوفة',
                'price' => (float) $item->unit_cost,
                'retail_price' => 0,
                'quantity' => (float) $item->quantity,
                'bonus' => (float) ($item->bonus_quantity ?? 0),
                'discount' => max(0, ((float) $item->unit_cost * (float) $item->quantity) - (float) $item->subtotal),
                'stock' => 0,
                'expiry_date' => $item->expiry_date ? substr((string) $item->expiry_date, 0, 10) : null,
            ];

            $calculatedLineTotal = max(
                0,
                ((float) $item->unit_cost * (float) $item->quantity)
                    - (float) $cart[$key]['discount']
            );
            if (abs($calculatedLineTotal - (float) $item->subtotal) >= 0.005) {
                $cart[$key]['total_override'] = (float) $item->subtotal;
            }
        }

        return $cart;
    }

    public function previousInvoice(): void
    {
        $tenantId = $this->tenantId();

        if (!$tenantId) {
            return;
        }

        $query = DB::table('purchases')
            ->where('tenant_id', $tenantId)
            ->tap(fn ($query) => $this->visiblePurchases($query));

        if ($this->currentPurchaseId) {
            $query->where('id', '<', $this->currentPurchaseId);
        }

        $purchaseId = $query->orderByDesc('id')->value('id');

        if (!$purchaseId) {
            $this->errorMessage = 'لا توجد فاتورة مشتريات أقدم.';
            return;
        }

        $this->loadPurchase((int) $purchaseId);
    }

    public function nextInvoice(): void
    {
        $tenantId = $this->tenantId();

        if (!$tenantId || !$this->currentPurchaseId) {
            return;
        }

        $purchaseId = DB::table('purchases')
            ->where('tenant_id', $tenantId)
            ->tap(fn ($query) => $this->visiblePurchases($query))
            ->where('id', '>', $this->currentPurchaseId)
            ->orderBy('id')
            ->value('id');

        if (!$purchaseId) {
            $this->successMessage = 'تم الانتقال إلى فاتورة مشتريات جديدة.';
            $this->startNewInvoice(false);
            return;
        }

        $this->loadPurchase((int) $purchaseId);
    }

    /*
    |--------------------------------------------------------------------------
    | طباعة
    |--------------------------------------------------------------------------
    */

    /** Prints the saved invoice; with $thermal on the small receipt roll, like a point-of-sale invoice. */
    public function printCurrentInvoice(bool $thermal = false): void
    {
        if (!$this->currentPurchaseId) {
            $this->errorMessage = 'احفظ الفاتورة أولاً قبل الطباعة.';
            return;
        }

        $tenantId = $this->tenantId();

        $purchase = DB::table('purchases')
            ->where('tenant_id', $tenantId)
            ->where('id', $this->currentPurchaseId)
            ->whereNull('deleted_at')
            ->first();

        if (!$purchase) {
            $this->errorMessage = 'لم يتم العثور على الفاتورة.';
            return;
        }

        $items = DB::table('purchase_items as pi')
            ->leftJoin('products as p', 'p.id', '=', 'pi.product_id')
            ->where('pi.purchase_id', $purchase->id)
            ->orderBy('pi.id')
            ->get([
                'pi.quantity',
                'pi.bonus_quantity',
                'pi.unit_cost',
                'pi.subtotal',
                'p.name as product_name',
                'p.product_number',
                'pi.product_id',
            ])
            ->map(function ($item) {
                $gross = (float) $item->unit_cost * (float) $item->quantity;
                return [
                    'name' => $item->product_name ?? 'مادة غير محددة',
                    'product_number' => (string) ($item->product_number ?: $item->product_id),
                    'quantity' => (float) $item->quantity,
                    'bonus' => (float) ($item->bonus_quantity ?? 0),
                    'price' => (float) $item->unit_cost,
                    'discount' => max(0, $gross - (float) $item->subtotal),
                    'total' => (float) $item->subtotal,
                ];
            })
            ->all();

        $supplierName = 'مورد عام';
        $supplier = null;

        if ($purchase->supplier_id) {
            $supplier = Party::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($purchase->supplier_id)
                ->first();
            $supplierName = $supplier?->name ?: 'مورد عام';
        }

        $branchName = Branch::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($purchase->branch_id)
            ->value('name');

        $this->dispatch(
            'print-purchase-invoice',
            invoice: [
                'pdf_url' => route('tenant.purchase-invoices.pdf', ['purchaseId' => $purchase->id] + ($thermal ? ['paper' => \App\Services\PrintPaper::thermalFor((int) $tenantId)] : [])),
                'store_name' => $branchName ?: Tenant::query()->whereKey($purchase->tenant_id)->value('name') ?: 'المتجر',
                'number' => $purchase->reference_number,
                'date' => $purchase->invoice_date ?: $purchase->created_at,
                'supplier' => $supplierName,
                'file_title' => \Illuminate\Support\Str::beforeLast(\App\Services\PdfFilename::forDocument($supplier?->name, $purchase->reference_number, 'مورد عام', 'فاتورة مشتريات'), '.pdf'),
                'notes' => $purchase->notes ?? null,
                'items' => $items,
                'subtotal' => array_sum(array_map(fn ($item) => (float) $item['total'], $items)),
                'discount' => 0.0,
                'tax' => (float) $purchase->tax_amount,
                'show_tax' => TenantSetting::getBool((int) $tenantId, 'show_tax', true),
                'total' => (float) $purchase->total,
                'paid' => (float) $purchase->paid_amount,
                'remaining' => max(0, (float) $purchase->total - (float) $purchase->paid_amount),
                'account_balance' => $supplier?->printedBalance(),
            ]
        );
    }

    /**
     * Deletes the open purchase invoice: its received stock leaves again, its payment vouchers are
     * removed and the supplier's balance drops by what the invoice still owed.
     */
    public function deleteInvoice(): void
    {
        if ($this->purchaseAlreadySent()) {
            return;
        }
        try {
            $this->authorize('purchases.delete');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->errorMessage = 'لا تملك صلاحية حذف فواتير المشتريات.';
            $this->dispatch('toast', type: 'error', message: $this->errorMessage);

            return;
        }

        $tenantId = $this->tenantId();
        if (! $tenantId || ! $this->currentPurchaseId) {
            $this->errorMessage = 'افتح فاتورة محفوظة أولاً لحذفها.';
            $this->dispatch('toast', type: 'error', message: $this->errorMessage);

            return;
        }

        try {
            $number = DB::transaction(function () use ($tenantId): string {
                $purchase = DB::table('purchases')->where('tenant_id', $tenantId)->where('id', $this->currentPurchaseId)
                    ->whereNull('deleted_at')->lockForUpdate()->first();
                if ($purchase && ! $this->mayChangePurchase($purchase)) {
                    throw new \DomainException(DataScope::refusal('purchases'));
                }
                if (! $purchase) {
                    throw new \DomainException('الفاتورة غير موجودة أو حُذفت من قبل.');
                }
                if (DB::table('purchase_returns')->where('tenant_id', $tenantId)->where('purchase_id', $purchase->id)->exists()) {
                    throw new \DomainException('لا يمكن حذف فاتورة مشتريات مرتبطة بمرتجعات.');
                }

                $lines = DB::table('purchase_items')->where('purchase_id', $purchase->id)
                    ->get(['product_id', 'quantity', 'bonus_quantity', 'unit_cost', 'subtotal']);
                $previousQuantities = [];
                $costLines = [];
                foreach ($lines as $line) {
                    $units = (float) $line->quantity + (float) ($line->bonus_quantity ?? 0);
                    $previousQuantities[(int) $line->product_id] = ($previousQuantities[(int) $line->product_id] ?? 0) + $units;
                    $costLines[(int) $line->product_id][] = [-$units, $units > 0 ? (float) $line->subtotal / $units : (float) $line->unit_cost];
                }

                $averageCost = app(\App\Services\MovingAverageCost::class);
                $stockBefore = $averageCost->enabled($tenantId) ? $averageCost->stockOnHand($tenantId, array_keys($costLines)) : [];

                // With no lines wanted, the stock sync takes back everything this purchase brought in.
                $this->cart = [];
                $this->synchronizePurchaseStock($tenantId, (int) $purchase->id, (int) $purchase->branch_id, $previousQuantities, (int) $purchase->branch_id);

                if ($averageCost->enabled($tenantId)) {
                    foreach ($costLines as $productId => $moves) {
                        $product = Product::query()->where('tenant_id', $tenantId)->lockForUpdate()->find($productId);
                        if ($product) {
                            $averageCost->apply($product, $stockBefore[$productId] ?? 0.0, $moves);
                        }
                    }
                }

                $payments = Payment::query()->where('tenant_id', $tenantId)->where('purchase_id', $purchase->id)->lockForUpdate()->get();
                $linkedPaid = (float) $payments->where('type', 'payment')->sum(fn (Payment $payment): float => (float) $payment->amount)
                    - (float) $payments->where('type', 'receipt')->sum(fn (Payment $payment): float => (float) $payment->amount);
                $paid = $payments->isNotEmpty() ? $linkedPaid : (float) $purchase->paid_amount;
                $outstanding = round((float) $purchase->total - $paid, 2);

                if ($purchase->supplier_id) {
                    $supplier = Party::query()->where('tenant_id', $tenantId)->lockForUpdate()->find($purchase->supplier_id);
                    if ($supplier && abs($outstanding) >= 0.005) {
                        app(\App\Services\PartyBalance::class)->applyPurchase($supplier, -$outstanding);
                    }
                }

                $payments->each(fn (Payment $payment) => $payment->delete());
                app(DeviceRecords::class)->forgetPurchase((int) $purchase->id);
                \App\Models\Purchase::query()->where('tenant_id', $tenantId)->whereKey($purchase->id)->delete();

                return (string) $purchase->reference_number;
            });
        } catch (\DomainException $exception) {
            $this->errorMessage = $exception->getMessage();
            $this->dispatch('toast', type: 'error', message: $this->errorMessage);

            return;
        }

        $this->startNewInvoice(false);
        $this->successMessage = 'تم حذف فاتورة المشتريات '.$number.' وسحب مخزونها وتعديل رصيد المورد.';
        $this->dispatch('toast', type: 'success', message: $this->successMessage);
    }

    public function editLoadedInvoice(): void
    {
        if (! $this->currentPurchaseId) {
            return;
        }
        if ($this->purchaseAlreadySent()) {
            return;
        }

        $purchase = DB::table('purchases')->where('tenant_id', $this->tenantId())->where('id', $this->currentPurchaseId)->whereNull('deleted_at')->first();
        if (! $purchase || ! $this->mayChangePurchase($purchase)) {
            $this->errorMessage = DataScope::refusal('purchases');
            $this->dispatch('toast', type: 'error', message: $this->errorMessage);

            return;
        }

        $waiting = app(DeviceRecords::class)->waitingPurchase((int) $purchase->id)?->payload['purchase'];
        if ($waiting !== null) {
            // The saved invoice keeps only its total; what was typed is still in the waiting upload.
            $this->discount = (float) $waiting['discount'];
            $this->discountType = (string) $waiting['discount_type'];
            $this->paidAmount = (float) $waiting['paid_amount'];
            $this->paymentMethod = (string) $waiting['payment_method'];
        }

        $this->invoiceEditMode = true;
        $this->successMessage = 'تم تفعيل تعديل الفاتورة. عدّل البيانات ثم اضغط حفظ.';
        $this->errorMessage = null;
    }

    public function downloadInvoicePdf(): mixed
    {
        if (! $this->currentPurchaseId) {
            $this->errorMessage = 'احفظ الفاتورة أولاً قبل تنزيل PDF.';

            return null;
        }

        return $this->invoicePdfDownload($this->currentPurchaseId);
    }

    /**
     * «PDF» saves the invoice being written or edited, then downloads the saved invoice's PDF;
     * an invoice opened only for viewing is downloaded as it is.
     */
    public function saveAndDownloadPdf(): mixed
    {
        if ($this->currentPurchaseId && ! $this->invoiceEditMode) {
            return $this->downloadInvoicePdf();
        }

        $this->justSavedPurchaseId = null;
        $this->saveInvoice();

        return $this->justSavedPurchaseId ? $this->invoicePdfDownload($this->justSavedPurchaseId) : null;
    }

    private function invoicePdfDownload(int $purchaseId): mixed
    {
        $tenantId = $this->tenantId();
        $purchase = DB::table('purchases')
            ->where('tenant_id', $tenantId)
            ->where('id', $purchaseId)
            ->whereNull('deleted_at')
            ->first();

        if (! $purchase) {
            $this->errorMessage = 'لم يتم العثور على الفاتورة.';

            return null;
        }

        $items = DB::table('purchase_items as pi')
            ->leftJoin('products as p', 'p.id', '=', 'pi.product_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->where('pi.purchase_id', $purchase->id)
            ->orderBy('pi.id')
            ->get(['pi.product_id', 'pi.quantity', 'pi.bonus_quantity', 'pi.unit_cost', 'pi.subtotal', 'pi.expiry_date', 'p.name as product_name', 'p.product_number', 'c.name as category_name']);

        $supplierName = $purchase->supplier_id
            ? Party::query()->where('tenant_id', $tenantId)->whereKey($purchase->supplier_id)->value('name')
            : null;
        $branchName = Branch::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($purchase->branch_id)
            ->value('name');

        return response()->streamDownload(function () use ($purchase, $items, $supplierName, $branchName): void {
            $pdf = app('dompdf.wrapper');
            $pdf->loadView('pages.tenant.purchases.partials.invoice-pdf', [
                'purchase' => $purchase,
                'items' => $items,
                'supplierName' => $supplierName ?: 'مورد عام',
                'accountBalance' => $purchase->supplier_id ? Party::query()->where('tenant_id', $purchase->tenant_id)->whereKey($purchase->supplier_id)->first()?->printedBalance() : null,
                'storeName' => $branchName ?: Tenant::query()->whereKey($purchase->tenant_id)->value('name') ?: 'المتجر',
            ]);

            echo $pdf->output();
        }, \App\Services\PdfFilename::forDocument($supplierName, $purchase->reference_number, 'مورد عام', 'فاتورة مشتريات'));
    }

    public function shareInvoicePdf(): void
    {
        if (! $this->currentPurchaseId) {
            $this->errorMessage = 'احفظ الفاتورة أولاً قبل إرسال PDF عبر واتساب.';

            return;
        }

        $this->dispatch(
            'share-invoice-pdf',
            url: route('tenant.purchase-invoices.pdf', ['purchaseId' => $this->currentPurchaseId]),
            filename: \App\Services\PdfFilename::forDocument($this->selectedSupplierId ? Party::query()->where('tenant_id', $this->tenantId())->whereKey($this->selectedSupplierId)->value('name') : null, $this->invoiceNumber, 'مورد عام', 'فاتورة مشتريات'),
            message: 'مرفق فاتورة مشتريات رقم '.$this->invoiceNumber
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Render
    |--------------------------------------------------------------------------
    */

    public function render()
    {
        $tenantId = $this->tenantId();
        $user = auth()->user();
        $branchId = $this->selectedBranchId ?: $this->resolveBranchId();

        $branches = collect();
        $productSearchLocked = $this->currentPurchaseId !== null && ! $this->invoiceEditMode;

        if ($tenantId) {
            $branches = Branch::query()
                ->where('tenant_id', $tenantId)
                ->orderBy('name')
                ->get(['id', 'name']);
        }

        $productResults = collect();

        if ($tenantId && ! $productSearchLocked && trim($this->rowSearch) !== '' && !$this->selectedProductId) {
            $search = trim($this->rowSearch);

            $searchService = app(\App\Services\PosProductSearch::class);
            // Support full and partial product numbers (e.g. I00000022, 00000022, 22).
            // Keep all matching conditions inside a group so tenant isolation remains enforced.
            $normalizedSearch = $searchService->normalize($search);
            $numberPattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $normalizedSearch).'%';
            $productResults = Product::query()
                ->where('tenant_id', $tenantId)
                ->with(['branchProducts' => fn ($query) => $query->where('branch_id', $branchId)])
                ->where(function ($query) use ($searchService, $search, $tenantId, $numberPattern) {
                    $query->where(function ($prefixQuery) use ($searchService, $search, $tenantId) {
                        $searchService->apply($prefixQuery->getQuery(), $search, (int) $tenantId);
                    })->orWhereRaw("LOWER(products.product_number) LIKE ? ESCAPE '!'", [$numberPattern]);

                    $searchService->orWhereBarcodeContains($query->getQuery(), $search, (int) $tenantId);
                })
                // Items with the most stock in this branch come first.
                ->orderByRaw('COALESCE((SELECT bp_sort.stock_quantity FROM branch_products AS bp_sort WHERE bp_sort.product_id = products.id AND bp_sort.branch_id = ? LIMIT 1), 0) DESC', [$branchId])
                ->orderBy('name')->orderBy('id')
                ->limit(12)
                ->get();

            // Preserve searching words inside product names, but avoid the costly
            // contains scan when the indexed prefix search already found results.
            if ($productResults->isEmpty()) {
                $productResults = Product::query()
                    ->where('tenant_id', $tenantId)
                    ->with(['branchProducts' => fn ($query) => $query->where('branch_id', $branchId)])
                    ->tap(fn ($query) => $searchService->applyContains($query->getQuery(), $search))
                    ->orderByRaw('COALESCE((SELECT bp_sort.stock_quantity FROM branch_products AS bp_sort WHERE bp_sort.product_id = products.id AND bp_sort.branch_id = ? LIMIT 1), 0) DESC', [$branchId])
                    ->orderBy('name')->orderBy('id')
                    ->limit(12)
                    ->get();
            }
        }

        $supplierResults = collect();

        if ($tenantId && $this->selectedSupplierId === null && trim($this->supplierSearch) !== '') {
            $search = trim($this->supplierSearch);

            $supplierResults = Party::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('type', ['customer', 'supplier', 'both'])
                ->where('is_active', true)
                ->when($search !== '', function ($query) use ($search) {
                    $query->where(function ($subQuery) use ($search) {
                        $subQuery->whereLike('name', "%{$search}%")
                            ->orWhereLike('phone', "%{$search}%");
                    });
                })
                ->orderBy('name')
                ->limit(20)
                ->get(['id', 'name', 'phone', 'current_balance']);
        }

        $selectedSupplier = null;

        if ($tenantId && $this->selectedSupplierId) {
            $selectedSupplier = Party::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('type', ['customer', 'supplier', 'both'])
                ->find($this->selectedSupplierId);
        }

        $totals = $this->calculateTotals();

        $purchaseSearchResults = collect();
        $deletedPurchaseNumber = null;
        if ($tenantId && $this->showPurchaseSearch) {
            $search = trim(strtr(trim($this->searchPurchaseQuery), array_combine(mb_str_split('٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹'), str_split('01234567890123456789'))));
            $deletedPurchaseNumber = $this->deletedPurchaseNumber($search);
            $purchaseSearchResults = DB::table('purchases as p')
                ->leftJoin('parties as s', function ($join): void {
                    $join->on('s.id', '=', 'p.supplier_id')->on('s.tenant_id', '=', 'p.tenant_id');
                })
                ->leftJoin('branches as b', function ($join): void {
                    $join->on('b.id', '=', 'p.branch_id')->on('b.tenant_id', '=', 'p.tenant_id');
                })
                ->where('p.tenant_id', $tenantId)
                ->tap(fn ($query) => $this->visiblePurchases($query, 'p.'))
                ->when($this->purchaseBranchFilter, fn ($query, $branchId) => $query->where('p.branch_id', (int) $branchId))
                ->when($search !== '', function ($query) use ($search): void {
                    $query->where(function ($matches) use ($search): void {
                        $matches->whereLike('p.reference_number', "%{$search}%")
                            ->orWhereLike('p.reference_number', '%'.ScannedCode::documentNumber($search).'%')
                            ->orWhereLike('s.name', "%{$search}%")
                            ->orWhereLike('s.phone', "%{$search}%");

                        if (is_numeric($search)) {
                            $matches->orWhere('p.id', (int) $search);
                        }
                    });
                })
                ->orderByDesc('p.id')
                ->limit(100)
                ->get([
                    'p.id', 'p.branch_id', 'p.reference_number', 'p.invoice_date', 'p.total', 'p.paid_amount',
                    's.name as supplier_name', 'b.name as branch_name',
                ]);
        }

        $accountBalanceAfterPayment = $totals['remaining'];

        if ($selectedSupplier) {
            $previousOutstanding = 0.0;

            if ($this->currentPurchaseId) {
                $savedPurchase = DB::table('purchases')
                    ->where('tenant_id', $tenantId)
                    ->where('supplier_id', $selectedSupplier->id)
                    ->where('id', $this->currentPurchaseId)
                    ->first(['total', 'paid_amount']);

                if ($savedPurchase) {
                    $previousOutstanding = max(0, (float) $savedPurchase->total - (float) $savedPurchase->paid_amount);
                }
            }

            $accountBalanceAfterPayment = round(
                (float) $selectedSupplier->current_balance
                    + $selectedSupplier->purchaseBalanceDirection() * ((float) $totals['outstanding'] - $previousOutstanding),
                2
            );
        }

        $linkedPayments = $tenantId && $this->currentPurchaseId
            ? Payment::query()->where('tenant_id', $tenantId)->where('purchase_id', $this->currentPurchaseId)->where('type', 'payment')->orderBy('id')->get(['id', 'voucher_number', 'amount'])
            : collect();

        return $this->view([
            'createdDevice' => $tenantId && $this->currentPurchaseId
                ? DB::table('purchases')->where('tenant_id', $tenantId)->where('id', $this->currentPurchaseId)->value('created_device')
                : null,
            'cartProductNumbers' => $tenantId && $this->cart !== []
                ? Product::query()->where('tenant_id', $tenantId)->whereIn('id', array_column($this->cart, 'id'))->pluck('product_number', 'id')->filter()->all()
                : [],
            'branches' => $branches,
            // Only the branches the user may browse purchases in (all of them for the owner).
            'purchaseBranches' => ($choices = $this->purchaseBranchChoices()) === null ? $branches : $branches->whereIn('id', $choices)->values(),
            'purchaseBranchChoice' => $choices === null || count($choices) > 1,
            'purchaseBranchChoices' => $choices,
            'purchaseSearchResults' => $purchaseSearchResults,
            'deletedPurchaseNumber' => $deletedPurchaseNumber,
            'productSearchLocked' => $productSearchLocked,
            'productResults' => $productResults,
            'supplierResults' => $supplierResults,
            'selectedSupplier' => $selectedSupplier,
            'subtotal' => $totals['subtotal'],
            'invoiceDiscount' => $totals['discount'],
            'taxAmount' => $this->currentPurchaseId
                ? (float) DB::table('purchases')->where('tenant_id', $tenantId)->where('id', $this->currentPurchaseId)->value('tax_amount')
                : $totals['tax'],
            'showTax' => TenantSetting::getBool((int) $tenantId, 'show_tax', true),
            'showBonus' => \App\Services\InvoiceBonus::shows($tenantId ? (int) $tenantId : null, $this->selectedBranchId ?: $this->resolveBranchId(), array_column($this->cart, 'bonus')),
            'grandTotal' => $totals['total'],
            'linkedPayments' => $linkedPayments,
            'paidTotal' => $totals['paid'],
            'remainingTotal' => $totals['remaining'],
            'accountBalanceAfterPayment' => $accountBalanceAfterPayment,
            'paymentStatus' => $totals['payment_status'],
            'totalQuantity' => $totals['total_quantity'],
            'userBranchLocked' => (bool) ($user?->branch_id && ! $user->isTenantOwner() && ! $user->isSaaSAdmin()),
        ])->layout('layouts::tenant');
    }
};
?>

<flux:main class="bg-wp-bg p-2! sm:p-3! xl:h-[var(--invoice-fit-height,calc(100dvh-4rem))] xl:overflow-y-auto" dir="rtl">

    <div
        class="mx-auto max-w-[1700px] xl:flex xl:h-full xl:flex-col"
        x-data="purchaseInvoiceKeyboard()"
    >

        {{-- شريط الأدوات --}}
        <livewire:product-history :key="'purchase-product-history-singleton'" />

        <div data-wp-toolbar class="mb-2 shrink-0 rounded-lg border border-(--ui-border) bg-(--ui-surface) px-3 py-2 shadow-sm">
            <div class="flex flex-col gap-3 xl:flex-row xl:items-center xl:justify-between">

                <div class="flex min-w-0 items-center gap-3">
                    <span class="grid size-10 shrink-0 place-items-center rounded-lg bg-wp-primary-soft text-wp-primary"><flux:icon.shopping-bag class="size-6" /></span>

                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <h1 class="text-lg font-bold text-wp-text">فاتورة مشتريات</h1>

                            @if ($currentPurchaseId)
                                @if ($invoiceEditMode)
                                    <span class="wp-badge wp-badge-warning">تعديل فاتورة</span>
                                @else
                                    <span class="wp-badge wp-badge-neutral">محفوظة</span>
                                @endif
                            @else
                                <span class="wp-badge wp-badge-success">فاتورة جديدة</span>
                            @endif
                        </div>

                        <div class="mt-0.5 font-mono text-xs font-bold text-(--ui-text-muted)">{{ $invoiceNumber }}</div>
                        @if ($createdDevice)
                            <div data-created-device class="mt-0.5 flex items-center gap-1 text-xs font-bold text-(--ui-text-muted)">
                                <flux:icon.device-phone-mobile class="size-3.5" /> أُنشئت من: {{ $createdDevice }}
                            </div>
                        @endif
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <div class="relative" x-data="{ toolsOpen: false }" x-on:click.outside="toolsOpen = false" x-on:keydown.escape.stop="toolsOpen = false">
                        <button type="button" x-on:click="toolsOpen = ! toolsOpen" x-bind:aria-expanded="toolsOpen" aria-haspopup="menu" class="wp-btn wp-btn-secondary">
                            أدوات
                            <flux:icon.chevron-down class="size-4" />
                        </button>

                        <div x-cloak x-show="toolsOpen" x-transition.origin.top x-on:click="toolsOpen = false" role="menu" class="absolute right-0 top-full z-50 mt-1 w-64 rounded-lg border border-(--ui-border) bg-(--ui-surface) p-1.5 text-sm font-bold text-(--ui-text-secondary) shadow-xl">
                            <button type="button" role="menuitem" x-on:click="document.getElementById('purchase-notes')?.focus()" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-right hover:bg-(--ui-surface-alt)">
                                <flux:icon.chat-bubble-left-ellipsis class="size-4 text-(--ui-text-muted)" /> ملاحظات الفاتورة
                            </button>

                            @if ($currentPurchaseId || $cart !== [])
                                <button type="button" role="menuitem" data-save-and-pdf wire:click="saveAndDownloadPdf" wire:loading.attr="disabled" wire:target="saveAndDownloadPdf" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-right hover:bg-(--ui-surface-alt)">
                                    <flux:icon.document-arrow-down class="size-4 text-(--ui-text-muted)" /> {{ $currentPurchaseId && ! $invoiceEditMode ? 'تحميل PDF' : 'حفظ وتحميل PDF' }}
                                </button>
                            @endif

                            @if ($currentPurchaseId)
                                <button type="button" role="menuitem" wire:click="printCurrentInvoice" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-right hover:bg-(--ui-surface-alt)">
                                    <flux:icon.printer class="size-4 text-(--ui-text-muted)" /> طباعة الفاتورة المحفوظة
                                </button>
                                <button type="button" role="menuitem" data-print-thermal wire:click="printCurrentInvoice(true)" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-right hover:bg-(--ui-surface-alt)">
                                    <flux:icon.receipt-percent class="size-4 text-(--ui-text-muted)" /> طباعة حرارية (حجم نقطة البيع)
                                </button>
                                <button type="button" role="menuitem" wire:click="shareInvoicePdf" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-right text-(--ui-success-text) hover:bg-(--ui-success-soft)">
                                    <flux:icon.share class="size-4" /> واتساب PDF
                                </button>
                            @endif

                            @if ($selectedSupplierId && \App\Services\ReportingService::canSeeStatement(auth()->user(), 'supplier'))
                                <div class="my-1 border-t border-(--ui-border)"></div>
                                <a role="menuitem" href="{{ route('tenant.reports', ['report' => 'statement', 'party_id' => $selectedSupplierId, 'party_type' => 'supplier']) }}" target="_blank" rel="noopener" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-right text-(--ui-primary-text) hover:bg-(--ui-primary-soft)">
                                    <flux:icon.document-text class="size-4" /> كشف حساب المورد
                                </a>
                            @endif
                        </div>
                    </div>

                    <div class="inline-flex overflow-hidden rounded-md border border-wp-border-strong bg-(--ui-surface)">
                        <button type="button" wire:click="previousInvoice" title="الفاتورة السابقة" class="wp-btn rounded-none border-0 text-wp-text hover:bg-wp-primary-soft hover:text-wp-primary">
                            <flux:icon.chevron-right class="size-4" /> السابقة
                        </button>
                        <button type="button" wire:click="nextInvoice" title="الفاتورة التالية" class="wp-btn rounded-none border-0 border-r border-wp-border-strong text-wp-text hover:bg-wp-primary-soft hover:text-wp-primary">
                            التالية <flux:icon.chevron-left class="size-4" />
                        </button>
                    </div>

                    <button type="button" wire:click="togglePurchaseSearch" aria-keyshortcuts="F7" class="wp-btn wp-btn-secondary">
                        <flux:icon.magnifying-glass class="size-4" /> استعلام <kbd class="wp-kbd">F7</kbd>
                    </button>

                    <a href="{{ route('tenant.deleted-invoices', ['kind' => 'purchase']) }}" wire:navigate data-deleted-invoices-link class="wp-btn wp-btn-secondary">
                        <flux:icon.trash class="size-4" /> المحذوفات
                    </a>

                    @if ($currentPurchaseId && ! $invoiceEditMode)
                        <button type="button" wire:click="editLoadedInvoice" class="wp-btn wp-btn-warning-soft">
                            <flux:icon.pencil-square class="size-4" /> تعديل
                        </button>
                    @endif

                    @if ($currentPurchaseId)
                        @can('purchases.delete')
                            <button type="button" data-delete-invoice wire:click="deleteInvoice" wire:confirm="حذف فاتورة المشتريات نهائياً؟ ستُسحب كمياتها من المخزون وتُحذف سندات الصرف المرتبطة بها ويتعدّل رصيد المورد." wire:loading.attr="disabled" wire:target="deleteInvoice" class="wp-btn wp-btn-danger-soft">
                                <flux:icon.trash class="size-4" /> حذف
                            </button>
                        @endcan
                    @endif

                    <button type="button" data-new-invoice-button wire:click="requestNewInvoice" aria-keyshortcuts="Shift+F2" class="wp-btn wp-btn-secondary">
                        <flux:icon.plus-circle class="size-4 text-wp-primary" /> جديد <kbd class="wp-kbd">Shift+F2</kbd>
                    </button>

                    @can('accounting.voucher.create')
                        <button type="button" wire:click="saveInvoice(false, true)" wire:loading.attr="disabled" wire:target="saveInvoice" class="wp-btn wp-btn-success-soft">
                            <flux:icon.banknotes class="size-4" /> حفظ وتسديد
                        </button>
                    @endcan

                    <button type="button" wire:click="saveAndPrint" wire:loading.attr="disabled" wire:target="saveAndPrint" aria-keyshortcuts="F6" class="wp-btn wp-btn-secondary">
                        <flux:icon.printer class="size-4" />
                        <span wire:loading.remove wire:target="saveAndPrint">{{ $currentPurchaseId && ! $invoiceEditMode ? 'طباعة' : 'حفظ وطباعة' }}</span><span wire:loading wire:target="saveAndPrint">{{ $currentPurchaseId && ! $invoiceEditMode ? 'جاري التجهيز...' : 'جاري الحفظ...' }}</span>
                        <kbd class="wp-kbd">F6</kbd>
                    </button>

                    <button type="button" wire:click="saveInvoice" wire:loading.attr="disabled" wire:target="saveInvoice" aria-keyshortcuts="F3" class="wp-btn wp-btn-save px-5">
                        <flux:icon.check-circle class="size-5" />
                        <span wire:loading.remove wire:target="saveInvoice">{{ $currentPurchaseId ? 'حفظ التعديل' : 'حفظ الفاتورة' }}</span><span wire:loading wire:target="saveInvoice">جاري الحفظ...</span>
                        <kbd class="wp-kbd">F3</kbd>
                    </button>
                </div>
            </div>
        </div>

        {{-- الرسائل --}}
        @if ($errorMessage)
            <div class="mb-3 flex shrink-0 items-center justify-between gap-3 rounded-lg border border-(--ui-danger)/30 bg-(--ui-danger-soft) px-4 py-3 text-sm font-bold text-(--ui-danger-text)">
                <div class="flex items-center gap-2"><span class="flex h-7 w-7 items-center justify-center rounded-lg bg-(--ui-danger-soft)">!</span><span>{{ $errorMessage }}</span></div>
                <button type="button" wire:click="$set('errorMessage', null)" class="rounded-lg px-2 py-1 hover:bg-(--ui-danger-soft)">✕</button>
            </div>
        @endif

        <x-flash-notice :message="$successMessage" />

        {{-- البحث عن فاتورة --}}
        @if ($showPurchaseSearch)
            <div class="fixed inset-0 z-[80] flex items-center justify-center bg-(--ui-overlay) p-2 sm:p-5" role="dialog" aria-modal="true" aria-labelledby="purchase-invoice-search-title">
                <div class="flex max-h-[94vh] w-full max-w-5xl flex-col overflow-hidden rounded-lg border border-(--ui-border) bg-(--ui-surface) shadow-2xl">
                    <div class="flex items-center justify-between gap-3 border-b border-(--ui-border) bg-(--ui-surface-alt) px-4 py-3 sm:px-5">
                        <div>
                            <h2 id="purchase-invoice-search-title" class="text-base font-black text-(--ui-text)">استعلام عن فواتير المشتريات السابقة</h2>
                            <p class="mt-1 text-xs font-semibold text-(--ui-text-muted)">اختر فاتورة من النتائج لفتحها في شاشة المشتريات.</p>
                        </div>
                        <button type="button" wire:click="$set('showPurchaseSearch', false)" class="rounded-lg border border-(--ui-border) bg-(--ui-surface) px-3 py-2 text-sm font-black text-(--ui-text-secondary) hover:bg-(--ui-surface-sunken)" aria-label="إغلاق">✕</button>
                    </div>

                    <div class="grid gap-2 border-b border-(--ui-border) p-3 sm:grid-cols-[1fr_13rem_auto] sm:p-4">
                        @if ($purchaseBranchChoice)
                            <select wire:model.live="purchaseBranchFilter" class="rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) px-3 py-3 text-sm font-bold">
                                <option value="">{{ $purchaseBranchChoices === null ? 'كل الفروع' : 'كل فروعي' }}</option>
                                @foreach ($purchaseBranches as $branch)<option wire:key="purchase-invoice-filter-branch-{{ $branch->id }}" value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach
                            </select>
                        @endif
                        <input id="purchase-search-input" x-ref="purchaseSearch" type="search" wire:model.live.debounce.250ms="searchPurchaseQuery" wire:keydown.enter="searchPurchase" placeholder="ابحث برقم الفاتورة أو اسم المورد أو هاتفه..." class="w-full rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) px-4 py-3 text-sm font-bold text-(--ui-text) outline-none focus:border-(--ui-primary) focus:bg-(--ui-surface)" />
                        <button type="button" wire:click="searchPurchase" class="wp-btn wp-btn-primary wp-btn-lg">فتح المطابقة الأولى</button>
                    </div>

                    <div class="min-h-0 flex-1 overflow-y-auto p-3 sm:p-4">
                        @if ($deletedPurchaseNumber !== null)
                            <x-deleted-number-notice class="mb-3" :message="'الفاتورة '.$deletedPurchaseNumber.' محذوفة.'" kind="purchase" />
                        @endif
                        <div class="mb-2 text-xs font-bold text-(--ui-text-muted)">أحدث {{ $purchaseSearchResults->count() }} فاتورة (حتى 100 نتيجة)</div>
                        <div class="space-y-2">
                            @forelse ($purchaseSearchResults as $purchase)
                                <button type="button" wire:key="purchase-invoice-result-{{ $purchase->id }}" wire:click="openPurchaseFromSearch({{ $purchase->id }})" class="grid w-full grid-cols-2 items-center gap-x-3 gap-y-1 rounded-lg border border-(--ui-border) bg-(--ui-surface) p-3 text-right transition hover:border-(--ui-primary)/30 hover:bg-(--ui-primary-soft) sm:grid-cols-[1.1fr_1.3fr_1fr_0.8fr_1fr_auto] sm:gap-4">
                                    <span class="font-mono text-sm font-black text-(--ui-primary-text)">{{ $purchase->reference_number }}</span>
                                    <span class="truncate text-sm font-bold text-(--ui-text)">{{ $purchase->supplier_name ?: 'مورد غير محدد' }}</span>
                                    <span class="text-xs font-semibold text-(--ui-text-muted)">{{ $purchase->invoice_date ? \Carbon\Carbon::parse($purchase->invoice_date)->format('Y-m-d') : '—' }}</span>
                                    <span class="hidden truncate text-xs font-semibold text-(--ui-text-muted) sm:block">{{ $purchase->branch_name ?? '—' }}</span>
                                    <span class="text-xs font-bold text-(--ui-text-secondary)">الإجمالي: {{ number_format((float) $purchase->total, 2) }}</span>
                                    <span class="hidden rounded-lg bg-(--ui-primary-soft) px-3 py-2 text-xs font-black text-(--ui-primary-text) sm:inline-flex">فتح</span>
                                </button>
                            @empty
                                <div class="rounded-lg border border-dashed border-(--ui-border-strong) p-8 text-center text-sm font-bold text-(--ui-text-muted)">لا توجد فواتير مطابقة للبحث.</div>
                            @endforelse
                        </div>
                    </div>
                </div>
            </div>
        @endif

        {{-- A saved invoice opens read-only: every field and button below stays disabled until «تعديل». --}}
        <fieldset data-invoice-lock @disabled($currentPurchaseId && ! $invoiceEditMode) class="contents">
        {{-- رأس الفاتورة --}}
        @php
            $showBranchField = ! auth()->user()->isTenantOwner() && ! auth()->user()->isSaaSAdmin();
        @endphp

        <div data-wp-invoice-header class="relative z-40 mb-2 shrink-0 rounded-lg border border-(--ui-border) bg-(--ui-surface) p-3 shadow-sm">
            <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-12">

                <div class="xl:col-span-2">
                    <label for="purchase-invoice-number" class="wp-label mb-1 block">رقم الفاتورة / المرجع</label>
                    <input id="purchase-invoice-number" type="text" wire:model="invoiceNumber" class="wp-input font-mono font-bold" />
                </div>

                <div class="xl:col-span-2">
                    <label for="purchase-invoice-date" class="wp-label mb-1 block">التاريخ</label>
                    <input id="purchase-invoice-date" type="date" wire:model="invoiceDate" class="wp-input font-bold" />
                </div>

                <div class="relative {{ $showBranchField ? 'xl:col-span-4' : 'xl:col-span-6' }}" data-invoice-search-group x-data="{ partySearchOpen: false }" x-on:focusout="if (!$el.contains($event.relatedTarget)) partySearchOpen = false" x-on:click.outside="partySearchOpen = false" x-on:keydown.escape.stop="partySearchOpen = false">
                    <label for="supplier-search-input" class="wp-label mb-1 block">الزبون / المورد</label>
                    @if ($selectedSupplier)
                        <div class="flex h-[var(--wp-control-height)] items-center gap-2 rounded-md border border-(--ui-primary)/30 bg-wp-primary-soft px-3">
                            <flux:icon.building-storefront class="size-4 shrink-0 text-(--ui-primary-text)" />
                            <div class="min-w-0 flex-1 truncate text-sm">
                                <span class="font-black text-(--ui-primary-text)">{{ $selectedSupplier->name }}</span>
                                <span class="mr-1 text-xs font-semibold text-(--ui-primary-text)">{{ $selectedSupplier->phone ?: 'بدون هاتف' }}</span>
                            </div>
                            <button type="button" wire:click="clearSupplier" title="تغيير المورد" class="shrink-0 rounded-md px-2 py-1 text-xs font-black text-(--ui-primary-text) hover:bg-(--ui-primary-soft)">تغيير</button>
                        </div>
                    @else
                        <div class="relative">
                            <flux:icon.building-storefront class="pointer-events-none absolute right-3 top-1/2 size-4 -translate-y-1/2 text-(--ui-text-muted)" />
                            <input id="supplier-search-input" x-on:focus="partySearchOpen = true" x-on:input="partySearchOpen = true" x-ref="supplierSearch" type="text" wire:model.live.debounce.180ms="supplierSearch" placeholder="ابحث باسم الزبون أو المورد أو الهاتف..." autocomplete="off" class="wp-input pl-3 pr-9 font-bold" />
                        </div>
                        @if (trim($supplierSearch) !== '')
                            <div data-invoice-search-results x-cloak x-show="partySearchOpen" x-on:click="partySearchOpen = false" class="absolute right-0 top-full z-40 mt-1 w-full overflow-hidden rounded-lg border border-(--ui-border) bg-(--ui-surface) shadow-2xl">
                                <div class="max-h-64 overflow-y-auto p-1.5" x-ref="supplierResults">
                                    @forelse ($supplierResults as $supplier)
                                        <button type="button" wire:key="purchase-search-supplier-{{ $supplier->id }}" data-supplier-result data-result-index="{{ $loop->index }}" wire:click="selectSupplier({{ $supplier->id }})" class="group flex w-full items-center justify-between gap-3 rounded-lg px-3 py-2.5 text-right transition hover:bg-(--ui-surface-alt)">
                                            <div class="min-w-0">
                                                <div class="truncate text-sm font-black text-(--ui-text)">{{ $supplier->name }}</div>
                                                <div class="mt-0.5 text-xs font-semibold text-wp-text-muted">{{ $supplier->phone ?: 'بدون هاتف' }}</div>
                                            </div>
                                            <div class="text-left">
                                                <div class="font-mono text-xs font-black text-(--ui-text-secondary)">{{ number_format((float) $supplier->current_balance, 2) }}</div>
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
                        <label for="purchase-invoice-branch" class="wp-label mb-1 block">الفرع / المخزن</label>
                        <select id="purchase-invoice-branch" wire:model.live="selectedBranchId" @disabled($userBranchLocked) class="wp-select font-bold">
                            @foreach ($branches as $branch)
                                <option wire:key="purchase-selected-branch-{{ $branch->id }}" value="{{ $branch->id }}">{{ $branch->name }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif

                <div class="xl:col-span-2">
                    <div class="wp-label mb-1 block">الرصيد الحالي</div>
                    <div class="flex h-[var(--wp-control-height)] items-center justify-between rounded-md border border-wp-border-strong bg-wp-surface-alt px-3">
                        <span class="font-mono text-sm font-black {{ $selectedSupplier && (float) $selectedSupplier->current_balance < 0 ? 'text-(--ui-danger-text)' : 'text-(--ui-text)' }}">
                            {{ $selectedSupplier ? number_format((float) $selectedSupplier->current_balance, 2) : '—' }}
                        </span>
                        <flux:icon.wallet class="size-4 text-(--ui-text-muted)" />
                    </div>
                </div>
            </div>
        </div>

        {{-- جدول المواد مع سطر الإدخال --}}
        <div class="relative z-30 mb-2 flex flex-col rounded-lg focus-within:z-50 border border-wp-border bg-(--ui-surface) shadow-sm xl:min-h-56 xl:flex-1" data-invoice-search-group x-data="{ productSearchOpen: false }" x-on:purchase-product-selected.window="productSearchOpen = false" x-on:focusout="if (!$el.contains($event.relatedTarget)) productSearchOpen = false" x-on:click.outside="productSearchOpen = false" x-on:keydown.escape.stop="productSearchOpen = false">
            <div class="app-table-scroll max-h-[62vh] overflow-auto rounded-lg xl:max-h-none xl:min-h-0" role="region" aria-label="جدول البيانات — اسحب لعرض بقية الأعمدة" tabindex="0">
                <table class="w-full min-w-[900px] border-collapse text-right">
                    <thead data-wp-table-head class="sticky top-0 z-20 bg-wp-navy">
                        <tr data-wp-table-head class="text-xs font-bold text-white">
                            <th class="w-12 border-l border-wp-navy-soft px-3 py-2.5 text-center">#</th>
                            <th class="w-32 border-l border-wp-navy-soft px-3 py-2.5 text-center">رقم الصنف</th>
                            <th class="border-l border-wp-navy-soft px-3 py-2.5">اسم الصنف</th>
                            <th class="w-28 border-l border-wp-navy-soft px-3 py-2.5 text-center">المخزون</th>
                            <th class="w-40 border-l border-wp-navy-soft px-3 py-2.5 text-center">الكمية</th>
                            @if ($showBonus)
                                <th class="w-28 border-l border-wp-navy-soft px-3 py-2.5 text-center">بونص</th>
                            @endif
                            <th class="w-36 border-l border-wp-navy-soft px-3 py-2.5 text-center">التكلفة</th>
                            <th class="w-36 border-l border-wp-navy-soft px-3 py-2.5 text-center">المجموع</th>
                            @if ($trackExpiry)
                                <th class="w-40 border-l border-wp-navy-soft px-3 py-2.5 text-center">الصلاحية</th>
                            @endif
                            <th class="w-24 px-3 py-2.5 text-center">حذف</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y-2 divide-(--ui-border-strong)">
                        @foreach ($cart as $key => $item)
                            @php
                                $lineQuantity = (float) $item['quantity'];
                                $lineTotal = isset($item['total_override']) ? max(0, (float) $item['total_override']) : max(0, ((float) $item['price'] * $lineQuantity) - (float) ($item['discount'] ?? 0));
                            @endphp
                            <tr
                                wire:key="purchase-item-{{ $key }}"
                                data-cart-row="{{ $loop->index }}"
                                data-cart-key="{{ $key }}"
                                class="group transition-colors duration-100 {{ $editingCartKey === $key ? 'bg-(--ui-warning-soft) ring-1 ring-inset ring-(--ui-warning)/30' : '' }}"
                            >
                                <td class="border-l border-(--ui-border) px-3 py-2 text-center text-sm font-black text-(--ui-text)">{{ $loop->iteration }}</td>
                                <td class="border-l border-(--ui-border) px-3 py-2 text-center font-mono text-sm font-semibold text-(--ui-text-secondary)">{{ $cartProductNumbers[$item['id']] ?? $item['id'] }}</td>
                                <td class="border-l border-(--ui-border) px-3 py-2">
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="min-w-0 truncate text-sm font-black text-(--ui-text)">{{ $item['name'] }}</span>
                                        <div class="flex shrink-0 items-center gap-0.5 text-xs font-bold opacity-0 transition group-hover:opacity-100 group-focus-within:opacity-100 focus-within:opacity-100">
                                            <button type="button" wire:click="$dispatch('show-product-history', { productId: {{ $item['id'] }} })" class="rounded px-1.5 py-0.5 text-(--ui-primary-text) hover:bg-(--ui-primary-soft)">حركة الصنف</button>
                                            <button type="button" wire:click="editCartItem('{{ $key }}')" @disabled($productSearchLocked) class="rounded px-1.5 py-0.5 text-(--ui-warning-text) hover:bg-(--ui-warning-soft) disabled:opacity-50">استبدال المادة</button>
                                            <button type="button" data-price-history-button x-on:click.stop="$dispatch('open-product-price-history', { productId: {{ $item['id'] }}, customerId: null })" title="سجل الأسعار والتكلفة" aria-label="سجل الأسعار والتكلفة" class="rounded p-0.5 text-(--ui-primary-text) hover:bg-(--ui-primary-soft)">
                                                <flux:icon.currency-dollar class="size-4" />
                                            </button>
                                        </div>
                                    </div>
                                </td>
                                <td class="border-l border-(--ui-border) px-3 py-2 text-center font-mono text-sm font-semibold text-(--ui-text-secondary)">{{ isset($item['stock']) ? number_format((float) $item['stock'], 2) : '—' }}</td>
                                <td class="border-l border-(--ui-border) px-3 py-2 text-center">
                                    <div class="mx-auto flex w-32 items-stretch overflow-hidden rounded-lg border border-(--ui-border-strong) bg-(--ui-surface) focus-within:border-(--ui-primary) focus-within:ring-2 focus-within:ring-(--ui-primary)/30">
                                        <div class="flex flex-col border-l border-(--ui-border)">
                                            <button type="button" tabindex="-1" wire:click="incrementItem('{{ $key }}')" @disabled($productSearchLocked) aria-label="زيادة الكمية" class="flex flex-1 items-center px-1.5 text-(--ui-text-secondary) hover:bg-(--ui-surface-sunken) disabled:opacity-40"><flux:icon.chevron-up class="size-3" /></button>
                                            <button type="button" tabindex="-1" wire:click="decrementItem('{{ $key }}')" @disabled($productSearchLocked) aria-label="إنقاص الكمية" class="flex flex-1 items-center px-1.5 text-(--ui-text-secondary) hover:bg-(--ui-surface-sunken) disabled:opacity-40"><flux:icon.chevron-down class="size-3" /></button>
                                        </div>
                                        <input type="text" inputmode="decimal" value="{{ number_format($lineQuantity, 2, '.', '') }}" wire:input.debounce.300ms="updateItemQuantity('{{ $key }}', $event.target.value)" data-purchase-grid-input data-row="{{ $loop->index }}" data-col="0" aria-label="الكمية" class="w-full min-w-0 border-0 bg-transparent px-2 py-1.5 text-center text-sm font-black text-(--ui-text) outline-none" />
                                    </div>
                                </td>
                                @if ($showBonus)
                                <td class="border-l border-(--ui-border) px-3 py-2 text-center">
                                    <input type="text" inputmode="decimal" value="{{ number_format((float) ($item['bonus'] ?? 0), 2, '.', '') }}" wire:input.debounce.300ms="updateItemBonus('{{ $key }}', $event.target.value)" data-purchase-grid-input data-bonus-input data-row="{{ $loop->index }}" data-col="1" aria-label="بونص" title="كمية مجانية تدخل المخزون وتوزَّع عليها التكلفة" class="mx-auto block h-9 w-20 rounded-lg border border-(--ui-success)/30 bg-(--ui-success-soft)/50 px-2 text-center text-sm font-bold text-(--ui-success-text) outline-none focus:border-(--ui-success)" />
                                </td>
                                @endif
                                <td class="border-l border-(--ui-border) px-3 py-2 text-center">
                                    <input type="text" inputmode="decimal" value="{{ number_format((float) $item['price'], 2, '.', '') }}" wire:input.debounce.300ms="updateItemPrice('{{ $key }}', $event.target.value)" data-purchase-grid-input data-row="{{ $loop->index }}" data-col="2" aria-label="التكلفة" class="mx-auto block h-9 w-28 rounded-lg border border-(--ui-border-strong) bg-(--ui-surface) px-2 text-center text-sm font-bold text-(--ui-text) outline-none focus:border-(--ui-primary)" />
                                </td>
                                <td class="border-l border-(--ui-border) bg-(--ui-surface-alt) px-3 py-2 text-center">
                                    <input type="text" inputmode="decimal" value="{{ number_format((float) $lineTotal, 2, '.', '') }}" wire:input.debounce.300ms="updateItemTotal('{{ $key }}', $event.target.value)" data-purchase-grid-input data-row="{{ $loop->index }}" data-col="3" title="يمكن تعديل المجموع وسيُعاد حساب التكلفة" class="mx-auto block h-9 w-28 rounded-lg border border-transparent bg-transparent px-2 text-center text-base font-black text-(--ui-text) outline-none hover:border-(--ui-border-strong) hover:bg-(--ui-surface) focus:border-(--ui-primary)" aria-label="إجمالي السطر" />
                                </td>
                                @if ($trackExpiry)
                                    <td class="border-l border-(--ui-border) px-3 py-2 text-center">
                                        <input type="date" value="{{ $item['expiry_date'] ?? '' }}" wire:change="updateItemExpiry('{{ $key }}', $event.target.value)" @disabled($productSearchLocked)
                                            aria-label="تاريخ صلاحية {{ $item['name'] }}" data-purchase-expiry
                                            class="mx-auto block h-9 w-36 rounded-lg border border-(--ui-border-strong) bg-(--ui-surface) px-2 text-center text-sm font-bold text-(--ui-text) outline-none focus:border-(--ui-primary) disabled:bg-(--ui-surface-sunken)" />
                                    </td>
                                @endif
                                <td class="px-3 py-2 text-center">
                                    <button type="button" wire:click="removeItem('{{ $key }}')" title="حذف السطر" aria-label="حذف السطر" class="rounded-lg p-1.5 text-(--ui-danger-text) transition hover:bg-(--ui-danger-soft)"><flux:icon.trash class="size-5" /></button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>

                    {{-- سطر إدخال صنف جديد --}}
                    <tfoot class="sticky bottom-0 z-20">
                        <tr data-invoice-entry-row class="bg-wp-primary-soft [&>td]:shadow-[inset_0_2px_0_0_var(--color-wp-primary)]">
                            <td class="px-2 py-2 text-center">
                                <button type="button" x-on:click="$refs.productLookup?.focus(); $refs.productLookup?.select()" @disabled($productSearchLocked) title="إضافة صنف (F9)" aria-label="إضافة صنف" class="wp-btn wp-btn-primary wp-btn-icon size-9">
                                    <flux:icon.plus class="size-5" />
                                </button>
                            </td>

                            <td class="px-2 py-2">
                                <div class="relative">
                                    <flux:icon.magnifying-glass class="pointer-events-none absolute right-3 top-1/2 z-10 size-4 -translate-y-1/2 text-(--ui-text-muted)" />
                                    <input
                                        id="product-code-input"
                                        x-ref="productLookup"
                                        type="text"
                                        wire:model.live.debounce.120ms="productLookup"
                                        maxlength="100"
                                        autocomplete="off"
                                        dir="ltr"
                                        inputmode="text"
                                        aria-label="رقم الصنف أو الباركود"
                                        placeholder="{{ $productSearchLocked ? 'اضغط تعديل أولاً' : 'الرقم أو الباركود' }}"
                                        @disabled($productSearchLocked)
                                        class="h-9 w-full rounded-md border border-wp-border-strong bg-(--ui-surface) px-3 pr-8 text-center text-sm font-bold text-(--ui-text) outline-none transition focus:border-(--ui-primary) focus:ring-2 focus:ring-(--ui-primary)/30 disabled:cursor-not-allowed disabled:bg-(--ui-surface-sunken)"
                                    />
                                </div>
                            </td>

                            <td class="px-2 py-2">
                                <div class="relative">
                                    <flux:icon.magnifying-glass class="pointer-events-none absolute right-3 top-1/2 z-10 size-5 -translate-y-1/2 text-(--ui-text-muted)" />
                                    <button type="button" x-ref="priceHistoryTrigger" data-entry-price-history aria-label="أسعار الصنف والتكلفة (F2)" title="أسعار الصنف والتكلفة (F2)" @disabled(!$selectedProductId) x-on:click.stop="$dispatch('open-product-price-history', { productId: {{ $selectedProductId ?? 'null' }}, customerId: null })" class="absolute left-1.5 top-1/2 z-10 -translate-y-1/2 rounded-md border border-(--ui-primary)/30 bg-(--ui-primary-soft) px-2 py-1 text-xs font-bold text-(--ui-primary-text) hover:bg-(--ui-primary-soft) disabled:cursor-not-allowed disabled:opacity-40">الأسعار F2</button>
                                    <input
                                        id="product-name-input"
                                        x-ref="productSearch"
                                        type="text"
                                        wire:model.live.debounce.120ms="rowSearch"
                                        maxlength="120" x-on:input="productSearchOpen = true; updateSearchDirection($event.target)" x-on:focus="productSearchOpen = true; updateSearchDirection($event.target)" @disabled($productSearchLocked)
                                        autocomplete="off"
                                        aria-label="اسم الصنف"
                                        placeholder="{{ $productSearchLocked ? 'اضغط تعديل أولاً للبحث عن صنف' : 'اسم الصنف ثم Enter...' }}"
                                        class="h-9 w-full rounded-md border border-wp-border-strong bg-(--ui-surface) pl-24 pr-10 text-sm font-bold text-(--ui-text) outline-none transition focus:border-(--ui-primary) focus:ring-2 focus:ring-(--ui-primary)/30 disabled:cursor-not-allowed disabled:bg-(--ui-surface-sunken)"
                                    />
                                </div>
                            </td>

                            <td class="px-2 py-2 text-center font-mono text-sm font-semibold text-(--ui-text-secondary)">
                                {{ $selectedProductId ? number_format((float) $selectedStock, 2) : '—' }}
                            </td>

                            <td class="px-2 py-2">
                                <input
                                    x-ref="quantity"
                                    type="text"
                                    inputmode="decimal"
                                    wire:model="selectedQuantity"
                                    aria-label="الكمية"
                                    x-on:focus="$event.target.select()"
                                    x-on:keydown.arrow-up.stop.prevent="$refs.purchasePriceInput?.focus()"
                                    x-on:keydown.arrow-down.stop.prevent="$refs.purchasePriceInput?.focus()"
                                    x-on:keydown.enter.stop.prevent="($refs.purchaseBonusInput ?? $refs.purchasePriceInput)?.focus(); ($refs.purchaseBonusInput ?? $refs.purchasePriceInput)?.select()"
                                    class="mx-auto block h-9 w-32 rounded-md border border-(--ui-border-strong) bg-(--ui-surface) px-2 text-center text-sm font-black text-(--ui-text) outline-none focus:border-(--ui-primary) focus:ring-2 focus:ring-(--ui-primary)/30"
                                />
                            </td>

                            @if ($showBonus)
                            <td class="px-2 py-2">
                                <input x-ref="purchaseBonusInput" data-entry-bonus type="text" inputmode="decimal" wire:model="selectedBonus" aria-label="بونص" title="كمية مجانية تدخل المخزون وتوزَّع عليها التكلفة" x-on:focus="$event.target.select()" x-on:keydown.enter.stop.prevent="$refs.purchasePriceInput?.focus(); $refs.purchasePriceInput?.select()" class="mx-auto block h-9 w-20 rounded-md border border-(--ui-success)/30 bg-(--ui-surface) px-2 text-center text-sm font-black text-(--ui-success-text) outline-none focus:border-(--ui-success) focus:ring-2 focus:ring-(--ui-success)/30" />
                            </td>
                            @endif

                            <td class="px-2 py-2">
                                <input
                                    x-ref="purchasePriceInput"
                                    type="text"
                                    inputmode="decimal"
                                    wire:model="selectedPurchasePrice"
                                    aria-label="سعر التكلفة"
                                    x-on:focus="$event.target.select()"
                                    x-on:keydown.arrow-up.stop.prevent="$refs.quantity?.focus()"
                                    x-on:keydown.arrow-down.stop.prevent="$refs.quantity?.focus()"
                                    x-on:keydown.enter.stop.prevent="$refs.purchaseEntryTotalInput?.focus(); $refs.purchaseEntryTotalInput?.select()"
                                    class="mx-auto block h-9 w-28 rounded-md border border-(--ui-border-strong) bg-(--ui-surface) px-2 text-center text-sm font-black text-(--ui-text) outline-none focus:border-(--ui-primary) focus:ring-2 focus:ring-(--ui-primary)/30"
                                />
                            </td>

                            <td class="px-2 py-2">
                                <input
                                    type="number"
                                    min="0"
                                    step="0.01"
                                    aria-label="إجمالي الصنف"
                                    data-entry-total
                                    x-effect="if (document.activeElement !== $el) $el.value = $wire.selectedProductId ? Math.max(0, Number($wire.selectedPurchasePrice) * Number($wire.selectedQuantity)).toFixed(2) : ''"
                                    x-on:blur="$el.value = $wire.selectedProductId ? Math.max(0, Number($wire.selectedPurchasePrice) * Number($wire.selectedQuantity)).toFixed(2) : ''"
                                    x-on:input="const total = Number($event.target.value); const quantity = Number($wire.selectedQuantity); if ($event.target.value !== '' && Number.isFinite(total) && total >= 0 && Number.isFinite(quantity) && quantity > 0) { $wire.selectedPurchasePrice = Math.round(total / quantity * 100) / 100; }"
                                    x-ref="purchaseEntryTotalInput"
                                    x-on:focus="$event.target.select()"
                                    x-on:keydown.enter.stop.prevent="addCurrentPurchaseRow()"
                                    class="mx-auto block h-9 w-28 rounded-md border border-(--ui-border-strong) bg-(--ui-surface) px-2 text-center font-mono text-sm font-black text-(--ui-text) outline-none focus:border-(--ui-primary) focus:ring-2 focus:ring-(--ui-primary)/30"
                                />
                            </td>

                            <td class="px-2 py-2 text-center">
                                <button
                                    type="button"
                                    x-ref="addProductButton"
                                    x-on:click="addCurrentPurchaseRow()"
                                    wire:loading.attr="disabled"
                                    wire:target="commitRowWithValues"
                                    @disabled(!$selectedProductId || $productSearchLocked)
                                    title="إضافة السطر (Enter)"
                                    class="wp-btn wp-btn-save h-9 px-3 text-xs"
                                >
                                    <span wire:loading.remove wire:target="commitRowWithValues">{{ $editingCartKey !== null ? 'حفظ التعديل' : '+ إضافة' }}</span>
                                    <span wire:loading wire:target="commitRowWithValues">...</span>
                                </button>
                            </td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            @if ($productSearchLocked)
                <p class="order-first border-b border-(--ui-warning)/30 bg-(--ui-warning-soft) px-3 py-1.5 text-xs font-bold text-(--ui-warning-text)">الفاتورة للعرض فقط. اضغط «تعديل» بالأعلى لتفعيل البحث وإضافة الأصناف.</p>
            @endif

            @if ($editingCartKey !== null)
                <div class="order-first flex items-center justify-between gap-2 border-b border-(--ui-warning)/30 bg-(--ui-warning-soft) px-3 py-1.5 text-xs font-bold text-(--ui-warning-text)">
                    <span>اختر المادة البديلة للسطر المحدد، ثم احفظ التعديل.</span>
                    <button type="button" wire:click="cancelCartItemEdit" class="shrink-0 rounded px-2 py-1 text-(--ui-warning-text) hover:bg-(--ui-warning-soft)">إلغاء</button>
                </div>
            @endif

            @if (count($productResults) > 0)
                <div data-invoice-search-results x-cloak x-show="productSearchOpen" x-bind:style="searchDropUp ? { bottom: searchOffset + 'px' } : { top: searchOffset + 'px' }" class="absolute right-12 z-50 w-[min(46rem,calc(100%-3rem))] overflow-hidden rounded-lg border border-(--ui-border) bg-(--ui-surface) shadow-2xl">
                    <div class="overflow-auto" x-ref="productResults" x-bind:style="{ maxHeight: searchMaxHeight + 'px' }">
                        <table class="w-full text-right text-sm">
                            <thead data-wp-table-head class="sticky top-0 bg-wp-navy text-xs text-white"><tr><th class="p-2">رقم الصنف</th><th class="p-2">اسم الصنف</th><th class="p-2">السعر</th><th class="p-2">المخزون</th></tr></thead>
                            <tbody>
                                @foreach ($productResults as $product)
                                    @php
                                        $bp = $product->branchProducts->first();
                                        $resultPrice = (float) $product->cost_price;
                                        $stock = (float) ($bp?->stock_quantity ?? 0);
                                    @endphp
                                    <tr wire:key="purchase-search-product-{{ $product->id }}" data-product-result data-result-index="{{ $loop->index }}" class="border-t border-(--ui-border)">
                                        <td colspan="4" class="p-0">
                                            <button type="button" x-on:mousedown.prevent x-on:click.stop wire:click="selectProduct({{ $product->id }})" wire:loading.attr="disabled" wire:target="selectProduct({{ $product->id }})" class="grid w-full grid-cols-[1.15fr_2.4fr_1fr_0.8fr] items-center gap-1 px-2 py-2 text-right hover:bg-(--ui-primary-soft) disabled:cursor-wait disabled:opacity-60">
                                                <span class="font-mono">{{ $product->product_number ?? $product->id }}</span>
                                                <span class="font-bold">{{ $product->name }}</span>
                                                <span class="font-mono">{{ number_format($resultPrice, 2) }}</span>
                                                <span class="tabular-nums">{{ number_format($stock, 2) }}</span>
                                            </button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif
        </div>

        {{-- أسفل الفاتورة --}}
        @php
            $invoiceGrossTotal = 0.0;

            foreach ($cart as $cartLine) {
                $invoiceGrossTotal += (float) ($cartLine['price'] ?? 0) * (float) ($cartLine['quantity'] ?? 0);
            }

            $invoiceLineDiscounts = max(0, $invoiceGrossTotal - $subtotal);
            $invoiceTotalDiscount = $invoiceLineDiscounts + $invoiceDiscount;
        @endphp

        @php
            $summaryCell = 'flex min-w-0 flex-col justify-center px-3 py-1.5';
            $summaryLabel = 'text-xs font-bold text-wp-text-muted';
            $summaryValue = 'font-mono text-base font-black tabular-nums text-wp-text';
            $summaryInput = 'h-7 w-full min-w-20 rounded-md border border-wp-border-strong bg-(--ui-surface) px-1.5 text-center font-mono text-sm font-black outline-none focus:border-wp-primary focus:ring-2 focus:ring-wp-primary/20';
        @endphp

        <div data-purchase-invoice-summary class="min-w-0 shrink-0 space-y-1.5 xl:mt-auto xl:col-span-12">
            <div class="flex flex-col overflow-hidden rounded-lg border border-wp-border bg-(--ui-surface) shadow-sm sm:flex-row">
                {{-- الأرقام وحقول الخصم والضريبة --}}
                <div class="grid flex-1 grid-cols-2 divide-y divide-(--ui-border) sm:grid-cols-3 sm:divide-y-0 sm:divide-x sm:divide-x-reverse {{ $showTax ? 'xl:grid-cols-7' : 'xl:grid-cols-6' }}">
                    <div class="{{ $summaryCell }}">
                        <span class="{{ $summaryLabel }}">عدد الأصناف</span>
                        <span class="{{ $summaryValue }}">{{ count($cart) }}</span>
                    </div>
                    <div class="{{ $summaryCell }}">
                        <span class="{{ $summaryLabel }}">إجمالي الكمية</span>
                        <span class="{{ $summaryValue }}">{{ number_format($totalQuantity, 2) }}</span>
                    </div>
                    <div class="{{ $summaryCell }}">
                        <span class="{{ $summaryLabel }}">إجمالي قبل الخصم</span>
                        <span class="{{ $summaryValue }}">{{ number_format($invoiceGrossTotal, 2) }}</span>
                    </div>
                    <div class="{{ $summaryCell }}">
                        <span class="{{ $summaryLabel }}">خصم الفاتورة</span>
                        <div class="flex gap-1">
                            {{-- Applied on Enter or leaving the field, so a decimal like «5.5» or «5,5» can be typed in full. --}}
                            <input type="text" inputmode="decimal" dir="ltr" autocomplete="off" data-invoice-discount
                                wire:key="purchase-invoice-discount-{{ $discount }}" value="{{ $discount + 0 }}"
                                wire:change="setInvoiceDiscount($event.target.value)" aria-label="خصم الفاتورة" class="{{ $summaryInput }} text-(--ui-danger-text)" />
                            <select wire:model.live="discountType" aria-label="نوع الخصم" class="h-7 shrink-0 rounded-md border border-wp-border-strong bg-(--ui-surface) px-1 text-xs font-black outline-none focus:border-wp-primary focus:ring-2 focus:ring-wp-primary/20">
                                <option value="fixed">مبلغ</option><option value="percentage">%</option>
                            </select>
                        </div>
                    </div>
                    <div class="{{ $summaryCell }} bg-(--ui-danger-soft)/60">
                        <span class="text-xs font-bold text-(--ui-danger-text)">الخصم الإجمالي</span>
                        <span class="font-mono text-base font-black tabular-nums text-(--ui-danger-text)">{{ number_format($invoiceTotalDiscount, 2) }}</span>
                    </div>
                    @if ($showTax)
                        <div data-purchase-tax class="{{ $summaryCell }}">
                            <span class="{{ $summaryLabel }}">قيمة الضريبة</span>
                            <span class="{{ $summaryValue }}">{{ number_format((float) $taxAmount, 2) }}</span>
                        </div>
                    @endif
                    <label for="purchase-notes" class="{{ $summaryCell }} col-span-2 sm:col-span-3 xl:col-span-1">
                        <span class="{{ $summaryLabel }}">ملاحظات</span>
                        <input id="purchase-notes" type="text" wire:model="notes" placeholder="اختياري..." class="h-7 w-full rounded-md border border-wp-border-strong bg-(--ui-surface) px-2 text-xs font-semibold text-wp-text outline-none focus:border-wp-primary focus:ring-2 focus:ring-wp-primary/20" />
                    </label>
                </div>

                {{-- الإجمالي النهائي --}}
                <div data-wp-grand-total class="flex shrink-0 flex-col justify-center border-s-[3px] border-(--ui-primary) bg-(--ui-primary-soft) px-4 py-1.5 text-(--ui-text) sm:min-w-52">
                    <div class="flex items-baseline justify-between gap-3">
                        <span class="text-xs font-black text-(--ui-primary-text)">الإجمالي النهائي</span>
                        <span class="font-mono text-xl font-black tabular-nums">{{ number_format($grandTotal, 2) }}</span>
                    </div>
                    @if ($selectedSupplier)
                        <div class="flex justify-between gap-3 text-xs font-bold text-(--ui-text-secondary)">
                            <span>المتبقي</span>
                            <span class="font-mono font-black text-(--ui-text)">{{ number_format($remainingTotal, 2) }}</span>
                        </div>
                    @endif
                </div>
            </div>

            {{-- سندات الصرف المرتبطة --}}
            @if ($currentPurchaseId && $linkedPayments->isNotEmpty() && app(\App\Services\PaymentVoucherAccess::class)->available())
                <div class="flex flex-wrap gap-1.5">
                    @foreach ($linkedPayments as $linkedPayment)
                        <a href="{{ route('tenant.payment', ['voucher' => $linkedPayment->id]) }}" class="wp-btn wp-btn-soft wp-btn-sm">
                            <flux:icon.receipt-percent class="size-3.5" />
                            تعديل سند الصرف {{ $linkedPayment->voucher_number }}
                        </a>
                    @endforeach
                </div>
            @endif
        </div>


        </fieldset>

        {{-- اختصارات لوحة المفاتيح --}}
        <div data-wp-shortcuts class="mt-2 flex shrink-0 flex-wrap items-center gap-x-4 gap-y-1.5 rounded-lg border border-(--ui-border) bg-(--ui-surface) px-3 py-1.5 text-xs font-semibold text-(--ui-text-secondary)">
            <span class="inline-flex items-center gap-1.5 text-(--ui-primary-text)"><flux:icon.question-mark-circle class="size-4" /> اختصارات لوحة المفاتيح</span>
            <span><kbd class="wp-kbd">Enter</kbd> اختيار / إضافة</span>
            <span><kbd class="wp-kbd">↑ ↓ ← →</kbd> التنقل بين الخانات</span>
            <span><kbd class="wp-kbd">F3</kbd> حفظ</span>
            <span><kbd class="wp-kbd">F6</kbd> حفظ وطباعة / طباعة المحفوظة</span>
            <span><kbd class="wp-kbd">Shift+F2</kbd> جديد</span>
            <span><kbd class="wp-kbd">F2</kbd> الأسعار</span>
            <span><kbd class="wp-kbd">F7</kbd> استعلام</span>
            <span><kbd class="wp-kbd">F8</kbd> المورد</span>
            <span><kbd class="wp-kbd">F9</kbd> المادة</span>
            <span><kbd class="wp-kbd">Esc</kbd> إغلاق</span>
        </div>
    </div>
    @if ($showNewInvoiceModal)
        <x-new-invoice-dialog />
    @endif

    @if ($showSettlementModal)
        <div class="fixed inset-0 z-[100] flex items-center justify-center bg-(--ui-overlay) p-4" x-data x-trap.inert.noscroll="true" x-on:keydown.escape.window="$wire.set('showSettlementModal', false)">
            <section role="dialog" aria-modal="true" aria-labelledby="purchase-settlement-title" class="w-full max-w-lg rounded-lg bg-(--ui-surface) p-5 shadow-2xl" dir="rtl">
                <h2 id="purchase-settlement-title" class="text-lg font-black text-(--ui-text)">سند صرف للفاتورة {{ $invoiceNumber }}</h2>
                <p class="mt-1 text-sm leading-6 text-(--ui-text-muted)">سيُحفظ المبلغ كاملًا كسند صرف مرتبط بهذه الفاتورة، حتى لو تجاوز إجماليها أو رصيد المورد.</p>
                <label class="mt-4 block text-sm font-bold text-(--ui-text-secondary)">مبلغ السند
                    <input type="number" min="0.01" step="0.01" wire:model="settlementAmount" autofocus class="mt-1 w-full rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) px-3 py-3 text-lg font-black outline-none focus:border-(--ui-success) focus:bg-(--ui-surface)">
                </label>
                @error('settlementAmount')<p class="mt-1 text-sm text-(--ui-danger-text)">{{ $message }}</p>@enderror
                    <label class="mt-3 block text-sm font-bold text-(--ui-text-secondary)">ملاحظات السند (اختياري)
                        <textarea wire:model="settlementNotes" rows="3" maxlength="5000" placeholder="اكتب ملاحظات السند..." class="mt-1 w-full rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) px-3 py-3 font-semibold outline-none focus:border-(--ui-success) focus:bg-(--ui-surface)"></textarea>
                    </label>
                    @error('settlementNotes')<p class="mt-1 text-sm text-(--ui-danger-text)">{{ $message }}</p>@enderror
                <label class="mt-3 block text-sm font-bold text-(--ui-text-secondary)">تاريخ السند
                    <input type="date" data-settlement-date wire:model="settlementDate" class="mt-1 w-full rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) px-3 py-3 font-bold outline-none focus:border-(--ui-success) focus:bg-(--ui-surface)">
                </label>
                @error('settlementDate')<p class="mt-1 text-sm text-(--ui-danger-text)">{{ $message }}</p>@enderror
                <label class="mt-3 block text-sm font-bold text-(--ui-text-secondary)">طريقة الصرف
                    <select wire:model="paymentMethod" class="mt-1 w-full rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) px-3 py-3 font-bold outline-none focus:border-(--ui-success)">
                        <option value="cash">نقداً</option><option value="card">بطاقة</option><option value="bank_transfer">تحويل بنكي</option><option value="cheque">شيك</option>
                    </select>
                </label>
                <div class="mt-5 grid grid-cols-2 gap-2">
                    <button type="button" wire:click="saveSettlementVoucher" wire:loading.attr="disabled" wire:target="saveSettlementVoucher" class="wp-btn wp-btn-save wp-btn-lg">حفظ سند الصرف</button>
                    <button type="button" wire:click="$set('showSettlementModal', false)" class="wp-btn wp-btn-secondary wp-btn-lg">إلغاء</button>
                </div>
            </section>
        </div>
    @endif
    @if ($showPriceUpdateModal)
        <div class="fixed inset-0 z-[90] flex items-center justify-center bg-(--ui-overlay) p-3" role="presentation">
            <section class="w-full max-w-2xl rounded-lg bg-(--ui-surface) p-5 shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="purchase-price-update-title" dir="rtl">
                <div class="mb-4">
                    <h2 id="purchase-price-update-title" class="text-lg font-black text-(--ui-text)">تحديث أسعار الأصناف؟</h2>
                    <p class="mt-1 text-sm text-(--ui-text-secondary)">تم حفظ فاتورة المشتريات. اختر الأسعار التي تريد تحديثها للأصناف التي تغيرت تكلفتها.</p>
                </div>
                <div class="max-h-[55vh] space-y-3 overflow-y-auto">
                    @foreach ($priceUpdateCandidates as $productId => $candidate)
                        <div wire:key="purchase-price-update-{{ $productId }}" class="rounded-lg border border-(--ui-border) p-4">
                            <div class="mb-3 font-black text-(--ui-text)">{{ $candidate['name'] }}</div>
                            <div class="grid gap-3 sm:grid-cols-2">
                                @if ($movingAverageCost)
                                    <div class="rounded-lg bg-(--ui-primary-soft) p-3 text-sm text-(--ui-primary-text)" data-moving-average-note>
                                        التكلفة الحالية {{ number_format($candidate['current_cost'], 2) }} — تُحسب تلقائياً بالمتوسط المرجّح مع تكلفة الشراء {{ number_format($candidate['purchase_cost'], 2) }} عند حفظ الفاتورة.
                                    </div>
                                @else
                                    <label class="flex items-start gap-2 rounded-lg bg-(--ui-surface-alt) p-3 text-sm">
                                        <input type="checkbox" wire:model="priceUpdateSelections.{{ $productId }}.cost" class="mt-1 rounded border-(--ui-border-strong) text-(--ui-primary-text)">
                                        <span>تحديث سعر التكلفة إلى <strong>{{ number_format($candidate['purchase_cost'], 2) }}</strong> (الحالي {{ number_format($candidate['current_cost'], 2) }})</span>
                                    </label>
                                @endif
                                @if (! auth()->user()?->canEditBranchPrice($priceUpdateBranchId ? (int) $priceUpdateBranchId : null))
                                    <div class="rounded-lg bg-(--ui-surface-alt) p-3 text-sm text-(--ui-text-muted)">سعر البيع الحالي {{ number_format($candidate['retail_price'], 2) }} — لا تملك صلاحية تعديل أسعار هذا الفرع.</div>
                                @else
                                <div class="rounded-lg bg-(--ui-surface-alt) p-3">
                                    <label class="flex items-center gap-2 text-sm font-bold">
                                        <input type="checkbox" wire:model="priceUpdateSelections.{{ $productId }}.retail" class="rounded border-(--ui-border-strong) text-(--ui-primary-text)">
                                        <span>تحديث سعر البيع لهذا الفرع</span>
                                    </label>
                                    <input type="number" min="0" step="0.01" wire:model="priceUpdateRetailPrices.{{ $productId }}" @disabled(empty($priceUpdateSelections[$productId]['retail'])) class="mt-2 w-full rounded-lg border border-(--ui-border) bg-(--ui-surface) px-3 py-2 text-sm disabled:bg-(--ui-surface-sunken)" aria-label="سعر البيع الجديد للصنف {{ $candidate['name'] }}">
                                    @error('priceUpdateRetailPrices.'.$productId)<div class="mt-1 text-xs text-(--ui-danger-text)">{{ $message }}</div>@enderror
                                </div>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
                @error('priceUpdateCandidates')<p class="mt-3 text-sm text-(--ui-danger-text)">{{ $message }}</p>@enderror
                <div class="mt-5 flex flex-wrap justify-end gap-2">
                    <button type="button" wire:click="dismissPriceUpdateModal" class="wp-btn wp-btn-secondary">تخطي التحديث</button>
                    <button type="button" wire:click="applyPurchasePriceUpdates" wire:loading.attr="disabled" class="wp-btn wp-btn-save">
                        <span wire:loading.remove wire:target="applyPurchasePriceUpdates">تحديث الأسعار المحددة</span>
                        <span wire:loading wire:target="applyPurchasePriceUpdates">جارٍ التحديث...</span>
                    </button>
                </div>
            </section>
        </div>
    @endif

    <livewire:product-price-history-modal :key="'purchase-price-history-singleton'" />
</flux:main>

<style>
    /* Strong highlight for the currently selected purchase item. */
    .purchase-cart-selected, tr[data-cart-key]:focus-within, div[data-cart-row][data-cart-key]:focus-within { background: #bfdbfe !important; outline: 2px solid #2563eb; outline-offset: -2px; }
    .purchase-cart-selected td, tr[data-cart-key]:focus-within td { background: transparent !important; }
    .purchase-cart-selected input, [data-cart-key]:focus-within input { border-color: #2563eb !important; background: #eff6ff !important; }
    .purchase-cart-selected [data-price-history-button] { color: #1d4ed8 !important; }
    input[data-purchase-grid-input] { appearance: textfield; -moz-appearance: textfield; }
    input[data-purchase-grid-input]::-webkit-inner-spin-button,
    input[data-purchase-grid-input]::-webkit-outer-spin-button { -webkit-appearance: none; margin: 0; }
</style>

@script
<script>
    Alpine.data('purchaseInvoiceKeyboard', () => ({
        supplierIndex: -1,
        productIndex: -1,
        rowIndex: 0,
        selectedCartKey: null,
        keyboardController: null,
        searchDropUp: false,
        searchMaxHeight: 320,
        searchOffset: 0,
        knownItemRows: 0,
        livewireCleanup: [],
        addingRow: false,
        entryDiscount: 0,
        scanBurst: null,

        /** Finds an x-ref anywhere in this page, including refs declared inside nested x-data scopes. */
        /** Sizes the page to the visible window on desktop so only the items table scrolls. */
        fitToViewport() {
            const main = this.$el?.closest?.('[data-flux-main]');
            if (!main) return;

            // Stored on <html> because Livewire re-renders the component root and would drop an inline height.
            const root = document.documentElement;
            const top = main.getBoundingClientRect().top + window.scrollY;
            let height = Math.max(520, window.innerHeight - top);
            root.style.setProperty('--invoice-fit-height', height + 'px');

            // Remove any page scroll left over from padding or margins outside the invoice.
            requestAnimationFrame(() => {
                const overflow = (document.scrollingElement ?? root).scrollHeight - window.innerHeight;
                if (overflow > 0 && height - overflow >= 520) {
                    height -= overflow;
                    root.style.setProperty('--invoice-fit-height', height + 'px');
                }
                window.scrollTo(0, 0);
            });
        },

        /** Opens the product suggestions upward when there is not enough room below the entry row. */
        updateSearchDirection(input) {
            const rect = input.getBoundingClientRect();
            const card = input.closest('[data-invoice-search-group]');
            const cardRect = card?.getBoundingClientRect() ?? { top: 0, bottom: window.innerHeight };
            const header = card?.querySelector('thead')?.getBoundingClientRect().height ?? 0;
            const fitsInCard = window.innerWidth >= 1280;
            const bottomLimit = fitsInCard ? cardRect.bottom : window.innerHeight;
            const spaceBelow = bottomLimit - rect.bottom - 8;
            const spaceAbove = rect.top - cardRect.top - header - 8;

            this.searchDropUp = spaceAbove > spaceBelow;
            this.searchMaxHeight = Math.max(80, Math.min(360, this.searchDropUp ? spaceAbove : spaceBelow));
            this.searchOffset = this.searchDropUp
                ? cardRect.bottom - rect.top + 4
                : rect.bottom - cardRect.top + 4;
        },

        /** Scrolls the items table down to the newest line whenever a line was added. */
        scrollItemsToNewest() {
            const area = this.$root?.querySelector?.('[data-invoice-search-group] .app-table-scroll');
            if (!area) return;

            const rows = area.querySelectorAll('tbody > tr').length;
            if (rows > (this.knownItemRows ?? 0)) {
                area.scrollTo({ top: area.scrollHeight, behavior: 'smooth' });
            }
            this.knownItemRows = rows;
        },

        entryRef(name) {
            return this.$root.querySelector(`[x-ref="${name}"]`);
        },

        /**
         * A barcode scanner types a burst of characters a few milliseconds apart and ends with Enter.
         * When that burst lands in the entry row's quantity, cost or total, it is a new item scanned
         * before the current one was added, so the field gets its old value back and nothing is added.
         */
        rejectScanInEntryField(event) {
            const field = event.target;
            if (!['quantity', 'purchaseBonusInput', 'purchasePriceInput', 'purchaseEntryTotalInput'].includes(field?.getAttribute?.('x-ref'))) {
                this.scanBurst = null;
                return false;
            }

            const now = performance.now();
            const burst = this.scanBurst?.field === field && now - this.scanBurst.lastAt < 60 ? this.scanBurst : null;

            if (event.key.length === 1 && !event.ctrlKey && !event.altKey && !event.metaKey) {
                this.scanBurst = burst
                    ? { ...burst, count: burst.count + 1, lastAt: now }
                    : { field, valueBefore: field.value, count: 1, lastAt: now };
                return false;
            }

            if (event.key !== 'Enter' || !burst || burst.count < 4) return false;

            event.preventDefault();
            event.stopImmediatePropagation();
            field.value = burst.valueBefore;
            field.dispatchEvent(new Event('input', { bubbles: true }));
            this.scanBurst = null;
            window.dispatchEvent(new CustomEvent('toast', { detail: {
                variant: 'error',
                message: 'أضف الصنف الحالي أولاً (Enter حتى زر الإضافة)، ثم امسح الصنف التالي من خانة البحث.',
            } }));
            field.focus();
            field.select();

            return true;
        },

        async addCurrentPurchaseRow() {
            if (this.addingRow) return;
            const quantity = this.entryRef('quantity')?.value?.trim();
            const price = this.entryRef('purchasePriceInput')?.value?.trim();
            if (!quantity || !price || !Number.isFinite(Number(quantity)) ||
                !Number.isFinite(Number(price)) || Number(quantity) <= 0 || Number(price) < 0) {
                this.entryRef('quantity')?.focus();
                return;
            }
            this.addingRow = true;
            try {
                await this.$wire.commitRowWithValues(quantity, price, Number(this.entryDiscount) || 0, this.entryRef('purchaseBonusInput')?.value?.trim() || 0);
                if (!this.$wire.selectedProductId) this.entryDiscount = 0;
            } finally {
                this.addingRow = false;
            }
        },

        init() {
            this.$nextTick(() => this.supplierInput()?.focus());

            this.registerKeyboard();

            this.fitToViewport();
            this.$nextTick(() => this.fitToViewport());
            window.addEventListener('resize', () => this.fitToViewport(), { signal: this.keyboardController.signal });
            window.addEventListener('load', () => this.fitToViewport(), { signal: this.keyboardController.signal });
            setTimeout(() => this.fitToViewport(), 300);

            this.livewireCleanup.push(Livewire.on('focus-product-search', () => {
                this.$nextTick(() => requestAnimationFrame(() => {
                    this.productInput()?.focus({ preventScroll: true });
                    this.productInput()?.select();
                    this.scrollItemsToNewest();
                }));
            }));

            this.livewireCleanup.push(Livewire.on('focus-supplier-search', () => {
                this.$nextTick(() => this.supplierInput()?.focus());
            }));

            this.livewireCleanup.push(Livewire.on('focus-quantity', () => {
                this.$nextTick(() => { this.entryRef('quantity')?.focus(); this.entryRef('quantity')?.select(); });
            }));

            this.livewireCleanup.push(Livewire.on('purchase-product-selected', () => {
                this.entryDiscount = 0;
            }));

            this.livewireCleanup.push(Livewire.on('focus-paid-amount', () => {
                this.$nextTick(() => this.entryRef('paidAmount')?.focus());
            }));

            this.livewireCleanup.push(Livewire.on('focus-purchase-search', () => {
                this.$nextTick(() => this.entryRef('purchaseSearch')?.focus());
            }));
        },

        destroy() {
            this.keyboardController?.abort();
            this.livewireCleanup.forEach(cleanup => { if (typeof cleanup === 'function') cleanup(); });
            this.livewireCleanup = [];
        },

        visibleResults(selector) {
            return [...this.$el.querySelectorAll(selector)].filter(element => element.getClientRects().length > 0);
        },

        supplierInput() {
            return this.$el.querySelector('#supplier-search-input');
        },

        productInput() {
            return this.$el.querySelector('#product-code-input');
        },

        purchaseGridInput(row, column) {
            return this.visibleResults(`[data-purchase-grid-input][data-row="${row}"][data-col="${column}"]`)[0] ?? null;
        },

        registerKeyboard() {
            this.keyboardController?.abort();
            this.keyboardController = new AbortController();

            // Clicking anywhere on a product row activates its editable field.
            // Clicking the product name or a blank cell defaults to quantity;
            // clicking the cost/total cell focuses that column instead.
            this.$el.addEventListener('click', (event) => {
                const row = event.target.closest?.('[data-cart-key][data-cart-row]');
                if (!row || !this.$el.contains(row) || !row.getClientRects().length) return;
                if (event.target.closest('button, a, select, textarea, [contenteditable="true"]')) return;
                if (event.target.closest('[data-purchase-grid-input]')) return;

                let column = 0;
                const cell = event.target.closest('td');
                if (cell && row.tagName === 'TR') {
                    const index = [...row.children].indexOf(cell);
                    if (index === 3) column = 1; // Cost
                    if (index === 4) column = 2; // Total
                }
                const input = row.querySelector(`[data-purchase-grid-input][data-col="${column}"]`)
                    ?? row.querySelector('[data-purchase-grid-input][data-col="0"]');
                if (!input || input.disabled) return;
                input.focus({ preventScroll: true });
                input.select();
            }, { signal: this.keyboardController.signal });

            window.addEventListener('keydown', async (event) => {
                if (!this.$el.isConnected || this.$el.getClientRects().length === 0) return;
                const target = event.target;
                if (this.rejectScanInEntryField(event)) return;

                const isTextField =
                    target instanceof HTMLInputElement ||
                    target instanceof HTMLTextAreaElement ||
                    target instanceof HTMLSelectElement ||
                    target?.isContentEditable;

                const key = event.key;

                const purchaseGridInput = target?.closest?.('[data-purchase-grid-input]');
                if (purchaseGridInput && ['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'Enter'].includes(key)) {
                    event.preventDefault();
                    event.stopImmediatePropagation();

                    const currentRow = purchaseGridInput.closest('[data-cart-key]');
                    const column = Number(purchaseGridInput.dataset.col);
                    const allRows = this.visibleResults('tr[data-cart-key], div[data-cart-key][data-cart-row]');
                    const rows = allRows.filter(row => row.querySelector('[data-purchase-grid-input]'));
                    const rowIndex = rows.indexOf(currentRow);
                    if (rowIndex < 0) return;

                    let destinationRow = currentRow;
                    let destinationColumn = column;

                    if (key === 'ArrowUp' || key === 'ArrowDown') {
                        // Vertical arrows always change PRODUCT ROW, never the field.
                        const offset = key === 'ArrowDown' ? 1 : -1;
                        destinationRow = rows[Math.max(0, Math.min(rows.length - 1, rowIndex + offset))];
                    } else if (key === 'ArrowLeft' || key === 'ArrowRight') {
                        // In RTL, Right moves to the visually right field; Left to the visually left field.
                        const columns = [0, 1, 2].filter(index => currentRow.querySelector(`[data-purchase-grid-input][data-col="${index}"]`));
                        const currentPosition = columns.indexOf(column);
                        const nextPosition = currentPosition + (key === 'ArrowRight' ? -1 : 1);
                        if (nextPosition >= 0 && nextPosition < columns.length) {
                            destinationColumn = columns[nextPosition];
                        }
                    } else if (key === 'Enter') {
                        const columns = [0, 1, 2].filter(index => currentRow.querySelector(`[data-purchase-grid-input][data-col="${index}"]`));
                        const position = columns.indexOf(column);
                        if (position >= 0 && position < columns.length - 1) {
                            destinationColumn = columns[position + 1];
                        } else if (rowIndex < rows.length - 1) {
                            destinationRow = rows[rowIndex + 1];
                            destinationColumn = 0;
                        } else {
                            this.productInput()?.focus();
                            return;
                        }
                    }

                    const next = [...destinationRow.querySelectorAll('[data-purchase-grid-input]')]
                        .find(input => Number(input.dataset.col) === destinationColumn);
                    if (next && next !== purchaseGridInput) {
                        // Move actual DOM focus; CSS :focus-within highlights ONLY its row.
                        next.focus({ preventScroll: true });
                        next.select();
                        // Clear of the sticky header and entry row, so the chosen item stays visible.
                        window.revealInvoiceRow ? window.revealInvoiceRow(destinationRow) : destinationRow.scrollIntoView({ block: 'nearest', inline: 'nearest' });
                    }
                    return;
                }

                if (key === 'F2') {
                    event.preventDefault();
                    if (event.shiftKey) {
                        this.$wire.requestNewInvoice();
                    } else {
                        this.entryRef('priceHistoryTrigger')?.click();
                    }
                    return;
                }

                if (key === 'F3') {
                    event.preventDefault();
                    this.$wire.saveInvoice();
                    return;
                }

                if (key === 'F6') {
                    event.preventDefault();
                    this.$wire.saveAndPrint();
                    return;
                }

                if (key === 'F7') {
                    event.preventDefault();
                    this.$wire.togglePurchaseSearch();
                    return;
                }

                if (key === 'F8') {
                    event.preventDefault();
                    this.$nextTick(() => this.supplierInput()?.focus());
                    return;
                }

                if (key === 'F9') {
                    event.preventDefault();
                    this.$nextTick(() => this.productInput()?.focus());
                    return;
                }

                if (key === 'Escape') {
                    const supplierBox = this.visibleResults('[data-supplier-result]').length > 0;
                    const productBox = this.visibleResults('[data-product-result]').length > 0;

                    if (supplierBox || productBox) {
                        event.preventDefault();
                        this.supplierIndex = -1;
                        this.productIndex = -1;
                    }

                    if (!isTextField) {
                        this.$wire.requestNewInvoice();
                    }

                    return;
                }

                if (isTextField) {
                    if (key === 'ArrowDown' || key === 'ArrowUp') {
                        if (target?.matches?.('#supplier-search-input')) {
                            event.preventDefault();
                            this.moveSupplier(key === 'ArrowDown' ? 1 : -1);
                            return;
                        }

                        if (target?.matches?.('#product-name-input')) {
                            event.preventDefault();
                            this.moveProduct(key === 'ArrowDown' ? 1 : -1);
                            return;
                        }
                    }

                    if (key === 'Enter') {
                        if (target?.matches?.('#supplier-search-input')) {
                            event.preventDefault();
                            this.selectActiveSupplier();
                            return;
                        }

                        if (target?.matches?.('#product-code-input')) {
                            event.preventDefault();
                            // No barcode typed: Enter moves on to the item name.
                            if (target.value.trim() === '') {
                                const nameInput = this.$el.querySelector('#product-name-input');
                                nameInput?.focus();
                                nameInput?.select();
                                return;
                            }
                            const barcodeMatched = await this.$wire.scanBarcodeToCart(target.value, true);
                            if (barcodeMatched) {
                                this.productIndex = -1;
                            }
                            return;
                        }

                        if (target?.matches?.('#product-name-input')) {
                            event.preventDefault();
                            // If user navigated with arrows, choose the highlighted result first.
                            const results = this.visibleResults('[data-product-result]');
                            if (this.productIndex >= 0 && results[this.productIndex]) {
                                results[this.productIndex].querySelector('button')?.click();
                                this.productIndex = -1;
                                return;
                            }

                            // Enter selects only an exact product number or barcode.
                            // A partial search must be explicitly chosen with arrows or a click.
                            const barcodeMatched = await this.$wire.scanBarcodeToCart(target.value, true);
                            if (barcodeMatched) {
                                this.productIndex = -1;
                                return;
                            }
                            return;
                        }
                    }

                    return;
                }

                // Outside search and invoice grid, arrows never change invoices.

            }, { signal: this.keyboardController.signal, capture: true });
        },

        moveSupplier(direction) {
            const nodes = this.visibleResults('[data-supplier-result]');
            if (!nodes.length) return;

            this.supplierIndex += direction;

            if (this.supplierIndex < 0) this.supplierIndex = nodes.length - 1;
            if (this.supplierIndex >= nodes.length) this.supplierIndex = 0;

            nodes.forEach((node, index) => {
                node.classList.toggle('search-result-active', index === this.supplierIndex);
                node.classList.toggle('ring-1', index === this.supplierIndex);
                node.classList.toggle('ring-(--ui-primary)/30', index === this.supplierIndex);
            });

            nodes[this.supplierIndex]?.scrollIntoView({ block: 'nearest' });
        },

        moveProduct(direction) {
            const nodes = this.visibleResults('[data-product-result]');
            if (!nodes.length) return;

            this.productIndex += direction;

            if (this.productIndex < 0) this.productIndex = nodes.length - 1;
            if (this.productIndex >= nodes.length) this.productIndex = 0;

            nodes.forEach((node, index) => {
                node.classList.toggle('search-result-active', index === this.productIndex);
                node.classList.toggle('ring-1', index === this.productIndex);
                node.classList.toggle('ring-(--ui-primary)/30', index === this.productIndex);
            });

            nodes[this.productIndex]?.scrollIntoView({ block: 'nearest' });
        },

        selectActiveSupplier() {
            const active = this.visibleResults('[data-supplier-result]')[this.supplierIndex];

            if (active) {
                active.click();
                return;
            }

            const first = this.visibleResults('[data-supplier-result]')[0];
            first?.click();
        },
    }));

    Livewire.on('share-invoice-pdf', async ({ url, filename, message }) => {
        try {
            const response = await fetch(url, { credentials: 'same-origin' });

            if (!response.ok) {
                throw new Error('PDF download failed');
            }

            const file = new File([await response.blob()], filename, { type: 'application/pdf' });

            if (navigator.canShare?.({ files: [file] })) {
                await navigator.share({ files: [file], text: message, title: filename });

                return;
            }

            const downloadUrl = URL.createObjectURL(file);
            const link = document.createElement('a');
            link.href = downloadUrl;
            link.download = filename;
            link.click();
            URL.revokeObjectURL(downloadUrl);
            window.open('https://wa.me/?text=' + encodeURIComponent(message + '\n\nتم تنزيل ملف PDF؛ أرفقه في المحادثة.'), '_blank', 'noopener');
        } catch {
            window.open('https://wa.me/?text=' + encodeURIComponent(message), '_blank', 'noopener');
        }
    });

    Livewire.on('print-purchase-invoice', ({ invoice }) => {
        if (invoice?.pdf_url && window.printPdf) { window.printPdf(invoice.pdf_url, invoice.file_title); return; }
        const esc = (value) => String(value ?? '')
            .replaceAll('&', '&amp;')
            .replaceAll('<', '&lt;')
            .replaceAll('>', '&gt;')
            .replaceAll('"', '&quot;')
            .replaceAll("'", '&#039;');

        const money = (value) => Number(value || 0).toLocaleString('en-US', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        });

        const rows = (invoice.items || []).map((item, index) => `
            <tr>
                <td>${index + 1}</td>
                <td data-print-product-number>${esc(item.product_number ?? '')}</td>
                <td>${esc(item.name)}</td>
                <td>${money(item.quantity)}${Number(item.bonus || 0) > 0 ? '<br><small data-print-bonus>+ ' + money(item.bonus) + ' بونص</small>' : ''}</td>
                <td>${money(item.price)}</td>
                <td>${money(item.discount)}</td>
                <td>${money(item.total)}</td>
            </tr>
        `).join('');

        const html = `
            <!doctype html>
            <html lang="ar" dir="rtl">
            <head>
                <meta charset="utf-8">
                <title>${esc(invoice.file_title ?? ('فاتورة مشتريات ' + (invoice.number ?? '')))}</title>
                <style>
                    * { box-sizing: border-box; }
                    body {
                        margin: 0;
                        padding: 14mm;
                        color: #111827;
                        font-family: Arial, Tahoma, sans-serif;
                        background: #fff;
                    }
                    .head { display:flex; justify-content:space-between; gap:20px; border-bottom:2px solid #111827; padding-bottom:12px; margin-bottom:18px; }
                    h1 { margin:0 0 5px; font-size:24px; }
                    .muted { color:#6b7280; font-size:12px; }
                    .meta { display:grid; grid-template-columns: 1fr 1fr; gap:8px 20px; margin-bottom:18px; }
                    .meta div { padding:8px 10px; background:#f8fafc; border:1px solid #e5e7eb; border-radius:8px; }
                    table { width:100%; border-collapse:collapse; }
                    th, td { border-bottom:1px solid #e5e7eb; padding:8px 7px; font-size:12px; text-align:right; }
                    th { background:#f8fafc; font-weight:700; }
                    .totals { width:380px; max-width:100%; margin-top:18px; margin-right:0; margin-left:auto; }
                    .line { display:flex; justify-content:space-between; padding:7px 0; font-size:13px; }
                    .grand { border-top:2px solid #111827; margin-top:5px; padding-top:10px; font-size:17px; font-weight:800; }
                    .notes { margin-top:18px; border-top:1px solid #e5e7eb; padding-top:10px; font-size:12px; }
                    @page { size:A4; margin:10mm; }
                    @media print { body { padding:0; } }
                </style>
            </head>
            <body>
                <div class="head">
                    <div>
                        <div data-invoice-store-name style="font-size:20px;font-weight:700;margin-bottom:8px">${esc(invoice.store_name ?? '')}</div>
                            <h1>فاتورة مشتريات</h1>
                        <div class="muted">نظام إدارة المشتريات</div>
                    </div>
                    <div>
                        <div><strong>رقم الفاتورة:</strong> ${esc(invoice.number)}</div>
                        <div class="muted">${esc(invoice.date)}</div>
                    </div>
                </div>

                <div class="meta">
                    <div><strong>المورد:</strong> ${esc(invoice.supplier)}</div>
                </div>

                <table>
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>رقم الصنف</th>
                            <th>المادة</th>
                            <th>الكمية</th>
                            <th>التكلفة</th>
                            <th>الخصم</th>
                            <th>الإجمالي</th>
                        </tr>
                    </thead>
                    <tbody>${rows}</tbody>
                </table>

                <div class="totals">
                    <div class="line"><span>المجموع الفرعي</span><strong>${money(invoice.subtotal)}</strong></div>
                    <div class="line"><span>الخصم</span><strong>${money(invoice.discount)}</strong></div>
                    ${invoice.show_tax ? `<div class="line"><span>الضريبة</span><strong>${money(invoice.tax)}</strong></div>` : ''}
                    <div class="line grand"><span>الإجمالي</span><strong>${money(invoice.total)}</strong></div>
                    <div class="line"><span>المدفوع</span><strong>${money(invoice.paid)}</strong></div>
                    <div class="line"><span>المتبقي من الفاتورة</span><strong>${money(invoice.remaining)}</strong></div>
                    ${invoice.account_balance != null ? `<div class="line"><span>رصيد الحساب الحالي بعد الفاتورة</span><strong>${money(invoice.account_balance)}</strong></div>` : ''}
                </div>

                ${invoice.notes ? `<div class="notes"><strong>ملاحظات:</strong> ${esc(invoice.notes)}</div>` : ''}


                <script>
                    window.onload = function() {
                        setTimeout(function() { window.print(); }, 200);
                    };
                <\/script>
            </body>
            </html>
        `;

        const printWindow = window.open('', '_blank', 'width=1100,height=900');

        if (!printWindow) return;

        printWindow.document.open();
        printWindow.document.write(html);
        printWindow.document.close();
    });
</script>
@endscript
