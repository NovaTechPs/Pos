<div x-data="{ mobileToolsOpen: false }" x-bind:data-expanded="mobileToolsOpen" class="pos-toolbar min-w-0 shrink-0 overflow-visible rounded-2xl border border-slate-200/80 bg-white p-2.5 shadow-[0_4px_20px_rgba(15,23,42,0.06)]">

    <div class="pos-mobile-tools flex items-center justify-between gap-2" dir="rtl">
        <h2 data-pos-mobile-invoice-title class="flex min-w-0 items-center gap-2 text-base font-black {{ $isReturnMode ? 'text-rose-700' : 'text-slate-900' }}">
            <flux:icon.document-text class="size-6 shrink-0 {{ $isReturnMode ? 'text-rose-600' : 'text-blue-700' }}" />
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
        <button type="button" x-on:click="mobileToolsOpen = !mobileToolsOpen" x-bind:aria-expanded="mobileToolsOpen" aria-controls="pos-toolbar-tools-{{ $this->getId() }}" class="flex min-h-10 shrink-0 items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3 text-xs font-bold text-slate-700 shadow-sm">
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

            <div class="flex items-center gap-2 rounded-xl border border-slate-200 bg-slate-50 px-2.5 py-1.5">

                <span class="text-xs font-black text-slate-500">
                    الفرع
                </span>

                <select
                    wire:model.live="selectedBranchId"
                    class="rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-bold text-slate-700 shadow-sm outline-none transition focus:border-indigo-500 focus:ring-2 focus:ring-indigo-100"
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
                    class="h-[42px] w-full rounded-xl border border-slate-200 bg-slate-50 px-3 text-xs font-bold text-slate-700 placeholder:text-slate-400 outline-none transition focus:border-indigo-400 focus:bg-white focus:ring-2 focus:ring-indigo-100"
                >

            </div>

            <button
                type="submit"
                class="flex h-[42px] items-center justify-center gap-1.5 rounded-xl bg-indigo-600 px-4 text-xs font-black text-white shadow-sm transition hover:bg-indigo-700 hover:shadow-md active:scale-[0.98]"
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
                wire:loading.class="border-indigo-300! bg-indigo-50! text-indigo-700!"
                class="flex h-[42px] w-[6.5rem] shrink-0 items-center justify-center gap-1 rounded-xl border border-slate-200 bg-white px-3 text-xs font-black text-slate-700 shadow-sm transition hover:border-indigo-200 hover:bg-indigo-50 hover:text-indigo-700 active:scale-[0.98]"
            >
                <span class="text-sm" wire:loading.remove wire:target="previousInvoice">←</span>
                <span wire:loading wire:target="previousInvoice" data-pos-nav-spinner aria-hidden="true" class="size-4 shrink-0 animate-spin rounded-full border-2 border-indigo-200 border-t-indigo-600 motion-reduce:animate-none"></span>
                <span>السابقة</span>
            </button>

            <button
                type="button"
                wire:click="nextInvoice"
                @disabled(!$currentInvoiceId)
                wire:loading.attr="disabled" wire:target="previousInvoice,nextInvoice"
                wire:loading.class="border-indigo-300! bg-indigo-50! text-indigo-700!"
                class="flex h-[42px] w-[6.5rem] shrink-0 items-center justify-center gap-1 rounded-xl border border-slate-200 bg-white px-3 text-xs font-black text-slate-700 shadow-sm transition hover:border-indigo-200 hover:bg-indigo-50 hover:text-indigo-700 disabled:cursor-not-allowed disabled:opacity-35 active:scale-[0.98]"
            >
                <span>التالية</span>
                <span class="text-sm" wire:loading.remove wire:target="nextInvoice">→</span>
                <span wire:loading wire:target="nextInvoice" data-pos-nav-spinner aria-hidden="true" class="size-4 shrink-0 animate-spin rounded-full border-2 border-indigo-200 border-t-indigo-600 motion-reduce:animate-none"></span>
            </button>

        </div>


        @can('pos.sale.checkout')
            <button type="button" wire:click="startGiftSelection"
                @disabled($this->invoiceIsLocked() || $isReturnMode)
                class="flex h-[42px] items-center gap-2 rounded-xl bg-fuchsia-600 px-4 text-xs font-black text-white transition hover:bg-fuchsia-700 disabled:opacity-50">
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
            class="flex h-[42px] w-[8.5rem] shrink-0 flex-col items-center justify-center gap-0.5 whitespace-nowrap rounded-xl bg-red-600 px-2 text-xs leading-tight font-black text-white transition hover:bg-red-700 disabled:cursor-not-allowed disabled:opacity-50">
            <span>{{ $deletesReturn ? 'حذف المرتجع' : 'حذف الفاتورة' }}</span>
            @if (!$canDeleteInvoice || !$currentInvoiceId)
                <span class="text-[0.65rem] font-medium">{{ !$canDeleteInvoice ? 'بدون صلاحية الحذف' : 'اختر فاتورة محفوظة' }}</span>
            @endif
        </button>

        <a href="{{ route('tenant.deleted-invoices', ['kind' => 'pos']) }}" wire:navigate data-deleted-invoices-link title="استرجاع أو نسخ فاتورة محذوفة"
            class="flex h-[42px] items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3 text-xs font-black text-slate-700 shadow-sm transition hover:border-rose-200 hover:bg-rose-50 hover:text-rose-700">
            <flux:icon.trash class="size-4" aria-hidden="true" /> المحذوفات
        </a>

        {{-- =====================================================
             فاتورة جديدة
        ====================================================== --}}
        <button
            wire:click="clearCart"
            class="flex h-[42px] items-center gap-2 rounded-xl bg-emerald-600 px-4 text-xs font-black text-white shadow-[0_4px_12px_rgba(16,185,129,0.18)] transition hover:bg-emerald-700 hover:shadow-md active:scale-[0.98]"
        >
            <span class="flex h-5 w-5 items-center justify-center rounded-full bg-white/20 text-base">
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
                <button wire:click="openExpenseModal" type="button" class="flex h-[42px] items-center gap-2 rounded-xl bg-rose-600 px-4 text-xs font-black text-white shadow-sm transition hover:bg-rose-700">
                    <flux:icon.minus-circle class="size-4" aria-hidden="true" />
                    <span>مصروف من الصندوق</span>
                </button>
            @endcan

            <button
                wire:click="prepareCloseShift"
                class="flex h-[42px] items-center gap-2 rounded-xl bg-slate-900 px-4 text-xs font-black text-white shadow-[0_4px_12px_rgba(15,23,42,0.18)] transition hover:bg-slate-800 hover:shadow-md active:scale-[0.98]"
            >
                <span class="text-sm">🔒</span>

                <span>
                    إغلاق الشيفت
                </span>
            </button>

        @else

            <button
                wire:click="triggerOpenShiftModal"
                class="flex h-[42px] items-center gap-2 rounded-xl bg-emerald-600 px-4 text-xs font-black text-white shadow-[0_4px_12px_rgba(16,185,129,0.18)] transition hover:bg-emerald-700 hover:shadow-md active:scale-[0.98]"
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
            class="flex h-[42px] items-center gap-2 rounded-xl border px-3 text-xs font-black"
            :class="browserOnline ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-amber-300 bg-amber-50 text-amber-800'"
            role="status"
            aria-live="polite"
        >
            <span class="inline-block h-2.5 w-2.5 rounded-full" :class="browserOnline ? 'bg-emerald-500' : 'bg-amber-500'"></span>
            <strong x-show="browserOnline">أونلاين / Online</strong>
            <strong x-show="!browserOnline">أوفلاين / Offline</strong>
        </div>

        {{-- =====================================================
             المرتجع
        ====================================================== --}}
        <button
            wire:click="toggleReturnMode"
            class="flex h-[42px] w-[8.5rem] shrink-0 items-center justify-center gap-2 whitespace-nowrap rounded-xl border px-3 text-xs font-black shadow-sm transition active:scale-[0.98]
                {{
                    $isReturnMode
                        ? 'border-rose-500 bg-rose-600 text-white shadow-[0_4px_12px_rgba(244,63,94,0.18)] hover:bg-rose-700'
                        : 'border-slate-200 bg-white text-slate-700 hover:border-rose-200 hover:bg-rose-50 hover:text-rose-700'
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
            class="flex h-[42px] items-center gap-2 rounded-xl border border-indigo-200 bg-indigo-50 px-4 text-xs font-black text-indigo-700 shadow-sm transition hover:border-indigo-300 hover:bg-indigo-100 hover:text-indigo-800 disabled:cursor-not-allowed disabled:opacity-35 active:scale-[0.98]"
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
            class="flex h-[42px] items-center gap-2 rounded-xl border border-amber-300 bg-amber-300 px-4 text-xs font-black text-slate-900 shadow-[0_4px_12px_rgba(245,158,11,0.12)] transition hover:border-amber-400 hover:bg-amber-400 disabled:cursor-not-allowed disabled:opacity-35 active:scale-[0.98]"
        >

            <flux:icon.pause class="size-4" aria-hidden="true" />

            <span>
                تعليق
            </span>

            <kbd class="rounded-md bg-amber-700 px-1.5 py-0.5 text-xs font-black text-white shadow-sm">
                F2
            </kbd>

        </button>


        {{-- =====================================================
             الفواتير المعلقة
        ====================================================== --}}
        <button
            wire:click="$set('showHeldModal', true)"
            aria-keyshortcuts="F1"
            class="relative flex h-[42px] items-center gap-2 rounded-xl bg-slate-800 px-4 text-xs font-black text-white shadow-[0_4px_12px_rgba(15,23,42,0.15)] transition hover:bg-slate-900 active:scale-[0.98]"
        >

            <span>
                معلقة
            </span>

            <kbd class="rounded-md bg-slate-950 px-1.5 py-0.5 text-xs font-black text-white">
                F1
            </kbd>

            @if (count($heldInvoices))

                <span
                    class="absolute -right-1.5 -top-1.5 flex h-5 min-w-5 items-center justify-center rounded-full border-2 border-white bg-rose-500 px-1 text-xs font-black text-white shadow-sm"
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
            class="flex h-[42px] items-center gap-2 rounded-xl bg-indigo-600 px-4 text-xs font-black text-white shadow-[0_4px_12px_rgba(79,70,229,0.18)] transition hover:bg-indigo-700 hover:shadow-md active:scale-[0.98]"
        >

            <flux:icon.cube class="size-4" aria-hidden="true" />

            <span>
                الأصناف
            </span>

            <kbd class="rounded-md bg-indigo-800 px-1.5 py-0.5 text-xs font-black text-white">
                F10
            </kbd>

        </button>

    </div>


    {{-- =========================================================
         شريط معلومات الفاتورة
    ========================================================== --}}
    <div data-pos-invoice-info class="mt-2.5 flex flex-wrap items-center gap-2 border-t border-slate-100 pt-2.5">

        {{-- حالة الفاتورة --}}
        <span
            title="{{ $currentInvoiceId ? 'اضغط تعديل لتغيير الفاتورة؛ الطباعة والنسخ متاحان مباشرة.' : '' }}"
            class="flex items-center gap-1.5 rounded-xl border px-3 py-1.5 text-xs font-black
                {{
                    $currentInvoiceId
                        ? 'border-amber-200 bg-amber-50 text-amber-700'
                        : 'border-emerald-200 bg-emerald-50 text-emerald-700'
                }}"
        >

            <span class="h-1.5 w-1.5 rounded-full
                {{
                    $currentInvoiceId
                        ? 'bg-amber-500'
                        : 'bg-emerald-500'
                }}"
            ></span>

            {{
                $currentInvoiceId
                    ? 'عرض فاتورة محفوظة — للقراءة فقط'
                    : 'فاتورة جديدة جاهزة'
            }}

        </span>


        {{-- التاريخ --}}
        <span class="flex items-center gap-1.5 rounded-xl border border-slate-200 bg-slate-50 px-3 py-1.5 text-xs font-bold text-slate-600">
            <span>📅</span>
            <span>{{ $this->invoiceDate }}</span>
        </span>


        {{-- المستخدم --}}
        <span class="flex items-center gap-1.5 rounded-xl border border-slate-200 bg-slate-50 px-3 py-1.5 text-xs font-bold text-slate-600">
            <span>👤</span>
            <span>{{ $this->invoiceCreator }}</span>
        </span>

        {{-- الجهاز الذي أُنشئت منه الفاتورة المفتوحة --}}
        @if ($this->invoiceDevice)
            <span data-created-device class="flex items-center gap-1.5 rounded-xl border border-slate-200 bg-slate-50 px-3 py-1.5 text-xs font-bold text-slate-600">
                <span>📱</span>
                <span>{{ $this->invoiceDevice }}</span>
            </span>
        @endif


        {{-- حالة الشيفت --}}
        @if ($this->activeShift())

            <span class="flex items-center gap-1.5 rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-xs font-black text-emerald-700">

                <span class="h-2 w-2 rounded-full bg-emerald-500 shadow-[0_0_0_3px_rgba(16,185,129,0.12)]"></span>

                <span>
                    شيفت #{{ $this->activeShift()->id }} مفتوح
                </span>

            </span>

        @else

            <span class="flex items-center gap-1.5 rounded-xl border border-rose-200 bg-rose-50 px-3 py-1.5 text-xs font-black text-rose-700">

                <span class="h-2 w-2 rounded-full bg-rose-500"></span>

                <span>
                    لا يوجد شيفت مفتوح
                </span>

            </span>

        @endif

        {{-- السابقة / التالية على الموبايل، حيث تختفي أدوات الشريط --}}
        <div data-pos-mobile-invoice-nav class="flex w-full items-center gap-2 lg:hidden">
            <button type="button" wire:click="previousInvoice" wire:loading.attr="disabled" wire:target="previousInvoice,nextInvoice"
                class="flex min-h-10 flex-1 items-center justify-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3 text-sm font-black text-slate-700 shadow-sm transition active:scale-[0.98] active:bg-indigo-50">
                <flux:icon.arrow-right class="size-4" aria-hidden="true" wire:loading.remove wire:target="previousInvoice" />
                <span wire:loading wire:target="previousInvoice" data-pos-nav-spinner aria-hidden="true" class="size-4 shrink-0 animate-spin rounded-full border-2 border-indigo-200 border-t-indigo-600 motion-reduce:animate-none"></span>
                <span>السابقة</span>
            </button>
            <button type="button" wire:click="nextInvoice" wire:loading.attr="disabled" wire:target="previousInvoice,nextInvoice" @disabled(! $currentInvoiceId)
                class="flex min-h-10 flex-1 items-center justify-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3 text-sm font-black text-slate-700 shadow-sm transition active:scale-[0.98] active:bg-indigo-50 disabled:cursor-not-allowed disabled:opacity-40">
                <span>التالية</span>
                <flux:icon.arrow-left class="size-4" aria-hidden="true" wire:loading.remove wire:target="nextInvoice" />
                <span wire:loading wire:target="nextInvoice" data-pos-nav-spinner aria-hidden="true" class="size-4 shrink-0 animate-spin rounded-full border-2 border-indigo-200 border-t-indigo-600 motion-reduce:animate-none"></span>
            </button>
        </div>


        {{-- وضع المرتجع --}}
        @if ($isReturnMode)

            <span class="flex items-center gap-1.5 rounded-xl border border-rose-200 bg-rose-50 px-3 py-1.5 text-xs font-black text-rose-700">
                <span class="text-sm">↩</span>
                <span>مرتجع نقدي — أضف الأصناف ثم احفظ لصرف المبلغ</span>
            </span>

        @endif

        @include('pages.tenant.pos.partials.connection-status')
        <button data-pos-notes-button type="button" x-on:click="notesOpen = true" class="rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-bold text-slate-700">📝 ملاحظات {{ filled($notes) ? '•' : '' }}</button>
        @if ($currentInvoiceId)
            <span class="text-xs font-bold text-slate-500">فاتورة #{{ $this->receipt['invoice_no'] ?? $currentInvoiceId }}</span>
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
