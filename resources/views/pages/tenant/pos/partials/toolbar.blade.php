<div x-data="{ mobileToolsOpen: false }" x-bind:data-expanded="mobileToolsOpen" class="pos-toolbar min-w-0 shrink-0 overflow-visible rounded-lg border border-(--ui-border)/80 bg-(--ui-surface) p-2.5 shadow-[0_4px_20px_rgba(15,23,42,0.06)]">

    <div class="pos-mobile-tools flex items-center justify-between gap-2" dir="rtl">
        <h2 data-pos-mobile-invoice-title class="flex min-w-0 items-center gap-2 text-base font-black {{ $isReturnMode ? 'text-(--ui-danger-text)' : 'text-(--ui-text)' }}">
            <flux:icon.document-text class="size-6 shrink-0 {{ $isReturnMode ? 'text-(--ui-danger-text)' : 'text-(--ui-primary-text)' }}" />
            <span class="truncate">
                @if ($currentInvoiceId)
                    فاتورة #{{ $this->receipt['invoice_no'] ?? $currentInvoiceId }}
                @elseif ($isReturnMode)
                    فاتورة مرتجع جديدة
                @else
                    فاتورة بيع جديدة
                @endif
            </span>
        </h2>
        <button type="button" x-on:click="mobileToolsOpen = !mobileToolsOpen" x-bind:aria-expanded="mobileToolsOpen" aria-controls="pos-toolbar-tools-{{ $this->getId() }}" class="flex min-h-10 shrink-0 items-center gap-1.5 rounded-lg border border-(--ui-border) bg-(--ui-surface) px-3 text-xs font-bold text-(--ui-text-secondary) shadow-sm">
            <flux:icon.cog-6-tooth class="size-4" />
            <span>أدوات الفاتورة</span>
            <flux:icon.chevron-down class="size-4 transition" x-bind:class="mobileToolsOpen && 'rotate-180'" />
        </button>
    </div>
    <div data-pos-toolbar-content id="pos-toolbar-tools-{{ $this->getId() }}">
    {{-- =========================================================
         الشريط الرئيسي
    ========================================================== --}}
    <div class="pos-toolbar-actions flex flex-wrap items-center gap-2">

        {{-- الفرع --}}
        @if (!Auth::user()->branch_id && !Auth::user()->isTenantOwner() && !Auth::user()->isSaaSAdmin())

            <div class="flex items-center gap-2 rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) px-2.5 py-1.5">

                <span class="text-xs font-black text-(--ui-text-muted)">
                    الفرع
                </span>

                <select
                    wire:model.live="selectedBranchId"
                    class="rounded-lg border border-(--ui-border) bg-(--ui-surface) px-2.5 py-1.5 text-xs font-bold text-(--ui-text-secondary) shadow-sm outline-none transition focus:border-(--ui-primary) focus:ring-2 focus:ring-(--ui-primary)/30"
                >
                    <option value="">اختر الفرع</option>

                    @foreach ($branches as $branch)
                        <option value="{{ $branch->id }}">
                            {{ $branch->name }}
                        </option>
                    @endforeach
                </select>

            </div>

        @endif


        {{-- =====================================================
             البحث
        ====================================================== --}}
        <form
            wire:submit.prevent="searchInvoice"
            class="flex min-w-[230px] flex-1 items-center gap-1.5"
        >

            <div class="relative flex-1">

                <input
                    wire:model="searchInvoiceQuery"
                    data-pos-invoice-search
                    type="text"
                    placeholder="ابحث برقم الفاتورة أو ID..."
                    class="h-[42px] w-full rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) px-3 text-xs font-bold text-(--ui-text-secondary) placeholder:text-(--ui-text-muted) outline-none transition focus:border-(--ui-primary) focus:bg-(--ui-surface) focus:ring-2 focus:ring-(--ui-primary)/30"
                >

            </div>

            <button
                type="submit"
                class="flex h-[42px] items-center justify-center gap-1.5 rounded-lg bg-(--ui-primary) px-4 text-xs font-black text-white shadow-sm transition hover:bg-(--ui-primary-hover) active:scale-[0.98]"
            >
                <span>بحث</span>
                <span class="text-sm">⌕</span>
            </button>

        </form>


        {{-- =====================================================
             السابق / التالي
        ====================================================== --}}
        <div class="flex items-center gap-1.5">

            <button
                type="button"
                wire:click="previousInvoice"
                wire:loading.attr="disabled" wire:target="previousInvoice,nextInvoice"
                wire:loading.class="border-(--ui-primary)/30! bg-(--ui-primary-soft)! text-(--ui-primary-text)!"
                class="flex h-[42px] w-[6.5rem] shrink-0 items-center justify-center gap-1 rounded-lg border border-(--ui-border) bg-(--ui-surface) px-3 text-xs font-black text-(--ui-text-secondary) shadow-sm transition hover:border-(--ui-primary)/30 hover:bg-(--ui-primary-soft) hover:text-(--ui-primary-text) active:scale-[0.98]"
            >
                <span class="text-sm" wire:loading.remove wire:target="previousInvoice">←</span>
                <span wire:loading wire:target="previousInvoice" data-pos-nav-spinner aria-hidden="true" class="size-4 shrink-0 animate-spin rounded-full border-2 border-(--ui-primary)/30 border-t-(--ui-primary) motion-reduce:animate-none"></span>
                <span>السابقة</span>
            </button>

            <button
                type="button"
                wire:click="nextInvoice"
                @disabled(!$currentInvoiceId)
                wire:loading.attr="disabled" wire:target="previousInvoice,nextInvoice"
                wire:loading.class="border-(--ui-primary)/30! bg-(--ui-primary-soft)! text-(--ui-primary-text)!"
                class="flex h-[42px] w-[6.5rem] shrink-0 items-center justify-center gap-1 rounded-lg border border-(--ui-border) bg-(--ui-surface) px-3 text-xs font-black text-(--ui-text-secondary) shadow-sm transition hover:border-(--ui-primary)/30 hover:bg-(--ui-primary-soft) hover:text-(--ui-primary-text) disabled:cursor-not-allowed disabled:opacity-35 active:scale-[0.98]"
            >
                <span>التالية</span>
                <span class="text-sm" wire:loading.remove wire:target="nextInvoice">→</span>
                <span wire:loading wire:target="nextInvoice" data-pos-nav-spinner aria-hidden="true" class="size-4 shrink-0 animate-spin rounded-full border-2 border-(--ui-primary)/30 border-t-(--ui-primary) motion-reduce:animate-none"></span>
            </button>

        </div>


        @can('pos.sale.checkout')
            <button type="button" wire:click="startGiftSelection"
                @disabled($this->invoiceIsLocked() || $isReturnMode)
                class="flex h-[42px] items-center gap-2 rounded-lg border border-(--ui-accent)/30 bg-(--ui-accent-soft) px-4 text-xs font-black text-(--ui-accent-text) transition hover:border-(--ui-accent) disabled:opacity-50">
                <flux:icon.gift class="size-4" aria-hidden="true" /> إضافة هدية
            </button>
        @endcan

        @php
            $canDeleteInvoice = auth()->user()?->can('sales_invoices.delete') ?? false;
            $deletesReturn = $currentInvoiceId && $isReturnMode;
            $deleteInvoiceHint = !$canDeleteInvoice
                ? 'تحتاج صلاحية حذف فاتورة مبيعات'
                : (!$currentInvoiceId ? 'اختر فاتورة محفوظة من البحث أو زر السابقة' : ($deletesReturn ? 'حذف المرتجع وسحب كمياته من المخزون' : 'حذف الفاتورة وإعادة كمياتها للمخزون'));
        @endphp
        <button type="button" data-pos-delete-invoice wire:click="deleteInvoice"
            @disabled(!$canDeleteInvoice || !$currentInvoiceId)
            title="{{ $deleteInvoiceHint }}"
            wire:confirm="{{ $deletesReturn ? 'هل تريد حذف هذا المرتجع؟ ستُسحب كمياته من المخزون ويُلغى المبلغ المصروف أو المخصوم من حساب الزبون.' : 'هل تريد حذف هذه الفاتورة وإعادة كمياتها للمخزون؟' }}"
            wire:loading.attr="disabled" wire:target="deleteInvoice"
            class="flex h-[42px] w-[8.5rem] shrink-0 flex-col items-center justify-center gap-0.5 whitespace-nowrap rounded-lg bg-(--ui-danger) px-2 text-xs leading-tight font-black text-white transition hover:bg-(--ui-danger-hover) disabled:cursor-not-allowed disabled:opacity-50">
            <span>{{ $deletesReturn ? 'حذف المرتجع' : 'حذف الفاتورة' }}</span>
            @if (!$canDeleteInvoice || !$currentInvoiceId)
                <span class="text-[0.65rem] font-medium">{{ !$canDeleteInvoice ? 'بدون صلاحية الحذف' : 'اختر فاتورة محفوظة' }}</span>
            @endif
        </button>

        <a href="{{ route('tenant.deleted-invoices', ['kind' => 'pos']) }}" wire:navigate data-deleted-invoices-link title="استرجاع أو نسخ فاتورة محذوفة"
            class="flex h-[42px] items-center gap-1.5 rounded-lg border border-(--ui-border) bg-(--ui-surface) px-3 text-xs font-black text-(--ui-text-secondary) shadow-sm transition hover:border-(--ui-danger)/30 hover:bg-(--ui-danger-soft) hover:text-(--ui-danger-text)">
            <flux:icon.trash class="size-4" aria-hidden="true" /> المحذوفات
        </a>

        {{-- =====================================================
             فاتورة جديدة
        ====================================================== --}}
        <button
            wire:click="clearCart"
            class="flex h-[42px] items-center gap-2 rounded-lg bg-(--ui-success) px-4 text-xs font-black text-white transition hover:bg-(--ui-success-hover) active:scale-[0.98]"
        >
            <span class="flex h-5 w-5 items-center justify-center rounded-full bg-black/15 text-base">
                +
            </span>

            <span>
                فاتورة جديدة
            </span>
        </button>


        {{-- =====================================================
             الشيفت
        ====================================================== --}}
        @if ($this->activeShift())

            @can('accounting.voucher.create')
                <button wire:click="openExpenseModal" type="button" class="flex h-[42px] items-center gap-2 rounded-lg bg-(--ui-danger) px-4 text-xs font-black text-white shadow-sm transition hover:bg-(--ui-danger-hover)">
                    <flux:icon.minus-circle class="size-4" aria-hidden="true" />
                    <span>مصروف من الصندوق</span>
                </button>
            @endcan

            <button
                wire:click="prepareCloseShift"
                class="flex h-[42px] items-center gap-2 rounded-lg bg-wp-navy px-4 text-xs font-black text-white transition hover:bg-wp-navy-soft active:scale-[0.98]"
            >
                <span class="text-sm">🔒</span>

                <span>
                    إغلاق الشيفت
                </span>
            </button>

        @else

            <button
                wire:click="triggerOpenShiftModal"
                class="flex h-[42px] items-center gap-2 rounded-lg bg-(--ui-success) px-4 text-xs font-black text-white transition hover:bg-(--ui-success-hover) active:scale-[0.98]"
            >
                <span class="text-sm">🔓</span>

                <span>
                    فتح الشيفت
                </span>
            </button>

        @endif

        <div
            x-data="{ browserOnline: navigator.onLine }"
            x-on:online.window="browserOnline = true"
            x-on:offline.window="browserOnline = false"
            class="flex h-[42px] items-center gap-2 rounded-lg border px-3 text-xs font-black"
            :class="browserOnline ? 'border-(--ui-success)/30 bg-(--ui-success-soft) text-(--ui-success-text)' : 'border-(--ui-warning)/30 bg-(--ui-warning-soft) text-(--ui-warning-text)'"
            role="status"
            aria-live="polite"
        >
            <span class="inline-block h-2.5 w-2.5 rounded-full" :class="browserOnline ? 'bg-(--ui-success)' : 'bg-(--ui-warning)'"></span>
            <strong x-show="browserOnline">أونلاين / Online</strong>
            <strong x-show="!browserOnline">أوفلاين / Offline</strong>
        </div>

        {{-- =====================================================
             المرتجع
        ====================================================== --}}
        <button
            wire:click="toggleReturnMode"
            class="flex h-[42px] w-[8.5rem] shrink-0 items-center justify-center gap-2 whitespace-nowrap rounded-lg border px-3 text-xs font-black shadow-sm transition active:scale-[0.98]
                {{
                    $isReturnMode
                        ? 'border-(--ui-danger) bg-(--ui-danger) text-white hover:bg-(--ui-danger-hover)'
                        : 'border-(--ui-border) bg-(--ui-surface) text-(--ui-text-secondary) hover:border-(--ui-danger)/30 hover:bg-(--ui-danger-soft) hover:text-(--ui-danger-text)'
                }}"
        >
            <span class="text-sm">↩</span>

            <span>
                {{ $isReturnMode ? 'المرتجع مفعّل' : 'مرتجع' }}
            </span>
        </button>


        {{-- =====================================================
             التكلفة
        ====================================================== --}}
        <button
            wire:click="openCostModal"
            @disabled(empty($cart))
            class="flex h-[42px] items-center gap-2 rounded-lg border border-(--ui-primary)/30 bg-(--ui-primary-soft) px-4 text-xs font-black text-(--ui-primary-text) shadow-sm transition hover:border-(--ui-primary)/30 hover:bg-(--ui-primary-soft) hover:text-(--ui-primary-text) disabled:cursor-not-allowed disabled:opacity-35 active:scale-[0.98]"
        >
            <span class="text-sm">◇</span>

            <span>
                التكلفة
            </span>
        </button>


        {{-- =====================================================
             تعليق
        ====================================================== --}}
        <button
            wire:click="holdInvoice"
            aria-keyshortcuts="F2"
            @disabled(empty($cart) || $currentInvoiceId)
            class="flex h-[42px] items-center gap-2 rounded-lg border border-(--ui-warning)/40 bg-(--ui-warning-soft) px-4 text-xs font-black text-(--ui-warning-text) transition hover:border-(--ui-warning) disabled:cursor-not-allowed disabled:opacity-35 active:scale-[0.98]"
        >

            <flux:icon.pause class="size-4" aria-hidden="true" />

            <span>
                تعليق
            </span>

            <kbd class="rounded-md bg-(--ui-warning)/20 px-1.5 py-0.5 text-xs font-black text-(--ui-warning-text)">
                F2
            </kbd>

        </button>


        {{-- =====================================================
             الفواتير المعلقة
        ====================================================== --}}
        <button
            wire:click="$set('showHeldModal', true)"
            aria-keyshortcuts="F1"
            class="relative flex h-[42px] items-center gap-2 rounded-lg bg-wp-navy px-4 text-xs font-black text-white transition hover:bg-wp-navy-soft active:scale-[0.98]"
        >

            <span>
                معلقة
            </span>

            <kbd class="rounded-md bg-black/30 px-1.5 py-0.5 text-xs font-black text-white">
                F1
            </kbd>

            @if (count($heldInvoices))

                <span
                    class="absolute -right-1.5 -top-1.5 flex h-5 min-w-5 items-center justify-center rounded-full border-2 border-(--ui-surface) bg-(--ui-danger) px-1 text-xs font-black text-white shadow-sm"
                >
                    {{ count($heldInvoices) }}
                </span>

            @endif

        </button>


        {{-- =====================================================
             الأصناف
        ====================================================== --}}
        <button
            wire:click="$set('showProductsModal', true)"
            class="flex h-[42px] items-center gap-2 rounded-lg bg-(--ui-primary) px-4 text-xs font-black text-white transition hover:bg-(--ui-primary-hover) active:scale-[0.98]"
        >

            <flux:icon.cube class="size-4" aria-hidden="true" />

            <span>
                الأصناف
            </span>

            <kbd class="rounded-md bg-black/20 px-1.5 py-0.5 text-xs font-black text-white">
                F10
            </kbd>

        </button>

    </div>


    {{-- =========================================================
         شريط معلومات الفاتورة
    ========================================================== --}}
    <div data-pos-invoice-info class="mt-2.5 flex flex-wrap items-center gap-2 border-t border-(--ui-border) pt-2.5">

        {{-- حالة الفاتورة --}}
        <span
            title="{{ $currentInvoiceId ? 'اضغط تعديل لتغيير الفاتورة؛ الطباعة والنسخ متاحان مباشرة.' : '' }}"
            class="flex items-center gap-1.5 rounded-lg border px-3 py-1.5 text-xs font-black
                {{
                    $currentInvoiceId
                        ? 'border-(--ui-warning)/30 bg-(--ui-warning-soft) text-(--ui-warning-text)'
                        : 'border-(--ui-success)/30 bg-(--ui-success-soft) text-(--ui-success-text)'
                }}"
        >

            <span class="h-1.5 w-1.5 rounded-full
                {{
                    $currentInvoiceId
                        ? 'bg-(--ui-warning)'
                        : 'bg-(--ui-success)'
                }}"
            ></span>

            {{
                $currentInvoiceId
                    ? 'عرض فاتورة محفوظة — للقراءة فقط'
                    : 'فاتورة جديدة جاهزة'
            }}

        </span>


        {{-- التاريخ --}}
        <span class="flex items-center gap-1.5 rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) px-3 py-1.5 text-xs font-bold text-(--ui-text-secondary)">
            <span>📅</span>
            <span>{{ $this->invoiceDate }}</span>
        </span>


        {{-- المستخدم --}}
        <span class="flex items-center gap-1.5 rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) px-3 py-1.5 text-xs font-bold text-(--ui-text-secondary)">
            <span>👤</span>
            <span>{{ $this->invoiceCreator }}</span>
        </span>

        {{-- الجهاز الذي أُنشئت منه الفاتورة المفتوحة --}}
        @if ($this->invoiceDevice)
            <span data-created-device class="flex items-center gap-1.5 rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) px-3 py-1.5 text-xs font-bold text-(--ui-text-secondary)">
                <span>📱</span>
                <span>{{ $this->invoiceDevice }}</span>
            </span>
        @endif


        {{-- حالة الشيفت --}}
        @if ($this->activeShift())

            <span class="flex items-center gap-1.5 rounded-lg border border-(--ui-success)/30 bg-(--ui-success-soft) px-3 py-1.5 text-xs font-black text-(--ui-success-text)">

                <span class="h-2 w-2 rounded-full bg-(--ui-success) shadow-[0_0_0_3px_rgba(16,185,129,0.12)]"></span>

                <span>
                    شيفت #{{ $this->activeShift()->id }} مفتوح
                </span>

            </span>

        @else

            <span class="flex items-center gap-1.5 rounded-lg border border-(--ui-danger)/30 bg-(--ui-danger-soft) px-3 py-1.5 text-xs font-black text-(--ui-danger-text)">

                <span class="h-2 w-2 rounded-full bg-(--ui-danger)"></span>

                <span>
                    لا يوجد شيفت مفتوح
                </span>

            </span>

        @endif

        {{-- السابقة / التالية على الموبايل، حيث تختفي أدوات الشريط --}}
        <div data-pos-mobile-invoice-nav class="flex w-full items-center gap-2 lg:hidden">
            <button type="button" wire:click="previousInvoice" wire:loading.attr="disabled" wire:target="previousInvoice,nextInvoice"
                class="flex min-h-10 flex-1 items-center justify-center gap-1.5 rounded-lg border border-(--ui-border) bg-(--ui-surface) px-3 text-sm font-black text-(--ui-text-secondary) shadow-sm transition active:scale-[0.98] active:bg-(--ui-primary-soft)">
                <flux:icon.arrow-right class="size-4" aria-hidden="true" wire:loading.remove wire:target="previousInvoice" />
                <span wire:loading wire:target="previousInvoice" data-pos-nav-spinner aria-hidden="true" class="size-4 shrink-0 animate-spin rounded-full border-2 border-(--ui-primary)/30 border-t-(--ui-primary) motion-reduce:animate-none"></span>
                <span>السابقة</span>
            </button>
            <button type="button" wire:click="nextInvoice" wire:loading.attr="disabled" wire:target="previousInvoice,nextInvoice" @disabled(! $currentInvoiceId)
                class="flex min-h-10 flex-1 items-center justify-center gap-1.5 rounded-lg border border-(--ui-border) bg-(--ui-surface) px-3 text-sm font-black text-(--ui-text-secondary) shadow-sm transition active:scale-[0.98] active:bg-(--ui-primary-soft) disabled:cursor-not-allowed disabled:opacity-40">
                <span>التالية</span>
                <flux:icon.arrow-left class="size-4" aria-hidden="true" wire:loading.remove wire:target="nextInvoice" />
                <span wire:loading wire:target="nextInvoice" data-pos-nav-spinner aria-hidden="true" class="size-4 shrink-0 animate-spin rounded-full border-2 border-(--ui-primary)/30 border-t-(--ui-primary) motion-reduce:animate-none"></span>
            </button>
        </div>


        {{-- وضع المرتجع --}}
        @if ($isReturnMode)

            <span class="flex items-center gap-1.5 rounded-lg border border-(--ui-danger)/30 bg-(--ui-danger-soft) px-3 py-1.5 text-xs font-black text-(--ui-danger-text)">
                <span class="text-sm">↩</span>
                <span>مرتجع نقدي — أضف الأصناف ثم احفظ لصرف المبلغ</span>
            </span>

        @endif

        @include('pages.tenant.pos.partials.connection-status')
        <button data-pos-notes-button type="button" x-on:click="notesOpen = true" class="rounded-lg border border-(--ui-border) bg-(--ui-surface) px-3 py-2 text-xs font-bold text-(--ui-text-secondary)">📝 ملاحظات {{ filled($notes) ? '•' : '' }}</button>
        @if ($currentInvoiceId)
            <span class="text-xs font-bold text-(--ui-text-muted)">فاتورة #{{ $this->receipt['invoice_no'] ?? $currentInvoiceId }}</span>
        @endif
        @include('pages.tenant.pos.partials.invoice-actions')

    </div>

    </div>
</div>

<template x-teleport="body">
    <div x-cloak x-show="notesOpen" x-effect="if (notesOpen) $nextTick(() => $refs.notesInput?.focus())" x-on:keydown.escape.window="if (notesOpen) notesOpen = false" class="fixed inset-0 z-[100] flex items-center justify-center bg-(--ui-overlay) p-4" role="dialog" aria-modal="true" aria-label="ملاحظات الفاتورة" dir="rtl">
        <section x-on:click.outside="notesOpen = false" class="w-full max-w-lg rounded-lg bg-(--ui-surface) p-4 shadow-xl">
            <div class="mb-3 flex items-center justify-between">
                <label for="pos-notes-{{ $this->getId() }}" class="font-bold text-(--ui-text)">ملاحظات الفاتورة</label>
                <button type="button" x-on:click="notesOpen = false" aria-label="إغلاق الملاحظات" class="flex size-11 items-center justify-center rounded-lg bg-(--ui-surface-sunken)"><flux:icon.x-mark class="size-5" aria-hidden="true" /></button>
            </div>
            <textarea x-ref="notesInput" id="pos-notes-{{ $this->getId() }}" data-pos-notes-input wire:model="notes" @disabled($this->invoiceIsLocked()) rows="4" placeholder="ملاحظة الفاتورة..." class="w-full rounded-lg border border-(--ui-border) p-3 text-base text-(--ui-text) focus:border-(--ui-primary)"></textarea>
            <button type="button" x-on:click="notesOpen = false" class="mt-3 rounded-lg bg-(--ui-primary) px-5 py-2 text-sm font-bold text-white">تم</button>
        </section>
    </div>
</template>
