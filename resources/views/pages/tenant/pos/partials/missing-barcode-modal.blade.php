@if ($showMissingBarcodeModal)
    <div class="fixed inset-0 z-[80] flex items-center justify-center bg-(--ui-overlay) p-3" x-data x-trap.inert.noscroll.noautofocus="true" x-on:keydown.escape.prevent.stop="$wire.cancelMissingBarcode()">
        <section data-pos-missing-barcode-dialog tabindex="-1" x-init="$nextTick(() => $el.querySelector('[data-pos-dialog-action]:not(:disabled)')?.focus({ preventScroll: true }))" x-on:keydown.enter.self.prevent.stop x-on:keydown.stop x-on:keydown.arrow-down="if (document.activeElement.matches('[data-pos-dialog-action]')) { $event.preventDefault(); const actions = [...$el.querySelectorAll('[data-pos-dialog-action]:not(:disabled)')]; const index = actions.indexOf(document.activeElement); if (index !== -1 && actions.length) actions[(index + 1) % actions.length].focus() }" x-on:keydown.arrow-right="if (document.activeElement.matches('[data-pos-dialog-action]')) { $event.preventDefault(); const actions = [...$el.querySelectorAll('[data-pos-dialog-action]:not(:disabled)')]; const index = actions.indexOf(document.activeElement); if (index !== -1 && actions.length) actions[(index - 1 + actions.length) % actions.length].focus() }" x-on:keydown.arrow-up="if (document.activeElement.matches('[data-pos-dialog-action]')) { $event.preventDefault(); const actions = [...$el.querySelectorAll('[data-pos-dialog-action]:not(:disabled)')]; const index = actions.indexOf(document.activeElement); if (index !== -1 && actions.length) actions[(index - 1 + actions.length) % actions.length].focus() }" x-on:keydown.arrow-left="if (document.activeElement.matches('[data-pos-dialog-action]')) { $event.preventDefault(); const actions = [...$el.querySelectorAll('[data-pos-dialog-action]:not(:disabled)')]; const index = actions.indexOf(document.activeElement); if (index !== -1 && actions.length) actions[(index + 1) % actions.length].focus() }" role="dialog" aria-modal="true" aria-labelledby="missing-barcode-title" class="max-h-[90dvh] w-full max-w-2xl overflow-y-auto rounded-lg border border-(--ui-warning)/30 bg-(--ui-surface) p-4 shadow-2xl sm:p-6" dir="rtl">
            <h2 id="missing-barcode-title" class="text-lg font-black text-(--ui-warning-text)"><flux:icon.exclamation-triangle class="inline size-4 align-text-bottom" aria-hidden="true" /> الباركود غير موجود</h2>
            <p class="mt-3 break-all text-center font-mono text-base font-bold">{{ $missingBarcode }}</p>
            <div class="mt-3 space-y-2 text-sm leading-7 text-(--ui-text-secondary)">
                <p>رقم الباركود المدخل غير موجود في ملف الأصناف.</p>
                <p>اضغط <strong>نعم</strong> لإضافته لصنف جديد.</p>
                <p>اضغط <strong>لا</strong> لإضافة الباركود لصنف موجود مسبقًا.</p>
                <p>اضغط <strong>إلغاء</strong> لإنهاء العملية والرجوع لحقل الباركود في نقطة البيع.</p>
            </div>
            @error('missingBarcode') <p role="alert" class="mt-3 text-sm text-(--ui-danger-text)">{{ $message }}</p> @enderror
            @if ($linkMissingBarcode)
                <div class="mt-5 rounded-lg border border-(--ui-primary)/30 bg-(--ui-surface-alt) p-3 sm:p-4">
                    <div class="mb-3 flex items-center justify-between gap-2">
                        <label for="missing-barcode-search" class="text-sm font-black text-(--ui-text)">اختر الصنف الموجود</label>
                        <span class="rounded-full bg-(--ui-primary-soft) px-2 py-1 text-xs font-bold text-(--ui-primary-text)">ربط الباركود</span>
                    </div>
                    <div class="relative" x-effect="if ($wire.linkMissingBarcode) $nextTick(() => $refs.barcodeSearch?.focus({ preventScroll: true }))">
                        <span aria-hidden="true" class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-(--ui-primary-text)">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="10.5" cy="10.5" r="6.5"/><path d="m16 16 4 4"/></svg>
                        </span>
                        <input id="missing-barcode-search" x-ref="barcodeSearch" data-pos-barcode-search type="text" inputmode="search" autocomplete="off" wire:model.live.debounce.250ms="missingBarcodeSearch" maxlength="100" aria-describedby="missing-barcode-search-help" placeholder="اسم الصنف أو رقمه أو باركوده..." x-on:keydown.arrow-down.prevent="$el.closest('[data-pos-missing-barcode-dialog]')?.querySelector('[data-pos-barcode-result]')?.focus()" class="h-12 w-full rounded-lg border border-(--ui-border) bg-(--ui-surface) pr-10 pl-12 text-sm font-semibold text-(--ui-text) shadow-sm outline-none transition placeholder:text-(--ui-text-muted) focus:border-(--ui-primary) focus:ring-2 focus:ring-(--ui-primary)/30">
                        @if ($missingBarcodeSearch !== '')
                            <button type="button" wire:click="$set('missingBarcodeSearch', '')" aria-label="مسح بحث الأصناف" class="absolute inset-y-1 left-1 flex w-10 items-center justify-center rounded-lg text-xl text-(--ui-text-muted) transition hover:bg-(--ui-surface-sunken) hover:text-(--ui-text-secondary)">×</button>
                        @endif
                    </div>
                    <p id="missing-barcode-search-help" class="mt-2 text-xs leading-5 text-(--ui-text-muted)">اختر الصنف من النتائج لإضافة الباركود إليه.</p>
                    <div wire:loading wire:target="missingBarcodeSearch,attachMissingBarcode" role="status" class="mt-2 text-xs font-bold text-(--ui-primary-text)">جارٍ تنفيذ الطلب...</div>
                    <div data-pos-barcode-results class="mt-3 max-h-52 space-y-2 overflow-y-auto">
                        @forelse ($missingBarcodeProducts as $product)
                            <button data-pos-barcode-result data-search-option type="button" wire:click="attachMissingBarcode({{ $product->id }})" wire:loading.attr="disabled" wire:target="attachMissingBarcode" x-on:keydown.arrow-down.prevent="$el.nextElementSibling?.matches('[data-pos-barcode-result]') ? $el.nextElementSibling.focus() : $el.closest('[data-pos-missing-barcode-dialog]')?.querySelector('[data-pos-barcode-search]')?.focus()" x-on:keydown.arrow-up.prevent="$el.previousElementSibling?.matches('[data-pos-barcode-result]') ? $el.previousElementSibling.focus() : $el.closest('[data-pos-missing-barcode-dialog]')?.querySelector('[data-pos-barcode-search]')?.focus()" class="group flex w-full items-center justify-between gap-3 rounded-lg border border-(--ui-border) bg-(--ui-surface) p-3 text-right shadow-sm transition hover:border-(--ui-primary)/30 hover:bg-(--ui-primary-soft) focus-visible:outline-2 focus-visible:outline-(--ui-primary) disabled:cursor-wait disabled:opacity-50" wire:key="missing-barcode-product-{{ $product->id }}">
                                @php $resultStock = $product->branchProducts->first(); @endphp
                                <span class="min-w-0">
                                    <span class="block break-words text-sm font-bold leading-6 text-(--ui-text)">{{ $product->name }}</span>
                                    <span data-pos-barcode-result-details class="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-xs text-(--ui-text-muted)">
                                        <span>رقم الصنف: <b class="font-mono font-medium text-(--ui-text-secondary)">{{ $product->product_number ?: $product->id }}</b></span>
                                        <span>السعر: <b class="font-mono font-bold text-(--ui-success-text)">{{ $resultStock ? number_format((float) $resultStock->retail_price, 2) : '—' }}</b></span>
                                        <span>الكمية المتبقية: <b class="font-mono font-bold {{ $resultStock && (float) $resultStock->stock_quantity <= 0 ? 'text-(--ui-danger-text)' : 'text-(--ui-text-secondary)' }}">{{ $resultStock ? number_format((float) $resultStock->stock_quantity, 2) : '—' }}</b></span>
                                    </span>
                                </span>
                                <span class="shrink-0 rounded-lg bg-(--ui-primary-soft) px-3 py-2 text-xs font-bold text-(--ui-primary-text) group-hover:bg-(--ui-primary-hover) group-hover:text-white">ربط</span>
                            </button>
                        @empty
                            <div class="rounded-lg border border-dashed border-(--ui-border) bg-(--ui-surface) px-3 py-5 text-center text-sm leading-6 text-(--ui-text-muted)">{{ trim($missingBarcodeSearch) === '' ? 'ابدأ بكتابة اسم الصنف أو رقمه للبحث.' : 'لا توجد أصناف مطابقة. جرّب اسمًا أو رقمًا آخر.' }}</div>
                        @endforelse
                    </div>
                </div>
            @endif
            <div class="mt-5 grid grid-cols-3 gap-2">
                @if (auth()->user()?->can('products.create') && auth()->user()?->can('products.view') && mb_strlen($missingBarcode) <= 100)
                    <button type="button" data-pos-dialog-action wire:click="createProductFromMissingBarcode" class="rounded-lg bg-(--ui-success) px-3 py-3 text-center text-sm font-bold text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ui-success)">نعم</button>
                @else
                    <button type="button" disabled title="تحتاج صلاحية إضافة وعرض الأصناف" class="rounded-lg bg-(--ui-surface-sunken) px-3 py-3 text-sm text-(--ui-text-muted)">نعم</button>
                @endif
                @can('products.barcode.manage')
                    <button type="button" data-pos-dialog-action wire:click="chooseExistingProductForBarcode" class="rounded-lg bg-(--ui-primary) px-3 py-3 text-sm font-bold text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ui-primary)">لا</button>
                @else
                    <button type="button" disabled title="تحتاج صلاحية إدارة الباركود" class="rounded-lg bg-(--ui-surface-sunken) px-3 py-3 text-sm text-(--ui-text-muted)">لا</button>
                @endcan
                <button type="button" data-pos-dialog-action wire:click="cancelMissingBarcode" class="rounded-lg border border-(--ui-border-strong) px-3 py-3 text-sm font-bold text-(--ui-text-secondary) focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ui-border-strong)">إلغاء</button>
            </div>
            <p class="mt-3 text-xs text-(--ui-text-muted)">إضافة الصنف تفتح هنا داخل نقطة البيع مع الاحتفاظ بالفاتورة الحالية.</p>
        </section>
    </div>
@endif
