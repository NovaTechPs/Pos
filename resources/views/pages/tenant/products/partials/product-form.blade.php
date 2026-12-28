{{-- The product form: the page itself for a new product, a window when editing or inside the POS. --}}
@php
    $onPage = ! $posEmbedded && ! $showList;
@endphp
{{-- Two columns on laptops so the whole form fits without scrolling. --}}
<form
    wire:submit.prevent="save"
    x-on:keydown.enter="if ($event.target.matches('textarea')) return; $event.preventDefault(); if (!$event.target.matches('input, select')) return; const fields = Array.from($el.querySelectorAll('input:not([type=hidden]):not([disabled]), select:not([disabled])')).filter(field => field.getClientRects().length > 0); const index = fields.indexOf($event.target); if (index >= 0) fields[index + 1]?.focus()"
    x-on:keydown.window.f3.prevent.stop="if ($wire.showModal) { $wire.save() }"
    @if ($onPage)
        x-init="$nextTick(() => { if (window.matchMedia('(pointer: fine)').matches) $el.querySelector('[data-product-name] input')?.focus() })"
        x-on:product-form-ready.window="$nextTick(() => $el.querySelector('[data-product-name] input')?.focus())"
    @endif
    class="flex {{ $onPage ? '' : 'max-h-[88vh]' }} flex-col"
    data-product-form
>

    {{-- Header --}}

    <div class="flex items-center gap-2 border-b border-(--ui-border) pb-3 {{ $onPage ? '' : 'pe-8' }}">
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

                        <div data-product-name>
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
                        data-taken-barcodes-url="{{ route('tenant.product.taken-barcodes', absolute: false) }}"
                        x-data="productBarcodeFields($wire)"
                        x-on:product-barcode-focus.window="focusBarcode($event.detail.index)"
                        x-on:keydown="onKey($event)">

                        <div class="mb-1 flex items-center justify-between gap-2">
                            <span class="text-xs font-semibold text-(--ui-text-secondary)">الباركودات</span>
                            <flux:button type="button" size="xs" variant="subtle" icon="plus" wire:click="addBarcodeField">
                                إضافة باركود
                            </flux:button>
                        </div>

                        {{-- Not role="alert": livewire-flash-notices.js would hide it and show a toast once. --}}
                        <div wire:ignore role="status" aria-live="assertive" data-product-barcode-warnings>
                            <p x-cloak x-show="warnings().length > 0" x-text="warnings().join('\n')"
                                class="mb-1.5 whitespace-pre-line rounded-lg border border-(--ui-danger-text) px-2 py-1.5 text-xs font-semibold text-(--ui-danger-text)"></p>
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

        @unless ($onPage)
        <flux:button type="button" variant="ghost" wire:click="closeModal">
            إلغاء
        </flux:button>
        @endunless

        <flux:button type="submit" variant="primary" data-wp-save wire:loading.attr="disabled" wire:target="save">
            <span wire:loading.remove wire:target="save">{{ $isEditing ? 'حفظ التعديلات' : 'حفظ المنتج' }}</span>
            <span wire:loading wire:target="save">جاري الحفظ...</span>
        </flux:button>

    </div>

</form>
