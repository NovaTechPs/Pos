<?php

use Livewire\Component;
use Livewire\WithPagination;
use App\Models\BranchProduct;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Party;
use App\Models\Tenant;
use App\Models\Payment;
use App\Models\Product;
use App\Models\TenantSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

new class extends Component {
    use \App\Concerns\AsksAboutInvoiceReceipts;
    use WithPagination;

    /*
    |--------------------------------------------------------------------------
    | Search / Products
    |--------------------------------------------------------------------------
    */

    public string $search = '';

    /*
    |--------------------------------------------------------------------------
    | Customer Search
    |--------------------------------------------------------------------------
    */

    public string $customerSearch = '';
    public bool $showCustomerDropdown = false;

    /*
    |--------------------------------------------------------------------------
    | Cart
    |--------------------------------------------------------------------------
    */

    public array $cart = [];

    /*
    |--------------------------------------------------------------------------
    | Customer
    |--------------------------------------------------------------------------
    */

    public ?int $selectedCustomerId = null;

    /*
    |--------------------------------------------------------------------------
    | Invoice
    |--------------------------------------------------------------------------
    */

    public string $notes = '';

    public float $paidAmount = 0;

    // الفاتورة القديمة: يتم تحميلها أولاً للعرض، ثم تفعيل التعديل.
    public ?int $currentInvoiceId = null;
    public ?int $editingInvoiceId = null;
    public bool $invoiceEditMode = false;
    public string $invoiceSearch = '';
    public bool $showInvoiceSearch = false;
    public ?int $previousInvoiceId = null;
    public ?int $nextInvoiceId = null;

    public string $paymentMethod = 'cash';

    /*
    |--------------------------------------------------------------------------
    | Discount
    |--------------------------------------------------------------------------
    */

    public string $discountType = 'fixed';

    public float $discountAmount = 0;

    public float $discountRate = 0;

    /*
    |--------------------------------------------------------------------------
    | WhatsApp
    |--------------------------------------------------------------------------
    */

    public bool $sendWhatsapp = false;

    /*
    |--------------------------------------------------------------------------
    | Price History
    |--------------------------------------------------------------------------
    */

    public bool $showPriceHistoryModal = false;

    public ?array $selectedHistoryItem = null;

    /*
    |--------------------------------------------------------------------------
    | New Invoice Confirmation
    |--------------------------------------------------------------------------
    */

    public bool $showNewInvoiceConfirm = false;

    /*
    |--------------------------------------------------------------------------
    | Below Cost Confirmation
    |--------------------------------------------------------------------------
    */

    public bool $showBelowCostConfirm = false;

    public ?int $pendingBelowCostProductId = null;

    public float $pendingBelowCostPrice = 0;

    /*
    |--------------------------------------------------------------------------
    | UI
    |--------------------------------------------------------------------------
    */

    public bool $isSaving = false;

    /*
    |--------------------------------------------------------------------------
    | Receipt Voucher
    |--------------------------------------------------------------------------
    */

    public bool $showReceiptForm = false;

    public string $receiptPartySearch = '';

    public bool $receiptPartyDropdownOpen = false;

    public ?int $receiptPartyId = null;

    public string $receiptPaymentDate = '';

    public string $receiptPaymentMethod = 'cash';

    public string $receiptAmount = '';

    public string $receiptNotes = '';

    public string $receiptVoucherNumber = '';

    // السند القديم: نفس النموذج الحالي، لكن يمكن تحميل سند سابق وتعديله.
    public ?int $editingReceiptId = null;
    public bool $receiptEditMode = false;
    public string $receiptSearch = '';
    public bool $showReceiptSearch = false;
    public bool $showReceiptOptions = false;
    public ?int $previousReceiptId = null;
    public ?int $nextReceiptId = null;

    /*
    |--------------------------------------------------------------------------
    | Tenant / Branch
    |--------------------------------------------------------------------------
    */

    private function tenantId(): ?int
    {
        $user = auth()->user();

        return session('active_tenant_id') ?: $user?->tenant_id ?: $user?->tenants?->first()?->id;
    }

    private function branchId(): ?int
    {
        $user = auth()->user();

        return session('active_branch_id') ?: $user?->branch_id;
    }

    private function currentUser(): ?object
    {
        return auth()->user();
    }

    public function mount(): void
    {
        $invoiceId = request()->integer('invoice');

        if ($invoiceId > 0) {
            $this->loadOldInvoice($invoiceId);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Stock Settings
    |--------------------------------------------------------------------------
    | These settings only control stock availability for this wholesale page.
    | The existing UI, invoice flow, payments, discounts and other tasks remain
    | unchanged.
    */

    private function allowNegativeStock(): bool
    {
        $tenantId = $this->tenantId();

        if (!$tenantId) {
            return false;
        }

        return TenantSetting::getBool((int) $tenantId, 'allow_negative_stock', false);
    }

    private function unifiedStock(): bool
    {
        $tenantId = $this->tenantId();

        if (!$tenantId) {
            return false;
        }

        return TenantSetting::getBool((int) $tenantId, 'unified_stock', false);
    }

    private function availableStock(int $tenantId, int $productId, int $branchId): float
    {
        $query = BranchProduct::query()->where('tenant_id', $tenantId)->where('product_id', $productId);

        if (!$this->unifiedStock()) {
            $query->where('branch_id', $branchId);
        }

        return (float) $query->sum('stock_quantity');
    }

    private function saleBranchProduct(int $tenantId, int $productId, int $branchId): ?BranchProduct
    {
        $current = BranchProduct::query()->where('tenant_id', $tenantId)->where('branch_id', $branchId)->where('product_id', $productId)->with('product')->first();

        if ($current || !$this->unifiedStock()) {
            return $current;
        }

        return BranchProduct::query()->where('tenant_id', $tenantId)->where('product_id', $productId)->with('product')->orderBy('id')->first();
    }

    /*
    |--------------------------------------------------------------------------
    | Search
    |--------------------------------------------------------------------------
    */

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /*
    |--------------------------------------------------------------------------
    | Customer Search
    |--------------------------------------------------------------------------
    */

    public function updatedCustomerSearch(): void
    {
        $this->showCustomerDropdown = true;
    }

    public function openCustomerDropdown(): void
    {
        $this->showCustomerDropdown = true;
    }

    public function closeCustomerDropdown(): void
    {
        $this->showCustomerDropdown = false;
    }

    public function selectCustomer(int $customerId): void
    {
        $tenantId = $this->tenantId();

        if (!$tenantId) {
            session()->flash('error', 'تعذر تحديد المتجر الحالي.');
            return;
        }

        $customer = Party::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('type', ['customer', 'supplier', 'both'])
            ->where('is_active', true)
            ->find($customerId);

        if (!$customer) {
            session()->flash('error', 'الزبون المحدد غير صالح.');
            return;
        }

        $this->selectedCustomerId = $customer->id;
        $this->customerSearch = $customer->name;
        $this->showCustomerDropdown = false;
    }

    public function clearCustomer(): void
    {
        $this->selectedCustomerId = null;
        $this->customerSearch = '';
        $this->showCustomerDropdown = false;
    }

    /*
    |--------------------------------------------------------------------------
    | Discount
    |--------------------------------------------------------------------------
    */

    public function updatedDiscountType(): void
    {
        if ($this->discountType === 'percentage') {
            $this->discountAmount = 0;
        } else {
            $this->discountRate = 0;
        }
    }

    public function updatedDiscountAmount($value): void
    {
        $this->discountAmount = max(0, (float) $value);
    }

    public function updatedDiscountRate($value): void
    {
        $this->discountRate = min(100, max(0, (float) $value));
    }

    /*
    |--------------------------------------------------------------------------
    | Payment
    |--------------------------------------------------------------------------
    */

    public function updatedPaidAmount($value): void
    {
        // السماح بأن يكون المدفوع أكبر من إجمالي الفاتورة.
        $this->paidAmount = max(0, round((float) $value, 2));
    }

    public function setFullPayment(): void
    {
        $this->paidAmount = $this->total;
    }

    public function setPaymentAmount(float $amount): void
    {
        $this->paidAmount = max(0, round($amount, 2));
    }

    /*
    |--------------------------------------------------------------------------
    | Barcode
    |--------------------------------------------------------------------------
    */

    public function searchBarcode(): void
    {
        $term = trim($this->search);

        if ($term === '') {
            return;
        }

        $tenantId = $this->tenantId();
        $branchId = $this->branchId();

        if (!$tenantId || !$branchId) {
            session()->flash('error', 'لا يمكن إصدار فاتورة قبل ربط المستخدم بمتجر وفرع.');

            return;
        }

        /*
        |--------------------------------------------------------------------------
        | Exact barcode first
        |--------------------------------------------------------------------------
        */

        $product = Product::query()
            ->where('products.tenant_id', $tenantId)
            ->whereHas('barcodes', function ($query) use ($term) {
                $query->where('barcode', $term);
            })
            ->whereHas('branchProducts', function ($query) use ($branchId) {
                if (!$this->unifiedStock()) {
                    $query->where('branch_id', $branchId);
                }
            })
            ->first();

        if (!$product) {
            session()->flash('error', 'لم يتم العثور على منتج بهذا الباركود.');

            return;
        }

        $this->addToCart($product->id);

        $this->search = '';

        $this->resetPage();
    }

    /*
    |--------------------------------------------------------------------------
    | Cart
    |--------------------------------------------------------------------------
    */

    public function addToCart(int $productId): void
    {
        if ($this->editingInvoiceId && !$this->invoiceEditMode) {
            session()->flash('error', 'الفاتورة القديمة للعرض فقط. اضغط «تعديل» أولاً.');
            return;
        }
        $tenantId = $this->tenantId();
        $branchId = $this->branchId();

        if (!$tenantId || !$branchId) {
            session()->flash('error', 'المستخدم غير مرتبط بفرع.');

            return;
        }

        $branchProduct = $this->saleBranchProduct($tenantId, $productId, $branchId);

        if (!$branchProduct?->product) {
            session()->flash('error', 'المنتج غير مرتبط بأي فرع في المتجر.');

            return;
        }

        $stock = $this->availableStock($tenantId, $productId, $branchId);

        $currentQty = (float) ($this->cart[$productId]['quantity'] ?? 0);

        if (!$this->allowNegativeStock() && $stock <= $currentQty) {
            session()->flash('error', "الكمية المتوفرة من {$branchProduct->product->name} هي {$stock}.");

            return;
        }

        $price = (float) ($branchProduct->wholesale_price > 0 ? $branchProduct->wholesale_price : $branchProduct->retail_price);

        /*
        |--------------------------------------------------------------------------
        | Existing item
        |--------------------------------------------------------------------------
        */

        if (isset($this->cart[$productId])) {
            $this->cart[$productId]['quantity'] = $currentQty + 1;

            // بعد إضافة الصنف/زيادة كميته انزل بالسلة إلى آخر صنف.
            $this->dispatch('wholesale-cart-added');

            return;
        }

        /*
        |--------------------------------------------------------------------------
        | New item
        |--------------------------------------------------------------------------
        */

        $this->cart[$productId] = [
            'id' => $branchProduct->product->id,
            'name' => $branchProduct->product->name,
            'image' => $branchProduct->product->image,
            'price' => $price,
            'cost' => (float) $branchProduct->product->cost_price,
            'quantity' => 1,
            'stock' => $stock,
        ];

        // بعد إضافة الصنف انزل بالسلة إلى آخر صنف مباشرة.
        $this->dispatch('wholesale-cart-added');
    }

    public function updateQuantity(int $productId, $qty): void
    {
        if ($this->editingInvoiceId && !$this->invoiceEditMode) {
            session()->flash('error', 'الفاتورة القديمة للعرض فقط. اضغط «تعديل» أولاً.');
            return;
        }
        if (!isset($this->cart[$productId])) {
            return;
        }

        $qty = (float) $qty;

        if ($qty <= 0) {
            unset($this->cart[$productId]);

            return;
        }

        $tenantId = $this->tenantId();
        $branchId = $this->branchId();

        $stock = $tenantId && $branchId ? $this->availableStock($tenantId, $productId, $branchId) : 0;

        if (!$this->allowNegativeStock() && $qty > $stock) {
            $this->cart[$productId]['quantity'] = $stock;

            session()->flash('error', "الكمية المطلوبة تتجاوز المخزون المتاح من {$this->cart[$productId]['name']}.");

            return;
        }

        $this->cart[$productId]['quantity'] = $qty;
        $this->cart[$productId]['stock'] = $stock;
    }

    /*
    |--------------------------------------------------------------------------
    | Price
    |--------------------------------------------------------------------------
    */

    public function updatePrice(int $productId, $newPrice): void
    {
        if ($this->editingInvoiceId && !$this->invoiceEditMode) {
            session()->flash('error', 'الفاتورة القديمة للعرض فقط. اضغط «تعديل» أولاً.');
            return;
        }
        if (!isset($this->cart[$productId])) {
            return;
        }

        $price = max(0, (float) $newPrice);

        $cost = (float) ($this->cart[$productId]['cost'] ?? 0);

        /*
        |--------------------------------------------------------------------------
        | Below cost
        |--------------------------------------------------------------------------
        */

        if ($price < $cost && $cost > 0) {
            if (!$this->canSellBelowCost()) {
                $this->pendingBelowCostProductId = $productId;
                $this->pendingBelowCostPrice = $price;
                $this->showBelowCostConfirm = true;

                return;
            }
        }

        $this->cart[$productId]['price'] = $price;
    }

    private function canSellBelowCost(): bool
    {
        $user = $this->currentUser();

        if (!$user) {
            return false;
        }

        /*
        |--------------------------------------------------------------------------
        | If your project already has permissions/spatie permissions,
        | this will work directly.
        |--------------------------------------------------------------------------
        */

        if (method_exists($user, 'can')) {
            return (bool) $user->can('sell-below-cost');
        }

        return false;
    }

    public function confirmBelowCostPrice(): void
    {
        if (!$this->pendingBelowCostProductId || !isset($this->cart[$this->pendingBelowCostProductId])) {
            $this->cancelBelowCostPrice();

            return;
        }

        /*
        |--------------------------------------------------------------------------
        | Explicit confirmation does not bypass authorization.
        |--------------------------------------------------------------------------
        */

        if (!$this->canSellBelowCost()) {
            session()->flash('error', 'لا تملك صلاحية البيع بأقل من التكلفة.');

            $this->cancelBelowCostPrice();

            return;
        }

        $this->cart[$this->pendingBelowCostProductId]['price'] = max(0, $this->pendingBelowCostPrice);

        $this->cancelBelowCostPrice();
    }

    public function cancelBelowCostPrice(): void
    {
        $this->pendingBelowCostProductId = null;
        $this->pendingBelowCostPrice = 0;
        $this->showBelowCostConfirm = false;
    }

    /*
    |--------------------------------------------------------------------------
    | Remove / Clear
    |--------------------------------------------------------------------------
    */

    public function removeFromCart(int $productId): void
    {
        if ($this->editingInvoiceId && !$this->invoiceEditMode) {
            session()->flash('error', 'الفاتورة القديمة للعرض فقط. اضغط «تعديل» أولاً.');
            return;
        }
        unset($this->cart[$productId]);
    }

    /*
    |--------------------------------------------------------------------------
    | Old Invoice - Load / Edit
    |--------------------------------------------------------------------------
    */

    public function openPreviousInvoice(): void
    {
        $invoice = Order::query()
            ->where("tenant_id", $this->tenantId())
            ->where("branch_id", $this->branchId())
            ->where("type", "wholesale")
            ->latest("id")
            ->first();

        if (!$invoice) {
            session()->flash("error", "لا توجد فواتير سابقة.");
            return;
        }

        $this->loadOldInvoice($invoice->id);
    }

    public function openInvoiceSearch(): void
    {
        $this->invoiceSearch = '';
        $this->showInvoiceSearch = true;
    }

    public function closeInvoiceSearch(): void
    {
        $this->showInvoiceSearch = false;
        $this->invoiceSearch = '';
    }

    public function searchOldInvoice(): void
    {
        $tenantId = $this->tenantId();
        $branchId = $this->branchId();
        $query = trim(strtr(trim($this->invoiceSearch), array_combine(mb_str_split('٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹'), str_split('01234567890123456789'))));

        if (!$tenantId || !$branchId || $query === '') {
            session()->flash('error', 'اكتب رقم الفاتورة أولاً.');
            return;
        }

        // The number of a deleted invoice is reported, not answered with another invoice that contains it.
        $sameNumber = Order::withTrashed()->where('tenant_id', $tenantId)->where('branch_id', $branchId)
            ->where('type', 'wholesale')->whereInvoiceNumber($query)->get(['id', 'invoice_number', 'deleted_at']);
        if ($sameNumber->isNotEmpty() && $sameNumber->every(fn (Order $order): bool => $order->trashed())) {
            session()->flash('error', "الفاتورة {$sameNumber->first()->invoice_number} محذوفة.");
            return;
        }

        $digits = preg_replace('/\D+/', '', $query) ?: '';

        $invoice = Order::query()
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->where('type', 'wholesale')
            ->where(function ($q) use ($query, $digits) {
                $q->whereInvoiceNumber($query, partial: true);

                if ($digits !== '') {
                    $q->orWhereLike('invoice_number', "%{$digits}%");
                }
            })
            ->orderByRaw('CASE WHEN invoice_number = ? THEN 0 ELSE 1 END', [strtoupper(\App\Services\ScannedCode::documentNumber($query))])
            ->latest('id')
            ->first();

        if (!$invoice) {
            session()->flash('error', "لم يتم العثور على الفاتورة: {$query}");
            return;
        }

        $this->loadOldInvoice($invoice->id);
        $this->showInvoiceSearch = false;
        $this->invoiceSearch = '';
    }

    public function loadOldInvoice(int $invoiceId): void
    {
        $invoice = Order::query()
            ->where('tenant_id', $this->tenantId())
            ->where('branch_id', $this->branchId())
            ->where('type', 'wholesale')
            ->with('items.product')
            ->find($invoiceId);

        if (!$invoice) {
            session()->flash('error', 'لم يتم العثور على الفاتورة المطلوبة.');
            return;
        }

        $this->currentInvoiceId = $invoice->id;
        $this->editingInvoiceId = $invoice->id;
        $this->invoiceEditMode = false;
        $this->cart = [];

        foreach ($invoice->items as $item) {
            $this->cart[$item->product_id] = [
                'id' => (int) $item->product_id,
                'name' => $item->product?->name ?? 'منتج غير محدد',
                'image' => $item->product?->image,
                'price' => (float) $item->unit_price,
                'cost' => (float) ($item->cost_price ?? ($item->product?->cost_price ?? 0)),
                'quantity' => (float) $item->quantity,
                'stock' => $this->availableStock((int) $this->tenantId(), (int) $item->product_id, (int) $this->branchId()),
            ];
        }

        $this->paidAmount = (float) $invoice->paid_amount;
        $this->paymentMethod = Payment::query()
            ->where('tenant_id', $this->tenantId())
            ->where('order_id', $invoice->id)
            ->latest('id')
            ->value('payment_method') ?: 'cash';
        $this->discountAmount = (float) ($invoice->discount ?? 0);
        $this->discountType = $invoice->discount_type ?? 'fixed';
        $this->discountRate = (float) ($invoice->discount_rate ?? 0);
        $this->notes = $invoice->notes ?? '';
        $this->selectedCustomerId = $invoice->customer_id ? (int) $invoice->customer_id : null;
        $this->customerSearch = in_array($invoice->customer_name, ['زبون نقدي', 'زبون عابر'], true) ? '' : ($invoice->customer_name ?? '');
        $this->sendWhatsapp = false;
        $this->refreshInvoiceNavigation($invoice->id);

        session()->flash('message', "تم تحميل الفاتورة {$invoice->invoice_number}. اضغط «تعديل» لتغييرها.");
    }

    private function refreshInvoiceNavigation(int $invoiceId): void
    {
        $base = Order::query()->where('tenant_id', $this->tenantId())->where('branch_id', $this->branchId())->where('type', 'wholesale');
        $this->previousInvoiceId = (clone $base)->where('id', '<', $invoiceId)->max('id');
        $this->nextInvoiceId = (clone $base)->where('id', '>', $invoiceId)->min('id');
    }

    public function previousInvoice(): void
    {
        // إذا لم تكن هناك فاتورة مفتوحة، افتح آخر فاتورة محفوظة مباشرة.
        if (!$this->currentInvoiceId) {
            $invoice = Order::query()
                ->where('tenant_id', $this->tenantId())
                ->where('branch_id', $this->branchId())
                ->where('type', 'wholesale')
                ->latest('id')
                ->first();

            if (!$invoice) {
                session()->flash('error', 'لا توجد فواتير سابقة.');
                return;
            }

            $this->loadOldInvoice($invoice->id);
            return;
        }

        $this->refreshInvoiceNavigation($this->currentInvoiceId);
        if (!$this->previousInvoiceId) {
            session()->flash('error', 'لا توجد فاتورة سابقة.');
            return;
        }

        $this->loadOldInvoice($this->previousInvoiceId);
    }

    public function nextInvoice(): void
    {
        if (!$this->currentInvoiceId) return;
        $this->refreshInvoiceNavigation($this->currentInvoiceId);
        if (!$this->nextInvoiceId) { session()->flash('error', 'لا توجد فاتورة لاحقة.'); return; }
        $this->loadOldInvoice($this->nextInvoiceId);
    }

    public function editOldInvoice(): void
    {
        if (!$this->editingInvoiceId) {
            session()->flash('error', 'لا توجد فاتورة قديمة محملة.');
            return;
        }

        $this->invoiceEditMode = true;
        session()->flash('message', 'تم تفعيل تعديل الفاتورة القديمة. عدّل الأصناف ثم احفظ.');
    }

    public function cancelOldInvoiceEdit(): void
    {
        if (!$this->editingInvoiceId) {
            return;
        }

        $this->loadOldInvoice($this->editingInvoiceId);
    }

    protected function resumeInvoiceSave(string $mode): mixed
    {
        $this->completeSale($mode === 'print');

        return null;
    }

    private function updateOldInvoice(bool $shouldPrint = false): void
    {
        $tenantId = $this->tenantId();
        $branchId = $this->branchId();
        $user = $this->currentUser();
        $invoiceId = $this->editingInvoiceId;

        if (!$tenantId || !$branchId || !$user || !$invoiceId) {
            session()->flash('error', 'تعذر تحديد الفاتورة القديمة.');
            return;
        }

        if (!$this->invoiceEditMode) {
            session()->flash('error', 'الفاتورة القديمة للعرض فقط. اضغط «تعديل» أولاً.');
            return;
        }

        if (empty($this->cart)) {
            session()->flash('error', 'لا يمكن حفظ فاتورة قديمة بدون أصناف.');
            return;
        }

        $newCustomer = $this->selectedCustomerId ? Party::query()->where('tenant_id', $tenantId)->find($this->selectedCustomerId) : null;
        if ($this->asksAboutReceipts((int) $invoiceId, $newCustomer, $shouldPrint ? 'print' : 'save')) {
            return;
        }
        if ($this->deleteReceiptsOfPreviousCustomer === true) {
            $this->paidAmount = 0;
        }

        $this->isSaving = true;
        $items = [];
        $subtotal = 0.0;
        $totalCost = 0.0;
        $previousBalance = 0.0;
        $currentBalance = 0.0;
        $order = null;

        try {
            DB::transaction(function () use ($tenantId, $branchId, $user, $invoiceId, &$items, &$subtotal, &$totalCost, &$previousBalance, &$currentBalance, &$order) {
                $order = Order::query()
                    ->where('tenant_id', $tenantId)
                    ->where('branch_id', $branchId)
                    ->where('type', 'wholesale')
                    ->whereKey($invoiceId)
                    ->with('items')
                    ->lockForUpdate()
                    ->first();

                if (!$order) {
                    throw new \RuntimeException('الفاتورة القديمة غير موجودة.');
                }

                $oldCustomerId = $order->customer_id ? (int) $order->customer_id : null;
                $oldEffect = round((float) $order->total - (float) $order->paid_amount, 2);

                // إعادة مخزون الفاتورة القديمة أولاً.
                foreach ($order->items as $oldItem) {
                    $row = BranchProduct::query()
                        ->where('tenant_id', $tenantId)
                        ->where('branch_id', $branchId)
                        ->where('product_id', $oldItem->product_id)
                        ->lockForUpdate()
                        ->first();

                    if (!$row) {
                        throw new \RuntimeException("المنتج رقم {$oldItem->product_id} غير مرتبط بالفرع الحالي.");
                    }

                    $oldQty = (float) $oldItem->quantity;
                    $row->stock_quantity = (float) $row->stock_quantity + $oldQty;
                    $row->save();
                }

                $customer = null;
                if ($this->selectedCustomerId) {
                    $customer = Party::query()
                        ->where('tenant_id', $tenantId)
                        ->whereIn('type', ['customer', 'supplier', 'both'])
                        ->where('is_active', true)
                        ->lockForUpdate()
                        ->find($this->selectedCustomerId);

                    if (!$customer) {
                        throw new \RuntimeException('الزبون المحدد غير صالح.');
                    }
                }

                if ($oldCustomerId && (!$customer || (int) $customer->id !== $oldCustomerId)) {
                    $oldCustomer = Party::query()->where('tenant_id', $tenantId)->lockForUpdate()->find($oldCustomerId);
                    if ($oldCustomer) {
                        app(\App\Services\PartyBalance::class)->applySale($oldCustomer, -($oldEffect));
                    }
                }

                if ($customer) {
                    $previousBalance = (float) $customer->current_balance;
                }

                foreach ($this->cart as $rawItem) {
                    $productId = (int) ($rawItem['id'] ?? 0);
                    $quantity = (float) ($rawItem['quantity'] ?? 0);
                    $price = max(0, (float) ($rawItem['price'] ?? 0));

                    if ($productId <= 0 || $quantity <= 0) {
                        throw new \RuntimeException('يوجد صنف أو كمية غير صالحة في الفاتورة.');
                    }

                    $product = Product::query()->where('tenant_id', $tenantId)->whereKey($productId)->first();
                    if (!$product) {
                        throw new \RuntimeException('أحد المنتجات لم يعد متاحاً.');
                    }

                    $stockRow = BranchProduct::query()
                        ->where('tenant_id', $tenantId)
                        ->where('branch_id', $branchId)
                        ->where('product_id', $productId)
                        ->lockForUpdate()
                        ->first();

                    if (!$stockRow) {
                        throw new \RuntimeException("المنتج {$product->name} غير مرتبط بالفرع الحالي.");
                    }

                    $available = (float) $stockRow->stock_quantity;
                    if (!$this->allowNegativeStock() && $available < $quantity) {
                        throw new \RuntimeException("الكمية المتوفرة من {$product->name} غير كافية. المتوفر: {$available}.");
                    }

                    $minimum = (float) ($stockRow->min_wholesale_quantity ?? 1);
                    if ($quantity < $minimum) {
                        throw new \RuntimeException("الحد الأدنى للبيع بالجملة من {$product->name} هو {$minimum}.");
                    }

                    $cost = round((float) $product->cost_price, 2);
                    if ($price < $cost && $cost > 0 && !$this->canSellBelowCost()) {
                        throw new \RuntimeException("سعر المنتج {$product->name} أقل من التكلفة، ولا تملك صلاحية البيع بأقل من التكلفة.");
                    }

                    $lineTotal = round($price * $quantity, 2);
                    $lineCost = round($cost * $quantity, 2);
                    $subtotal += $lineTotal;
                    $totalCost += $lineCost;
                    $items[] = [
                        'product_id' => $productId,
                        'name' => $product->name,
                        'quantity' => $quantity,
                        'unit_price' => $price,
                        'cost_price' => $cost,
                        'total_price' => $lineTotal,
                        'total_cost' => $lineCost,
                    ];

                    \App\Services\StockMovementContext::forDocument($order, fn () => $stockRow->decrement('stock_quantity', $quantity));
                }

                $discount = $this->discountType === 'percentage'
                    ? round(($subtotal * min(100, max(0, $this->discountRate))) / 100, 2)
                    : min($subtotal, max(0, $this->discountAmount));
                $total = max(0, round($subtotal - $discount, 2));
                $paid = round(max(0, (float) $this->paidAmount), 2);
                $status = $paid >= $total ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid');

                $order->update([
                    'customer_id' => $customer?->id,
                    'customer_name' => $customer?->name ?? 'زبون نقدي',
                    'customer_phone' => $customer?->phone,
                    'subtotal' => $subtotal,
                    'discount_type' => $this->discountType,
                    'discount_rate' => $this->discountType === 'percentage' ? $this->discountRate : 0,
                    'discount' => $discount,
                    'total' => $total,
                    'total_cost' => $totalCost,
                    'total_profit' => round($total - $totalCost, 2),
                    'paid_amount' => $paid,
                    'payment_status' => $status,
                    'notes' => trim($this->notes) ?: null,
                ]);

                OrderItem::query()->where('tenant_id', $tenantId)->where('order_id', $order->id)->delete();
                foreach ($items as $item) {
                    OrderItem::create([
                        'tenant_id' => $tenantId,
                        'order_id' => $order->id,
                        'product_id' => $item['product_id'],
                        'quantity' => $item['quantity'],
                        'unit_price' => $item['unit_price'],
                        'total_price' => $item['total_price'],
                        'cost_price' => $item['cost_price'],
                        'total_cost' => $item['total_cost'],
                        'discount' => 0,
                    ]);
                }

                $payment = Payment::query()
                    ->where('tenant_id', $tenantId)
                    ->where('order_id', $order->id)
                    ->where('type', 'receipt')
                    ->latest('id')
                    ->lockForUpdate()
                    ->first();

                if ($payment && $paid > 0) {
                    $payment->update([
                        'party_id' => $customer?->id,
                        'amount' => $paid,
                        'payment_method' => $this->paymentMethod,
                        'notes' => 'دفعة على الفاتورة رقم: ' . $order->invoice_number,
                    ]);
                } elseif ($payment && $paid <= 0) {
                    $payment->delete();
                } elseif (!$payment && $paid > 0) {
                    Payment::create([
                        'tenant_id' => $tenantId,
                        'branch_id' => $branchId,
                        'shift_id' => null,
                        'created_by' => $user->id,
                        'type' => 'receipt',
                        'voucher_number' => \App\Services\DocumentNumber::voucher((int) $tenantId, 'receipt'),
                        'party_id' => $customer?->id,
                        'amount' => $paid,
                        'payment_method' => $this->paymentMethod,
                        'order_id' => $order->id,
                        'notes' => 'دفعة على الفاتورة رقم: ' . $order->invoice_number,
                        'payment_date' => now(),
                    ]);
                }

                $this->settleInvoiceReceipts($order, $customer);
                $newEffect = round($total - $paid, 2);
                if ($customer) {
                    if ($oldCustomerId && $oldCustomerId === (int) $customer->id) {
                        // ألغينا أثر الفاتورة القديمة من نفس الرصيد قبل حساب الأثر الجديد.
                        app(\App\Services\PartyBalance::class)->applySale($customer, $newEffect - $oldEffect);
                    } else {
                        app(\App\Services\PartyBalance::class)->applySale($customer, $newEffect);
                    }
                    $currentBalance = (float) $customer->current_balance;
                } else {
                    $currentBalance = 0.0;
                }
            });
        } catch (\Throwable $e) {
            report($e);
            session()->flash('error', $e instanceof \RuntimeException ? $e->getMessage() : 'تعذر تعديل الفاتورة القديمة. لم يتم حفظ أي تغيير.');
            $this->isSaving = false;
            return;
        }

        if ($shouldPrint && $order) {
            $this->dispatch('do-kiosk-print', data: [
                'store_name' => $order->branch?->name ?: Tenant::query()->whereKey($order->tenant_id)->value('name') ?: 'المتجر',
                'header_title' => str_contains((string) request()->userAgent(), 'Android') ? 'فاتورة مبيعات' : 'فاتورة مبيعات جملة',
                'invoice_no' => $order->invoice_number,
                'customer_name' => $order->customer_name,
                'customer_phone' => $order->customer_phone,
                'date' => $order->updated_at?->format('Y-m-d h:i A') ?? now()->format('Y-m-d h:i A'),
                'items' => $items,
                'subtotal' => (float) $order->subtotal,
                'discount' => (float) $order->discount,
                'total' => (float) $order->total,
                'paid_amount' => (float) $order->paid_amount,
                'remaining_amount' => max(0, (float) $order->total - (float) $order->paid_amount),
                'previous_balance' => $this->showsCustomerBalance($order) ? $previousBalance : null,
                'current_balance' => $this->showsCustomerBalance($order) ? $currentBalance : null,
                'has_customer' => (bool) $order->customer_id,
                'payment_method' => $this->paymentMethodLabel(),
                'notes' => $order->notes,
            ]);
        }

        $number = $order?->invoice_number;
        $this->currentInvoiceId = $order?->id;
        $this->editingInvoiceId = $order?->id;
        $this->invoiceEditMode = false;
        $this->clearCartStateAfterEdit();
        $this->isSaving = false;
        session()->flash('message', "تم تعديل الفاتورة {$number} بنجاح.");
    }

    private function clearCartStateAfterEdit(): void
    {
        $this->cart = [];
        $this->paidAmount = 0;
        $this->discountAmount = 0;
        $this->discountRate = 0;
        $this->notes = '';
        $this->selectedCustomerId = null;
        $this->customerSearch = '';
        $this->showCustomerDropdown = false;
        $this->paymentMethod = 'cash';
        $this->sendWhatsapp = false;
    }

    public function clearCart(): void
    {
        $this->cart = [];
        $this->currentInvoiceId = null;
        $this->editingInvoiceId = null;
        $this->invoiceEditMode = false;

        $this->paidAmount = 0;

        $this->discountAmount = 0;

        $this->discountRate = 0;

        $this->notes = '';

        $this->selectedCustomerId = null;

        $this->customerSearch = '';

        $this->showCustomerDropdown = false;

        $this->paymentMethod = 'cash';

        $this->sendWhatsapp = false;

        $this->cancelBelowCostPrice();
    }

    public function requestNewInvoice(): void
    {
        if (empty($this->cart)) {
            $this->clearCart();

            return;
        }

        $this->showNewInvoiceConfirm = true;
    }

    public function confirmNewInvoice(): void
    {
        $this->showNewInvoiceConfirm = false;

        $this->clearCart();
    }

    public function cancelNewInvoice(): void
    {
        $this->showNewInvoiceConfirm = false;
    }

    /*
    |--------------------------------------------------------------------------
    | Price History
    |--------------------------------------------------------------------------
    */

    public function showLastPrice(int $productId): void
    {
        $tenantId = $this->tenantId();

        if (!$tenantId) {
            return;
        }

        $product = Product::query()->where('tenant_id', $tenantId)->find($productId);

        $customer = $this->selectedCustomerId
            ? Party::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('type', ['customer', 'supplier', 'both'])
                ->find($this->selectedCustomerId)
            : null;

        $history = [];

        if ($customer) {
            $items = OrderItem::query()
                ->where('tenant_id', $tenantId)
                ->where('product_id', $productId)
                ->whereHas('order', function ($query) use ($customer) {
                    $query->where('tenant_id', $this->tenantId())->where('customer_id', $customer->id)->where('type', 'wholesale')->where('status', 'completed');
                })
                ->latest('created_at')
                ->take(10)
                ->get();

            foreach ($items as $item) {
                $history[] = [
                    'price' => (float) $item->unit_price,
                    'quantity' => (float) $item->quantity,
                    'date' => $item->created_at?->format('Y-m-d h:i A') ?? '-',
                ];
            }
        }

        $this->selectedHistoryItem = [
            'product_name' => $product?->name ?? 'منتج غير موجود',
            'customer_name' => $customer?->name ?? 'لم يتم اختيار زبون',
            'history' => $history,
            'has_history' => !empty($history),
        ];

        $this->showPriceHistoryModal = true;
    }

    public function closePriceHistoryModal(): void
    {
        $this->showPriceHistoryModal = false;

        $this->selectedHistoryItem = null;
    }

    /*
    |--------------------------------------------------------------------------
    | Customer Balance
    |--------------------------------------------------------------------------
    */

    private function customerBalance(?Party $customer): float
    {
        if (!$customer) {
            return 0.0;
        }

        /*
        |--------------------------------------------------------------------------
        | current_balance is the authoritative operational balance.
        |
        | opening_balance is historical/fixed and must not be recalculated
        | from invoices and payments here.
        |--------------------------------------------------------------------------
        */

        return round((float) $customer->current_balance, 2);
    }

    /*
    |--------------------------------------------------------------------------
    | Complete Sale
    |--------------------------------------------------------------------------
    */

    public function completeSale(bool $shouldPrint = false): void
    {
        $this->authorize('wholesale_sales.create');
        if ($this->editingInvoiceId) {
            $this->updateOldInvoice($shouldPrint);
            return;
        }

        if ($this->isSaving) {
            return;
        }

        if (empty($this->cart)) {
            session()->flash('error', 'أضف صنفاً واحداً على الأقل إلى الفاتورة.');

            return;
        }

        $tenantId = $this->tenantId();

        $branchId = $this->branchId();

        $user = $this->currentUser();

        if (!$tenantId || !$branchId || !$user) {
            session()->flash('error', 'لا يمكن إصدار الفاتورة: بيانات المستخدم أو الفرع غير مكتملة.');

            return;
        }

        /*
        |--------------------------------------------------------------------------
        | Validate customer
        |--------------------------------------------------------------------------
        */

        $customer = null;

        if ($this->selectedCustomerId) {
            $customer = Party::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('type', ['customer', 'supplier', 'both'])
                ->where('is_active', true)
                ->find($this->selectedCustomerId);

            if (!$customer) {
                session()->flash('error', 'الزبون المحدد غير صالح.');

                return;
            }
        }

        $this->isSaving = true;

        $subtotal = 0.0;

        $totalCost = 0.0;

        $items = [];

        $previousBalance = 0.0;

        $currentBalance = 0.0;

        $order = null;

        $payment = null;

        try {
            DB::transaction(function () use ($tenantId, $branchId, $user, $customer, &$subtotal, &$totalCost, &$items, &$order, &$payment, &$previousBalance, &$currentBalance) {
                /*
                |--------------------------------------------------------------------------
                | Re-check every item inside transaction
                |--------------------------------------------------------------------------
                */

                foreach ($this->cart as $rawItem) {
                    $productId = (int) ($rawItem['id'] ?? 0);

                    $quantity = (float) ($rawItem['quantity'] ?? 0);

                    $price = max(0, (float) ($rawItem['price'] ?? 0));

                    if ($productId <= 0 || $quantity <= 0) {
                        throw new \RuntimeException('يوجد صنف أو كمية غير صالحة في الفاتورة.');
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Product
                    |--------------------------------------------------------------------------
                    */

                    $product = Product::query()->where('tenant_id', $tenantId)->whereKey($productId)->first();

                    if (!$product) {
                        throw new \RuntimeException('أحد المنتجات لم يعد متاحاً في المتجر.');
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Branch Product + lock
                    |--------------------------------------------------------------------------
                    */

                    $branchProducts = BranchProduct::query()
                        ->where('tenant_id', $tenantId)
                        ->where('product_id', $productId)
                        ->when(!$this->unifiedStock(), fn($query) => $query->where('branch_id', $branchId))
                        ->lockForUpdate()
                        ->get();

                    if ($branchProducts->isEmpty()) {
                        throw new \RuntimeException("المنتج {$product->name} غير مرتبط بأي فرع في المتجر.");
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Stock
                    |--------------------------------------------------------------------------
                    | Normal mode: current branch only.
                    | Unified mode: total stock from all branches.
                    | Negative stock setting: allows the sale to exceed that total.
                    */

                    $available = (float) $branchProducts->sum(fn($row) => (float) $row->stock_quantity);

                    if (!$this->allowNegativeStock() && $available < $quantity) {
                        throw new \RuntimeException("الكمية المتوفرة من المنتج {$product->name} غير كافية. المتوفر: {$available}.");
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Minimum wholesale quantity
                    |--------------------------------------------------------------------------
                    */

                    $minimumWholesaleQuantity = (float) ($branchProduct->min_wholesale_quantity ?? 1);

                    if ($quantity < $minimumWholesaleQuantity) {
                        throw new \RuntimeException("الحد الأدنى للبيع بالجملة من المنتج {$product->name} هو {$minimumWholesaleQuantity}.");
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Cost
                    |--------------------------------------------------------------------------
                    */

                    $cost = round((float) $product->cost_price, 2);

                    /*
                    |--------------------------------------------------------------------------
                    | Below cost security check
                    |--------------------------------------------------------------------------
                    */

                    if ($price < $cost && $cost > 0 && !$this->canSellBelowCost()) {
                        throw new \RuntimeException("سعر المنتج {$product->name} أقل من التكلفة، ولا تملك صلاحية البيع بأقل من التكلفة.");
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Totals
                    |--------------------------------------------------------------------------
                    */

                    $lineTotal = round($price * $quantity, 2);

                    $lineCost = round($cost * $quantity, 2);

                    $subtotal += $lineTotal;

                    $totalCost += $lineCost;

                    $items[] = [
                        'product_id' => $productId,
                        'name' => $product->name,
                        'quantity' => $quantity,
                        'unit_price' => $price,
                        'cost_price' => $cost,
                        'total_price' => $lineTotal,
                        'total_cost' => $lineCost,
                    ];
                }

                /*
                |--------------------------------------------------------------------------
                | Discount validation
                |--------------------------------------------------------------------------
                */

                if (!in_array($this->discountType, ['fixed', 'percentage'], true)) {
                    throw new \RuntimeException('نوع الخصم غير صالح.');
                }

                /*
                |--------------------------------------------------------------------------
                | Payment validation
                |--------------------------------------------------------------------------
                */

                if (!in_array($this->paymentMethod, ['cash', 'card', 'bank_transfer', 'cheque'], true)) {
                    throw new \RuntimeException('طريقة الدفع غير صالحة.');
                }

                /*
                |--------------------------------------------------------------------------
                | Discount
                |--------------------------------------------------------------------------
                */

                $discount = $this->discountType === 'percentage' ? round(($subtotal * min(100, max(0, $this->discountRate))) / 100, 2) : min($subtotal, max(0, $this->discountAmount));

                /*
                |--------------------------------------------------------------------------
                | Total
                |--------------------------------------------------------------------------
                */

                $total = max(0, round($subtotal - $discount, 2));

                /*
                |--------------------------------------------------------------------------
                | Paid
                |--------------------------------------------------------------------------
                */

                $paid = round(max(0, (float) $this->paidAmount), 2);

                /*
                |--------------------------------------------------------------------------
                | Payment Status
                |--------------------------------------------------------------------------
                */

                $paymentStatus = $paid >= $total ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid');

                /*
                |--------------------------------------------------------------------------
                | Invoice Number
                |--------------------------------------------------------------------------
                */

                $invoiceNumber = \App\Services\SalesInvoiceNumber::next((int) $tenantId, (int) $branchId);

                /*
                |--------------------------------------------------------------------------
                | Lock customer
                |--------------------------------------------------------------------------
                */

                if ($customer) {
                    $customer = Party::query()
                        ->whereKey($customer->id)
                        ->where('tenant_id', $tenantId)
                        ->whereIn('type', ['customer', 'supplier', 'both'])
                        ->where('is_active', true)
                        ->lockForUpdate()
                        ->first();

                    if (!$customer) {
                        throw new \RuntimeException('تعذر قفل سجل الزبون أثناء حفظ الفاتورة.');
                    }

                    $previousBalance = $this->customerBalance($customer);
                }

                /*
                |--------------------------------------------------------------------------
                | Create Order
                |--------------------------------------------------------------------------
                */

                $order = Order::create([
                    'tenant_id' => $tenantId,

                    'branch_id' => $branchId,

                    /*
                    |--------------------------------------------------------------------------
                    | Wholesale is independent from Shift
                    |--------------------------------------------------------------------------
                    */

                    'shift_id' => null,

                    'created_by' => $user->id,

                    'customer_id' => $customer?->id,

                    'customer_name' => $customer?->name ?? 'زبون نقدي',

                    'customer_phone' => $customer?->phone,

                    'invoice_number' => $invoiceNumber,

                    'type' => 'wholesale',

                    'status' => 'completed',

                    'subtotal' => $subtotal,

                    'discount_type' => $this->discountType,

                    'discount_rate' => $this->discountType === 'percentage' ? $this->discountRate : 0,

                    'discount' => $discount,

                    'total' => $total,

                    'total_cost' => $totalCost,

                    'total_profit' => round($total - $totalCost, 2),

                    'paid_amount' => $paid,

                    'payment_status' => $paymentStatus,

                    'notes' => trim($this->notes) ?: null,
                ]);

                /*
                |--------------------------------------------------------------------------
                | Create Items + decrease stock
                |--------------------------------------------------------------------------
                */

                foreach ($items as $item) {
                    OrderItem::create([
                        'tenant_id' => $tenantId,

                        'order_id' => $order->id,

                        'product_id' => $item['product_id'],

                        'quantity' => $item['quantity'],

                        'unit_price' => $item['unit_price'],

                        'total_price' => $item['total_price'],

                        'cost_price' => $item['cost_price'],

                        'total_cost' => $item['total_cost'],

                        'discount' => 0,
                    ]);

                    /*
                    |--------------------------------------------------------------------------
                    | Decrease stock
                    |--------------------------------------------------------------------------
                    | Current branch is consumed first. If unified stock is enabled,
                    | the remaining quantity is taken from other branches.
                    | If negative stock is allowed and all branches are exhausted,
                    | the remaining amount is applied to the current branch when
                    | available, otherwise to the first branch record.
                    */

                    $remainingQuantity = (float) $item['quantity'];

                    $stockRows = BranchProduct::query()
                        ->where('tenant_id', $tenantId)
                        ->where('product_id', $item['product_id'])
                        ->when(!$this->unifiedStock(), fn($query) => $query->where('branch_id', $branchId))
                        ->lockForUpdate()
                        ->get();

                    if ($this->unifiedStock()) {
                        $stockRows = $stockRows->sortByDesc(fn($row) => (int) $row->branch_id === (int) $branchId)->values();
                    }

                    foreach ($stockRows as $stockRow) {
                        if ($remainingQuantity <= 0) {
                            break;
                        }

                        $rowStock = (float) $stockRow->stock_quantity;

                        if ($rowStock <= 0) {
                            continue;
                        }

                        $take = min($rowStock, $remainingQuantity);

                        \App\Services\StockMovementContext::forDocument($order, fn () => $stockRow->decrement('stock_quantity', $take));

                        $remainingQuantity -= $take;
                    }

                    if ($remainingQuantity > 0) {
                        if (!$this->allowNegativeStock()) {
                            throw new \RuntimeException("تعذر تحديث مخزون المنتج {$item['name']}.");
                        }

                        $negativeTarget = $stockRows->firstWhere('branch_id', $branchId) ?: $stockRows->first();

                        if (!$negativeTarget) {
                            throw new \RuntimeException("تعذر تحديد فرع لتسجيل المخزون السالب للمنتج {$item['name']}.");
                        }

                        \App\Services\StockMovementContext::forDocument($order, fn () => $negativeTarget->decrement('stock_quantity', $remainingQuantity));
                    }
                }

                /*
                |--------------------------------------------------------------------------
                | Payment
                |--------------------------------------------------------------------------
                */

                if ($paid > 0) {
                    $payment = Payment::create([
                        'tenant_id' => $tenantId,

                        'branch_id' => $branchId,

                        /*
                        |--------------------------------------------------------------------------
                        | Wholesale is independent from Shift
                        |--------------------------------------------------------------------------
                        */

                        'shift_id' => null,

                        'created_by' => $user->id,

                        'type' => 'receipt',

                        'voucher_number' => \App\Services\DocumentNumber::voucher((int) $tenantId, 'receipt'),

                        'party_id' => $customer?->id,

                        'amount' => $paid,

                        'payment_method' => $this->paymentMethod,

                        'order_id' => $order->id,

                        'notes' => 'دفعة على الفاتورة رقم: ' . $order->invoice_number,

                        'payment_date' => now(),
                    ]);
                }

                /*
                |--------------------------------------------------------------------------
                | Customer balance
                |--------------------------------------------------------------------------
                */

                if ($customer) {
                    /*
                    |--------------------------------------------------------------------------
                    | Customer sale increases receivable.
                    | Receipt decreases receivable.
                    |--------------------------------------------------------------------------
                    */

                    $currentBalance = round($previousBalance + $customer->saleBalanceDirection() * ($total - $paid), 2);

                    $customer->update([
                        'current_balance' => $currentBalance,
                    ]);
                }
            });
        } catch (\Throwable $e) {
            report($e);

            session()->flash('error', $e instanceof \RuntimeException ? $e->getMessage() : 'تعذر حفظ الفاتورة، لم يتم إجراء أي تغيير.');

            $this->isSaving = false;

            return;
        }

        /*
        |--------------------------------------------------------------------------
        | Print
        |--------------------------------------------------------------------------
        */

        if ($shouldPrint && $order) {
            $this->dispatch(
                'do-kiosk-print',
                data: [
                    'store_name' => $order->branch?->name ?: Tenant::query()->whereKey($order->tenant_id)->value('name') ?: 'المتجر',
                    'header_title' => str_contains((string) request()->userAgent(), 'Android') ? 'فاتورة مبيعات' : 'فاتورة مبيعات جملة',

                    'invoice_no' => $order->invoice_number,

                    'customer_name' => $order->customer_name,

                    'customer_phone' => $order->customer_phone,

                    'date' => $order->created_at->format('Y-m-d h:i A'),

                    'items' => $items,

                    'subtotal' => (float) $order->subtotal,

                    'discount' => (float) $order->discount,

                    'total' => (float) $order->total,

                    'paid_amount' => (float) $order->paid_amount,

                    'remaining_amount' => max(0, (float) $order->total - (float) $order->paid_amount),

                    'previous_balance' => $this->showsCustomerBalance($order) ? $previousBalance : null,

                    // الرصيد النهائي للزبون بعد تسجيل الدفعة.
                    'current_balance' => $this->showsCustomerBalance($order) ? $currentBalance : null,

                    'has_customer' => (bool) $customer,

                    'payment_method' => $this->paymentMethodLabel(),

                    'notes' => $order->notes,
                ],
            );
        }

        /*
        |--------------------------------------------------------------------------
        | WhatsApp
        |--------------------------------------------------------------------------
        */

        if ($this->sendWhatsapp && $order) {
            $this->dispatch('open-whatsapp-url', url: $this->whatsappUrl($order, $items, $previousBalance, $currentBalance));
        }

        $invoiceNumber = $order?->invoice_number;

        $this->clearCart();

        $this->isSaving = false;

        $invoiceLabel = str_contains((string) request()->userAgent(), 'Android') ? 'فاتورة المبيعات' : 'فاتورة الجملة';
        session()->flash('message', "تم حفظ {$invoiceLabel} رقم {$invoiceNumber} بنجاح.");
    }

    /*
    |--------------------------------------------------------------------------
    | Invoice Number
    |--------------------------------------------------------------------------
    */


    /*
    |--------------------------------------------------------------------------
    | Payment Label
    |--------------------------------------------------------------------------
    */

    private function paymentMethodLabel(): string
    {
        return match ($this->paymentMethod) {
            'card' => 'بطاقة',

            'bank_transfer' => 'تحويل بنكي',

            'cheque' => 'شيك',

            default => 'نقداً',
        };
    }

    /*
    |--------------------------------------------------------------------------
    | WhatsApp
    |--------------------------------------------------------------------------
    */

    private function normalizePhone(?string $phone): string
    {
        $phone = preg_replace('/\D+/', '', (string) $phone);

        if ($phone === '') {
            return '';
        }

        /*
        |--------------------------------------------------------------------------
        | Palestine local number
        |--------------------------------------------------------------------------
        */

        if (str_starts_with($phone, '0')) {
            return '970' . substr($phone, 1);
        }

        if (str_starts_with($phone, '972')) {
            return '970' . substr($phone, 3);
        }

        return $phone;
    }

    /** Whether the order's customer may see the account balance on the invoice and its WhatsApp message. */
    private function showsCustomerBalance(Order $order): bool
    {
        return Party::query()->where('tenant_id', $order->tenant_id)->whereKey($order->customer_id)->first()?->showsBalanceOnInvoices() ?? true;
    }

    private function whatsappUrl(Order $order, array $items, float $previousBalance = 0.0, float $currentBalance = 0.0): string
    {
        $phone = $this->normalizePhone($order->customer_phone);

        $text = "مرحباً {$order->customer_name}،\n";

        $invoiceLabel = str_contains((string) request()->userAgent(), 'Android') ? 'فاتورة مبيعات' : 'فاتورة مبيعات جملة';
        $text .= "تم إصدار {$invoiceLabel} رقم {$order->invoice_number}.\n\n";

        foreach ($items as $index => $item) {
            $number = $index + 1;
            $formatAmount = static function ($value): string {
                return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
            };
            $unitPrice = $formatAmount($item['unit_price']);
            $quantity = $formatAmount($item['quantity']);
            $lineTotal = $formatAmount($item['total_price']);

            // عرض أول 3 كلمات فقط من اسم الصنف في رسالة واتساب.
            $nameWords = preg_split('/\s+/u', trim((string) $item['name']), -1, PREG_SPLIT_NO_EMPTY);
            $shortName = implode(' ', array_slice($nameWords, 0, 3));

            // الترتيب المطلوب: العدد ثم السعر ثم الإجمالي.
            $text .= "{$number}. {$shortName} {$quantity}×{$unitPrice}={$lineTotal}\n";
        }

        $formatAmount = static function ($value): string {
            return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
        };

        $text .= "\nالإجمالي: " . $formatAmount($order->total) . " ₪\n";

        // الزبون النقدي لا نعرض له بيانات الرصيد.
        $isWalkInCustomer = in_array(trim((string) $order->customer_name), ['زبون نقدي', 'زبون عابر'], true) || !$order->customer_id;

        if (!$isWalkInCustomer) {
            $showBalance = $this->showsCustomerBalance($order);
            $text .= $showBalance ? 'الرصيد السابق: ' . $formatAmount($previousBalance) . " ₪\n" : '';
            $text .= 'دفعة: ' . $formatAmount($order->paid_amount) . " ₪\n";
            $text .= $showBalance ? 'رصيد جديد: ' . $formatAmount($currentBalance) . " ₪\n" : '';
        }

        if ($order->notes) {
            $text .= "ملاحظات: {$order->notes}\n";
        }

        /*
        |--------------------------------------------------------------------------
        | With a phone number: open the customer's WhatsApp directly.
        | Without a phone number: open WhatsApp's contact/share screen
        | with the invoice message ready, so the user can choose a friend.
        |--------------------------------------------------------------------------
        */

        if ($phone !== '') {
            return 'https://wa.me/' . $phone . '?text=' . urlencode($text);
        }

        return 'whatsapp://send?text=' . urlencode($text);
    }

    /*
    |--------------------------------------------------------------------------
    | Computed Totals
    |--------------------------------------------------------------------------
    */

    public function getSubtotalProperty(): float
    {
        return round(array_reduce($this->cart, fn($sum, $item) => $sum + (float) $item['price'] * (float) $item['quantity'], 0), 2);
    }

    public function getDiscountProperty(): float
    {
        $subtotal = $this->subtotal;

        return $this->discountType === 'percentage' ? round(($subtotal * min(100, max(0, $this->discountRate))) / 100, 2) : min($subtotal, max(0, $this->discountAmount));
    }

    public function getTotalProperty(): float
    {
        return max(0, round($this->subtotal - $this->discount, 2));
    }

    public function getRemainingProperty(): float
    {
        return max(0, round($this->total - max(0, (float) $this->paidAmount), 2));
    }

    public function getSelectedCustomerBalanceProperty(): float
    {
        if (!$this->selectedCustomerId) {
            return 0;
        }

        $customer = Party::query()
            ->where('tenant_id', $this->tenantId())
            ->whereIn('type', ['customer', 'supplier', 'both'])
            ->find($this->selectedCustomerId);

        return $this->customerBalance($customer);
    }

    /*
    |--------------------------------------------------------------------------
    | Receipt Voucher
    |--------------------------------------------------------------------------
    */

    public function openPreviousReceipt(): void
    {
        $receipt = Payment::query()
            ->where("tenant_id", $this->tenantId())
            ->where("type", "receipt")
            ->whereNull("order_id")
            ->latest("id")
            ->first();

        if (!$receipt) {
            session()->flash("error", "لا توجد سندات قبض سابقة.");
            return;
        }

        $this->loadOldReceipt($receipt);
    }

    public function openReceiptOptions(): void
    {
        $this->showReceiptOptions = true;
    }

    public function closeReceiptOptions(): void
    {
        $this->showReceiptOptions = false;
    }

    public function openReceiptForm(): void
    {
        $this->showReceiptOptions = false;
        $this->editingReceiptId = null;
        $this->receiptEditMode = false;
        $this->editingReceiptId = null;
        $this->receiptEditMode = false;
        $this->previousReceiptId = null;
        $this->nextReceiptId = null;
        $this->showReceiptForm = true;
        $this->receiptPaymentDate = now()->format('Y-m-d');
        $this->receiptPaymentMethod = 'cash';
        $this->receiptAmount = '';
        $this->receiptNotes = '';
        $this->receiptVoucherNumber = $this->generateReceiptVoucherNumber();

        // إذا كان هناك زبون محدد في الفاتورة، نختاره تلقائياً في سند القبض.
        $this->receiptPartyId = $this->selectedCustomerId;

        $this->receiptPartySearch = '';
        $this->receiptPartyDropdownOpen = false;

        if ($this->receiptPartyId) {
            $customer = Party::query()
                ->where('tenant_id', $this->tenantId())
                ->where('is_active', true)
                ->whereIn('type', ['customer', 'supplier', 'both'])
                ->find($this->receiptPartyId);

            $this->receiptPartySearch = $customer?->name ?? '';
        }
    }

    public function closeReceiptForm(): void
    {
        $this->showReceiptForm = false;
    }

    public function clearReceiptParty(): void
    {
        $this->receiptPartyId = null;
        $this->receiptPartySearch = '';
        $this->receiptPartyDropdownOpen = false;
    }

    public function selectReceiptParty(int $partyId): void
    {
        $tenantId = $this->tenantId();

        $party = Party::query()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->whereIn('type', ['customer', 'supplier', 'both'])
            ->find($partyId);

        if (!$party) {
            session()->flash('error', 'الزبون المحدد غير صالح.');
            return;
        }

        $this->receiptPartyId = $party->id;
        $this->receiptPartySearch = $party->name;
        $this->receiptPartyDropdownOpen = false;
    }

    public function getReceiptPartyResultsProperty()
    {
        $tenantId = $this->tenantId();

        if (!$tenantId) {
            return collect();
        }

        $search = trim($this->receiptPartySearch);

        // عند فتح القائمة بدون كتابة، اعرض أول الزباين مباشرة.
        return Party::query()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->whereIn('type', ['customer', 'supplier', 'both'])
            ->when($search !== '', function ($query) use ($search) {
                $like = "%{$search}%";

                // بحث غير حساس لحالة الأحرف (A = a) ويعمل مع PostgreSQL.
                $query->where(function ($q) use ($like) {
                    $q->whereRaw('LOWER(name) LIKE LOWER(?)', [$like])
                        ->orWhereRaw('LOWER(phone) LIKE LOWER(?)', [$like])
                        ->orWhereRaw('LOWER(tax_number) LIKE LOWER(?)', [$like]);
                });
            })
            ->orderBy('name')
            ->limit(30)
            ->get();
    }

    public function updatedReceiptPartySearch(): void
    {
        // لا نفتح القائمة بسبب الكتابة وحدها؛ فتحها يتم عند التركيز/الضغط على الحقل.
        // وإذا تغيّر النص بعد اختيار زبون نلغي الاختيار.

        if ($this->receiptPartyId) {
            $selected = Party::query()->where('tenant_id', $this->tenantId())->find($this->receiptPartyId);

            if (!$selected || $this->receiptPartySearch !== $selected->name) {
                $this->receiptPartyId = null;
            }
        }
    }

    public function openReceiptPartyDropdown(): void
    {
        $this->receiptPartyDropdownOpen = true;
    }

    public function closeReceiptPartyDropdown(): void
    {
        $this->receiptPartyDropdownOpen = false;
    }

    private function generateReceiptVoucherNumber(): string
    {
        $tenantId = $this->tenantId();

        return \App\Services\DocumentNumber::voucher((int) $tenantId, 'receipt');
    }

    public function openOldReceiptSearch(): void
    {
        $this->showReceiptOptions = false;
        $this->receiptSearch = '';
        $this->showReceiptSearch = true;
    }

    public function closeOldReceiptSearch(): void
    {
        $this->showReceiptSearch = false;
        $this->receiptSearch = '';
    }

    public function searchOldReceipt(): void
    {
        $tenantId = $this->tenantId();
        $query = trim($this->receiptSearch);
        if (!$tenantId || $query === '') { session()->flash('error', 'اكتب رقم السند أولاً.'); return; }

        $receipt = Payment::query()->where('tenant_id', $tenantId)->where('type', 'receipt')->whereNull('order_id')
            ->where(function ($q) use ($query) { $q->where('voucher_number', $query)->orWhereLike('voucher_number', "%{$query}%"); })
            ->orderByRaw('CASE WHEN LOWER(voucher_number) = LOWER(?) THEN 0 ELSE 1 END', [$query])
            ->latest('id')->first();

        // The number of a deleted receipt is reported, not answered with another receipt that contains it.
        $deleted = strcasecmp((string) $receipt?->voucher_number, $query) === 0 ? null
            : Payment::onlyTrashed()->where('tenant_id', $tenantId)->where('type', 'receipt')->whereNull('order_id')
                ->whereRaw('LOWER(voucher_number) = LOWER(?)', [$query])->value('voucher_number');

        if (!$receipt || $deleted !== null) {
            session()->flash('error', $deleted !== null ? "السند {$deleted} محذوف." : "لم يتم العثور على السند: {$query}");
            return;
        }
        $this->loadOldReceipt($receipt);
        $this->showReceiptSearch = false;
    }

    private function loadOldReceipt(Payment $receipt): void
    {
        $this->editingReceiptId = $receipt->id;
        $this->receiptEditMode = true;
        $this->showReceiptSearch = false;
        $this->showReceiptForm = true;
        $this->receiptVoucherNumber = $receipt->voucher_number;
        $this->receiptPartyId = $receipt->party_id ? (int) $receipt->party_id : null;
        $this->receiptPaymentDate = $receipt->payment_date ? \Carbon\Carbon::parse($receipt->payment_date)->format('Y-m-d') : now()->format('Y-m-d');
        $this->receiptPaymentMethod = $receipt->payment_method ?: 'cash';
        $this->receiptAmount = (string) $receipt->amount;
        $this->receiptNotes = $receipt->notes ?? '';
        $this->receiptPartySearch = $receipt->party_id ? (Party::query()->where('tenant_id', $this->tenantId())->whereKey($receipt->party_id)->value('name') ?? '') : '';
        $this->refreshReceiptNavigation($receipt->id);
    }

    private function refreshReceiptNavigation(int $receiptId): void
    {
        $base = Payment::query()->where('tenant_id', $this->tenantId())->where('type', 'receipt')->whereNull('order_id');
        $this->previousReceiptId = (clone $base)->where('id', '<', $receiptId)->max('id');
        $this->nextReceiptId = (clone $base)->where('id', '>', $receiptId)->min('id');
    }

    public function previousReceipt(): void
    {
        // عند إنشاء سند جديد، «السابق» يفتح آخر سند قبض محفوظ مباشرة.
        if (!$this->editingReceiptId) {
            $this->openPreviousReceipt();
            return;
        }

        $this->refreshReceiptNavigation($this->editingReceiptId);
        if (!$this->previousReceiptId) {
            session()->flash('error', 'لا يوجد سند سابق.');
            return;
        }

        $receipt = Payment::query()
            ->where('tenant_id', $this->tenantId())
            ->where('type', 'receipt')
            ->whereNull('order_id')
            ->find($this->previousReceiptId);

        if ($receipt) {
            $this->loadOldReceipt($receipt);
        }
    }

    public function nextReceipt(): void
    {
        if (!$this->editingReceiptId) return;
        $this->refreshReceiptNavigation($this->editingReceiptId);
        if (!$this->nextReceiptId) { session()->flash('error', 'لا يوجد سند لاحق.'); return; }
        $receipt = Payment::query()->where('tenant_id', $this->tenantId())->where('type', 'receipt')->whereNull('order_id')->find($this->nextReceiptId);
        if ($receipt) $this->loadOldReceipt($receipt);
    }

    public function saveReceipt(bool $printAfterSave = false, bool $sendWhatsappAfterSave = false): void
    {
        $this->authorize('accounting.receipt.create');
        $tenantId = $this->tenantId();
        $user = $this->currentUser();

        if (!$tenantId || !$user) {
            session()->flash('error', 'لا يوجد متجر أو مستخدم حالي.');
            return;
        }

        $validated = $this->validate([
            'receiptPartyId' => ['required', 'integer'],
            'receiptVoucherNumber' => ['required', 'string', 'max:50'],
            'receiptPaymentDate' => ['required', 'date'],
            'receiptPaymentMethod' => ['required', 'in:cash,card,bank_transfer,cheque'],
            'receiptAmount' => ['required', 'numeric', 'gt:0'],
            'receiptNotes' => ['nullable', 'string', 'max:5000'],
        ]);

        $createdReceipt = null;
        $remainingBalance = null;

        try {
            DB::transaction(function () use ($tenantId, $user, $validated, &$createdReceipt, &$remainingBalance) {
                $party = Party::query()
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true)
                    ->whereIn('type', ['customer', 'supplier', 'both'])
                    ->lockForUpdate()
                    ->find($validated['receiptPartyId']);

                if (!$party) {
                    throw new \RuntimeException('الزبون المحدد غير صالح.');
                }

                $amount = round((float) $validated['receiptAmount'], 2);

                if ($this->editingReceiptId) {
                    $createdReceipt = Payment::query()
                        ->where('tenant_id', $tenantId)
                        ->where('type', 'receipt')
                        ->whereNull('order_id')
                        ->lockForUpdate()
                        ->find($this->editingReceiptId);

                    if (!$createdReceipt) {
                        throw new \RuntimeException('سند القبض القديم غير موجود.');
                    }

                    $oldPartyId = $createdReceipt->party_id ? (int) $createdReceipt->party_id : null;
                    $oldAmount = round((float) $createdReceipt->amount, 2);

                    if ($oldPartyId && $oldPartyId !== (int) $party->id) {
                        $oldParty = Party::query()->where('tenant_id', $tenantId)->lockForUpdate()->find($oldPartyId);
                        if ($oldParty) {
                            app(\App\Services\PartyBalance::class)->applySale($oldParty, $oldAmount);
                        }
                    }

                    $createdReceipt->update([
                        'branch_id' => $this->branchId(),
                        'party_id' => $party->id,
                        'voucher_number' => $validated['receiptVoucherNumber'],
                        'amount' => $amount,
                        'payment_method' => $validated['receiptPaymentMethod'],
                        'notes' => $validated['receiptNotes'] ?? null,
                        'payment_date' => $validated['receiptPaymentDate'],
                    ]);

                    if ($oldPartyId === (int) $party->id) {
                        // نعيد الأثر القديم ثم نطبق الأثر الجديد.
                        app(\App\Services\PartyBalance::class)->applySale($party, ($oldAmount - $amount));
                    } else {
                        app(\App\Services\PartyBalance::class)->applySale($party, -($amount));
                    }
                    $party->save();
                    $remainingBalance = round((float) $party->current_balance, 2);
                } else {
                    $createdReceipt = Payment::create([
                        'tenant_id' => $tenantId,
                        'branch_id' => $this->branchId(),
                        'shift_id' => null,
                        'created_by' => $user->id,
                        'party_id' => $party->id,
                        'type' => 'receipt',
                        'voucher_number' => $validated['receiptVoucherNumber'],
                        'amount' => $amount,
                        'payment_method' => $validated['receiptPaymentMethod'],
                        'order_id' => null,
                        'notes' => $validated['receiptNotes'] ?? null,
                        'payment_date' => $validated['receiptPaymentDate'],
                    ]);

                    app(\App\Services\PartyBalance::class)->applySale($party, -($amount));
                    $remainingBalance = round((float) $party->current_balance, 2);
                }
            });
        } catch (\Throwable $e) {
            report($e);

            session()->flash('error', $e instanceof \RuntimeException ? $e->getMessage() : 'تعذر حفظ سند القبض.');

            return;
        }

        if ($printAfterSave && $createdReceipt) {
            $this->dispatch(
                'print-receipt-voucher',
                data: [
                    'voucher_number' => $createdReceipt->voucher_number,
                    'party_name' => $this->receiptPartySearch,
                    'amount' => (float) $createdReceipt->amount,
                    'remaining_balance' => (float) ($remainingBalance ?? 0),
                    'payment_method' => $createdReceipt->payment_method,
                    'payment_date' => $createdReceipt->payment_date ? \Carbon\Carbon::parse($createdReceipt->payment_date)->format('Y-m-d') : null,
                    'notes' => $createdReceipt->notes,
                ],
            );
        }

        if ($sendWhatsappAfterSave && $createdReceipt) {
            $party = Party::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($createdReceipt->party_id)
                ->first();

            $this->dispatch(
                'open-whatsapp-url',
                url: $this->receiptWhatsappUrl($createdReceipt, $party, (float) ($remainingBalance ?? 0)),
            );
        }

        $wasEditingReceipt = (bool) $this->editingReceiptId;
        $this->showReceiptForm = false;
        $this->receiptPartyDropdownOpen = false;
        $this->receiptPartySearch = '';
        $this->receiptPartyId = null;
        $this->receiptAmount = '';
        $this->receiptNotes = '';
        $this->receiptVoucherNumber = '';
        $this->receiptPaymentMethod = 'cash';
        $this->receiptPaymentDate = now()->format('Y-m-d');
        $this->editingReceiptId = null;
        $this->receiptEditMode = false;

        session()->flash('message', $wasEditingReceipt ? 'تم تعديل سند القبض بنجاح.' : 'تم إنشاء سند القبض بنجاح.');
    }

    private function receiptWhatsappUrl(Payment $receipt, ?Party $party, float $remainingBalance): string
    {
        $formatAmount = static function ($value): string {
            return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
        };

        $partyName = $party?->name ?: $this->receiptPartySearch ?: 'الزبون';
        $phone = $this->normalizePhone($party?->phone);
        $paymentDate = $receipt->payment_date
            ? \Carbon\Carbon::parse($receipt->payment_date)->format('Y-m-d')
            : now()->format('Y-m-d');

        $paymentMethod = match ($receipt->payment_method) {
            'cash' => 'نقداً',
            'card' => 'بطاقة',
            'bank_transfer' => 'تحويل بنكي',
            'cheque' => 'شيك',
            default => (string) $receipt->payment_method,
        };

        $text = "مرحباً {$partyName}،\n";
        $text .= "تم استلام دفعة منكم بموجب سند قبض.\n\n";
        $text .= "رقم السند: {$receipt->voucher_number}\n";
        $text .= "التاريخ: {$paymentDate}\n";
        $text .= "المبلغ: {$formatAmount($receipt->amount)} ₪\n";
        $text .= "طريقة الدفع: {$paymentMethod}\n";
        $text .= "الرصيد المتبقي: {$formatAmount($remainingBalance)} ₪\n";

        if ($receipt->notes) {
            $text .= "ملاحظات: {$receipt->notes}\n";
        }

        $text .= "\nشكراً لتعاملكم معنا.";

        if ($phone !== '') {
            return 'https://wa.me/' . $phone . '?text=' . urlencode($text);
        }

        return 'whatsapp://send?text=' . urlencode($text);
    }

    /*
    |--------------------------------------------------------------------------
    | Render
    |--------------------------------------------------------------------------
    */

    public function render()
    {
        $tenantId = $this->tenantId();

        $branchId = $this->branchId();

        $term = trim($this->search);

        /*
        |--------------------------------------------------------------------------
        | Products
        |--------------------------------------------------------------------------
        */

        $unifiedStock = $this->unifiedStock();
        $allowNegativeStock = $this->allowNegativeStock();

        $products = Product::query()
            ->where('products.tenant_id', $tenantId ?: 0)

            ->when($branchId, function ($query) use ($branchId, $unifiedStock) {
                $query->whereHas('branchProducts', function ($branchProduct) use ($branchId, $unifiedStock) {
                    if (!$unifiedStock) {
                        $branchProduct->where('branch_id', $branchId);
                    }
                });
            })

            ->when(
                $term !== '',
                function ($query) use ($term) {
                    $like = "%{$term}%";

                    $query->where(function ($sub) use ($like) {
                        $sub->whereLike('name', $like)
                            ->orWhereLike('product_number', $like)
                            ->orWhereHas('barcodes', fn($barcode) => $barcode->whereLike('barcode', $like));
                    });
                },
                fn($query) => $query->whereRaw('1 = 0'),
            )

            ->with([
                'branchProducts' => function ($query) use ($branchId, $unifiedStock) {
                    if (!$unifiedStock) {
                        $query->where('branch_id', $branchId);
                    }
                },
            ])

            ->orderBy('name')

            ->paginate(16);

        /*
        |--------------------------------------------------------------------------
        | Customers
        |--------------------------------------------------------------------------
        */

        $customerTerm = trim($this->customerSearch);

        $customers = Party::query()
            ->where('tenant_id', $tenantId ?: 0)
            ->whereIn('type', ['customer', 'supplier', 'both'])
            ->where('is_active', true)

            ->when($customerTerm !== '', function ($query) use ($customerTerm) {
                $like = "%{$customerTerm}%";

                $query->where(function ($sub) use ($like) {
                    $sub->whereLike('name', $like)->orWhereLike('phone', $like);
                });
            })

            ->orderBy('name')

            ->limit(30)

            ->get();

        return $this->view([
            'products' => $products,

            'customers' => $customers,

            'branchId' => $branchId,

            'unifiedStock' => $unifiedStock,

            'allowNegativeStock' => $allowNegativeStock,
        ])->layout('layouts::tenant');
    }
};
?>

<flux:main class="bg-wp-bg p-2 sm:p-4" dir="rtl">
    <div class="min-h-[calc(100vh-5rem)]">
        <div class="mx-auto max-w-[1600px] space-y-3">

            {{-- ========================================================= --}}
            {{-- Flash Messages --}}
            {{-- ========================================================= --}}

            @if (session()->has('error'))
                <div
                    class="rounded-lg border border-(--ui-danger)/30 bg-(--ui-danger-soft) px-4 py-3 text-sm text-(--ui-danger-text)">
                    {{ session('error') }}
                </div>
            @endif

            @if (session()->has('message'))
                <div
                    class="rounded-lg border border-(--ui-success)/30 bg-(--ui-success-soft) px-4 py-3 text-sm text-(--ui-success-text)">
                    {{ session('message') }}
                </div>
            @endif


            {{-- ========================================================= --}}
            {{-- Branch Warning --}}
            {{-- ========================================================= --}}

            @if (!$this->branchId())
                <div
                    class="rounded-lg border border-(--ui-warning)/30 bg-(--ui-warning-soft) px-4 py-3 text-sm text-(--ui-warning-text)">
                    هذا المستخدم غير مرتبط بفرع.
                    اربطه بفرع أولاً حتى يتم تسجيل المخزون والفاتورة في الفرع الصحيح.
                </div>
            @endif


            {{-- ========================================================= --}}
            {{-- Main POS Grid --}}
            {{-- ========================================================= --}}

            <div class="grid grid-cols-1 gap-3 xl:grid-cols-12">

                {{-- ===================================================== --}}
                {{-- Products --}}
                {{-- ===================================================== --}}

                {{-- A saved invoice opens read-only: products and invoice fields stay disabled until «تعديل». --}}
                <fieldset data-invoice-lock @disabled($editingInvoiceId && ! $invoiceEditMode) class="contents">
                <section data-search-nav class="flex min-h-0 flex-col gap-3 xl:col-span-7">

                    {{-- Search --}}
                    <div
                        class="rounded-lg border border-(--ui-border) bg-(--ui-surface) p-3 shadow-sm">
                        <div class="flex flex-col gap-2 sm:flex-row">

                            <div class="flex-1">
                                <flux:input id="wholesale-product-search" wire:model.live.debounce.320ms="search"
                                    wire:keydown.enter="searchBarcode" icon="magnifying-glass"
                                    placeholder="ابحث باسم الصنف أو امسح الباركود ثم Enter..." autofocus />
                            </div>

                            <div
                                class="flex items-center gap-2 rounded-lg bg-(--ui-surface-sunken) px-3 py-2 text-xs text-(--ui-text-secondary)">
                                <flux:icon name="building-storefront" class="size-4" />

                                <span>
                                    {{ auth()->user()?->branch?->name ?? 'غير محدد' }}
                                </span>
                            </div>

                        </div>
                    </div>


                    {{-- Products --}}
                    <div
                        class="rounded-lg border border-(--ui-border) bg-(--ui-surface) p-3 shadow-sm">

                        <div class="mb-3 flex items-center justify-between">
                            <div>
                                <h2 class="font-bold text-(--ui-text)">
                                    أصناف الجملة
                                </h2>

                                <p class="text-xs text-(--ui-text-muted)">
                                    اختر الصنف لإضافته إلى الفاتورة.
                                    {{ $unifiedStock ? 'المخزون محسوب من جميع الفروع.' : 'الكمية محدودة بمخزون الفرع.' }}
                                </p>
                            </div>

                            @if ($search !== '')
                                <flux:button size="sm" variant="subtle" wire:click="$set('search', '')">
                                    مسح البحث
                                </flux:button>
                            @endif
                        </div>


                        <div class="grid grid-cols-2 gap-2.5 md:grid-cols-3 lg:grid-cols-4">

                            @forelse ($products as $product)
                                @php
                                    $bp =
                                        $product->branchProducts->firstWhere('branch_id', $branchId) ??
                                        ($unifiedStock ? $product->branchProducts->first() : null);

                                    $price =
                                        (float) ($bp?->wholesale_price > 0
                                            ? $bp->wholesale_price
                                            : $bp?->retail_price ?? 0);

                                    $stock = $unifiedStock
                                        ? (float) $product->branchProducts->sum('stock_quantity')
                                        : (float) ($bp?->stock_quantity ?? 0);
                                @endphp

                                <button type="button" data-search-option wire:click="addToCart({{ $product->id }})"
                                    @disabled(!$bp || (!$allowNegativeStock && $stock <= 0))
                                    class="group rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) p-3 text-right transition hover:border-(--ui-primary) hover:bg-(--ui-surface) hover:shadow-none disabled:cursor-not-allowed disabled:opacity-50">

                                    <div
                                        class="mb-2 line-clamp-2 min-h-10 text-sm font-semibold text-(--ui-text)">
                                        {{ $product->name }}
                                    </div>

                                    <div
                                        class="flex items-end justify-between gap-2 border-t border-(--ui-border) pt-2">

                                        <div>
                                            <div class="text-[10px] text-(--ui-text-muted)">
                                                سعر الجملة
                                            </div>

                                            <div class="font-mono font-bold text-(--ui-primary-text)">
                                                {{ number_format($price, 2) }}
                                            </div>
                                        </div>

                                        <div class="text-left">
                                            <div class="text-[10px] text-(--ui-text-muted)">
                                                المخزون
                                            </div>

                                            <div
                                                class="font-mono text-xs font-semibold {{ $stock <= 0 ? 'text-(--ui-danger-text)' : 'text-(--ui-success-text)' }}">
                                                {{ rtrim(rtrim(number_format($stock, 2), '0'), '.') }}
                                            </div>
                                        </div>

                                    </div>

                                </button>

                            @empty

                                <div
                                    class="col-span-full rounded-lg border border-dashed border-(--ui-border-strong) py-12 text-center text-sm text-(--ui-text-muted)">
                                    {{ $search !== '' ? 'لا توجد أصناف مطابقة للبحث.' : 'ابدأ بالبحث عن صنف أو امسح الباركود.' }}
                                </div>
                            @endforelse

                        </div>


                        @if ($products->hasPages())
                            <div class="mt-3">
                                {{ $products->links() }}
                            </div>
                        @endif

                    </div>

                </section>
                </fieldset>


                {{-- ===================================================== --}}
                {{-- Invoice --}}
                {{-- ===================================================== --}}

                <aside class="xl:col-span-5">
                    <div
                        class="sticky top-3 overflow-hidden rounded-lg border border-(--ui-border) bg-(--ui-surface) shadow-sm">

                        {{-- Header --}}
                        <div class="border-b border-(--ui-border) px-4 py-3">

                            <div class="flex items-center justify-between gap-3">

                                <div>
                                    <div class="text-lg font-bold text-(--ui-text)">
                                        @if (str_contains((string) request()->userAgent(), 'Android'))
                                            فاتورة مبيعات
                                        @else
                                            فاتورة مبيعات جملة
                                        @endif
                                    </div>

                                    <div class="text-xs text-(--ui-text-muted)">
                                        مستقلة عن الشيفتات
                                    </div>
                                </div>

                                <div class="flex items-center gap-2">
                                    <flux:button size="sm" variant="subtle" wire:click="openReceiptForm"
                                        :disabled="$isSaving">
                                        سند قبض
                                    </flux:button>

                                    <flux:button size="sm" variant="subtle" wire:click="openPreviousInvoice"
                                        :disabled="$isSaving">
                                        فاتورة سابقة
                                    </flux:button>

                                    <flux:button size="sm" variant="subtle" wire:click="requestNewInvoice"
                                        :disabled="$isSaving">
                                        فاتورة جديدة
                                    </flux:button>
                                </div>

                            </div>

                        </div>

                        @if ($editingInvoiceId)
                            <div class="border-b border-(--ui-border) px-4 py-2">
                                <div class="flex items-center justify-between gap-2 rounded-lg bg-(--ui-surface-alt) px-3 py-2 text-xs">
                                    <span class="font-bold">فاتورة سابقة</span>
                                    <div class="flex flex-wrap items-center gap-1">
                                        <flux:button size="sm" variant="subtle" wire:click="previousInvoice">السابق</flux:button>
                                        <flux:button size="sm" variant="subtle" wire:click="nextInvoice" :disabled="!$currentInvoiceId || !$nextInvoiceId">التالي</flux:button>
                                        <flux:button size="sm" variant="subtle" wire:click="openInvoiceSearch">بحث</flux:button>
                                        @if (!$invoiceEditMode)
                                            <flux:button size="sm" wire:click="editOldInvoice">تعديل</flux:button>
                                        @else
                                            <span class="font-bold text-(--ui-warning-text)">وضع التعديل</span>
                                            <flux:button size="sm" variant="subtle" wire:click="cancelOldInvoiceEdit">إلغاء</flux:button>
                                        @endif
                                    </div>
                                </div>
                            </div>
                        @endif

                        <div class="space-y-3 p-4">
                        <fieldset data-invoice-lock @disabled($editingInvoiceId && ! $invoiceEditMode) class="contents">

                            {{-- ================================================= --}}
                            {{-- Customer --}}
                            {{-- ================================================= --}}

                            <div data-search-nav class="relative" x-data="{ open: @entangle('showCustomerDropdown') }">

                                <div class="mb-1 flex items-center justify-between">
                                    <label class="text-xs font-medium text-(--ui-text-secondary)">
                                        الزبون
                                    </label>

                                    @if ($selectedCustomerId)
                                        <button type="button" wire:click="clearCustomer"
                                            class="text-xs text-(--ui-danger-text) hover:underline">
                                            إزالة
                                        </button>
                                    @endif
                                </div>


                                <div class="relative">

                                    <input type="text" wire:model.live.debounce.300ms="customerSearch"
                                        wire:focus="openCustomerDropdown"
                                        placeholder="ابحث عن الزبون بالاسم أو الهاتف..."
                                        class="w-full rounded-lg border border-(--ui-border-strong) bg-(--ui-surface) px-3 py-2.5 text-sm text-(--ui-text) outline-none transition focus:border-(--ui-primary) focus:ring-2 focus:ring-(--ui-primary)/20" />

                                    @if ($selectedCustomerId)
                                        <div
                                            class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-(--ui-success-text)">
                                            ✓
                                        </div>
                                    @endif

                                </div>


                                @if ($showCustomerDropdown)

                                    <div
                                        class="absolute inset-x-0 top-full z-40 mt-1 max-h-64 overflow-y-auto rounded-lg border border-(--ui-border) bg-(--ui-surface) shadow-xl">

                                        @if ($customerSearch === '')
                                            <button type="button" data-search-option wire:click="clearCustomer"
                                                class="flex w-full items-center justify-between border-b border-(--ui-border) px-3 py-3 text-right text-sm hover:bg-(--ui-surface-alt)">
                                                <span>
                                                    زبون نقدي
                                                </span>

                                                <span class="text-xs text-(--ui-text-muted)">
                                                    بدون حساب
                                                </span>
                                            </button>
                                        @endif


                                        @forelse ($customers as $customer)
                                            <button type="button" data-search-option wire:click="selectCustomer({{ $customer->id }})"
                                                class="flex w-full items-center justify-between border-b border-(--ui-border) px-3 py-3 text-right transition hover:bg-(--ui-primary-soft)">

                                                <div>
                                                    <div class="text-sm font-semibold text-(--ui-text)">
                                                        {{ $customer->name }}
                                                    </div>

                                                    @if ($customer->phone)
                                                        <div class="mt-0.5 text-xs text-(--ui-text-muted)">
                                                            {{ $customer->phone }}
                                                        </div>
                                                    @endif
                                                </div>

                                                <div
                                                    class="font-mono text-xs font-bold {{ $customer->current_balance > 0 ? 'text-(--ui-danger-text)' : 'text-(--ui-success-text)' }}">
                                                    {{ number_format($customer->current_balance, 2) }}
                                                </div>

                                            </button>

                                        @empty

                                            <div class="px-4 py-8 text-center text-sm text-(--ui-text-muted)">
                                                لا يوجد زباين مطابقون.
                                            </div>
                                        @endforelse

                                    </div>

                                @endif


                                @if ($selectedCustomerId)
                                    <div
                                        class="mt-2 flex items-center justify-between rounded-lg bg-(--ui-surface-alt) px-3 py-2 text-xs">
                                        <span class="text-(--ui-text-muted)">
                                            الرصيد السابق
                                        </span>

                                        <span
                                            class="font-mono font-bold {{ $this->selectedCustomerBalance > 0 ? 'text-(--ui-danger-text)' : 'text-(--ui-success-text)' }}">
                                            {{ number_format($this->selectedCustomerBalance, 2) }}
                                            ₪
                                        </span>
                                    </div>
                                @endif

                            </div>


                            {{-- ================================================= --}}
                            {{-- Cart --}}
                            {{-- ================================================= --}}

                            <div id="wholesale-cart"
                                class="max-h-[38vh] overflow-y-auto rounded-lg border border-(--ui-border)">

                                @forelse ($cart as $id => $item)
                                    <div wire:key="wholesale-cart-{{ $id }}"
                                        class="border-b border-(--ui-border) p-3 last:border-0">

                                        <div class="flex items-start justify-between gap-2">

                                            <div class="min-w-0 flex-1">

                                                <div class="flex items-center gap-1">

                                                    <div
                                                        class="truncate text-sm font-semibold text-(--ui-text)">
                                                        {{ $item['name'] }}
                                                    </div>

                                                    <button type="button"
                                                        wire:click="showLastPrice({{ $id }})"
                                                        title="سجل أسعار هذا الزبون"
                                                        class="rounded-md p-1 text-(--ui-primary-text) transition hover:bg-(--ui-primary-soft) hover:text-(--ui-primary-text)">
                                                        <flux:icon name="clock" class="size-3.5" />
                                                    </button>

                                                </div>


                                                {{-- Price --}}
                                                <div class="mt-2 flex items-center gap-2">
                                                    <label class="text-[11px] text-(--ui-text-muted)">
                                                        السعر
                                                    </label>

                                                    <input type="number" min="0" step="0.01"
                                                        value="{{ $item['price'] }}"
                                                        wire:change="updatePrice({{ $id }}, $event.target.value)"
                                                        class="w-24 rounded-lg border border-(--ui-border-strong) bg-(--ui-surface-alt) px-2 py-1.5 text-xs font-mono" />

                                                    @if (($item['price'] ?? 0) < ($item['cost'] ?? 0))
                                                        <span
                                                            class="rounded-md bg-(--ui-danger-soft) px-1.5 py-1 text-[10px] font-bold text-(--ui-danger-text)">
                                                            أقل من التكلفة
                                                        </span>
                                                    @endif

                                                </div>

                                            </div>


                                            {{-- Remove --}}
                                            <button type="button" wire:click="removeFromCart({{ $id }})"
                                                class="rounded-lg p-1.5 text-(--ui-text-muted) transition hover:bg-(--ui-danger-soft) hover:text-(--ui-danger-text)">
                                                <flux:icon name="trash" class="size-4" />
                                            </button>

                                        </div>


                                        {{-- Quantity --}}
                                        <div class="mt-2 flex items-center justify-between">

                                            <div
                                                class="flex items-center gap-1 rounded-lg bg-(--ui-surface-sunken) p-1">

                                                <button type="button"
                                                    wire:click="updateQuantity({{ $id }}, {{ $item['quantity'] - 1 }})"
                                                    class="size-8 rounded-md text-base font-bold transition hover:bg-(--ui-surface)">
                                                    −
                                                </button>

                                                <span class="min-w-10 text-center text-sm font-bold font-mono">
                                                    {{ rtrim(rtrim(number_format($item['quantity'], 2), '0'), '.') }}
                                                </span>

                                                <button type="button"
                                                    wire:click="updateQuantity({{ $id }}, {{ $item['quantity'] + 1 }})"
                                                    class="size-8 rounded-md text-base font-bold transition hover:bg-(--ui-surface)">
                                                    +
                                                </button>

                                            </div>


                                            <div class="text-left">

                                                <div class="text-[10px] text-(--ui-text-muted)">
                                                    {{ number_format($item['price'], 2) }}
                                                    ×
                                                    {{ $item['quantity'] }}
                                                </div>

                                                <div class="font-mono font-bold text-(--ui-text)">
                                                    {{ number_format($item['price'] * $item['quantity'], 2) }}
                                                </div>

                                            </div>

                                        </div>

                                    </div>

                                @empty

                                    <div class="py-12 text-center text-sm text-(--ui-text-muted)">
                                        لم تتم إضافة أي أصناف.
                                    </div>
                                @endforelse

                            </div>


                            {{-- ================================================= --}}
                            {{-- Discount + Payment --}}
                            {{-- ================================================= --}}

                            <div class="grid grid-cols-2 gap-2">

                                <div>
                                    <label class="mb-1 block text-xs text-(--ui-text-muted)">
                                        الخصم
                                    </label>

                                    <div class="flex gap-1">

                                        <input type="number" min="0" step="0.01"
                                            wire:model.live.debounce.250ms="{{ $discountType === 'percentage' ? 'discountRate' : 'discountAmount' }}"
                                            class="w-full rounded-lg border border-(--ui-border-strong) bg-(--ui-surface) px-3 py-2 text-sm font-mono" />

                                        <select wire:model.live="discountType"
                                            class="w-20 rounded-lg border border-(--ui-border-strong) bg-(--ui-surface) px-2 text-sm">
                                            <option value="fixed">
                                                ₪
                                            </option>

                                            <option value="percentage">
                                                %
                                            </option>
                                        </select>

                                    </div>
                                </div>


                                <div>
                                    <label class="mb-1 block text-xs text-(--ui-text-muted)">
                                        طريقة الدفع
                                    </label>

                                    <select wire:model.live="paymentMethod"
                                        class="w-full rounded-lg border border-(--ui-border-strong) bg-(--ui-surface) px-3 py-2 text-sm">
                                        <option value="cash">
                                            نقداً
                                        </option>

                                        <option value="card">
                                            بطاقة
                                        </option>

                                        <option value="bank_transfer">
                                            تحويل بنكي
                                        </option>

                                        <option value="cheque">
                                            شيك
                                        </option>
                                    </select>
                                </div>

                            </div>


                            {{-- ================================================= --}}
                            {{-- Totals --}}
                            {{-- ================================================= --}}

                            <div class="rounded-lg bg-(--ui-surface-alt) p-3">

                                <div class="flex justify-between text-sm">
                                    <span class="text-(--ui-text-muted)">
                                        الإجمالي قبل الخصم
                                    </span>

                                    <span class="font-mono">
                                        {{ number_format($this->subtotal, 2) }}
                                    </span>
                                </div>

                                <div class="mt-1 flex justify-between text-sm">
                                    <span class="text-(--ui-text-muted)">
                                        الخصم
                                    </span>

                                    <span class="font-mono text-(--ui-danger-text)">
                                        -
                                        {{ number_format($this->discount, 2) }}
                                    </span>
                                </div>

                                <div
                                    class="mt-2 flex justify-between border-t border-(--ui-border) pt-2 text-lg font-black">
                                    <span>
                                        الصافي
                                    </span>

                                    <span class="font-mono text-(--ui-primary-text)">
                                        {{ number_format($this->total, 2) }}
                                        ₪
                                    </span>
                                </div>

                            </div>


                            {{-- ================================================= --}}
                            {{-- Payment --}}
                            {{-- ================================================= --}}

                            <div>

                                <div class="mb-1 flex items-center justify-between">
                                    <label class="text-xs font-medium text-(--ui-text-secondary)">
                                        المبلغ المدفوع
                                    </label>

                                    <button type="button" wire:click="setFullPayment"
                                        class="text-xs font-semibold text-(--ui-primary-text) hover:underline">
                                        دفع كامل
                                    </button>
                                </div>


                                <input type="number" min="0" step="0.01" inputmode="decimal"
                                    wire:model.blur="paidAmount"
                                    class="w-full rounded-lg border border-(--ui-border-strong) bg-(--ui-surface) px-3 py-2.5 text-lg font-bold font-mono" />


                                {{-- Quick Payment --}}
                                <div class="mt-2 grid grid-cols-4 gap-1.5">

                                    <button type="button" wire:click="setPaymentAmount(50)"
                                        class="rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) py-2 text-xs font-bold hover:bg-(--ui-surface)">
                                        50
                                    </button>

                                    <button type="button" wire:click="setPaymentAmount(100)"
                                        class="rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) py-2 text-xs font-bold hover:bg-(--ui-surface)">
                                        100
                                    </button>

                                    <button type="button" wire:click="setPaymentAmount(200)"
                                        class="rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) py-2 text-xs font-bold hover:bg-(--ui-surface)">
                                        200
                                    </button>

                                    <button type="button" wire:click="setFullPayment"
                                        class="rounded-lg border border-(--ui-primary)/30 bg-(--ui-primary-soft) py-2 text-xs font-bold text-(--ui-primary-text) hover:bg-(--ui-primary-soft)">
                                        كامل
                                    </button>

                                </div>


                                <div class="mt-1 flex justify-between text-xs">

                                    <span class="text-(--ui-text-muted)">
                                        المتبقي على الحساب
                                    </span>

                                    <span
                                        class="font-mono font-bold {{ $this->remaining > 0 ? 'text-(--ui-danger-text)' : 'text-(--ui-success-text)' }}">
                                        {{ number_format($this->remaining, 2) }}
                                        ₪
                                    </span>

                                </div>

                            </div>


                            {{-- ================================================= --}}
                            {{-- Notes --}}
                            {{-- ================================================= --}}

                            <textarea wire:model.live.debounce.500ms="notes" rows="2" placeholder="ملاحظات الفاتورة..."
                                class="w-full rounded-lg border border-(--ui-border-strong) bg-(--ui-surface) px-3 py-2 text-sm"></textarea>


                            {{-- ================================================= --}}
                            {{-- WhatsApp --}}
                            {{-- ================================================= --}}

                            <label
                                class="flex cursor-pointer items-center gap-2 text-xs text-(--ui-text-secondary)">

                                <input type="checkbox" wire:model.live="sendWhatsapp"
                                    class="rounded border-(--ui-border-strong) text-(--ui-primary-text)" />

                                فتح واتساب للزبون بعد الحفظ إذا كان لديه رقم

                            </label>


                            {{-- ================================================= --}}
                            {{-- Buttons --}}
                            {{-- ================================================= --}}

                            <div class="grid grid-cols-2 gap-2 pt-1">

                                <flux:button variant="filled" class="w-full" wire:click="completeSale(false)"
                                    wire:loading.attr="disabled" wire:target="completeSale"
                                    :disabled="empty($cart) || !$this->branchId()">
                                    <span wire:loading.remove wire:target="completeSale">
                                        حفظ الفاتورة
                                    </span>

                                    <span wire:loading wire:target="completeSale">
                                        جارٍ الحفظ...
                                    </span>
                                </flux:button>


                                <flux:button variant="primary" icon="printer" class="w-full"
                                    wire:click="completeSale(true)" wire:loading.attr="disabled"
                                    wire:target="completeSale" :disabled="empty($cart) || !$this->branchId()">
                                    <span wire:loading.remove wire:target="completeSale">
                                        حفظ وطباعة
                                    </span>

                                    <span wire:loading wire:target="completeSale">
                                        جارٍ الحفظ...
                                    </span>
                                </flux:button>

                            </div>

                        </fieldset>
                        </div>

                    </div>
                </aside>

            </div>
        </div>
    </div>


    {{-- ================================================================ --}}
    {{-- Old Invoice Search --}}
    {{-- ================================================================ --}}
    @if ($showInvoiceSearch)
        <div class="app-modal-overlay fixed inset-0 z-[130] flex items-center justify-center bg-(--ui-overlay) p-4" dir="rtl">
            <div class="w-full max-w-md rounded-lg border border-(--ui-border) bg-(--ui-surface) p-5 shadow-2xl">
                <div class="mb-4 flex items-center justify-between">
                    <div class="text-lg font-black">تعديل فاتورة قديمة</div>
                    <button type="button" wire:click="closeInvoiceSearch" class="rounded-lg p-2 text-(--ui-text-muted) hover:bg-(--ui-surface-sunken)">✕</button>
                </div>
                <input type="text" wire:model.live="invoiceSearch" wire:keydown.enter="searchOldInvoice" autofocus
                    placeholder="رقم الفاتورة مثل W-000001"
                    class="w-full rounded-lg border border-(--ui-border-strong) bg-(--ui-surface) px-3 py-2.5 text-sm font-mono" />
                <div class="mt-4 grid grid-cols-2 gap-2">
                    <flux:button variant="subtle" wire:click="closeInvoiceSearch">إلغاء</flux:button>
                    <flux:button wire:click="searchOldInvoice">بحث</flux:button>
                </div>
            </div>
        </div>
    @endif

    {{-- ================================================================ --}}
    {{-- Receipt Options: New / Old --}}
    {{-- ================================================================ --}}
    @if ($showReceiptOptions)
        <div class="app-modal-overlay fixed inset-0 z-[130] flex items-center justify-center bg-(--ui-overlay) p-4" dir="rtl">
            <div class="w-full max-w-md rounded-lg border border-(--ui-border) bg-(--ui-surface) p-5 shadow-2xl">
                <div class="mb-4 flex items-center justify-between">
                    <div class="text-lg font-black">سند قبض</div>
                    <button type="button" wire:click="closeReceiptOptions" class="rounded-lg p-2 text-(--ui-text-muted) hover:bg-(--ui-surface-sunken)">✕</button>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <flux:button wire:click="openReceiptForm">
                        إنشاء سند جديد
                    </flux:button>

                    <flux:button variant="subtle" wire:click="openOldReceiptSearch">
                        تعديل سند قديم
                    </flux:button>
                </div>
            </div>
        </div>
    @endif

    {{-- ================================================================ --}}
    {{-- Old Receipt Search --}}
    {{-- ================================================================ --}}
    @if ($showReceiptSearch)
        <div class="app-modal-overlay fixed inset-0 z-[130] flex items-center justify-center bg-(--ui-overlay) p-4" dir="rtl">
            <div class="w-full max-w-md rounded-lg border border-(--ui-border) bg-(--ui-surface) p-5 shadow-2xl">
                <div class="mb-4 flex items-center justify-between">
                    <div class="text-lg font-black">تعديل سند قبض قديم</div>
                    <button type="button" wire:click="closeOldReceiptSearch" class="rounded-lg p-2 text-(--ui-text-muted) hover:bg-(--ui-surface-sunken)">✕</button>
                </div>
                <input type="text" wire:model.live="receiptSearch" wire:keydown.enter="searchOldReceipt" autofocus
                    placeholder="رقم السند مثل REC-000001"
                    class="w-full rounded-lg border border-(--ui-border-strong) bg-(--ui-surface) px-3 py-2.5 text-sm font-mono" />
                <div class="mt-4 grid grid-cols-2 gap-2">
                    <flux:button variant="subtle" wire:click="closeOldReceiptSearch">إلغاء</flux:button>
                    <flux:button wire:click="searchOldReceipt">بحث</flux:button>
                </div>
            </div>
        </div>
    @endif

    {{-- ================================================================ --}}
    {{-- New Invoice Confirmation --}}
    {{-- ================================================================ --}}

    @include('pages.tenant.accounting.partials.receipt-customer-modal')
    @if ($showNewInvoiceConfirm)
        <div class="app-modal-overlay fixed inset-0 z-50 flex items-center justify-center bg-(--ui-overlay) p-4"
            dir="rtl">

            <div
                class="w-full max-w-md rounded-lg border border-(--ui-border) bg-(--ui-surface) p-5 shadow-2xl">

                <div class="mb-4 text-lg font-bold">
                    بدء فاتورة جديدة؟
                </div>

                <p class="text-sm leading-6 text-(--ui-text-muted)">
                    توجد أصناف وبيانات في الفاتورة الحالية.
                    بدء فاتورة جديدة سيؤدي إلى مسح البيانات الحالية.
                </p>

                <div class="mt-5 grid grid-cols-2 gap-2">

                    <flux:button variant="subtle" wire:click="cancelNewInvoice">
                        إلغاء
                    </flux:button>

                    <flux:button variant="danger" wire:click="confirmNewInvoice">
                        نعم، ابدأ
                    </flux:button>

                </div>

            </div>

        </div>
    @endif


    {{-- ================================================================ --}}
    {{-- Below Cost Confirmation --}}
    {{-- ================================================================ --}}

    @if ($showBelowCostConfirm)
        <div class="app-modal-overlay fixed inset-0 z-50 flex items-center justify-center bg-(--ui-overlay) p-4"
            dir="rtl">

            <div
                class="w-full max-w-md rounded-lg border border-(--ui-border) bg-(--ui-surface) p-5 shadow-2xl">

                <div class="mb-2 text-lg font-bold text-(--ui-warning-text)">
                    تنبيه: البيع بأقل من التكلفة
                </div>

                <p class="text-sm leading-6 text-(--ui-text-muted)">
                    السعر الذي أدخلته أقل من تكلفة المنتج.
                    لا يمكن اعتماد هذا السعر إلا إذا كانت لديك الصلاحية المناسبة.
                </p>

                <div class="mt-4 rounded-lg bg-(--ui-warning-soft) p-3 text-sm">
                    السعر:
                    <strong>
                        {{ number_format($pendingBelowCostPrice, 2) }}
                        ₪
                    </strong>
                </div>

                <div class="mt-5 grid grid-cols-2 gap-2">

                    <flux:button variant="subtle" wire:click="cancelBelowCostPrice">
                        إلغاء
                    </flux:button>

                    <flux:button variant="danger" wire:click="confirmBelowCostPrice">
                        اعتماد السعر
                    </flux:button>

                </div>

            </div>

        </div>
    @endif


    {{-- ================================================================ --}}
    {{-- Price History --}}
    {{-- ================================================================ --}}

    @if ($showPriceHistoryModal)

        <div class="app-modal-overlay fixed inset-0 z-50 flex items-center justify-center bg-(--ui-overlay) p-4"
            dir="rtl">

            <div
                class="w-full max-w-lg rounded-lg border border-(--ui-border) bg-(--ui-surface) shadow-2xl">

                <div class="flex items-center justify-between border-b border-(--ui-border) px-5 py-4">

                    <div>

                        <div class="font-bold">
                            سجل أسعار البيع
                        </div>

                        <div class="text-xs text-(--ui-text-muted)">
                            {{ $selectedHistoryItem['product_name'] ?? '-' }}
                            —
                            {{ $selectedHistoryItem['customer_name'] ?? '-' }}
                        </div>

                    </div>

                    <button type="button" wire:click="closePriceHistoryModal"
                        class="rounded-lg p-2 text-(--ui-text-muted) hover:bg-(--ui-surface-sunken) hover:text-(--ui-text-secondary)">
                        ✕
                    </button>

                </div>


                <div class="p-5">

                    @if ($selectedHistoryItem['has_history'] ?? false)

                        <div class="overflow-hidden rounded-lg border border-(--ui-border)">

                            <div class="app-table-scroll" role="region" aria-label="جدول البيانات — اسحب لعرض بقية الأعمدة" tabindex="0">

                            <table class="w-full text-right text-sm">

                                <thead data-wp-table-head class="bg-wp-navy text-xs font-bold text-white">

                                    <tr>
                                        <th class="px-3 py-2">
                                            السعر
                                        </th>

                                        <th class="px-3 py-2">
                                            الكمية
                                        </th>

                                        <th class="px-3 py-2">
                                            التاريخ
                                        </th>
                                    </tr>

                                </thead>

                                <tbody class="divide-y divide-(--ui-border)">

                                    @foreach ($selectedHistoryItem['history'] as $row)
                                        <tr>

                                            <td class="px-3 py-2 font-mono font-bold text-(--ui-success-text)">
                                                {{ number_format($row['price'], 2) }}
                                            </td>

                                            <td class="px-3 py-2 font-mono">
                                                {{ rtrim(rtrim(number_format($row['quantity'], 2), '0'), '.') }}
                                            </td>

                                            <td class="px-3 py-2 text-xs text-(--ui-text-muted)">
                                                {{ $row['date'] }}
                                            </td>

                                        </tr>
                                    @endforeach

                                </tbody>

                            </table>
                            </div>

                        </div>
                    @else
                        <div class="rounded-lg bg-(--ui-surface-alt) py-10 text-center text-sm text-(--ui-text-muted)">
                            @if (!$selectedCustomerId)
                                اختر الزبون أولاً لعرض أسعار البيع السابقة.
                            @else
                                لا يوجد بيع سابق لهذا الصنف مع هذا الزبون.
                            @endif
                        </div>

                    @endif

                </div>

            </div>

        </div>

    @endif

    {{-- =========================================================
         سند قبض
         نفس فكرة نموذج سندات القبض الموجود في المحاسبة،
         ولكن داخل صفحة بيع الجملة مباشرة.
    ========================================================== --}}
    @if ($showReceiptForm)
        <div class="app-modal-overlay fixed inset-0 z-[120] flex items-start justify-center overflow-y-auto overscroll-contain bg-(--ui-overlay) p-4 sm:items-center"
            wire:key="wholesale-receipt-form">
            <div class="my-auto flex w-full max-w-lg max-h-[calc(100dvh-2rem)] flex-col overflow-y-auto overscroll-contain rounded-lg border border-(--ui-border) bg-(--ui-surface) shadow-2xl touch-pan-y"
                dir="rtl" @click.stop>
                <div class="border-b border-(--ui-border) px-4 py-3">
                    <div class="flex items-center justify-between gap-3">
                        <div>
                            <div class="text-lg font-black text-(--ui-text)">
                                سند قبض
                            </div>
                            <div class="mt-0.5 text-xs text-(--ui-text-muted)">
                                تسجيل مبلغ مقبوض من الزبون وتخفيض رصيده.
                            </div>
                        </div>

                        <button type="button" wire:click="closeReceiptForm"
                            class="rounded-lg px-2 py-1 text-xl font-black text-(--ui-text-muted) hover:bg-(--ui-surface-sunken)">
                            ×
                        </button>
                    </div>
                </div>

                {{-- أزرار التنقل والبحث فوق حقول السند مباشرة --}}
                <div class="flex items-center justify-center gap-2 border-b border-(--ui-border) bg-(--ui-surface-alt) px-4 py-2.5">
                    <flux:button size="sm" variant="subtle" wire:click="previousReceipt">السابق</flux:button>
                    <flux:button size="sm" variant="subtle" wire:click="nextReceipt" :disabled="!$editingReceiptId || !$nextReceiptId">التالي</flux:button>
                    <flux:button size="sm" variant="subtle" wire:click="openOldReceiptSearch">بحث</flux:button>
                </div>

                <div class="space-y-4 p-4">
                    <div data-search-nav class="relative" x-data="{ receiptPartyOpen: false }"
                        x-on:click.outside="receiptPartyOpen = false; $wire.closeReceiptPartyDropdown()">
                        <label class="mb-1 block text-xs font-bold text-(--ui-text-secondary)">
                            الزبون
                        </label>

                        <input type="text" wire:model.live.debounce.250ms="receiptPartySearch"
                            wire:focus="openReceiptPartyDropdown" x-on:focus="receiptPartyOpen = true"
                            x-on:click="receiptPartyOpen = true" placeholder="ابحث عن الزبون بالاسم أو الهاتف..."
                            class="w-full rounded-lg border border-(--ui-border-strong) bg-(--ui-surface) px-3 py-2.5 text-sm outline-none focus:border-(--ui-primary) focus:ring-2 focus:ring-(--ui-primary)/20">

                        @if ($receiptPartyId)
                            <button type="button" wire:click="clearReceiptParty"
                                class="absolute left-3 top-8 text-xs font-bold text-(--ui-danger-text) hover:underline">
                                إزالة
                            </button>
                        @endif

                        @if (!$receiptPartyId)
                            <div x-show="receiptPartyOpen" x-cloak
                                class="absolute inset-x-0 top-full z-50 mt-1 max-h-56 overflow-y-auto rounded-lg border border-(--ui-border) bg-(--ui-surface) shadow-xl">
                                @forelse ($this->receiptPartyResults as $party)
                                    <button type="button" data-search-option wire:click="selectReceiptParty({{ $party->id }})"
                                        class="flex w-full items-center justify-between border-b border-(--ui-border) px-3 py-3 text-right hover:bg-(--ui-primary-soft)">
                                        <div>
                                            <div class="text-sm font-bold text-(--ui-text)">
                                                {{ $party->name }}
                                            </div>

                                            @if ($party->phone)
                                                <div class="mt-0.5 text-xs text-(--ui-text-muted)">
                                                    {{ $party->phone }}
                                                </div>
                                            @endif
                                        </div>

                                        <div
                                            class="font-mono text-xs font-bold {{ (float) $party->current_balance > 0 ? 'text-(--ui-danger-text)' : 'text-(--ui-success-text)' }}">
                                            {{ number_format((float) $party->current_balance, 2) }}
                                        </div>
                                    </button>
                                @empty
                                    <div class="px-4 py-6 text-center text-sm text-(--ui-text-muted)">
                                        لا يوجد زباين مطابقون.
                                    </div>
                                @endforelse
                            </div>
                        @endif
                    </div>

                    @if ($receiptPartyId)
                        @php
                            $receiptParty = Party::query()
                                ->where('tenant_id', $this->tenantId())
                                ->find($receiptPartyId);
                        @endphp

                        @if ($receiptParty)
                            <div
                                class="rounded-lg border border-(--ui-primary)/30 bg-(--ui-primary-soft) px-3 py-2">
                                <div class="flex items-center justify-between gap-3">
                                    <span class="text-xs font-bold text-(--ui-text-secondary)">
                                        الزبون المحدد
                                    </span>
                                    <span class="text-sm font-black text-(--ui-primary-text)">
                                        {{ $receiptParty->name }}
                                    </span>
                                </div>

                                <div class="mt-1 flex items-center justify-between gap-3 text-xs">
                                    <span class="text-(--ui-text-muted)">الرصيد الحالي</span>
                                    <span
                                        class="font-mono font-black {{ (float) $receiptParty->current_balance > 0 ? 'text-(--ui-danger-text)' : 'text-(--ui-success-text)' }}">
                                        {{ number_format((float) $receiptParty->current_balance, 2) }} ₪
                                    </span>
                                </div>
                            </div>
                        @endif
                    @endif

                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-xs font-bold text-(--ui-text-secondary)">
                                رقم السند
                            </label>
                            <input type="text" wire:model="receiptVoucherNumber" readonly
                                class="w-full rounded-lg border border-(--ui-border) bg-(--ui-surface-sunken) px-3 py-2.5 text-sm font-mono">
                        </div>

                        <div>
                            <label class="mb-1 block text-xs font-bold text-(--ui-text-secondary)">
                                التاريخ
                            </label>
                            <input type="date" wire:model="receiptPaymentDate"
                                class="w-full rounded-lg border border-(--ui-border-strong) bg-(--ui-surface) px-3 py-2.5 text-sm outline-none focus:border-(--ui-primary)">
                        </div>
                    </div>

                    <div>
                        <label class="mb-1 block text-xs font-bold text-(--ui-text-secondary)">
                            المبلغ
                        </label>
                        <input type="number" min="0.01" step="0.01" inputmode="decimal"
                            wire:model="receiptAmount" autofocus
                            class="w-full rounded-lg border-2 border-(--ui-primary)/30 bg-(--ui-surface) px-3 py-3 text-center font-mono text-2xl font-black text-(--ui-primary-text) outline-none focus:border-(--ui-primary)"
                            placeholder="0.00">
                    </div>

                    <div>
                        <label class="mb-1 block text-xs font-bold text-(--ui-text-secondary)">
                            طريقة الدفع
                        </label>

                        <select wire:model="receiptPaymentMethod"
                            class="w-full rounded-lg border border-(--ui-border-strong) bg-(--ui-surface) px-3 py-2.5 text-sm outline-none focus:border-(--ui-primary)">
                            <option value="cash">نقداً</option>
                            <option value="card">بطاقة</option>
                            <option value="bank_transfer">تحويل بنكي</option>
                            <option value="cheque">شيك</option>
                        </select>
                    </div>

                    <div>
                        <label class="mb-1 block text-xs font-bold text-(--ui-text-secondary)">
                            ملاحظات
                        </label>
                        <textarea wire:model="receiptNotes" rows="2"
                            class="w-full rounded-lg border border-(--ui-border-strong) bg-(--ui-surface) px-3 py-2.5 text-sm outline-none focus:border-(--ui-primary)"
                            placeholder="ملاحظات اختيارية..."></textarea>
                    </div>

                    @error('receiptPartyId')
                        <div class="text-xs font-bold text-(--ui-danger-text)">{{ $message }}</div>
                    @enderror

                    @error('receiptAmount')
                        <div class="text-xs font-bold text-(--ui-danger-text)">{{ $message }}</div>
                    @enderror

                    <div class="flex flex-col-reverse gap-2 sm:flex-row">
                        <button type="button" wire:click="closeReceiptForm"
                            class="flex-1 rounded-lg border border-(--ui-border) bg-(--ui-surface) px-4 py-3 text-sm font-bold text-(--ui-text-secondary) hover:bg-(--ui-surface-alt)">
                            إلغاء
                        </button>

                        <button type="button" wire:click="saveReceipt" wire:loading.attr="disabled"
                            class="flex-1 rounded-lg bg-(--ui-primary) px-4 py-3 text-sm font-black text-white shadow-sm hover:bg-(--ui-primary-hover) disabled:cursor-not-allowed disabled:opacity-60">
                            حفظ سند القبض
                        </button>

                        <button type="button" wire:click="saveReceipt(false, true)" wire:loading.attr="disabled"
                            class="flex-1 rounded-lg bg-(--ui-success) px-4 py-3 text-sm font-black text-white shadow-sm hover:bg-(--ui-success-hover) disabled:cursor-not-allowed disabled:opacity-60">
                            واتساب
                        </button>

                        <button type="button" wire:click="saveReceipt(true)" wire:loading.attr="disabled"
                            class="flex-1 rounded-lg bg-(--ui-success) px-4 py-3 text-sm font-black text-white shadow-sm hover:bg-(--ui-success-hover) disabled:cursor-not-allowed disabled:opacity-60">
                            حفظ وطباعة
                        </button>
                    </div>
                </div>
            </div>
        </div>
    @endif

</flux:main>


@script
    <script>
        /*
            |--------------------------------------------------------------------------
            | Focus Search
            |--------------------------------------------------------------------------
            */

        // لا نعيد التركيز تلقائياً إلى حقل البحث بعد أي كبسة أو تحديث Livewire.
        // يبقى التركيز على العنصر الذي ضغط عليه المستخدم.


        /*
        |--------------------------------------------------------------------------
        | Keyboard Shortcuts
        |--------------------------------------------------------------------------
        */

        document.addEventListener(
            'keydown',
            function(event) {

                const target =
                    event.target;

                const isTyping =
                    target && [
                        'INPUT',
                        'TEXTAREA',
                        'SELECT'
                    ].includes(
                        target.tagName
                    );


                /*
                |--------------------------------------------------------------------------
                | F2 = Product Search
                |--------------------------------------------------------------------------
                */

                if (event.key === 'F2') {

                    event.preventDefault();

                    document
                        .getElementById(
                            'wholesale-product-search'
                        )
                        ?.focus();

                    return;
                }


                /*
                |--------------------------------------------------------------------------
                | Escape
                |--------------------------------------------------------------------------
                */

                if (
                    event.key === 'Escape' &&
                    !isTyping
                ) {

                    window.dispatchEvent(
                        new CustomEvent(
                            'close-wholesale-modals'
                        )
                    );

                }

            }
        );


        /*
        |--------------------------------------------------------------------------
        | Close Modals
        |--------------------------------------------------------------------------
        */

        window.addEventListener(
            'close-wholesale-modals',
            function() {

                /*
                |--------------------------------------------------------------------------
                | Livewire 4 dispatch
                |--------------------------------------------------------------------------
                */

                $wire.closePriceHistoryModal();

            }
        );


        /*
        |--------------------------------------------------------------------------
        | Scroll cart to the newest item after adding a product
        |--------------------------------------------------------------------------
        */

        $wire.on(
            'wholesale-cart-added',
            () => {
                setTimeout(() => {
                    const cart = document.getElementById('wholesale-cart');

                    if (!cart) {
                        return;
                    }

                    cart.scrollTo({
                        top: cart.scrollHeight,
                        behavior: 'smooth'
                    });
                }, 80);
            }
        );


        /*
        |--------------------------------------------------------------------------
        | Receipt Voucher Printing - RawBT / Browser
        |--------------------------------------------------------------------------
        */

        $wire.on(
            'print-receipt-voucher',
            (event) => {
                const data = event?.data || {};
                const money = (value) => Number(value || 0).toFixed(2);

                let text = '';

                text += '          سند قبض\n';
                text += '=============================\n';
                text += `رقم السند: ${data.voucher_number || '-'}\n`;
                text += `التاريخ: ${data.payment_date || '-'}\n`;
                text += `الزبون: ${data.party_name || '-'}\n`;
                text += '-----------------------------\n';
                text += `المبلغ: ${money(data.amount)} ₪\n`;
                text += `الرصيد المتبقي: ${money(data.remaining_balance)} ₪\n`;
                text += `طريقة الدفع: ${data.payment_method || 'cash'}\n`;

                if (data.notes) {
                    text += '-----------------------------\n';
                    text += `ملاحظات: ${data.notes}\n`;
                }



                const isAndroid = /Android/i.test(navigator.userAgent || '');

                if (isAndroid) {
                    const intentUrl =
                        'intent:' +
                        encodeURIComponent(text) +
                        '#Intent;' +
                        'scheme=rawbt;' +
                        'package=ru.a402d.rawbtprinter;' +
                        'S.type=text/plain;' +
                        'end;';

                    window.location.href = intentUrl;
                    return;
                }

                const printWindow = window.open('', '_blank', 'width=400,height=600');

                if (!printWindow) {
                    window.print();
                    return;
                }

                printWindow.document.write(`
                <html dir="rtl">
                <head>
                    <meta charset="UTF-8">
                    <title>سند قبض ${data.voucher_number || ''}</title>
                    <style>
                        body { font-family: Arial, sans-serif; padding: 24px; direction: rtl; }
                        .center { text-align: center; }
                        .line { border-top: 1px dashed #000; margin: 12px 0; }
                        .row { display: flex; justify-content: space-between; margin: 8px 0; }
                        .amount { font-size: 24px; font-weight: 900; text-align: center; margin: 20px 0; }
                        @media print { @page { margin: 8mm; } body { padding: 0; } }
                    </style>
                </head>
                <body>
                    <div class="center"><h2>سند قبض</h2></div>
                    <div class="line"></div>
                    <div class="row"><b>رقم السند</b><span>${data.voucher_number || '-'}</span></div>
                    <div class="row"><b>التاريخ</b><span>${data.payment_date || '-'}</span></div>
                    <div class="row"><b>الزبون</b><span>${data.party_name || '-'}</span></div>
                    <div class="line"></div>
                    <div class="amount">${money(data.amount)} ₪</div>
                    <div class="row"><b>الرصيد المتبقي</b><span>${money(data.remaining_balance)} ₪</span></div>
                    <div class="row"><b>طريقة الدفع</b><span>${data.payment_method || '-'}</span></div>
                    ${data.notes ? `<div class="line"></div><div><b>ملاحظات:</b> ${data.notes}</div>` : ''}
                    <div class="line"></div>
                    <div class="center">شكراً لتعاملكم معنا</div>
                    <script>window.onload = () => { window.print(); window.onafterprint = () => window.close(); };<\/script>
                </body>
                </html>
            `);
                printWindow.document.close();
            }
        );

        /*
        |--------------------------------------------------------------------------
        | Direct Printing - RawBT
        |--------------------------------------------------------------------------
        */

        $wire.on(
            'do-kiosk-print',
            (event) => {

                const inv = event?.data || {};

                const money = (value) => {
                    const number = Number(value || 0);

                    if (Number.isInteger(number)) {
                        return String(number);
                    }

                    return number
                        .toFixed(2)
                        .replace(/0+$/, '')
                        .replace(/\.$/, '');
                };

                const shortName = (name) => {
                    const words = String(name || '')
                        .trim()
                        .split(/\s+/)
                        .filter(Boolean);

                    return words.slice(0, 3).join(' ') || 'منتج';
                };

                const padRight = (value, width) => {
                    const text = String(value ?? '');
                    return text.length >= width ?
                        text.slice(0, width) :
                        text + ' '.repeat(width - text.length);
                };

                const padLeft = (value, width) => {
                    const text = String(value ?? '');
                    return text.length >= width ?
                        text.slice(-width) :
                        ' '.repeat(width - text.length) + text;
                };


                const line = '-----------------------------';

                let text = '';

                text += `${inv.store_name || 'المتجر'}\n`;
                text += `رقم الفاتورة: ${inv.invoice_no || '-'}\n`;
                text += `التاريخ: ${inv.date || '-'}\n`;
                text += `الزبون: ${inv.customer_name || 'نقدي'}\n`;
                text += `${line}\n`;

                /* الأصناف */
                (Array.isArray(inv.items) ? inv.items : []).forEach((item, index) => {
                    const number = index + 1;
                    const name = shortName(item.name || '-');
                    const qty = money(item.quantity || 0);
                    const price = money(item.unit_price ?? item.price ?? 0);
                    const total = money(item.total_price || 0);

                    // الترتيب المطلوب: الرقم + الاسم + العدد×السعر=الإجمالي، بدون نقطة.
                    text += `${number} ${name} ${qty}×${price}=${total}\n`;
                });

                text += '\n';
                text += line + '\n';
                text += `إجمالي الفاتورة: ${money(inv.total)} ₪\n`;

                // الزبون النقدي لا نعرض له بيانات الرصيد.
                const isWalkInCustomer = ['زبون نقدي', 'زبون عابر'].includes((inv.customer_name || '').trim()) || !inv.has_customer;

                if (!isWalkInCustomer) {
                    // يصل الرصيد فارغاً عندما يكون إظهاره في الفواتير موقوفاً لهذا الزبون.
                    if (inv.previous_balance != null) text += `الرصيد السابق: ${money(inv.previous_balance)} ₪\n`;
                    text += `دفعة: ${money(inv.paid_amount)} ₪\n`;
                    if (inv.current_balance != null) text += `رصيد جديد: ${money(inv.current_balance)} ₪\n`;
                }

                if (inv.notes) {
                    text += `${line}\n`;
                    text += `ملاحظات: ${inv.notes}\n`;
                }

                /*
                |--------------------------------------------------------------------------
                | إرسال الفاتورة مباشرة إلى RawBT بدون فتح معاينة المتصفح
                |--------------------------------------------------------------------------
                */
                /*
                |--------------------------------------------------------------------------
                | Q6 Pro / RawBT direct print
                |--------------------------------------------------------------------------
                | The Q6 Pro opens this page in Android Chrome. RawBT registers the
                | `rawbt` scheme and receives the receipt without opening Chrome's
                | print dialog. RawBT can then use the Q6/iPOS internal printer.
                |
                | Keep the normal browser fallback for PCs only.
                |--------------------------------------------------------------------------
                */

                const isAndroid = /Android/i.test(navigator.userAgent || '');

                if (isAndroid) {
                    const intentUrl =
                        'intent:' +
                        encodeURIComponent(text) +
                        '#Intent;' +
                        'scheme=rawbt;' +
                        'package=ru.a402d.rawbtprinter;' +
                        'S.type=text/plain;' +
                        'end;';

                    window.location.href = intentUrl;
                    return;
                }

                /* Desktop / non-Android fallback only. */
                window.print();
            }
        );

        /*
        |--------------------------------------------------------------------------
        | WhatsApp
        |--------------------------------------------------------------------------
        */

        $wire.on(
    'open-whatsapp-url',
    (event) => {

        if (!event?.url) {
            return;
        }

        const url = event.url;

        // عند عدم وجود رقم، افتح تطبيق WhatsApp ليختار المستخدم جهة الاتصال.
        if (url.startsWith('whatsapp://')) {

            const textPart = url.split('?text=')[1] || '';
            const webUrl = 'https://wa.me/?text=' + textPart;

            window.location.href = url;

            // إذا لم يكن التطبيق مثبتاً، افتح WhatsApp Web.
            setTimeout(() => {
                window.open(
                    webUrl,
                    '_blank',
                    'noopener,noreferrer'
                );
            }, 1200);

            return;
        }

        window.open(
            url,
            '_blank',
            'noopener,noreferrer'
        );
    }
);
    </script>
@endscript
