@php
    $isPayment = $mode === 'payment';

    $accent = 'blue';

    $voucherLabel = $isPayment ? 'سند صرف' : 'سند قبض';
    $partyLabel = $isPayment ? 'المورد / الجهة' : 'الزبون / الجهة';

    $selectedParty = $selectedParty ?? null;
    $partyResults = $partyResults ?? collect();

    $formId = $isPayment
        ? 'payment-voucher-form'
        : 'receipt-voucher-form';

    $partyInputId = $isPayment
        ? 'payment-party-search'
        : 'receipt-party-search';

    $partyOptionsId = $isPayment
        ? 'payment-party-options'
        : 'receipt-party-options';

    $balanceLabel = $isPayment
        ? 'رصيد المورد الحالي'
        : 'رصيد الزبون الحالي';

    // Only payment vouchers can be an expense (a payment to no account).
    $isExpense = $isPayment && ($isExpense ?? false);
    $voucherLabel = $isExpense ? 'سند مصروف' : $voucherLabel;

    $balanceAfterLabel = $isPayment
        ? 'الرصيد بعد سند الصرف'
        : 'الرصيد بعد سند القبض';
@endphp

@if($showForm)

    <div
        x-data="{ open: @entangle('showForm') }"
        x-cloak
        data-voucher-form
        class="fixed inset-0 z-[90] flex items-center justify-center p-3 sm:p-4"
    >

        {{-- Backdrop --}}
        <div
            class="absolute inset-0 bg-slate-950/50 backdrop-blur-sm"
            x-show="open"
            x-transition.opacity
            wire:click="$set('showForm', false)"
        ></div>

        {{-- Drawer --}}
        <div
            class="relative flex max-h-full w-full max-w-3xl flex-col overflow-hidden rounded-[28px] border border-slate-200 bg-white shadow-2xl"
            data-voucher-compact
            x-show="open"
            x-transition:enter="transform transition ease-out duration-200"
            x-transition:enter-start="scale-95 opacity-0"
            x-transition:enter-end="scale-100 opacity-100"
            x-transition:leave="transform transition ease-in duration-150"
            x-transition:leave-start="scale-100 opacity-100"
            x-transition:leave-end="scale-95 opacity-0"
        >

            {{-- Header --}}
            <div class="shrink-0 border-b border-slate-200 bg-white px-5 py-3 sm:px-6">
                <div class="flex items-start justify-between gap-4">

                    <div>
                        <div class="flex items-center gap-3">

                            <div
                                class="
                                    flex h-11 w-11 items-center justify-center rounded-xl
                                    {{ $isPayment
                                        ? 'bg-indigo-50 text-indigo-600'
                                        : 'bg-emerald-50 text-emerald-600' }}
                                "
                            >
                                @if($isPayment)

                                    <svg
                                        class="h-5 w-5"
                                        viewBox="0 0 24 24"
                                        fill="none"
                                        stroke="currentColor"
                                        stroke-width="1.8"
                                    >
                                        <path
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                            d="M12 6v12m-4-8h8m-9.5 8.5L18 7"
                                        />
                                    </svg>

                                @else

                                    <svg
                                        class="h-5 w-5"
                                        viewBox="0 0 24 24"
                                        fill="none"
                                        stroke="currentColor"
                                        stroke-width="1.8"
                                    >
                                        <path
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                            d="M12 18V6m4 8H8m9.5-8.5L6 17"
                                        />
                                    </svg>

                                @endif
                            </div>

                            <div>
                                <h2 class="text-lg font-black text-slate-950">
                                    {{ $paymentId ? 'تعديل ' : 'إنشاء ' }}{{ $voucherLabel }}
                                </h2>

                                @if (!$paymentId)
                                <p class="mt-0.5 text-xs text-slate-500">
                                    {{ $isPayment
                                        ? 'سجّل دفعة للمورد أو الجهة مع تحديث الرصيد تلقائياً.'
                                        : 'سجّل قبضاً من الزبون أو الجهة مع تحديث الرصيد تلقائياً.' }}
                                </p>
                                @endif
                            </div>

                        </div>
                    </div>

                    <button
                        type="button"
                        wire:click="$set('showForm', false)"
                        class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-slate-200 text-slate-500 transition hover:bg-slate-100 hover:text-slate-900"
                        aria-label="إغلاق"
                    >
                        <svg
                            class="h-5 w-5"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="1.8"
                        >
                            <path
                                stroke-linecap="round"
                                stroke-linejoin="round"
                                d="M6 6l12 12M18 6L6 18"
                            />
                        </svg>
                    </button>

                </div>
            </div>

            {{-- Archive: browse saved vouchers like the invoice archive --}}
            <div data-voucher-archive class="flex shrink-0 flex-wrap items-center gap-2 border-b border-slate-200 bg-slate-50 px-5 py-2 sm:px-6">
                <div class="inline-flex h-9 overflow-hidden rounded-lg border border-slate-300 bg-white shadow-sm">
                    <button type="button" wire:click="previousVoucher" wire:loading.attr="disabled" wire:target="previousVoucher,nextVoucher" title="السند السابق" class="inline-flex items-center gap-1 px-3 text-sm font-bold text-slate-700 transition hover:bg-slate-50">
                        <flux:icon.chevron-right class="size-4" /> السابق
                    </button>
                    <button type="button" wire:click="nextVoucher" wire:loading.attr="disabled" wire:target="previousVoucher,nextVoucher" @disabled(! $paymentId) title="السند التالي" class="inline-flex items-center gap-1 border-r border-slate-300 px-3 text-sm font-bold text-slate-700 transition hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-40">
                        التالي <flux:icon.chevron-left class="size-4" />
                    </button>
                </div>
                <form wire:submit="searchVoucherArchive" class="flex min-w-0 flex-1 items-center gap-1.5">
                    <input type="text" id="voucher-archive-search" data-voucher-archive-search wire:model="voucherArchiveSearch" maxlength="100" inputmode="search" autocomplete="off" aria-label="بحث في السندات السابقة" placeholder="رقم السند أو اسم الحساب أو الهاتف… (فارغ = كل السندات)" x-on:keydown.f7.window.prevent="$el.focus(); $el.select()" class="h-9 min-w-0 flex-1 rounded-lg border border-slate-300 bg-white px-3 text-sm outline-none focus:border-blue-400 focus:ring-2 focus:ring-blue-100" />
                    <button type="submit" class="inline-flex h-9 items-center gap-1 rounded-lg border border-slate-300 bg-white px-3 text-sm font-bold text-slate-700 shadow-sm hover:bg-slate-50">
                        <flux:icon.magnifying-glass class="size-4" /> استعلام <kbd class="rounded border border-slate-300 bg-slate-50 px-1 font-mono text-[10px] text-slate-500">F7</kbd>
                    </button>
                </form>
                @if ($paymentId && $voucherLocked)
                    <button type="button" data-voucher-unlock wire:click="unlockVoucher" class="inline-flex h-9 items-center gap-1 rounded-lg border border-amber-300 bg-amber-50 px-3 text-sm font-bold text-amber-800 shadow-sm hover:bg-amber-100">
                        <flux:icon.pencil-square class="size-4" /> تعديل
                    </button>
                @endif
                @if ($paymentId)
                    <button type="button" wire:click="print({{ $paymentId }})" class="inline-flex h-9 items-center gap-1 rounded-lg border border-slate-300 bg-white px-3 text-sm font-bold text-slate-700 shadow-sm hover:bg-slate-50">
                        <flux:icon.printer class="size-4" /> طباعة
                    </button>
                    @can($isPayment ? 'accounting.voucher.delete' : 'accounting.receipt.delete')
                        <button type="button" data-voucher-header-delete wire:click="confirmDelete({{ $paymentId }})" class="inline-flex h-9 items-center gap-1 rounded-lg border border-rose-300 bg-rose-50 px-3 text-sm font-bold text-rose-700 shadow-sm hover:bg-rose-100">
                            <flux:icon.trash class="size-4" /> حذف
                        </button>
                    @endcan
                    <button type="button" wire:click="openCreate" class="inline-flex h-9 items-center gap-1 rounded-lg border border-slate-300 bg-white px-3 text-sm font-bold text-slate-700 shadow-sm hover:bg-slate-50">
                        <flux:icon.plus-circle class="size-4 text-blue-600" /> جديد
                    </button>
                @endif
            </div>

            {{-- Body --}}
            <div class="min-h-0 flex-1 overflow-y-auto">

                <form
                    wire:submit="{{ $saveMethod }}"
                    id="{{ $formId }}"
                    @if ($voucherLocked && $paymentId) inert data-voucher-locked @endif
                    class="space-y-2 p-3 sm:px-4"
                >

                    @if ($isPayment && empty($purchaseId) && (! $paymentId || ! $voucherLocked))
                    <div data-voucher-mode data-payment-kind class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-blue-100 bg-blue-50/70 px-3 py-1.5">
                        <div class="flex items-center gap-3">
                            <span class="inline-flex size-7 items-center justify-center rounded-lg bg-blue-600 text-white"><flux:icon name="document-text" class="size-4" /></span>
                            <div>
                                <p class="text-sm font-black text-slate-900">نوع السند <span class="text-rose-500">*</span></p>
                                <p class="text-xs text-slate-500">{{ $isExpense ? 'مصروف تشغيلي لا يمس رصيد أي حساب.' : 'دفعة تخصم من رصيد المورد أو الجهة.' }}</p>
                            </div>
                        </div>
                        <div class="inline-flex overflow-hidden rounded-lg border border-blue-200 bg-white text-sm font-black" role="group" aria-label="نوع سند الصرف">
                            <button type="button" wire:click="setExpenseMode(false)" aria-pressed="{{ $isExpense ? 'false' : 'true' }}" class="px-4 py-1.5 {{ $isExpense ? 'text-slate-600 hover:bg-blue-50' : 'bg-blue-600 text-white' }}">دفعة لمورد / جهة</button>
                            <button type="button" data-expense-mode wire:click="setExpenseMode(true)" aria-pressed="{{ $isExpense ? 'true' : 'false' }}" class="border-r border-blue-200 px-4 py-1.5 {{ $isExpense ? 'bg-rose-600 text-white' : 'text-slate-600 hover:bg-rose-50' }}">مصروف</button>
                        </div>
                    </div>
                    @elseif (!$paymentId)
                    <div data-voucher-mode class="flex items-center justify-between gap-3 rounded-xl border border-blue-100 bg-blue-50/70 px-3 py-1.5">
                        <div class="flex items-center gap-3">
                            <span class="inline-flex size-7 items-center justify-center rounded-lg bg-blue-600 text-white"><flux:icon name="document-text" class="size-4" /></span>
                            <div>
                                <p class="text-sm font-black text-slate-900">نوع السند <span class="text-rose-500">*</span></p>
                                <p class="text-xs text-slate-500">{{ $voucherLabel }} مستقل {{ $paymentId ? 'قيد التعديل' : 'جاهز للحفظ' }}</p>
                            </div>
                        </div>
                        <span class="inline-flex items-center justify-center rounded-lg bg-blue-600 px-4 py-1.5 text-sm font-black text-white">{{ $voucherLabel }}</span>
                    </div>
                    @endif

                    {{-- Voucher number / date --}}
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">

                        <div>
                            <label class="mb-1 block text-sm font-black text-slate-800">
                                رقم السند
                            </label>

                            <input
                                type="text"
                                wire:model="voucherNumber"
                                readonly
                                class="h-11 w-full rounded-xl border border-slate-200 bg-slate-50 px-4 text-base font-bold text-slate-700 outline-none"
                            />

                            @error('voucherNumber')
                                <p class="mt-1.5 text-xs text-rose-600">
                                    {{ $message }}
                                </p>
                            @enderror
                        </div>

                        <div>
                            <label class="mb-1 block text-sm font-black text-slate-800">
                                التاريخ <span class="text-rose-500">*</span>
                            </label>

                            <input
                                type="date"
                                wire:model="paymentDate"
                                class="h-11 w-full rounded-xl border border-slate-200 bg-white px-4 text-base font-semibold text-slate-700 outline-none transition focus:border-{{ $accent }}-500 focus:ring-4 focus:ring-{{ $accent }}-100"
                            />

                            @error('paymentDate')
                                <p class="mt-1.5 text-xs text-rose-600">
                                    {{ $message }}
                                </p>
                            @enderror
                        </div>

                    </div>

                    @if ($isExpense)
                    {{-- Expense type: an expense pays no account --}}
                    <div data-expense-category>
                        <label for="voucher-expense-category" class="mb-1 block text-sm font-black text-slate-800">
                            نوع المصروف <span class="text-rose-500">*</span>
                        </label>
                        <select id="voucher-expense-category" wire:model="expenseCategory" class="h-11 w-full rounded-xl border border-slate-200 bg-white px-4 text-base font-semibold text-slate-700 outline-none transition focus:border-rose-500 focus:ring-4 focus:ring-rose-100">
                            <option value="">اختر نوع المصروف…</option>
                            @foreach (\App\Models\Payment::EXPENSE_CATEGORIES as $category)
                                <option value="{{ $category }}">{{ $category }}</option>
                            @endforeach
                        </select>
                        @error('expenseCategory')
                            <p class="mt-1.5 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                        <p class="mt-1.5 text-xs leading-5 text-slate-500">
                            يظهر في تقرير «المصروفات التشغيلية» ويُخصم من الربح. لا يُخصم من صندوق الوردية؛ للمصروف من درج الكاشير استخدم «مصروف من الصندوق» في نقطة البيع.
                        </p>
                    </div>
                    @else
                    {{-- Party --}}
                    <div>

                        <label class="mb-2 block text-sm font-semibold text-slate-700">
                            {{ $partyLabel }}
                            <span class="text-rose-500">*</span>
                        </label>

                        @if($selectedParty)

                            {{-- Selected party --}}
                            <div class="overflow-hidden rounded-2xl border border-{{ $accent }}-200 bg-{{ $accent }}-50/60">

                                <div class="flex items-start justify-between gap-3 px-4 py-2.5">

                                    <div class="flex min-w-0 items-center gap-3">

                                        <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-white text-{{ $accent }}-600 shadow-sm">
                                            <svg
                                                class="h-5 w-5"
                                                viewBox="0 0 24 24"
                                                fill="none"
                                                stroke="currentColor"
                                                stroke-width="1.8"
                                            >
                                                <path
                                                    stroke-linecap="round"
                                                    stroke-linejoin="round"
                                                    d="M16 20v-1.5a4.5 4.5 0 00-9 0V20m4.5-9a3.5 3.5 0 100-7 3.5 3.5 0 000 7zm5.5-1.5a3 3 0 012.5 2.96V14m-1.5-7a3 3 0 11-1 5.83"
                                                />
                                            </svg>
                                        </div>

                                        <div class="min-w-0">

                                            <p class="truncate text-sm font-bold text-slate-900">
                                                {{ $selectedParty->name }}
                                            </p>

                                            <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-slate-500">

                                                @if($selectedParty->phone)
                                                    <span>
                                                        {{ $selectedParty->phone }}
                                                    </span>
                                                @endif

                                                @if($selectedParty->tax_number)
                                                    <span>
                                                        الرقم الضريبي:
                                                        {{ $selectedParty->tax_number }}
                                                    </span>
                                                @endif

                                            </div>

                                        </div>
                                    </div>

                                    <button
                                        type="button"
                                        wire:click="clearParty"
                                        class="shrink-0 rounded-lg bg-white px-3 py-2 text-xs font-semibold text-slate-600 shadow-sm ring-1 ring-slate-200 hover:bg-slate-50"
                                    >
                                        تغيير
                                    </button>

                                </div>

                                <div class="grid grid-cols-2 border-t border-{{ $accent }}-100 bg-white/70">

                                    <div class="p-3">

                                        <p class="text-[11px] font-medium text-slate-500">
                                            {{ $balanceLabel }}
                                        </p>

                                        <p class="mt-1 text-sm font-bold text-slate-900">
                                            {{ number_format((float) $selectedParty->current_balance, 2) }}
                                        </p>

                                    </div>

                                    <div class="border-s-{{ $accent }}-100 border-s p-3">

                                        <p class="text-[11px] font-medium text-slate-500">
                                            {{ $balanceAfterLabel }}
                                        </p>

                                        <p class="mt-1 text-sm font-bold text-{{ $accent }}-600">
                                            {{ number_format(
                                                (float) $selectedParty->current_balance
                                                - ($isPayment ? $selectedParty->purchaseBalanceDirection() : $selectedParty->saleBalanceDirection()) * (float) ($amount ?: 0),
                                                2
                                            ) }}
                                        </p>

                                    </div>

                                </div>
                            </div>

                        @else

                            {{-- Party dropdown --}}
                            <div
                                class="relative"
                                x-data="{
                                    open: false,
                                    activeIndex: 0,

                                    get items() {
                                        return this.$refs.partyList
                                            ? this.$refs.partyList.querySelectorAll('[data-party-option]')
                                            : [];
                                    },

                                    get count() {
                                        return this.items.length;
                                    },

                                    openList() {
                                        this.open = true;
                                        this.activeIndex = 0;

                                        this.$nextTick(() => {
                                            const input = this.$refs.partySearchInput;

                                            if (input && document.activeElement !== input) {
                                                input.focus();
                                            }

                                            this.scrollActiveIntoView();
                                        });
                                    },

                                    closeList() {
                                        this.open = false;
                                        this.activeIndex = 0;
                                    },

                                    moveDown() {
                                        if (!this.open) {
                                            this.openList();
                                            return;
                                        }

                                        if (!this.count) {
                                            return;
                                        }

                                        this.activeIndex =
                                            this.activeIndex >= this.count - 1
                                                ? 0
                                                : this.activeIndex + 1;

                                        this.scrollActiveIntoView();
                                    },

                                    moveUp() {
                                        if (!this.open) {
                                            this.openList();
                                            return;
                                        }

                                        if (!this.count) {
                                            return;
                                        }

                                        this.activeIndex =
                                            this.activeIndex <= 0
                                                ? this.count - 1
                                                : this.activeIndex - 1;

                                        this.scrollActiveIntoView();
                                    },

                                    goFirst() {
                                        if (!this.open) {
                                            this.openList();
                                            return;
                                        }

                                        if (!this.count) {
                                            return;
                                        }

                                        this.activeIndex = 0;
                                        this.scrollActiveIntoView();
                                    },

                                    goLast() {
                                        if (!this.open) {
                                            this.openList();
                                            return;
                                        }

                                        if (!this.count) {
                                            return;
                                        }

                                        this.activeIndex = this.count - 1;
                                        this.scrollActiveIntoView();
                                    },

                                    chooseCurrent() {
                                        if (!this.open || !this.count) {
                                            return;
                                        }

                                        const item = this.items[this.activeIndex];

                                        if (item) {
                                            item.click();
                                        }
                                    },

                                    scrollActiveIntoView() {
                                        this.$nextTick(() => {
                                            const item = this.items[this.activeIndex];

                                            if (item) {
                                                item.scrollIntoView({
                                                    block: 'nearest',
                                                    behavior: 'smooth'
                                                });
                                            }
                                        });
                                    }
                                }"
                                x-on:click.outside="closeList()"
                            >

                                {{-- Trigger --}}
                                <button
                                    type="button"
                                    x-on:click="openList()"
                                    x-on:keydown.arrow-down.prevent="openList()"
                                    x-on:keydown.arrow-up.prevent="openList()"
                                    x-on:keydown.enter.prevent="openList()"
                                    x-on:keydown.space.prevent="openList()"
                                    :aria-expanded="open"
                                    aria-haspopup="listbox"
                                    class="flex w-full items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-2 text-start text-sm text-slate-600 outline-none transition hover:border-{{ $accent }}-300 focus:border-{{ $accent }}-500 focus:ring-2 focus:ring-{{ $accent }}-100"
                                >

                                    <span class="flex items-center gap-3">

                                        <span class="flex h-9 w-9 items-center justify-center rounded-lg bg-slate-100 text-slate-500">
                                            <svg
                                                class="h-4 w-4"
                                                viewBox="0 0 24 24"
                                                fill="none"
                                                stroke="currentColor"
                                                stroke-width="1.8"
                                            >
                                                <path
                                                    stroke-linecap="round"
                                                    stroke-linejoin="round"
                                                    d="M16 20v-1.5a4.5 4.5 0 00-9 0V20m4.5-9a3.5 3.5 0 100-7 3.5 3.5 0 000 7zm5.5-1.5a3 3 0 012.5 2.96V14m-1.5-7a3 3 0 11-1 5.83"
                                                />
                                            </svg>
                                        </span>

                                        <span>
                                            اختر {{ $partyLabel }}
                                        </span>

                                    </span>

                                    <svg
                                        class="h-4 w-4 shrink-0 text-slate-400 transition-transform"
                                        :class="{ 'rotate-180': open }"
                                        viewBox="0 0 24 24"
                                        fill="none"
                                        stroke="currentColor"
                                        stroke-width="1.8"
                                    >
                                        <path
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                            d="M6 9l6 6 6-6"
                                        />
                                    </svg>

                                </button>

                                {{-- Dropdown --}}
                                <div
                                    x-show="open"
                                    x-cloak
                                    x-transition.origin.top
                                    class="absolute inset-x-0 top-full z-50 mt-2 overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-2xl"
                                >

                                    {{-- Search --}}
                                    <div class="border-b border-slate-100 bg-slate-50/80 p-3">

                                        <div class="relative">

                                            <div class="pointer-events-none absolute inset-y-0 start-0 flex items-center ps-3">
                                                <svg
                                                    class="h-4 w-4 text-slate-400"
                                                    viewBox="0 0 24 24"
                                                    fill="none"
                                                    stroke="currentColor"
                                                    stroke-width="1.8"
                                                >
                                                    <circle cx="11" cy="11" r="7"/>
                                                    <path
                                                        stroke-linecap="round"
                                                        d="M20 20l-4-4"
                                                    />
                                                </svg>
                                            </div>

                                            <input
                                                x-ref="partySearchInput"
                                                id="{{ $partyInputId }}"
                                                type="text"
                                                role="combobox"
                                                aria-autocomplete="list"
                                                aria-controls="{{ $partyOptionsId }}"
                                                :aria-expanded="open"
                                                wire:model.live.debounce.250ms="partySearch"
                                                x-on:focus="openList()"
                                                x-on:input="activeIndex = 0"
                                                x-on:keydown.arrow-down.prevent.stop="moveDown()"
                                                x-on:keydown.arrow-up.prevent.stop="moveUp()"
                                                x-on:keydown.enter.prevent.stop="chooseCurrent()"
                                                x-on:keydown.escape.prevent.stop="closeList()"
                                                x-on:keydown.home.prevent.stop="goFirst()"
                                                x-on:keydown.end.prevent.stop="goLast()"
                                                placeholder="ابحث بالاسم أو الهاتف أو الرقم الضريبي..."
                                                autocomplete="off"
                                                class="w-full rounded-xl border border-slate-200 bg-white py-3 ps-10 pe-4 text-sm text-slate-800 outline-none transition focus:border-{{ $accent }}-500 focus:ring-2 focus:ring-{{ $accent }}-100"
                                            />

                                        </div>

                                        <div class="mt-2 flex items-center justify-between text-[11px] text-slate-400">
                                            <span>
                                                ↑ ↓ للتنقل
                                            </span>

                                            <span>
                                                Enter للاختيار · Esc للإغلاق
                                            </span>
                                        </div>

                                    </div>

                                    {{-- Results --}}
                                    <div
                                        id="{{ $partyOptionsId }}"
                                        x-ref="partyList"
                                        role="listbox"
                                        class="max-h-72 overflow-y-auto overscroll-contain"
                                    >

                                        @forelse($partyResults as $party)

                                            <button
                                                type="button"
                                                data-party-option
                                                role="option"
                                                :aria-selected="activeIndex === {{ $loop->index }}"
                                                wire:key="{{ $formId }}-party-option-{{ $party->id }}"
                                                x-on:click="await $wire.selectParty({{ $party->id }}); closeList(); $nextTick(() => document.getElementById('{{ $formId }}')?.querySelector('#voucher-amount')?.focus())"
                                                x-on:mouseenter="activeIndex = {{ $loop->index }}"
                                                x-bind:class="activeIndex === {{ $loop->index }}
                                                    ? 'search-result-active border-s-4 border-blue-800'
                                                    : 'border-s-4 border-transparent'"
                                                class="flex w-full items-center gap-3 border-b border-slate-100 px-4 py-3 text-start transition hover:bg-slate-50"
                                            >

                                                <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-slate-100 text-slate-500">
                                                    <svg
                                                        class="h-4 w-4"
                                                        viewBox="0 0 24 24"
                                                        fill="none"
                                                        stroke="currentColor"
                                                        stroke-width="1.8"
                                                    >
                                                        <path
                                                            stroke-linecap="round"
                                                            stroke-linejoin="round"
                                                            d="M16 20v-1.5a4.5 4.5 0 00-9 0V20m4.5-9a3.5 3.5 0 100-7 3.5 3.5 0 000 7zm5.5-1.5a3 3 0 012.5 2.96V14m-1.5-7a3 3 0 11-1 5.83"
                                                        />
                                                    </svg>
                                                </div>

                                                <div class="min-w-0 flex-1">

                                                    <p class="truncate text-sm font-semibold text-slate-800">
                                                        {{ $party->name }}
                                                    </p>

                                                    <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-0.5 text-[11px] text-slate-400">

                                                        @if($party->phone)
                                                            <span>
                                                                {{ $party->phone }}
                                                            </span>
                                                        @endif

                                                        @if($party->tax_number)
                                                            <span>
                                                                {{ $party->tax_number }}
                                                            </span>
                                                        @endif

                                                    </div>

                                                </div>

                                                <div class="shrink-0 text-end">

                                                    <p class="text-[10px] text-slate-400">
                                                        الرصيد
                                                    </p>

                                                    <p class="mt-0.5 text-xs font-bold text-slate-700">
                                                        {{ number_format((float) $party->current_balance, 2) }}
                                                    </p>

                                                </div>

                                            </button>

                                        @empty

                                            <div class="px-5 py-8 text-center">

                                                <div class="mx-auto flex h-11 w-11 items-center justify-center rounded-xl bg-slate-100 text-slate-400">
                                                    <svg
                                                        class="h-5 w-5"
                                                        viewBox="0 0 24 24"
                                                        fill="none"
                                                        stroke="currentColor"
                                                        stroke-width="1.8"
                                                    >
                                                        <circle
                                                            cx="11"
                                                            cy="11"
                                                            r="7"
                                                        />

                                                        <path
                                                            stroke-linecap="round"
                                                            d="M20 20l-4-4"
                                                        />
                                                    </svg>
                                                </div>

                                                @if(trim($partySearch) !== '')

                                                    <p class="mt-3 text-sm font-semibold text-slate-700">
                                                        لا توجد نتائج مطابقة
                                                    </p>

                                                    <p class="mt-1 text-xs text-slate-400">
                                                        جرّب البحث باسم آخر أو رقم هاتف مختلف.
                                                    </p>

                                                @else

                                                    <p class="mt-3 text-sm font-semibold text-slate-700">
                                                        لا يوجد {{ $partyLabel }} متاح
                                                    </p>

                                                    <p class="mt-1 text-xs text-slate-400">
                                                        لا توجد أطراف نشطة من النوع المطلوب.
                                                    </p>

                                                @endif

                                            </div>

                                        @endforelse

                                    </div>
                                </div>
                            </div>

                        @endif

                        @error('payableId')
                            <p class="mt-1.5 text-xs text-rose-600">
                                {{ $message }}
                            </p>
                        @enderror
                        @error('partyId')
                            <p class="mt-1.5 text-xs text-rose-600">
                                {{ $message }}
                            </p>
                        @enderror

                    </div>
                    @endif

                    {{-- Amount / payment method --}}
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">

                        <div>

                            <label for="voucher-amount" class="mb-2 block text-sm font-black text-slate-800">
                                المبلغ
                                <span class="text-rose-500">*</span>
                            </label>

                            <div class="relative">

                                <input
                                    id="voucher-amount"
                                    data-enter-next="[data-voucher-notes]"
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    wire:model.live="amount"
                                    inputmode="decimal"
                                    class="h-11 w-full rounded-xl border border-slate-200 bg-white px-4 text-xl font-black text-slate-900 outline-none transition [appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none focus:border-{{ $accent }}-500 focus:ring-4 focus:ring-{{ $accent }}-100"
                                />

                            </div>

                            @error('amount')
                                <p class="mt-1.5 text-xs text-rose-600">
                                    {{ $message }}
                                </p>
                            @enderror

                        </div>

                        <div>

                            <label class="mb-1 block text-sm font-black text-slate-800">
                                طريقة الدفع
                                <span class="text-rose-500">*</span>
                            </label>

                            <select
                                wire:model="paymentMethod"
                                class="h-11 w-full rounded-xl border border-slate-200 bg-white px-4 text-base font-semibold text-slate-700 outline-none transition focus:border-{{ $accent }}-500 focus:ring-4 focus:ring-{{ $accent }}-100"
                            >
                                <option value="cash">
                                    نقدي
                                </option>

                                <option value="bank_transfer">
                                    تحويل بنكي
                                </option>

                                <option value="card">
                                    بطاقة
                                </option>

                                <option value="cheque">
                                    شيك
                                </option>
                            </select>

                            @error('paymentMethod')
                                <p class="mt-1.5 text-xs text-rose-600">
                                    {{ $message }}
                                </p>
                            @enderror

                        </div>

                    </div>

                    {{-- Notes --}}
                    <div>

                            <label class="mb-1 block text-sm font-black text-slate-800">
                                البيان / السبب
                        </label>

                        <textarea
                            wire:model="notes"
                            data-voucher-notes
                            rows="{{ $paymentId ? 1 : 2 }}"
                            placeholder="أدخل بيان السند أو سبب العملية..."
                            class="w-full resize-none rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm text-slate-700 outline-none transition focus:border-{{ $accent }}-500 focus:ring-4 focus:ring-{{ $accent }}-100"
                        ></textarea>

                        @error('notes')
                            <p class="mt-1.5 text-xs text-rose-600">
                                {{ $message }}
                            </p>
                        @enderror

                    </div>

                </form>
            </div>

            {{-- Footer --}}
            <div class="shrink-0 border-t border-slate-200 bg-slate-50/70 px-5 py-2.5 sm:px-6">

                <div class="flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-end">

                    <button
                        type="button"
                        wire:click="$set('showForm', false)"
                        class="w-full rounded-xl border border-slate-200 bg-white px-5 py-3 text-sm font-bold text-slate-700 transition hover:bg-slate-50 sm:w-auto"
                    >
                        إلغاء
                    </button>

                    @if ($voucherLocked && $paymentId)
                        <span class="text-xs font-bold text-amber-700">السند محفوظ للعرض. اضغط «تعديل» بالأعلى لتغييره.</span>
                    @else
                    @if (!$isPayment && $paymentId)
                        @can('accounting.receipt.delete')
                            <button
                                type="button"
                                data-voucher-delete
                                wire:click="confirmDelete({{ $paymentId }})"
                                wire:loading.attr="disabled"
                                class="w-full rounded-xl bg-rose-600 px-5 py-3 text-sm font-bold text-white transition hover:bg-rose-700 disabled:opacity-60 sm:w-auto"
                            >
                                حذف السند
                            </button>
                        @endcan
                    @endif
                    <button
                        type="submit"
                        form="{{ $formId }}"
                        wire:loading.attr="disabled"
                        wire:target="{{ $saveMethod }}"
                        class="
                            flex w-full items-center justify-center gap-2 rounded-xl px-5 py-3
                            text-sm font-black text-white shadow-lg shadow-blue-600/20 transition
                            disabled:cursor-not-allowed disabled:opacity-60 sm:w-auto
                            bg-blue-600 hover:bg-blue-700
                        "
                    >

                        <span
                            wire:loading.remove
                            wire:target="{{ $saveMethod }}"
                        >
                            {{ $paymentId ? 'حفظ التعديلات' : 'حفظ '.$voucherLabel }}
                        </span>

                        <span
                            wire:loading
                            wire:target="{{ $saveMethod }}"
                            class="flex items-center gap-2"
                        >
                            <svg
                                class="h-4 w-4 animate-spin"
                                viewBox="0 0 24 24"
                                fill="none"
                            >
                                <circle
                                    class="opacity-25"
                                    cx="12"
                                    cy="12"
                                    r="10"
                                    stroke="currentColor"
                                    stroke-width="4"
                                ></circle>

                                <path
                                    class="opacity-75"
                                    fill="currentColor"
                                    d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"
                                ></path>
                            </svg>

                            جارٍ الحفظ...
                        </span>

                    </button>
                    @endif

                </div>
            </div>

        </div>
    </div>

@endif
