<?php

use Livewire\Component;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Order;
use App\Services\DataScope;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Party;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\Product;
use App\Services\PosProductSearch;
use App\Services\ScannedCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

new class extends Component {
    use \App\Concerns\AsksAboutInvoiceReceipts;
    use \App\Concerns\ConvertsInvoiceToQuote;

    /*
    |--------------------------------------------------------------------------
    | الفاتورة
    |--------------------------------------------------------------------------
    */

    public ?int $currentOrderId = null;

    #[\Livewire\Attributes\Locked]
    public string $currentOrderType = '';

    #[\Livewire\Attributes\Locked]
    public float $posDeliveryFee = 0.0;

    #[\Livewire\Attributes\Locked]
    public float $voucherPaidAmount = 0.0;

    #[\Livewire\Attributes\Locked]
    public ?int $posShiftId = null;

    public bool $invoiceEditMode = true;

    #[\Livewire\Attributes\Locked]
    public float $savedPaidAmount = 0.0;

    public float $paidAmount = 0.0;

    public string $paymentMethod = 'cash';

    public string $settlementAmount = '';

    public string $settlementNotes = '';

    public string $settlementMethod = 'cash';

    public string $settlementDate = '';

    public bool $showSettlementModal = false;

    public bool $showNewInvoiceModal = false;

    /** Receipt voucher of the open invoice being edited in the settlement window; null adds a new one. */
    public ?int $editingSettlementId = null;

    /** The settlement window was opened from a saved invoice, so closing it keeps that invoice open. */
    public bool $settlementStaysOnInvoice = false;

    /** «حفظ وتسديد»: the invoice is saved only together with the receipt; cancelling leaves it unsaved on screen. */
    public bool $settlementSavesInvoice = false;

    public string $invoiceNumber = '';

    public string $invoiceDate = '';

    /** The deleted invoice being restored from the bin: saving brings it back under its old number. */
    #[\Livewire\Attributes\Locked]
    public ?int $restoringOrderId = null;

    public ?int $selectedBranchId = null;

    public ?int $invoiceBranchFilter = null;

    public ?int $selectedCustomerId = null;

    /** The online shop order this invoice is being made from; linked to the invoice once it is saved. */
    #[\Livewire\Attributes\Locked]
    public ?int $customerOrderId = null;

    public bool $showCustomerStatementModal = false;

    public array $customerStatementRows = [];

    public float $customerStatementOpeningBalance = 0.0;

    public float $customerStatementCurrentBalance = 0.0;

    public float $customerStatementCalculatedBalance = 0.0;

    public string $customerSearch = '';

    public string $rowSearch = '';

    /** الرقم أو الباركود الذي يُدخل مباشرةً لاختيار الصنف. */
    public string $productLookup = '';

    public ?int $selectedProductId = null;

    #[\Livewire\Attributes\Locked]
    public ?string $editingCartKey = null;

    #[\Livewire\Attributes\Locked]
    public ?string $replacingCartKey = null;

    public string $replacementSearch = '';

    public string $selectedProductName = '';

    public float $selectedPrice = 0.0;

    public float $selectedCost = 0.0;

    public float $selectedStock = 0.0;

    public float $selectedQuantity = 1.0;

    public float $selectedDiscount = 0.0;

    /** Free (bonus) units for the line being entered: they leave stock but are not charged. */
    public float $selectedBonus = 0.0;

    public array $cart = [];

    public float $discount = 0.0;

    public float $taxPercent = 16.0;

    public bool $taxable = true;

    public string $notes = '';

    /** The notes window opened from the toolbar; a delivery invoice shows its delivery details there too. */
    public bool $showNotesModal = false;

    public bool $showCostModal = false;

    /** Asks, before deleting an invoice that has receipt vouchers, whether they go too or stay as standalone vouchers. */
    public bool $showDeleteReceiptsModal = false;

    /**
     * Recipient, phone, address, company and fee of the loaded invoice when it was delivered.
     *
     * @return array{name: ?string, phone: ?string, address: ?string, company: ?string, fee: float}|null
     */
    public function currentDeliveryDetails(): ?array
    {
        if (! $this->currentOrderId || $this->posDeliveryFee <= 0) {
            return null;
        }
        $order = Order::query()->where('tenant_id', $this->tenantId())->find($this->currentOrderId, ['id', 'customer_name', 'customer_phone', 'customer_address', 'delivery_party_id', 'delivery_fee']);
        if (! $order) {
            return null;
        }

        return [
            'name' => $order->customer_name, 'phone' => $order->customer_phone, 'address' => $order->customer_address,
            'company' => $order->delivery_party_id ? Party::query()->where('tenant_id', $this->tenantId())->whereKey($order->delivery_party_id)->value('name') : null,
            'fee' => (float) $order->delivery_fee,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | البحث عن الفواتير
    |--------------------------------------------------------------------------
    */

    public string $searchInvoiceQuery = '';

    public bool $showInvoiceSearch = false;

    /*
    |--------------------------------------------------------------------------
    | رسائل
    |--------------------------------------------------------------------------
    */

    public ?string $errorMessage = null;

    public ?string $successMessage = null;

    public ?int $lastSavedOrderId = null;

    public ?int $lastSavedCustomerId = null;

    public string $lastSavedInvoiceNumber = '';

    public float $lastSavedReceiptAmount = 0.0;

    /*
    |--------------------------------------------------------------------------
    | Mount
    |--------------------------------------------------------------------------
    */

    public function mount(): void
    {
        $this->invoiceDate = now()->format('Y-m-d');
        $this->selectedBranchId = $this->resolveBranchId();
        $this->invoiceBranchFilter = null;
        $this->startNewInvoice(false);

        $invoiceId = request()->integer('invoice');
        if ($invoiceId > 0) {
            $order = Order::query()->where('tenant_id', $this->tenantId())->find($invoiceId);
            if ($order) {
                $this->loadOrder($order);
            }
        }

        if (request()->integer('customer_order') > 0) {
            $this->loadCustomerOrder(request()->integer('customer_order'));
        }

        if (request()->integer('restore') > 0) {
            $this->openDeletedInvoice(request()->integer('restore'), true);
        } elseif (request()->integer('copy') > 0) {
            $this->openDeletedInvoice(request()->integer('copy'), false);
        }
    }

    /**
     * Opens a deleted invoice from the bin as a new, unsaved invoice whose date can be changed. Restoring
     * keeps its number and date; copying gives it a new number and today's date. Its receipts are not
     * brought back, so what was paid is entered again.
     */
    public function openDeletedInvoice(int $orderId, bool $restore): void
    {
        $this->authorize('sales_invoices.create');
        $order = app(\App\Services\DeletedInvoiceBin::class)->trashedOrder(auth()->user(), (int) $this->tenantId(), $orderId, 'sale');
        if (! $order) {
            $this->errorMessage = 'الفاتورة المحذوفة غير موجودة أو ليست ضمن نطاقك.';

            return;
        }

        $this->startNewInvoice(false);
        $this->selectedBranchId = $order->branch_id;
        $this->selectedCustomerId = $order->customer_id;
        $this->customerSearch = $order->customer_name ?: '';
        $this->discount = (float) ($order->discount ?? 0);
        $this->taxPercent = max(0, (float) ($order->tax_percent ?? 16));
        $this->taxable = $this->taxPercent > 0;
        $this->notes = $order->notes ?? '';
        $this->cart = $this->cartFromOrder($order);
        $this->restoringOrderId = $restore ? $order->id : null;
        $this->invoiceNumber = $restore ? $order->invoice_number : $this->makeInvoiceNumber();
        $this->invoiceDate = $restore
            ? ($order->invoice_date?->format('Y-m-d') ?? $order->created_at?->format('Y-m-d') ?? now()->format('Y-m-d'))
            : now()->format('Y-m-d');
        $this->successMessage = $restore
            ? "تم فتح الفاتورة المحذوفة {$order->invoice_number} للاسترجاع. غيّر التاريخ إن أردت ثم احفظها."
            : "تم نسخ الفاتورة المحذوفة {$order->invoice_number} إلى فاتورة جديدة. راجعها ثم احفظها.";
    }

    /** Fills a new invoice from an online shop order or a «طلبية», at the prices the customer was given. */
    private function loadCustomerOrder(int $customerOrderId): void
    {
        $request = \App\Models\CustomerOrder::query()->where('tenant_id', $this->tenantId())
            ->whereIn('status', \App\Models\CustomerOrder::OPEN)->whereNull('order_id')->with('items')->find($customerOrderId);
        if (! $request) {
            $this->errorMessage = 'الطلب غير متاح للفوترة؛ ربما تمت فوترته أو إلغاؤه.';

            return;
        }
        $this->authorize($request->source === 'staff' ? 'sales_invoices.create' : 'store.orders.update');

        $this->selectedCustomerId = $request->party_id ? (int) $request->party_id : null;
        // What is left of the order; with «فوترة المتوفر» only what the branch holds of it now.
        $availableOnly = request()->boolean('available_only');
        foreach (app(\App\Services\CustomerOrderBook::class)->lines($request) as $line) {
            $quantity = $availableOnly ? min($line['remaining'], $line['available']) : $line['remaining'];
            if ($quantity <= 0) {
                continue;
            }
            $this->selectProduct($line['product_id']);
            if ($this->selectedProductId !== $line['product_id']) {
                continue;
            }
            $this->selectedQuantity = $quantity;
            $this->selectedPrice = $line['price'];
            $this->commitRowToCart();
        }
        $this->notes = $request->source === 'staff'
            ? trim('طلبية '.$request->reference.($request->notes ? "\n".$request->notes : ''))
            : trim('طلب المتجر '.$request->reference.' — '.$request->customer_name.' '.$request->customer_phone.' '.($request->customer_address ?? '')
                .($request->notes ? "\n".$request->notes : ''));
        $this->customerOrderId = $request->id;
        $this->dispatch('toast', type: 'success', message: 'تم تعبئة الفاتورة من '.($request->source === 'staff' ? 'الطلبية ' : 'طلب المتجر ').$request->reference.'. راجعها ثم احفظها.');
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
        $this->selectedPrice = 0;
        $this->selectedCost = 0;
        $this->selectedStock = 0;
        $this->productLookup = '';
        $this->rowSearch = '';
    }

    public function updatedInvoiceBranchFilter($value): void
    {
        $branchId = $value === '' || $value === null ? null : (int) $value;
        $allowed = $this->invoiceBranchChoices();
        if ($branchId && (($allowed !== null && ! in_array($branchId, $allowed, true)) || ! Branch::query()->where('tenant_id', $this->tenantId())->whereKey($branchId)->exists())) {
            $this->invoiceBranchFilter = null;
            $this->errorMessage = 'الفرع المحدد غير صالح لهذا المتجر.';
            return;
        }

        $this->invoiceBranchFilter = $branchId;
    }

    private function dataScope(): DataScope
    {
        return app(DataScope::class);
    }

    /**
     * Saved invoices the user may see under their data scope («فواتير المبيعات»: per branch, all or only
     * their own), narrowed to the branch chosen in the invoice list.
     */
    private function visibleInvoices($query)
    {
        $this->dataScope()->apply($query, auth()->user(), 'sales');

        return $query->when($this->invoiceBranchFilter, fn ($query, $branchId) => $query->where('branch_id', $branchId));
    }

    /** Editing, deleting and adding receipts to a saved invoice. */
    private function mayChangeInvoice(Order $order): bool
    {
        return $this->dataScope()->canChange(auth()->user(), 'sales', $order->branch_id ? (int) $order->branch_id : null, $order->created_by ? (int) $order->created_by : null);
    }

    /** Branches the user may browse invoices in; null means every branch. @return list<int>|null */
    private function invoiceBranchChoices(): ?array
    {
        $user = auth()->user();

        return $user ? $this->dataScope()->visibleBranchIds($user, 'sales') : null;
    }

    /*
    |--------------------------------------------------------------------------
    | فاتورة جديدة
    |--------------------------------------------------------------------------
    */

    /**
     * «جديد» / Shift+F2: a saved invoice opened only for viewing, or an empty one, moves on at once;
     * otherwise the cashier chooses to save it, empty it, or go back.
     */
    public function requestNewInvoice(): void
    {
        if ($this->showSettlementModal) {
            return;
        }

        $viewingSavedInvoice = $this->currentOrderId && ! $this->invoiceEditMode;
        $hasUnsavedWork = $this->cart !== [] || $this->selectedCustomerId || trim($this->notes) !== '' || $this->discount > 0;
        if ($viewingSavedInvoice || (! $this->currentOrderId && ! $hasUnsavedWork)) {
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

    protected function resumeInvoiceSave(string $mode): mixed
    {
        if ($mode === 'pdf') {
            return $this->saveAndDownloadPdf();
        }
        if ($mode === 'settle') {
            // «حفظ وتسديد» goes on with what was typed in its window.
            $this->settlementSavesInvoice = true;
            $this->saveSettlementVoucher();
        } else {
            $this->saveInvoice($mode === 'print');
        }

        return null;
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
        $this->customerOrderId = null;
        $this->restoringOrderId = null;
        $this->invoiceEditMode = true;
        $this->savedPaidAmount = 0.0;
        $this->paidAmount = 0.0;
        $this->paymentMethod = 'cash';
        $this->currentOrderId = null;
        $this->currentOrderType = '';
        $this->posDeliveryFee = 0.0;
        $this->voucherPaidAmount = 0.0;
        $this->posShiftId = null;
        $this->replacingCartKey = null;
        $this->replacementSearch = '';
        $this->invoiceNumber = $this->makeInvoiceNumber();
        $this->invoiceDate = now()->format('Y-m-d');

        $this->selectedCustomerId = null;
        $this->customerSearch = '';

        $this->productLookup = '';
        $this->rowSearch = '';
        $this->selectedProductId = null;
        $this->selectedProductName = '';
        $this->selectedPrice = 0.0;
        $this->selectedCost = 0.0;
        $this->selectedStock = 0.0;
        $this->selectedQuantity = 1.0;
        $this->selectedDiscount = 0.0;
        $this->selectedBonus = 0.0;
        $this->editingCartKey = null;

        $this->cart = [];
        $this->discount = 0.0;
        $this->taxable = true;
        $this->taxPercent = 16.0;
        $this->notes = '';
        $this->showNotesModal = false;
        $this->searchInvoiceQuery = '';
        $this->showInvoiceSearch = false;

        $this->errorMessage = null;

        if ($showMessage) {
            $this->successMessage = 'تم فتح فاتورة مبيعات جديدة.';
        } else {
            $this->successMessage = null;
        }

        $this->dispatch('focus-customer-search');
    }

    /**
     * Preview of the next shared sales number; the final number is taken when the invoice is saved.
     */
    private function makeInvoiceNumber(): string
    {
        $tenantId = (int) $this->tenantId();
        $branchId = (int) $this->selectedBranchId;

        return $tenantId && $branchId ? \App\Services\SalesInvoiceNumber::next($tenantId, $branchId) : '';
    }

    /*
    |--------------------------------------------------------------------------
    | الزبون
    |--------------------------------------------------------------------------
    */

    public function selectCustomer(int $customerId): void
    {
        $tenantId = $this->tenantId();

        if (!$tenantId) {
            $this->errorMessage = 'لم يتم تحديد المتجر الحالي.';
            return;
        }

        $customer = Party::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('type', ['customer', 'supplier', 'both'])
            ->where('is_active', true)
            ->find($customerId);

        if (!$customer) {
            $this->errorMessage = 'الزبون المحدد غير صالح.';
            return;
        }

        $this->selectedCustomerId = $customer->id;
        $this->customerSearch = $customer->name;
        $this->errorMessage = null;

        $this->dispatch('focus-product-search');
    }

    public function applyLastCustomerPrice(?string $cartKey = null): ?float
    {
        if (! $this->ensureInvoiceEditable()) {
            return null;
        }

        $tenantId = $this->tenantId();
        if (! $tenantId || ! $this->selectedCustomerId) {
            $this->errorMessage = 'اختر الزبون أولاً لاستخدام آخر سعر بيع له.';

            return null;
        }

        $productId = $cartKey !== null
            ? ($this->cart[$cartKey]['id'] ?? null)
            : $this->selectedProductId;

        if (! $productId || ! Product::query()->where('tenant_id', $tenantId)->whereKey($productId)->exists()) {
            $this->errorMessage = 'اختر صنفاً صالحاً أولاً.';

            return null;
        }

        $lastPrice = DB::table('order_items as items')
            ->join('orders', 'orders.id', '=', 'items.order_id')
            ->where('orders.tenant_id', $tenantId)
            ->where('items.tenant_id', $tenantId)
            ->where('items.product_id', $productId)
            ->where('orders.customer_id', $this->selectedCustomerId)
            ->whereNull('orders.deleted_at')
            ->where('orders.status', 'completed')
            ->where('orders.type', '!=', 'return')
            ->where('items.quantity', '>', 0)
            ->orderByDesc('orders.created_at')
            ->orderByDesc('items.id')
            ->value('items.unit_price');

        if ($lastPrice === null) {
            $this->errorMessage = 'لا يوجد سعر بيع سابق لهذا الصنف عند هذا الزبون.';

            return null;
        }

        $price = (float) $lastPrice;
        if ($cartKey !== null) {
            $this->cart[$cartKey]['price'] = $price;
            unset($this->cart[$cartKey]['total_override']);
        } else {
            $this->selectedPrice = $price;
        }

        $this->errorMessage = null;

        return $price;
    }

    public function clearCustomer(): void
    {
        $this->selectedCustomerId = null;
        $this->customerSearch = '';
        $this->dispatch('focus-customer-search');
    }

    public function openCustomerStatement(): void
    {
        abort_unless(\App\Services\ReportingService::canSeeStatement(auth()->user(), 'customer'), 403);

        $tenantId = $this->tenantId();
        abort_unless($tenantId && $this->selectedCustomerId, 404);

        $party = Party::query()->where('tenant_id', $tenantId)
            ->whereIn('type', ['customer', 'both'])->findOrFail($this->selectedCustomerId);
        $this->customerStatementOpeningBalance = (float) $party->opening_balance;
        $this->customerStatementCurrentBalance = (float) $party->current_balance;
        $runningBalance = $this->customerStatementOpeningBalance;
        $transactions = collect();

        Order::query()->where('tenant_id', $tenantId)->where('customer_id', $party->id)
            ->get(['id', 'type', 'total', 'delivery_fee', 'invoice_number', 'invoice_date', 'created_at'])
            ->each(function (Order $order) use ($transactions): void {
                $isReturn = $order->type === 'return';
                $amount = max(0, abs((float) $order->total) - (float) $order->delivery_fee);
                $transactions->push([
                    'date' => $order->invoice_date ?? $order->created_at,
                    'description' => ($isReturn ? 'مردود مبيعات #' : 'فاتورة مبيعات #').($order->invoice_number ?: $order->id),
                    'debit' => $isReturn ? 0.0 : $amount,
                    'credit' => $isReturn ? $amount : 0.0,
                ]);
            });

        Payment::query()->where('tenant_id', $tenantId)->where('party_id', $party->id)
            ->get(['id', 'type', 'amount', 'order_id', 'payment_date', 'created_at', 'notes'])
            ->each(function (Payment $payment) use ($transactions): void {
                $isRefund = $payment->type === 'payment';
                $description = $isRefund ? 'سند صرف' : 'سند قبض';
                if ($payment->order_id) {
                    $description .= ' للفاتورة #'.$payment->order_id;
                }
                if ($payment->notes) {
                    $description .= ' ('.$payment->notes.')';
                }
                $transactions->push([
                    'date' => $payment->payment_date ?: $payment->created_at,
                    'description' => $description,
                    'debit' => $isRefund ? abs((float) $payment->amount) : 0.0,
                    'credit' => $isRefund ? 0.0 : abs((float) $payment->amount),
                ]);
            });

        $this->customerStatementRows = $transactions->sortBy(fn (array $transaction): int => \Illuminate\Support\Carbon::parse($transaction['date'])->timestamp)
            ->values()->map(function (array $transaction) use (&$runningBalance): array {
                $runningBalance += $transaction['debit'] - $transaction['credit'];
                $transaction['balance'] = $runningBalance;

                return $transaction;
            })->all();
        $this->customerStatementCalculatedBalance = $runningBalance;
        $this->showCustomerStatementModal = true;
    }

    public function closeCustomerStatement(): void
    {
        $this->showCustomerStatementModal = false;
        $this->customerStatementRows = [];
    }

    /*
    |--------------------------------------------------------------------------
    | المنتج
    |--------------------------------------------------------------------------
    */

    private function ensureInvoiceEditable(): bool
    {
        if ($this->currentOrderId && ! $this->invoiceEditMode) {
            $this->errorMessage = 'الفاتورة محفوظة للعرض فقط. اضغط «تعديل» قبل تغيير الأصناف.';

            return false;
        }

        return true;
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
            $this->errorMessage = 'المنتج المحدد غير متاح.';
            return;
        }

        $branchProduct = $product->branchProducts->first();

        $this->selectedProductId = $product->id;
        $this->selectedProductName = $product->name;
        $this->selectedCost = (float) $product->cost_price;
        $this->selectedStock = (float) ($branchProduct?->stock_quantity ?? 0);

        if ($branchProduct) {
            $this->selectedPrice = $this->currentOrderType === 'pos'
                ? (float) $branchProduct->retail_price
                : (float) ($branchProduct->wholesale_price > 0 ? $branchProduct->wholesale_price : $branchProduct->retail_price);
        } else {
            $this->selectedPrice = 0.0;
        }

        $this->selectedQuantity = $this->editingCartKey !== null
            ? (float) ($this->cart[$this->editingCartKey]['quantity'] ?? 1)
            : 1.0;
        $this->selectedDiscount = $this->editingCartKey !== null
            ? (float) ($this->cart[$this->editingCartKey]['discount'] ?? 0)
            : 0.0;
        $this->selectedBonus = $this->editingCartKey !== null
            ? (float) ($this->cart[$this->editingCartKey]['bonus'] ?? 0)
            : 0.0;
        $this->productLookup = (string) ($product->product_number ?? '');
        $this->rowSearch = $product->name;
        $this->errorMessage = null;

        $this->dispatch('focus-quantity');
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

    public function updatedRowSearch(string $value): void
    {
        if (
            trim($value) !== ''
            && (! $this->currentOrderId || $this->invoiceEditMode)
            && $this->selectProductByBarcode($value)
        ) {
            return;
        }

        if ($this->selectedProductId && trim($value) !== $this->selectedProductName) {
            $this->selectedProductId = null;
            $this->selectedProductName = '';
            $this->productLookup = '';
            $this->selectedPrice = 0;
            $this->selectedCost = 0;
            $this->selectedStock = 0;
            $this->selectedQuantity = 1;
            $this->selectedDiscount = 0.0;
            $this->selectedBonus = 0.0;
        $this->selectedBonus = 0.0;
        }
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

        if ($this->selectedPrice < 0) {
            $this->errorMessage = 'سعر البيع غير صالح.';
            return;
        }

        if ($this->selectedQuantity <= 0) {
            $this->errorMessage = 'الكمية يجب أن تكون أكبر من صفر.';
            return;
        }

        if ($this->selectedDiscount < 0) {
            $this->errorMessage = 'الخصم يجب ألا يكون سالباً.';
            return;
        }

        if ($this->selectedBonus < 0) {
            $this->errorMessage = 'البونص يجب ألا يكون سالباً.';
            return;
        }

        if ($this->editingCartKey !== null && ! isset($this->cart[$this->editingCartKey])) {
            $this->errorMessage = 'تعذر العثور على سطر الفاتورة المراد تعديله.';
            $this->editingCartKey = null;
            return;
        }

        $cartKey = $this->editingCartKey ?? ($this->selectedProductId . '-' . Str::uuid()->toString());

        $this->cart[$cartKey] = [
            'id' => $this->selectedProductId,
            'name' => $this->selectedProductName,
            'price' => round((float) $this->selectedPrice, 2),
            'cost' => round((float) $this->selectedCost, 2),
            'quantity' => round((float) $this->selectedQuantity, 2),
            'discount' => round(min((float) $this->selectedDiscount, (float) $this->selectedPrice * (float) $this->selectedQuantity), 2),
            'bonus' => round(max(0, (float) $this->selectedBonus), 2),
            'stock' => round((float) $this->selectedStock, 2),
        ];

        $this->selectedProductId = null;
        $this->selectedProductName = '';
        $this->selectedPrice = 0.0;
        $this->selectedCost = 0.0;
        $this->selectedStock = 0.0;
        $this->selectedQuantity = 1.0;
        $this->selectedDiscount = 0.0;
        $this->selectedBonus = 0.0;
        $this->productLookup = '';
        $this->rowSearch = '';
        $this->editingCartKey = null;
        $this->replacingCartKey = null;
        $this->replacementSearch = '';
        $this->errorMessage = null;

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

        if ($this->replacingCartKey === $cartKey) {
            $this->cancelInlineReplacement();
        }

        if ($this->editingCartKey === $cartKey) {
            $this->cancelCartItemEdit();
        }
    }

    public function openInlineReplacement(string $cartKey): void
    {
        if (! isset($this->cart[$cartKey])) {
            return;
        }

        if ($this->currentOrderId && ! $this->invoiceEditMode) {
            $this->editLoadedInvoice();
        }

        if (! $this->ensureInvoiceEditable()) {
            return;
        }

        $this->replacingCartKey = $cartKey;
        $this->replacementSearch = '';
        $this->errorMessage = null;
    }

    public function replaceCartItem(int $productId): void
    {
        $cartKey = $this->replacingCartKey;
        if (! $this->ensureInvoiceEditable()) {
            return;
        }

        if ($cartKey === null || ! isset($this->cart[$cartKey])) {
            $this->errorMessage = 'اختر سطر الفاتورة الذي تريد استبداله أولاً.';
            return;
        }

        $tenantId = $this->tenantId();
        $branchId = $this->selectedBranchId ?: $this->resolveBranchId();
        if (! $tenantId || ! $branchId) {
            $this->errorMessage = 'لم يتم تحديد المتجر أو الفرع الحالي.';
            return;
        }

        $product = Product::query()
            ->where('tenant_id', $tenantId)
            ->with(['branchProducts' => fn ($query) => $query->where('branch_id', $branchId)])
            ->find($productId);

        $branchProduct = $product?->branchProducts->first();
        if (! $product || ! $branchProduct) {
            $this->errorMessage = 'الصنف المحدد غير مرتبط بفرع الفاتورة.';
            return;
        }

        $price = $this->currentOrderType === 'pos'
            ? (float) $branchProduct->retail_price
            : (float) ($branchProduct->wholesale_price > 0 ? $branchProduct->wholesale_price : $branchProduct->retail_price);

        foreach (['total_override', 'is_gift', 'offer_id', 'offer_quantity', 'offer_price', 'normal_subtotal', 'promotion_savings'] as $field) {
            unset($this->cart[$cartKey][$field]);
        }

        $this->cart[$cartKey] = [
            ...$this->cart[$cartKey],
            'id' => (int) $product->id,
            'name' => $product->name,
            'price' => round($price, 2),
            'cost' => round((float) $product->cost_price, 2),
            'discount' => 0.0,
            'stock' => round((float) $branchProduct->stock_quantity, 2),
        ];

        $this->replacingCartKey = null;
        $this->replacementSearch = '';
        $this->successMessage = "تم استبدال الصنف بـ {$product->name}. راجع الفاتورة ثم احفظ التعديل.";
        $this->errorMessage = null;
        $this->dispatch('toast', type: 'success', message: $this->successMessage);
        $this->dispatch('focus-product-search');
    }

    public function cancelInlineReplacement(): void
    {
        $this->replacingCartKey = null;
        $this->replacementSearch = '';
    }

    public function cancelCartItemEdit(): void
    {
        $this->editingCartKey = null;
        $this->selectedProductId = null;
        $this->selectedProductName = '';
        $this->selectedPrice = 0.0;
        $this->selectedCost = 0.0;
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

    public function updateItemPrice(string $cartKey, $price): void
    {
        if (! $this->ensureInvoiceEditable()) {
            return;
        }

        if (!isset($this->cart[$cartKey])) {
            return;
        }

        $this->cart[$cartKey]['price'] = max(0, round((float) $price, 2));
        unset($this->cart[$cartKey]['total_override']);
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
     * Sets the invoice discount or tax percent from what was typed, accepting «5,5» and Arabic digits.
     */
    public function setSummaryNumber(string $field, mixed $value): void
    {
        abort_unless(in_array($field, ['discount', 'taxPercent'], true), 400);
        if (! $this->ensureInvoiceEditable()) {
            return;
        }

        $number = \App\Services\DecimalInput::parse($value);
        if ($number === null || $number < 0) {
            $this->errorMessage = $field === 'discount' ? 'أدخل قيمة خصم صحيحة.' : 'أدخل نسبة ضريبة صحيحة.';

            return;
        }

        $this->{$field} = round($number, 2);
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
    | حسابات الفاتورة
    |--------------------------------------------------------------------------
    */

    private function calculateTotals(): array
    {
        $subtotal = 0.0;
        $totalCost = 0.0;

        foreach ($this->cart as $item) {
            $price = (float) ($item['price'] ?? 0);
            $quantity = (float) ($item['quantity'] ?? 0);
            $lineDiscount = (float) ($item['discount'] ?? 0);
            $cost = (float) ($item['cost'] ?? 0);

            $lineTotal = isset($item['total_override'])
                ? max(0, (float) $item['total_override'])
                : max(0, ($price * $quantity) - $lineDiscount);

            $subtotal += $lineTotal;
            // Bonus units are given free but still cost the store their purchase price.
            $totalCost += $cost * ($quantity + max(0, (float) ($item['bonus'] ?? 0)));
        }

        $invoiceDiscount = max(0, (float) $this->discount);

        $taxableAmount = max(
            0,
            $subtotal - $invoiceDiscount
        );

        $taxRate = $this->chargedTaxPercent();
        $taxAmount = $taxRate > 0
            ? $taxableAmount * ($taxRate / (100 + $taxRate))
            : 0.0;

        $deliveryFee = $this->currentOrderType === 'pos' ? max(0, $this->posDeliveryFee) : 0.0;
        $grandTotal = $taxableAmount + $deliveryFee;

        return [
            'subtotal' => round($subtotal, 2),
            'discount' => round($invoiceDiscount, 2),
            'tax' => round($taxAmount, 2),
            'total' => round($grandTotal, 2),
            'total_cost' => round($totalCost, 2),
            'profit' => round($grandTotal - $deliveryFee - $taxAmount - $totalCost, 2),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | حفظ الفاتورة
    |--------------------------------------------------------------------------
    */

    /**
     * The tax rate the invoice charges. A tax-exempt store turns off the «show tax» setting,
     * so its invoices carry no tax even though the hidden rate field keeps its default.
     */
    public function chargedTaxPercent(): float
    {
        return TenantSetting::getBool((int) $this->tenantId(), 'show_tax', true) ? max(0, (float) $this->taxPercent) : 0.0;
    }

    /**
     * Cost and profit of every invoice line, for the cost breakdown popup.
     * Sale prices include the tax, so a line's profit is its total after the line discount, with the
     * included tax taken out, minus the cost of its units (bonus included), which is recorded without tax.
     *
     * @return list<array{name: string, quantity: float, bonus: float, price: float, cost: float, line_total: float, net_total: float, line_cost: float, profit: float}>
     */
    public function costBreakdownLines(): array
    {
        $taxDivisor = 1 + $this->chargedTaxPercent() / 100;

        return array_values(array_map(function (array $item) use ($taxDivisor): array {
            $quantity = (float) ($item['quantity'] ?? 0);
            $bonus = max(0, (float) ($item['bonus'] ?? 0));
            $price = (float) ($item['price'] ?? 0);
            $cost = (float) ($item['cost'] ?? 0);
            $lineTotal = isset($item['total_override'])
                ? max(0, (float) $item['total_override'])
                : max(0, ($price * $quantity) - (float) ($item['discount'] ?? 0));
            $netTotal = $lineTotal / $taxDivisor;
            $lineCost = $cost * ($quantity + $bonus);

            return [
                'name' => (string) ($item['name'] ?? ''),
                'quantity' => $quantity,
                'bonus' => $bonus,
                'price' => $price,
                'cost' => $cost,
                'line_total' => round($lineTotal, 2),
                'net_total' => round($netTotal, 2),
                'line_cost' => round($lineCost, 2),
                'profit' => round($netTotal - $lineCost, 2),
            ];
        }, $this->cart));
    }

    public function openCostModal(): void
    {
        abort_unless(auth()->user()?->can('products.cost.view'), 403);

        if ($this->cart === []) {
            $this->dispatch('toast', type: 'error', message: 'الفاتورة فارغة، لا توجد تكلفة لمراجعتها.');

            return;
        }

        $this->showCostModal = true;
    }

    public function saveInvoice(bool $shouldPrint = false, bool $openSettlementModal = false): void
    {
        if (app(\App\Services\DeviceRecords::class)->enabled()) {
            // Nothing saved from this page on a device would reach the server, so it only shows the device's invoices.
            $this->errorMessage = 'هذه القائمة للعرض على الجهاز. احفظ البيع من نقطة البيع، أو افتح فواتير المبيعات من النظام المركزي.';
            $this->dispatch('toast', type: 'error', message: $this->errorMessage);

            return;
        }

        if ($this->currentOrderId && ! $this->invoiceEditMode) {
            $this->errorMessage = 'هذه فاتورة محفوظة للعرض فقط. اضغط «تعديل» أولاً لتغييرها.';
            $this->dispatch('toast', type: 'error', message: $this->errorMessage);

            return;
        }

        try {
            $this->authorize($this->currentOrderId ? 'sales_invoices.edit' : 'sales_invoices.create');
            // A new invoice needs a branch where the user works (data scope «own» or «full»).
            if (! $this->currentOrderId && ! DataScope::unrestricted(auth()->user())
                && ! in_array((int) $this->selectedBranchId, $this->dataScope()->creatableBranchIds(auth()->user(), 'sales'), true)) {
                $this->errorMessage = DataScope::refusal('sales');
                $this->dispatch('toast', type: 'error', message: $this->errorMessage);

                return;
            }
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->errorMessage = 'لا تملك صلاحية حفظ أو تعديل فاتورة المبيعات.';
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

        $customer = null;

        if ($this->selectedCustomerId) {
            $customer = Party::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('type', ['customer', 'supplier', 'both'])
                ->where('is_active', true)
                ->find($this->selectedCustomerId);

            if (!$customer) {
                $this->errorMessage = 'الزبون المحدد غير صالح.';
                $this->dispatch('toast', type: 'error', message: $this->errorMessage);
                return;
            }
        }

        if (! $customer) {
            $this->errorMessage = 'لا يمكن حفظ فاتورة المبيعات بدون اسم الزبون.';
            $this->dispatch('toast', type: 'error', message: $this->errorMessage);

            return;
        }

        if ($openSettlementModal && !$customer) {
            $this->errorMessage = 'اختر زبوناً للفاتورة قبل تسجيل سند القبض.';
            $this->dispatch('toast', type: 'error', message: $this->errorMessage);
            return;
        }

        $totals = $this->calculateTotals();
        $paidAmount = round(max(0, (float) $this->paidAmount), 2);
        if (! is_finite($paidAmount)) {
            $this->errorMessage = 'أدخل مبلغ دفع صالحاً.';
            $this->dispatch('toast', type: 'error', message: $this->errorMessage);

            return;
        }

        $wasEditingInvoice = $this->currentOrderId !== null;
        if ($this->asksAboutReceipts($this->currentOrderId, $customer, $shouldPrint ? 'print' : ($openSettlementModal ? 'settle' : 'save'))) {
            return;
        }

        try {
            $order = DB::transaction(function () use ($tenantId, $customer, $totals, $paidAmount, $wasEditingInvoice) {
                $oldCustomerId = null;
                $oldOutstandingBalance = 0.0;
                $isPosOrder = false;
                $deliveryFee = 0.0;
                $receiptAmount = 0.0;

                if ($this->currentOrderId) {
                    $order = Order::query()
                        ->where('tenant_id', $tenantId)
                        ->whereKey($this->currentOrderId)
                        ->lockForUpdate()
                        ->first();

                    if (!$order) {
                        throw new \RuntimeException('الفاتورة المطلوب تعديلها غير موجودة.');
                    }
                    if (! $this->mayChangeInvoice($order)) {
                        throw new \DomainException(DataScope::refusal('sales'));
                    }

                    $isPosOrder = $order->type === 'pos';
                    if (! in_array($order->type, ['wholesale', 'pos'], true) || ($isPosOrder && ! $order->customer_id)) {
                        throw new \DomainException('لا يمكن تعديل هذا النوع من الفواتير من شاشة المبيعات.');
                    }

                    if ($isPosOrder) {
                        if (config('branch-sync.mode') === 'edge' || app(\App\Services\DesktopPosConnection::class)->enabled()) {
                            throw new \DomainException('عدّل فاتورة نقطة البيع من جهاز نقطة البيع المرتبط بها.');
                        }

                        if ((int) $this->selectedBranchId !== (int) $order->branch_id || $this->invoiceNumber !== $order->invoice_number) {
                            throw new \DomainException('لا يمكن تغيير فرع فاتورة نقطة البيع أو رقمها، حفاظاً على ارتباط الشيفت وسند القبض.');
                        }

                        $deliveryFee = max(0, (float) $order->delivery_fee);
                        $receipts = Payment::query()
                            ->where('tenant_id', $tenantId)
                            ->where('order_id', $order->id)
                            ->where('type', 'receipt')
                            ->lockForUpdate()
                            ->get();
                        $receiptAmount = (float) $receipts->sum(fn (Payment $payment): float => (float) $payment->amount);
                        $voucherShiftIds = $receipts->pluck('shift_id')->filter()->unique()->values();
                        $voucherShiftId = $voucherShiftIds->first();
                        if ($voucherShiftId !== null && (int) $order->shift_id !== (int) $voucherShiftId) {
                            $order->shift_id = (int) $voucherShiftId;
                        }

                        app(\App\Services\BranchStockAllocator::class)->restore($order);
                    } else {
                        // The edited invoice gives back what it took before taking its new quantities.
                        app(\App\Services\BranchStockAllocator::class)->reverseRecorded($order);
                    }

                    $oldCustomerId = $order->customer_id ? (int) $order->customer_id : null;
                    $oldReceiptAmount = $isPosOrder ? $receiptAmount : (float) Payment::query()
                        ->where('tenant_id', $tenantId)->where('order_id', $order->id)->where('type', 'receipt')->sum('amount');
                    $oldOutstandingBalance = max(0, abs((float) $order->total) - (float) $order->delivery_fee) - $oldReceiptAmount;
                    $deletesReceipts = $this->deleteReceiptsOfPreviousCustomer === true;
                    if ($deletesReceipts) {
                        $this->settleInvoiceReceipts($order, null);
                        $receiptAmount = 0.0;
                    }

                    $effectivePaidAmount = $deletesReceipts ? min((float) $totals['total'], $deliveryFee) : ($isPosOrder
                        ? min((float) $totals['total'], $receiptAmount + $deliveryFee)
                        : ($oldReceiptAmount > 0
                            ? min((float) $totals['total'], $oldReceiptAmount)
                            : min((float) $order->total, (float) $order->paid_amount)));

                    $order->update([
                        'branch_id' => $isPosOrder ? $order->branch_id : $this->selectedBranchId,
                        'customer_id' => $customer?->id,
                        'customer_name' => $customer?->name ?? 'زبون نقدي',
                        'customer_phone' => $customer?->phone,
                        'customer_address' => $customer?->address,
                        'invoice_number' => $isPosOrder ? $order->invoice_number : $this->invoiceNumber,
                        'invoice_date' => $this->invoiceDate,
                        'type' => $isPosOrder ? 'pos' : 'wholesale',
                        'source' => $isPosOrder ? 'pos' : $order->source,
                        'shift_id' => $isPosOrder ? $voucherShiftId : $order->shift_id,
                        'sale_kind' => $isPosOrder ? $order->sale_kind : 'retail',
                        'status' => 'completed',
                        'subtotal' => $totals['subtotal'],
                        'tax_amount' => $isPosOrder ? 0 : $totals['tax'],
                        'tax_percent' => $isPosOrder ? 0 : $this->chargedTaxPercent(),
                        'discount_type' => $isPosOrder ? $order->discount_type : 'fixed',
                        'discount_rate' => $isPosOrder ? $order->discount_rate : 0,
                        'discount' => $totals['discount'],
                        'total' => $totals['total'],
                        'total_cost' => $totals['total_cost'],
                        'total_profit' => $totals['profit'],
                        'delivery_fee' => $isPosOrder ? $deliveryFee : 0,
                        'delivery_party_id' => $isPosOrder ? $order->delivery_party_id : null,
                        'paid_amount' => $effectivePaidAmount,
                        'payment_status' => $effectivePaidAmount >= $totals['total'] ? 'paid' : ($effectivePaidAmount > 0 ? 'partial' : 'unpaid'),
                        'notes' => $this->notes ?: null,
                    ]);

                    $order->items()->delete();
                } else {
                    if ($this->restoringOrderId) {
                        // The restored invoice takes back its own number once its deleted original is gone.
                        $deleted = Order::onlyTrashed()->where('tenant_id', $tenantId)->whereKey($this->restoringOrderId)->first();
                        if (! $deleted) {
                            throw new \DomainException('الفاتورة المحذوفة استُرجعت من قبل أو لم تعد في سلة المحذوفات.');
                        }
                        app(\App\Services\DeletedInvoiceBin::class)->forgetRestored('sale', (int) $tenantId, (int) $deleted->id);
                        $this->invoiceNumber = (string) $deleted->invoice_number;
                    } else {
                        $this->invoiceNumber = \App\Services\SalesInvoiceNumber::next((int) $tenantId, (int) $this->selectedBranchId);
                    }
                    $order = Order::query()->create([
                        'tenant_id' => $tenantId,
                        'branch_id' => $this->selectedBranchId,
                        'shift_id' => null,
                        'created_by' => auth()->id(),
                        'customer_id' => $customer?->id,
                        'customer_name' => $customer?->name ?? 'زبون نقدي',
                        'customer_phone' => $customer?->phone,
                        'customer_address' => $customer?->address,
                        'invoice_number' => $this->invoiceNumber,
                        'invoice_date' => $this->invoiceDate,
                        'type' => 'wholesale',
                        'source' => 'web',
                        'sale_kind' => 'retail',
                        'status' => 'completed',
                        'subtotal' => $totals['subtotal'],
                        'tax_amount' => $totals['tax'],
                        'tax_percent' => $this->chargedTaxPercent(),
                        'discount_type' => 'fixed',
                        'discount_rate' => 0,
                        'discount' => $totals['discount'],
                        'total' => $totals['total'],
                        'total_cost' => $totals['total_cost'],
                        'total_profit' => $totals['profit'],
                        'paid_amount' => min($paidAmount, (float) $totals['total']),
                        'payment_status' => $paidAmount >= $totals['total'] && $totals['total'] > 0 ? 'paid' : ($paidAmount > 0 ? 'partial' : 'unpaid'),
                        'notes' => $this->notes ?: null,
                    ]);
                }

                foreach ($this->cart as $item) {
                    $quantity = (float) ($item['quantity'] ?? 0);
                    $bonus = round(max(0, (float) ($item['bonus'] ?? 0)), 2);
                    $price = (float) ($item['price'] ?? 0);
                    $lineDiscount = (float) ($item['discount'] ?? 0);
                    $cost = (float) ($item['cost'] ?? 0);

                    $lineTotal = isset($item['total_override'])
                        ? max(0, (float) $item['total_override'])
                        : max(0, ($price * $quantity) - $lineDiscount);

                    OrderItem::query()->create([
                        'tenant_id' => $tenantId,
                        'order_id' => $order->id,
                        'product_id' => (int) $item['id'],
                        'quantity' => $quantity,
                        'bonus_quantity' => $bonus,
                        'unit_price' => $price,
                        'total_price' => $lineTotal,
                        'cost_price' => $cost,
                        'discount' => $lineDiscount,
                        'total_cost' => $cost * ($quantity + $bonus),
                        'is_gift' => $isPosOrder && ! empty($item['is_gift']),
                        'offer_id' => $isPosOrder ? ($item['offer_id'] ?? null) : null,
                        'offer_quantity' => $isPosOrder ? ($item['offer_quantity'] ?? null) : null,
                        'offer_price' => $isPosOrder ? ($item['offer_price'] ?? null) : null,
                        'normal_subtotal' => $isPosOrder ? (float) ($item['normal_subtotal'] ?? $lineTotal) : $lineTotal,
                        'promotion_savings' => $isPosOrder ? (float) ($item['promotion_savings'] ?? 0) : 0,
                    ]);
                }

                // Every sales invoice takes its quantities from the branch stock, like the POS and wholesale screens.
                $saleQuantities = [];
                foreach ($this->cart as $item) {
                    $productId = (int) ($item['id'] ?? 0);
                    $quantity = max(0, (float) ($item['quantity'] ?? 0)) + max(0, (float) ($item['bonus'] ?? 0));
                    if ($productId > 0 && $quantity > 0) {
                        $saleQuantities[$productId] = ($saleQuantities[$productId] ?? 0) + $quantity;
                    }
                }

                app(\App\Services\BranchStockAllocator::class)->deductMany(
                    $order,
                    $saleQuantities,
                    TenantSetting::getBool((int) $tenantId, 'unified_stock'),
                    TenantSetting::getBool((int) $tenantId, 'allow_negative_stock'),
                );

                if (! $this->currentOrderId && $paidAmount > 0) {
                    Payment::query()->create([
                        'tenant_id' => $tenantId,
                        'branch_id' => $this->selectedBranchId,
                        'shift_id' => null,
                        'created_by' => auth()->id(),
                        'party_id' => $customer?->id,
                        'type' => 'receipt',
                        'voucher_number' => \App\Services\DocumentNumber::voucher((int) $tenantId, 'receipt'),
                        'amount' => $paidAmount,
                        'payment_method' => $this->paymentMethod,
                        'order_id' => $order->id,
                        'notes' => 'دفعة على الفاتورة رقم: '.$order->invoice_number,
                        'payment_date' => $this->settlementPaymentDate($this->invoiceDate ?: now()->format('Y-m-d')),
                    ]);
                }

                // Payments on an invoice belong to the invoice's customer, also after the customer is changed,
                // so both customers' statements stay right.
                if ($customer) {
                    Payment::query()->where('tenant_id', $tenantId)->where('order_id', $order->id)
                        ->where(fn ($query) => $query->whereNull('party_id')->orWhere('party_id', '!=', $customer->id))
                        ->update(['party_id' => $customer->id]);
                }

                $newReceiptAmount = (float) Payment::query()
                    ->where('tenant_id', $tenantId)
                    ->where('order_id', $order->id)
                    ->where('type', 'receipt')
                    ->sum('amount');
                $newOutstandingBalance = max(0, abs((float) $order->total) - (float) $order->delivery_fee) - $newReceiptAmount;

                if ($wasEditingInvoice && $oldCustomerId !== (int) ($customer?->id ?? 0)) {
                    if ($oldCustomerId) {
                        $oldCustomer = Party::query()
                            ->where('tenant_id', $tenantId)
                            ->lockForUpdate()
                            ->find($oldCustomerId);

                        if ($oldCustomer) {
                            app(\App\Services\PartyBalance::class)->applySale($oldCustomer, -($oldOutstandingBalance));
                        }
                    }

                    if ($customer) {
                        $newCustomer = Party::query()
                            ->where('tenant_id', $tenantId)
                            ->lockForUpdate()
                            ->find($customer->id);

                        if ($newCustomer) {
                            app(\App\Services\PartyBalance::class)->applySale($newCustomer, $newOutstandingBalance);
                        }
                    }
                } elseif ($customer) {
                    $lockedCustomer = Party::query()
                        ->where('tenant_id', $tenantId)
                        ->lockForUpdate()
                        ->find($customer->id);

                    if ($lockedCustomer) {
                        $balanceChange = $wasEditingInvoice
                            ? $newOutstandingBalance - $oldOutstandingBalance
                            : $newOutstandingBalance;
                        app(\App\Services\PartyBalance::class)->applySale($lockedCustomer, $balanceChange);
                    }
                }

                return $order->fresh(['items.product']);
            });

            $this->currentOrderId = $order->id;
            $this->currentOrderType = $order->type;
            $this->posDeliveryFee = $order->type === 'pos' ? (float) $order->delivery_fee : 0.0;
            $this->savedPaidAmount = (float) $order->paid_amount;
            $this->voucherPaidAmount = $order->type === 'pos'
                ? (float) Payment::query()->where('tenant_id', $tenantId)->where('order_id', $order->id)->where('type', 'receipt')->sum('amount')
                : 0.0;
            $this->posShiftId = $order->type === 'pos'
                ? (int) (Payment::query()->where('tenant_id', $tenantId)->where('order_id', $order->id)->where('type', 'receipt')->whereNotNull('shift_id')->orderBy('id')->value('shift_id') ?? 0) ?: null
                : null;
            $this->invoiceNumber = $order->invoice_number;
            $this->lastSavedOrderId = $order->id;
            $this->lastSavedCustomerId = $order->customer_id;
            $this->lastSavedInvoiceNumber = $order->invoice_number;
            $this->lastSavedReceiptAmount = max(
                0,
                (float) $order->total - ($order->type === 'pos' ? (float) $order->delivery_fee : 0) - (float) Payment::query()
                    ->where('tenant_id', $tenantId)
                    ->where('order_id', $order->id)
                    ->where('type', 'receipt')
                    ->sum('amount')
            );

            $this->successMessage = $this->currentOrderId
                ? 'تم حفظ الفاتورة بنجاح.'
                : 'تم حفظ الفاتورة بنجاح.';

            if ($this->customerOrderId && ! $wasEditingInvoice) {
                app(\App\Services\CustomerOrderBook::class)->recordInvoice((int) $this->tenantId(), (int) $this->customerOrderId, $order);
                $this->customerOrderId = null;
            }

            if ($shouldPrint) {
                $this->dispatchPrint($order, $totals);
            }

            if ($openSettlementModal) {
                $this->loadOrder($order);
                $this->openSettlementModal();
                $this->successMessage = $wasEditingInvoice
                    ? 'تم تعديل فاتورة المبيعات. أدخل مبلغ سند القبض.'
                    : 'تم حفظ الفاتورة. أدخل مبلغ سند القبض.';

                return;
            }

            $this->startNewInvoice(false);
            $this->successMessage = $wasEditingInvoice ? 'تم تعديل فاتورة المبيعات بنجاح وفتح فاتورة جديدة.' : 'تم حفظ الفاتورة بنجاح وفتح فاتورة جديدة.';
            $this->dispatch('toast', type: 'success', message: $wasEditingInvoice ? 'تم تعديل فاتورة المبيعات بنجاح.' : 'تم حفظ فاتورة المبيعات بنجاح.');

        } catch (\Throwable $e) {
            report($e);
            // Stock and editing rules explain themselves, e.g. «المخزون غير كافٍ لإتمام البيع».
            $this->errorMessage = $e instanceof \DomainException
                ? $e->getMessage()
                : 'تعذر حفظ الفاتورة. تأكد من البيانات وحاول مرة أخرى.';
            $this->dispatch('toast', type: 'error', message: $this->errorMessage);
        }
    }

    /**
     * «حفظ وتسديد» asks for the receipt first. The invoice and its receipt are saved together
     * from the receipt window; «إلغاء» goes back to the invoice without saving anything.
     */
    public function openSaveAndSettle(): void
    {
        $this->errorMessage = null;
        $problem = match (true) {
            $this->currentOrderId && ! $this->invoiceEditMode => 'هذه فاتورة محفوظة للعرض فقط. اضغط «تعديل» أولاً لتغييرها.',
            ! auth()->user()?->can('accounting.receipt.create') => 'لا تملك صلاحية إنشاء سند قبض.',
            ! $this->selectedCustomerId => 'اختر زبوناً للفاتورة قبل تسجيل سند القبض.',
            $this->cart === [] => 'أضف صنفاً واحداً على الأقل قبل الحفظ.',
            default => null,
        };
        if ($problem !== null) {
            $this->errorMessage = $problem;
            $this->dispatch('toast', type: 'error', message: $problem);

            return;
        }

        $totals = $this->calculateTotals();
        $receipts = $this->currentOrderId
            ? (float) Payment::query()->where('tenant_id', $this->tenantId())->where('order_id', $this->currentOrderId)->where('type', 'receipt')->sum('amount')
            : 0.0;
        $deliveryFee = $this->currentOrderType === 'pos' ? max(0, $this->posDeliveryFee) : 0.0;
        $this->settlementAmount = (string) max(0, round((float) $totals['total'] - $deliveryFee - $receipts, 2));
        $this->settlementMethod = 'cash';
        $this->settlementDate = $this->invoiceDate ?: now()->format('Y-m-d');
        $this->settlementNotes = '';
        $this->editingSettlementId = null;
        $this->settlementStaysOnInvoice = false;
        $this->settlementSavesInvoice = true;
        $this->resetValidation(['settlementAmount', 'settlementNotes', 'settlementMethod', 'settlementDate']);
        $this->showSettlementModal = true;
    }

    private function openSettlementModal(): void
    {
        if (!$this->currentOrderId || !$this->selectedCustomerId) {
            $this->errorMessage = 'تعذر فتح سند القبض بدون زبون مرتبط بالفاتورة.';
            return;
        }

        $order = Order::query()->where('tenant_id', $this->tenantId())->findOrFail($this->currentOrderId);
        $receiptsTotal = (float) Payment::query()
            ->where('tenant_id', $this->tenantId())
            ->where('order_id', $order->id)
            ->where('type', 'receipt')
            ->sum('amount');

        $this->settlementAmount = (string) max(0, (float) $order->total - (float) $order->delivery_fee - $receiptsTotal);
        $this->settlementMethod = 'cash';
        $this->settlementDate = ($order->invoice_date ?? now())->format('Y-m-d');
        $this->settlementNotes = '';
        $this->editingSettlementId = null;
        $this->settlementStaysOnInvoice = false;
        $this->resetValidation(['settlementNotes', 'settlementDate']);
        $this->showSettlementModal = true;
    }

    /**
     * Opens the receipt vouchers of the saved invoice: a new one, or one of its linked receipts to edit.
     */
    public function openInvoiceReceipt(?int $paymentId = null): void
    {
        $this->authorize($paymentId ? 'accounting.receipt.edit' : 'accounting.receipt.create');

        $tenantId = $this->tenantId();
        $order = $this->currentOrderId
            ? Order::query()->where('tenant_id', $tenantId)->find($this->currentOrderId)
            : null;
        if (! $order || ! $order->customer_id || $order->type === 'return') {
            $this->errorMessage = 'افتح فاتورة محفوظة مرتبطة بزبون لإضافة سند قبض لها.';
            $this->dispatch('toast', type: 'error', message: $this->errorMessage);

            return;
        }
        if (! $this->mayChangeInvoice($order)) {
            $this->errorMessage = DataScope::refusal('sales');
            $this->dispatch('toast', type: 'error', message: $this->errorMessage);

            return;
        }

        $receipts = (float) Payment::query()->where('tenant_id', $tenantId)->where('order_id', $order->id)->where('type', 'receipt')->sum('amount');
        $this->editingSettlementId = null;
        $this->settlementAmount = (string) max(0, round((float) $order->total - (float) $order->delivery_fee - $receipts, 2));
        $this->settlementMethod = 'cash';
        $this->settlementDate = ($order->invoice_date ?? now())->format('Y-m-d');
        $this->settlementNotes = '';

        if ($paymentId) {
            $payment = Payment::query()->where('tenant_id', $tenantId)->where('order_id', $order->id)->where('type', 'receipt')->findOrFail($paymentId);
            $this->editingSettlementId = $payment->id;
            $this->settlementAmount = number_format((float) $payment->amount, 2, '.', '');
            $this->settlementMethod = $payment->payment_method ?: 'cash';
            $this->settlementDate = ($payment->payment_date ?? now())->format('Y-m-d');
            $this->settlementNotes = (string) $payment->notes;
        }

        $this->settlementStaysOnInvoice = true;
        $this->resetValidation(['settlementAmount', 'settlementNotes', 'settlementMethod', 'settlementDate']);
        $this->showSettlementModal = true;
    }

    /**
     * The receipt keeps its time when its day is not changed; a new receipt dated today keeps the current time.
     */
    private function settlementPaymentDate(string $date, ?\Carbon\CarbonInterface $current = null): \Carbon\CarbonInterface
    {
        $chosen = \Illuminate\Support\Facades\Date::parse($date);

        return match (true) {
            $current !== null && $current->isSameDay($chosen) => $current,
            $chosen->isToday() => now(),
            default => $chosen->startOfDay(),
        };
    }

    public function saveSettlementVoucher(): void
    {
        if (app(\App\Services\DeviceRecords::class)->enabled()) {
            // Nothing saved from this page on a device would reach the server, so it only shows the device's invoices.
            $this->errorMessage = 'هذه القائمة للعرض على الجهاز. احفظ البيع من نقطة البيع، أو افتح فواتير المبيعات من النظام المركزي.';
            $this->dispatch('toast', type: 'error', message: $this->errorMessage);

            return;
        }

        $this->authorize($this->editingSettlementId ? 'accounting.receipt.edit' : 'accounting.receipt.create');

        $validated = $this->validate([
            'settlementAmount' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999999'],
            'settlementNotes' => ['nullable', 'string', 'max:5000'],
            'settlementMethod' => ['required', 'in:cash,card,bank_transfer,cheque'],
            'settlementDate' => ['required', 'date'],
        ]);

        if ($this->settlementSavesInvoice) {
            // «حفظ وتسديد»: save the invoice now, then its receipt with what was typed in the window.
            $entered = [$this->settlementAmount, $this->settlementMethod, $this->settlementNotes, $this->settlementDate];
            $this->settlementSavesInvoice = false;
            $this->saveInvoice(false, true);
            if ($this->errorMessage !== null || ! $this->currentOrderId || $this->showReceiptCustomerModal) {
                // The invoice could not be saved: back to it, with the reason shown.
                $this->showSettlementModal = false;

                return;
            }
            [$this->settlementAmount, $this->settlementMethod, $this->settlementNotes, $this->settlementDate] = $entered;
        }

        $tenantId = $this->tenantId();
        abort_unless($tenantId && $this->currentOrderId, 404);

        DB::transaction(function () use ($tenantId, $validated): void {
            $order = Order::query()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($this->currentOrderId);
            abort_unless($this->mayChangeInvoice($order), 403, DataScope::refusal('sales'));
            abort_unless($order->customer_id, 422);

            $customer = Party::query()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($order->customer_id);
            $amount = round((float) $validated['settlementAmount'], 2);

            if ($this->editingSettlementId) {
                $payment = Payment::query()->where('tenant_id', $tenantId)->where('order_id', $order->id)->where('type', 'receipt')
                    ->lockForUpdate()->findOrFail($this->editingSettlementId);
                $oldAmount = (float) $payment->amount;
                $payment->update([
                    'amount' => $amount,
                    'payment_method' => $validated['settlementMethod'],
                    'notes' => trim($validated['settlementNotes'] ?? '') !== ''
                        ? trim($validated['settlementNotes'])
                        : 'سند قبض مرتبط بفاتورة المبيعات '.$order->invoice_number,
                    'payment_date' => $this->settlementPaymentDate($validated['settlementDate'], $payment->payment_date),
                ]);
                // Only the difference moves the customer's balance.
                $balanceChange = $amount - $oldAmount;
            } else {
                Payment::query()->create([
                    'tenant_id' => $tenantId,
                    'branch_id' => $order->branch_id,
                    'shift_id' => $order->shift_id,
                    'created_by' => auth()->id(),
                    'party_id' => $customer->id,
                    'type' => 'receipt',
                    'voucher_number' => \App\Services\DocumentNumber::voucher((int) $tenantId, 'receipt'),
                    'amount' => $amount,
                    'payment_method' => $validated['settlementMethod'],
                    'order_id' => $order->id,
                    'notes' => trim($validated['settlementNotes'] ?? '') !== ''
                        ? trim($validated['settlementNotes'])
                        : 'سند قبض مرتبط بفاتورة المبيعات '.$order->invoice_number,
                    'payment_date' => $this->settlementPaymentDate($validated['settlementDate']),
                ]);
                $balanceChange = $amount;
            }

            $receiptsTotal = (float) Payment::query()
                ->where('tenant_id', $tenantId)
                ->where('order_id', $order->id)
                ->where('type', 'receipt')
                ->sum('amount');
            $paidAmount = min((float) $order->total, $receiptsTotal + (float) $order->delivery_fee);
            $order->update([
                'paid_amount' => $paidAmount,
                'payment_status' => $paidAmount >= (float) $order->total ? 'paid' : ($paidAmount > 0 ? 'partial' : 'unpaid'),
            ]);

            if (abs($balanceChange) >= 0.005) {
                app(\App\Services\PartyBalance::class)->applySale($customer, -$balanceChange);
            }
        });

        $wasEditing = $this->editingSettlementId !== null;
        if ($this->settlementStaysOnInvoice) {
            // Back to the same invoice, with its updated payments.
            $this->settlementStaysOnInvoice = false;
            $this->editingSettlementId = null;
            $this->showSettlementModal = false;
            $order = Order::query()->where('tenant_id', $this->tenantId())->with('items.product')->find($this->currentOrderId);
            if ($order) {
                $this->loadOrder($order);
            }
        } else {
            $this->showSettlementModal = false;
            $this->startNewInvoice(false);
        }
        $this->dispatch('toast', type: 'success', message: $wasEditing ? 'تم تعديل سند القبض المرتبط بالفاتورة.' : 'تم حفظ سند القبض وربطه بفاتورة المبيعات.');
    }

    /** The settlement voucher only opens right after saving, so closing it moves on to a new invoice too. */
    public function updatedShowSettlementModal(bool $isOpen): void
    {
        if ($isOpen) {
            return;
        }

        $this->editingSettlementId = null;
        if ($this->settlementSavesInvoice) {
            // Cancelled before anything was saved: stay on the invoice as it is.
            $this->settlementSavesInvoice = false;

            return;
        }
        if ($this->settlementStaysOnInvoice) {
            $this->settlementStaysOnInvoice = false;

            return;
        }

        $this->startNewInvoice(false);
    }

    public function saveAndPrint(): void
    {
        if ($this->currentOrderId && ! $this->invoiceEditMode) {
            $this->printCurrentInvoice();

            return;
        }

        $this->saveInvoice(true);
    }

    /*
    |--------------------------------------------------------------------------
    | البحث عن الفاتورة والتنقل
    |--------------------------------------------------------------------------
    */

    public function toggleInvoiceSearch(): void
    {
        $this->showInvoiceSearch = !$this->showInvoiceSearch;

        if ($this->showInvoiceSearch) {
            $this->dispatch('focus-invoice-search');
        }
    }

    /** The deleted invoice carrying the number searched for, when no saved invoice carries it. */
    private function deletedInvoiceMatch(string $search): ?Order
    {
        if ($search === '' || ! $this->tenantId()) {
            return null;
        }
        $matches = Order::withTrashed()
            ->where('tenant_id', $this->tenantId())
            ->where('status', 'completed')
            ->where(fn ($query) => $query->where('type', 'wholesale')
                ->orWhere(fn ($pos) => $pos->where('type', 'pos')->whereNotNull('customer_id')))
            ->tap(fn ($query) => $this->visibleInvoices($query))
            ->whereInvoiceNumber($search)
            ->get(['id', 'type', 'invoice_number', 'deleted_at']);

        return $matches->contains(fn (Order $order): bool => ! $order->trashed()) ? null : $matches->first();
    }

    public function searchInvoice(): void
    {
        $search = trim(strtr(trim($this->searchInvoiceQuery), array_combine(mb_str_split('٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹'), str_split('01234567890123456789'))));
        $tenantId = $this->tenantId();

        if ($search === '' || !$tenantId) {
            return;
        }

        if ($deletedInvoice = $this->deletedInvoiceMatch($search)) {
            $this->errorMessage = 'الفاتورة '.$deletedInvoice->invoice_number.' محذوفة.';
            return;
        }

        $order = Order::query()
            ->where('tenant_id', $tenantId)
            ->where(function ($query): void {
                $query->where('type', 'wholesale')
                    ->orWhere(fn ($pos) => $pos->where('type', 'pos')->whereNotNull('customer_id')->where('status', 'completed'));
            })
            ->where('status', 'completed')
            ->tap(fn ($query) => $this->visibleInvoices($query))
            ->where(function ($query) use ($search) {
                $query->whereInvoiceNumber($search, partial: true)
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('customer_phone', 'like', "%{$search}%");

                if (is_numeric($search)) {
                    $query->orWhere('id', (int) $search);
                }
            })
            ->orderByRaw('CASE WHEN invoice_number = ? THEN 0 ELSE 1 END', [strtoupper(ScannedCode::documentNumber($search))])
            ->orderByDesc('invoice_date')
            ->orderByDesc('id')
            ->first();

        if (!$order) {
            $this->errorMessage = 'لم يتم العثور على فاتورة مبيعات مطابقة.';
            return;
        }

        $this->loadOrder($order);
        $this->searchInvoiceQuery = '';
        $this->showInvoiceSearch = false;
    }

    public function openInvoiceFromSearch(int $orderId): void
    {
        $order = Order::query()
            ->where('tenant_id', $this->tenantId())
            ->tap(fn ($query) => $this->visibleInvoices($query))
            ->where(function ($query): void {
                $query->where('type', 'wholesale')
                    ->orWhere(fn ($pos) => $pos->where('type', 'pos')->whereNotNull('customer_id')->where('status', 'completed'));
            })
            ->where('status', 'completed')
            ->find($orderId);

        if (! $order) {
            $this->errorMessage = 'الفاتورة غير موجودة أو ليست ضمن نطاقك.';
            return;
        }

        $this->loadOrder($order);
        if ($this->currentOrderId === $order->id) {
            $this->showInvoiceSearch = false;
        }
    }

    public function loadOrder(Order $order): void
    {
        $tenantId = $this->tenantId();

        if (!$tenantId || (int) $order->tenant_id !== $tenantId) {
            $this->errorMessage = 'لا يمكنك تحميل هذه الفاتورة.';
            return;
        }

        if (! $this->dataScope()->canView(auth()->user(), 'sales', $order->branch_id, $order->created_by)) {
            $this->errorMessage = DataScope::refusal('sales');
            return;
        }

        if (! in_array($order->type, ['wholesale', 'pos'], true) || ($order->type === 'pos' && ! $order->customer_id)) {
            $this->errorMessage = 'هذه الفاتورة ليست فاتورة مبيعات مرتبطة بزبون.';
            return;
        }

        if ($order->type === 'pos' && $order->status !== 'completed') {
            $this->errorMessage = 'لا يمكن تحميل فاتورة نقطة بيع غير مكتملة.';
            return;
        }

        $order->load('items.product');

        $this->currentOrderId = $order->id;
        $this->currentOrderType = $order->type;
        $this->invoiceEditMode = false;
        $this->invoiceNumber = $order->invoice_number;
        $this->invoiceDate = $order->invoice_date?->format('Y-m-d') ?? $order->created_at?->format('Y-m-d') ?? now()->format('Y-m-d');
        $this->selectedBranchId = $order->branch_id;
        $this->selectedCustomerId = $order->customer_id;
        $this->posDeliveryFee = $order->type === 'pos' ? (float) $order->delivery_fee : 0.0;
        $linkedReceipts = Payment::query()
            ->where('tenant_id', $tenantId)
            ->where('order_id', $order->id)
            ->where('type', 'receipt')
            ->orderBy('id')
            ->get();
        $this->voucherPaidAmount = (float) $linkedReceipts->sum(fn (Payment $payment): float => (float) $payment->amount);
        $this->posShiftId = (int) ($linkedReceipts->first(fn (Payment $payment): bool => $payment->shift_id !== null)?->shift_id ?? 0) ?: null;
        $this->savedPaidAmount = $this->voucherPaidAmount > 0
            ? min((float) $order->total, $this->voucherPaidAmount + ($order->type === 'pos' ? $this->posDeliveryFee : 0))
            : (float) $order->paid_amount;
        $this->paidAmount = $this->savedPaidAmount;
        $this->customerSearch = $order->customer_name ?: '';
        $this->discount = (float) ($order->discount ?? 0);
        $this->taxPercent = $order->type === 'pos' ? 0.0 : max(0, (float) ($order->tax_percent ?? 16));
        $this->taxable = $order->type !== 'pos';
        $this->notes = $order->notes ?? '';
        $this->showNotesModal = false;

        $this->cart = $this->cartFromOrder($order);
        $this->replacingCartKey = null;
        $this->replacementSearch = '';

        $this->selectedProductId = null;
        $this->selectedProductName = '';
        $this->selectedPrice = 0;
        $this->selectedCost = 0;
        $this->selectedStock = 0;
        $this->selectedQuantity = 1;
        $this->selectedDiscount = 0.0;
        $this->selectedBonus = 0.0;
        $this->productLookup = '';
        $this->rowSearch = '';
        $this->successMessage = $order->type === 'pos'
            ? "تم تحميل فاتورة نقطة البيع {$order->invoice_number}، والتحصيل والشيفت مرتبطان بسند القبض."
            : "تم تحميل الفاتورة {$order->invoice_number}.";
        $this->errorMessage = null;
    }

    /** The invoice lines of a saved or deleted order as cart rows. @return array<string, array<string, mixed>> */
    private function cartFromOrder(Order $order): array
    {
        $cart = [];

        foreach ($order->items as $item) {
            $key = $item->product_id . '-' . Str::uuid()->toString();

            $cart[$key] = [
                'id' => (int) $item->product_id,
                'name' => $item->product?->name ?? 'مادة محذوفة',
                'price' => (float) $item->unit_price,
                'cost' => (float) $item->cost_price,
                'quantity' => (float) $item->quantity,
                'discount' => (float) $item->discount,
                'bonus' => (float) ($item->bonus_quantity ?? 0),
                'stock' => 0,
                'is_gift' => (bool) $item->is_gift,
                'offer_id' => $item->offer_id,
                'offer_quantity' => $item->offer_quantity,
                'offer_price' => $item->offer_price,
                'normal_subtotal' => (float) $item->normal_subtotal,
                'promotion_savings' => (float) $item->promotion_savings,
            ];

            $calculatedLineTotal = max(0, ((float) $item->unit_price * (float) $item->quantity) - (float) $item->discount);
            if (abs($calculatedLineTotal - (float) $item->total_price) >= 0.005) {
                $cart[$key]['total_override'] = (float) $item->total_price;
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

        $query = Order::query()
            ->where('tenant_id', $tenantId)
            ->where(fn ($query) => $query->where('type', 'wholesale')->orWhere(fn ($pos) => $pos->where('type', 'pos')->whereNotNull('customer_id')->where('status', 'completed')))
            ->tap(fn ($query) => $this->visibleInvoices($query));

        if ($this->currentOrderId) {
            $query->where('id', '<', $this->currentOrderId);
        }

        $order = $query->orderByDesc('id')->first();

        if (!$order) {
            $this->errorMessage = 'لا توجد فاتورة مبيعات أقدم.';
            return;
        }

        $this->loadOrder($order);
    }

    public function nextInvoice(): void
    {
        $tenantId = $this->tenantId();

        if (!$tenantId || !$this->currentOrderId) {
            return;
        }

        $order = Order::query()
            ->where('tenant_id', $tenantId)
            ->where(fn ($query) => $query->where('type', 'wholesale')->orWhere(fn ($pos) => $pos->where('type', 'pos')->whereNotNull('customer_id')->where('status', 'completed')))
            ->tap(fn ($query) => $this->visibleInvoices($query))
            ->where('id', '>', $this->currentOrderId)
            ->orderBy('id')
            ->first();

        if (!$order) {
            $this->errorMessage = 'لا توجد فاتورة مبيعات أحدث.';
            return;
        }

        $this->loadOrder($order);
    }

    /*
    |--------------------------------------------------------------------------
    | طباعة
    |--------------------------------------------------------------------------
    */

    private function dispatchPrint(Order $order, array $totals, bool $thermal = false): void
    {
        $order->loadMissing('items.product');

        $customer = Party::query()
            ->where('tenant_id', $order->tenant_id)
            ->whereKey($order->customer_id)
            ->first();

        $items = [];

        foreach ($order->items as $item) {
            $items[] = [
                'name' => $item->product?->name ?? 'مادة غير محددة',
                'product_number' => (string) ($item->product?->product_number ?: $item->product_id),
                'quantity' => (float) $item->quantity,
                'bonus' => (float) ($item->bonus_quantity ?? 0),
                'price' => (float) $item->unit_price,
                'discount' => (float) $item->discount,
                'total' => (float) $item->total_price,
            ];
        }

        $this->dispatch(
            'print-sales-invoice',
            invoice: [
                'pdf_url' => route('tenant.sale-invoices.pdf', ['orderId' => $order->id] + ($thermal ? ['paper' => \App\Services\PrintPaper::thermalFor((int) $order->tenant_id)] : [])),
                'store_name' => $order->branch?->name ?: Tenant::query()->whereKey($order->tenant_id)->value('name') ?: 'المتجر',
                'number' => $order->invoice_number,
                'date' => $order->invoice_date?->format('Y-m-d') ?? $order->created_at?->format('Y-m-d H:i'),
                'customer' => $order->customer_name ?: 'زبون نقدي',
                'file_title' => \Illuminate\Support\Str::beforeLast(\App\Services\PdfFilename::forDocument($order->customer_name ?: $customer?->name, $order->invoice_number, 'زبون نقدي', 'فاتورة مبيعات'), '.pdf'),
                'phone' => $order->customer_phone,
                'notes' => $order->notes,
                'items' => $items,
                'subtotal' => $totals['subtotal'],
                'discount' => $totals['discount'],
                'tax' => $totals['tax'],
                'show_tax' => TenantSetting::getBool((int) $order->tenant_id, 'show_tax', true),
                'total' => $totals['total'],
                'paid' => (float) $order->paid_amount,
                'remaining' => round(max(0, (float) $order->total - (float) $order->paid_amount), 2),
                'account_balance' => $customer?->printedBalance(),
                'summary' => \App\Services\InvoiceBalanceSummary::forOrder($order),
            ]
        );
    }

    /** Prints the saved invoice; with $thermal on the small receipt roll, like a point-of-sale invoice. */
    public function printCurrentInvoice(bool $thermal = false): void
    {
        if (!$this->currentOrderId) {
            $this->errorMessage = 'احفظ الفاتورة أولاً قبل الطباعة.';
            return;
        }

        $tenantId = $this->tenantId();

        $order = Order::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($this->currentOrderId)
            ->tap(fn ($query) => $this->dataScope()->apply($query, auth()->user(), 'sales'))
            ->with('items.product')
            ->first();

        if (!$order) {
            $this->errorMessage = 'لم يتم العثور على الفاتورة.';
            return;
        }

        $totals = [
            'subtotal' => (float) $order->subtotal,
            'discount' => (float) $order->discount,
            'tax' => (float) $order->tax_amount,
            'total' => (float) $order->total,
        ];

        $this->dispatchPrint($order, $totals, $thermal);
    }

    protected function invoiceForQuote(): ?Order
    {
        $order = $this->currentOrderId && ! $this->invoiceEditMode
            ? Order::query()->where('tenant_id', $this->tenantId())->whereIn('type', ['wholesale', 'pos'])->find($this->currentOrderId) : null;

        return $order && $this->dataScope()->canView(auth()->user(), 'sales', $order->branch_id, $order->created_by) ? $order : null;
    }

    /** The last quotation's PDF, shared the way the invoice's is. */
    public function shareQuotePdf(): void
    {
        if (! $this->lastQuote) {
            return;
        }

        $this->dispatch(
            'share-invoice-pdf',
            url: route('tenant.sales-orders.pdf', ['orderId' => $this->lastQuote['id']]),
            filename: \App\Services\PdfFilename::forDocument($this->lastQuote['customer'], $this->lastQuote['reference'], 'زبون نقدي', 'عرض سعر'),
            message: 'مرفق عرض سعر رقم '.$this->lastQuote['reference']
        );
    }

    /**
     * Deletes the open sales invoice and gives its stock back. When it has receipt vouchers the user
     * is asked first: with $deleteReceipts they are deleted, without it they stay as standalone
     * vouchers of the customer, no longer linked to the invoice. The customer's balance follows.
     */
    public function deleteInvoice(?bool $deleteReceipts = null): void
    {
        $becomesQuote = $this->takeQuoteConversion($this->currentOrderId);
        $this->showDeleteReceiptsModal = false;

        try {
            $this->authorize('sales_invoices.delete');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->errorMessage = 'لا تملك صلاحية حذف فواتير المبيعات.';
            $this->dispatch('toast', type: 'error', message: $this->errorMessage);

            return;
        }

        $tenantId = $this->tenantId();
        if (! $tenantId || ! $this->currentOrderId) {
            $this->errorMessage = 'افتح فاتورة محفوظة أولاً لحذفها.';
            $this->dispatch('toast', type: 'error', message: $this->errorMessage);

            return;
        }

        if ($deleteReceipts === null && Payment::query()->where('tenant_id', $tenantId)->where('order_id', $this->currentOrderId)->exists()) {
            $this->showDeleteReceiptsModal = true;
            $this->invoiceBecomingQuoteId = $becomesQuote ? $this->currentOrderId : null;

            return;
        }

        try {
            $quote = null;
            $number = DB::transaction(function () use ($tenantId, $deleteReceipts, $becomesQuote, &$quote): string {
                $order = Order::query()->where('tenant_id', $tenantId)->whereKey($this->currentOrderId)
                    ->lockForUpdate()->first();
                if ($order && ! $this->mayChangeInvoice($order)) {
                    throw new \DomainException(DataScope::refusal('sales'));
                }

                if (! $order) {
                    throw new \DomainException('الفاتورة غير موجودة أو حُذفت من قبل.');
                }
                if (! in_array($order->type, ['wholesale', 'pos'], true)) {
                    throw new \DomainException('لا يمكن حذف هذا النوع من الفواتير من شاشة المبيعات.');
                }
                if ($order->returns()->withTrashed()->exists() || Order::query()->where('tenant_id', $tenantId)->where('original_order_id', $order->id)->exists()) {
                    throw new \DomainException('لا يمكن حذف فاتورة مرتبطة بمرتجعات.');
                }

                $linkedVouchers = Payment::query()->where('tenant_id', $tenantId)->where('order_id', $order->id)->lockForUpdate()->get();
                $linkedReceived = (float) $linkedVouchers->where('type', 'receipt')->sum(fn (Payment $payment): float => (float) $payment->amount)
                    - (float) $linkedVouchers->where('type', 'payment')->sum(fn (Payment $payment): float => (float) $payment->amount);

                $outstanding = $order->type === 'pos'
                    ? $this->reversePosInvoice($order)
                    : $this->reverseWholesaleInvoice($order, $linkedReceived);

                if ($deleteReceipts) {
                    $linkedVouchers->each(fn (Payment $payment) => $payment->delete());
                    if ($order->type === 'pos') {
                        Payment::query()->where('tenant_id', $tenantId)->where('branch_id', $order->branch_id)
                            ->whereNull('order_id')->where('voucher_number', 'PAY-'.$order->invoice_number)
                            ->lockForUpdate()->get()->each(fn (Payment $payment) => $payment->delete());
                    }
                } else {
                    // The kept vouchers still settle the customer's account, so the balance also drops by what they paid.
                    $outstanding += $linkedReceived;
                    $linkedVouchers->each(fn (Payment $payment) => $payment->update([
                        'order_id' => null,
                        'party_id' => $payment->party_id ?? $order->customer_id,
                        'branch_id' => $payment->branch_id ?? $order->branch_id,
                        'notes' => trim(($payment->notes ? $payment->notes.' — ' : '').'كان مرتبطاً بالفاتورة المحذوفة '.$order->invoice_number),
                    ]));
                }

                if ($order->customer_id && abs($outstanding) >= 0.005) {
                    $customer = Party::query()->where('tenant_id', $tenantId)->lockForUpdate()->find($order->customer_id);
                    if ($customer) {
                        app(\App\Services\PartyBalance::class)->applySale($customer, -$outstanding);
                    }
                }

                // The order the invoice filled is open again: an online order to prepare, a «طلبية» checked against the stock.
                app(\App\Services\CustomerOrderBook::class)->reopen($tenantId, (int) $order->id);
                $order->delete();
                $quote = $becomesQuote ? $this->saveInvoiceAsQuote($order) : null;

                return (string) $order->invoice_number;
            });
        } catch (\DomainException $exception) {
            $this->errorMessage = $exception->getMessage();
            $this->dispatch('toast', type: 'error', message: $this->errorMessage);

            return;
        }

        $this->startNewInvoice(false);
        $this->successMessage = $deleteReceipts === false
            ? 'تم حذف فاتورة المبيعات '.$number.' وإرجاع مخزونها، وبقيت سندات القبض كسندات عادية غير مرتبطة بفاتورة.'
            : 'تم حذف فاتورة المبيعات '.$number.' وإرجاع مخزونها وتعديل رصيد الزبون.';
        if ($quote) {
            $this->successMessage = 'حُوّلت إلى عرض السعر '.$quote->reference.'. '.$this->successMessage;
        }
        $this->dispatch('toast', type: 'success', message: $this->successMessage);
    }

    /**
     * Gives back the stock of a POS invoice being deleted, even when its shift is closed, and returns
     * what the customer still owed on it.
     */
    private function reversePosInvoice(Order $order): float
    {
        if (config('branch-sync.mode') === 'edge') {
            throw new \DomainException('على هذا الجهاز افتح الفاتورة من نقطة البيع لتعديلها أو حذفها قبل رفعها؛ وبعد رفعها من النظام المركزي.');
        }
        if (! in_array($order->status, ['completed', 'pending'], true)) {
            throw new \DomainException('حالة الفاتورة لا تسمح بالحذف.');
        }

        if ($order->status === 'completed') {
            app(\App\Services\BranchStockAllocator::class)->restore($order);
        }

        return app(\App\Services\PartyBalance::class)->saleOutstanding($order);
    }

    /** Gives back the stock of a wholesale invoice being deleted and returns what the customer still owed on it. */
    private function reverseWholesaleInvoice(Order $order, float $linkedReceived): float
    {
        app(\App\Services\BranchStockAllocator::class)->reverseRecorded($order);

        return max(0, abs((float) $order->total) - (float) $order->delivery_fee) - $linkedReceived;
    }

    public function editLoadedInvoice(): void
    {
        if (! $this->currentOrderId) {
            return;
        }

        $order = Order::query()->where('tenant_id', $this->tenantId())->find($this->currentOrderId);
        if (! $order || ! $this->mayChangeInvoice($order)) {
            $this->errorMessage = DataScope::refusal('sales');
            $this->dispatch('toast', type: 'error', message: $this->errorMessage);

            return;
        }

        $this->invoiceEditMode = true;
        $this->successMessage = 'تم تفعيل تعديل الفاتورة. عدّل البيانات ثم اضغط حفظ.';
        $this->errorMessage = null;
    }

    public function downloadInvoicePdf(): mixed
    {
        if (! $this->currentOrderId) {
            $this->errorMessage = 'احفظ الفاتورة أولاً قبل تنزيل PDF.';

            return null;
        }

        return $this->invoicePdfDownload($this->currentOrderId);
    }

    /**
     * «PDF» saves the invoice being written or edited, then downloads the saved invoice's PDF;
     * an invoice opened only for viewing is downloaded as it is.
     */
    public function saveAndDownloadPdf(): mixed
    {
        if ($this->currentOrderId && ! $this->invoiceEditMode) {
            return $this->downloadInvoicePdf();
        }

        $previousSavedOrderId = $this->lastSavedOrderId;
        $this->lastSavedOrderId = null;
        $this->saveInvoice();
        if ($this->showReceiptCustomerModal) {
            $this->receiptCustomerChange['mode'] = 'pdf';
        }

        if (! $this->lastSavedOrderId) {
            $this->lastSavedOrderId = $previousSavedOrderId;

            return null;
        }

        return $this->invoicePdfDownload($this->lastSavedOrderId);
    }

    private function invoicePdfDownload(int $orderId): mixed
    {
        $order = Order::query()
            ->where('tenant_id', $this->tenantId())
            ->whereKey($orderId)
            ->tap(fn ($query) => $this->dataScope()->apply($query, auth()->user(), 'sales'))
            ->with(['items.product', 'user', 'branch'])
            ->withSum('payments as collected_amount', 'amount')
            ->first();

        if (! $order) {
            $this->errorMessage = 'لم يتم العثور على الفاتورة.';

            return null;
        }

        return response()->streamDownload(function () use ($order): void {
            $pdf = app('dompdf.wrapper');
            $pdf->loadView('pages.tenant.pos.partials.invoice-pdf', [
                'order' => $order,
                'accountBalance' => $order->customer_id ? Party::query()->where('tenant_id', $order->tenant_id)->whereKey($order->customer_id)->value('current_balance') : null,
                'storeName' => $order->branch?->name ?: Tenant::query()->whereKey($order->tenant_id)->value('name') ?: 'المتجر',
            ]);

            echo $pdf->output();
        }, \App\Services\PdfFilename::forDocument($order->customer_name ?: ($order->customer_id ? Party::query()->where('tenant_id', $order->tenant_id)->whereKey($order->customer_id)->value('name') : null), $order->invoice_number, 'زبون نقدي', $order->type === 'return' ? 'مردود مبيعات' : 'فاتورة مبيعات'));
    }

    public function shareInvoicePdf(): void
    {
        if (! $this->currentOrderId) {
            $this->errorMessage = 'احفظ الفاتورة أولاً قبل إرسال PDF عبر واتساب.';

            return;
        }

        $customerName = $this->selectedCustomerId
            ? (string) Party::query()->where('tenant_id', $this->tenantId())->whereKey($this->selectedCustomerId)->value('name')
            : '';

        $this->dispatch(
            'share-invoice-pdf',
            url: route('tenant.sale-invoices.pdf', ['orderId' => $this->currentOrderId]),
            filename: \App\Services\PdfFilename::forDocument($customerName, $this->invoiceNumber, 'زبون نقدي', 'فاتورة مبيعات'),
            message: 'مرفق فاتورة مبيعات رقم '.$this->invoiceNumber
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Render
    |--------------------------------------------------------------------------
    */

    /** Fast product lookup with the POS catalog matching rules. */
    private function applyPosCatalogSearch($query, string $search, int $tenantId, bool $fallback = false): void
    {
        $searchService = app(PosProductSearch::class);
        $search = $searchService->normalize($search);
        if ($search === '' || mb_strlen($search) > 120) {
            $query->whereRaw('1 = 0');
            return;
        }

        $escape = static fn (string $value): string => str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
        $numberPattern = '%' . $escape($search) . '%';
        $query->where(function ($matches) use ($search, $searchService, $tenantId, $numberPattern, $fallback): void {
            $matches->where(function ($standard) use ($search, $searchService, $tenantId): void {
                $searchService->apply($standard->getQuery(), $search, $tenantId);
            })->orWhereRaw("LOWER(products.product_number) LIKE ? ESCAPE '!'", [$numberPattern]);

            $searchService->orWhereBarcodeContains($matches->getQuery(), $search, $tenantId);

            if ($fallback) {
                $matches->orWhere(function ($names) use ($search, $searchService): void {
                    $searchService->applyContains($names->getQuery(), $search);
                });
            }
        });
    }
    public function render()
    {
        $tenantId = $this->tenantId();
        $user = auth()->user();
        $branchId = $this->selectedBranchId ?: $this->resolveBranchId();

        $branches = collect();

        if ($tenantId) {
            $branches = Branch::query()
                ->where('tenant_id', $tenantId)
                ->orderBy('name')
                ->get(['id', 'name']);
        }

        $productResults = collect();

        if ($tenantId && trim($this->rowSearch) !== '' && !$this->selectedProductId) {
            $search = trim($this->rowSearch);
            // Items with the most stock in this branch come first.
            $baseQuery = fn () => Product::query()
                ->where('tenant_id', $tenantId)
                ->with(['branchProducts' => fn ($query) => $query->where('branch_id', $branchId)])
                ->orderByRaw('COALESCE((SELECT bp_sort.stock_quantity FROM branch_products AS bp_sort WHERE bp_sort.product_id = products.id AND bp_sort.branch_id = ? LIMIT 1), 0) DESC', [$branchId])
                ->orderBy('name')
                ->orderBy('id');

            $query = $baseQuery();
            $this->applyPosCatalogSearch($query, $search, (int) $tenantId);
            $productResults = $query->limit(24)->get();

            // Slower contains search only when the fast first pass has no matches.
            if ($productResults->isEmpty()) {
                $query = $baseQuery();
                $this->applyPosCatalogSearch($query, $search, (int) $tenantId, true);
                $productResults = $query->limit(24)->get();
            }
        }

        $replacementProductResults = collect();
        if ($tenantId && $this->replacingCartKey !== null && trim($this->replacementSearch) !== '') {
            $search = trim($this->replacementSearch);
            $baseQuery = fn () => Product::query()
                ->where('tenant_id', $tenantId)
                ->whereHas('branchProducts', fn ($query) => $query->where('branch_id', $branchId))
                ->with(['branchProducts' => fn ($query) => $query->where('branch_id', $branchId)]);

            $query = $baseQuery();
            $this->applyPosCatalogSearch($query, $search, (int) $tenantId);
            $replacementProductResults = $query->limit(12)->get();

            if ($replacementProductResults->isEmpty()) {
                $query = $baseQuery();
                $this->applyPosCatalogSearch($query, $search, (int) $tenantId, true);
                $replacementProductResults = $query->limit(12)->get();
            }
        }

        $customerResults = collect();

        if ($tenantId && $this->selectedCustomerId === null && trim($this->customerSearch) !== '') {
            $search = trim($this->customerSearch);

            $customerResults = Party::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('type', ['customer', 'supplier', 'both'])
                ->where('is_active', true)
                ->when($search !== '', function ($query) use ($search) {
                    $query->where(function ($subQuery) use ($search) {
                        $subQuery->where('name', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%");
                    });
                })
                ->orderBy('name')
                ->limit(20)
                ->get(['id', 'name', 'phone', 'current_balance']);
        }

        $selectedCustomer = null;

        if ($tenantId && $this->selectedCustomerId) {
            $selectedCustomer = Party::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('type', ['customer', 'supplier', 'both'])
                ->find($this->selectedCustomerId);
        }

        $totals = $this->calculateTotals();
        $linkedReceipts = $tenantId && $this->currentOrderId
            ? Payment::query()->where('tenant_id', $tenantId)->where('order_id', $this->currentOrderId)->where('type', 'receipt')->orderBy('id')->get(['id', 'voucher_number', 'amount'])
            : collect();
        $linkedReceiptAmount = (float) $linkedReceipts->sum(fn (Payment $payment): float => (float) $payment->amount);

        $invoiceSearchResults = collect();
        $deletedInvoice = null;
        if ($tenantId && $this->showInvoiceSearch) {
            $search = trim(strtr(trim($this->searchInvoiceQuery), array_combine(mb_str_split('٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹'), str_split('01234567890123456789'))));
            $deletedInvoice = $this->deletedInvoiceMatch($search);
            $invoiceSearchResults = Order::query()
                ->where('tenant_id', $tenantId)
                ->where('status', 'completed')
                ->where(function ($query): void {
                    $query->where('type', 'wholesale')
                        ->orWhere(fn ($pos) => $pos->where('type', 'pos')->whereNotNull('customer_id'));
                })
                ->tap(fn ($query) => $this->visibleInvoices($query))
                ->when($search !== '', function ($query) use ($search): void {
                    $query->where(function ($matches) use ($search): void {
                        $matches->whereInvoiceNumber($search, partial: true)
                            ->orWhere('customer_name', 'like', "%{$search}%")
                            ->orWhere('customer_phone', 'like', "%{$search}%");

                        if (is_numeric($search)) {
                            $matches->orWhere('id', (int) $search);
                        }
                    });
                })
                ->orderByDesc('invoice_date')
                ->orderByDesc('id')
                ->limit(100)
                ->get(['id', 'branch_id', 'type', 'invoice_number', 'invoice_date', 'customer_name', 'total', 'paid_amount', 'payment_status']);

            $invoiceSearchResults->load('branch:id,name');
        }

        $accountBalanceAfterInvoice = null;
        if ($selectedCustomer) {
            $savedOrder = $this->currentOrderId ? Order::query()->where('tenant_id', $tenantId)->find($this->currentOrderId) : null;
            $previousOutstanding = $savedOrder && $savedOrder->customer_id === $selectedCustomer->id
                ? max(0, (float) $savedOrder->total - (float) $savedOrder->paid_amount) : 0;
            $effectivePaid = $savedOrder ? (float) $savedOrder->paid_amount : max(0, (float) $this->paidAmount);
            $accountBalanceAfterInvoice = round((float) $selectedCustomer->current_balance
                + $selectedCustomer->saleBalanceDirection() * (max(0, $totals['total'] - $effectivePaid) - $previousOutstanding), 2);
        }

        return $this->view([
            'createdDevice' => $tenantId && $this->currentOrderId
                ? Order::query()->where('tenant_id', $tenantId)->whereKey($this->currentOrderId)->value('created_device')
                : null,
            'invoiceReceipts' => $tenantId && $this->currentOrderId
                ? Payment::query()->where('tenant_id', $tenantId)->where('order_id', $this->currentOrderId)->where('type', 'receipt')
                    ->orderBy('id')->get(['id', 'voucher_number', 'amount', 'payment_method', 'payment_date', 'created_at'])
                : collect(),
            'cartProductNumbers' => $tenantId && $this->cart !== []
                ? Product::query()->where('tenant_id', $tenantId)->whereIn('id', array_column($this->cart, 'id'))->pluck('product_number', 'id')->filter()->all()
                : [],
            'branches' => $branches,
            // Only the branches the user may browse invoices in (all of them for the owner).
            'invoiceBranches' => ($choices = $this->invoiceBranchChoices()) === null ? $branches : $branches->whereIn('id', $choices)->values(),
            'invoiceBranchChoice' => $choices === null || count($choices) > 1,
            'invoiceBranchChoices' => $choices,
            'invoiceSearchResults' => $invoiceSearchResults,
            'deletedInvoice' => $deletedInvoice,
            'productResults' => $productResults,
            'replacementProductResults' => $replacementProductResults,
            'customerResults' => $customerResults,
            'selectedCustomer' => $selectedCustomer,
            'accountBalanceAfterInvoice' => $accountBalanceAfterInvoice,
            'subtotal' => $totals['subtotal'],
            'invoiceDiscount' => $totals['discount'],
            'taxAmount' => $totals['tax'],
            'showTax' => TenantSetting::getBool((int) $tenantId, 'show_tax', true) && $this->currentOrderType !== 'pos',
            'grandTotal' => $totals['total'],
            'linkedReceipts' => $linkedReceipts,
            'linkedReceiptAmount' => $linkedReceiptAmount,
            'totalCost' => $totals['total_cost'],
            'profit' => $totals['profit'],
            'canViewCost' => (bool) $user?->can('products.cost.view'),
            'showBonus' => \App\Services\InvoiceBonus::shows($tenantId, $this->selectedBranchId ?: $this->resolveBranchId(), array_column($this->cart, 'bonus')),
            'userBranchLocked' => (bool) ($user?->branch_id && ! $user->isTenantOwner() && ! $user->isSaaSAdmin()),
        ])->layout('layouts::tenant');
    }
};
?>

<flux:main class="bg-wp-bg p-2! sm:p-3! xl:h-[var(--invoice-fit-height,calc(100dvh-4rem))] xl:overflow-y-auto" dir="rtl">

        <div
        class="mx-auto max-w-[1700px] xl:flex xl:h-full xl:flex-col"
        x-data="salesInvoiceKeyboard()"
    >

        <livewire:product-history :key="'sales-product-history-singleton'" />
        {{-- ================================================================
             شريط الأدوات الرئيسي
        ================================================================= --}}

        <div data-wp-toolbar class="mb-2 shrink-0 rounded-lg border border-(--ui-border) bg-(--ui-surface) px-3 py-2 shadow-sm">
            <div class="flex flex-col gap-3 xl:flex-row xl:items-center xl:justify-between">

                <div class="flex min-w-0 items-center gap-3">
                    <span class="grid size-10 shrink-0 place-items-center rounded-lg bg-wp-primary-soft text-wp-primary"><flux:icon.shopping-cart class="size-6" /></span>

                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <h1 class="text-lg font-bold text-wp-text">فاتورة مبيعات</h1>

                            @if ($currentOrderId)
                                @if ($invoiceEditMode)
                                    <span class="wp-badge wp-badge-warning">تعديل فاتورة</span>
                                @else
                                    <span class="wp-badge wp-badge-neutral">محفوظة</span>
                                @endif
                                @if ($currentOrderType === 'pos')
                                    <span class="wp-badge wp-badge-primary">فاتورة نقطة بيع مرتبطة بزبون</span>
                                @endif
                            @else
                                <span class="wp-badge wp-badge-success">فاتورة جديدة</span>
                            @endif
                        </div>

                        <div class="mt-0.5 font-mono text-xs font-bold text-wp-text-muted">{{ $invoiceNumber }}</div>
                        @if ($createdDevice)
                            <div data-created-device class="mt-0.5 flex items-center gap-1 text-xs font-bold text-(--ui-text-muted)">
                                <flux:icon.device-phone-mobile class="size-3.5" /> أُنشئت من: {{ $createdDevice }}
                            </div>
                        @endif
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    @php $toolbarDelivery = $this->currentDeliveryDetails(); @endphp
                    @if ($canViewCost)
                        <button type="button" data-sales-cost-button wire:click="openCostModal" @disabled(empty($cart)) class="wp-btn wp-btn-soft">
                            <flux:icon.chart-bar class="size-4" /> التكلفة والربح
                        </button>
                    @endif
                    {{-- Notes are typed in the summary at the bottom; a delivery invoice also shows who and where it goes. --}}
                    @if ($toolbarDelivery)
                        <button type="button" data-sales-delivery-button wire:click="$set('showNotesModal', true)" class="wp-btn wp-btn-secondary">
                            <flux:icon.truck class="size-4" /> التوصيل
                        </button>
                    @endif
                    <div class="relative" x-data="{ toolsOpen: false }" x-on:click.outside="toolsOpen = false" x-on:keydown.escape.stop="toolsOpen = false">
                        <button type="button" x-on:click="toolsOpen = ! toolsOpen" x-bind:aria-expanded="toolsOpen" aria-haspopup="menu" class="wp-btn wp-btn-secondary">
                            أدوات
                            <flux:icon.chevron-down class="size-4" />
                        </button>

                        <div x-cloak x-show="toolsOpen" x-transition.origin.top x-on:click="toolsOpen = false" role="menu" class="absolute right-0 top-full z-50 mt-1 w-64 rounded-lg border border-(--ui-border) bg-(--ui-surface) p-1.5 text-sm font-bold text-(--ui-text-secondary) shadow-xl">
                            <button type="button" role="menuitem" x-on:click="document.getElementById('sales-invoice-notes')?.focus()" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-right hover:bg-(--ui-surface-alt)">
                                <flux:icon.chat-bubble-left-ellipsis class="size-4 text-(--ui-text-muted)" /> ملاحظات الفاتورة
                            </button>

                            @if ($currentOrderId || $cart !== [])
                                <button type="button" role="menuitem" data-save-and-pdf wire:click="saveAndDownloadPdf" wire:loading.attr="disabled" wire:target="saveAndDownloadPdf" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-right hover:bg-(--ui-surface-alt)">
                                    <flux:icon.document-arrow-down class="size-4 text-(--ui-text-muted)" /> {{ $currentOrderId && ! $invoiceEditMode ? 'تحميل PDF' : 'حفظ وتحميل PDF' }}
                                </button>
                            @endif

                            @if ($currentOrderId)
                                <button type="button" role="menuitem" wire:click="printCurrentInvoice" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-right hover:bg-(--ui-surface-alt)">
                                    <flux:icon.printer class="size-4 text-(--ui-text-muted)" /> طباعة الفاتورة المحفوظة
                                </button>
                                <button type="button" role="menuitem" data-print-thermal wire:click="printCurrentInvoice(true)" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-right hover:bg-(--ui-surface-alt)">
                                    <flux:icon.receipt-percent class="size-4 text-(--ui-text-muted)" /> طباعة حرارية (حجم نقطة البيع)
                                </button>
                                <button type="button" role="menuitem" wire:click="shareInvoicePdf" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-right text-(--ui-success-text) hover:bg-(--ui-success-soft)">
                                    <flux:icon.share class="size-4" /> واتساب PDF
                                </button>
                                @if (! $invoiceEditMode)
                                    <button type="button" role="menuitem" data-convert-to-quote wire:click="openConvertToQuote" x-on:click="toolsOpen = false" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-right text-(--ui-primary-text) hover:bg-(--ui-primary-soft)">
                                        <flux:icon.document-text class="size-4" /> تحويل إلى عرض سعر
                                    </button>
                                @endif
                            @endif

                            @if ($selectedCustomer && \App\Services\ReportingService::canSeeStatement(auth()->user(), 'customer'))
                                <div class="my-1 border-t border-(--ui-border)"></div>
                                <button type="button" role="menuitem" wire:click="openCustomerStatement" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-right text-(--ui-primary-text) hover:bg-(--ui-primary-soft)">
                                    <flux:icon.document-text class="size-4" /> كشف الحساب
                                </button>
                                <a role="menuitem" href="{{ route('tenant.reports', ['report' => 'statement', 'party_id' => $selectedCustomerId, 'party_type' => 'customer']) }}" target="_blank" rel="noopener" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-right text-(--ui-primary-text) hover:bg-(--ui-primary-soft)">
                                    <flux:icon.arrow-top-right-on-square class="size-4" /> كشف حساب الزبون
                                </a>
                            @endif

                            @if ($currentOrderId && $selectedCustomerId)
                                <div class="my-1 border-t border-(--ui-border)"></div>
                                <a role="menuitem" href="{{ route('tenant.receipts', ['party_id' => $selectedCustomerId, 'order_id' => $currentOrderId, 'amount' => max(0, $grandTotal - ($currentOrderType === 'pos' ? $posDeliveryFee : 0) - $linkedReceiptAmount), 'notes' => 'سند قبض لفاتورة '.$invoiceNumber]) }}" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-right text-(--ui-success-text) hover:bg-(--ui-success-soft)">
                                    <flux:icon.banknotes class="size-4" /> إضافة سند قبض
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

                    <button type="button" wire:click="toggleInvoiceSearch" aria-keyshortcuts="F7" class="wp-btn wp-btn-secondary">
                        <flux:icon.magnifying-glass class="size-4" /> استعلام <kbd class="wp-kbd">F7</kbd>
                    </button>

                    <a href="{{ route('tenant.deleted-invoices', ['kind' => 'sale']) }}" wire:navigate data-deleted-invoices-link class="wp-btn wp-btn-secondary">
                        <flux:icon.trash class="size-4" /> المحذوفات
                    </a>

                    @if ($currentOrderId && ! $invoiceEditMode)
                        <button type="button" wire:click="editLoadedInvoice" class="wp-btn wp-btn-warning-soft">
                            <flux:icon.pencil-square class="size-4" /> تعديل
                        </button>
                    @endif

                    @if ($currentOrderId)
                        @can('sales_invoices.delete')
                            <button type="button" data-delete-invoice wire:click="deleteInvoice" @if ($linkedReceipts->isEmpty()) wire:confirm="حذف فاتورة المبيعات نهائياً؟ سيرجع مخزونها ويتعدّل رصيد الزبون." @endif wire:loading.attr="disabled" wire:target="deleteInvoice" class="wp-btn wp-btn-danger-soft">
                                <flux:icon.trash class="size-4" /> حذف
                            </button>
                        @endcan
                    @endif

                    <button type="button" data-new-invoice-button wire:click="requestNewInvoice" aria-keyshortcuts="Shift+F2" class="wp-btn wp-btn-secondary">
                        <flux:icon.plus-circle class="size-4 text-wp-primary" /> جديد <kbd class="wp-kbd">Shift+F2</kbd>
                    </button>

                    @if ($currentOrderId && $selectedCustomerId && $currentOrderType !== 'return')
                        @can('accounting.receipt.view')
                            <button type="button" data-invoice-receipts wire:click="openInvoiceReceipt" class="wp-btn wp-btn-success-soft">
                                <flux:icon.receipt-percent class="size-4" /> سندات القبض ({{ $invoiceReceipts->count() }})
                            </button>
                        @endcan
                    @endif

                    @can('accounting.receipt.create')
                        <button type="button" data-save-and-settle wire:click="openSaveAndSettle" wire:loading.attr="disabled" wire:target="openSaveAndSettle,saveInvoice" class="wp-btn wp-btn-success-soft">
                            <flux:icon.banknotes class="size-4" /> {{ $currentOrderId ? 'حفظ التعديل وتسديد' : 'حفظ وتسديد' }}
                        </button>
                    @endcan

                    <button type="button" wire:click="saveAndPrint" wire:loading.attr="disabled" wire:target="saveAndPrint" aria-keyshortcuts="F6" class="wp-btn wp-btn-secondary">
                        <flux:icon.printer class="size-4" /> {{ $currentOrderId && ! $invoiceEditMode ? 'طباعة' : 'حفظ وطباعة' }} <kbd class="wp-kbd">F6</kbd>
                    </button>

                    <button type="button" wire:click="saveInvoice" wire:loading.attr="disabled" wire:target="saveInvoice" aria-keyshortcuts="F3" class="wp-btn wp-btn-save px-5">
                        <flux:icon.check-circle class="size-5" /> {{ $currentOrderId ? 'حفظ التعديل' : 'حفظ الفاتورة' }} <kbd class="wp-kbd">F3</kbd>
                    </button>
                </div>
            </div>
        </div>

        @if ($showNewInvoiceModal)
            <x-new-invoice-dialog />
        @endif

        @if ($showSettlementModal)
            <div class="fixed inset-0 z-[100] flex items-center justify-center bg-(--ui-overlay) p-4" x-data x-trap.inert.noscroll="true" x-on:keydown.escape.window="$wire.set('showSettlementModal', false)">
                <section role="dialog" aria-modal="true" aria-labelledby="sales-settlement-title" class="w-full max-w-lg rounded-lg bg-(--ui-surface) p-5 shadow-2xl" dir="rtl">
                    <h2 id="sales-settlement-title" class="text-lg font-black text-(--ui-text)">{{ $editingSettlementId ? 'تعديل سند قبض للفاتورة' : 'سند قبض للفاتورة' }} {{ $invoiceNumber }}</h2>
                    @if ($settlementStaysOnInvoice && $invoiceReceipts->isNotEmpty())
                        <div data-invoice-receipt-list class="mt-3 max-h-40 overflow-y-auto rounded-lg border border-(--ui-border)">
                            @foreach ($invoiceReceipts as $receipt)
                                <div wire:key="invoice-receipt-{{ $receipt->id }}" class="flex items-center justify-between gap-2 border-b border-(--ui-border) px-3 py-2 text-sm last:border-0 {{ $editingSettlementId === $receipt->id ? 'bg-(--ui-success-soft)' : '' }}">
                                    <span class="font-bold text-(--ui-text)">سند قبض #{{ $receipt->voucher_number }}</span>
                                    <span class="font-mono font-black text-(--ui-success-text)">{{ number_format((float) $receipt->amount, 2) }}</span>
                                    @can('accounting.receipt.edit')
                                        <button type="button" wire:click="openInvoiceReceipt({{ $receipt->id }})" class="rounded-lg border border-(--ui-border) px-2 py-1 text-xs font-bold text-(--ui-text-secondary) hover:bg-(--ui-surface-alt)">تعديل</button>
                                    @endcan
                                </div>
                            @endforeach
                        </div>
                        @if ($editingSettlementId)
                            @can('accounting.receipt.create')
                                <button type="button" wire:click="openInvoiceReceipt" class="mt-2 text-xs font-bold text-(--ui-success-text) hover:underline">+ سند قبض جديد بدلاً من التعديل</button>
                            @endcan
                        @endif
                    @endif
                    <p class="mt-1 text-sm leading-6 text-(--ui-text-muted)">سيُحفظ المبلغ كاملًا كسند قبض مرتبط بهذه الفاتورة، حتى لو تجاوز إجماليها أو رصيد الزبون.</p>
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
                    <label class="mt-3 block text-sm font-bold text-(--ui-text-secondary)">طريقة القبض
                        <select wire:model="settlementMethod" class="mt-1 w-full rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) px-3 py-3 font-bold outline-none focus:border-(--ui-success)">
                            <option value="cash">نقداً</option><option value="card">بطاقة</option><option value="bank_transfer">تحويل بنكي</option><option value="cheque">شيك</option>
                        </select>
                    </label>
                    <div class="mt-5 grid grid-cols-2 gap-2">
                        <button type="button" wire:click="saveSettlementVoucher" wire:loading.attr="disabled" wire:target="saveSettlementVoucher" class="wp-btn wp-btn-save wp-btn-lg">{{ $editingSettlementId ? 'حفظ تعديل السند' : ($settlementSavesInvoice ? 'حفظ الفاتورة وسند القبض' : 'حفظ سند القبض') }}</button>
                        <button type="button" wire:click="$set('showSettlementModal', false)" class="rounded-lg border border-(--ui-border) px-4 py-3 font-black text-(--ui-text-secondary)">إلغاء</button>
                    </div>
                </section>
            </div>
        @endif

        {{-- ================================================================
             الرسائل
        ================================================================= --}}

        @if ($errorMessage)
            <div class="mb-3 flex shrink-0 items-center justify-between gap-3 rounded-lg border border-(--ui-danger)/30 bg-(--ui-danger-soft) px-4 py-3 text-sm font-bold text-(--ui-danger-text)">
                <div class="flex items-center gap-2">
                    <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-(--ui-danger-soft)">!</span>
                    <span>{{ $errorMessage }}</span>
                </div>

                <button type="button" wire:click="$set('errorMessage', null)" class="rounded-lg px-2 py-1 hover:bg-(--ui-danger-soft)">✕</button>
            </div>
        @endif

        <x-flash-notice :message="$successMessage" />

        @if ($lastQuote)
            <div data-sales-quote-notice class="wp-alert wp-alert-success mb-2 shrink-0 items-center justify-between py-1.5 text-xs font-bold">
                <span>عرض سعر {{ $lastQuote['reference'] }} — {{ $lastQuote['customer'] }}</span>
                <span class="flex flex-wrap items-center gap-2">
                    <a href="{{ route('tenant.sales-orders', ['selected' => $lastQuote['id']] + app(\App\Services\DeviceRecords::class)->localQuery()) }}" wire:navigate class="wp-btn wp-btn-secondary wp-btn-sm">فتح</a>
                    <a href="{{ route('tenant.sales-orders.pdf', ['orderId' => $lastQuote['id']]) }}" class="wp-btn wp-btn-secondary wp-btn-sm">PDF</a>
                    <button type="button" wire:click="shareQuotePdf" class="wp-btn wp-btn-save wp-btn-sm">واتساب</button>
                    <button type="button" wire:click="$set('lastQuote', null)" aria-label="إغلاق عرض السعر"><flux:icon.x-mark class="size-4" aria-hidden="true" /></button>
                </span>
            </div>
        @endif

        @if ($lastSavedOrderId && $lastSavedCustomerId && $lastSavedOrderId !== $currentOrderId)
            <div class="wp-alert wp-alert-success mb-2 shrink-0 items-center justify-between py-1.5 text-xs font-bold">
                <span>تم حفظ الفاتورة {{ $lastSavedInvoiceNumber }}</span>
                <a href="{{ route('tenant.receipts', ['party_id' => $lastSavedCustomerId, 'order_id' => $lastSavedOrderId, 'amount' => $lastSavedReceiptAmount, 'notes' => 'سند قبض لفاتورة '.$lastSavedInvoiceNumber]) }}" class="wp-btn wp-btn-save wp-btn-sm">إضافة سند قبض</a>
            </div>
        @endif

        {{-- ================================================================
             البحث عن فاتورة
        ================================================================= --}}

        @if ($showInvoiceSearch)
            <div class="fixed inset-0 z-[80] flex items-center justify-center bg-(--ui-overlay) p-2 sm:p-5" role="dialog" aria-modal="true" aria-labelledby="sales-invoice-search-title">
                <div class="flex max-h-[94vh] w-full max-w-5xl flex-col overflow-hidden rounded-lg border border-(--ui-border) bg-(--ui-surface) shadow-2xl">
                    <div class="flex items-center justify-between gap-3 border-b border-(--ui-border) bg-(--ui-surface-alt) px-4 py-3 sm:px-5">
                        <div>
                            <h2 id="sales-invoice-search-title" class="text-base font-black text-(--ui-text)">استعلام عن فواتير المبيعات السابقة</h2>
                            <p class="mt-1 text-xs font-semibold text-(--ui-text-muted)">اختر فاتورة من النتائج لفتحها في شاشة المبيعات.</p>
                        </div>
                        <button type="button" wire:click="$set('showInvoiceSearch', false)" class="rounded-lg border border-(--ui-border) bg-(--ui-surface) px-3 py-2 text-sm font-black text-(--ui-text-secondary) hover:bg-(--ui-surface-sunken)" aria-label="إغلاق">✕</button>
                    </div>

                    <div class="grid gap-2 border-b border-(--ui-border) p-3 sm:grid-cols-[1fr_13rem_auto] sm:p-4">
                        @if ($invoiceBranchChoice)
                            <select wire:model.live="invoiceBranchFilter" class="rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) px-3 py-3 text-sm font-bold">
                                <option value="">{{ $invoiceBranchChoices === null ? 'كل الفروع' : 'كل فروعي' }}</option>
                                @foreach ($invoiceBranches as $branch)<option wire:key="sales-invoice-filter-branch-{{ $branch->id }}" value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach
                            </select>
                        @endif
                        <input id="invoice-search-input" x-ref="invoiceSearch" type="search" wire:model.live.debounce.250ms="searchInvoiceQuery" wire:keydown.enter="searchInvoice" placeholder="ابحث برقم الفاتورة أو اسم الزبون أو هاتفه..." class="w-full rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) px-4 py-3 text-sm font-bold text-(--ui-text) outline-none focus:border-(--ui-primary) focus:bg-(--ui-surface)" />
                        <button type="button" wire:click="searchInvoice" class="wp-btn wp-btn-primary wp-btn-lg">فتح المطابقة الأولى</button>
                    </div>

                    <div class="min-h-0 flex-1 overflow-y-auto p-3 sm:p-4">
                        @if ($deletedInvoice)
                            <x-deleted-number-notice class="mb-3" :message="'الفاتورة '.$deletedInvoice->invoice_number.' محذوفة.'" :kind="$deletedInvoice->type === 'pos' ? 'pos' : 'sale'" />
                        @endif
                        <div class="mb-2 text-xs font-bold text-(--ui-text-muted)">أحدث {{ $invoiceSearchResults->count() }} فاتورة (حتى 100 نتيجة)</div>
                        <div class="space-y-2">
                            @forelse ($invoiceSearchResults as $invoice)
                                <button type="button" wire:key="sales-invoice-result-{{ $invoice->id }}" wire:click="openInvoiceFromSearch({{ $invoice->id }})" class="grid w-full grid-cols-2 items-center gap-x-3 gap-y-1 rounded-lg border border-(--ui-border) bg-(--ui-surface) p-3 text-right transition hover:border-(--ui-primary)/30 hover:bg-(--ui-primary-soft) sm:grid-cols-[1.1fr_1.3fr_1fr_0.8fr_1fr_auto] sm:gap-4">
                                    <span class="font-mono text-sm font-black text-(--ui-primary-text)">{{ $invoice->invoice_number }}</span>
                                    <span class="col-span-1 truncate text-sm font-bold text-(--ui-text) sm:col-span-1">{{ $invoice->customer_name ?: 'زبون نقدي' }}</span>
                                    <span class="text-xs font-semibold text-(--ui-text-muted)">{{ $invoice->invoice_date?->format('Y-m-d') ?? '—' }}</span>
                                    <span class="hidden truncate text-xs font-semibold text-(--ui-text-muted) sm:block">{{ $invoice->branch?->name ?? '—' }}</span>
                                    <span class="text-xs font-bold text-(--ui-text-secondary)">الإجمالي: {{ number_format((float) $invoice->total, 2) }}</span>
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
        <fieldset data-invoice-lock @disabled($currentOrderId && ! $invoiceEditMode) class="contents">
        {{-- ================================================================
             بيانات رأس الفاتورة
        ================================================================= --}}

        @php
            $showBranchField = ! auth()->user()->isTenantOwner() && ! auth()->user()->isSaaSAdmin();
        @endphp

        <div data-wp-invoice-header class="relative z-40 mb-2 shrink-0 rounded-lg border border-(--ui-border) bg-(--ui-surface) p-3 shadow-sm">
            <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-12">

                {{-- رقم الفاتورة --}}
                <div class="xl:col-span-2">
                    <label for="sales-invoice-number" class="wp-label mb-1 block">رقم الفاتورة</label>
                    <input id="sales-invoice-number" type="text" value="{{ $invoiceNumber }}" readonly tabindex="-1" class="wp-input bg-wp-surface-alt font-mono font-bold" />
                </div>

                {{-- التاريخ --}}
                <div class="xl:col-span-2">
                    <label for="sales-invoice-date" class="wp-label mb-1 block">التاريخ</label>
                    <input
                        id="sales-invoice-date"
                        type="date"
                        wire:model="invoiceDate"
                        class="wp-input font-bold"
                    />
                </div>

                {{-- الزبون --}}
                <div class="relative {{ $showBranchField ? 'xl:col-span-4' : 'xl:col-span-6' }}" data-invoice-search-group x-data="{ partySearchOpen: false }" x-on:focusout="if (!$el.contains($event.relatedTarget)) partySearchOpen = false" x-on:click.outside="partySearchOpen = false" x-on:keydown.escape.stop="partySearchOpen = false">
                    <label for="customer-search-input" class="wp-label mb-1 block">الزبون / المورد</label>

                    @if ($selectedCustomer)
                        <div class="flex h-[var(--wp-control-height)] items-center gap-2 rounded-md border border-(--ui-success)/30 bg-wp-success-soft px-3">
                            <flux:icon.user class="size-4 shrink-0 text-(--ui-success-text)" />
                            <div class="min-w-0 flex-1 truncate text-sm">
                                <span class="font-black text-(--ui-success-text)">{{ $selectedCustomer->name }}</span>
                                <span class="mr-1 text-xs font-semibold text-(--ui-success-text)">{{ $selectedCustomer->phone ?: 'بدون هاتف' }}</span>
                            </div>
                            <button type="button" wire:click="clearCustomer" title="تغيير الزبون" class="shrink-0 rounded-md px-2 py-1 text-xs font-black text-(--ui-success-text) hover:bg-(--ui-success-soft)">تغيير</button>
                        </div>
                    @else
                        <div class="relative">
                            <flux:icon.user class="pointer-events-none absolute right-3 top-1/2 size-4 -translate-y-1/2 text-(--ui-text-muted)" />
                            <input
                                id="customer-search-input" autofocus x-init="$nextTick(() => requestAnimationFrame(() => $el.focus({ preventScroll: true })))" x-on:focus="partySearchOpen = true" x-on:input="customerIndex = -1; refreshResultClasses(); partySearchOpen = true"
                                x-ref="customerSearch"
                                type="text"
                                wire:model.live.debounce.180ms="customerSearch"
                                placeholder="ابحث باسم الزبون أو المورد أو الهاتف..."
                                autocomplete="off"
                                class="wp-input pl-3 pr-9 font-bold"
                            />
                        </div>

                        @if (trim($customerSearch) !== '')
                            <div data-invoice-search-results x-cloak x-show="partySearchOpen" x-on:click="partySearchOpen = false" class="absolute right-0 top-full z-40 mt-1 w-full overflow-hidden rounded-lg border border-(--ui-border) bg-(--ui-surface) shadow-2xl">
                                <div class="max-h-64 overflow-y-auto p-1.5">
                                    @forelse ($customerResults as $customer)
                                        <button
                                            type="button"
                                            wire:key="sales-customer-result-{{ $customer->id }}"
                                            data-customer-result
                                            data-result-index="{{ $loop->index }}"
                                            wire:click="selectCustomer({{ $customer->id }})"
                                            class="group flex w-full items-center justify-between gap-3 rounded-lg px-3 py-2.5 text-right transition hover:bg-(--ui-surface-alt)"
                                        >
                                            <div class="min-w-0">
                                                <div class="truncate text-sm font-black text-(--ui-text)">{{ $customer->name }}</div>
                                                <div class="mt-0.5 text-xs font-semibold text-wp-text-muted">
                                                    {{ $customer->phone ?: 'بدون هاتف' }}
                                                </div>
                                            </div>

                                            <div class="text-left">
                                                <div class="font-mono text-xs font-black text-(--ui-text-secondary)">
                                                    {{ number_format((float) $customer->current_balance, 2) }}
                                                </div>
                                                <div class="text-xs font-bold text-wp-text-muted">الرصيد الحالي</div>
                                            </div>
                                        </button>
                                    @empty
                                        <div class="px-3 py-6 text-center text-xs font-bold text-(--ui-text-muted)">
                                            لا توجد نتائج مطابقة.
                                        </div>
                                    @endforelse
                                </div>
                            </div>
                        @endif
                    @endif
                </div>

                {{-- الفرع / المخزن --}}
                @if ($showBranchField)
                    <div class="xl:col-span-2">
                        <label for="sales-invoice-branch" class="wp-label mb-1 block">الفرع / المخزن</label>
                        <select
                            id="sales-invoice-branch"
                            wire:model.live="selectedBranchId"
                            @disabled($userBranchLocked || ($currentOrderId && $currentOrderType === 'pos'))
                            class="wp-select font-bold"
                        >
                            @foreach ($branches as $branch)
                                <option wire:key="sales-selected-branch-{{ $branch->id }}" value="{{ $branch->id }}">{{ $branch->name }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif

                {{-- الرصيد الحالي --}}
                <div class="xl:col-span-2">
                    <div class="wp-label mb-1 block">الرصيد الحالي</div>
                    <div class="flex h-[var(--wp-control-height)] items-center justify-between rounded-md border border-wp-border-strong bg-wp-surface-alt px-3">
                        <span class="font-mono text-sm font-black {{ $selectedCustomer && (float) $selectedCustomer->current_balance < 0 ? 'text-(--ui-danger-text)' : 'text-(--ui-text)' }}">
                            {{ $selectedCustomer ? number_format((float) $selectedCustomer->current_balance, 2) : '—' }}
                        </span>
                        <flux:icon.wallet class="size-4 text-(--ui-text-muted)" />
                    </div>
                </div>
            </div>
        </div>

        {{-- ================================================================
             جدول الفاتورة مع سطر الإدخال
        ================================================================= --}}

        <div class="relative z-30 mb-2 flex flex-col rounded-lg focus-within:z-50 border border-wp-border bg-(--ui-surface) shadow-sm xl:min-h-56 xl:flex-1" data-invoice-search-group x-data="{ productSearchOpen: true }" x-on:keydown.escape.stop="productSearchOpen = false">
            <div class="app-table-scroll max-h-[62vh] overflow-auto rounded-lg xl:max-h-none xl:min-h-0" role="region" aria-label="جدول البيانات — اسحب لعرض بقية الأعمدة" tabindex="0">
                <table data-invoice-lines class="w-full min-w-[900px] border-collapse text-right">

                    <thead class="sticky top-0 z-20">
                        <tr data-wp-table-head class="bg-wp-navy text-xs font-bold text-white">
                            <th class="w-12 border-l border-wp-navy-soft px-3 py-2.5 text-center">#</th>
                            <th class="w-32 border-l border-wp-navy-soft px-3 py-2.5 text-center">رقم الصنف</th>
                            <th class="border-l border-wp-navy-soft px-3 py-2.5">اسم الصنف</th>
                            <th class="w-28 border-l border-wp-navy-soft px-3 py-2.5 text-center">المخزون</th>
                            <th class="w-40 border-l border-wp-navy-soft px-3 py-2.5 text-center">الكمية</th>
                            @if ($showBonus)
                                <th class="w-28 border-l border-wp-navy-soft px-3 py-2.5 text-center">بونص</th>
                            @endif
                            <th class="w-36 border-l border-wp-navy-soft px-3 py-2.5 text-center">سعر الوحدة</th>
                            <th class="w-36 border-l border-wp-navy-soft px-3 py-2.5 text-center">المجموع</th>
                            <th class="w-24 px-3 py-2.5 text-center">حذف</th>
                        </tr>
                    </thead>

                    <tbody class="divide-y-2 divide-(--ui-border-strong)">
                        @foreach ($cart as $key => $item)
                            @php
                                $lineQuantity = (float) $item['quantity'];
                                $lineTotal = isset($item['total_override'])
                                    ? max(0, (float) $item['total_override'])
                                    : max(0, ((float) $item['price'] * $lineQuantity) - (float) ($item['discount'] ?? 0));
                            @endphp

                            <tr
                                data-invoice-row="{{ $loop->index }}"
                                wire:key="invoice-item-{{ $key }}"
                                class="group transition hover:bg-wp-primary-soft focus-within:bg-(--ui-primary-soft) {{ $editingCartKey === $key || $replacingCartKey === $key ? 'bg-(--ui-warning-soft) ring-1 ring-inset ring-(--ui-warning)/30' : '' }}"
                            >
                                <td class="border-l border-(--ui-border) px-3 py-2 text-center text-sm font-black text-(--ui-text)">
                                    {{ $loop->iteration }}
                                </td>

                                <td class="border-l border-(--ui-border) px-3 py-2 text-center font-mono text-sm font-semibold text-(--ui-text-secondary)">
                                    {{ $cartProductNumbers[$item['id']] ?? $item['id'] }}
                                </td>

                                <td class="border-l border-(--ui-border) px-3 py-2">
                                    <div class="flex items-center justify-between gap-2">
                                        <span data-line-name class="min-w-0 truncate text-sm font-black text-(--ui-text)">{{ $item['name'] }}</span>
                                        <div data-line-tools class="flex shrink-0 items-center gap-0.5 text-xs font-bold opacity-0 transition group-hover:opacity-100 group-focus-within:opacity-100 focus-within:opacity-100">
                                            <button type="button" wire:click="$dispatch('show-product-history', { productId: {{ $item['id'] }} })" class="rounded px-1.5 py-0.5 text-(--ui-primary-text) hover:bg-(--ui-primary-soft)">حركة الصنف</button>
                                            <button type="button" wire:click="openInlineReplacement('{{ $key }}')" class="rounded px-1.5 py-0.5 text-(--ui-warning-text) hover:bg-(--ui-warning-soft)">{{ $replacingCartKey === $key ? 'اختيار بديل' : 'استبدال الصنف' }}</button>
                                            <button type="button" data-price-history-button x-on:click.stop="$dispatch('open-product-price-history', { productId: {{ $item['id'] }}, customerId: {{ $selectedCustomerId ?? 'null' }} })" title="سجل الأسعار والتكلفة" aria-label="سجل الأسعار والتكلفة" class="rounded p-0.5 text-(--ui-primary-text) hover:bg-(--ui-primary-soft)">
                                                <flux:icon.currency-dollar class="size-4" />
                                            </button>
                                        </div>
                                    </div>
                                    @if ($replacingCartKey === $key)
                                        <div class="mt-2 space-y-2 rounded-lg border border-(--ui-warning)/30 bg-(--ui-warning-soft) p-2.5">
                                            <div class="flex gap-2">
                                                <input type="search" wire:model.live.debounce.180ms="replacementSearch" x-init="replacementIndex = -1; $nextTick(() => $el.focus())"
                                                    x-on:input="replacementIndex = -1; refreshResultClasses()"
                                                    x-on:keydown.arrow-down.prevent.stop="moveResult('replacement', 1)"
                                                    x-on:keydown.arrow-up.prevent.stop="moveResult('replacement', -1)"
                                                    x-on:keydown.enter.prevent.stop="clickCurrentResult('replacement')"
                                                    x-on:keydown.escape.prevent.stop="$wire.cancelInlineReplacement()" placeholder="ابحث عن الصنف البديل بالاسم أو الرقم أو الباركود..." class="min-w-0 flex-1 rounded-lg border border-(--ui-warning)/30 bg-(--ui-surface) px-3 py-2 text-xs font-bold text-(--ui-text) outline-none focus:border-(--ui-warning)" />
                                                <button type="button" wire:click="cancelInlineReplacement" class="rounded-lg border border-(--ui-warning)/30 bg-(--ui-surface) px-3 py-2 text-xs font-bold text-(--ui-warning-text)">إلغاء</button>
                                            </div>
                                            @if (trim($replacementSearch) !== '')
                                                <div class="max-h-48 space-y-1 overflow-y-auto rounded-lg border border-(--ui-warning)/30 bg-(--ui-surface) p-1.5">
                                                    @forelse ($replacementProductResults as $replacementProduct)
                                                        @php
                                                            $replacementBranchProduct = $replacementProduct->branchProducts->first();
                                                            $replacementPrice = $currentOrderType === 'pos'
                                                                ? (float) ($replacementBranchProduct?->retail_price ?? 0)
                                                                : (float) ($replacementBranchProduct?->wholesale_price > 0 ? $replacementBranchProduct?->wholesale_price : ($replacementBranchProduct?->retail_price ?? 0));
                                                        @endphp
                                                        <button type="button" data-replacement-result wire:key="replacement-product-{{ $key }}-{{ $replacementProduct->id }}" wire:click="replaceCartItem({{ $replacementProduct->id }})" wire:loading.attr="disabled" class="flex w-full items-center justify-between gap-3 rounded-lg px-2.5 py-2 text-right text-xs hover:bg-(--ui-primary-soft) disabled:opacity-50">
                                                            <span class="min-w-0 truncate font-black text-(--ui-text)">{{ $replacementProduct->name }} <span class="font-mono font-semibold text-(--ui-text-muted)">({{ $replacementProduct->product_number ?? $replacementProduct->id }})</span></span>
                                                            <span class="shrink-0 font-mono font-bold text-(--ui-primary-text)">{{ number_format($replacementPrice, 2) }}</span>
                                                        </button>
                                                    @empty
                                                        <div class="p-3 text-center text-xs font-bold text-(--ui-text-muted)">لا توجد أصناف مطابقة.</div>
                                                    @endforelse
                                                </div>
                                            @endif
                                        </div>
                                    @endif
                                </td>

                                <td class="border-l border-(--ui-border) px-3 py-2 text-center font-mono text-sm font-semibold {{ (float) ($item['stock'] ?? 0) < $lineQuantity + (float) ($item['bonus'] ?? 0) ? 'text-(--ui-danger-text)' : 'text-(--ui-text-secondary)' }}">
                                    {{ number_format((float) ($item['stock'] ?? 0), 2) }}
                                </td>

                                <td class="border-l border-(--ui-border) px-3 py-2 text-center">
                                    <div data-line-stepper class="mx-auto flex w-32 items-stretch overflow-hidden rounded-lg border border-(--ui-border-strong) bg-(--ui-surface) focus-within:border-(--ui-primary) focus-within:ring-2 focus-within:ring-(--ui-primary)/30">
                                        <div class="flex flex-col border-l border-(--ui-border)">
                                            <button type="button" tabindex="-1" wire:click="incrementItem('{{ $key }}')" aria-label="زيادة الكمية" class="flex flex-1 items-center px-1.5 text-(--ui-text-secondary) hover:bg-(--ui-surface-sunken)"><flux:icon.chevron-up class="size-3" /></button>
                                            <button type="button" tabindex="-1" wire:click="decrementItem('{{ $key }}')" aria-label="إنقاص الكمية" class="flex flex-1 items-center px-1.5 text-(--ui-text-secondary) hover:bg-(--ui-surface-sunken)"><flux:icon.chevron-down class="size-3" /></button>
                                        </div>
                                        <input
                                            type="number"
                                            min="0.01"
                                            step="0.01"
                                            value="{{ number_format($lineQuantity, 2, '.', '') }}"
                                            data-grid-input
                                            data-row="{{ $loop->index }}"
                                            data-col="0"
                                            wire:input.debounce.300ms="updateItemQuantity('{{ $key }}', $event.target.value)"
                                            aria-label="الكمية"
                                            class="w-full min-w-0 border-0 bg-transparent px-2 py-1.5 text-center text-sm font-black text-(--ui-text) outline-none [appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none"
                                        />
                                    </div>
                                </td>

                                @if ($showBonus)
                                <td class="border-l border-(--ui-border) px-3 py-2 text-center">
                                    <input type="number" min="0" step="0.01" value="{{ number_format((float) ($item['bonus'] ?? 0), 2, '.', '') }}" data-grid-input data-bonus-input data-row="{{ $loop->index }}" data-col="1" wire:input.debounce.300ms="updateItemBonus('{{ $key }}', $event.target.value)" aria-label="بونص" title="كمية مجانية تخرج من المخزون ولا تُحسب في السعر" class="mx-auto block h-9 w-20 rounded-lg border border-(--ui-success)/30 bg-(--ui-success-soft)/50 px-2 text-center text-sm font-bold text-(--ui-success-text) outline-none focus:border-(--ui-success) focus:ring-2 focus:ring-(--ui-success)/30 [appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none" />
                                </td>
                                @endif

                                <td class="border-l border-(--ui-border) px-3 py-2 text-center">
                                    <input
                                        type="number"
                                        min="0"
                                        step="0.01"
                                        value="{{ number_format((float) $item['price'], 2, '.', '') }}"
                                        data-customer-price-target
                                        data-cart-key="{{ $key }}"
                                        data-grid-input
                                        data-row="{{ $loop->index }}"
                                        data-col="2"
                                        wire:input.debounce.300ms="updateItemPrice('{{ $key }}', $event.target.value)"
                                        aria-label="سعر الوحدة"
                                        class="mx-auto block h-9 w-28 rounded-lg border border-(--ui-border-strong) bg-(--ui-surface) px-2 text-center text-sm font-bold text-(--ui-text) outline-none focus:border-(--ui-primary) focus:ring-2 focus:ring-(--ui-primary)/30 [appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none"
                                    />
                                </td>


                                <td class="border-l border-(--ui-border) bg-(--ui-surface-alt) px-3 py-2 text-center">
                                    <input type="number" min="0" step="0.01" value="{{ number_format((float) $lineTotal, 2, '.', '') }}" data-grid-input data-row="{{ $loop->index }}" data-col="3" wire:input.debounce.300ms="updateItemTotal('{{ $key }}', $event.target.value)" class="mx-auto block h-9 w-28 rounded-lg border border-transparent bg-transparent px-2 text-center text-base font-black text-(--ui-text) outline-none hover:border-(--ui-border-strong) hover:bg-(--ui-surface) focus:border-(--ui-primary) focus:bg-(--ui-surface) focus:ring-2 focus:ring-(--ui-primary)/30 [appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none" aria-label="إجمالي السطر" title="يمكن تعديل المجموع وسيُعاد حساب سعر الوحدة" />
                                </td>

                                <td class="px-3 py-2 text-center">
                                    <button
                                        type="button"
                                        wire:click="removeItem('{{ $key }}')"
                                        class="rounded-lg p-1.5 text-(--ui-danger-text) transition hover:bg-(--ui-danger-soft)"
                                        title="حذف السطر"
                                        aria-label="حذف السطر"
                                    >
                                        <flux:icon.trash class="size-5" />
                                    </button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>

                    {{-- سطر إدخال صنف جديد --}}
                    <tfoot class="sticky bottom-0 z-20">
                        <tr data-invoice-entry-row class="bg-wp-primary-soft [&>td]:shadow-[inset_0_2px_0_0_var(--color-wp-primary)]">
                            <td class="px-2 py-2 text-center">
                                <button type="button" x-on:click="$refs.productLookup?.focus(); $refs.productLookup?.select()" title="إضافة صنف (F9)" aria-label="إضافة صنف" class="wp-btn wp-btn-primary wp-btn-icon size-9">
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
                                        placeholder="الرقم أو الباركود"
                                        class="h-9 w-full rounded-md border border-wp-border-strong bg-(--ui-surface) px-3 pr-8 text-center text-sm font-bold text-(--ui-text) outline-none transition focus:border-(--ui-primary) focus:ring-2 focus:ring-(--ui-primary)/30"
                                    />
                                </div>
                            </td>

                            <td class="px-2 py-2">
                                <div class="relative">
                                    <flux:icon.magnifying-glass class="pointer-events-none absolute right-3 top-1/2 z-10 size-5 -translate-y-1/2 text-(--ui-text-muted)" />
                                    <button type="button" x-ref="priceHistoryTrigger" data-entry-price-history aria-label="أسعار الصنف والتكلفة (F2)" title="أسعار الصنف والتكلفة (F2)" @disabled(!$selectedProductId) x-on:click.stop="$dispatch('open-product-price-history', { productId: {{ $selectedProductId ?? 'null' }}, customerId: {{ $selectedCustomerId ?? 'null' }} })" class="absolute left-1.5 top-1/2 z-10 -translate-y-1/2 rounded-md border border-(--ui-primary)/30 bg-(--ui-primary-soft) px-2 py-1 text-xs font-bold text-(--ui-primary-text) hover:bg-(--ui-primary-soft) disabled:cursor-not-allowed disabled:opacity-40">الأسعار F2</button>
                                    <input
                                        id="product-name-input"
                                        x-ref="productSearch"
                                        type="text"
                                        wire:model.live.debounce.120ms="rowSearch"
                                        maxlength="120" x-on:input="productIndex = -1; productSearchOpen = true; updateSearchDirection($event.target); $nextTick(() => refreshResultClasses())" x-on:focus="productSearchOpen = true; updateSearchDirection($event.target)"
                                        autocomplete="off"
                                        aria-label="اسم الصنف"
                                        placeholder="اسم الصنف ثم Enter..."
                                        class="h-9 w-full rounded-md border border-wp-border-strong bg-(--ui-surface) pl-24 pr-10 text-sm font-bold text-(--ui-text) outline-none transition focus:border-(--ui-primary) focus:ring-2 focus:ring-(--ui-primary)/30"
                                    />
                                </div>
                            </td>

                            <td class="px-2 py-2 text-center font-mono text-sm font-semibold text-(--ui-text-secondary)">
                                {{ $selectedProductId ? number_format((float) $selectedStock, 2) : '—' }}
                            </td>

                            <td class="px-2 py-2">
                                <input
                                    x-ref="quantityInput"
                                    type="number"
                                    min="0.01"
                                    step="0.01"
                                    wire:model="selectedQuantity"
                                    aria-label="الكمية"
                                    x-on:focus="$event.target.select()"
                                    x-on:keydown.enter.prevent.stop="($refs.bonusInput ?? $refs.priceInput)?.focus(); ($refs.bonusInput ?? $refs.priceInput)?.select()"
                                    class="mx-auto block h-9 w-32 rounded-md border border-(--ui-border-strong) bg-(--ui-surface) px-2 text-center text-sm font-black text-(--ui-text) outline-none focus:border-(--ui-primary) focus:ring-2 focus:ring-(--ui-primary)/30"
                                />
                            </td>

                            @if ($showBonus)
                            <td class="px-2 py-2">
                                <input x-ref="bonusInput" data-entry-bonus type="number" min="0" step="0.01" wire:model="selectedBonus" aria-label="بونص" title="كمية مجانية تخرج من المخزون ولا تُحسب في السعر" x-on:focus="$event.target.select()" x-on:keydown.enter.prevent.stop="$refs.priceInput?.focus(); $refs.priceInput?.select()" class="mx-auto block h-9 w-20 rounded-md border border-(--ui-success)/30 bg-(--ui-surface) px-2 text-center text-sm font-black text-(--ui-success-text) outline-none focus:border-(--ui-success) focus:ring-2 focus:ring-(--ui-success)/30" />
                            </td>
                            @endif

                            <td class="px-2 py-2">
                                <input
                                    x-ref="priceInput"
                                    data-customer-price-target
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    wire:model="selectedPrice"
                                    aria-label="سعر الوحدة"
                                    x-on:focus="$event.target.select()"
                                    x-on:keydown.enter.prevent.stop="$refs.entryTotalInput?.focus(); $refs.entryTotalInput?.select()"
                                    class="mx-auto block h-9 w-28 rounded-md border border-(--ui-border-strong) bg-(--ui-surface) px-2 text-center text-sm font-black text-(--ui-text) outline-none focus:border-(--ui-primary) focus:ring-2 focus:ring-(--ui-primary)/30"
                                />
                            </td>


                            <td class="px-2 py-2">
                                <input
                                    x-ref="entryTotalInput"
                                    type="number"
                                    min="0"
                                    step="0.01"
                                    aria-label="إجمالي الصنف"
                                    data-entry-total
                                    x-effect="if (document.activeElement !== $el) $el.value = $wire.selectedProductId ? Math.max(0, Number($wire.selectedPrice) * Number($wire.selectedQuantity)).toFixed(2) : ''"
                                    x-on:blur="$el.value = $wire.selectedProductId ? Math.max(0, Number($wire.selectedPrice) * Number($wire.selectedQuantity)).toFixed(2) : ''"
                                    x-on:input="const total = Number($event.target.value); const quantity = Number($wire.selectedQuantity); if ($event.target.value !== '' && Number.isFinite(total) && total >= 0 && Number.isFinite(quantity) && quantity > 0) { $wire.selectedPrice = Math.round(total / quantity * 100) / 100; }"
                                    x-on:focus="$event.target.select()"
                                    wire:keydown.enter.prevent.stop="commitRowToCart"
                                    class="mx-auto block h-9 w-28 rounded-md border border-(--ui-border-strong) bg-(--ui-surface) px-2 text-center font-mono text-sm font-black text-(--ui-text) outline-none focus:border-(--ui-primary) focus:ring-2 focus:ring-(--ui-primary)/30"
                                />
                            </td>

                            <td class="px-2 py-2 text-center">
                                <button
                                    type="button"
                                    wire:click="commitRowToCart"
                                    title="إضافة السطر (Enter)"
                                    class="wp-btn wp-btn-save h-9 px-3 text-xs"
                                >
                                    @if ($editingCartKey !== null)
                                        حفظ التعديل
                                    @else
                                        <flux:icon.plus-circle class="size-4" /> إضافة
                                    @endif
                                </button>
                            </td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            @if ($editingCartKey !== null)
                <div class="order-first flex items-center justify-between gap-2 border-b border-(--ui-warning)/30 bg-(--ui-warning-soft) px-3 py-1.5 text-xs font-bold text-(--ui-warning-text)">
                    <span>اختر الصنف البديل للسطر المحدد، ثم احفظ التعديل.</span>
                    <button type="button" wire:click="cancelCartItemEdit" class="shrink-0 rounded px-2 py-1 text-(--ui-warning-text) hover:bg-(--ui-warning-soft)">إلغاء</button>
                </div>
            @endif

            @if (trim($rowSearch) !== '' && !$selectedProductId)
                <div data-invoice-search-results x-on:click="if ($event.target.closest('[data-product-result]')) productSearchOpen = false" x-bind:style="searchDropUp ? { bottom: searchOffset + 'px' } : { top: searchOffset + 'px' }" class="absolute right-12 z-50 w-[min(46rem,calc(100%-3rem))] overflow-hidden rounded-lg border border-(--ui-border) bg-(--ui-surface) shadow-2xl">
                    <div class="overflow-auto" x-ref="productResults" x-bind:style="{ maxHeight: searchMaxHeight + 'px' }">
                        @if ($productResults->isEmpty())
                            <div class="p-4 text-center text-sm font-bold text-(--ui-text-muted)">لا توجد أصناف مطابقة للبحث.</div>
                        @else
                        <table class="w-full text-right text-sm">
                            <thead data-wp-table-head class="sticky top-0 bg-wp-navy text-xs text-white"><tr><th class="p-2">رقم الصنف</th><th class="p-2">اسم الصنف</th><th class="p-2">السعر</th><th class="p-2">المخزون</th></tr></thead>
                            <tbody>
                                @foreach ($productResults as $product)
                                    @php
                                        $bp = $product->branchProducts->first();
                                        $resultPrice = $currentOrderType === 'pos'
                                            ? (float) ($bp?->retail_price ?? 0)
                                            : (float) ($bp?->wholesale_price > 0 ? $bp?->wholesale_price : ($bp?->retail_price ?? 0));
                                        $stock = (float) ($bp?->stock_quantity ?? 0);
                                    @endphp
                                    <tr wire:key="sales-product-result-{{ $product->id }}" data-product-result data-result-index="{{ $loop->index }}" x-on:mousedown.prevent wire:click="selectProduct({{ $product->id }})" wire:loading.attr="disabled" class="cursor-pointer border-t border-(--ui-border) hover:bg-(--ui-primary-soft)">
                                        <td class="p-2 font-mono">{{ $product->product_number ?? $product->id }}</td>
                                        <td class="p-2 font-bold">{{ $product->name }}</td>
                                        <td class="p-2 font-mono">{{ number_format($resultPrice, 2) }}</td>
                                        <td class="p-2 tabular-nums">{{ number_format($stock, 2) }}</td>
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
             أسفل الفاتورة
        ================================================================= --}}

        @php
            $invoiceGrossTotal = 0.0;
            $invoiceTotalQuantity = 0.0;

            foreach ($cart as $cartLine) {
                $invoiceGrossTotal += (float) ($cartLine['price'] ?? 0) * (float) ($cartLine['quantity'] ?? 0);
                $invoiceTotalQuantity += (float) ($cartLine['quantity'] ?? 0);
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

        <div data-sales-invoice-summary class="shrink-0 space-y-1.5 xl:mt-auto">

            {{-- سندات القبض المرتبطة --}}
            @if ($currentOrderId && $linkedReceipts->isNotEmpty())
                <div class="flex flex-wrap gap-1.5">
                    @foreach ($linkedReceipts as $linkedReceipt)
                        <a href="{{ route('tenant.receipts', ['voucher' => $linkedReceipt->id]) }}" class="wp-btn wp-btn-soft wp-btn-sm">
                            <flux:icon.receipt-percent class="size-3.5" />
                            تعديل سند القبض {{ $linkedReceipt->voucher_number }} — {{ number_format((float) $linkedReceipt->amount, 2) }}
                        </a>
                    @endforeach
                </div>
            @endif

            <div class="flex flex-col overflow-hidden rounded-lg border border-wp-border bg-(--ui-surface) shadow-sm sm:flex-row">
                {{-- الأرقام وحقول الخصم والضريبة --}}
                <div class="grid flex-1 grid-cols-2 divide-y divide-(--ui-border) sm:grid-cols-3 sm:divide-y-0 sm:divide-x sm:divide-x-reverse {{ $showTax ? 'xl:grid-cols-8' : 'xl:grid-cols-6' }}">
                    <div class="{{ $summaryCell }}">
                        <span class="{{ $summaryLabel }}">عدد الأصناف</span>
                        <span class="{{ $summaryValue }}">{{ count($cart) }}</span>
                    </div>
                    <div class="{{ $summaryCell }}">
                        <span class="{{ $summaryLabel }}">إجمالي الكمية</span>
                        <span class="{{ $summaryValue }}">{{ number_format($invoiceTotalQuantity, 2) }}</span>
                    </div>
                    <div class="{{ $summaryCell }}">
                        <span class="{{ $summaryLabel }}">إجمالي قبل الخصم</span>
                        <span class="{{ $summaryValue }}">{{ number_format($invoiceGrossTotal, 2) }}</span>
                    </div>
                    <label class="{{ $summaryCell }}">
                        <span class="{{ $summaryLabel }}">خصم إضافي</span>
                        {{-- Applied on Enter or leaving the field, so a decimal like «5.5» or «5,5» can be typed in full. --}}
                        <input type="text" inputmode="decimal" dir="ltr" autocomplete="off" data-invoice-discount
                            wire:key="sales-invoice-discount-{{ $discount }}" value="{{ $discount + 0 }}"
                            wire:change="setSummaryNumber('discount', $event.target.value)" class="{{ $summaryInput }} text-(--ui-danger-text)" />
                    </label>
                    <div class="{{ $summaryCell }} bg-(--ui-danger-soft)/60">
                        <span class="text-xs font-bold text-(--ui-danger-text)">الخصم الإجمالي</span>
                        <span class="font-mono text-base font-black tabular-nums text-(--ui-danger-text)">{{ number_format($invoiceTotalDiscount, 2) }}</span>
                    </div>
                    @if ($showTax)
                        <label class="{{ $summaryCell }}">
                            <span class="{{ $summaryLabel }}">نسبة الضريبة %</span>
                            <input type="text" inputmode="decimal" dir="ltr" autocomplete="off" data-invoice-tax-percent
                                wire:key="sales-invoice-tax-{{ $taxPercent }}" value="{{ $taxPercent + 0 }}"
                                wire:change="setSummaryNumber('taxPercent', $event.target.value)" class="{{ $summaryInput }} text-(--ui-text)" />
                        </label>
                        <div class="{{ $summaryCell }}">
                            <span class="{{ $summaryLabel }}">قيمة الضريبة المضمنة</span>
                            <span class="{{ $summaryValue }}">{{ number_format($taxAmount, 2) }}</span>
                        </div>
                    @endif
                    {{-- Like the purchase invoice: the note is typed right here and saved with the invoice. --}}
                    <label for="sales-invoice-notes" class="{{ $summaryCell }} col-span-2 sm:col-span-3 xl:col-span-1">
                        <span class="{{ $summaryLabel }}">ملاحظات</span>
                        <input id="sales-invoice-notes" type="text" wire:model="notes" @readonly($currentOrderId && ! $invoiceEditMode) placeholder="اختياري..." title="{{ $notes }}"
                            class="h-7 w-full rounded-md border border-wp-border-strong bg-(--ui-surface) px-2 text-xs font-semibold text-wp-text outline-none read-only:bg-wp-surface-alt focus:border-wp-primary focus:ring-2 focus:ring-wp-primary/20" />
                    </label>
                </div>

                {{-- الإجمالي النهائي --}}
                <div data-wp-grand-total class="flex shrink-0 flex-col justify-center border-s-[3px] border-(--ui-primary) bg-(--ui-primary-soft) px-4 py-1.5 text-(--ui-text) sm:min-w-52">
                    <div class="flex items-baseline justify-between gap-3">
                        <span class="text-xs font-black text-(--ui-primary-text)">الإجمالي النهائي</span>
                        <span class="font-mono text-xl font-black tabular-nums">{{ number_format($grandTotal, 2) }}</span>
                    </div>
                    @if ($currentOrderType === 'pos' && $posDeliveryFee > 0)
                        <div class="text-xs font-bold text-(--ui-text-secondary)">يشمل التوصيل: {{ number_format($posDeliveryFee, 2) }}</div>
                    @endif
                    @if ($accountBalanceAfterInvoice !== null)
                        <div class="flex justify-between gap-3 text-xs font-bold text-(--ui-text-secondary)">
                            <span>الرصيد بعد الفاتورة</span>
                            <span class="font-mono font-black text-(--ui-text)">{{ number_format($accountBalanceAfterInvoice, 2) }}</span>
                        </div>
                    @endif
                </div>
            </div>

        </div>

        </fieldset>

        {{-- ================================================================
             اختصارات لوحة المفاتيح
        ================================================================= --}}

        <div data-wp-shortcuts class="mt-2 flex shrink-0 flex-wrap items-center gap-x-4 gap-y-1.5 rounded-lg border border-(--ui-border) bg-(--ui-surface) px-3 py-1.5 text-xs font-semibold text-(--ui-text-secondary)">
            <span class="inline-flex items-center gap-1.5 text-(--ui-primary-text)"><flux:icon.question-mark-circle class="size-4" /> اختصارات لوحة المفاتيح</span>
            <span><kbd class="wp-kbd">Enter</kbd> إضافة سطر / التالي</span>
            <span><kbd class="wp-kbd">↑ ↓ ← →</kbd> التنقل بين الخانات</span>
            <span><kbd class="wp-kbd">F3</kbd> حفظ</span>
            <span><kbd class="wp-kbd">F6</kbd> حفظ وطباعة / طباعة المحفوظة</span>
            <span><kbd class="wp-kbd">Shift+F2</kbd> جديد</span>
            <span><kbd class="wp-kbd">F2</kbd> الأسعار</span>
            <span><kbd class="wp-kbd">F7</kbd> استعلام</span>
            <span><kbd class="wp-kbd">F8</kbd> سعر الزبون السابق / الزبون</span>
            <span><kbd class="wp-kbd">F9</kbd> الصنف</span>
            <span><kbd class="wp-kbd">Esc</kbd> إغلاق القوائم</span>
        </div>

        {{-- ================================================================
             Placeholder للطباعة
        ================================================================= --}}

        <div id="sales-print-template" class="hidden"></div>
    </div>
    @if ($showCustomerStatementModal)
        <div class="fixed inset-0 z-[90] flex items-center justify-center bg-(--ui-overlay) p-3" role="dialog" aria-modal="true" aria-label="كشف حساب الزبون" wire:key="sales-customer-statement-{{ $selectedCustomerId }}">
            <div class="flex max-h-[92vh] w-full max-w-5xl flex-col overflow-hidden rounded-lg border border-(--ui-border) bg-(--ui-surface) shadow-2xl" x-on:keydown.escape.window="$wire.closeCustomerStatement()">
                <div class="flex items-center justify-between gap-3 border-b border-(--ui-border) p-4">
                    <div>
                        <h2 class="text-lg font-black text-(--ui-text)">كشف حساب {{ $selectedCustomer?->name }}</h2>
                        <p class="mt-1 text-xs font-semibold text-(--ui-text-muted)">الحركات المسجلة للزبون ورصيده الحالي.</p>
                    </div>
                    <div class="flex items-center gap-2">
                        @if ($currentOrderId && $selectedCustomerId)
                            <a href="{{ route('tenant.receipts', ['party_id' => $selectedCustomerId, 'order_id' => $currentOrderId, 'amount' => max(0, $grandTotal - ($currentOrderType === 'pos' ? $posDeliveryFee : 0) - $linkedReceiptAmount), 'notes' => 'سند قبض لفاتورة '.$invoiceNumber]) }}" class="wp-btn wp-btn-save wp-btn-sm">إضافة سند قبض</a>
                        @endif
                        <button type="button" wire:click="closeCustomerStatement" class="rounded-lg border border-(--ui-border) px-3 py-2 text-sm font-black text-(--ui-text-secondary) hover:bg-(--ui-surface-alt)" aria-label="إغلاق">✕</button>
                    </div>
                </div>
                <div class="grid shrink-0 gap-2 border-b border-(--ui-border) p-4 sm:grid-cols-3">
                    <div class="rounded-lg bg-(--ui-surface-alt) p-3"><div class="text-xs font-bold text-(--ui-text-muted)">الرصيد الافتتاحي</div><div class="mt-1 font-mono font-black">{{ number_format($customerStatementOpeningBalance, 2) }}</div></div>
                    <div class="rounded-lg bg-(--ui-primary-soft) p-3"><div class="text-xs font-bold text-(--ui-primary-text)">الرصيد الحالي المسجل</div><div class="mt-1 font-mono font-black text-(--ui-primary-text)">{{ number_format($customerStatementCurrentBalance, 2) }}</div></div>
                    <div class="rounded-lg bg-(--ui-success-soft) p-3"><div class="text-xs font-bold text-(--ui-success-text)">الرصيد المحسوب من الحركات</div><div class="mt-1 font-mono font-black text-(--ui-success-text)">{{ number_format($customerStatementCalculatedBalance, 2) }}</div></div>
                </div>
                <div class="min-h-0 flex-1 overflow-auto">
                    <table class="w-full min-w-[680px] text-right text-sm">
                        <thead data-wp-table-head class="sticky top-0 bg-wp-navy text-white"><tr><th class="p-3">التاريخ</th><th class="p-3">البيان</th><th class="p-3">مدين</th><th class="p-3">دائن</th><th class="p-3">الرصيد</th></tr></thead>
                        <tbody class="divide-y divide-(--ui-border)">
                            <tr class="bg-(--ui-surface-alt) font-bold"><td class="p-3">—</td><td class="p-3">رصيد افتتاحي</td><td class="p-3">{{ $customerStatementOpeningBalance > 0 ? number_format($customerStatementOpeningBalance, 2) : '—' }}</td><td class="p-3">{{ $customerStatementOpeningBalance < 0 ? number_format(abs($customerStatementOpeningBalance), 2) : '—' }}</td><td class="p-3">{{ number_format($customerStatementOpeningBalance, 2) }}</td></tr>
                            @forelse ($customerStatementRows as $transaction)
                                <tr wire:key="sales-statement-row-{{ $loop->index }}"><td class="whitespace-nowrap p-3">{{ \Illuminate\Support\Carbon::parse($transaction['date'])->format('Y-m-d H:i') }}</td><td class="p-3">{{ $transaction['description'] }}</td><td class="p-3 tabular-nums">{{ $transaction['debit'] > 0 ? number_format($transaction['debit'], 2) : '—' }}</td><td class="p-3 tabular-nums">{{ $transaction['credit'] > 0 ? number_format($transaction['credit'], 2) : '—' }}</td><td class="p-3 font-bold tabular-nums">{{ number_format($transaction['balance'], 2) }}</td></tr>
                            @empty
                                <tr><td colspan="5" class="p-8 text-center font-semibold text-(--ui-text-muted)">لا توجد حركات بعد الرصيد الافتتاحي.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    @endif
    <livewire:product-price-history-modal :key="'sales-price-history-singleton'" />
    @if ($showCostModal && $canViewCost)
        @php
            $costLines = $this->costBreakdownLines();
            $linesProfit = array_sum(array_column($costLines, 'profit'));
            $hasIncludedTax = $taxAmount > 0;
            $netInvoiceDiscount = round($invoiceDiscount / (1 + $this->chargedTaxPercent() / 100), 2);
            $costCardCell = 'max-sm:flex max-sm:flex-col max-sm:gap-0.5 max-sm:p-0 max-sm:text-sm max-sm:before:font-sans max-sm:before:text-[11px] max-sm:before:font-bold max-sm:before:text-(--ui-text-secondary) max-sm:before:content-[attr(data-label)]';
        @endphp
        <div data-sales-cost-modal class="app-modal-overlay fixed inset-0 z-[120] flex items-end justify-center bg-(--ui-overlay) p-2 sm:items-center sm:p-4" x-data x-on:keydown.escape.window.stop="$wire.set('showCostModal', false)" wire:click.self="$set('showCostModal', false)">
            {{-- Arrow keys move a highlight between the item rows; they stay inside this window instead of reaching the invoice behind it. --}}
            {{-- Colours are set explicitly so a phone in dark mode never paints white text on this white window. --}}
            <div role="dialog" aria-modal="true" aria-labelledby="sales-cost-title" tabindex="-1" data-cost-modal-dialog class="flex max-h-[92dvh] w-full max-w-5xl flex-col overflow-hidden rounded-lg border border-(--ui-border) bg-(--ui-surface) text-(--ui-text) shadow-2xl outline-none [color-scheme:light] sm:max-h-[90vh]" dir="rtl"
                x-data="{
                    activeLine: 0,
                    lineCount: {{ count($costLines) }},
                    moveLine(target) {
                        if (this.lineCount === 0) return;
                        this.activeLine = Math.max(0, Math.min(this.lineCount - 1, target));
                        this.$refs.costLines?.children[this.activeLine]?.scrollIntoView({ block: 'nearest' });
                    },
                }"
                x-init="$nextTick(() => $el.focus())"
                x-on:keydown.arrow-down.prevent.stop="moveLine(activeLine + 1)"
                x-on:keydown.arrow-up.prevent.stop="moveLine(activeLine - 1)"
                x-on:keydown.page-down.prevent.stop="moveLine(activeLine + 10)"
                x-on:keydown.page-up.prevent.stop="moveLine(activeLine - 10)"
                x-on:keydown.home.prevent.stop="moveLine(0)"
                x-on:keydown.end.prevent.stop="moveLine(lineCount - 1)"
                x-on:keydown.arrow-left.stop
                x-on:keydown.arrow-right.stop>
                <div class="flex items-center justify-between bg-wp-navy px-5 py-3 text-white">
                    <h2 id="sales-cost-title" class="text-base font-black">تحليل التكلفة والربح</h2>
                    <button type="button" wire:click="$set('showCostModal', false)" aria-label="إغلاق" class="flex size-11 items-center justify-center rounded-lg hover:bg-white/10">✕</button>
                </div>
                <div class="min-h-0 flex-1 overflow-auto bg-(--ui-surface) p-3 max-sm:bg-(--ui-surface-alt)">
                    {{-- Below the sm breakpoint each item becomes a card: its number and name on top, then labelled figures. --}}
                    <table class="pos-cost-table w-full text-right text-sm text-(--ui-text) max-sm:block">
                        <thead data-wp-table-head class="sticky top-0 bg-wp-navy text-xs font-bold text-white max-sm:hidden">
                            <tr>
                                <th class="p-2">#</th>
                                <th class="p-2">الصنف</th>
                                <th class="p-2 text-center">الكمية</th>
                                @if ($showBonus)<th class="p-2 text-center">بونص</th>@endif
                                <th class="p-2 text-center">سعر البيع</th>
                                <th class="p-2 text-center">تكلفة الوحدة</th>
                                <th class="p-2 text-center">المجموع</th>
                                @if ($hasIncludedTax)<th class="p-2 text-center">بدون ضريبة</th>@endif
                                <th class="p-2 text-center">إجمالي التكلفة</th>
                                <th class="p-2 text-center">الربح</th>
                                <th class="p-2 text-center">نسبة الربح</th>
                            </tr>
                        </thead>
                        <tbody x-ref="costLines" class="divide-y divide-(--ui-border) max-sm:block max-sm:space-y-2 max-sm:divide-y-0">
                            @foreach ($costLines as $line)
                                <tr data-cost-line x-on:click="activeLine = {{ $loop->index }}" class="cursor-pointer bg-(--ui-surface) max-sm:grid max-sm:grid-cols-4 max-sm:gap-x-1 max-sm:gap-y-2 max-sm:rounded-lg max-sm:border max-sm:border-(--ui-border) max-sm:p-3 max-sm:shadow-sm" x-bind:class="activeLine === {{ $loop->index }} ? 'bg-(--ui-primary-soft) outline outline-2 -outline-offset-2 outline-(--ui-primary) max-sm:outline-0' : 'hover:bg-(--ui-surface-alt)'" x-bind:aria-selected="activeLine === {{ $loop->index }}">
                                    <td class="p-2 font-mono text-(--ui-text-secondary) max-sm:p-0 max-sm:text-xs">{{ $loop->iteration }}</td>
                                    <td class="p-2 font-bold text-(--ui-text) max-sm:col-span-3 max-sm:p-0">{{ $line['name'] }}</td>
                                    <td data-label="الكمية" class="p-2 text-center font-mono text-(--ui-text) {{ $costCardCell }}">{{ number_format($line['quantity'], 2) }}</td>
                                    @if ($showBonus)<td data-label="بونص" class="p-2 text-center font-mono text-(--ui-text-secondary) {{ $costCardCell }}">{{ number_format($line['bonus'], 2) }}</td>@endif
                                    <td data-label="سعر البيع" class="p-2 text-center font-mono text-(--ui-text) {{ $costCardCell }}">{{ number_format($line['price'], 2) }}</td>
                                    <td data-label="تكلفة الوحدة" class="p-2 text-center font-mono text-(--ui-text) {{ $costCardCell }}">{{ number_format($line['cost'], 2) }}</td>
                                    <td data-label="المجموع" class="p-2 text-center font-mono text-(--ui-text) {{ $costCardCell }}">{{ number_format($line['line_total'], 2) }}</td>
                                    @if ($hasIncludedTax)<td data-cost-line-net data-label="بدون ضريبة" class="p-2 text-center font-mono text-(--ui-text-secondary) {{ $costCardCell }}">{{ number_format($line['net_total'], 2) }}</td>@endif
                                    <td data-label="إ. التكلفة" class="p-2 text-center font-mono text-(--ui-danger-text) {{ $costCardCell }}">{{ number_format($line['line_cost'], 2) }}</td>
                                    <td data-cost-line-profit data-label="الربح" class="p-2 text-center font-mono font-black {{ $line['profit'] >= 0 ? 'text-(--ui-success-text)' : 'text-(--ui-danger-text)' }} {{ $costCardCell }}" dir="ltr">{{ number_format($line['profit'], 2) }}</td>
                                    <td data-label="نسبة الربح" class="p-2 text-center font-mono text-xs {{ $line['profit'] >= 0 ? 'text-(--ui-success-text)' : 'text-(--ui-danger-text)' }} {{ $costCardCell }}" dir="ltr">{{ $line['net_total'] > 0 ? number_format($line['profit'] / $line['net_total'] * 100, 1).'%' : '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="grid shrink-0 grid-cols-1 gap-x-6 gap-y-1.5 border-t border-(--ui-border) bg-(--ui-surface-alt) px-4 py-3 text-sm font-bold text-(--ui-text) min-[420px]:grid-cols-2 sm:grid-cols-4 sm:px-5">
                    <div class="flex justify-between gap-2"><span class="text-(--ui-text-secondary)">إجمالي التكلفة</span><span class="font-mono text-(--ui-danger-text)">{{ number_format($totalCost, 2) }}</span></div>
                    <div class="flex justify-between gap-2"><span class="text-(--ui-text-secondary)">ربح الأصناف</span><span class="font-mono" dir="ltr">{{ number_format($linesProfit, 2) }}</span></div>
                    @if ($invoiceDiscount > 0)
                        <div class="flex justify-between gap-2"><span class="text-(--ui-text-secondary)">− خصم إضافي{{ $hasIncludedTax ? ' (بدون ضريبة)' : '' }}</span><span class="font-mono">{{ number_format($netInvoiceDiscount, 2) }}</span></div>
                    @endif
                    @if ($hasIncludedTax)
                        <div data-cost-modal-tax class="flex justify-between gap-2"><span class="text-(--ui-text-secondary)">الضريبة المضمنة (للعلم)</span><span class="font-mono text-(--ui-text-secondary)">{{ number_format($taxAmount, 2) }}</span></div>
                    @endif
                    <div data-cost-modal-profit class="flex justify-between gap-2"><span class="text-(--ui-text)">صافي الربح</span><span class="font-mono font-black {{ $profit >= 0 ? 'text-(--ui-success-text)' : 'text-(--ui-danger-text)' }}" dir="ltr">{{ number_format($profit, 2) }}</span></div>
                </div>
                <div class="flex shrink-0 items-center justify-between gap-3 border-t border-(--ui-border) bg-(--ui-surface) px-5 py-3">
                    <span data-cost-modal-keys class="text-xs font-bold text-(--ui-text-secondary) max-sm:hidden">↑ ↓ للتنقل بين الأصناف · Home / End أول وآخر صنف · Esc إغلاق</span>
                    <button type="button" wire:click="$set('showCostModal', false)" class="wp-btn wp-btn-secondary min-h-11 max-sm:w-full">إغلاق</button>
                </div>
            </div>
        </div>
    @endif
    @include('pages.tenant.accounting.partials.receipt-customer-modal')
    @include('pages.tenant.pos.partials.convert-to-quote-modal')
    {{-- Deleting an invoice with receipt vouchers: delete them too, or keep them as standalone vouchers. --}}
    @if ($showDeleteReceiptsModal)
        <div data-delete-receipts-modal class="app-modal-overlay fixed inset-0 z-[120] flex items-center justify-center bg-(--ui-overlay) p-4" x-data x-on:keydown.escape.window.stop="$wire.set('showDeleteReceiptsModal', false)" wire:click.self="$set('showDeleteReceiptsModal', false)">
            <div role="dialog" aria-modal="true" aria-labelledby="delete-receipts-title" class="w-full max-w-md rounded-lg border border-(--ui-border) bg-(--ui-surface) p-5 shadow-2xl" dir="rtl">
                <div class="mb-3 flex items-center justify-between">
                    <h2 id="delete-receipts-title" class="flex items-center gap-2 text-lg font-black text-(--ui-text)">
                        <flux:icon.trash class="size-5 text-(--ui-danger-text)" /> حذف الفاتورة {{ $invoiceNumber }}
                    </h2>
                    <button type="button" wire:click="$set('showDeleteReceiptsModal', false)" aria-label="إغلاق" class="rounded-lg p-2 text-(--ui-text-muted) hover:bg-(--ui-surface-sunken)">✕</button>
                </div>
                <p class="mb-4 text-sm font-semibold text-(--ui-text-secondary)">
                    مرتبط بهذه الفاتورة {{ $linkedReceipts->count() }} سند قبض بمبلغ {{ number_format($linkedReceiptAmount, 2) }}. هل تريد حذف سندات القبض أيضاً؟
                    إذا اخترت «لا» تبقى سندات عادية للزبون غير مرتبطة بأي فاتورة.
                </p>
                <div class="flex flex-wrap justify-end gap-2">
                    <button type="button" wire:click="$set('showDeleteReceiptsModal', false)" class="rounded-lg border border-(--ui-border) px-4 py-2 text-sm font-black text-(--ui-text-secondary) hover:bg-(--ui-surface-alt)">إلغاء</button>
                    <button type="button" data-delete-keep-receipts wire:click="deleteInvoice(false)" wire:loading.attr="disabled" class="rounded-lg border border-(--ui-border-strong) bg-(--ui-surface) px-4 py-2 text-sm font-black text-(--ui-text) hover:bg-(--ui-surface-alt) disabled:opacity-50">لا، أبقِ السندات</button>
                    <button type="button" data-delete-with-receipts wire:click="deleteInvoice(true)" wire:loading.attr="disabled" class="rounded-lg bg-(--ui-danger) px-4 py-2 text-sm font-black text-white hover:bg-(--ui-danger-hover) disabled:opacity-50">نعم، احذف السندات</button>
                </div>
            </div>
        </div>
    @endif
    {{-- The delivery window: who and where a delivery invoice goes (its notes are typed in the summary at the bottom). --}}
    @if ($showNotesModal && ($noteDelivery = $this->currentDeliveryDetails()))
        <div data-sales-notes-modal class="app-modal-overlay fixed inset-0 z-[120] flex items-center justify-center bg-(--ui-overlay) p-4" x-data x-on:keydown.escape.window.stop="$wire.set('showNotesModal', false)" wire:click.self="$set('showNotesModal', false)">
            <div role="dialog" aria-modal="true" aria-labelledby="sales-notes-title" class="w-full max-w-lg rounded-lg border border-(--ui-border) bg-(--ui-surface) p-5 shadow-2xl" dir="rtl">
                <div class="mb-3 flex items-center justify-between">
                    <h2 id="sales-notes-title" class="flex items-center gap-2 text-lg font-black text-(--ui-text)">
                        <flux:icon.truck class="size-5 text-(--ui-primary-text)" /> بيانات التوصيل

                    </h2>
                    <button type="button" wire:click="$set('showNotesModal', false)" aria-label="إغلاق" class="rounded-lg p-2 text-(--ui-text-muted) hover:bg-(--ui-surface-sunken)">✕</button>
                </div>
                <dl data-sales-delivery-details class="mb-4 grid grid-cols-2 gap-2 rounded-lg border border-(--ui-primary)/30 bg-(--ui-primary-soft)/60 p-3 text-sm">
                        <div><dt class="text-xs font-bold text-(--ui-text-muted)">المستلم</dt><dd class="font-black text-(--ui-text)">{{ $noteDelivery['name'] ?: '—' }}</dd></div>
                        <div><dt class="text-xs font-bold text-(--ui-text-muted)">الهاتف</dt><dd class="font-mono font-bold text-(--ui-text)" dir="ltr">{{ $noteDelivery['phone'] ?: '—' }}</dd></div>
                        <div class="col-span-2"><dt class="text-xs font-bold text-(--ui-text-muted)">العنوان</dt><dd class="font-bold text-(--ui-text)">{{ $noteDelivery['address'] ?: '—' }}</dd></div>
                        <div><dt class="text-xs font-bold text-(--ui-text-muted)">شركة التوصيل</dt><dd class="font-bold text-(--ui-text)">{{ $noteDelivery['company'] ?: '—' }}</dd></div>
                        <div><dt class="text-xs font-bold text-(--ui-text-muted)">رسوم التوصيل</dt><dd class="font-mono font-black text-(--ui-primary-text)">{{ number_format($noteDelivery['fee'], 2) }}</dd></div>
                    </dl>
                @if (filled($notes))
                    <div data-sales-delivery-notes class="rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) p-3 text-sm">
                        <div class="text-xs font-bold text-(--ui-text-muted)">ملاحظات الفاتورة</div>
                        <p class="whitespace-pre-line font-semibold text-(--ui-text)">{{ $notes }}</p>
                    </div>
                @endif
                <div class="mt-4 flex justify-end">
                    <button type="button" wire:click="$set('showNotesModal', false)" class="rounded-lg bg-(--ui-primary) px-5 py-2 text-sm font-black text-white hover:bg-(--ui-primary-hover)">تم</button>
                </div>
            </div>
        </div>
    @endif
</flux:main>

<style>
    /* Strong highlight for the item row being edited, as in the purchase invoice. */
    tr[data-invoice-row]:focus-within { background: #bfdbfe !important; outline: 2px solid #2563eb; outline-offset: -2px; }
    tr[data-invoice-row]:focus-within td { background: transparent !important; }
    tr[data-invoice-row]:focus-within input { border-color: #2563eb !important; background: #eff6ff !important; }
    tr[data-invoice-row]:focus-within [data-price-history-button] { color: #1d4ed8 !important; }
</style>

@script
<script>
    Alpine.data('salesInvoiceKeyboard', () => ({
        productIndex: -1,
        customerIndex: -1,
        replacementIndex: -1,
        resultRefreshTimer: null,
        keyboardController: null,
        searchDropUp: false,
        searchMaxHeight: 320,
        searchOffset: 0,
        knownItemRows: 0,

        init() {
            if (this.keyboardController && !this.keyboardController.signal.aborted) return;

            this.keyboardController = new AbortController();
            window.addEventListener('keydown', (event) => this.globalKeydown(event), {
                signal: this.keyboardController.signal,
            });

            // Like the purchase invoice: clicking anywhere on an item row activates it,
            // on the clicked field's column or on the quantity.
            this.$el.addEventListener('click', (event) => {
                const row = event.target.closest?.('tr[data-invoice-row]');
                if (!row || !this.$el.contains(row)) return;
                if (event.target.closest('button, a, input, select, textarea, [contenteditable="true"]')) return;
                const input = event.target.closest('td')?.querySelector('[data-grid-input]')
                    ?? row.querySelector('[data-grid-input][data-col="0"]');
                if (!input || input.disabled) return;
                input.focus({ preventScroll: true });
                input.select();
            }, { signal: this.keyboardController.signal });

            this.fitToViewport();
            this.$nextTick(() => this.fitToViewport());
            window.addEventListener('resize', () => this.fitToViewport(), { signal: this.keyboardController.signal });
            window.addEventListener('load', () => this.fitToViewport(), { signal: this.keyboardController.signal });
            setTimeout(() => this.fitToViewport(), 300);

            this.$nextTick(() => setTimeout(() => {
                const input = this.$el.querySelector('#customer-search-input') ?? this.$el.querySelector('#product-code-input');
                if (this.$el.isConnected) input?.focus({ preventScroll: true });
            }, 120));

            this.refreshResultClasses();

            Livewire.on('focus-product-search', () => {
                this.$nextTick(() => requestAnimationFrame(() => {
                    const input = this.$el.querySelector('#product-code-input');
                    if (!input || !this.$el.contains(input)) return;

                    input.focus({ preventScroll: true });
                    input.select();
                    this.scrollItemsToNewest();
                }));
            });

            Livewire.on('focus-quantity', () => {
                setTimeout(() => {
                    const input = this.entryRef('quantityInput');
                    if (input) {
                        input.focus();
                        input.select();
                    }
                }, 60);
            });

            Livewire.on('focus-customer-search', () => {
                setTimeout(() => {
                    const input = this.$el.querySelector('#customer-search-input');
                    if (input) {
                        input.focus();
                        input.select();
                    }
                }, 60);
            });

            Livewire.on('focus-invoice-search', () => {
                setTimeout(() => {
                    const input = this.entryRef('invoiceSearch');
                    if (input) {
                        input.focus();
                        input.select();
                    }
                }, 60);
            });

            Livewire.hook('morph.updated', ({ el }) => {
                if (!this.$el.isConnected || !this.$el.contains(el)) return;
                clearTimeout(this.resultRefreshTimer);
                this.resultRefreshTimer = setTimeout(() => this.refreshResultClasses(), 10);
            });
        },

        destroy() {
            clearTimeout(this.resultRefreshTimer);
            this.keyboardController?.abort();
        },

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

        isTypingElement(element) {
            if (!element) return false;

            return element.matches('input, textarea, select, button, [contenteditable="true"]');
        },

        productResults() {
            return Array.from(this.$root.querySelectorAll('[data-product-result]')).filter(element => element.getClientRects().length > 0);
        },

        customerResults() {
            return Array.from(this.$root.querySelectorAll('[data-customer-result]')).filter(element => element.getClientRects().length > 0);
        },

        replacementResults() {
            return Array.from(this.$root.querySelectorAll('[data-replacement-result]')).filter(element => element.getClientRects().length > 0);
        },

        refreshResultClasses() {
            const products = this.productResults();
            const customers = this.customerResults();
            const replacements = this.replacementResults();
            this.replacementIndex = Math.min(this.replacementIndex, replacements.length - 1);
            replacements.forEach((element, index) => {
                element.classList.toggle('search-result-active', index === this.replacementIndex);
            });

            products.forEach((element, index) => {
                element.classList.toggle('search-result-active', index === this.productIndex);
                element.classList.toggle('ring-1', index === this.productIndex);
                element.classList.toggle('ring-inset', index === this.productIndex);
                element.classList.toggle('ring-(--ui-primary)/30', index === this.productIndex);
            });

            customers.forEach((element, index) => {
                element.classList.toggle('search-result-active', index === this.customerIndex);
                element.classList.toggle('ring-1', index === this.customerIndex);
                element.classList.toggle('ring-inset', index === this.customerIndex);
                element.classList.toggle('ring-(--ui-border-strong)', index === this.customerIndex);
            });
        },

        moveResult(type, direction) {
            const list = type === 'product'
                ? this.productResults()
                : type === 'replacement' ? this.replacementResults() : this.customerResults();

            if (!list.length) return;

            const key = type === 'product' ? 'productIndex' : type === 'replacement' ? 'replacementIndex' : 'customerIndex';
            this[key] = direction > 0
                ? Math.min(list.length - 1, this[key] + 1)
                : Math.max(0, this[key] < 0 ? list.length - 1 : this[key] - 1);

            this.refreshResultClasses();

            list[this[key]]?.scrollIntoView({
                block: 'nearest',
                behavior: 'smooth'
            });
        },

        clickCurrentResult(type) {
            const list = type === 'product'
                ? this.productResults()
                : type === 'replacement' ? this.replacementResults() : this.customerResults();

            if (!list.length) return false;

            const key = type === 'product' ? 'productIndex' : type === 'replacement' ? 'replacementIndex' : 'customerIndex';
            const selected = list[this[key]] ?? (this[key] < 0 ? list[0] : null);
            if (!selected || selected.disabled) return false;

            selected.click();
            return true;
        },

        rowInputs() {
            return Array.from(this.$el.querySelectorAll('[data-grid-input]'))
                .filter((element) => element.getClientRects().length > 0);
        },

        gridInput(row, column) {
            return this.rowInputs().find((element) =>
                Number(element.dataset.row) === row && Number(element.dataset.col) === column
            ) ?? null;
        },

        /** Quantity, bonus and price, as in the purchase invoice; the line total is reached by click. */
        get gridColumns() {
            // The bonus column (1) is left out in branches that hide the bonus.
            return [0, 1, 2].filter((column) => this.rowInputs().some((element) => Number(element.dataset.col) === column));
        },

        focusGridInput(target) {
            if (!target) return false;
            target.focus({ preventScroll: true });
            target.select();
            const row = target.closest('tr');
            if (row) {
                // Clear of the sticky header and entry row, so the chosen item stays visible.
                window.revealInvoiceRow ? window.revealInvoiceRow(row) : row.scrollIntoView({ block: 'nearest', inline: 'nearest' });
            }
            return true;
        },

        moveGridInput(element, direction, axis) {
            const row = Number(element.dataset.row);
            const col = Number(element.dataset.col);

            if (axis === 'row') {
                // Up and down change the item row and stay on its first or last row at the ends.
                this.focusGridInput(this.gridInput(row + direction, col));

                return;
            }

            const position = this.gridColumns.indexOf(col);
            const nextColumn = this.gridColumns[(position < 0 ? this.gridColumns.length : position) + direction];
            if (nextColumn !== undefined) {
                this.focusGridInput(this.gridInput(row, nextColumn));
            }
        },

        focusNextGridInput(element) {
            const row = Number(element.dataset.row);
            const position = this.gridColumns.indexOf(Number(element.dataset.col));

            if (position >= 0 && position < this.gridColumns.length - 1
                && this.focusGridInput(this.gridInput(row, this.gridColumns[position + 1]))) {
                return;
            }

            if (!this.focusGridInput(this.gridInput(row + 1, this.gridColumns[0]))) {
                this.entryRef('productLookup')?.focus();
                this.entryRef('productLookup')?.select();
            }
        },

        closeSuggestions() {
            this.$wire.set('rowSearch', '');
            this.$wire.set('customerSearch', '');
        },

        globalKeydown(event) {
            const key = event.key;
            const target = event.target;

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
                this.$wire.toggleInvoiceSearch();
                return;
            }

            if (key === 'F8') {
                event.preventDefault();
                if (target?.matches?.('[data-customer-price-target]')) {
                    const priceInput = target;
                    const cartKey = priceInput.dataset.cartKey || null;

                    this.$wire.applyLastCustomerPrice(cartKey).then((price) => {
                        if (price !== null && document.activeElement === priceInput) {
                            priceInput.value = Number(price).toFixed(2);
                        }
                    });

                    return;
                }

                const input = this.$el.querySelector('#customer-search-input');
                input?.focus({ preventScroll: true });
                input?.select();
                return;
            }

            if (key === 'F9') {
                event.preventDefault();
                const input = this.$el.querySelector('#product-code-input');
                input?.focus({ preventScroll: true });
                input?.select();
                return;
            }

            if ((event.ctrlKey || event.metaKey) && key.toLowerCase() === 's') {
                event.preventDefault();
                this.$wire.saveInvoice();
                return;
            }

            if (key === 'Escape') {
                const hasProductResults = this.productResults().length > 0;
                const hasCustomerResults = this.customerResults().length > 0;

                if (hasProductResults || hasCustomerResults) {
                    event.preventDefault();
                    this.closeSuggestions();
                }

                return;
            }

            const productCodeInput = target?.matches?.('#product-code-input') ?? false;
            const productNameInput = target?.matches?.('#product-name-input') ?? false;
            const customerInput = target?.matches?.('#customer-search-input') ?? false;

            if (productCodeInput && key === 'Enter') {
                event.preventDefault();
                // No barcode typed: Enter moves on to the item name.
                if (target.value.trim() === '') {
                    const nameInput = this.$el.querySelector('#product-name-input');
                    nameInput?.focus();
                    nameInput?.select();
                    return;
                }
                this.$wire.selectProductByBarcode(target.value, true).then((barcodeMatched) => {
                    if (barcodeMatched) {
                        this.productIndex = -1;
                    }
                });
                return;
            }

            if (productNameInput) {
                if (key === 'ArrowDown') {
                    event.preventDefault();
                    this.moveResult('product', 1);
                    return;
                }

                if (key === 'ArrowUp') {
                    event.preventDefault();
                    this.moveResult('product', -1);
                    return;
                }

                if (key === 'Enter') {
                    event.preventDefault();
                    this.$wire.selectProductByBarcode(target.value, true).then((barcodeMatched) => {
                        if (barcodeMatched) {
                            this.productIndex = -1;
                            return;
                        }

                        const products = this.productResults();
                        if (this.productIndex >= 0 && products[this.productIndex]) {
                            products[this.productIndex].click();
                        }
                    });
                    return;
                }
            }

            if (customerInput) {
                if (key === 'ArrowDown') {
                    event.preventDefault();
                    this.moveResult('customer', 1);
                    return;
                }

                if (key === 'ArrowUp') {
                    event.preventDefault();
                    this.moveResult('customer', -1);
                    return;
                }

                if (key === 'Enter') {
                    const clicked = this.clickCurrentResult('customer');

                    if (clicked) {
                        event.preventDefault();
                    }

                    return;
                }
            }

            if (target?.matches('[data-grid-input]')) {
                if (key === 'ArrowDown') {
                    event.preventDefault();
                    this.moveGridInput(target, 1, 'row');
                    return;
                }

                if (key === 'ArrowUp') {
                    event.preventDefault();
                    this.moveGridInput(target, -1, 'row');
                    return;
                }

                // Right-to-left: Right moves to the field on the right (quantity side), Left to the left.
                if (key === 'ArrowRight') {
                    event.preventDefault();
                    this.moveGridInput(target, -1, 'col');
                    return;
                }

                if (key === 'ArrowLeft') {
                    event.preventDefault();
                    this.moveGridInput(target, 1, 'col');
                    return;
                }

                if (key === 'Enter') {
                    event.preventDefault();
                    this.focusNextGridInput(target);
                    return;
                }
            }

            if (!this.isTypingElement(target)) {
                if (key === 'ArrowDown') {
                    event.preventDefault();
                    this.entryRef('productLookup')?.focus();
                    this.entryRef('productLookup')?.select();
                }
            }
        }
    }));

    Livewire.on('print-sales-invoice', ({ invoice }) => {
        if (!invoice) return;
        if (invoice.pdf_url && window.printPdf) { window.printPdf(invoice.pdf_url, invoice.file_title); return; }

        const items = Array.isArray(invoice.items) ? invoice.items : [];

        const itemRows = items.map((item, index) => `
            <tr>
                <td>${index + 1}</td>
                <td class="num" data-print-product-number>${escapeHtml(item.product_number ?? '')}</td>
                <td>${escapeHtml(item.name ?? '')}</td>
                <td class="num">${Number(item.quantity ?? 0).toFixed(2)}${Number(item.bonus ?? 0) > 0 ? '<br><small data-print-bonus>+ ' + Number(item.bonus).toFixed(2) + ' بونص</small>' : ''}</td>
                <td class="num">${Number(item.price ?? 0).toFixed(2)}</td>
                <td class="num">${Number(item.discount ?? 0).toFixed(2)}</td>
                <td class="num">${Number(item.total ?? 0).toFixed(2)}</td>
            </tr>
        `).join('');

        const html = `
            <!doctype html>
            <html lang="ar" dir="rtl">
            <head>
                <meta charset="utf-8">
                <title>${escapeHtml(invoice.file_title ?? ('فاتورة مبيعات - ' + (invoice.number ?? '')))}</title>
                <style>
                    * { box-sizing: border-box; }
                    body { margin: 0; padding: 18mm; font-family: Tahoma, Arial, sans-serif; color: #111827; background: #fff; }
                    .page { max-width: 920px; margin: 0 auto; }
                    .header { display: flex; justify-content: space-between; gap: 24px; padding-bottom: 18px; border-bottom: 2px solid #111827; }
                    .title { font-size: 26px; font-weight: 900; }
                    .meta { margin-top: 8px; font-size: 12px; line-height: 1.8; color: #4b5563; }
                    .box-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin: 18px 0; }
                    .box { border: 1px solid #d1d5db; border-radius: 10px; padding: 12px; }
                    .label { font-size: 10px; font-weight: 700; color: #6b7280; }
                    .value { margin-top: 5px; font-size: 14px; font-weight: 900; }
                    table { width: 100%; border-collapse: collapse; margin-top: 16px; }
                    th, td { border: 1px solid #d1d5db; padding: 8px; font-size: 11px; }
                    th { background: #f3f4f6; font-weight: 900; }
                    .num { text-align: center; font-family: Arial, sans-serif; }
                    .summary { width: 360px; margin-top: 16px; margin-right: auto; }
                    .summary-row { display: flex; justify-content: space-between; gap: 12px; padding: 7px 0; border-bottom: 1px solid #e5e7eb; font-size: 12px; }
                    .total { font-size: 18px; font-weight: 900; padding-top: 10px; }
                    .notes { margin-top: 20px; padding-top: 12px; border-top: 1px solid #d1d5db; font-size: 11px; white-space: pre-wrap; }
                    @page { size: A4; margin: 10mm; }
                    @media print { body { padding: 0; } }
                </style>
            </head>
            <body>
                <div class="page">
                    <div class="header">
                        <div>
                            <div data-invoice-store-name style="font-size:20px;font-weight:700;margin-bottom:8px">${escapeHtml(invoice.store_name ?? '')}</div>
                            <div class="title">فاتورة مبيعات</div>
                            <div class="meta">
                                رقم الفاتورة: <strong>${escapeHtml(invoice.number ?? '')}</strong><br>
                                التاريخ: <strong>${escapeHtml(invoice.date ?? '')}</strong>
                            </div>
                        </div>
                        <div style="text-align:left">
                            <div class="label">الزبون</div>
                            <div class="value">${escapeHtml(invoice.customer ?? 'زبون نقدي')}</div>
                            ${invoice.phone ? `<div class="meta">${escapeHtml(invoice.phone)}</div>` : ''}
                        </div>
                    </div>

                    <table>
                        <thead>
                            <tr>
                                <th style="width:40px">#</th>
                                <th style="width:110px">رقم الصنف</th>
                                <th>الصنف</th>
                                <th style="width:85px">الكمية</th>
                                <th style="width:100px">السعر</th>
                                <th style="width:90px">الخصم</th>
                                <th style="width:110px">الإجمالي</th>
                            </tr>
                        </thead>
                        <tbody>${itemRows}</tbody>
                    </table>

                    <div class="summary" data-invoice-balance-summary>
                        <div class="summary-row"><span>المجموع</span><strong>${Number(invoice.summary?.total ?? 0).toFixed(2)}</strong></div>
                        <div class="summary-row"><span>الخصم</span><strong>${Number(invoice.summary?.discount ?? 0).toFixed(2)}</strong></div>
                        <div class="summary-row"><span>دفعة</span><strong>${Number(invoice.summary?.payment ?? 0).toFixed(2)}</strong></div>
                        ${invoice.summary?.previous_balance != null ? `<div class="summary-row"><span>رصيد سابق</span><strong>${Number(invoice.summary.previous_balance).toFixed(2)}</strong></div>` : ''}
                        ${invoice.summary?.new_balance != null ? `<div class="total summary-row"><span>رصيد جديد</span><strong>${Number(invoice.summary.new_balance).toFixed(2)}</strong></div>` : ''}
                    </div>

                    ${invoice.notes ? `<div class="notes"><strong>ملاحظات:</strong><br>${escapeHtml(invoice.notes)}</div>` : ''}
                </div>

                <script>
                    window.onload = function () {
                        setTimeout(function () { window.print(); }, 200);
                    };
                <\/script>
            </body>
            </html>
        `;

        const printWindow = window.open('', '_blank', 'width=1000,height=900');

        if (!printWindow) {
            return;
        }

        printWindow.document.open();
        printWindow.document.write(html);
        printWindow.document.close();
    });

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

    function escapeHtml(value) {
        return String(value ?? '')
            .replaceAll('&', '&amp;')
            .replaceAll('<', '&lt;')
            .replaceAll('>', '&gt;')
            .replaceAll('"', '&quot;')
            .replaceAll("'", '&#039;');
    }
</script>
@endscript
