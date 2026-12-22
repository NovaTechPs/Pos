<?php

use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductOffer;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component {
    use WithPagination;

    public string $search = '';
    public string $branchFilter = '';
    public string $statusFilter = '';
    public bool $showModal = false;
    public ?int $offerId = null;
    public ?int $productId = null;
    public ?int $branchId = null;
    public string $productSearch = '';
    public string $productName = '';
    public string $quantity = '';
    public string $price = '';
    public string $startAt = '';
    public string $endAt = '';
    public bool $hasEndDate = false;
    public bool $isActive = true;

    private function tenantId(): ?int
    {
        $tenantId = session('active_tenant_id');

        return $tenantId ? (int) $tenantId : null;
    }

    /**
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

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedBranchFilter(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatedProductSearch(string $value): void
    {
        if (trim($value) !== $this->productName) {
            $this->productId = null;
            $this->productName = '';
        }
    }

    public function openCreateModal(): void
    {
        $editableBranchIds = $this->priceEditableBranchIds();
        abort_if($editableBranchIds === [], 403, 'لا تملك صلاحية تعديل أسعار الفروع.');
        $this->resetForm();
        $activeBranchId = auth()->user()?->activeBranchId();
        $this->branchId = in_array($activeBranchId, $editableBranchIds, true) ? $activeBranchId : $editableBranchIds[0];
        $this->loadOfferRetailPrice();
        $this->showModal = true;
    }

    public function selectProduct(int $productId): void
    {
        $product = Product::query()
            ->where('tenant_id', $this->tenantId())
            ->findOrFail($productId);

        $this->productId = $product->id;
        $this->productName = $product->name;
        $this->productSearch = $product->name;
        $this->loadOfferRetailPrice();
    }

    public function edit(int $offerId): void
    {
        $offer = ProductOffer::query()
            ->where('tenant_id', $this->tenantId())
            ->with('product:id,name')
            ->findOrFail($offerId);
        $this->ensureCanEditBranchPrice((int) $offer->branch_id);

        $this->offerId = $offer->id;
        $this->productId = $offer->product_id;
        $this->productName = $offer->product?->name ?? '';
        $this->productSearch = $this->productName;
        $this->branchId = $offer->branch_id;
        $this->quantity = (string) $offer->offer_quantity;
        $this->price = (string) $offer->offer_price;
        $this->startAt = $offer->start_at?->format('Y-m-d\\TH:i') ?? '';
        $this->hasEndDate = $offer->end_at !== null;
        $this->endAt = $offer->end_at?->format('Y-m-d\\TH:i') ?? '';
        $this->isActive = $offer->is_active;
        $this->resetValidation();
        $this->loadOfferRetailPrice();
        $this->showModal = true;
    }

    public bool $updateOfferRetailPrice = false;
    public string $offerRetailPrice = '';

    private function loadOfferRetailPrice(): void
    {
        $this->updateOfferRetailPrice = true;
        $this->offerRetailPrice = (string) (\App\Models\BranchProduct::query()
            ->where('tenant_id', $this->tenantId())->where('branch_id', $this->branchId)
            ->where('product_id', $this->productId)->value('retail_price') ?? '0.00');
    }

    public function updatedBranchId(): void
    {
        $this->loadOfferRetailPrice();
    }

    public function save(): void
    {
        $tenantId = $this->tenantId();
        abort_if($this->priceEditableBranchIds() === [], 403, 'لا تملك صلاحية تعديل أسعار الفروع.');
        if ($this->branchId) {
            $this->ensureCanEditBranchPrice($this->branchId);
        }
        if ($this->offerId) {
            $this->ensureCanEditBranchPrice((int) ProductOffer::query()->where('tenant_id', $tenantId)->whereKey($this->offerId)->value('branch_id'));
        }

        $this->validate([
            'productId' => ['required', 'integer', Rule::exists('products', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId))],
            'branchId' => ['required', 'integer', Rule::exists('branches', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId))],
            'offerRetailPrice' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'quantity' => ['required', 'numeric', 'gt:0'],
            'price' => ['required', 'numeric', 'min:0'],
            'startAt' => ['required', 'date'],
            'endAt' => [$this->hasEndDate ? 'required' : 'nullable', 'date', 'after_or_equal:startAt'],
            'isActive' => ['boolean'],
        ], [], [
            'productId' => 'الصنف',
            'branchId' => 'الفرع',
            'quantity' => 'كمية العرض',
            'price' => 'سعر العرض',
            'startAt' => 'بداية العرض',
            'endAt' => 'نهاية العرض',
        ]);

        $startAt = Carbon::parse($this->startAt);
        $endAt = $this->hasEndDate ? Carbon::parse($this->endAt) : null;
        $overlaps = ProductOffer::query()
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $this->branchId)
            ->where('product_id', $this->productId)
            ->where('is_active', true)
            ->when($this->offerId, fn ($query) => $query->where('id', '!=', $this->offerId))
            ->where('start_at', '<=', $endAt ?? now()->addYears(100))
            ->where(fn ($query) => $query->whereNull('end_at')->orWhere('end_at', '>=', $startAt))
            ->exists();

        if ($this->isActive && $overlaps) {
            $this->addError('startAt', 'يوجد عرض آخر متداخل لنفس الصنف والفرع في هذه الفترة.');

            return;
        }

        $data = [
            'branch_id' => $this->branchId,
            'product_id' => $this->productId,
            'offer_quantity' => $this->quantity,
            'offer_price' => $this->price,
            'start_at' => $startAt,
            'end_at' => $endAt,
            'is_active' => $this->isActive,
        ];

        \Illuminate\Support\Facades\DB::transaction(function () use ($tenantId, $data): void {
            if ($this->offerId) {
                ProductOffer::query()->where('tenant_id', $tenantId)->whereKey($this->offerId)->update($data);
                session()->flash('message', 'تم تعديل العرض بنجاح.');
            } else {
                ProductOffer::query()->create($data + ['tenant_id' => $tenantId, 'created_by' => auth()->id()]);
                session()->flash('message', 'تمت إضافة العرض بنجاح.');
            }

            \App\Models\BranchProduct::query()->updateOrCreate([
                'tenant_id' => $tenantId, 'branch_id' => $this->branchId, 'product_id' => $this->productId,
            ], ['retail_price' => $this->offerRetailPrice]);
            Product::query()->where('tenant_id', $tenantId)->whereKey($this->productId)->update(['is_price_unified' => false]);
        });

        $this->closeModal();
    }

    public function delete(int $offerId): void
    {
        $offer = ProductOffer::query()->where('tenant_id', $this->tenantId())->findOrFail($offerId);
        $this->ensureCanEditBranchPrice((int) $offer->branch_id);
        $offer->delete();
        session()->flash('message', 'تم حذف العرض.');
    }

    public function closeModal(): void
    {
        $this->showModal = false;
        $this->resetForm();
    }

    private function resetForm(): void
    {
        $this->reset(['offerId', 'productId', 'branchId', 'productSearch', 'productName', 'quantity', 'price', 'startAt', 'endAt']);
        $this->hasEndDate = false;
        $this->isActive = true;
        $this->resetValidation();
    }

    public function render()
    {
        $tenantId = $this->tenantId();
        $offers = ProductOffer::query()
            ->where('tenant_id', $tenantId)
            ->with(['product:id,name,product_number', 'branch:id,name'])
            ->when($this->branchFilter !== '', fn ($query) => $query->where('branch_id', $this->branchFilter))
            ->when($this->statusFilter !== '', fn ($query) => $query->where('is_active', $this->statusFilter === 'active'))
            ->when(trim($this->search) !== '', function ($query) use ($tenantId): void {
                $search = trim($this->search);
                $query->whereHas('product', fn ($productQuery) => $productQuery->where(fn ($match) => $match->where('name', 'like', "%{$search}%")->orWhere('product_number', 'like', "%{$search}%")
                    ->orWhereHas('barcodes', fn ($barcodes) => $barcodes->where('tenant_id', $tenantId)->where('barcode', 'like', "%{$search}%"))));
            })
            ->orderByDesc('created_at')
            ->paginate(20);

        $branches = Branch::query()->where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name']);
        $productResults = $this->showModal && trim($this->productSearch) !== '' && !$this->productId
            ? Product::query()->where('tenant_id', $tenantId)->where(function ($query) use ($tenantId): void {
                $search = trim($this->productSearch);
                $query->where('name', 'like', "%{$search}%")->orWhere('product_number', 'like', "%{$search}%")
                    ->orWhereHas('barcodes', fn ($barcodes) => $barcodes->where('tenant_id', $tenantId)->where('barcode', 'like', "%{$search}%"));
            })->orderBy('name')->limit(12)->get(['id', 'name', 'product_number'])
            : collect();

        $priceEditableBranchIds = $this->priceEditableBranchIds();
        $offerBranches = $branches->whereIn('id', $priceEditableBranchIds)->values();

        return $this->view(compact('offers', 'branches', 'productResults', 'priceEditableBranchIds', 'offerBranches'))->layout('layouts::tenant');
    }
};
?>

<flux:main dir="rtl" class="min-h-[calc(100vh-4rem)] space-y-5 bg-(--ui-surface-sunken) p-3 sm:p-4 lg:p-6">
    <div class="mx-auto max-w-[1500px] space-y-5">
        @if (session()->has('message'))
            <div class="rounded-lg border border-(--ui-success)/30 bg-(--ui-success-soft) p-3 text-sm font-bold text-(--ui-success-text)">{{ session('message') }}</div>
        @endif

        <section class="overflow-hidden rounded-lg border border-(--ui-border) bg-(--ui-surface) shadow-sm">
            <div class="flex flex-col gap-3 bg-wp-navy p-5 text-white sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h1 class="text-xl font-black">العروض الترويجية</h1>
                    <p class="mt-1 text-sm text-white/75">عرض وإدارة عروض الكمية حسب الصنف والفرع.</p>
                </div>
                @if ($priceEditableBranchIds !== [])
                    <button type="button" wire:click="openCreateModal" class="rounded-lg bg-(--ui-success) px-4 py-2.5 text-sm font-black text-white hover:bg-(--ui-success)">+ إضافة عرض</button>
                @endif
            </div>

            <div class="grid gap-3 border-b border-(--ui-border) p-4 md:grid-cols-3">
                <input type="search" wire:model.live.debounce.250ms="search" placeholder="ابحث باسم الصنف أو رقمه..." class="rounded-lg border border-(--ui-border) px-3 py-2.5 text-sm outline-none focus:border-(--ui-primary)" />
                <select wire:model.live="branchFilter" class="rounded-lg border border-(--ui-border) px-3 py-2.5 text-sm"><option value="">كل الفروع</option>@foreach ($branches as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach</select>
                <select wire:model.live="statusFilter" class="rounded-lg border border-(--ui-border) px-3 py-2.5 text-sm"><option value="">كل الحالات</option><option value="active">مفعّل</option><option value="inactive">معطّل</option></select>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full min-w-[850px] text-right text-sm">
                    <thead data-wp-table-head class="bg-wp-navy text-xs font-bold text-white"><tr><th class="p-3">الصنف</th><th class="p-3">الفرع</th><th class="p-3">الكمية</th><th class="p-3">سعر العرض</th><th class="p-3">الفترة</th><th class="p-3">الحالة</th><th class="p-3">الإجراءات</th></tr></thead>
                    <tbody class="divide-y divide-(--ui-border)">
                        @forelse ($offers as $offer)
                            <tr wire:key="offer-{{ $offer->id }}" class="hover:bg-(--ui-surface-alt)">
                                <td class="p-3"><div class="font-bold text-(--ui-text)">{{ $offer->product?->name ?? 'صنف محذوف' }}</div><div class="font-mono text-xs text-(--ui-text-muted)">{{ $offer->product?->product_number }}</div></td>
                                <td class="p-3">{{ $offer->branch?->name }}</td>
                                <td class="p-3">{{ number_format((float) $offer->offer_quantity, 3) }}</td>
                                <td class="p-3 font-black text-(--ui-warning-text)">{{ number_format((float) $offer->offer_price, 2) }}</td>
                                <td class="p-3 text-xs text-(--ui-text-secondary)">{{ $offer->start_at?->format('Y-m-d H:i') ?? '—' }}<br>إلى {{ $offer->end_at?->format('Y-m-d H:i') ?? 'مفتوح' }}</td>
                                <td class="p-3"><span class="rounded-full px-2.5 py-1 text-xs font-bold {{ $offer->is_active ? 'bg-(--ui-success-soft) text-(--ui-success-text)' : 'bg-(--ui-surface-sunken) text-(--ui-text-muted)' }}">{{ $offer->is_active ? 'مفعّل' : 'معطّل' }}</span></td>
                                <td class="p-3"><div class="flex items-center gap-2">@if (in_array((int) $offer->branch_id, $priceEditableBranchIds, true))<button type="button" wire:click="edit({{ $offer->id }})" class="rounded-lg bg-(--ui-primary-soft) px-3 py-1.5 text-xs font-bold text-(--ui-primary-text)">تعديل</button><button type="button" wire:click="delete({{ $offer->id }})" wire:confirm="هل تريد حذف هذا العرض؟" class="rounded-lg bg-(--ui-danger-soft) px-3 py-1.5 text-xs font-bold text-(--ui-danger-text)">حذف</button>@endif</div></td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="p-12 text-center font-semibold text-(--ui-text-muted)">لا توجد عروض مطابقة.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="p-4">{{ $offers->links() }}</div>
        </section>
    </div>

    <flux:modal wire:model="showModal" class="w-full max-w-xl">
        <div class="space-y-4">
            <div><flux:heading size="lg">{{ $offerId ? 'تعديل العرض' : 'إضافة عرض' }}</flux:heading><flux:subheading>حدد الصنف والفرع والكمية والسعر ومدة العرض.</flux:subheading></div>
            <form wire:submit="save" data-arrow-nav class="space-y-4">
                <flux:input type="number" min="0" max="999999999" step="0.01" wire:model="offerRetailPrice" label="سعر التجزئة للفرع المحدد" />
                <flux:error name="offerRetailPrice" />
                <div class="relative">
                    <label class="mb-1 block text-sm font-bold">الصنف</label>
                    <input type="search" wire:model.live.debounce.200ms="productSearch" @disabled($offerId) placeholder="ابحث باسم الصنف أو رقمه..." class="w-full rounded-lg border border-(--ui-border) px-3 py-2.5 text-sm" />
                    @error('productId')<div class="mt-1 text-xs text-(--ui-danger-text)">{{ $message }}</div>@enderror
                    @if ($productResults->isNotEmpty())
                        <div class="absolute z-30 mt-1 max-h-56 w-full overflow-y-auto rounded-lg border border-(--ui-border) bg-(--ui-surface) shadow-xl">
                            @foreach ($productResults as $product)
                                <button type="button" data-arrow-nav-item data-search-option wire:click="selectProduct({{ $product->id }})" class="block w-full border-b border-(--ui-border) p-3 text-right hover:bg-(--ui-primary-soft)"><span class="font-bold">{{ $product->name }}</span><span class="mr-2 font-mono text-xs text-(--ui-text-muted)">{{ $product->product_number }}</span></button>
                            @endforeach
                        </div>
                    @endif
                </div>
                <div><label class="mb-1 block text-sm font-bold">الفرع</label><select wire:model.live="branchId" class="w-full rounded-lg border border-(--ui-border) px-3 py-2.5 text-sm"><option value="">اختر الفرع</option>@foreach ($offerBranches as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach</select>@error('branchId')<div class="mt-1 text-xs text-(--ui-danger-text)">{{ $message }}</div>@enderror</div>
                <div class="grid gap-3 sm:grid-cols-2"><div><label class="mb-1 block text-sm font-bold">كمية العرض</label><input type="number" min="0.01" step="0.001" wire:model="quantity" class="w-full rounded-lg border border-(--ui-border) px-3 py-2.5" />@error('quantity')<div class="mt-1 text-xs text-(--ui-danger-text)">{{ $message }}</div>@enderror</div><div><label class="mb-1 block text-sm font-bold">سعر العرض</label><input type="number" min="0" step="0.01" wire:model="price" class="w-full rounded-lg border border-(--ui-border) px-3 py-2.5" />@error('price')<div class="mt-1 text-xs text-(--ui-danger-text)">{{ $message }}</div>@enderror</div></div>
                <div class="grid gap-3 sm:grid-cols-2"><div><label class="mb-1 block text-sm font-bold">بداية العرض</label><input type="datetime-local" wire:model="startAt" class="w-full rounded-lg border border-(--ui-border) px-3 py-2.5" />@error('startAt')<div class="mt-1 text-xs text-(--ui-danger-text)">{{ $message }}</div>@enderror</div><div><label class="mb-1 block text-sm font-bold">نهاية العرض</label><label class="mb-2 flex items-center gap-2 text-xs"><input type="checkbox" wire:model.live="hasEndDate" />له تاريخ انتهاء</label>@if ($hasEndDate)<input type="datetime-local" wire:model="endAt" class="w-full rounded-lg border border-(--ui-border) px-3 py-2.5" />@error('endAt')<div class="mt-1 text-xs text-(--ui-danger-text)">{{ $message }}</div>@enderror@else<div class="rounded-lg bg-(--ui-success-soft) p-2 text-xs text-(--ui-success-text)">العرض بدون تاريخ انتهاء</div>@endif</div></div>
                <label class="flex items-center gap-2 text-sm font-bold"><input type="checkbox" wire:model="isActive" />العرض مفعّل</label>
                <div class="flex justify-end gap-2 border-t border-(--ui-border) pt-4"><button type="button" wire:click="closeModal" class="rounded-lg border border-(--ui-border) px-4 py-2 text-sm font-bold">إلغاء</button><button type="submit" class="rounded-lg bg-(--ui-primary) px-4 py-2 text-sm font-bold text-white">{{ $offerId ? 'حفظ التعديل' : 'إضافة العرض' }}</button></div>
            </form>
        </div>
    </flux:modal>
</flux:main>
