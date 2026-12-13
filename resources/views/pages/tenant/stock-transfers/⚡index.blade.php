<?php

use App\Models\Branch;

use App\Models\BranchProduct;

use App\Models\Product;

use App\Models\StockTransfer;

use App\Models\StockTransferItem;

use Illuminate\Support\Facades\Auth;

use Illuminate\Support\Facades\DB;

use Illuminate\Validation\Rule;

use Livewire\Component;

use Livewire\WithPagination;

return new class extends Component {

    use WithPagination;

    public ?int $fromBranchId = null;

    public ?int $toBranchId = null;

    public string $productSearch = '';

    public string $listSearch = '';

    public string $statusFilter = '';
    public string $dateFrom = '';
    public string $dateTo = '';
    public ?int $sourceBranchFilter = null;
    public ?int $destinationBranchFilter = null;

    public string $notes = '';

    public array $cart = [];

    public bool $showForm = false;

    public ?int $viewTransferId = null;

    public ?int $cancelTransferId = null;

    public ?string $errorMessage = null;

    public ?string $successMessage = null;

    public function mount(): void

    {

        $tenantId = $this->tenantId();

        if (!$tenantId) {

            abort(403, 'لم يتم تحديد المتجر الحالي.');

        }

        $user = Auth::user();

        if ($user?->isTenantOwner()) {
            $this->fromBranchId = (int) (
                session('active_branch_id')
                ?: Branch::query()
                    ->where('tenant_id', $tenantId)
                    ->orderBy('id')
                    ->value('id')
            );
        } else {
            $this->fromBranchId = $user?->branch_id
                ? (int) $user->branch_id
                : (int) (session('active_branch_id') ?: Branch::query()
                    ->where('tenant_id', $tenantId)
                    ->orderBy('id')
                    ->value('id'));
        }

    }

    private function tenantId(): ?int

    {

        $id = session('active_tenant_id');

        return $id ? (int) $id : null;

    }

    private function userBranchId(): ?int

    {

        $user = Auth::user();

        // مالك المتجر يستطيع اختيار أي فرع حتى لو كان branch_id موجودًا لديه.
        if ($user?->isTenantOwner()) {
            return null;
        }

        $id = $user?->branch_id;

        return $id ? (int) $id : null;

    }

    public function updatedFromBranchId($value): void

    {

        $lockedBranchId = $this->userBranchId();

        if ($lockedBranchId) {

            $this->fromBranchId = $lockedBranchId;

            return;

        }

        $this->fromBranchId = $value ? (int) $value : null;

        $this->cart = [];

        $this->resetPage();

    }

    public function updatedToBranchId($value): void

    {

        $this->toBranchId = $value ? (int) $value : null;

        $this->errorMessage = null;

    }

    public function updatedProductSearch(): void

    {

        $this->resetPage();

    }

    public function updatedListSearch(): void

    {

        $this->resetPage();

    }

    public function updatedStatusFilter(): void

    {

        $this->resetPage();

    }

    public function updated(string $property): void
    {
        if (in_array($property, ['dateFrom', 'dateTo', 'sourceBranchFilter', 'destinationBranchFilter'], true)) {
            $this->resetPage();
        }
    }

    public function clearListFilters(): void
    {
        $this->reset('listSearch', 'statusFilter', 'dateFrom', 'dateTo', 'sourceBranchFilter', 'destinationBranchFilter');
        $this->resetPage();
    }

    public function openCreate(): void

    {

        $this->resetValidation();

        $this->errorMessage = null;

        $this->successMessage = null;

        $this->cart = [];

        $this->notes = '';

        $this->toBranchId = null;

        $this->showForm = true;

    }

    public function closeForm(): void

    {

        $this->showForm = false;

        $this->cart = [];

        $this->notes = '';

        $this->toBranchId = null;

        $this->resetValidation();

    }

    public function addProduct(int $productId): void

    {

        $tenantId = $this->tenantId();

        $fromBranchId = $this->validatedFromBranchId();

        if (!$tenantId || !$fromBranchId) {

            $this->errorMessage = 'يرجى اختيار الفرع المصدر أولاً.';

            return;

        }

        $product = Product::query()

            ->where('tenant_id', $tenantId)

            ->whereKey($productId)

            ->first();

        if (!$product) {

            $this->errorMessage = 'المنتج غير موجود.';

            return;

        }

        $source = BranchProduct::query()

            ->where('tenant_id', $tenantId)

            ->where('branch_id', $fromBranchId)

            ->where('product_id', $productId)

            ->first();

        if (!$source) {

            $this->errorMessage = 'المنتج غير مرتبط بالفرع المصدر.';

            return;

        }

        $key = (string) $productId;

        if (!isset($this->cart[$key])) {

            $this->cart[$key] = [

                'id' => $productId,

                'name' => $product->name,

                'quantity' => 1,

                'source_stock' => (float) $source->stock_quantity,

            ];

        }

        $this->errorMessage = null;

    }

    public function removeProduct(int $productId): void

    {

        unset($this->cart[(string) $productId]);

    }

    public function setQuantity(int $productId, $quantity): void

    {

        $key = (string) $productId;

        if (!isset($this->cart[$key])) {

            return;

        }

        $quantity = (float) str_replace(',', '.', (string) $quantity);

        $this->cart[$key]['quantity'] = max(0.001, round($quantity, 3));

    }

    public function saveTransfer(): void

    {
        $this->authorize('stock_transfers.create');

        $tenantId = $this->tenantId();

        $fromBranchId = $this->validatedFromBranchId();

        $toBranchId = $this->validatedToBranchId();

        $this->validate([

            'fromBranchId' => ['required', 'integer'],

            'toBranchId' => [

                'required',

                'integer',

                'different:fromBranchId',

            ],

            'notes' => ['nullable', 'string', 'max:2000'],

        ], [

            'fromBranchId.required' => 'اختر الفرع المصدر.',

            'toBranchId.required' => 'اختر الفرع المستلم.',

            'toBranchId.different' => 'لا يمكن أن يكون الفرع المصدر والمستلم نفس الفرع.',

        ]);

        if (!$tenantId || !$fromBranchId || !$toBranchId) {

            $this->errorMessage = 'بيانات الفروع غير مكتملة.';

            return;

        }

        if (empty($this->cart)) {

            $this->errorMessage = 'أضف صنفًا واحدًا على الأقل إلى التحويل.';

            return;

        }

        $branchIds = Branch::query()

            ->where('tenant_id', $tenantId)

            ->whereIn('id', [$fromBranchId, $toBranchId])

            ->pluck('id')

            ->map(fn ($id) => (int) $id)

            ->all();

        if (count($branchIds) !== 2 || $fromBranchId === $toBranchId) {

            $this->errorMessage = 'الفروع المحددة غير صالحة لهذا المتجر.';

            return;

        }

        try {

            DB::transaction(function () use ($tenantId, $fromBranchId, $toBranchId): void {

                $transfer = StockTransfer::create([

                    'tenant_id' => $tenantId,

                    'from_branch_id' => $fromBranchId,

                    'to_branch_id' => $toBranchId,

                    'transfer_number' => $this->generateTransferNumber($tenantId),

                    'status' => 'pending',

                    'created_by' => Auth::id(),

                    'transfer_date' => now(),

                    'notes' => trim($this->notes) ?: null,

                ]);

                foreach ($this->cart as $item) {

                    $productId = (int) ($item['id'] ?? 0);

                    $quantity = round((float) ($item['quantity'] ?? 0), 3);

                    if ($productId <= 0 || $quantity <= 0) {

                        throw new \RuntimeException('يوجد صنف أو كمية غير صالحة في التحويل.');

                    }

                    $productExists = Product::query()

                        ->where('tenant_id', $tenantId)

                        ->whereKey($productId)

                        ->exists();

                    if (!$productExists) {

                        throw new \RuntimeException('أحد المنتجات لم يعد موجودًا.');

                    }

                    $sourceExists = BranchProduct::query()

                        ->where('tenant_id', $tenantId)

                        ->where('branch_id', $fromBranchId)

                        ->where('product_id', $productId)

                        ->exists();

                    $destinationExists = BranchProduct::query()

                        ->where('tenant_id', $tenantId)

                        ->where('branch_id', $toBranchId)

                        ->where('product_id', $productId)

                        ->exists();

                    if (!$sourceExists) {

                        $name = Product::query()->whereKey($productId)->value('name') ?? $productId;

                        throw new \RuntimeException("المنتج {$name} غير مرتبط بالفرع المصدر.");

                    }

                    if (!$destinationExists) {

                        $name = Product::query()->whereKey($productId)->value('name') ?? $productId;

                        throw new \RuntimeException("المنتج {$name} غير مرتبط بالفرع المستلم. اربطه بالفرع أولاً من إدارة المنتجات.");

                    }

                    StockTransferItem::create([

                        'tenant_id' => $tenantId,

                        'stock_transfer_id' => $transfer->id,

                        'product_id' => $productId,

                        'quantity' => $quantity,

                    ]);

                }

            });

            $this->showForm = false;

            $this->cart = [];

            $this->notes = '';

            $this->successMessage = 'تم إنشاء طلب التحويل بنجاح، وأصبح بانتظار الاعتماد.';

            $this->resetPage();

        } catch (\Throwable $e) {

            $this->errorMessage = $e->getMessage();

        }

    }

    public function approve(int $id): void

    {
        $this->authorize('stock_transfers.edit');

        $tenantId = $this->tenantId();

        if (!$tenantId) {

            $this->errorMessage = 'لم يتم تحديد المتجر الحالي.';

            return;

        }

        try {

            DB::transaction(function () use ($tenantId, $id): void {

                $transfer = StockTransfer::query()

                    ->where('tenant_id', $tenantId)

                    ->whereKey($id)

                    ->lockForUpdate()

                    ->first();

                if (!$transfer) {

                    throw new \RuntimeException('التحويل غير موجود.');

                }

                if ($transfer->status !== 'pending') {

                    throw new \RuntimeException('لا يمكن اعتماد هذا التحويل لأن حالته الحالية ليست بانتظار الاعتماد.');

                }

                if ((int) $transfer->from_branch_id === (int) $transfer->to_branch_id) {

                    throw new \RuntimeException('الفرع المصدر والمستلم لا يمكن أن يكونا متطابقين.');

                }

                $items = StockTransferItem::query()

                    ->where('tenant_id', $tenantId)

                    ->where('stock_transfer_id', $transfer->id)

                    ->orderBy('product_id')

                    ->get();

                if ($items->isEmpty()) {

                    throw new \RuntimeException('لا توجد أصناف في هذا التحويل.');

                }

                foreach ($items as $item) {

                    $productName = Product::query()

                        ->where('tenant_id', $tenantId)

                        ->whereKey($item->product_id)

                        ->value('name') ?? $item->product_id;

                    $source = BranchProduct::query()

                        ->where('tenant_id', $tenantId)

                        ->where('branch_id', $transfer->from_branch_id)

                        ->where('product_id', $item->product_id)

                        ->lockForUpdate()

                        ->first();

                    $destination = BranchProduct::query()

                        ->where('tenant_id', $tenantId)

                        ->where('branch_id', $transfer->to_branch_id)

                        ->where('product_id', $item->product_id)

                        ->lockForUpdate()

                        ->first();

                    if (!$source) {

                        throw new \RuntimeException("المنتج {$productName} غير مرتبط بالفرع المصدر.");

                    }

                    if (!$destination) {

                        throw new \RuntimeException("المنتج {$productName} غير مرتبط بالفرع المستلم.");

                    }

                    $quantity = (float) $item->quantity;

                    $available = (float) $source->stock_quantity;

                    if ($available < $quantity) {

                        throw new \RuntimeException(

                            "المخزون غير كافٍ للمنتج {$productName}. المتوفر في الفرع المصدر: {$available}، المطلوب: {$quantity}."

                        );

                    }

                }

                foreach ($items as $item) {

                    $quantity = (float) $item->quantity;

                    $source = BranchProduct::query()

                        ->where('tenant_id', $tenantId)

                        ->where('branch_id', $transfer->from_branch_id)

                        ->where('product_id', $item->product_id)

                        ->lockForUpdate()

                        ->firstOrFail();

                    $destination = BranchProduct::query()

                        ->where('tenant_id', $tenantId)

                        ->where('branch_id', $transfer->to_branch_id)

                        ->where('product_id', $item->product_id)

                        ->lockForUpdate()

                        ->firstOrFail();

                    \App\Services\StockMovementContext::forDocument($transfer, fn () => $source->decrement('stock_quantity', $quantity));

                    \App\Services\StockMovementContext::forDocument($transfer, fn () => $destination->increment('stock_quantity', $quantity));

                }

                $transfer->update([

                    'status' => 'completed',

                    'approved_by' => Auth::id(),

                    'approved_at' => now(),

                ]);

            });

            $this->successMessage = 'تم اعتماد التحويل ونقل المخزون بين الفرعين بنجاح.';

            $this->resetPage();

        } catch (\Throwable $e) {

            $this->errorMessage = $e->getMessage();

        }

    }

    public function askCancel(int $id): void

    {

        $this->cancelTransferId = $id;

        $this->errorMessage = null;

    }

    public function cancel(int $id): void

    {
        $this->authorize('stock_transfers.delete');

        $tenantId = $this->tenantId();

        if (!$tenantId) {

            $this->errorMessage = 'لم يتم تحديد المتجر الحالي.';

            return;

        }

        try {

            DB::transaction(function () use ($tenantId, $id): void {

                $transfer = StockTransfer::query()

                    ->where('tenant_id', $tenantId)

                    ->whereKey($id)

                    ->lockForUpdate()

                    ->first();

                if (!$transfer) {

                    throw new \RuntimeException('التحويل غير موجود.');

                }

                if ($transfer->status === 'cancelled') {

                    throw new \RuntimeException('التحويل ملغى بالفعل.');

                }

                if ($transfer->status === 'pending') {

                    $transfer->update([

                        'status' => 'cancelled',

                        'cancelled_by' => Auth::id(),

                        'cancelled_at' => now(),

                    ]);

                    return;

                }

                if ($transfer->status !== 'completed') {

                    throw new \RuntimeException('لا يمكن إلغاء التحويل بالحالة الحالية.');

                }

                $items = StockTransferItem::query()

                    ->where('tenant_id', $tenantId)

                    ->where('stock_transfer_id', $transfer->id)

                    ->orderBy('product_id')

                    ->get();

                foreach ($items as $item) {

                    $destination = BranchProduct::query()

                        ->where('tenant_id', $tenantId)

                        ->where('branch_id', $transfer->to_branch_id)

                        ->where('product_id', $item->product_id)

                        ->lockForUpdate()

                        ->first();

                    if (!$destination) {

                        throw new \RuntimeException('المنتج غير مرتبط بالفرع المستلم، ولا يمكن عكس التحويل.');

                    }

                    $quantity = (float) $item->quantity;

                    if ((float) $destination->stock_quantity < $quantity) {

                        $name = Product::query()->where('tenant_id', $tenantId)->whereKey($item->product_id)->value('name') ?? $item->product_id;

                        throw new \RuntimeException(

                            "لا يمكن إلغاء التحويل لأن المخزون الحالي في الفرع المستلم من المنتج {$name} أقل من الكمية المحولة."

                        );

                    }

                }

                foreach ($items as $item) {

                    $quantity = (float) $item->quantity;

                    $destination = BranchProduct::query()

                        ->where('tenant_id', $tenantId)

                        ->where('branch_id', $transfer->to_branch_id)

                        ->where('product_id', $item->product_id)

                        ->lockForUpdate()

                        ->firstOrFail();

                    $source = BranchProduct::query()

                        ->where('tenant_id', $tenantId)

                        ->where('branch_id', $transfer->from_branch_id)

                        ->where('product_id', $item->product_id)

                        ->lockForUpdate()

                        ->firstOrFail();

                    \App\Services\StockMovementContext::forDocument($transfer, fn () => $destination->decrement('stock_quantity', $quantity), 'transfer_reversal');

                    \App\Services\StockMovementContext::forDocument($transfer, fn () => $source->increment('stock_quantity', $quantity), 'transfer_reversal');

                }

                $transfer->update([

                    'status' => 'cancelled',

                    'cancelled_by' => Auth::id(),

                    'cancelled_at' => now(),

                ]);

            });

            $this->cancelTransferId = null;

            $this->successMessage = 'تم إلغاء التحويل وعكس حركة المخزون بنجاح.';

            $this->resetPage();

        } catch (\Throwable $e) {

            $this->cancelTransferId = null;

            $this->errorMessage = $e->getMessage();

        }

    }

    public function showTransfer(int $id): void

    {

        $transfer = $this->transferQuery()

            ->with(['items.product', 'fromBranch', 'toBranch', 'creator', 'approver', 'canceller'])

            ->whereKey($id)

            ->first();

        if (!$transfer) {

            $this->errorMessage = 'التحويل غير موجود.';

            return;

        }

        $this->viewTransferId = $id;

    }

    public function closeView(): void

    {

        $this->viewTransferId = null;

    }

    private function transferQuery()

    {

        return StockTransfer::query()

            ->where('tenant_id', $this->tenantId());

    }

    private function validatedFromBranchId(): ?int

    {

        $id = $this->userBranchId() ?: ($this->fromBranchId ?: null);

        if (!$id) {

            return null;

        }

        $exists = Branch::query()

            ->where('tenant_id', $this->tenantId())

            ->whereKey($id)

            ->exists();

        return $exists ? (int) $id : null;

    }

    private function validatedToBranchId(): ?int

    {

        $id = $this->toBranchId ?: null;

        if (!$id) {

            return null;

        }

        $exists = Branch::query()

            ->where('tenant_id', $this->tenantId())

            ->whereKey($id)

            ->exists();

        return $exists ? (int) $id : null;

    }

    private function generateTransferNumber(int $tenantId): string

    {

        do {

            $number = 'TR-' . now()->format('Ymd') . '-' . random_int(100000, 999999);

        } while (

            StockTransfer::query()

                ->where('tenant_id', $tenantId)

                ->where('transfer_number', $number)

                ->exists()

        );

        return $number;

    }

    public function render()

    {

        $tenantId = $this->tenantId();

        $userBranchId = $this->userBranchId();

        $branches = Branch::query()

            ->where('tenant_id', $tenantId)

            ->when($userBranchId, fn ($q) => $q->whereKey($userBranchId))

            ->orderBy('name')

            ->get();

        $destinationBranches = Branch::query()

            ->where('tenant_id', $tenantId)

            ->when($this->fromBranchId, fn ($q) => $q->where('id', '!=', $this->fromBranchId))

            ->orderBy('name')

            ->get();

        $products = collect();

        if ($this->fromBranchId) {

            $products = Product::query()

                ->where('tenant_id', $tenantId)

                ->whereHas('branchProducts', function ($q) {

                    $q->where('tenant_id', $this->tenantId())

                        ->where('branch_id', $this->fromBranchId);

                })

                ->when(trim($this->productSearch) !== '', function ($q) {

                    $search = trim($this->productSearch);

                    $words = preg_split('/\s+/u', $search, -1, PREG_SPLIT_NO_EMPTY);

                    foreach ($words as $word) {

                        $q->where(function ($sub) use ($word) {

                            $sub->where('name', 'like', '%' . $word . '%')
                                ->orWhere('product_number', 'like', '%' . $word . '%')
                                ->orWhereHas('barcodes', fn ($barcode) => $barcode->where('barcode', 'like', '%' . $word . '%'));

                        });

                    }

                })

                ->with([
                    'branchProducts' => fn ($q) => $q
                        ->where('tenant_id', $tenantId)
                        ->where('branch_id', $this->fromBranchId),
                    'barcodes' => fn ($q) => $q->where('tenant_id', $tenantId),
                ])

                ->orderBy('name')

                ->limit(30)

                ->get();

        }

        $transfers = $this->transferQuery()

            ->with(['fromBranch', 'toBranch', 'creator'])

            ->when(trim($this->listSearch) !== '', function ($q) {

                $search = trim($this->listSearch);

                $q->where(function ($sub) use ($search) {

                    $sub->where('transfer_number', 'like', '%' . $search . '%')

                        ->orWhereHas('fromBranch', fn ($b) => $b->where('name', 'like', '%' . $search . '%'))

                        ->orWhereHas('toBranch', fn ($b) => $b->where('name', 'like', '%' . $search . '%'));

                });

            })

            ->when($this->statusFilter !== '', fn ($q) => $q->where('status', $this->statusFilter))
            ->when($this->sourceBranchFilter, fn ($q) => $q->where('from_branch_id', $this->sourceBranchFilter))
            ->when($this->destinationBranchFilter, fn ($q) => $q->where('to_branch_id', $this->destinationBranchFilter))
            ->when($this->dateFrom !== '' && validator(['date' => $this->dateFrom], ['date' => 'date_format:Y-m-d'])->passes(), fn ($q) => $q->whereDate('transfer_date', '>=', $this->dateFrom))
            ->when($this->dateTo !== '' && validator(['date' => $this->dateTo], ['date' => 'date_format:Y-m-d'])->passes(), fn ($q) => $q->whereDate('transfer_date', '<=', $this->dateTo))

            ->latest('id')

            ->paginate(12);

        $viewTransfer = $this->viewTransferId

            ? $this->transferQuery()

                ->with(['items.product', 'fromBranch', 'toBranch', 'creator', 'approver', 'canceller'])

                ->find($this->viewTransferId)

            : null;

        return $this->view([

            'branches' => $branches,

            'userBranchId' => $userBranchId,

            'destinationBranches' => $destinationBranches,

            'products' => $products,

            'transfers' => $transfers,

            'viewTransfer' => $viewTransfer,

        ])->layout('layouts::tenant');

    }

};

?>

<flux:main data-search-nav class="space-y-6 bg-wp-bg">

  <div dir="rtl" class="min-h-screen space-y-6 p-4 md:p-6">
    {{-- Header --}}
    <div class="rounded-lg border border-wp-border bg-(--ui-surface) p-5 shadow-sm">
        <div class="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
            <div>
                <h1 class="text-2xl font-black text-(--ui-text)">تحويل المخزون</h1>
                <p class="mt-1 text-sm text-(--ui-text-muted)">تحويل الكميات بين فروع المتجر مع الاعتماد والإلغاء الآمن.</p>
            </div>

            <button
                type="button"
                wire:click="openCreate"
                class="inline-flex items-center justify-center gap-2 rounded-xl bg-wp-primary px-5 py-3 text-sm font-black text-white shadow-sm transition hover:bg-wp-primary-hover"
            >
                <span class="text-lg leading-none">＋</span>
                تحويل جديد
            </button>
        </div>
    </div>

    {{-- Messages --}}
    @if ($successMessage)
        <div class="rounded-xl border border-(--ui-success)/30 bg-(--ui-success-soft) px-4 py-3 text-sm font-bold text-(--ui-success-text)">
            {{ $successMessage }}
        </div>
    @endif

    @if ($errorMessage)
        <div class="rounded-xl border border-(--ui-danger)/30 bg-(--ui-danger-soft) px-4 py-3 text-sm font-bold text-(--ui-danger-text)">
            {{ $errorMessage }}
        </div>
    @endif

    {{-- Summary --}}
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <div class="rounded-lg border border-wp-border bg-(--ui-surface) p-5 shadow-sm">
            <div class="text-sm font-bold text-(--ui-text-muted)">إجمالي التحويلات</div>
            <div class="mt-2 text-3xl font-black text-(--ui-text)">{{ $transfers->total() }}</div>
        </div>
        <div class="rounded-lg border border-(--ui-warning)/30 bg-(--ui-warning-soft) p-5 shadow-sm">
            <div class="text-sm font-bold text-(--ui-warning-text)">المعروضة في الصفحة</div>
            <div class="mt-2 text-3xl font-black text-(--ui-warning-text)">{{ $transfers->count() }}</div>
        </div>
        <div class="rounded-lg border border-(--ui-primary)/30 bg-(--ui-primary-soft) p-5 shadow-sm">
            <div class="text-sm font-bold text-(--ui-primary-text)">حالات التحويل</div>
            <div class="mt-2 text-sm font-black text-(--ui-primary-text)">معلق ← اعتماد ← مكتمل / ملغى</div>
        </div>
    </div>

    {{-- Transfers list --}}
    <div class="overflow-hidden rounded-lg border border-wp-border bg-(--ui-surface) shadow-sm">
        <div class="border-b border-wp-border p-4">
            <div class="grid grid-cols-1 gap-3 md:grid-cols-3">
                <div class="md:col-span-2">
                    <label class="mb-1 block text-xs font-black text-(--ui-text-secondary)">بحث</label>
                    <input
                        type="text"
                        data-search-input wire:model.live.debounce.300ms="listSearch"
                        placeholder="بحث برقم التحويل أو الفرع..."
                        class="w-full rounded-xl border border-(--ui-border-strong) bg-(--ui-surface) px-4 py-3 text-sm font-bold outline-none transition focus:border-wp-primary focus:ring-2 focus:ring-wp-primary/20"
                    >
                </div>
                <div>
                    <label class="mb-1 block text-xs font-black text-(--ui-text-secondary)">الحالة</label>
                    <select
                        wire:model.live="statusFilter"
                        class="w-full rounded-xl border border-(--ui-border-strong) bg-(--ui-surface) px-4 py-3 text-sm font-bold outline-none focus:border-wp-primary focus:ring-2 focus:ring-wp-primary/20"
                    >
                        <option value="">كل الحالات</option>
                        <option value="pending">معلق</option>
                        <option value="completed">مكتمل</option>
                        <option value="cancelled">ملغى</option>
                    </select>
                </div>
            </div>
        </div>

        <div class="grid grid-cols-1 gap-3 border-b border-wp-border p-4 sm:grid-cols-2 lg:grid-cols-5">
            <label class="text-xs font-bold">من تاريخ<input type="date" wire:model.live="dateFrom" class="mt-1 w-full rounded-xl border border-wp-border p-2"></label>
            <label class="text-xs font-bold">إلى تاريخ<input type="date" wire:model.live="dateTo" class="mt-1 w-full rounded-xl border border-wp-border p-2"></label>
            <label class="text-xs font-bold">الفرع المرسل<select wire:model.live="sourceBranchFilter" class="mt-1 w-full rounded-xl border border-wp-border bg-(--ui-surface) p-2"><option value="">الكل</option>@foreach ($branches as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach</select></label>
            <label class="text-xs font-bold">الفرع المستقبل<select wire:model.live="destinationBranchFilter" class="mt-1 w-full rounded-xl border border-wp-border bg-(--ui-surface) p-2"><option value="">الكل</option>@foreach ($branches as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach</select></label>
            <button type="button" wire:click="clearListFilters" class="self-end rounded-xl border border-wp-border p-2 text-sm">مسح الفلاتر</button>
        </div>

        <div class="overflow-x-auto">
            <div class="app-table-scroll" role="region" aria-label="جدول البيانات — اسحب لعرض بقية الأعمدة" tabindex="0">
            <table class="min-w-full text-right text-sm">
                <thead data-wp-table-head class="text-xs bg-wp-navy font-bold text-white">
                    <tr>
                        <th class="px-4 py-3">رقم التحويل</th>
                        <th class="px-4 py-3">من</th>
                        <th class="px-4 py-3">إلى</th>
                        <th class="px-4 py-3">التاريخ</th>
                        <th class="px-4 py-3">المنشئ</th>
                        <th class="px-4 py-3">الحالة</th>
                        <th class="px-4 py-3">الإجراء</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-(--ui-border)">
                    @forelse ($transfers as $transfer)
                        <tr data-search-option wire:key="transfer-{{ $transfer->id }}" class="transition hover:bg-(--ui-surface-alt)">
                            <td class="px-4 py-4 font-black text-(--ui-text)">{{ $transfer->transfer_number }}</td>
                            <td class="px-4 py-4 font-bold text-(--ui-text-secondary)">{{ $transfer->fromBranch?->name ?? '—' }}</td>
                            <td class="px-4 py-4 font-bold text-(--ui-text-secondary)">{{ $transfer->toBranch?->name ?? '—' }}</td>
                            <td class="px-4 py-4 text-(--ui-text-secondary)">{{ optional($transfer->transfer_date)->format('Y-m-d H:i') }}</td>
                            <td class="px-4 py-4 text-(--ui-text-secondary)">{{ $transfer->creator?->name ?? '—' }}</td>
                            <td class="px-4 py-4">
                                @if ($transfer->status === 'pending')
                                    <span class="inline-flex rounded-full bg-(--ui-warning-soft) px-3 py-1 text-xs font-black text-(--ui-warning-text)">معلق</span>
                                @elseif ($transfer->status === 'completed')
                                    <span class="inline-flex rounded-full bg-(--ui-success-soft) px-3 py-1 text-xs font-black text-(--ui-success-text)">مكتمل</span>
                                @else
                                    <span class="inline-flex rounded-full bg-(--ui-danger-soft) px-3 py-1 text-xs font-black text-(--ui-danger-text)">ملغى</span>
                                @endif
                            </td>
                            <td class="px-4 py-4">
                                <div class="flex flex-wrap gap-2">
                                    <button type="button" data-search-open wire:click="showTransfer({{ $transfer->id }})" class="rounded-lg border border-(--ui-border-strong) px-3 py-2 text-xs font-black text-(--ui-text-secondary) hover:bg-(--ui-surface-sunken)">عرض</button>

                                    @if ($transfer->status === 'pending')
                                        <button type="button" wire:click="approve({{ $transfer->id }})" wire:confirm="هل تريد اعتماد التحويل ونقل المخزون؟" class="rounded-lg bg-wp-success-strong px-3 py-2 text-xs font-black text-white hover:bg-wp-success-hover">اعتماد</button>
                                        <button type="button" wire:click="askCancel({{ $transfer->id }})" class="rounded-lg bg-(--ui-danger) px-3 py-2 text-xs font-black text-white hover:bg-(--ui-danger-hover)">إلغاء</button>
                                    @elseif ($transfer->status === 'completed')
                                        <button type="button" wire:click="askCancel({{ $transfer->id }})" class="rounded-lg border border-(--ui-danger)/30 px-3 py-2 text-xs font-black text-(--ui-danger-text) hover:bg-(--ui-danger-soft)">عكس التحويل</button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-4 py-12 text-center">
                                <div class="text-lg font-black text-(--ui-text-secondary)">لا توجد تحويلات</div>
                                <div class="mt-2 text-sm text-(--ui-text-muted)">اضغط «تحويل جديد» لإضافة أول تحويل.</div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
            </div>
        </div>

        @if ($transfers->hasPages())
            <div class="border-t border-wp-border p-4">
                {{ $transfers->links() }}
            </div>
        @endif
    </div>

    {{-- Create modal --}}
    @if ($showForm)
        <div class="app-modal-overlay fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" wire:keydown.escape="closeForm">
            <div class="flex max-h-[92vh] w-full max-w-6xl flex-col overflow-hidden rounded-lg bg-(--ui-surface) shadow-2xl" @click.stop>
                <div class="flex items-center justify-between border-b border-wp-border px-5 py-4">
                    <div>
                        <h2 class="text-xl font-black text-(--ui-text)">إنشاء تحويل مخزون</h2>
                        <p class="mt-1 text-xs text-(--ui-text-muted)">اختر الفرع المستلم ثم أضف الأصناف والكميات.</p>
                    </div>
                    <button type="button" wire:click="closeForm" class="rounded-lg px-3 py-2 text-xl font-black text-(--ui-text-muted) hover:bg-(--ui-surface-sunken)">×</button>
                </div>

                <div class="grid min-h-0 flex-1 grid-cols-1 overflow-y-auto lg:grid-cols-5">
                    <div data-search-nav class="space-y-5 border-b border-wp-border p-5 lg:col-span-3 lg:border-b-0 lg:border-l">
                        <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                            <div>
                                <label class="mb-1 block text-xs font-black text-(--ui-text-secondary)">الفرع المصدر</label>
                                <select wire:model.live="fromBranchId" @disabled($userBranchId) class="w-full rounded-xl border border-(--ui-border-strong) bg-(--ui-surface) px-3 py-3 text-sm font-bold disabled:bg-(--ui-surface-sunken)">
                                    <option value="">اختر الفرع</option>
                                    @foreach ($branches as $branch)
                                        <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="mb-1 block text-xs font-black text-(--ui-text-secondary)">الفرع المستلم</label>
                                <select wire:model.live="toBranchId" class="w-full rounded-xl border border-(--ui-border-strong) bg-(--ui-surface) px-3 py-3 text-sm font-bold">
                                    <option value="">اختر الفرع المستلم</option>
                                    @foreach ($destinationBranches as $branch)
                                        <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>

                        <div>
                            <label class="mb-1 block text-xs font-black text-(--ui-text-secondary)">البحث عن صنف</label>
                            <input type="text" wire:model.live.debounce.250ms="productSearch" placeholder="اسم المنتج أو الباركود..." class="w-full rounded-xl border border-(--ui-border-strong) px-4 py-3 text-sm font-bold outline-none focus:border-wp-primary focus:ring-2 focus:ring-wp-primary/20">
                        </div>

                        <div class="overflow-hidden rounded-xl border border-wp-border">
                            <div class="border-b border-wp-border bg-(--ui-surface-alt) px-4 py-3 text-sm font-black text-(--ui-text-secondary)">الأصناف المتاحة في الفرع المصدر</div>
                            <div class="max-h-72 overflow-y-auto divide-y divide-(--ui-border)">
                                @forelse ($products as $product)
                                    @php($branchProduct = $product->branchProducts->first())
                                    <button type="button" data-search-option wire:click="addProduct({{ $product->id }})" class="flex w-full items-center justify-between gap-3 px-4 py-3 text-right hover:bg-(--ui-primary-soft)">
                                        <div class="min-w-0">
                                            <div class="truncate text-sm font-black text-(--ui-text)">{{ $product->name }}</div>
                                            <div class="mt-1 text-xs text-(--ui-text-muted)">الباركود: {{ $product->barcodes->first()?->barcode ?? '—' }}</div>
                                        </div>
                                        <div class="shrink-0 text-left">
                                            <div class="text-xs font-bold text-(--ui-text-muted)">المتوفر</div>
                                            <div class="font-black text-(--ui-primary-text)">{{ number_format((float) ($branchProduct?->stock_quantity ?? 0), 3) }}</div>
                                        </div>
                                    </button>
                                @empty
                                    <div class="px-4 py-10 text-center text-sm font-bold text-(--ui-text-muted)">لا توجد أصناف مطابقة.</div>
                                @endforelse
                            </div>
                        </div>
                    </div>

                    <div class="space-y-5 bg-(--ui-surface-alt) p-5 lg:col-span-2">
                        <div class="flex items-center justify-between">
                            <h3 class="font-black text-(--ui-text)">الأصناف في التحويل</h3>
                            <span class="rounded-full bg-(--ui-primary-soft) px-3 py-1 text-xs font-black text-(--ui-primary-text)">{{ count($cart) }} صنف</span>
                        </div>

                        <div class="space-y-3">
                            @forelse ($cart as $item)
                                <div wire:key="cart-{{ $item['id'] }}" class="rounded-xl border border-wp-border bg-(--ui-surface) p-3 shadow-sm">
                                    <div class="flex items-start justify-between gap-3">
                                        <div class="min-w-0">
                                            <div class="truncate text-sm font-black text-(--ui-text)">{{ $item['name'] }}</div>
                                            <div class="mt-1 text-xs text-(--ui-text-muted)">المتاح: {{ number_format((float) $item['source_stock'], 3) }}</div>
                                        </div>
                                        <button type="button" wire:click="removeProduct({{ $item['id'] }})" class="rounded-lg px-2 py-1 text-lg font-black text-(--ui-danger-text) hover:bg-(--ui-danger-soft)">×</button>
                                    </div>
                                    <div class="mt-3 flex items-center gap-2">
                                        <label class="text-xs font-black text-(--ui-text-secondary)">الكمية</label>
                                        <input type="number" min="0.001" step="0.001" value="{{ $item['quantity'] }}" wire:change="setQuantity({{ $item['id'] }}, $event.target.value)" class="w-full rounded-lg border border-(--ui-border-strong) px-3 py-2 text-center font-black outline-none focus:border-wp-primary">
                                    </div>
                                </div>
                            @empty
                                <div class="rounded-xl border border-dashed border-(--ui-border-strong) bg-(--ui-surface) px-4 py-10 text-center text-sm font-bold text-(--ui-text-muted)">لم تتم إضافة أصناف بعد.</div>
                            @endforelse
                        </div>

                        <div>
                            <label class="mb-1 block text-xs font-black text-(--ui-text-secondary)">ملاحظات</label>
                            <textarea wire:model="notes" rows="4" class="w-full rounded-xl border border-(--ui-border-strong) bg-(--ui-surface) px-3 py-3 text-sm font-bold outline-none focus:border-wp-primary" placeholder="ملاحظات التحويل..."></textarea>
                        </div>
                    </div>
                </div>

                <div class="flex flex-col-reverse gap-2 border-t border-wp-border bg-(--ui-surface) p-4 sm:flex-row sm:justify-start">
                    <button type="button" wire:click="closeForm" class="rounded-xl border border-(--ui-border-strong) px-5 py-3 text-sm font-black text-(--ui-text-secondary) hover:bg-(--ui-surface-alt)">إلغاء</button>
                    <button type="button" wire:click="saveTransfer" wire:loading.attr="disabled" class="rounded-xl bg-wp-success-strong px-6 py-3 text-sm font-black text-white hover:bg-wp-success-hover disabled:opacity-50">حفظ التحويل</button>
                </div>
            </div>
        </div>
    @endif

    {{-- View modal --}}
    @if ($viewTransfer)
        <div class="app-modal-overlay fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
            <div class="max-h-[90vh] w-full max-w-3xl overflow-y-auto rounded-lg bg-(--ui-surface) shadow-2xl">
                <div class="flex items-center justify-between border-b border-wp-border p-5">
                    <div>
                        <h2 class="text-xl font-black text-(--ui-text)">تفاصيل التحويل</h2>
                        <div class="mt-1 text-sm font-bold text-(--ui-text-muted)">{{ $viewTransfer->transfer_number }}</div>
                    </div>
                    <button type="button" wire:click="closeView" class="rounded-lg px-3 py-2 text-xl font-black text-(--ui-text-muted) hover:bg-(--ui-surface-sunken)">×</button>
                </div>
                <div class="grid grid-cols-1 gap-3 p-5 md:grid-cols-3">
                    <div class="rounded-xl bg-(--ui-surface-alt) p-4"><div class="text-xs font-bold text-(--ui-text-muted)">من</div><div class="mt-1 font-black">{{ $viewTransfer->fromBranch?->name }}</div></div>
                    <div class="rounded-xl bg-(--ui-surface-alt) p-4"><div class="text-xs font-bold text-(--ui-text-muted)">إلى</div><div class="mt-1 font-black">{{ $viewTransfer->toBranch?->name }}</div></div>
                    <div class="rounded-xl bg-(--ui-surface-alt) p-4"><div class="text-xs font-bold text-(--ui-text-muted)">التاريخ</div><div class="mt-1 font-black">{{ optional($viewTransfer->transfer_date)->format('Y-m-d H:i') }}</div></div>
                </div>
                <div class="px-5 pb-5">
                    <div class="overflow-hidden rounded-xl border border-wp-border">
                        <div class="app-table-scroll" role="region" aria-label="جدول البيانات — اسحب لعرض بقية الأعمدة" tabindex="0">
                        <table class="min-w-full text-sm">
                            <thead data-wp-table-head class="bg-wp-navy text-xs font-bold text-white"><tr><th class="px-4 py-3 text-right font-black">الصنف</th><th class="px-4 py-3 text-right font-black">الكمية</th></tr></thead>
                            <tbody class="divide-y divide-(--ui-border)">
                                @foreach ($viewTransfer->items as $item)
                                    <tr><td class="px-4 py-3 font-bold">{{ $item->product?->name ?? '—' }}</td><td class="px-4 py-3 font-black">{{ number_format((float) $item->quantity, 3) }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                        </div>
                    </div>
                    @if ($viewTransfer->notes)
                        <div class="mt-4 rounded-xl bg-(--ui-surface-alt) p-4 text-sm font-bold text-(--ui-text-secondary)"><span class="font-black">ملاحظات:</span> {{ $viewTransfer->notes }}</div>
                    @endif
                </div>
            </div>
        </div>
    @endif

    {{-- Cancel confirmation --}}
    @if ($cancelTransferId)
        <div class="app-modal-overlay fixed inset-0 z-[60] flex items-center justify-center bg-black/50 p-4">
            <div class="w-full max-w-md rounded-lg bg-(--ui-surface) p-6 shadow-2xl">
                <h2 class="text-lg font-black text-(--ui-text)">تأكيد الإلغاء</h2>
                <p class="mt-2 text-sm leading-6 text-(--ui-text-secondary)">سيتم إلغاء التحويل. إذا كان مكتملًا فسيتم عكس الكمية من الفرع المستلم إلى الفرع المصدر.</p>
                <div class="mt-5 flex gap-2">
                    <button type="button" wire:click="$set('cancelTransferId', null)" class="flex-1 rounded-xl border border-(--ui-border-strong) px-4 py-3 text-sm font-black">تراجع</button>
                    <button type="button" wire:click="cancel({{ $cancelTransferId }})" class="flex-1 rounded-xl bg-(--ui-danger) px-4 py-3 text-sm font-black text-white hover:bg-(--ui-danger-hover)">تأكيد الإلغاء</button>
                </div>
            </div>
        </div>
    @endif
</div>


</flux:main>
