<?php

use Livewire\Component;
use Livewire\WithPagination;
use Livewire\WithFileUploads;
use Livewire\Attributes\On;
use Livewire\Attributes\Locked;
use App\Models\Product;
use App\Models\Category;
use App\Models\ProductBarcode;
use App\Models\ProductOffer;
use App\Services\DeviceRecords;
use App\Services\PosProductSearch;
use App\Services\StockMovementContext;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Flux\Flux;

new class extends Component {
    use WithPagination;
    use WithFileUploads;

    #[Locked]
    public bool $posEmbedded = false;

    /*
    |--------------------------------------------------------------------------
    | Product
    |--------------------------------------------------------------------------
    */

    public ?int $product_id = null;
    public ?int $category_id = null;
    public ?int $web_category_id = null;
    public string $name = '';

    /*
    |--------------------------------------------------------------------------
    | Barcodes
    |--------------------------------------------------------------------------
    */

    public array $barcodes = [''];

    /*
    |--------------------------------------------------------------------------
    | Pricing
    |--------------------------------------------------------------------------
    */

    public $cost_price = '0.00';
    public $retail_price = '';
    public $wholesale_price = '';
    public int $min_wholesale_quantity = 1;
    public string $stockQuantity = '0';

    #[Locked]
    public string $originalStockQuantity = '0';

    /** Low-stock alert threshold of the current branch. */
    public string $alertQuantity = '5';

    public bool $is_price_unified = false;

    public string $newOfferQuantity = '';
    public string $newOfferPrice = '';
    public string $newOfferStartAt = '';
    public bool $newOfferHasEndDate = false;
    public string $newOfferEndAt = '';

    /**
     * [
     *   branch_id => [
     *      retail_price,
     *      wholesale_price,
     *      min_wholesale_quantity,
     *      offer_price,
     *      offer_quantity
     *   ]
     * ]
     */
    public array $branchPricesInput = [];

    /*
    |--------------------------------------------------------------------------
    | Website
    |--------------------------------------------------------------------------
    */

    public bool $show_in_website = true;

    /*
    |--------------------------------------------------------------------------
    | Images
    |--------------------------------------------------------------------------
    */

    public $image = null;
    public ?string $existing_image = null;

    public $images = [];
    public array $existing_images = [];

    /*
    |--------------------------------------------------------------------------
    | Category quick create
    |--------------------------------------------------------------------------
    */

    public string $newCategoryName = '';
    public string $newCategoryCode = '';
    public bool $showCategoryModal = false;

    /*
    |--------------------------------------------------------------------------
    | Product Offers
    |--------------------------------------------------------------------------
    */

    public bool $showOfferModal = false;
    public bool $showBranchPriceModal = false;
    public ?int $branchPriceProductId = null;
    public ?int $branchPriceBranchId = null;
    public string $branchPriceProductName = '';

    /** @var list<array{branch_id: int, name: string, retail_price: string, wholesale_price: string, editable: bool}> */
    public array $branchPriceOverview = [];
    public string $branchRetailPrice = '';
    public string $branchWholesalePrice = '';
    public int $branchMinWholesaleQuantity = 1;
    public ?int $offerProductId = null;
    public ?int $offerBranchId = null;
    public $offerQuantity = null;
    public $offerPrice = null;
    public $offerStartAt = null;
    public $offerEndAt = null;
    public bool $offerHasEndDate = false;
    public string $offerProductName = '';
    #[Locked]
    public ?int $offerId = null;

    /*
    |--------------------------------------------------------------------------
    | Filters
    |--------------------------------------------------------------------------
    */

    public string $search = '';
    public ?string $selectedCategoryFilter = '';
    public ?string $selectedWebsiteFilter = '';
    public string $stockFilter = '';
    public string $sort = 'product_number';
    public int $perPage = 12;

    /*
    |--------------------------------------------------------------------------
    | Modals
    |--------------------------------------------------------------------------
    */

    public bool $showModal = false;
    public bool $isEditing = false;

    /*
    |--------------------------------------------------------------------------
    | Validation
    |--------------------------------------------------------------------------
    */

    /**
     * On a desktop device (edge mode) products are added and their prices changed, then uploaded. Pictures,
     * offers, categories, deleting and the other details of uploaded products stay on the central system.
     */
    private function refusedOnDevice(string $message): bool
    {
        if (! app(DeviceRecords::class)->enabled()) {
            return false;
        }
        $this->addError('device', $message);
        Flux::toast(text: $message, duration: 5000, variant: 'danger');
        session()->flash('error', $message);

        return true;
    }

    /** Why the product form cannot be saved as it is on this device, or null when it can. */
    private function deviceRefusal(int $tenantId, bool $stockQuantityChanged): ?string
    {
        if ($this->image || ! empty($this->images)) {
            return 'على هذا الجهاز تُضاف الأصناف بدون صور؛ أضف الصور من النظام المركزي.';
        }
        if (filled($this->newOfferQuantity) || filled($this->newOfferPrice)) {
            return 'عروض الكميات تُضاف من النظام المركزي.';
        }
        if (! $this->isEditing || ! $this->product_id) {
            return null;
        }
        if ($stockQuantityChanged) {
            return 'على هذا الجهاز لا تُعدَّل كمية صنف محفوظ؛ عدّلها من النظام المركزي بسند مخزون أو جرد.';
        }
        if (app(DeviceRecords::class)->productIsUnsent($tenantId, (int) $this->product_id)) {
            return null;
        }
        $product = Product::query()->where('tenant_id', $tenantId)->findOrFail($this->product_id);
        $barcodes = ProductBarcode::query()->where('tenant_id', $tenantId)->where('product_id', $product->id)->pluck('barcode')->sort()->values()->all();
        $submittedBarcodes = collect($this->barcodes)->map(fn ($barcode): string => trim((string) $barcode))->filter()->unique()->sort()->values()->all();
        $detailsChanged = trim((string) $this->name) !== (string) $product->name
            || (int) $this->category_id !== (int) $product->category_id
            || (int) $this->web_category_id !== (int) $product->web_category_id
            || abs((float) $this->cost_price - (float) $product->cost_price) >= 0.005
            || (bool) $this->show_in_website !== (bool) ($product->show_in_website ?? true)
            || $submittedBarcodes !== $barcodes
            || $this->existing_image !== $product->image
            || array_values((array) $this->existing_images) !== array_values((array) ($product->images ?? []));

        return $detailsChanged
            ? 'على هذا الجهاز تُعدَّل أسعار الصنف فقط بعد ترحيله؛ عدّل الاسم والباركود والتكلفة والتصنيف من النظام المركزي.'
            : null;
    }

    /** @return array{retail_price: float, wholesale_price: float, min_wholesale_quantity: int, alert_quantity: float} */
    private function branchPrices(int $tenantId, int $branchId, int $productId): array
    {
        $row = DB::table('branch_products')->where('tenant_id', $tenantId)->where('branch_id', $branchId)->where('product_id', $productId)->first();

        return [
            'retail_price' => round((float) ($row->retail_price ?? 0), 2),
            'wholesale_price' => round((float) ($row->wholesale_price ?? 0), 2),
            'min_wholesale_quantity' => (int) ($row->min_wholesale_quantity ?? 1),
            'alert_quantity' => round((float) ($row->alert_quantity ?? 0), 2),
        ];
    }

    protected function rules(): array
    {
        $tenantId = $this->tenantId();

        $rules = [
            'web_category_id' => ['nullable', Rule::exists('web_categories', 'id')->where('tenant_id', $tenantId)],
            'category_id' => [
                'nullable',
                Rule::exists('categories', 'id')
                    ->where(fn ($query) => $query->where('tenant_id', $tenantId)),
            ],

            'name' => [
                'required',
                'string',
                'max:255',
            ],

            'barcodes' => ['nullable', 'array'],

            'barcodes.*' => [
                'nullable',
                'string',
                'max:100',
            ],

            'cost_price' => [
                'required',
                'numeric',
                'min:0',
            ],

            'stockQuantity' => ['required', 'numeric', 'min:0', 'max:9999999999.99'],
            'alertQuantity' => ['required', 'numeric', 'min:0', 'max:9999999999.99'],

            'is_price_unified' => [
                'boolean',
            ],

            'show_in_website' => [
                'boolean',
            ],

            'image' => [
                'nullable',
                'image',
                'max:2048',
            ],

            'images.*' => [
                'nullable',
                'image',
                'max:2048',
            ],
        ];

        if ($this->is_price_unified) {
            $rules['retail_price'] = [
                'required',
                'numeric',
                'min:0',
            ];

            $rules['wholesale_price'] = [
                'nullable',
                'numeric',
                'min:0',
            ];

            $rules['min_wholesale_quantity'] = [
                'required',
                'integer',
                'min:1',
            ];

        } else {
            foreach (array_keys($this->branchPricesInput) as $priceBranchId) {
                // The current branch needs a price; other branches may be left empty and keep 0.
                $rules['branchPricesInput.'.$priceBranchId.'.retail_price'] = (int) $priceBranchId === (int) $this->activeBranchId()
                    ? ['required', 'numeric', 'min:0']
                    : ['nullable', 'numeric', 'min:0'];
            }

            $rules['branchPricesInput.*.wholesale_price'] = [
                'nullable',
                'numeric',
                'min:0',
            ];

            $rules['branchPricesInput.*.min_wholesale_quantity'] = [
                'required',
                'integer',
                'min:1',
            ];

        }

        if (! empty($this->newOfferQuantity) || ! empty($this->newOfferPrice)) {
            $rules['newOfferQuantity'] = ['required', 'numeric', 'gt:0'];
            $rules['newOfferPrice'] = ['required', 'numeric', 'min:0'];
            $rules['newOfferStartAt'] = ['required', 'date'];
            $rules['newOfferEndAt'] = [$this->newOfferHasEndDate ? 'required' : 'nullable', 'date', 'after_or_equal:newOfferStartAt'];
        }

        return $rules;
    }

    protected $validationAttributes = [
        'category_id' => 'التصنيف',
        'name' => 'اسم المنتج',
        'barcodes.*' => 'الباركود',
        'cost_price' => 'سعر التكلفة',
        'retail_price' => 'سعر التجزئة',
        'wholesale_price' => 'سعر الجملة',
        'min_wholesale_quantity' => 'أقل كمية للجملة',
        'is_price_unified' => 'سياسة الأسعار',
        'show_in_website' => 'العرض في الموقع',
        'image' => 'الصورة الأساسية',
        'images.*' => 'صور المعرض',
        'branchPricesInput.*.retail_price' => 'سعر التجزئة للفرع',
        'branchPricesInput.*.wholesale_price' => 'سعر الجملة للفرع',
        'branchPricesInput.*.min_wholesale_quantity' => 'أقل كمية جملة للفرع',
    ];

    /*
    |--------------------------------------------------------------------------
    | Tenant / Branch Helpers
    |--------------------------------------------------------------------------
    */

    private function tenantId(): ?int
    {
        $tenantId = session('active_tenant_id');

        return $tenantId ? (int) $tenantId : null;
    }

    private function activeBranchId(): ?int
    {
        $tenantId = $this->tenantId();
        if (!$tenantId) {
            return null;
        }

        $branchId = auth()->user()?->activeBranchId();
        $branchQuery = DB::table('branches')->where('tenant_id', $tenantId);

        if ($branchId && $branchQuery->where('id', $branchId)->exists()) {
            return (int) $branchId;
        }

        $firstBranchId = DB::table('branches')->where('tenant_id', $tenantId)->orderBy('id')->value('id');

        return $firstBranchId ? (int) $firstBranchId : null;
    }

    /**
     * Branches whose selling prices the signed-in user may change (owner: all; employee: own + granted).
     *
     * @return list<int>
     */
    private function priceEditableBranchIds(): array
    {
        $tenantId = $this->tenantId();

        return $tenantId ? (auth()->user()?->priceEditableBranchIds($tenantId) ?? []) : [];
    }

    private function ensureCanEditBranchPrice(?int $branchId): void
    {
        abort_unless($branchId && in_array($branchId, $this->priceEditableBranchIds(), true), 403, 'لا تملك صلاحية تعديل أسعار هذا الفرع.');
    }

    private function tenantHasBranches(): bool
    {
        $tenantId = $this->tenantId();

        if (!$tenantId) {
            return false;
        }

        return DB::table('branches')
            ->where('tenant_id', $tenantId)
            ->exists();
    }

    /*
    |--------------------------------------------------------------------------
    | Filters
    |--------------------------------------------------------------------------
    */

    public function updated(string $property): void
    {
        if (in_array($property, ['stockFilter', 'sort', 'perPage'], true)) {
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'selectedCategoryFilter', 'selectedWebsiteFilter', 'stockFilter', 'sort', 'perPage');
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedSelectedCategoryFilter(): void
    {
        $this->resetPage();
    }

    public function updatedSelectedWebsiteFilter(): void
    {
        $this->resetPage();
    }

    /*
    |--------------------------------------------------------------------------
    | Tenant Changed
    |--------------------------------------------------------------------------
    */

    #[On('tenant-changed')]
    public function handleTenantChanged(): void
    {
        $this->resetPage();

        $this->closeModal();
        $this->closeCategoryModal();
        $this->closeOfferModal();

        $this->search = '';
        $this->selectedCategoryFilter = '';
        $this->selectedWebsiteFilter = '';
        $this->reset('stockFilter', 'sort', 'perPage');
    }

    /*
    |--------------------------------------------------------------------------
    | Barcode Management
    |--------------------------------------------------------------------------
    */

    public function addBarcodeField(): void
    {
        $this->barcodes[] = '';
        $this->dispatch('product-barcode-focus', index: count($this->barcodes) - 1);
    }

    public function removeBarcodeField(int $index): void
    {
        if (count($this->barcodes) <= 1) {
            return;
        }

        unset($this->barcodes[$index]);

        $this->barcodes = array_values($this->barcodes);
    }

    public function generateBarcode(int $index): void
    {
        if (!array_key_exists($index, $this->barcodes)) {
            return;
        }

        $this->barcodes[$index] = (string) random_int(
            100000000000,
            999999999999
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Product Create
    |--------------------------------------------------------------------------
    */

    public function mount(bool $posEmbedded = false, ?string $newBarcode = null, ?int $editProductId = null): void
    {
        $this->posEmbedded = $posEmbedded;
        if ($posEmbedded) {
            $this->authorize('products.view');
        }
        if ($editProductId) {
            $this->authorize('products.edit');
            $this->edit($editProductId);

            return;
        }
        // The stock alerts menu links here with ?stock=low.
        if (! $posEmbedded && in_array(request()->query('stock'), ['available', 'empty', 'low', 'unpriced'], true)) {
            $this->stockFilter = request()->query('stock');
        }
        $newBarcode ??= request()->query('new_barcode');
        if (is_string($newBarcode) && trim($newBarcode) !== '') {
            $this->authorize('products.create');
            if (mb_strlen(trim($newBarcode)) <= 100) {
                $this->openCreateModal();
                $this->barcodes = [trim($newBarcode)];
            }
        }
    }

    public function openCreateModal(): void
    {
        $this->resetInputFields();

        if (!$this->tenantId()) {
            session()->flash(
                'error',
                'يرجى اختيار المتجر أولاً قبل إضافة منتج.'
            );

            return;
        }

        if (!$this->tenantHasBranches()) {
            session()->flash(
                'error',
                'لا يمكن إضافة المنتج قبل إنشاء فرع واحد على الأقل.'
            );

            return;
        }

        $this->loadBranchesForInput();

        $this->isEditing = false;
        $this->newOfferQuantity = '';
        $this->newOfferPrice = '';
        $this->newOfferStartAt = now()->format('Y-m-d\TH:i');
        $this->newOfferHasEndDate = false;
        $this->newOfferEndAt = now()->addDays(7)->format('Y-m-d\TH:i');
        $this->showModal = true;
    }

    /*
    |--------------------------------------------------------------------------
    | Branch Pricing
    |--------------------------------------------------------------------------
    */

    public function loadBranchesForInput(): void
    {
        $tenantId = $this->tenantId();

        if (!$tenantId) {
            $this->branchPricesInput = [];

            return;
        }

        // The current branch first, then the other branches whose retail price this user may set.
        $formBranchIds = collect([(int) $this->activeBranchId()])
            ->merge($this->priceEditableBranchIds())
            ->filter()
            ->unique()
            ->values()
            ->all();

        $branches = DB::table('branches')
            ->where('tenant_id', $tenantId)
            ->when($formBranchIds !== [], fn ($query) => $query->whereIn('id', $formBranchIds))
            ->get()
            ->sortBy(fn ($branch): int => (int) array_search((int) $branch->id, $formBranchIds, true))
            ->values();

        $this->branchPricesInput = [];

        foreach ($branches as $branch) {
            $this->branchPricesInput[$branch->id] = [
                'retail_price' => '',
                'wholesale_price' => '',
                'min_wholesale_quantity' => 1,
            ];
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Edit Product
    |--------------------------------------------------------------------------
    */

    public function edit(int $id): void
    {
        $this->authorize('products.edit');
        $tenantId = $this->tenantId();
        $currentBranchId = $this->activeBranchId();

        if (!$tenantId) {
            session()->flash(
                'error',
                'يرجى اختيار المتجر أولاً.'
            );

            return;
        }

        if (!$currentBranchId || !DB::table('branches')
            ->where('tenant_id', $tenantId)
            ->where('id', $currentBranchId)
            ->exists()) {
            session()->flash('error', 'اختر الفرع الذي تريد تعديل الصنف فيه أولاً.');

            return;
        }

        $product = Product::query()
            ->where('tenant_id', $tenantId)
            ->with('barcodes')
            ->findOrFail($id);

        $this->resetInputFields();
        $this->newOfferStartAt = now()->format('Y-m-d\TH:i');
        $this->newOfferEndAt = now()->addDays(7)->format('Y-m-d\TH:i');

        $this->product_id = $product->id;
        $this->category_id = $product->category_id;
        $this->web_category_id = $product->web_category_id;
        $this->name = $product->name;
        $this->cost_price = $product->cost_price;

        $this->is_price_unified = false;

        $this->show_in_website = (bool) (
            $product->show_in_website ?? true
        );

        /*
        |--------------------------------------------------------------------------
        | Branch Prices
        |--------------------------------------------------------------------------
        */

        // The current branch first, then every other branch whose prices this user may edit.
        $formBranchIds = collect([(int) $currentBranchId])
            ->merge($this->priceEditableBranchIds())
            ->filter()
            ->unique()
            ->values()
            ->all();

        $existingPrices = DB::table('branch_products')
            ->where('tenant_id', $tenantId)
            ->whereIn('branch_id', $formBranchIds)
            ->where('product_id', $product->id)
            ->get()
            ->keyBy('branch_id');

        $branches = DB::table('branches')
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $formBranchIds)
            ->get()
            ->sortBy(fn ($branch): int => array_search((int) $branch->id, $formBranchIds, true))
            ->values();

        $this->branchPricesInput = [];

        foreach ($branches as $branch) {
            $price = $existingPrices->get($branch->id);

            // Other branches appear only where the product is already stocked, so nothing new is added there.
            if (! $price && (int) $branch->id !== (int) $currentBranchId) {
                continue;
            }

            $this->branchPricesInput[$branch->id] = [
                'retail_price' => $price?->retail_price ?? '',
                'wholesale_price' => $price?->wholesale_price ?? '',
                'min_wholesale_quantity' =>
                    $price?->min_wholesale_quantity ?? 1,
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | Active Branch Preview
        |--------------------------------------------------------------------------
        */

        if (
            $currentBranchId &&
            isset($this->branchPricesInput[$currentBranchId])
        ) {
            $current = $this->branchPricesInput[$currentBranchId];

            $this->retail_price =
                $current['retail_price'];

            $this->wholesale_price =
                $current['wholesale_price'];

            $this->min_wholesale_quantity =
                $current['min_wholesale_quantity'];
        }

        $currentBranchRow = $currentBranchId
            ? DB::table('branch_products')
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $currentBranchId)
                ->where('product_id', $product->id)
                ->first(['stock_quantity', 'alert_quantity'])
            : null;

        $this->stockQuantity = (string) ($currentBranchRow?->stock_quantity ?? 0);
        $this->alertQuantity = (string) (float) ($currentBranchRow?->alert_quantity ?? 5);
        $this->originalStockQuantity = $this->stockQuantity;

        /*
        |--------------------------------------------------------------------------
        | Barcodes
        |--------------------------------------------------------------------------
        */

        $this->barcodes =
            $product->barcodes
                ->pluck('barcode')
                ->values()
                ->toArray();

        if (empty($this->barcodes)) {
            $this->barcodes = [''];
        }

        /*
        |--------------------------------------------------------------------------
        | Images
        |--------------------------------------------------------------------------
        */

        $this->existing_image = $product->image;

        $this->existing_images =
            is_array($product->images)
                ? $product->images
                : (
                    json_decode(
                        $product->images ?? '[]',
                        true
                    ) ?: []
                );

        $this->isEditing = true;
        $this->showModal = true;
    }

    public function editBranchPrice(int $productId, ?int $branchId = null): void
    {
        $editableBranchIds = $this->priceEditableBranchIds();
        abort_if($editableBranchIds === [], 403, 'لا تملك صلاحية تعديل أسعار الفروع.');

        $tenantId = $this->tenantId();

        if ($branchId !== null) {
            $this->ensureCanEditBranchPrice($branchId);
        } else {
            $branchId = $this->activeBranchId();
            if (!in_array($branchId, $editableBranchIds, true)) {
                $branchId = $editableBranchIds[0];
            }
        }

        $product = Product::query()
            ->where('tenant_id', $tenantId)
            ->findOrFail($productId);

        $this->branchPriceProductId = $product->id;
        $this->branchPriceProductName = $product->name;
        $this->branchPriceBranchId = $branchId;
        $this->loadBranchPriceInputs();
        $this->resetValidation();
        $this->showBranchPriceModal = true;
    }

    public function updatedBranchPriceBranchId(mixed $branchId): void
    {
        $this->branchPriceBranchId = filled($branchId) ? (int) $branchId : null;
        $this->ensureCanEditBranchPrice($this->branchPriceBranchId);
        $this->loadBranchPriceInputs();
        $this->resetValidation();
    }

    /**
     * Fill the inputs with the chosen branch's prices and list every branch's prices,
     * marking the ones outside the user's scope as read-only.
     */
    private function loadBranchPriceInputs(): void
    {
        $tenantId = $this->tenantId();
        $prices = DB::table('branch_products')
            ->where('tenant_id', $tenantId)
            ->where('product_id', $this->branchPriceProductId)
            ->get(['branch_id', 'retail_price', 'wholesale_price', 'min_wholesale_quantity'])
            ->keyBy('branch_id');
        $price = $prices->get($this->branchPriceBranchId);

        $this->branchRetailPrice = number_format((float) ($price->retail_price ?? 0), 2, '.', '');
        $this->branchWholesalePrice = (float) ($price->wholesale_price ?? 0) > 0
            ? number_format((float) $price->wholesale_price, 2, '.', '')
            : '';
        $this->branchMinWholesaleQuantity = (int) ($price->min_wholesale_quantity ?? 1);

        $editableBranchIds = $this->priceEditableBranchIds();
        $this->branchPriceOverview = DB::table('branches')
            ->where('tenant_id', $tenantId)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($branch): array => [
                'branch_id' => (int) $branch->id,
                'name' => (string) $branch->name,
                'retail_price' => number_format((float) ($prices->get($branch->id)->retail_price ?? 0), 2, '.', ''),
                'wholesale_price' => number_format((float) ($prices->get($branch->id)->wholesale_price ?? 0), 2, '.', ''),
                'editable' => in_array((int) $branch->id, $editableBranchIds, true),
            ])
            ->all();
    }

    public function saveBranchPrice(): void
    {
        $tenantId = $this->tenantId();
        $branchId = $this->branchPriceBranchId ?? $this->activeBranchId();
        $this->ensureCanEditBranchPrice($branchId);

        if (!$tenantId || !$branchId || !$this->branchPriceProductId) {
            session()->flash('error', 'تعذر تحديد الصنف أو الفرع الحالي.');

            return;
        }

        $device = app(DeviceRecords::class);
        if ($device->enabled() && (int) $branchId !== (int) $this->activeBranchId()
            && $this->refusedOnDevice('على هذا الجهاز تُعدَّل أسعار هذا الفرع فقط.')) {
            return;
        }

        $this->validate([
            'branchRetailPrice' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'branchWholesalePrice' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'branchMinWholesaleQuantity' => ['required', 'integer', 'min:1'],
        ]);

        $productExists = Product::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($this->branchPriceProductId)
            ->exists();

        if (!$productExists || !DB::table('branches')->where('tenant_id', $tenantId)->where('id', $branchId)->exists()) {
            session()->flash('error', 'الصنف أو الفرع غير تابعين لهذا المتجر.');

            return;
        }

        $branchProductQuery = DB::table('branch_products')
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->where('product_id', $this->branchPriceProductId);
        $pricePayload = [
            'retail_price' => $this->branchRetailPrice,
            'wholesale_price' => filled($this->branchWholesalePrice) ? $this->branchWholesalePrice : 0,
            'min_wholesale_quantity' => $this->branchMinWholesaleQuantity,
            'updated_at' => now(),
        ];

        $previousPrices = $this->branchPrices($tenantId, (int) $branchId, (int) $this->branchPriceProductId);
        if ($branchProductQuery->exists()) {
            $branchProductQuery->update($pricePayload);
        } else {
            DB::table('branch_products')->insert([
                ...$pricePayload,
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'product_id' => $this->branchPriceProductId,
                'stock_quantity' => 0,
                'created_at' => now(),
            ]);
        }

        Product::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($this->branchPriceProductId)
            ->update(['is_price_unified' => false]);
        $device->queuePriceChange($tenantId, (int) $branchId, (int) $this->branchPriceProductId, $previousPrices);

        $this->showBranchPriceModal = false;
        $this->branchPriceProductId = null;
        $this->branchPriceBranchId = null;
        $this->branchPriceOverview = [];
        session()->flash('message', 'تم تحديث سعر الصنف لهذا الفرع فقط.');
    }

    /*
    |--------------------------------------------------------------------------
    | Website Visibility
    |--------------------------------------------------------------------------
    */

    public function toggleWebsiteStatus(int $id): void
    {
        $this->authorize('products.edit');
        if ($this->refusedOnDevice('على هذا الجهاز تُضاف الأصناف وتُعدَّل أسعارها فقط؛ ظهور الأصناف على الموقع يُدار من النظام المركزي.')) {
            return;
        }
        $tenantId = $this->tenantId();

        if (!$tenantId) {
            return;
        }

        $product = Product::query()
            ->where('tenant_id', $tenantId)
            ->findOrFail($id);

        $product->update([
            'show_in_website' => !$product->show_in_website,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Image Management
    |--------------------------------------------------------------------------
    */

    public function removeSingleExistingImage(): void
    {
        $this->authorize('products.edit');
        if ($this->refusedOnDevice('على هذا الجهاز تُضاف الأصناف وتُعدَّل أسعارها فقط؛ صور الأصناف تُدار من النظام المركزي.')) {
            return;
        }
        if (!$this->existing_image || !$this->product_id) {
            return;
        }

        $tenantId = $this->tenantId();

        if (!$tenantId) {
            return;
        }

        $product = Product::query()
            ->where('tenant_id', $tenantId)
            ->findOrFail($this->product_id);

        Storage::disk('public')->delete(
            $this->existing_image
        );

        $product->update([
            'image' => null,
        ]);

        $this->existing_image = null;
    }

    public function removeExistingImage(int $index): void
    {
        $this->authorize('products.edit');
        if ($this->refusedOnDevice('على هذا الجهاز تُضاف الأصناف وتُعدَّل أسعارها فقط؛ صور الأصناف تُدار من النظام المركزي.')) {
            return;
        }
        if (
            !isset($this->existing_images[$index]) ||
            !$this->product_id
        ) {
            return;
        }

        $tenantId = $this->tenantId();

        if (!$tenantId) {
            return;
        }

        $product = Product::query()
            ->where('tenant_id', $tenantId)
            ->findOrFail($this->product_id);

        $path = $this->existing_images[$index];

        Storage::disk('public')->delete($path);

        unset($this->existing_images[$index]);

        $this->existing_images = array_values(
            $this->existing_images
        );

        $product->update([
            'images' => $this->existing_images,
        ]);
    }

    public function removeNewImage(int $index): void
    {
        if (!isset($this->images[$index])) {
            return;
        }

        unset($this->images[$index]);

        $this->images = array_values($this->images);
    }

    /*
    |--------------------------------------------------------------------------
    | Barcode Conflict Check
    |--------------------------------------------------------------------------
    */

    private function validateBarcodeConflicts(
        int $tenantId,
        array $barcodes
    ): void {
        $barcodes = array_values(
            array_unique(
                array_filter(
                    array_map('trim', $barcodes)
                )
            )
        );

        if (empty($barcodes)) {
            return;
        }

        $query = ProductBarcode::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('barcode', $barcodes);

        if ($this->isEditing && $this->product_id) {
            $query->where(
                'product_id',
                '!=',
                $this->product_id
            );
        }

        $conflicting = $query
            ->pluck('barcode')
            ->unique()
            ->values();

        if ($conflicting->isNotEmpty()) {
            $this->addError(
                'barcodes',
                'الباركود مستخدم مسبقاً: ' .
                $conflicting->implode('، ')
            );

            throw new \Illuminate\Validation\ValidationException(
                $this->getValidator()
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Save Product
    |--------------------------------------------------------------------------
    */

    public function save(): void
    {
        $this->authorize($this->product_id ? 'products.edit' : 'products.create');
        if ($this->isEditing) {
            $this->is_price_unified = false;
        }
        $tenantId = $this->tenantId();

        if (!$tenantId) {
            session()->flash(
                'error',
                'يرجى اختيار المتجر أولاً.'
            );

            return;
        }

        if (!$this->tenantHasBranches()) {
            session()->flash(
                'error',
                'يجب إنشاء فرع واحد على الأقل قبل حفظ المنتج.'
            );

            return;
        }

        // Normalize integer quantity fields before validation.
        // Database decimal values such as 1.00 must become integer 1.
        $this->min_wholesale_quantity = (int) ($this->min_wholesale_quantity ?: 1);

        foreach ($this->branchPricesInput as $branchId => $branchData) {
            $this->branchPricesInput[$branchId]['min_wholesale_quantity'] =
                (int) ($branchData['min_wholesale_quantity'] ?? 1);
        }

        $this->validate();

        $submittedBarcodes = array_values(array_filter(
            array_map('trim', $this->barcodes),
            fn (string $barcode): bool => $barcode !== ''
        ));
        $duplicateSubmittedBarcodes = array_values(array_unique(array_diff_assoc(
            $submittedBarcodes,
            array_unique($submittedBarcodes)
        )));

        if ($duplicateSubmittedBarcodes !== []) {
            $message = 'يوجد باركود مكرر ضمن المنتج: '.implode('، ', $duplicateSubmittedBarcodes);
            $this->addError('barcodes', $message);
            Flux::toast(text: $message, duration: 5000, variant: 'danger');

            return;
        }

        $stockQuantityChanged = $this->isEditing
            ? abs((float) $this->stockQuantity - (float) $this->originalStockQuantity) >= 0.005
            : (float) $this->stockQuantity > 0;

        if ($stockQuantityChanged) {
            $this->authorize('products.stock.adjust');
        }

        $device = app(DeviceRecords::class);
        if ($device->enabled() && ($refusal = $this->deviceRefusal($tenantId, $stockQuantityChanged))) {
            $this->refusedOnDevice($refusal);

            return;
        }
        $previousPrices = $this->isEditing && $this->product_id && $this->activeBranchId()
            ? $this->branchPrices($tenantId, (int) $this->activeBranchId(), (int) $this->product_id) : null;

        /*
        |--------------------------------------------------------------------------
        | Clean Barcodes
        |--------------------------------------------------------------------------
        */

        $cleanBarcodes = array_values(
            array_unique(
                array_filter(
                    array_map(
                        'trim',
                        $this->barcodes
                    )
                )
            )
        );

        /*
        |--------------------------------------------------------------------------
        | Check duplicate barcodes against other products
        |--------------------------------------------------------------------------
        */

        $conflictingBarcodes = ProductBarcode::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('barcode', $cleanBarcodes)
            ->when(
                $this->isEditing && $this->product_id,
                fn ($query) =>
                    $query->where(
                        'product_id',
                        '!=',
                        $this->product_id
                    )
            )
            ->pluck('barcode')
            ->unique()
            ->values();

        if ($conflictingBarcodes->isNotEmpty()) {
            $message = 'الباركود مستخدم مسبقاً في منتج آخر: '.$conflictingBarcodes->implode('، ');
            $this->addError(
                'barcodes',
                $message
            );
            Flux::toast(text: $message, duration: 5000, variant: 'danger');

            return;
        }

        /*
        |--------------------------------------------------------------------------
        | Validate branch ownership
        |--------------------------------------------------------------------------
        */

        $activeBranchId = $this->activeBranchId();
        $branchExists = $activeBranchId && DB::table('branches')
            ->where('tenant_id', $tenantId)
            ->where('id', $activeBranchId)
            ->exists();

        if (!$branchExists) {
            session()->flash('error', 'اختر الفرع الحالي قبل حفظ المنتج أو تعديل أسعاره.');

            return;
        }

        // A new product is added to every branch: with the same prices when "unified price" is on,
        // otherwise at price 0 (and no stock) in the other branches until each sets its own price.
        $branchIds = $this->isEditing
            ? collect([(int) $activeBranchId])->merge(
                collect($this->priceEditableBranchIds())
                    ->filter(fn (int $branchId): bool => $branchId !== (int) $activeBranchId && array_key_exists($branchId, $this->branchPricesInput))
            )->values()
            : DB::table('branches')->where('tenant_id', $tenantId)->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id);

        if ($branchIds->isEmpty()) {
            session()->flash(
                'error',
                'لا يوجد فرع تابع لهذا المتجر.'
            );

            return;
        }

        if ($this->isEditing && ! in_array((int) $activeBranchId, $this->priceEditableBranchIds(), true)) {
            $currentPrices = DB::table('branch_products')
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $activeBranchId)
                ->where('product_id', $this->product_id)
                ->first(['retail_price', 'wholesale_price', 'min_wholesale_quantity']);
            $submittedPrices = $this->branchPricesInput[$activeBranchId] ?? [];
            $pricesChanged = abs((float) ($submittedPrices['retail_price'] ?? 0) - (float) ($currentPrices->retail_price ?? 0)) >= 0.005
                || abs((float) ($submittedPrices['wholesale_price'] ?? 0) - (float) ($currentPrices->wholesale_price ?? 0)) >= 0.005
                || (int) ($submittedPrices['min_wholesale_quantity'] ?? 1) !== (int) ($currentPrices->min_wholesale_quantity ?? 1);

            abort_if($pricesChanged || filled($this->newOfferQuantity) || filled($this->newOfferPrice), 403, 'لا تملك صلاحية تعديل أسعار هذا الفرع.');
        }

        /*
        |--------------------------------------------------------------------------
        | Upload Main Image
        |--------------------------------------------------------------------------
        */

        $mainImagePath = $this->existing_image;

        if ($this->image) {
            $mainImagePath = $this->image->store(
                'products',
                'public'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Additional Images
        |--------------------------------------------------------------------------
        */

        $additionalImagePaths =
            $this->existing_images;

        if (!empty($this->images)) {
            foreach ($this->images as $uploadedImage) {
                $additionalImagePaths[] =
                    $uploadedImage->store(
                        'products/gallery',
                        'public'
                    );
            }
        }

        $additionalImagePaths = array_values(
            array_unique(
                array_filter($additionalImagePaths)
            )
        );

        /*
        |--------------------------------------------------------------------------
        | Product Data
        |--------------------------------------------------------------------------
        */

        $productData = [
            'tenant_id' => $tenantId,
            'category_id' => $this->category_id ?: null,
            'web_category_id' => $this->web_category_id ?: null,
            'name' => trim($this->name),
            'cost_price' => $this->cost_price,
            'is_price_unified' => $this->is_price_unified,
            'show_in_website' => $this->show_in_website,
            'image' => $mainImagePath,
            'images' => $additionalImagePaths,
        ];

        try {
            DB::transaction(function () use (
                $tenantId,
                $productData,
                $cleanBarcodes,
                $branchIds,
                $stockQuantityChanged,
                $activeBranchId,
                $device,
                $previousPrices
            ) {
                /*
                |--------------------------------------------------------------------------
                | Product
                |--------------------------------------------------------------------------
                */

                if (
                    $this->isEditing &&
                    $this->product_id
                ) {
                    $product = Product::query()
                        ->where('tenant_id', $tenantId)
                        ->findOrFail($this->product_id);

                    $oldMainImage = $product->image;

                    $product->update($productData);

                    /*
                    |--------------------------------------------------------------------------
                    | Delete old main image only after successful replacement
                    |--------------------------------------------------------------------------
                    */

                    if (
                        $this->image &&
                        $oldMainImage &&
                        $oldMainImage !== $mainImagePath
                    ) {
                        Storage::disk('public')
                            ->delete($oldMainImage);
                    }
                } else {
                    $product = $device->enabled() ? $device->createProduct($productData) : Product::create(
                        $productData
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Branch Prices
                |--------------------------------------------------------------------------
                */

                foreach ($branchIds as $branchId) {
                    if ($this->is_price_unified) {
                        $payload = [
                            'retail_price' =>
                                $this->retail_price,

                            'wholesale_price' =>
                                filled($this->wholesale_price) ? $this->wholesale_price : 0,

                            'min_wholesale_quantity' =>
                                $this->min_wholesale_quantity,

                            'updated_at' => now(),
                        ];
                    } else {
                        $branchData =
                            $this->branchPricesInput[$branchId]
                            ?? [];

                        $payload = [
                            'retail_price' =>
                                filled($branchData['retail_price'] ?? null)
                                ? $branchData['retail_price']
                                : 0,

                            'wholesale_price' =>
                                filled($branchData['wholesale_price'] ?? null)
                                ? $branchData['wholesale_price']
                                : 0,

                            'min_wholesale_quantity' =>
                                $branchData['min_wholesale_quantity']
                                ?? 1,

                            'updated_at' => now(),
                        ];
                    }

                    if ($branchId === $this->activeBranchId()) {
                        $payload['alert_quantity'] = round((float) $this->alertQuantity, 2);
                    } elseif (! $this->is_price_unified && array_key_exists($branchId, $this->branchPricesInput)) {
                        // Other branches are priced here by their retail price only; when editing, the rest stays as it is.
                        if ($this->isEditing) {
                            $payload = ['retail_price' => $payload['retail_price'], 'updated_at' => $payload['updated_at']];
                        }
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Correct updateOrInsert behavior
                    |--------------------------------------------------------------------------
                    */

                    $existingBranchProduct =
                        DB::table('branch_products')
                            ->where('tenant_id', $tenantId)
                            ->where('branch_id', $branchId)
                            ->where('product_id', $product->id)
                            ->exists();

                    if ($existingBranchProduct) {
                        if (
                            $this->isEditing &&
                            $branchId === $this->activeBranchId() &&
                            $stockQuantityChanged
                        ) {
                            $payload = array_merge(
                                $payload,
                                ['stock_quantity' => (float) $this->stockQuantity],
                                StockMovementContext::attributes()
                            );
                        }

                        DB::table('branch_products')
                            ->where('tenant_id', $tenantId)
                            ->where('branch_id', $branchId)
                            ->where('product_id', $product->id)
                            ->update($payload);
                    } else {
                        DB::table('branch_products')
                            ->insert(
                                array_merge(
                                    [
                                        'tenant_id' =>
                                            $tenantId,

                                        'branch_id' =>
                                            $branchId,

                                        'product_id' =>
                                            $product->id,

                                        'stock_quantity' =>
                                            $branchId === $this->activeBranchId()
                                                ? (float) $this->stockQuantity
                                                : 0,

                                        ...($branchId === $this->activeBranchId() && (float) $this->stockQuantity > 0
                                            ? array_merge(StockMovementContext::attributes(), ['stock_source_type' => 'opening'])
                                            : []),

                                        'created_at' =>
                                            now(),
                                    ],
                                    $payload
                                )
                            );
                    }
                }

                /*
                |--------------------------------------------------------------------------
                | Barcodes
                |--------------------------------------------------------------------------
                */

                ProductBarcode::query()
                    ->where('tenant_id', $tenantId)
                    ->where('product_id', $product->id)
                    ->delete();

                foreach ($cleanBarcodes as $barcode) {
                    ProductBarcode::create([
                        'tenant_id' => $tenantId,
                        'product_id' => $product->id,
                        'barcode' => $barcode,
                    ]);
                }

                if (! empty($this->newOfferQuantity) || ! empty($this->newOfferPrice)) {
                    ProductOffer::query()->create([
                        'tenant_id' => $tenantId,
                        'branch_id' => $activeBranchId,
                        'product_id' => $product->id,
                        'offer_quantity' => $this->newOfferQuantity,
                        'offer_price' => $this->newOfferPrice,
                        'start_at' => Carbon::parse($this->newOfferStartAt),
                        'end_at' => $this->newOfferHasEndDate && $this->newOfferEndAt ? Carbon::parse($this->newOfferEndAt) : null,
                        'is_active' => true,
                        'created_by' => auth()->id(),
                    ]);
                }

                if (! $this->isEditing) {
                    $device->queueProduct($tenantId, (int) $activeBranchId, (int) $product->id, (float) $this->stockQuantity);
                } elseif ($device->productIsUnsent($tenantId, (int) $product->id)) {
                    $device->queueProduct($tenantId, (int) $activeBranchId, (int) $product->id);
                } elseif ($previousPrices !== null && $this->branchPrices($tenantId, (int) $activeBranchId, (int) $product->id) != $previousPrices) {
                    $device->queuePriceChange($tenantId, (int) $activeBranchId, (int) $product->id, $previousPrices);
                }
            });

            $message = $this->isEditing
                ? 'تم تحديث بيانات المنتج بنجاح.'
                : 'تم إضافة المنتج بنجاح.';

            if ($this->posEmbedded) {
                Flux::toast(text: $message, duration: 5000, variant: 'success');
            } else {
                session()->flash('message', $message);
            }

            $this->closeModal();

            $this->resetPage();
        } catch (\Throwable $e) {
            report($e);

            /*
            |--------------------------------------------------------------------------
            | Remove newly uploaded files if transaction failed
            |--------------------------------------------------------------------------
            */

            if (
                $this->image &&
                $mainImagePath &&
                $mainImagePath !== $this->existing_image
            ) {
                Storage::disk('public')
                    ->delete($mainImagePath);
            }

            foreach ($additionalImagePaths as $path) {
                if (
                    !in_array(
                        $path,
                        $this->existing_images,
                        true
                    )
                ) {
                    Storage::disk('public')
                        ->delete($path);
                }
            }

            $message = 'حدث خطأ أثناء حفظ المنتج. يرجى المحاولة مرة أخرى.';

            if ($this->posEmbedded) {
                Flux::toast(text: $message, duration: 5000, variant: 'danger');
            } else {
                session()->flash('error', $message);
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Product Offers
    |--------------------------------------------------------------------------
    */

    public function openOfferModal(int $productId): void
    {
        if ($this->refusedOnDevice('على هذا الجهاز تُضاف الأصناف وتُعدَّل أسعارها فقط؛ عروض الكميات تُضاف وتُعدَّل من النظام المركزي.')) {
            return;
        }
        $tenantId = $this->tenantId();

        if (!$tenantId) {
            session()->flash('error', 'يرجى اختيار المتجر أولاً.');
            return;
        }

        $editableBranchIds = $this->priceEditableBranchIds();
        abort_if($editableBranchIds === [], 403, 'لا تملك صلاحية تعديل أسعار الفروع.');

        $product = Product::query()
            ->where('tenant_id', $tenantId)
            ->findOrFail($productId);

        $branches = DB::table('branches')
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $editableBranchIds)
            ->orderBy('name')
            ->get();

        if ($branches->isEmpty()) {
            session()->flash('error', 'يجب إنشاء فرع واحد على الأقل قبل إضافة عرض.');
            return;
        }

        $this->offerProductId = $product->id;
        $this->offerId = null;
        $this->offerProductName = $product->name;
        $this->offerBranchId = $this->activeBranchId();

        if (!$this->offerBranchId || !$branches->contains('id', $this->offerBranchId)) {
            $this->offerBranchId = (int) $branches->first()->id;
        }

        $this->offerQuantity = null;
        $this->offerPrice = null;
        $this->offerStartAt = now()->format('Y-m-d\TH:i');
        $this->offerHasEndDate = false;
        $this->offerEndAt = now()->addDays(7)->format('Y-m-d\TH:i');

        $this->resetValidation([
            'offerProductId',
            'offerBranchId',
            'offerQuantity',
            'offerPrice',
            'offerStartAt',
            'offerEndAt',
        ]);

        $this->loadOfferRetailPrice();
        $this->showOfferModal = true;
    }

    /**
     * Offers of the product being edited that have not ended yet, in the branches whose prices the user may change.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, ProductOffer>
     */
    public function currentProductOffers(): \Illuminate\Database\Eloquent\Collection
    {
        if (! $this->isEditing || ! $this->product_id || ($branchIds = $this->priceEditableBranchIds()) === []) {
            return new \Illuminate\Database\Eloquent\Collection;
        }

        return ProductOffer::query()
            ->where('tenant_id', $this->tenantId())
            ->where('product_id', $this->product_id)
            ->whereIn('branch_id', $branchIds)
            ->where(fn ($query) => $query->whereNull('end_at')->orWhere('end_at', '>=', now()))
            ->with('branch:id,name')
            ->orderBy('start_at')
            ->get();
    }

    public function editOffer(int $offerId): void
    {
        $tenantId = $this->tenantId();
        $offer = ProductOffer::query()
            ->where('tenant_id', $tenantId)
            ->with('product:id,name')
            ->findOrFail($offerId);
        $this->ensureCanEditBranchPrice((int) $offer->branch_id);

        $this->offerId = $offer->id;
        $this->offerProductId = $offer->product_id;
        $this->offerProductName = $offer->product?->name ?? '';
        $this->offerBranchId = $offer->branch_id;
        $this->offerQuantity = (string) $offer->offer_quantity;
        $this->offerPrice = (string) $offer->offer_price;
        $this->offerStartAt = $offer->start_at?->format('Y-m-d\\TH:i');
        $this->offerHasEndDate = $offer->end_at !== null;
        $this->offerEndAt = $offer->end_at?->format('Y-m-d\\TH:i');
        $this->resetValidation();
        $this->loadOfferRetailPrice();
        $this->showOfferModal = true;
    }

    public function deleteOffer(int $offerId): void
    {
        if ($this->refusedOnDevice('على هذا الجهاز تُضاف الأصناف وتُعدَّل أسعارها فقط؛ عروض الكميات تُضاف وتُعدَّل من النظام المركزي.')) {
            return;
        }
        $offer = ProductOffer::query()
            ->where('tenant_id', $this->tenantId())
            ->findOrFail($offerId);
        $this->ensureCanEditBranchPrice((int) $offer->branch_id);

        $offer->delete();
        session()->flash('message', 'تم حذف العرض.');
    }

    public function closeOfferModal(): void
    {
        $this->showOfferModal = false;
        $this->offerId = null;
        $this->offerProductId = null;
        $this->offerBranchId = null;
        $this->offerQuantity = null;
        $this->offerPrice = null;
        $this->offerStartAt = null;
        $this->offerEndAt = null;
        $this->offerHasEndDate = false;
        $this->offerProductName = '';
        $this->resetValidation([
            'offerBranchId',
            'offerQuantity',
            'offerPrice',
            'offerStartAt',
            'offerEndAt',
        ]);
    }

    public function updatedOfferHasEndDate(bool $value): void
    {
        if (!$value) {
            $this->offerEndAt = null;
            $this->resetValidation('offerEndAt');
            return;
        }

        if (!$this->offerEndAt) {
            $this->offerEndAt = now()->addDays(7)->format('Y-m-d\TH:i');
        }
    }

    public bool $updateOfferRetailPrice = false;
    public string $offerRetailPrice = '';

    private function loadOfferRetailPrice(): void
    {
        $this->updateOfferRetailPrice = true;
        $this->offerRetailPrice = (string) (\App\Models\BranchProduct::query()
            ->where('tenant_id', $this->tenantId())->where('branch_id', $this->offerBranchId)
            ->where('product_id', $this->offerProductId)->value('retail_price') ?? '0.00');
    }

    public function updatedOfferBranchId(): void
    {
        $this->loadOfferRetailPrice();
    }

    public function saveOffer(): void
    {
        if ($this->refusedOnDevice('على هذا الجهاز تُضاف الأصناف وتُعدَّل أسعارها فقط؛ عروض الكميات تُضاف وتُعدَّل من النظام المركزي.')) {
            return;
        }
        $tenantId = $this->tenantId();
        abort_if($this->priceEditableBranchIds() === [], 403, 'لا تملك صلاحية تعديل أسعار الفروع.');
        if ($this->offerBranchId) {
            $this->ensureCanEditBranchPrice((int) $this->offerBranchId);
        }

        if ($this->offerId) {
            $this->ensureCanEditBranchPrice((int) ProductOffer::query()->where('tenant_id', $tenantId)->whereKey($this->offerId)->value('branch_id'));
        }

        if (!$tenantId || !$this->offerProductId) {
            session()->flash('error', 'تعذر تحديد المنتج أو المتجر.');
            return;
        }

        $this->validate([
            'offerBranchId' => [
                'required',
                'integer',
                Rule::exists('branches', 'id')->where(fn ($q) =>
                    $q->where('tenant_id', $tenantId)
                ),
            ],
            'offerRetailPrice' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'offerQuantity' => ['required', 'numeric', 'gt:0'],
            'offerPrice' => ['required', 'numeric', 'min:0'],
            'offerStartAt' => ['required', 'date'],
            'offerEndAt' => [
                'nullable',
                'date',
                'after_or_equal:offerStartAt',
            ],
        ], [
            'offerBranchId.required' => 'اختر الفرع.',
            'offerBranchId.exists' => 'الفرع غير تابع لهذا المتجر.',
            'offerQuantity.required' => 'أدخل كمية العرض.',
            'offerQuantity.gt' => 'كمية العرض يجب أن تكون أكبر من صفر.',
            'offerPrice.required' => 'أدخل سعر العرض.',
            'offerPrice.min' => 'سعر العرض لا يمكن أن يكون سالباً.',
            'offerStartAt.required' => 'حدد بداية العرض.',
            'offerEndAt.after_or_equal' => 'نهاية العرض يجب أن تكون بعد البداية أو مساوية لها.',
        ]);

        $productExists = Product::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($this->offerProductId)
            ->exists();

        if (!$productExists) {
            session()->flash('error', 'المنتج غير موجود أو لا يتبع لهذا المتجر.');
            return;
        }

        $startAt = Carbon::parse($this->offerStartAt);
        $endAt = $this->offerHasEndDate && $this->offerEndAt
            ? Carbon::parse($this->offerEndAt)
            : null;

        /*
        |--------------------------------------------------------------------------
        | Check overlapping offers
        |--------------------------------------------------------------------------
        | NULL end_at means the offer is open-ended/infinite.
        */

        $overlap = ProductOffer::query()
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $this->offerBranchId)
            ->where('product_id', $this->offerProductId)
            ->when($this->offerId, fn ($query) => $query->where('id', '!=', $this->offerId))
            ->where('is_active', true)
            ->where('start_at', '<=', $endAt ?? now()->addYears(100))
            ->where(function ($query) use ($startAt) {
                $query->whereNull('end_at')
                    ->orWhere('end_at', '>=', $startAt);
            })
            ->exists();

        if ($overlap) {
            $this->addError(
                'offerStartAt',
                'يوجد عرض آخر متداخل لنفس المنتج والفرع في هذه الفترة.'
            );
            return;
        }

        $offerData = [
            'branch_id' => (int) $this->offerBranchId,
            'product_id' => (int) $this->offerProductId,
            'offer_quantity' => $this->offerQuantity,
            'offer_price' => $this->offerPrice,
            'start_at' => $startAt,
            'end_at' => $endAt,
            'is_active' => true,
        ];

        \Illuminate\Support\Facades\DB::transaction(function () use ($tenantId, $offerData): void {
            if ($this->offerId) {
                ProductOffer::query()
                    ->where('tenant_id', $tenantId)
                    ->whereKey($this->offerId)
                    ->update($offerData);
                session()->flash('message', 'تم تعديل العرض بنجاح.');
            } else {
                ProductOffer::create($offerData + [
                    'tenant_id' => $tenantId,
                    'created_by' => auth()->id(),
                ]);
                session()->flash('message', 'تمت إضافة العرض بنجاح.');
            }

            \App\Models\BranchProduct::query()->updateOrCreate([
                'tenant_id' => $tenantId, 'branch_id' => $this->offerBranchId, 'product_id' => $this->offerProductId,
            ], ['retail_price' => $this->offerRetailPrice]);
            Product::query()->where('tenant_id', $tenantId)->whereKey($this->offerProductId)->update(['is_price_unified' => false]);
        });

        if ($this->posEmbedded) {
            Flux::toast(text: session()->pull('message', 'تم حفظ العرض.'), duration: 4000, variant: 'success');
        }

        $this->closeOfferModal();
    }

    /*
    |--------------------------------------------------------------------------
    | Category
    |--------------------------------------------------------------------------
    */

    public function openCategoryModal(): void
    {
        if ($this->refusedOnDevice('على هذا الجهاز تُضاف الأصناف وتُعدَّل أسعارها فقط؛ التصنيفات تُضاف من النظام المركزي.')) {
            return;
        }
        $this->newCategoryName = '';
        $this->newCategoryCode = '';

        $this->resetValidation([
            'newCategoryName',
            'newCategoryCode',
        ]);

        $this->showCategoryModal = true;
    }

    public function closeCategoryModal(): void
    {
        $this->showCategoryModal = false;

        $this->newCategoryName = '';
        $this->newCategoryCode = '';

        $this->resetValidation([
            'newCategoryName',
            'newCategoryCode',
        ]);
    }

    public function saveCategory(): void
    {
        if ($this->refusedOnDevice('على هذا الجهاز تُضاف الأصناف وتُعدَّل أسعارها فقط؛ التصنيفات تُضاف من النظام المركزي.')) {
            return;
        }
        $this->authorize('categories.create');
        $tenantId = $this->tenantId();

        if (!$tenantId) {
            session()->flash(
                'error',
                'يرجى اختيار المتجر أولاً.'
            );

            return;
        }

        $this->validate([
            'newCategoryName' => [
                'required',
                'string',
                'max:255',
            ],

            'newCategoryCode' => [
                'nullable',
                'string',
                'max:50',

                Rule::unique(
                    'categories',
                    'code'
                )->where(
                    fn ($query) =>
                        $query->where(
                            'tenant_id',
                            $tenantId
                        )
                ),
            ],
        ]);

        $category = Category::create([
            'tenant_id' => $tenantId,
            'name' => trim($this->newCategoryName),
            'code' =>
                $this->newCategoryCode !== ''
                    ? trim($this->newCategoryCode)
                    : null,
            'is_active' => true,
        ]);

        $this->category_id = $category->id;

        $this->closeCategoryModal();

        session()->flash(
            'message',
            'تم إنشاء التصنيف وتحديده للمنتج.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Delete
    |--------------------------------------------------------------------------
    */

    public function delete(int $id): void
    {
        if ($this->refusedOnDevice('على هذا الجهاز تُضاف الأصناف وتُعدَّل أسعارها فقط؛ احذف الأصناف من النظام المركزي.')) {
            return;
        }
        $this->authorize('products.delete');
        $tenantId = $this->tenantId();

        if (!$tenantId) {
            session()->flash(
                'error',
                'يرجى اختيار المتجر أولاً.'
            );

            return;
        }

        try {
            DB::transaction(function () use (
                $tenantId,
                $id
            ) {
                $product = Product::query()
                    ->where('tenant_id', $tenantId)
                    ->findOrFail($id);

                /*
                |--------------------------------------------------------------------------
                | Images
                |--------------------------------------------------------------------------
                */

                if ($product->image) {
                    Storage::disk('public')
                        ->delete($product->image);
                }

                $images = is_array($product->images)
                    ? $product->images
                    : (
                        json_decode(
                            $product->images ?? '[]',
                            true
                        ) ?: []
                    );

                foreach ($images as $path) {
                    Storage::disk('public')
                        ->delete($path);
                }

                /*
                |--------------------------------------------------------------------------
                | Branch Products
                |--------------------------------------------------------------------------
                */

                DB::table('branch_products')
                    ->where('tenant_id', $tenantId)
                    ->where('product_id', $product->id)
                    ->delete();

                /*
                |--------------------------------------------------------------------------
                | Barcodes
                |--------------------------------------------------------------------------
                */

                ProductBarcode::query()
                    ->where('tenant_id', $tenantId)
                    ->where('product_id', $product->id)
                    ->delete();

                /*
                |--------------------------------------------------------------------------
                | Product
                |--------------------------------------------------------------------------
                */

                $product->delete();
            });

            session()->flash(
                'message',
                'تم نقل المنتج إلى سلة المهملات.'
            );

            $this->resetPage();
        } catch (\Throwable $e) {
            report($e);

            session()->flash(
                'error',
                'تعذر حذف المنتج حالياً.'
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Modal
    |--------------------------------------------------------------------------
    */

    public function updatedShowModal(bool $value): void
    {
        if ($this->posEmbedded && !$value) {
            $this->dispatch('pos-product-form-closed');
        }
    }

    public function closeModal(): void
    {
        $this->showModal = false;
        if ($this->posEmbedded) {
            $this->dispatch('pos-product-form-closed');
        }

        $this->resetInputFields();
    }

    private function resetInputFields(): void
    {
        $this->product_id = null;
        $this->category_id = null;
        $this->web_category_id = null;

        $this->name = '';

        $this->barcodes = [''];

        $this->cost_price = '0.00';
        $this->retail_price = '';
        $this->wholesale_price = '';

        $this->min_wholesale_quantity = 1;
        $this->stockQuantity = '0';
        $this->originalStockQuantity = '0';
        $this->alertQuantity = '5';

        $this->is_price_unified = false;
        $this->newOfferQuantity = '';
        $this->newOfferPrice = '';
        $this->newOfferStartAt = '';
        $this->newOfferHasEndDate = false;
        $this->newOfferEndAt = '';

        $this->branchPricesInput = [];

        $this->show_in_website = true;

        $this->image = null;
        $this->existing_image = null;

        $this->images = [];
        $this->existing_images = [];

        $this->isEditing = false;

        $this->resetValidation();
    }

    /*
    |--------------------------------------------------------------------------
    | Render
    |--------------------------------------------------------------------------
    */

    public function render()
    {
        $tenantId = $this->tenantId();

        $branchId = $this->activeBranchId();

        /*
        |--------------------------------------------------------------------------
        | Categories
        |--------------------------------------------------------------------------
        */

        $categories = collect();

        if ($tenantId) {
            $categories = Category::query()
                ->where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name']);
        }

        /*
        |--------------------------------------------------------------------------
        | Branches
        |--------------------------------------------------------------------------
        */

        $allBranches = collect();
        $priceEditableBranchIds = $this->priceEditableBranchIds();

        if ($tenantId) {
            $allBranches = DB::table('branches')
                ->where('tenant_id', $tenantId)
                ->orderBy('name')
                ->get(['id', 'name']);
        }

        /*
        |--------------------------------------------------------------------------
        | Products Query
        |--------------------------------------------------------------------------
        */

        $productsQuery = Product::query()
            ->where('tenant_id', $tenantId)
            ->with([
                'category',
                'barcodes',
            ])
            ->when(
                $this->search !== '',
                function ($query) {
                    $search = app(PosProductSearch::class)->normalize($this->search);


                    $searchService = app(PosProductSearch::class);
                    $query->where(function ($matches) use ($searchService, $search): void {
                        $searchService->apply($matches->getQuery(), $search, (int) $this->tenantId());
                        $matches->orWhere(function ($nameMatches) use ($searchService, $search): void {
                            $searchService->applyContains($nameMatches->getQuery(), $search);
                        });
                    });
                }
            )
            ->when(
                $this->selectedCategoryFilter !== '',
                function ($query) {
                    $query->where(
                        'category_id',
                        $this->selectedCategoryFilter
                    );
                }
            )
            ->when(
                $this->selectedWebsiteFilter !== '' &&
                $this->selectedWebsiteFilter !== null,
                function ($query) {
                    $query->where(
                        'show_in_website',
                        $this->selectedWebsiteFilter === '1'
                    );
                }
            )
            ->when(in_array($this->stockFilter, ['available', 'empty', 'low', 'unpriced'], true), function ($query) use ($tenantId, $branchId): void {
                $query->whereHas('branchProducts', function ($stock) use ($tenantId, $branchId): void {
                    $stock->where('tenant_id', $tenantId)->when($branchId, fn ($q) => $q->where('branch_id', $branchId));
                    match ($this->stockFilter) {
                        'available' => $stock->where('stock_quantity', '>', 0),
                        'empty' => $stock->where('stock_quantity', '<=', 0),
                        'low' => $stock->whereColumn('stock_quantity', '<=', 'alert_quantity'),
                        'unpriced' => $stock->where('retail_price', '<=', 0),
                    };
                });
            });

        match ($this->sort) {
            'name' => $productsQuery->orderBy('name')->orderBy('id'),
            'latest' => $productsQuery->latest('id'),
            default => $productsQuery->orderByRaw("CASE WHEN product_number IS NULL OR TRIM(product_number) = '' THEN 1 ELSE 0 END")
                ->orderByRaw("NULLIF(TRIM(product_number), '') " . ($this->sort === 'number_desc' ? 'desc' : 'asc'))->orderBy('id'),
        };

        /*
        |--------------------------------------------------------------------------
        | Statistics
        |--------------------------------------------------------------------------
        */

        $productStatistics = $tenantId
            ? Product::query()
                ->where('tenant_id', $tenantId)
                ->selectRaw('COUNT(*) as total_products')
                ->selectRaw('COALESCE(SUM(CASE WHEN show_in_website = ? THEN 1 ELSE 0 END), 0) as website_products', [true])
                ->selectRaw('COALESCE(SUM(CASE WHEN show_in_website = ? THEN 1 ELSE 0 END), 0) as hidden_products', [false])
                ->first()
            : null;

        $totalProducts = (int) ($productStatistics?->total_products ?? 0);
        $websiteProducts = (int) ($productStatistics?->website_products ?? 0);
        $hiddenProducts = (int) ($productStatistics?->hidden_products ?? 0);
        $totalCategories = $categories->count();

        /*
        |--------------------------------------------------------------------------
        | Paginated Products
        |--------------------------------------------------------------------------
        */

        $products = $productsQuery
            ->paginate(in_array($this->perPage, [12, 24, 48], true) ? $this->perPage : 12);

        /*
        |--------------------------------------------------------------------------
        | Current Branch Prices
        |--------------------------------------------------------------------------
        */

        $branchPrices = collect();
        $currentOffers = collect();

        if ($tenantId && $branchId && $products->isNotEmpty()) {
            $branchPrices = DB::table('branch_products')
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->whereIn('product_id', $products->pluck('id'))
                ->get()
                ->keyBy('product_id');

            $now = now();

            $currentOffers = ProductOffer::query()
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->whereIn('product_id', $products->pluck('id'))
                ->where('is_active', true)
                ->where('start_at', '<=', $now)
                ->where(function ($query) use ($now) {
                    $query->whereNull('end_at')
                        ->orWhere('end_at', '>=', $now);
                })
                ->orderBy('start_at')
                ->get()
                ->keyBy('product_id');
        }

        return $this->view([
            'products' => $products,
            'categories' => $categories,
            'webCategories' => \App\Models\WebCategory::query()->where('tenant_id', $tenantId)->orderBy('sort_order')->orderBy('name')->get(),
            'branchPrices' => $branchPrices,
            'currentOffers' => $currentOffers,
            'allBranches' => $allBranches,

            'totalProducts' => $totalProducts,
            'websiteProducts' => $websiteProducts,
            'hiddenProducts' => $hiddenProducts,
            'totalCategories' => $totalCategories,

            'activeBranchId' => $branchId,
            'priceEditableBranchIds' => $priceEditableBranchIds,
            'offerBranches' => $allBranches->whereIn('id', $priceEditableBranchIds)->values(),
            'branchPriceButtonLabel' => count($priceEditableBranchIds) > 1 ? 'تعديل أسعار الفروع' : 'تعديل سعر هذا الفرع',
        ])->layout('layouts::tenant');
    }
};
?>

<flux:main data-search-nav class="space-y-4 bg-wp-bg" dir="rtl">
    @if (!$posEmbedded)

    {{-- ================================================================
        FLASH MESSAGES
    ================================================================= --}}

    @if (session()->has('message'))
        <div data-flash-notice data-flash-variant="success"
            class="flex items-start gap-3 rounded-lg border border-(--ui-success)/30 bg-(--ui-success-soft) p-4 text-(--ui-success-text) shadow-sm"
        >
            <div class="flex size-9 shrink-0 items-center justify-center rounded-xl bg-(--ui-success-soft)">
                <flux:icon name="check-circle" class="size-5" />
            </div>

            <div class="flex-1">
                <div class="font-semibold">تمت العملية بنجاح</div>
                <div class="mt-0.5 text-sm opacity-80">
                    {{ session('message') }}
                </div>
            </div>
        </div>
    @endif

    @if (session()->has('error'))
        <div data-flash-notice data-flash-variant="error"
            class="flex items-start gap-3 rounded-lg border border-(--ui-danger)/30 bg-(--ui-danger-soft) p-4 text-(--ui-danger-text) shadow-sm"
        >
            <div class="flex size-9 shrink-0 items-center justify-center rounded-xl bg-(--ui-danger-soft)">
                <flux:icon name="exclamation-triangle" class="size-5" />
            </div>

            <div class="flex-1">
                <div class="font-semibold">تعذر تنفيذ العملية</div>

                <div class="mt-0.5 text-sm opacity-80">
                    {{ session('error') }}
                </div>
            </div>
        </div>
    @endif


    {{-- ================================================================
        HEADER
    ================================================================= --}}

    <div class="flex flex-col gap-5 lg:flex-row lg:items-center lg:justify-between">

        <div class="flex items-start gap-4">

            <div class="flex size-12 shrink-0 items-center justify-center rounded-lg bg-wp-primary-soft text-wp-primary">
                <flux:icon name="cube" class="size-6" />
            </div>

            <div>
                <flux:heading size="xl" level="1">
                    المنتجات
                </flux:heading>

                <flux:subheading class="mt-1">
                    إدارة المنتجات والأسعار والباركودات والفروع من مكان واحد.
                </flux:subheading>
            </div>

        </div>

        <div class="flex flex-wrap items-center gap-2">

            <flux:button
                variant="primary"
                icon="plus"
                wire:click="openCreateModal"
            >
                إضافة منتج
            </flux:button>

        </div>

    </div>


    {{-- ================================================================
        STATISTICS
    ================================================================= --}}

    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">

        {{-- Total --}}

        <div class="rounded-lg border border-wp-border bg-(--ui-surface) p-5 shadow-sm">

            <div class="flex items-center justify-between">

                <div>
                    <div class="text-sm text-(--ui-text-muted)">
                        إجمالي المنتجات
                    </div>

                    <div class="mt-2 text-2xl font-bold text-(--ui-text) dark:text-white">
                        {{ number_format($totalProducts) }}
                    </div>
                </div>

                <div class="flex size-11 items-center justify-center rounded-lg bg-wp-primary-soft text-wp-primary">
                    <flux:icon name="cube" class="size-5" />
                </div>

            </div>

        </div>


        {{-- Website --}}

        <div class="rounded-lg border border-wp-border bg-(--ui-surface) p-5 shadow-sm">

            <div class="flex items-center justify-between">

                <div>
                    <div class="text-sm text-(--ui-text-muted)">
                        معروض في الموقع
                    </div>

                    <div class="mt-2 text-2xl font-bold text-(--ui-success-text)">
                        {{ number_format($websiteProducts) }}
                    </div>
                </div>

                <div class="flex size-11 items-center justify-center rounded-xl bg-(--ui-success-soft) text-(--ui-success-text)">
                    <flux:icon name="globe-alt" class="size-5" />
                </div>

            </div>

        </div>


        {{-- Hidden --}}

        <div class="rounded-lg border border-wp-border bg-(--ui-surface) p-5 shadow-sm">

            <div class="flex items-center justify-between">

                <div>
                    <div class="text-sm text-(--ui-text-muted)">
                        مخفي من الموقع
                    </div>

                    <div class="mt-2 text-2xl font-bold text-(--ui-warning-text)">
                        {{ number_format($hiddenProducts) }}
                    </div>
                </div>

                <div class="flex size-11 items-center justify-center rounded-xl bg-(--ui-warning-soft) text-(--ui-warning-text)">
                    <flux:icon name="eye-slash" class="size-5" />
                </div>

            </div>

        </div>


        {{-- Categories --}}

        <div class="rounded-lg border border-wp-border bg-(--ui-surface) p-5 shadow-sm">

            <div class="flex items-center justify-between">

                <div>
                    <div class="text-sm text-(--ui-text-muted)">
                        التصنيفات النشطة
                    </div>

                    <div class="mt-2 text-2xl font-bold text-wp-primary">
                        {{ number_format($totalCategories) }}
                    </div>
                </div>

                <div class="flex size-11 items-center justify-center rounded-xl bg-wp-primary-soft text-wp-primary">
                    <flux:icon name="squares-2x2" class="size-5" />
                </div>

            </div>

        </div>

    </div>


    {{-- ================================================================
        SEARCH / FILTERS
    ================================================================= --}}

    <div class="rounded-lg border border-wp-border bg-(--ui-surface) p-4 shadow-sm">

        <div class="mb-4 flex flex-col gap-1">

            <div class="font-semibold text-(--ui-text) dark:text-white">
                البحث والتصفية
            </div>

            <div class="text-sm text-(--ui-text-muted)">
                ابحث برقم الصنف أو الاسم أو الباركود، ثم استخدم الفلاتر لتضييق النتائج.
            </div>

        </div>

        <div class="grid grid-cols-1 gap-3 lg:grid-cols-12">

            {{-- Search --}}

            <div class="lg:col-span-6">

                <flux:input
                    data-search-input wire:model.live.debounce.300ms="search"
                    placeholder="ابحث برقم الصنف أو الاسم أو الباركود..."
                    icon="magnifying-glass"
                />

            </div>


            <div class="lg:col-span-3"><label class="mb-1 block text-xs">الترتيب</label><select wire:model.live="sort" class="w-full rounded-xl border border-(--ui-border) bg-(--ui-surface) p-2 text-sm">
                <option value="product_number">رقم الصنف تصاعديًا</option><option value="number_desc">رقم الصنف تنازليًا</option><option value="name">اسم الصنف</option><option value="latest">الأحدث</option>
            </select></div>
            <div class="lg:col-span-3"><label class="mb-1 block text-xs">المخزون والأسعار</label><select wire:model.live="stockFilter" class="w-full rounded-xl border border-(--ui-border) bg-(--ui-surface) p-2 text-sm">
                <option value="">كل الأصناف</option><option value="available">متوفر بالمخزون</option><option value="empty">نفد المخزون</option><option value="low">تحت حد التنبيه</option><option value="unpriced">بدون سعر بيع</option>
            </select></div>
            <div class="lg:col-span-3"><label class="mb-1 block text-xs">عدد النتائج</label><select wire:model.live="perPage" class="w-full rounded-xl border border-(--ui-border) bg-(--ui-surface) p-2 text-sm"><option value="12">12 لكل صفحة</option><option value="24">24 لكل صفحة</option><option value="48">48 لكل صفحة</option></select></div>
            <div class="flex items-end lg:col-span-3"><button type="button" wire:click="clearFilters" class="rounded-xl border border-(--ui-border) px-3 py-2 text-sm">مسح الفلاتر</button></div>

            {{-- Category --}}

            <div class="lg:col-span-3">

                <select
                    wire:model.live="selectedCategoryFilter"
                    class="h-10 w-full rounded-xl border border-(--ui-border) bg-(--ui-surface) px-3 text-sm text-(--ui-text) outline-none transition focus:border-wp-primary focus:ring-2 focus:ring-wp-primary/20"
                >
                    <option value="">
                        جميع التصنيفات
                    </option>

                    @foreach ($categories as $category)
                        <option value="{{ $category->id }}">
                            {{ $category->name }}
                        </option>
                    @endforeach
                </select>

            </div>


            {{-- Website --}}

            <div class="lg:col-span-3">

                <select
                    wire:model.live="selectedWebsiteFilter"
                    class="h-10 w-full rounded-xl border border-(--ui-border) bg-(--ui-surface) px-3 text-sm text-(--ui-text) outline-none transition focus:border-wp-primary focus:ring-2 focus:ring-wp-primary/20"
                >
                    <option value="">
                        جميع حالات الموقع
                    </option>

                    <option value="1">
                        معروض في الموقع
                    </option>

                    <option value="0">
                        مخفي من الموقع
                    </option>
                </select>

            </div>

        </div>

    </div>


    {{-- ================================================================
        DESKTOP TABLE
    ================================================================= --}}

    <div class="hidden overflow-hidden rounded-lg border border-wp-border bg-(--ui-surface) shadow-sm xl:block">

        <div class="overflow-x-auto">

            <div class="app-table-scroll" role="region" aria-label="جدول البيانات — اسحب لعرض بقية الأعمدة" tabindex="0">

            <table class="w-full min-w-[1200px] text-right text-sm">

                <thead data-wp-table-head class="bg-wp-navy">

                    <tr class="text-xs font-bold text-white">

                        <th class="px-4 py-2.5">
                            المنتج
                        </th>

                        <th scope="col" class="px-4 py-2.5">
                            رقم المنتج
                        </th>

                        <th class="px-4 py-2.5">
                            التصنيف
                        </th>

                        <th class="px-4 py-2.5">
                            الباركود
                        </th>

                        <th class="px-4 py-2.5">
                            التكلفة
                        </th>

                        <th class="px-4 py-2.5">
                            التجزئة
                        </th>

                        <th class="px-4 py-2.5">
                            الجملة
                        </th>

                        <th class="px-4 py-2.5">
                            العرض
                        </th>

                        <th class="px-4 py-2.5">
                            التسعير
                        </th>

                        <th class="px-4 py-2.5">
                            الموقع
                        </th>

                        <th class="px-4 py-2.5 text-center">
                            الإجراءات
                        </th>

                    </tr>

                </thead>

                <tbody class="divide-y divide-(--ui-border)">

                    @if ($products->isNotEmpty())

                    @foreach ($products as $product)

                        @php
                            $priceData = $branchPrices[$product->id] ?? null;
                        @endphp

                        <tr data-search-option
                            wire:click="edit({{ $product->id }})"
                            class="cursor-pointer transition hover:bg-wp-primary-soft/70"
                        >

                            {{-- Product --}}

                            <td class="px-4 py-2.5">

                                <div class="flex items-center gap-3">

                                    @if ($product->image)

                                        <img
                                            src="{{ Storage::url($product->image) }}"
                                            alt="{{ $product->name }}"
                                            class="size-12 rounded-xl border border-(--ui-border) object-cover"
                                        >

                                    @else

                                        <div class="flex size-12 shrink-0 items-center justify-center rounded-xl bg-(--ui-surface-sunken) text-(--ui-text-muted)">
                                            <flux:icon name="photo" class="size-6" />
                                        </div>

                                    @endif

                                    <div class="min-w-0">

                                        <div class="font-semibold text-(--ui-text) dark:text-white">
                                            {{ $product->name }}
                                        </div>

                                    </div>

                                </div>

                            </td>


                            <td data-product-number class="whitespace-nowrap px-4 py-2.5 font-mono text-(--ui-text-secondary)">
                                {{ filled($product->product_number) ? $product->product_number : '—' }}
                            </td>

                            {{-- Category --}}

                            <td class="px-4 py-2.5">

                                @if ($product->category)

                                    <span class="inline-flex items-center rounded-lg bg-(--ui-surface-sunken) px-2.5 py-1 text-xs font-medium text-(--ui-text-secondary)">
                                        {{ $product->category->name }}
                                    </span>

                                @else

                                    <span class="text-xs text-(--ui-text-muted)">
                                        بدون تصنيف
                                    </span>

                                @endif

                            </td>


                            {{-- Barcode --}}

                            <td class="max-w-[180px] px-4 py-2.5">

                                @if ($product->barcodes->isNotEmpty())

                                    <div class="flex max-w-[180px] flex-wrap gap-1">

                                        @foreach ($product->barcodes->take(2) as $barcode)

                                            <span class="rounded-md border border-(--ui-border) bg-(--ui-surface-alt) px-2 py-1 font-mono text-xs text-(--ui-text-secondary)">
                                                {{ $barcode->barcode }}
                                            </span>

                                        @endforeach

                                        @if ($product->barcodes->count() > 2)

                                            <span class="rounded-md bg-wp-primary-soft px-2 py-1 text-xs font-semibold text-wp-primary">
                                                +{{ $product->barcodes->count() - 2 }}
                                            </span>

                                        @endif

                                    </div>

                                @else

                                    <span class="text-xs text-(--ui-text-muted)">
                                        لا يوجد
                                    </span>

                                @endif

                            </td>


                            {{-- Cost --}}

                            <td class="px-4 py-2.5">

                                <span class="font-medium text-(--ui-text-secondary)">
                                    {{ number_format($product->cost_price, 2) }}
                                </span>

                            </td>


                            {{-- Retail --}}

                            <td class="px-4 py-2.5">

                                <span class="font-bold text-(--ui-text) dark:text-white">
                                    {{ $priceData ? number_format($priceData->retail_price, 2) : '0.00' }}
                                </span>
                                @if ($priceEditableBranchIds !== [])
                                    <button type="button" wire:click.stop="editBranchPrice({{ $product->id }})" class="mt-1 block text-xs font-semibold text-wp-primary hover:underline">
                                        {{ $branchPriceButtonLabel }}
                                    </button>
                                @endif

                            </td>


                            {{-- Wholesale --}}

                            <td class="px-4 py-2.5">

                                <div class="font-semibold text-(--ui-text)">
                                    {{ $priceData ? number_format($priceData->wholesale_price, 2) : '0.00' }}
                                </div>

                                <div class="mt-1 text-xs text-(--ui-text-muted)">
                                    من {{ $priceData->min_wholesale_quantity ?? 1 }}
                                </div>

                            </td>


                            {{-- Offer --}}

                            <td class="px-4 py-2.5">

                                @php
                                    $currentOffer = $currentOffers[$product->id] ?? null;
                                @endphp

                                @if ($currentOffer)
                                    <div class="font-semibold text-(--ui-warning-text)">
                                        {{ number_format($currentOffer->offer_price, 2) }}
                                    </div>
                                    <div class="mt-1 text-xs text-(--ui-text-muted)">
                                        {{ number_format($currentOffer->offer_quantity, 2) }} قطعة
                                    </div>
                                @else
                                    <span class="text-xs text-(--ui-text-muted)">لا يوجد</span>
                                @endif

                            </td>


                            {{-- Pricing --}}

                            <td class="px-4 py-2.5">

                                @if ($product->is_price_unified)

                                    <span class="inline-flex items-center gap-1 rounded-full bg-wp-primary-soft px-2.5 py-1 text-xs font-medium text-wp-primary">
                                        <flux:icon name="link" class="size-3.5" />
                                        موحد
                                    </span>

                                @else

                                    <span class="inline-flex items-center gap-1 rounded-full bg-(--ui-warning-soft) px-2.5 py-1 text-xs font-medium text-(--ui-warning-text)">
                                        <flux:icon name="building-storefront" class="size-3.5" />
                                        حسب الفرع
                                    </span>

                                @endif

                            </td>


                            {{-- Website --}}

                            <td class="px-4 py-2.5">

                                <button
                                    type="button"
                                    wire:click.stop="toggleWebsiteStatus({{ $product->id }})"
                                    wire:loading.attr="disabled"
                                    wire:target="toggleWebsiteStatus({{ $product->id }})"
                                    class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold transition"
                                >

                                    @if ($product->show_in_website)

                                        <span class="inline-flex items-center gap-1.5 rounded-full bg-(--ui-success-soft) px-2.5 py-1 text-(--ui-success-text)">

                                            <span class="size-1.5 rounded-full bg-(--ui-success)"></span>

                                            معروض

                                        </span>

                                    @else

                                        <span class="inline-flex items-center gap-1.5 rounded-full bg-(--ui-surface-sunken) px-2.5 py-1 text-(--ui-text-muted)">

                                            <span class="size-1.5 rounded-full bg-zinc-400"></span>

                                            مخفي

                                        </span>

                                    @endif

                                </button>

                            </td>


                            {{-- Actions --}}

                            <td class="px-4 py-2.5">

                                <div class="flex items-center justify-center gap-1">
                                    @if ($priceEditableBranchIds === [])
                                    @elseif ($currentOffer)
                                        <flux:button variant="ghost" icon="pencil-square" class="text-(--ui-warning-text) hover:text-(--ui-warning-text)" wire:click.stop="editOffer({{ $currentOffer->id }})" title="تعديل العرض" />
                                        <flux:button variant="ghost" icon="trash" class="text-(--ui-danger-text) hover:text-(--ui-danger-text)" wire:click.stop="deleteOffer({{ $currentOffer->id }})" wire:confirm="هل تريد حذف عرض هذا الصنف؟" title="حذف العرض" />
                                    @else
                                        <flux:button
                                            variant="ghost"
                                            icon="tag"
                                            class="text-(--ui-warning-text) hover:text-(--ui-warning-text)"
                                            wire:click.stop="openOfferModal({{ $product->id }})"
                                            title="إضافة عرض"
                                        />
                                    @endif

                                    <flux:button
                                        variant="ghost"
                                        icon="pencil-square"
                                        wire:click.stop="edit({{ $product->id }})"
                                        title="تعديل المنتج"
                                    />

                                    <flux:button
                                        variant="ghost"
                                        icon="trash"
                                        class="text-(--ui-danger-text) hover:text-(--ui-danger-text)"
                                        wire:click.stop="delete({{ $product->id }})"
                                        wire:confirm="هل أنت متأكد من نقل هذا المنتج إلى سلة المهملات؟"
                                        title="حذف المنتج"
                                    />

                                </div>

                            </td>

                        </tr>

                    @endforeach

                    @endif

                    @if ($products->isEmpty())

                        <tr>

                            <td colspan="11" class="px-5 py-16 text-center">

                                <div class="mx-auto flex max-w-sm flex-col items-center">

                                    <div class="flex size-16 items-center justify-center rounded-lg bg-(--ui-surface-sunken) text-(--ui-text-muted)">
                                        <flux:icon name="cube-transparent" class="size-8" />
                                    </div>

                                    <div class="mt-4 font-semibold text-(--ui-text) dark:text-white">
                                        لا توجد منتجات
                                    </div>

                                    <p class="mt-1 text-sm text-(--ui-text-muted)">
                                        لم نجد منتجات مطابقة للبحث أو الفلاتر الحالية.
                                    </p>

                                    <flux:button
                                        class="mt-4"
                                        variant="subtle"
                                        wire:click="openCreateModal"
                                        icon="plus"
                                    >
                                        إضافة أول منتج
                                    </flux:button>

                                </div>

                            </td>

                        </tr>

                    @endif

                </tbody>

            </table>
            </div>

        </div>


        {{-- Pagination --}}

        @if ($products->hasPages())

            <div class="border-t border-(--ui-border) px-4 py-2.5">
                {{ $products->links() }}
            </div>

        @endif

    </div>


    {{-- ================================================================
        MOBILE / TABLET CARDS
    ================================================================= --}}

    <div class="space-y-3 xl:hidden">

        @if ($products->isNotEmpty())

        @foreach ($products as $product)

            @php
                $priceData = $branchPrices[$product->id] ?? null;
            @endphp

            <div data-search-option
                wire:click="edit({{ $product->id }})"
                class="cursor-pointer rounded-lg border border-wp-border bg-(--ui-surface) p-4 shadow-sm transition hover:border-wp-primary/40 hover:bg-wp-primary-soft/30"
            >

                <div class="flex gap-3">

                    @if ($product->image)

                        <img
                            src="{{ Storage::url($product->image) }}"
                            alt="{{ $product->name }}"
                            class="size-16 shrink-0 rounded-xl border border-(--ui-border) object-cover"
                        >

                    @else

                        <div class="flex size-16 shrink-0 items-center justify-center rounded-xl bg-(--ui-surface-sunken) text-(--ui-text-muted)">
                            <flux:icon name="photo" class="size-7" />
                        </div>

                    @endif


                    <div class="min-w-0 flex-1">

                        <div class="flex items-start justify-between gap-2">

                            <div class="min-w-0">

                                <div class="truncate font-semibold text-(--ui-text) dark:text-white">
                                    {{ $product->name }}
                                </div>

                                <div class="mt-1 text-xs text-(--ui-text-muted)">
                                    {{ $product->category->name ?? 'بدون تصنيف' }}
                                    <span class="font-mono">{{ $product->product_number }}</span>
                                </div>

                            </div>

                            @if ($product->show_in_website)

                                <span class="shrink-0 rounded-full bg-(--ui-success-soft) px-2 py-1 text-xs font-semibold text-(--ui-success-text)">
                                    معروض
                                </span>

                            @else

                                <span class="shrink-0 rounded-full bg-(--ui-surface-sunken) px-2 py-1 text-xs font-semibold text-(--ui-text-muted)">
                                    مخفي
                                </span>

                            @endif

                        </div>


                        <div class="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-4">

                            <div class="rounded-xl bg-(--ui-surface-alt) p-2.5">

                                <div class="text-xs text-(--ui-text-muted)">
                                    التكلفة
                                </div>

                                <div class="mt-1 text-sm font-semibold">
                                    {{ number_format($product->cost_price, 2) }}
                                </div>

                            </div>


                            <div class="rounded-xl bg-(--ui-surface-alt) p-2.5">

                                <div class="text-xs text-(--ui-text-muted)">
                                    التجزئة
                                </div>

                                <div class="mt-1 text-sm font-bold text-wp-primary">
                                    {{ $priceData ? number_format($priceData->retail_price, 2) : '0.00' }}
                                </div>
                                @if ($priceEditableBranchIds !== [])
                                    <button type="button" wire:click.stop="editBranchPrice({{ $product->id }})" class="mt-1 text-xs font-semibold text-wp-primary hover:underline">
                                        {{ $branchPriceButtonLabel }}
                                    </button>
                                @endif

                            </div>


                            <div class="rounded-xl bg-(--ui-surface-alt) p-2.5">

                                <div class="text-xs text-(--ui-text-muted)">
                                    الجملة
                                </div>

                                <div class="mt-1 text-sm font-semibold">
                                    {{ $priceData ? number_format($priceData->wholesale_price, 2) : '0.00' }}
                                </div>

                            </div>


                            @php
                                $currentOffer = $currentOffers[$product->id] ?? null;
                            @endphp

                            <div class="rounded-xl bg-(--ui-surface-alt) p-2.5">

                                <div class="text-xs text-(--ui-text-muted)">
                                    العرض الحالي
                                </div>

                                <div class="mt-1 text-sm font-semibold text-(--ui-warning-text)">
                                    @if ($currentOffer)
                                        {{ number_format($currentOffer->offer_price, 2) }} / {{ number_format($currentOffer->offer_quantity, 2) }}
                                    @else
                                        —
                                    @endif
                                </div>

                            </div>

                        </div>


                        @if ($product->barcodes->isNotEmpty())

                            <div class="mt-3 flex flex-wrap gap-1">

                                @foreach ($product->barcodes->take(3) as $barcode)

                                    <span class="rounded-md bg-(--ui-surface-sunken) px-2 py-1 font-mono text-xs text-(--ui-text-secondary)">
                                        {{ $barcode->barcode }}
                                    </span>

                                @endforeach

                                @if ($product->barcodes->count() > 3)

                                    <span class="rounded-md bg-wp-primary-soft px-2 py-1 text-xs font-semibold text-wp-primary">
                                        +{{ $product->barcodes->count() - 3 }}
                                    </span>

                                @endif

                            </div>

                        @endif

                    </div>

                </div>


                <div class="mt-4 flex items-center justify-between border-t border-(--ui-border) pt-3">

                    <div class="text-xs text-(--ui-text-muted)">

                        @if ($product->is_price_unified)
                            أسعار موحدة
                        @else
                            أسعار حسب الفروع
                        @endif

                    </div>

                    <div class="flex items-center gap-1">
                        @if ($priceEditableBranchIds === [])
                        @elseif ($currentOffer)
                            <flux:button size="sm" variant="subtle" icon="pencil-square" class="text-(--ui-warning-text)" wire:click.stop="editOffer({{ $currentOffer->id }})">تعديل العرض</flux:button>
                            <flux:button size="sm" variant="ghost" icon="trash" class="text-(--ui-danger-text)" wire:click.stop="deleteOffer({{ $currentOffer->id }})" wire:confirm="هل تريد حذف عرض هذا الصنف؟" />
                        @else
                            <flux:button
                                size="sm"
                                variant="subtle"
                                icon="tag"
                                class="text-(--ui-warning-text)"
                                wire:click.stop="openOfferModal({{ $product->id }})"
                            >
                                إضافة عرض
                            </flux:button>
                        @endif

                        <flux:button
                            size="sm"
                            variant="subtle"
                            icon="pencil-square"
                            wire:click.stop="edit({{ $product->id }})"
                        >
                            تعديل
                        </flux:button>

                        <flux:button
                            size="sm"
                            variant="ghost"
                            icon="trash"
                            class="text-(--ui-danger-text)"
                            wire:click.stop="delete({{ $product->id }})"
                            wire:confirm="هل أنت متأكد من نقل هذا المنتج إلى سلة المهملات؟"
                        />

                    </div>

                </div>

            </div>

        @endforeach

        @endif

        @if ($products->isEmpty())

            <div class="rounded-lg border border-wp-border bg-(--ui-surface) px-5 py-14 text-center">

                <div class="mx-auto flex size-16 items-center justify-center rounded-lg bg-(--ui-surface-sunken) text-(--ui-text-muted)">
                    <flux:icon name="cube-transparent" class="size-8" />
                </div>

                <div class="mt-4 font-semibold">
                    لا توجد منتجات
                </div>

                <p class="mt-1 text-sm text-(--ui-text-muted)">
                    لا توجد نتائج مطابقة للبحث الحالي.
                </p>

                <flux:button
                    class="mt-4"
                    variant="primary"
                    icon="plus"
                    wire:click="openCreateModal"
                >
                    إضافة منتج
                </flux:button>

            </div>

        @endif


        @if ($products->hasPages())

            <div class="rounded-lg border border-wp-border bg-(--ui-surface) p-4">
                {{ $products->links() }}
            </div>

        @endif

    </div>


    @endif

    {{-- ================================================================
        PRODUCT MODAL
    ================================================================= --}}

    <flux:modal
        wire:model="showModal"
        class="w-full max-w-6xl"
    >

        {{-- Two columns on laptops so the whole form fits without scrolling. --}}
        <form
            wire:submit.prevent="save"
            x-on:keydown.enter="if ($event.target.matches('textarea')) return; $event.preventDefault(); if (!$event.target.matches('input, select')) return; const fields = Array.from($el.querySelectorAll('input:not([type=hidden]):not([disabled]), select:not([disabled])')).filter(field => field.getClientRects().length > 0); const index = fields.indexOf($event.target); if (index >= 0) fields[index + 1]?.focus()"
            x-on:keydown.window.f3.prevent.stop="if ($wire.showModal) { $wire.save() }"
            class="flex max-h-[88vh] flex-col"
            data-product-form
        >

            {{-- Header --}}

            <div class="flex items-center gap-2 border-b border-(--ui-border) pb-3 pe-8">
                <div class="flex size-8 shrink-0 items-center justify-center rounded-lg bg-wp-primary-soft text-wp-primary">
                    <flux:icon name="{{ $isEditing ? 'pencil-square' : 'cube' }}" class="size-4" />
                </div>
                <flux:heading size="lg">{{ $isEditing ? 'تعديل المنتج' : 'إضافة منتج جديد' }}</flux:heading>
            </div>


            <div class="-mx-1 flex-1 overflow-y-auto px-1 py-3">

                <div class="grid gap-3 lg:grid-cols-5">

                    {{-- ================================================
                        MAIN COLUMN: name, category, barcodes, prices
                    ================================================= --}}

                    <div class="space-y-3 lg:col-span-3">

                        <section class="rounded-xl border border-(--ui-border) bg-(--ui-surface-alt)/60 p-3">

                            <div class="grid gap-3 sm:grid-cols-2">

                                <div>
                                    <label class="mb-1 block text-xs font-semibold text-(--ui-text-secondary)">اسم المنتج</label>
                                    <flux:input size="sm" wire:model="name" placeholder="مثال: آيفون 15 برو ماكس" />
                                    <flux:error name="name" />
                                </div>

                                <div>
                                    <label class="mb-1 block text-xs font-semibold text-(--ui-text-secondary)">التصنيف</label>
                                    <div class="flex gap-2">
                                        <select
                                            wire:model="category_id"
                                            class="h-8 min-w-0 flex-1 rounded-lg border border-(--ui-border) bg-(--ui-surface) px-2 text-sm text-(--ui-text) outline-none focus:border-wp-primary focus:ring-2 focus:ring-wp-primary/20"
                                        >
                                            <option value="">بدون تصنيف</option>
                                            @foreach ($categories as $category)
                                                <option value="{{ $category->id }}">{{ $category->name }}</option>
                                            @endforeach
                                        </select>
                                        <flux:button type="button" size="sm" variant="subtle" icon="plus" wire:click="openCategoryModal" title="إضافة تصنيف" />
                                    </div>
                                    <flux:error name="category_id" />
                                </div>

                            </div>



                        </section>


                        {{-- Prices and stock --}}

                        @php
                            // Editing shows the current branch first, then the other branches this user may price.
                            $formPriceBranchIds = collect([(int) $activeBranchId])->merge(collect($priceEditableBranchIds)->filter(fn ($id) => array_key_exists((int) $id, $branchPricesInput)))->unique()->values()->all();
                            $priceBranches = $allBranches->whereIn('id', $formPriceBranchIds)->sortBy(fn ($branch) => array_search((int) $branch->id, $formPriceBranchIds, true))->values();
                            $pricesLocked = $isEditing && ! in_array((int) $activeBranchId, $priceEditableBranchIds, true);
                        @endphp

                        <section class="rounded-xl border border-(--ui-border) p-3">

                            <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                                <span class="text-sm font-semibold">الأسعار</span>

                                @if (!$isEditing)
                                    <label class="flex items-center gap-2 text-xs text-(--ui-text-secondary)" title="عند التفعيل يُضاف الصنف لكل الفروع بنفس السعر، وعند الإيقاف يُضاف لباقي الفروع بسعر صفر حتى يحدد كل فرع سعره.">
                                        <span>سعر موحد لكل الفروع</span>
                                        <flux:switch wire:model.live="is_price_unified" />
                                    </label>
                                @elseif ($pricesLocked)
                                    <span class="text-xs text-(--ui-warning-text)">أسعار هذا الفرع للعرض فقط؛ لا تملك صلاحية تعديلها.</span>
                                @else
                                    <span class="text-xs text-wp-primary">{{ $priceBranches->count() > 1 ? 'تعديل أسعار الفروع المسموح لك بها؛ باقي الفروع تبقى كما هي.' : 'يتم تعديل السعر للفرع الحالي فقط، وتبقى أسعار الفروع الأخرى كما هي.' }}</span>
                                @endif
                            </div>

                            @if ($is_price_unified)

                                <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                                    <div>
                                        <label class="mb-1 block text-xs font-semibold text-(--ui-text-secondary)">سعر التكلفة</label>
                                        <flux:input size="sm" type="number" step="0.01" min="0" wire:model="cost_price" placeholder="0.00" />
                                        <flux:error name="cost_price" />
                                    </div>
                                    <div>
                                        <label class="mb-1 block text-xs font-semibold text-(--ui-text-secondary)">سعر التجزئة</label>
                                        <flux:input size="sm" type="number" step="0.01" min="0" wire:model="retail_price" placeholder="0.00" />
                                        <flux:error name="retail_price" />
                                    </div>
                                    <div>
                                        <label class="mb-1 block text-xs font-semibold text-(--ui-text-secondary)">سعر الجملة</label>
                                        <flux:input size="sm" type="number" step="0.01" min="0" wire:model="wholesale_price" placeholder="0.00" />
                                        <flux:error name="wholesale_price" />
                                    </div>
                                    <div>
                                        <label class="mb-1 block text-xs font-semibold text-(--ui-text-secondary)">أقل كمية للجملة</label>
                                        <flux:input size="sm" type="number" min="1" wire:model.number="min_wholesale_quantity" placeholder="1" />
                                        <flux:error name="min_wholesale_quantity" />
                                    </div>
                                </div>

                            @elseif ($priceBranches->isEmpty())

                                <p class="text-sm text-(--ui-text-muted)">يجب إنشاء فرع قبل تحديد أسعار المنتج.</p>

                            @else

                                @foreach ($priceBranches as $branch)
                                    @php
                                        $rowLocked = $pricesLocked && (int) $branch->id === (int) $activeBranchId;
                                    @endphp
                                    <div wire:key="branch-price-{{ $branch->id }}" data-branch-price-row="{{ $branch->id }}" class="grid grid-cols-2 gap-3 sm:grid-cols-4 {{ $loop->first ? '' : 'mt-3 border-t border-dashed border-(--ui-border) pt-3' }}">
                                        @if ($loop->first)
                                            <div>
                                                <label class="mb-1 block text-xs font-semibold text-(--ui-text-secondary)">سعر التكلفة</label>
                                                <flux:input size="sm" type="number" step="0.01" min="0" wire:model="cost_price" placeholder="0.00" />
                                                <flux:error name="cost_price" />
                                            </div>
                                        @else
                                            <div class="flex items-end pb-2 text-sm font-semibold text-(--ui-text-secondary)">{{ $branch->name }}</div>
                                        @endif
                                        <div>
                                            <label class="mb-1 block text-xs font-semibold text-(--ui-text-secondary)">سعر التجزئة · {{ $branch->name }}</label>
                                            <flux:input size="sm" type="number" step="0.01" min="0" wire:model="branchPricesInput.{{ $branch->id }}.retail_price" placeholder="0.00" :readonly="$rowLocked" />
                                            <flux:error name="branchPricesInput.{{ $branch->id }}.retail_price" />
                                        </div>
                                        @if ($loop->first)
                                        <div>
                                            <label class="mb-1 block text-xs font-semibold text-(--ui-text-secondary)">سعر الجملة</label>
                                            <flux:input size="sm" type="number" step="0.01" min="0" wire:model="branchPricesInput.{{ $branch->id }}.wholesale_price" placeholder="0.00" :readonly="$rowLocked" />
                                            <flux:error name="branchPricesInput.{{ $branch->id }}.wholesale_price" />
                                        </div>
                                        <div>
                                            <label class="mb-1 block text-xs font-semibold text-(--ui-text-secondary)">أقل كمية للجملة</label>
                                            <flux:input size="sm" type="number" min="1" wire:model.number="branchPricesInput.{{ $branch->id }}.min_wholesale_quantity" placeholder="1" :readonly="$rowLocked" />
                                            <flux:error name="branchPricesInput.{{ $branch->id }}.min_wholesale_quantity" />
                                        </div>
                                        @endif
                                    </div>
                                @endforeach

                            @endif

                            <div class="mt-3 grid grid-cols-2 items-end gap-3 border-t border-(--ui-border) pt-3 sm:grid-cols-4">
                                @can('products.stock.adjust')
                                    <div>
                                        <label class="mb-1 block text-xs font-semibold text-(--ui-text-secondary)">{{ $isEditing ? 'كمية الفرع الحالي' : 'كمية البداية' }}</label>
                                        <flux:input size="sm" type="number" min="0" max="9999999999.99" step="0.01" wire:model="stockQuantity" placeholder="0.00" />
                                        <flux:error name="stockQuantity" />
                                    </div>
                                @endcan
                                <div>
                                    <label class="mb-1 block text-xs font-semibold text-(--ui-text-secondary)" title="يظهر الصنف في تنبيهات المخزون عندما يصل رصيده في الفرع الحالي إلى هذا الحد أو أقل.">حد تنبيه النفاد</label>
                                    <flux:input size="sm" type="number" min="0" max="9999999999.99" step="0.01" wire:model="alertQuantity" placeholder="5" data-product-alert-quantity />
                                    <flux:error name="alertQuantity" />
                                </div>
                                <p class="col-span-2 pb-1.5 text-xs leading-4 text-(--ui-text-muted)">
                                    @can('products.stock.adjust'){{ $isEditing ? 'تعديل الكمية يسجل حركة مخزون يدوية للفرع الحالي.' : 'تُسجّل الكمية كرصيد افتتاحي للفرع الحالي.' }} @endcan
                                    حد التنبيه 0 يعني التنبيه عند النفاد فقط.
                                </p>
                            </div>

                        </section>


                            {{-- Barcodes --}}

                            <section class="rounded-xl border border-(--ui-border) p-3" data-product-barcodes
                                x-data="productBarcodeFields($wire)"
                                x-on:product-barcode-focus.window="focusBarcode($event.detail.index)"
                                x-on:keydown="onKey($event)">

                                <div class="mb-1 flex items-center justify-between gap-2">
                                    <span class="text-xs font-semibold text-(--ui-text-secondary)">الباركودات</span>
                                    <flux:button type="button" size="xs" variant="subtle" icon="plus" wire:click="addBarcodeField">
                                        إضافة باركود
                                    </flux:button>
                                </div>

                                <div class="grid max-h-36 gap-1.5 overflow-y-auto sm:grid-cols-2">

                                    @foreach ($barcodes as $index => $barcode)

                                        <div wire:key="barcode-row-{{ $index }}" class="flex items-start gap-1">

                                            <div class="min-w-0 flex-1" data-product-barcode-cell>
                                                <flux:input size="xs" wire:model="barcodes.{{ $index }}" placeholder="امسح أو أدخل الباركود" />
                                                @error('barcodes.' . $index)
                                                    <div class="mt-1 text-xs text-(--ui-danger-text)">{{ $message }}</div>
                                                @enderror
                                            </div>

                                            <div x-data="posBarcodeCamera()" data-barcode-camera-field="barcodes.{{ $index }}" data-product-barcode-camera>
                                                <flux:button
                                                    type="button"
                                                    size="xs"
                                                    variant="subtle"
                                                    icon="camera"
                                                    x-on:click="start()"
                                                    title="مسح الباركود بكاميرا الموبايل"
                                                    aria-label="مسح الباركود بكاميرا الموبايل"
                                                />
                                                <x-barcode-camera-dialog hint="وجّه الكاميرا إلى الباركود؛ سيُكتب في خانة الباركود تلقائيًا." />
                                            </div>

                                            <flux:button type="button" size="xs" variant="subtle" icon="sparkles" wire:click="generateBarcode({{ $index }})" title="توليد باركود" />

                                            @if (count($barcodes) > 1)
                                                <flux:button type="button" size="xs" variant="ghost" icon="trash" class="text-(--ui-danger-text)" wire:click="removeBarcodeField({{ $index }})" title="حذف الباركود" />
                                            @endif

                                        </div>

                                    @endforeach

                                </div>

                                <flux:error name="barcodes" />

                            </section>

                    </div>


                    {{-- ================================================
                        SIDE COLUMN: images, offer, website
                    ================================================= --}}

                    <div class="space-y-3 lg:col-span-2">

                        <section class="rounded-xl border border-(--ui-border) p-3">

                            <div class="flex items-center gap-3">

                                @if ($image)
                                    <div class="relative size-16 shrink-0 overflow-hidden rounded-xl border border-wp-primary/40">
                                        <img src="{{ $image->temporaryUrl() }}" class="size-full object-cover">
                                        <div class="absolute inset-x-0 bottom-0 bg-wp-primary/80 py-0.5 text-center text-xs text-white">جديدة</div>
                                    </div>
                                @elseif ($existing_image)
                                    <div class="group relative size-16 shrink-0 overflow-hidden rounded-xl border border-(--ui-border)">
                                        <img src="{{ Storage::url($existing_image) }}" class="size-full object-cover">
                                        <button type="button" wire:click="removeSingleExistingImage" class="absolute inset-0 flex items-center justify-center bg-(--ui-danger)/75 text-white opacity-0 transition group-hover:opacity-100" title="حذف الصورة">
                                            <flux:icon name="trash" class="size-4" />
                                        </button>
                                    </div>
                                @else
                                    <div class="flex size-16 shrink-0 items-center justify-center rounded-xl bg-(--ui-surface-sunken) text-(--ui-text-muted)">
                                        <flux:icon name="photo" class="size-6" />
                                    </div>
                                @endif

                                <div class="min-w-0 flex-1">
                                    <label class="mb-1 block text-xs font-semibold text-(--ui-text-secondary)">الصورة الرئيسية <span class="font-normal text-(--ui-text-muted)">(حتى 2MB)</span></label>
                                    <input type="file" wire:model="image" accept="image/*"
                                        class="block w-full cursor-pointer text-xs text-(--ui-text-muted) file:me-2 file:rounded-lg file:border-0 file:bg-(--ui-primary-soft) file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-(--ui-primary-text) hover:file:bg-(--ui-primary-soft)">
                                    <div wire:loading wire:target="image" class="mt-1 text-xs font-medium text-wp-primary">جاري تجهيز الصورة...</div>
                                </div>

                            </div>

                            <flux:error name="image" />


                            <div class="mt-3 border-t border-(--ui-border) pt-3">

                                <label class="mb-1 block text-xs font-semibold text-(--ui-text-secondary)">معرض الصور الإضافية</label>
                                <input type="file" wire:model="images" multiple accept="image/*"
                                    class="block w-full cursor-pointer text-xs text-(--ui-text-muted) file:me-2 file:rounded-lg file:border-0 file:bg-(--ui-surface-sunken) file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-(--ui-text-secondary) hover:file:bg-(--ui-border)">
                                <div wire:loading wire:target="images" class="mt-1 text-xs font-medium text-wp-primary">جاري تجهيز الصور...</div>

                                @if (!empty($existing_images) || !empty($images))
                                    <div class="mt-2 flex flex-wrap gap-1.5">
                                        @foreach ($existing_images as $index => $imgPath)
                                            <div class="group relative size-12 overflow-hidden rounded-lg border border-(--ui-border)" title="صورة محفوظة">
                                                <img src="{{ Storage::url($imgPath) }}" class="size-full object-cover">
                                                <button type="button" wire:click="removeExistingImage({{ $index }})" class="absolute inset-0 flex items-center justify-center bg-(--ui-danger)/75 text-white opacity-0 transition group-hover:opacity-100">
                                                    <flux:icon name="trash" class="size-4" />
                                                </button>
                                            </div>
                                        @endforeach
                                        @foreach ($images as $index => $newImage)
                                            <div class="group relative size-12 overflow-hidden rounded-lg border border-wp-primary/40" title="صورة جديدة">
                                                <img src="{{ $newImage->temporaryUrl() }}" class="size-full object-cover">
                                                <button type="button" wire:click="removeNewImage({{ $index }})" class="absolute inset-0 flex items-center justify-center bg-(--ui-danger)/75 text-white opacity-0 transition group-hover:opacity-100">
                                                    <flux:icon name="x-mark" class="size-4" />
                                                </button>
                                            </div>
                                        @endforeach
                                    </div>
                                @endif

                                <flux:error name="images.*" />

                            </div>

                        </section>


                        @if (! $pricesLocked)
                        <section data-product-new-offer data-arrow-nav class="rounded-xl border border-(--ui-warning)/30 bg-(--ui-warning-soft)/40 p-3">

                            <div class="text-sm font-semibold">{{ $isEditing ? 'إضافة عرض جديد لهذا الصنف' : 'إضافة عرض لهذا الصنف مباشرة' }}</div>
                            <div class="mt-0.5 text-xs text-(--ui-text-muted)">اترك الحقول فارغة إذا لا تريد عرضاً.{{ $isEditing ? ' لتعديل عرض حالي اضغط «تعديل» بجانبه.' : '' }}</div>

                            @if ($isEditing)
                                @php($currentOffers = $this->currentProductOffers())
                                @if ($currentOffers->isNotEmpty())
                                    <div data-product-current-offers class="mt-2 divide-y divide-(--ui-warning)/30 overflow-hidden rounded-lg border border-(--ui-warning)/30 bg-(--ui-surface) text-xs">
                                        @foreach ($currentOffers as $currentOffer)
                                            <div wire:key="product-current-offer-{{ $currentOffer->id }}" class="flex items-center justify-between gap-2 px-2.5 py-1.5">
                                                <div class="min-w-0">
                                                    <span class="font-bold">{{ rtrim(rtrim(number_format((float) $currentOffer->offer_quantity, 3, '.', ''), '0'), '.') }} بـ {{ number_format((float) $currentOffer->offer_price, 2) }}</span>
                                                    <span class="text-(--ui-text-muted)">· {{ $currentOffer->branch?->name }} · {{ $currentOffer->end_at ? 'حتى '.$currentOffer->end_at->format('Y-m-d') : 'بدون نهاية' }}{{ $currentOffer->is_active ? '' : ' · متوقف' }}</span>
                                                </div>
                                                <button type="button" data-product-offer-edit wire:click="editOffer({{ $currentOffer->id }})" class="shrink-0 rounded-md border border-(--ui-warning)/30 px-2 py-1 font-bold text-(--ui-warning-text) hover:bg-(--ui-warning-soft)">تعديل</button>
                                            </div>
                                        @endforeach
                                    </div>
                                @endif
                            @endif

                            <div class="mt-2 grid grid-cols-2 gap-2">
                                <div>
                                    <label class="mb-1 block text-xs font-semibold text-(--ui-text-secondary)">كمية العرض</label>
                                    <flux:input size="sm" type="number" min="0.001" step="0.001" wire:model="newOfferQuantity" />
                                    <flux:error name="newOfferQuantity" />
                                </div>
                                <div>
                                    <label class="mb-1 block text-xs font-semibold text-(--ui-text-secondary)">سعر العرض الإجمالي</label>
                                    <flux:input size="sm" type="number" min="0" step="0.01" wire:model="newOfferPrice" />
                                    <flux:error name="newOfferPrice" />
                                </div>
                                <div>
                                    <label class="mb-1 block text-xs font-semibold text-(--ui-text-secondary)">بداية العرض</label>
                                    <flux:input size="sm" type="datetime-local" wire:model="newOfferStartAt" />
                                    <flux:error name="newOfferStartAt" />
                                </div>
                                <div>
                                    <label class="mb-1 flex items-center gap-1.5 text-xs font-semibold text-(--ui-text-secondary)">
                                        <input type="checkbox" wire:model.live="newOfferHasEndDate"> تحديد نهاية للعرض
                                    </label>
                                    @if ($newOfferHasEndDate)
                                        <flux:input size="sm" type="datetime-local" wire:model="newOfferEndAt" aria-label="نهاية العرض" />
                                        <flux:error name="newOfferEndAt" />
                                    @endif
                                </div>
                            </div>

                        </section>
                        @endif


                        <section class="flex items-center justify-between gap-3 rounded-xl border border-(--ui-border) p-3">
                            <div class="flex items-center gap-2 text-sm font-semibold">
                                <flux:icon name="globe-alt" class="size-4 text-(--ui-success-text)" />
                                الظهور في الموقع الإلكتروني
                            </div>
                            <flux:switch wire:model.live="show_in_website" />
                        </section>
                        <flux:error name="show_in_website" />
                        <div class="mt-3">
                            <flux:select wire:model="web_category_id" label="قسم الويب" description="مستقل عن التصنيف الداخلي؛ يُدار من إعدادات المتجر.">
                                <flux:select.option value="">دون قسم ويب</flux:select.option>
                                @foreach($webCategories as $webCategory)
                                    <flux:select.option value="{{ $webCategory->id }}">{{ $webCategory->name }}{{ $webCategory->is_active ? '' : ' (مخفي)' }}</flux:select.option>
                                @endforeach
                            </flux:select>
                            <flux:error name="web_category_id" />
                        </div>

                    </div>

                </div>

            </div>


            {{-- Footer --}}

            <div class="flex flex-col-reverse gap-2 border-t border-(--ui-border) pt-3 sm:flex-row sm:items-center sm:justify-end">

                <span class="me-auto hidden text-xs text-(--ui-text-muted) sm:inline">F3 للحفظ · Enter للانتقال للحقل التالي</span>

                <flux:button type="button" variant="ghost" wire:click="closeModal">
                    إلغاء
                </flux:button>

                <flux:button type="submit" variant="primary" data-wp-save wire:loading.attr="disabled" wire:target="save">
                    <span wire:loading.remove wire:target="save">{{ $isEditing ? 'حفظ التعديلات' : 'حفظ المنتج' }}</span>
                    <span wire:loading wire:target="save">جاري الحفظ...</span>
                </flux:button>

            </div>

        </form>

    </flux:modal>


    {{-- ================================================================
        BRANCH PRICE MODAL
    ================================================================= --}}

    <flux:modal wire:model="showBranchPriceModal" class="w-full max-w-md">
        <div>
            <flux:heading size="lg">{{ count($priceEditableBranchIds) > 1 ? 'تعديل أسعار الفروع' : 'تعديل سعر الفرع الحالي' }}</flux:heading>
            <flux:subheading class="mt-1">{{ $branchPriceProductName }}</flux:subheading>

            <form wire:submit.prevent="saveBranchPrice" class="mt-6 space-y-4">
                @if (count($priceEditableBranchIds) > 1)
                    <flux:field>
                        <flux:label>الفرع</flux:label>
                        <flux:select wire:model.live="branchPriceBranchId">
                            @foreach ($offerBranches as $branch)
                                <flux:select.option value="{{ $branch->id }}">{{ $branch->name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:error name="branchPriceBranchId" />
                    </flux:field>
                @endif

                <flux:field>
                    <flux:label>سعر البيع</flux:label>
                    <flux:input type="number" min="0" max="999999999" step="0.01" wire:model="branchRetailPrice" placeholder="0.00" />
                    <flux:error name="branchRetailPrice" />
                </flux:field>

                <flux:field>
                    <flux:label>سعر الجملة (اختياري)</flux:label>
                    <flux:input type="number" min="0" max="999999999" step="0.01" wire:model="branchWholesalePrice" placeholder="0.00" />
                    <flux:error name="branchWholesalePrice" />
                </flux:field>

                <flux:field>
                    <flux:label>أقل كمية للجملة</flux:label>
                    <flux:input type="number" min="1" wire:model="branchMinWholesaleQuantity" />
                    <flux:error name="branchMinWholesaleQuantity" />
                </flux:field>

                <div class="rounded-xl border border-wp-primary/40 bg-wp-primary-soft p-3 text-xs text-wp-primary">
                    سيُحفظ السعر للفرع المحدد حاليًا فقط.
                </div>

                @if (count($branchPriceOverview) > 1)
                    <div class="overflow-hidden rounded-xl border border-(--ui-border)">
                        <table class="w-full text-xs">
                            <thead data-wp-table-head class="bg-wp-navy text-white">
                                <tr>
                                    <th class="px-3 py-2 text-start font-semibold">الفرع</th>
                                    <th class="px-3 py-2 text-start font-semibold">سعر البيع</th>
                                    <th class="px-3 py-2 text-start font-semibold">سعر الجملة</th>
                                    <th class="px-3 py-2 text-start font-semibold">الصلاحية</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-(--ui-border)">
                                @foreach ($branchPriceOverview as $row)
                                    <tr wire:key="branch-price-overview-{{ $row['branch_id'] }}" @class(['bg-wp-primary-soft/60' => $row['branch_id'] === $branchPriceBranchId])>
                                        <td class="px-3 py-2 font-medium">{{ $row['name'] }}</td>
                                        <td class="px-3 py-2">{{ $row['retail_price'] }}</td>
                                        <td class="px-3 py-2">{{ $row['wholesale_price'] }}</td>
                                        <td class="px-3 py-2">
                                            @if ($row['editable'])
                                                <span class="text-(--ui-success-text)">قابل للتعديل</span>
                                            @else
                                                <span class="text-(--ui-text-muted)">للعرض فقط</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                <div class="flex justify-end gap-2 border-t border-(--ui-border) pt-4">
                    <flux:button type="button" variant="ghost" wire:click="$set('showBranchPriceModal', false)">إلغاء</flux:button>
                    <flux:button type="submit" variant="primary" data-wp-save wire:loading.attr="disabled" wire:target="saveBranchPrice">حفظ السعر</flux:button>
                </div>
            </form>
        </div>
    </flux:modal>


    {{-- ================================================================
        OFFER MODAL
    ================================================================= --}}

    <flux:modal
        wire:model="showOfferModal"
        class="w-full max-w-xl"
    >

        <div>
            <div class="flex items-start gap-3">
                <div class="flex size-10 items-center justify-center rounded-xl bg-(--ui-warning-soft) text-(--ui-warning-text)">
                    <flux:icon name="tag" class="size-5" />
                </div>

                <div>
                    <flux:heading size="lg">{{ $offerId ? 'تعديل العرض' : 'إضافة عرض' }}</flux:heading>
                    <flux:subheading class="mt-1">
                        {{ $offerProductName }}
                    </flux:subheading>
                </div>
            </div>

            <form wire:submit.prevent="saveOffer" data-arrow-nav class="mt-6 space-y-4">
                <flux:input type="number" min="0" max="999999999" step="0.01" wire:model="offerRetailPrice" label="سعر التجزئة للفرع المحدد" />
                <flux:error name="offerRetailPrice" />

                <flux:field>
                    <flux:label>الفرع</flux:label>
                    <select
                        wire:model.live="offerBranchId"
                        class="h-10 w-full rounded-xl border border-(--ui-border) bg-(--ui-surface) px-3 text-sm text-(--ui-text) outline-none focus:border-(--ui-warning) focus:ring-2 focus:ring-(--ui-warning)/20"
                    >
                        @foreach ($offerBranches as $branch)
                            <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                        @endforeach
                    </select>
                    <flux:error name="offerBranchId" />
                </flux:field>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <flux:field>
                        <flux:label>كمية العرض</flux:label>
                        <flux:input type="number" step="0.01" min="0.01" wire:model="offerQuantity" placeholder="مثال: 3" />
                        <flux:error name="offerQuantity" />
                    </flux:field>

                    <flux:field>
                        <flux:label>سعر العرض</flux:label>
                        <flux:input type="number" step="0.01" min="0" wire:model="offerPrice" placeholder="مثال: 10.00" />
                        <flux:error name="offerPrice" />
                    </flux:field>
                </div>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <flux:field>
                        <flux:label>بداية العرض</flux:label>
                        <flux:input type="datetime-local" wire:model="offerStartAt" />
                        <flux:error name="offerStartAt" />
                    </flux:field>

                    <flux:field>
                        <flux:label>نهاية العرض</flux:label>

                        <div class="flex items-center gap-2">
                            <input
                                type="checkbox"
                                wire:model.live="offerHasEndDate"
                                class="size-4 rounded border-(--ui-border-strong) text-(--ui-warning-text) focus:ring-(--ui-warning)"
                            />
                            <span class="text-sm text-(--ui-text-secondary)">
                                للعرض تاريخ انتهاء
                            </span>
                        </div>

                        @if ($offerHasEndDate)
                            <flux:input type="datetime-local" wire:model="offerEndAt" />
                            <flux:error name="offerEndAt" />
                        @else
                            <div class="rounded-xl border border-(--ui-success)/30 bg-(--ui-success-soft) px-3 py-2 text-xs text-(--ui-success-text)">
                                العرض مفتوح بدون تاريخ انتهاء.
                            </div>
                        @endif
                    </flux:field>
                </div>

                <div class="rounded-xl border border-(--ui-warning)/30 bg-(--ui-warning-soft) p-3 text-xs leading-5 text-(--ui-warning-text)">
                    سيتم حفظ العرض في جدول العروض بشكل مستقل عن بيانات المنتج، ويمكن تغيير العروض لاحقاً دون تعديل المنتج نفسه.
                </div>

                <div class="flex flex-col-reverse gap-2 border-t border-(--ui-border) pt-4 sm:flex-row sm:justify-end">
                    <flux:button type="button" variant="ghost" wire:click="closeOfferModal">إلغاء</flux:button>
                    <flux:button type="submit" variant="primary" data-wp-save wire:loading.attr="disabled" wire:target="saveOffer">
                        <span wire:loading.remove wire:target="saveOffer">{{ $offerId ? 'حفظ التعديل' : 'حفظ العرض' }}</span>
                        <span wire:loading wire:target="saveOffer">جاري الحفظ...</span>
                    </flux:button>
                </div>
            </form>
        </div>
    </flux:modal>


    {{-- ================================================================
        CATEGORY MODAL
    ================================================================= --}}

    <flux:modal
        wire:model="showCategoryModal"
        class="w-full max-w-md"
    >

        <div>

            <div class="flex items-start gap-3">

                <div class="flex size-10 items-center justify-center rounded-xl bg-wp-primary-soft text-wp-primary">
                    <flux:icon name="squares-2x2" class="size-5" />
                </div>

                <div>

                    <flux:heading size="lg">
                        إضافة تصنيف
                    </flux:heading>

                    <flux:subheading class="mt-1">
                        سيتم تحديد التصنيف الجديد للمنتج مباشرة.
                    </flux:subheading>

                </div>

            </div>


            <form
                wire:submit.prevent="saveCategory"
                x-on:keydown.enter="if ($event.target.matches('textarea')) return; $event.preventDefault(); if (!$event.target.matches('input, select')) return; const fields = Array.from($el.querySelectorAll('input:not([type=hidden]):not([disabled]), select:not([disabled])')).filter(field => field.getClientRects().length > 0); const index = fields.indexOf($event.target); if (index >= 0) fields[index + 1]?.focus()"
                class="mt-6 space-y-4"
            >

                <flux:field>

                    <flux:label>
                        اسم التصنيف
                    </flux:label>

                    <flux:input
                        wire:model="newCategoryName"
                        placeholder="مثال: إلكترونيات، مشروبات..."
                    />

                    <flux:error name="newCategoryName" />

                </flux:field>


                <flux:field>

                    <flux:label>
                        كود التصنيف
                    </flux:label>

                    <flux:input
                        wire:model="newCategoryCode"
                        placeholder="مثال: CAT-001"
                    />

                    <flux:error name="newCategoryCode" />

                    <div class="mt-1 text-xs text-(--ui-text-muted)">
                        اختياري ويمكن تركه فارغاً.
                    </div>

                </flux:field>


                <div class="flex flex-col-reverse gap-2 border-t border-(--ui-border) pt-4 sm:flex-row sm:justify-end">

                    <flux:button
                        type="button"
                        variant="ghost"
                        wire:click="closeCategoryModal"
                    >
                        إلغاء
                    </flux:button>

                    <flux:button
                        type="submit"
                        variant="primary" data-wp-save
                        wire:loading.attr="disabled"
                        wire:target="saveCategory"
                    >

                        <span wire:loading.remove wire:target="saveCategory">
                            حفظ التصنيف
                        </span>

                        <span wire:loading wire:target="saveCategory">
                            جاري الحفظ...
                        </span>

                    </flux:button>

                </div>

            </form>

        </div>

    </flux:modal>

</flux:main>
