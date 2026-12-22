@if ($showProductsModal)
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-(--ui-overlay) p-2" x-data x-trap.noscroll="true">
        <div class="flex h-[92dvh] w-full max-w-6xl flex-col overflow-hidden rounded-lg border border-(--ui-border-strong) bg-(--ui-surface) shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="pos-products-modal-title">
            <div class="shrink-0 border-b border-(--ui-border) bg-wp-navy p-3 text-white">
                <div class="flex flex-wrap items-center gap-2">
                    <h2 id="pos-products-modal-title" class="text-sm font-black">{{ $selectingGift ? 'اختر صنف الهدية — بدون مقابل' : 'قائمة الأصناف' }}</h2>
                    <select wire:model.live="selectedCategoryId" aria-label="تصفية حسب التصنيف" class="rounded-lg border-0 bg-(--ui-surface) px-2 py-1.5 text-xs font-bold text-(--ui-text)">
                        <option value="">كل التصنيفات</option>
                        @foreach ($categories as $category)
                            <option value="{{ $category['id'] ?? $category->id }}">{{ $category['name'] ?? $category->name }}</option>
                        @endforeach
                    </select>
                    <div class="relative min-w-0 basis-full sm:basis-auto sm:min-w-[200px] flex-1">
                        <input x-on:pos-search-cleared.window="if ($event.detail.componentId === $wire.$id) $el.value = ''" wire:model.live.debounce.200ms="productSearchQuery" type="search" aria-label="البحث عن صنف بالاسم أو الباركود" placeholder="ابحث باسم المنتج أو الباركود..." class="w-full rounded-lg bg-(--ui-surface) px-3 py-2 text-xs font-bold text-(--ui-text) outline-none">
                    </div>
                    <button type="button" wire:click="loadQuickProducts" class="rounded-lg bg-wp-navy-soft px-3 py-2 text-xs font-black">تحديث</button>
                    <button type="button" wire:click="$set('showProductsModal', false)" class="rounded-lg bg-(--ui-danger) px-3 py-2 text-xs font-black">إغلاق Esc</button>
                </div>
            </div>
            <div class="min-h-0 flex-1 overflow-auto bg-(--ui-surface-alt) p-2">
                @include('pages.tenant.pos.partials.quick-product-results')
            </div>
            <div class="shrink-0 border-t border-(--ui-border) bg-(--ui-surface) px-3 py-2 text-xs font-bold text-(--ui-text-muted)">عدد الأصناف: {{ count($quickProducts) }} · اضغط على الصنف لإضافته إلى الفاتورة</div>
        </div>
    </div>
@endif
