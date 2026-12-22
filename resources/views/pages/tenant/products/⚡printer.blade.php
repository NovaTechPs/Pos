<?php

use Livewire\Component;

use App\Models\Product;

use App\Models\ProductBarcode;
use App\Services\PosProductSearch;

new class extends Component

{

    public ?int $selectedProductId = null;

    public ?Product $product = null;

    public string $selectedBarcode = '';

    public bool $showName = true;

    public bool $showBarcode = true;

    public bool $showPrice = true;

    public bool $showSku = false;

    public string $labelWidth = '50';

    public string $labelHeight = '25';

    public string $productSearch = '';

    public function updatedProductSearch(): void

    {

        // Do not discard a selected product when a delayed search update arrives.

        if ($this->product && trim($this->productSearch) === $this->product->name) {

            return;

        }

        $this->selectedProductId = null;

        $this->product = null;

        $this->selectedBarcode = '';

    }

    /** Search by name, SKU, or barcode using the indexed shared catalog search. */
    public function getProductsProperty(): \Illuminate\Support\Collection
    {
        $search = trim(preg_replace('/\s+/u', ' ', $this->productSearch) ?? '');
        if (mb_strlen($search) < 2 || mb_strlen($search) > 120) {
            return collect();
        }

        $tenantId = $this->getCurrentTenantId();
        if (! $tenantId) {
            return collect();
        }

        $branchId = $this->getCurrentBranchId();
        $searchService = app(PosProductSearch::class);
        $normalizedSearch = $searchService->normalize($search);
        $baseQuery = function () use ($tenantId, $branchId) {
            return Product::query()
                ->where('products.tenant_id', $tenantId)
                ->select(['products.id', 'products.tenant_id', 'products.name', 'products.product_number'])
                ->with([
                    'barcodes' => fn ($query) => $query->where('tenant_id', $tenantId)->select(['id', 'tenant_id', 'product_id', 'barcode']),
                    'branchProducts' => fn ($query) => $query
                        ->where('tenant_id', $tenantId)
                        ->when($branchId, fn ($branchQuery) => $branchQuery->where('branch_id', $branchId))
                        ->select(['id', 'tenant_id', 'branch_id', 'product_id', 'retail_price', 'wholesale_price', 'stock_quantity']),
                ]);
        };

        $query = $baseQuery();
        $searchService->apply($query->getQuery(), $normalizedSearch, $tenantId);
        $products = $query->orderBy('products.name')->orderBy('products.id')->limit(15)->get();

        if ($products->isEmpty()) {
            $driver = \Illuminate\Support\Facades\DB::connection()->getDriverName();
            $like = $driver === 'pgsql' ? 'ILIKE' : 'LIKE';
            $escape = static fn (string $value): string => str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
            $contains = '%'.$escape($normalizedSearch).'%';
            $query = $baseQuery();
            $query->where(function ($matches) use ($searchService, $normalizedSearch, $contains, $like, $tenantId): void {
                $matches->where(function ($names) use ($searchService, $normalizedSearch): void {
                    $searchService->applyContains($names->getQuery(), $normalizedSearch);
                })
                    ->orWhereRaw("products.product_number {$like} ? ESCAPE '!'", [$contains])
                    ->orWhereExists(function ($barcodes) use ($tenantId, $like, $contains): void {
                        $barcodes->selectRaw('1')->from('product_barcodes as pb')
                            ->whereColumn('pb.product_id', 'products.id')
                            ->where('pb.tenant_id', $tenantId)
                            ->whereRaw("pb.barcode {$like} ? ESCAPE '!'", [$contains]);
                    });
            });
            $products = $query->orderBy('products.name')->orderBy('products.id')->limit(15)->get();
        }

        return $products;
    }
    private function getCurrentBranchId(): ?int

    {

        $branchId = auth()->user()?->activeBranchId();

        return $branchId ? (int) $branchId : null;

    }

    public function getRetailPrice(?Product $product = null): float

    {

        $branchProduct = ($product ?? $this->product)?->branchProducts?->first();

        return (float) ($branchProduct?->retail_price ?? 0);

    }

    /*

    |--------------------------------------------------------------------------

    | اختيار المنتج

    |--------------------------------------------------------------------------

    */

    public function updatedSelectedProductId($value): void

    {

        if (!$value) {

            $this->product = null;

            $this->selectedBarcode = '';

            return;

        }

        $this->product = Product::with([

            'barcodes',

            'branchProducts' => fn ($query) => $query->where('tenant_id', $this->getCurrentTenantId())->when($this->getCurrentBranchId(), fn ($branchQuery) => $branchQuery->where('branch_id', $this->getCurrentBranchId())),

        ])->find((int) $value);

        if (!$this->product) {

            $this->selectedProductId = null;

            $this->selectedBarcode = '';

            return;

        }

        /*

         * جلب الباركودات الموجودة

         */

        $barcodes = $this->getBarcodesList();

        /*

         * إذا لم يوجد باركود

         * ننشئ باركود جديد ونحفظه

         */

        if (empty($barcodes)) {

            $this->createBarcodeForProduct();

            $this->product->load('barcodes');

            $barcodes = $this->getBarcodesList();

        }

        /*

         * تحديد أول باركود تلقائياً

         */

        $this->selectedBarcode =

            $barcodes[0] ?? '';

    }

    public function selectProduct(int $productId): void

    {

        $this->selectedProductId = $productId;

        $this->updatedSelectedProductId($productId);

        if ($this->product) {

            $this->productSearch = $this->product->name;

        }

    }

    /*

    |--------------------------------------------------------------------------

    | Tenant الحالي

    |--------------------------------------------------------------------------

    */

    private function getCurrentTenantId()

    {

        /*

         * الأفضل أخذ tenant من المنتج نفسه

         */

        if (

            $this->product &&

            !empty($this->product->tenant_id)

        ) {

            return $this->product->tenant_id;

        }

        /*

         * ثم من الـ session

         */

        $tenantId =

            session('active_tenant_id');

        if ($tenantId) {

            return $tenantId;

        }

        return null;

    }

    /*

    |--------------------------------------------------------------------------

    | إنشاء باركود جديد

    |--------------------------------------------------------------------------

    */

    private function createBarcodeForProduct(): string

    {

        if (!$this->product) {

            throw new \RuntimeException(

                'لم يتم اختيار منتج.'

            );

        }

        $tenantId =

            $this->getCurrentTenantId();

        if (!$tenantId) {

            throw new \RuntimeException(

                'لم يتم تحديد المتجر الحالي (Tenant).'

            );

        }

        /*

         * إنشاء باركود فريد

         */

        do {

            /*

             * مثال:

             * 20173347894

             */

            $barcode =

                '20' .

                str_pad(

                    (string) random_int(

                        0,

                        999999999

                    ),

                    9,

                    '0',

                    STR_PAD_LEFT

                );

        } while (

            ProductBarcode::query()

                ->where(

                    'tenant_id',

                    $tenantId

                )

                ->where(

                    'barcode',

                    $barcode

                )

                ->exists()

        );

        /*

         * حفظ الباركود

         */

        ProductBarcode::create([

            'tenant_id'  => $tenantId,

            'product_id' => $this->product->id,

            'barcode'    => $barcode,

        ]);

        return $barcode;

    }

    /*

    |--------------------------------------------------------------------------

    | قائمة الباركودات

    |--------------------------------------------------------------------------

    */

    public function getBarcodesList(): array

    {

        if (!$this->product) {

            return [];

        }

        $list = [];

        if (

            $this->product->relationLoaded('barcodes') &&

            $this->product->barcodes &&

            $this->product->barcodes->count() > 0

        ) {

            foreach (

                $this->product->barcodes

                as $barcode

            ) {

                if (

                    !empty($barcode->barcode)

                ) {

                    $list[] =

                        (string) $barcode->barcode;

                }

            }

        }

        return array_values(

            array_unique(

                array_filter($list)

            )

        );

    }

    /*

    |--------------------------------------------------------------------------

    | اختيار باركود

    |--------------------------------------------------------------------------

    */

    public function selectBarcode(

        string $code

    ): void {

        if (!$this->product) {

            return;

        }

        $barcodes =

            $this->getBarcodesList();

        if (

            !in_array(

                $code,

                $barcodes,

                true

            )

        ) {

            return;

        }

        $this->selectedBarcode =

            $code;

    }

    /*

    |--------------------------------------------------------------------------

    | طباعة الملصق

    |--------------------------------------------------------------------------

    */

    public function printLabel(): void

    {

        if (!$this->product) {

            return;

        }

        if (

            empty($this->selectedBarcode)

        ) {

            return;

        }

        $width =

            (float) $this->labelWidth;

        $height =

            (float) $this->labelHeight;

        /*

         * التحقق من العرض

         */

        if (

            $width < 10 || $width > 300

        ) {

            $this->addError(

                'labelWidth',

                'عرض الملصق يجب أن يكون بين 10 و300 مم.'

            );

            return;

        }

        /*

         * التحقق من الارتفاع

         */

        if (

            $height < 10 || $height > 300

        ) {

            $this->addError(

                'labelHeight',

                'ارتفاع الملصق يجب أن يكون بين 10 و300 مم.'

            );

            return;

        }

        $this->resetErrorBag();

        /*

         * إرسال بيانات الطباعة

         */

        $this->dispatch(

            'start-label-print',

            [

                'name' =>

                    $this->showName

                        ? (string) $this->product->name

                        : '',

                'barcode' =>

                    $this->showBarcode

                        ? (string) $this->selectedBarcode

                        : '',

                'price' =>

                    $this->showPrice

                        ? (string) (

                            $this->getRetailPrice()

                        )

                        : '',

                'sku' =>

                    $this->showSku

                        ? (string) (

                            $this->product->product_number

                            ?? $this->product->id

                        )

                        : '',

                'w' => $width,

                'h' => $height,

            ]

        );

    }

};

?>

<div

    dir="rtl"

    class="p-2 sm:p-3 max-w-6xl mx-auto space-y-3"

>

    <div

        class="bg-(--ui-surface) rounded-lg border border-(--ui-border) shadow-sm p-3 space-y-3"

    >

        {{-- ====================================================== --}}

        {{-- العنوان --}}

        {{-- ====================================================== --}}

        <h1

            class="text-lg font-bold text-(--ui-text) border-b pb-2"

        >

            طباعة ملصقات الباركود متعددة الأكواد

        </h1>

        {{-- ====================================================== --}}

        {{-- البحث والمنتج --}}

        {{-- ====================================================== --}}

        <div

            class="grid grid-cols-1 md:grid-cols-2 gap-3"

        >

            {{-- البحث --}}

            <div class="relative md:col-span-2"

                 x-data="{

                     open: false,

                     activeIndex: -1,

                     results() { return Array.from(this.$refs.resultsList?.querySelectorAll('[data-product-result]') || []); },

                     move(direction) {

                         const items = this.results();

                         if (!items.length) return;

                         this.open = true;

                         this.activeIndex = this.activeIndex < 0

                             ? (direction > 0 ? 0 : items.length - 1)

                             : (this.activeIndex + direction + items.length) % items.length;

                         this.$nextTick(() => items[this.activeIndex]?.scrollIntoView({ block: 'nearest' }));

                     },

                     choose() {

                         const items = this.results();

                         if (!this.open || !items.length) return;

                         const index = this.activeIndex >= 0 && this.activeIndex < items.length ? this.activeIndex : 0;

                         items[index].click();

                     }

                 }"

                 x-on:click.outside="open = false; activeIndex = -1">

                <label

                    class="block text-sm font-medium text-(--ui-text-secondary) mb-1"

                >

                    البحث عن الصنف / المنتج

                </label>

                <input

                    type="text"

                    wire:model.live.debounce.350ms="productSearch"

                    autocomplete="off"

                    x-on:focus="open = true"

                    x-on:input="open = true; activeIndex = -1"

                    x-on:keydown.arrow-down.prevent.stop="move(1)"

                    x-on:keydown.arrow-up.prevent.stop="move(-1)"

                    x-on:keydown.enter.prevent.stop="choose()"

                    x-on:keydown.escape="open = false; activeIndex = -1"

                    placeholder="اكتب اسم الصنف أو رقم الصنف أو الباركود..."

                    class="w-full rounded-lg border border-(--ui-border-strong) p-2 text-sm focus:ring-2 focus:ring-(--ui-primary) outline-none"

                >

                @if(trim($productSearch) !== '')

                    <div x-ref="resultsList" x-show="open" x-transition class="absolute z-30 mt-1 max-h-72 w-full overflow-y-auto rounded-lg border border-(--ui-border) bg-(--ui-surface) shadow-xl">

                        @forelse($this->products as $p)

                            @php

                                $firstBarcode = $p->barcodes->first()?->barcode ?? 'لا يوجد';

                            @endphp

                            <button

                                type="button"

                                wire:key="label-search-result-{{ $p->id }}"

                                data-product-result

                                x-on:mouseenter="activeIndex = results().indexOf($el)"

                                x-bind:class="activeIndex === results().indexOf($el) ? 'search-result-active' : ''"

                                wire:click="selectProduct({{ $p->id }})"

                                                                x-on:click.stop="open = false; activeIndex = -1"

                                class="block w-full cursor-pointer border-b border-(--ui-border) px-4 py-3 text-right transition last:border-b-0 hover:bg-(--ui-primary-soft) focus:bg-(--ui-primary-soft) focus:outline-none"

                            >

                                <span class="block text-sm font-semibold text-(--ui-text)">{{ $p->name }}</span>

                                <span class="mt-1 block text-xs text-(--ui-text-muted)">

                                    رقم الصنف: {{ $p->product_number ?? '—' }}

                                    <span class="mx-1">·</span>

                                    الباركود: {{ $firstBarcode }}

                                    <span class="mx-1">·</span>

                                    السعر: {{ $this->getRetailPrice($p) }} NIS

                                </span>

                            </button>

                        @empty

                            <div class="px-4 py-3 text-sm text-(--ui-text-muted)">لا يوجد منتج مطابق للبحث.</div>

                        @endforelse

                    </div>

                @endif

            </div>

            {{-- أخطاء المقاسات --}}

            @error('labelWidth')

                <div

                    class="md:col-span-2 text-sm text-(--ui-danger-text)"

                >

                    {{ $message }}

                </div>

            @enderror

            @error('labelHeight')

                <div

                    class="md:col-span-2 text-sm text-(--ui-danger-text)"

                >

                    {{ $message }}

                </div>

            @enderror

            {{-- ====================================================== --}}

            {{-- باركودات المنتج --}}

            {{-- ====================================================== --}}

            @if($product)

                <div

                    class="md:col-span-2 border rounded-lg overflow-hidden shadow-sm bg-(--ui-surface-alt)"

                >

                    <div

                        class="bg-(--ui-surface-sunken) px-4 py-2 font-bold text-xs text-(--ui-text-secondary) border-b flex justify-between items-center"

                    >

                        <span>

                            الباركودات المسجلة لهذا الصنف

                        </span>

                        <span

                            class="text-(--ui-primary-text)"

                        >

                            عدد الباركودات:

                            {{ count($this->getBarcodesList()) }}

                        </span>

                    </div>

                    <div

                        class="overflow-x-auto max-h-40 overflow-y-auto"

                    >

                        <div class="app-table-scroll" role="region" aria-label="جدول البيانات — اسحب لعرض بقية الأعمدة" tabindex="0">

                        <table

                            class="w-full text-right text-xs bg-(--ui-surface)"

                        >

                            <thead

                                class="bg-(--ui-border) text-(--ui-text-secondary) sticky top-0"

                            >

                                <tr>

                                    <th class="p-1.5 border-b">

                                        رقم الصنف

                                    </th>

                                    <th class="p-1.5 border-b">

                                        الاسم

                                    </th>

                                    <th class="p-1.5 border-b">

                                        السعر

                                    </th>

                                    <th class="p-1.5 border-b">

                                        العملة

                                    </th>

                                    <th class="p-1.5 border-b">

                                        رقم الباركود

                                    </th>

                                    <th class="p-1.5 border-b text-center">

                                        تحديد

                                    </th>

                                </tr>

                            </thead>

                            <tbody

                                class="divide-y divide-(--ui-border)"

                            >

                                @foreach(

                                    $this->getBarcodesList()

                                    as $code

                                )

                                    <tr

                                        wire:key="barcode-row-{{ $product->id }}-{{$code }}"

                                        wire:click="selectBarcode(@js($code))"

                                        class="

                                            hover:bg-(--ui-primary-soft)

                                            cursor-pointer

                                            transition

                                            {{

                                                $selectedBarcode ===$code

                                                    ? 'bg-(--ui-primary-soft) font-bold text-(--ui-primary-text)'

                                                    : ''

                                            }}

                                        "

                                    >

                                        <td class="p-1.5">

                                            {{

                                                $product->product_number

                                                ?? $product->id

                                            }}

                                        </td>

                                        <td

                                            class="p-1.5 truncate max-w-[200px]"

                                        >

                                            {{ $product->name }}

                                        </td>

                                        <td class="p-1.5">

                                            {{

                                                $this->getRetailPrice()

                                            }}

                                        </td>

                                        <td class="p-1.5">

                                            NIS

                                        </td>

                                        <td

                                            class="p-1.5 font-mono text-xs text-(--ui-primary-text)"

                                        >

                                            {{ $code }}

                                        </td>

                                        <td

                                            class="p-1.5 text-center"

                                        >

                                            <input

                                                type="radio"

                                                name="barcode_select"

                                                value="{{ $code }}"

                                                wire:model.live="selectedBarcode"

                                                class="text-(--ui-primary-text) focus:ring-(--ui-primary)"

                                            >

                                        </td>

                                    </tr>

                                @endforeach

                            </tbody>

                        </table>

                        </div>

                    </div>

                </div>

            @endif

            {{-- ====================================================== --}}

            {{-- خيارات الطباعة --}}

            {{-- ====================================================== --}}

            <div

                class="md:col-span-2 border-t pt-2"

            >

                <label

                    class="block text-sm font-semibold text-(--ui-text) mb-1"

                >

                    العناصر المراد طباعتها على الملصق:

                </label>

                <div

                    class="flex flex-wrap gap-3 text-xs"

                >

                    <label

                        class="inline-flex items-center gap-2 cursor-pointer"

                    >

                        <input

                            type="checkbox"

                            wire:model.live="showName"

                            class="rounded text-(--ui-primary-text) focus:ring-(--ui-primary)"

                        >

                        <span>

                            اسم الصنف

                        </span>

                    </label>

                    <label

                        class="inline-flex items-center gap-2 cursor-pointer"

                    >

                        <input

                            type="checkbox"

                            wire:model.live="showBarcode"

                            class="rounded text-(--ui-primary-text) focus:ring-(--ui-primary)"

                        >

                        <span>

                            الباركود

                        </span>

                    </label>

                    <label

                        class="inline-flex items-center gap-2 cursor-pointer"

                    >

                        <input

                            type="checkbox"

                            wire:model.live="showPrice"

                            class="rounded text-(--ui-primary-text) focus:ring-(--ui-primary)"

                        >

                        <span>

                            السعر

                        </span>

                    </label>

                    <label

                        class="inline-flex items-center gap-2 cursor-pointer"

                    >

                        <input

                            type="checkbox"

                            wire:model.live="showSku"

                            class="rounded text-(--ui-primary-text) focus:ring-(--ui-primary)"

                        >

                        <span>

                            رقم الصنف

                        </span>

                    </label>

                </div>

            </div>

            {{-- ====================================================== --}}

            {{-- المقاسات --}}

            {{-- ====================================================== --}}

            <div>

                <label

                    class="block text-xs font-medium text-(--ui-text-secondary) mb-1"

                >

                    عرض الملصق (مم)

                </label>

                <input

                    type="number"

                    min="10"

                    max="300"

                    wire:model.live="labelWidth"

                    class="w-full rounded-lg border border-(--ui-border-strong) p-1.5 text-sm"

                >

            </div>

            <div>

                <label

                    class="block text-xs font-medium text-(--ui-text-secondary) mb-1"

                >

                    ارتفاع الملصق (مم)

                </label>

                <input

                    type="number"

                    min="10"

                    max="300"

                    wire:model.live="labelHeight"

                    class="w-full rounded-lg border border-(--ui-border-strong) p-1.5 text-sm"

                >

            </div>

        </div>

        {{-- ====================================================== --}}

        {{-- المعاينة --}}

        {{-- ====================================================== --}}

        @if($product)

            <div

                class="border-t pt-2 space-y-2"

            >

                <label

                    class="block text-xs font-semibold text-(--ui-text-muted)"

                >

                    معاينة الباركود المختار:

                    <span

                        class="font-mono text-(--ui-primary-text)"

                    >

                        {{ $selectedBarcode }}

                    </span>

                </label>

                <div

                    class="flex justify-center bg-(--ui-surface-alt) p-2 rounded-lg border border-dashed border-(--ui-border-strong)"

                >

                    <div

                        class="bg-white border border-gray-400 rounded-md shadow-sm overflow-hidden"

                        style="position:relative; width:{{ $labelWidth }}mm; height:{{$labelHeight }}mm; box-sizing:border-box; padding:1.2mm 1.6mm; background:#fff; color:#000; font-family:Arial, Tahoma, sans-serif;"

                    >

                        {{-- اسم الصنف في الأعلى --}}

                        @if($showName)

                            <div

                                class="text-center font-bold text-gray-900 truncate mb-1"

                                style="font-size: 8.5pt; line-height: 1.1;"

                            >

                                {{ $product->name }}

                            </div>

                        @endif

                        {{-- الجانب الأيسر (رقم الصنف + السعر) والجانب الأيمن (الباركود) --}}

                        <div style="display: flex; align-items: flex-start; justify-content: space-between; height: auto; gap: 1.5mm;">

                            {{-- العمود الأيسر: رقم الصنف بالأعلى ثم السعر والعملة بالأسفل --}}

                            <div style="display: flex; flex-direction: column; align-items: center; justify-content: flex-end; min-width: 10mm; font-weight: bold; line-height: 1.1; margin-bottom: 0.5mm;">

                                @if($showSku)

                                    <span style="font-size: 7.5pt; color: #333; margin-bottom: 1mm;">#{{ $product->product_number ?? $product->id }}</span>

                                @endif

                                @if($showPrice)

                                    <span style="font-size: 11pt;">{{ $this->getRetailPrice() }}</span>

                                    <span style="font-size: 8.5pt;">NIS</span>

                                @endif

                            </div>

                            {{-- الباركود ورقمه على اليمين --}}

                            @if($showBarcode &&$selectedBarcode)

                                <div

                                    id="preview-barcode-wrapper"

                                    data-barcode="{{ $selectedBarcode }}"

                        style="flex: 1 1 0; min-width: 0; box-sizing: border-box; padding: 0 2.3mm 0 0.3mm; display: flex; flex-direction: column; align-items: center; justify-content: flex-start;"

                                >

                                    <svg

                                        id="preview-barcode-element"

                                        style="display:block; width:100%; height:100%; max-height:100%;"

                                    ></svg>

                                </div>

                            @endif

                        </div>

                    </div>

                </div>

                {{-- زر الطباعة --}}

                <button

                    type="button"

                    wire:click="printLabel"

                    wire:loading.attr="disabled"

                    class="w-full bg-(--ui-primary) hover:bg-(--ui-primary-hover) disabled:opacity-50 text-white font-bold py-2 px-3 rounded-lg shadow transition flex items-center justify-center gap-2 cursor-pointer"

                >

                    <span

                        wire:loading.remove

                        wire:target="printLabel"

                    >

                        🖨️

                    </span>

                    <span

                        wire:loading

                        wire:target="printLabel"

                    >

                        ⏳

                    </span>

                    <span

                        wire:loading.remove

                        wire:target="printLabel"

                    >

                        طباعة الملصق الآن

                    </span>

                    <span

                        wire:loading

                        wire:target="printLabel"

                    >

                        تجهيز الطباعة...

                    </span>

                </button>

            </div>

        @else

            <div

                class="text-center py-2 text-sm text-(--ui-text-muted) border-t"

            >

                يرجى اختيار صنف لعرض خيارات الباركودات المتاحة

            </div>

        @endif

    </div>

    {{-- ============================================================ --}}

    {{-- JavaScript --}}

    {{-- ============================================================ --}}

    @script
<script>
(() => {
    // One printer controller per browser page, without accumulating Livewire listeners.
    if (!window.labelPrinter) {
        window.labelPrinter = {
            libraryPromise: null,
            loadBarcodeLibrary() {
                if (typeof window.JsBarcode === 'function') return Promise.resolve();
                if (this.libraryPromise) return this.libraryPromise;
                this.libraryPromise = new Promise((resolve, reject) => {
                    let script = document.getElementById('label-jsbarcode-library');
                    if (!script) {
                        script = document.createElement('script');
                        script.id = 'label-jsbarcode-library';
                        script.src = 'https://cdn.jsdelivr.net/npm/jsbarcode@3.11.6/dist/JsBarcode.all.min.js';
                        document.head.appendChild(script);
                    }
                    if (typeof window.JsBarcode === 'function') return resolve();
                    script.addEventListener('load', () => {
                        typeof window.JsBarcode === 'function' ? resolve() : reject(new Error('JsBarcode unavailable'));
                    }, {once: true});
                    script.addEventListener('error', () => reject(new Error('تعذر تحميل مكتبة الباركود')), {once: true});
                    setTimeout(() => {
                        if (typeof window.JsBarcode !== 'function') reject(new Error('انتهت مهلة تحميل مكتبة الباركود'));
                    }, 12000);
                }).catch(err => { this.libraryPromise = null; throw err; });
                return this.libraryPromise;
            },
            drawPreview() {
                const wrapper = document.getElementById('preview-barcode-wrapper');
                const svg = document.getElementById('preview-barcode-element');
                if (!wrapper || !svg || typeof window.JsBarcode !== 'function') return;
                const barcode = String(wrapper.dataset.barcode || '');
                if (!barcode) return;
                try {
                    window.JsBarcode(svg, barcode, {
                        format: 'CODE128', width: 1.2, height: 36,
                        displayValue: true, textPosition: 'bottom',
                        fontSize: 15, textMargin: 3, margin: 5,
                        marginLeft: 12, marginRight: 12,
                        background: '#fff', lineColor: '#000'
                    });
                    this.fitBarcode(svg);
                    svg.style.height = 'auto';
                } catch (error) { console.error('Barcode preview error:', error); }
            },
            fitBarcode(svg) {
                svg.setAttribute('preserveAspectRatio', 'xMidYMid meet');
                svg.style.width = '100%';
                svg.style.height = '100%';
                svg.style.maxWidth = '100%';
                svg.style.maxHeight = '100%';
                svg.style.display = 'block';
                svg.style.direction = 'ltr';
            },
            /**
             * Size the barcode in whole printer dots (203 dpi label printers), so every
             * bar prints at an exact width. Returns null when it cannot fit at 2+ dots.
             */
            barcodeDots(barcode, widthMm, heightMm) {
                const dotMm = 25.4 / 203;
                const probe = {};
                window.JsBarcode(probe, barcode, {format: 'CODE128'});
                const modules = probe.encodings.reduce((total, part) => total + part.data.length, 0);
                const moduleDots = Math.min(4, Math.floor(widthMm / dotMm / (modules + 20)));
                const barDots = Math.min(120, Math.floor(heightMm / dotMm) - 28);
                if (moduleDots < 2 || barDots < 24) return null;
                return {
                    moduleDots, barDots,
                    widthMm: (modules + 20) * moduleDots * dotMm,
                    heightMm: (barDots + 28) * dotMm
                };
            },
            refreshPreview() {
                if (!document.getElementById('preview-barcode-wrapper')) return;
                this.loadBarcodeLibrary().then(() => this.drawPreview()).catch(console.error);
            },
            escapeHtml(value) {
                return String(value ?? '').replace(/[&<>"']/g, c => ({
                    '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;'
                })[c]);
            },
            async print(data) {
                if (!data) return;
                const barcode = String(data.barcode ?? '').trim();
                if (!barcode) { alert('لا يوجد باركود محدد للطباعة.'); return; }
                const w = Number(data.w || 50), h = Number(data.h || 25);
                if (!Number.isFinite(w) || !Number.isFinite(h) || w < 10 || h < 10 || w > 300 || h > 300) return;
                // Render the barcode ONCE with the library already loaded in the parent.
                // Its human-readable value is inside the SVG and must not be clipped.
                try { await this.loadBarcodeLibrary(); }
                catch (err) { alert('تعذر تحميل مكتبة الباركود: ' + err.message); return; }
                const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
                const titleHeight = data.name ? Math.min(8, h * 0.32) : 0;
                try {
                    const dots = this.barcodeDots(barcode, w - 2.4 - (data.price || data.sku ? 10.8 : 0), h - 2.7 - titleHeight);
                    const moduleWidth = dots ? dots.moduleDots : 1.5;
                    window.JsBarcode(svg, barcode, {
                        format: 'CODE128', width: moduleWidth, height: dots ? dots.barDots : 40,
                        displayValue: true, textPosition: 'bottom',
                        font: 'Arial', fontSize: dots ? 20 : 16, textMargin: 4,
                        margin: dots ? 2 : 7, marginLeft: moduleWidth * 10, marginRight: moduleWidth * 10,
                        background: '#fff', lineColor: '#000'
                    });
                    this.fitBarcode(svg);
                    if (dots) {
                        svg.setAttribute('shape-rendering', 'crispEdges');
                        svg.style.width = `${dots.widthMm}mm`;
                        svg.style.height = `${dots.heightMm}mm`;
                        svg.style.maxWidth = 'none';
                        svg.style.maxHeight = 'none';
                        svg.style.flex = '0 0 auto';
                    }
                } catch (err) { alert('الباركود غير صالح للطباعة: ' + err.message); return; }
                const barcodeSvg = new XMLSerializer().serializeToString(svg);
                const name = this.escapeHtml(data.name || '');
                const price = this.escapeHtml(data.price || '');
                const sku = this.escapeHtml(data.sku || '');
                const hasSide = Boolean(price || sku);
                const printWindow = window.open('', '_blank', 'width=650,height=500');
                if (!printWindow) { alert('يرجى السماح بالنوافذ المنبثقة للطباعة.'); return; }
                const html = `<!DOCTYPE html><html lang="ar" dir="rtl"><head><meta charset="UTF-8">
<title>طباعة ملصق</title><style>
@page { size: ${w}mm ${h}mm; margin: 0; }
* { box-sizing: border-box; }
html, body { width: ${w}mm; height: ${h}mm; padding: 0; margin: 0; overflow: hidden; background: #fff; }
body { font-family: Tahoma, Arial, sans-serif; color: #000; }
.label { width: ${w}mm; height: ${h}mm; padding: 1mm 1.2mm 1.3mm; display: flex; flex-direction: column; gap: 0.4mm; overflow: hidden; }
.title { flex: 0 0 auto; max-height: ${titleHeight}mm; font-size: 8pt; font-weight: 800; line-height: 1.05; text-align: center; overflow: hidden; overflow-wrap: anywhere; }
.content { display: flex; flex: 1 1 0; min-height: 0; gap: 0.8mm; direction: rtl; align-items: stretch; }
.barcode-box { flex: 1 1 0; min-width: 0; min-height: 0; display: flex; align-items: center; justify-content: center; }
.barcode-box svg { display: block; width: 100%; height: 100%; max-width: 100%; max-height: 100%; }
.side { flex: 0 0 10mm; min-width: 10mm; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 0.2mm; text-align: center; }
.price { font: 900 14pt/1 Arial, sans-serif; }
.currency { font: 900 8pt/1 Arial, sans-serif; }
.sku { font: 700 6pt/1 Arial, sans-serif; overflow-wrap: anywhere; }
@media print { html,body { print-color-adjust: exact; -webkit-print-color-adjust: exact; } }
</style></head><body><div class="label">
${name ? `<div class="title">${name}</div>` : ''}
<div class="content">
<div class="barcode-box">${barcodeSvg}</div>
${hasSide ? `<div class="side">${sku ? `<div class="sku">#${sku}</div>` : ''}${price ? `<div class="price">${price}</div><div class="currency">NIS</div>` : ''}</div>` : ''}
</div></div></body></html>`;
                printWindow.document.open();
                printWindow.document.write(html);
                printWindow.document.close();
                // Print only after layout and SVG are ready.
                let didPrint = false;
                const doPrint = () => {
                    if (didPrint || printWindow.closed) return;
                    didPrint = true;
                    printWindow.focus();
                    printWindow.print();
                };
                printWindow.addEventListener('load', () => {
                    printWindow.requestAnimationFrame(() => printWindow.requestAnimationFrame(doPrint));
                }, {once: true});
                if (printWindow.document.readyState === 'complete') {
                    setTimeout(doPrint, 350);
                }
            }
        };
    }
    if (!window.__barcodeLabelListenersRegistered) {
        window.__barcodeLabelListenersRegistered = true;
        Livewire.on('start-label-print', (params) => {
            const data = Array.isArray(params) ? params[0] : params;
            window.labelPrinter.print(data);
        });
        Livewire.hook('morph.updated', ({el}) => {
            if (!document.getElementById('preview-barcode-wrapper')) return;
            clearTimeout(window.__barcodePreviewTimer);
            window.__barcodePreviewTimer = setTimeout(() => window.labelPrinter.drawPreview(), 120);
        });
    }
    window.labelPrinter.refreshPreview();
})();
</script>
@endscript

</div>
