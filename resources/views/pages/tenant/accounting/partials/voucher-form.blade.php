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

    {{-- Like a sales invoice, the voucher is the page itself (not a window over the list). --}}
    <div
        data-voucher-form
        class="mx-auto w-full max-w-3xl p-3 sm:p-4 lg:py-6"
    >

        <div
            class="relative flex w-full flex-col overflow-hidden rounded-lg border border-wp-border bg-(--ui-surface) shadow-sm"
            data-voucher-compact
        >

            {{-- Header --}}
            <div class="shrink-0 border-b border-wp-border bg-(--ui-surface) px-5 py-3 sm:px-6">
                <div class="flex items-start justify-between gap-4">

                    <div>
                        <div class="flex items-center gap-3">

                            <div
                                class="
                                    flex h-11 w-11 items-center justify-center rounded-xl
                                    {{ $isPayment
                                        ? 'bg-wp-danger-soft text-wp-danger'
                                        : 'bg-wp-success-soft text-wp-success-strong' }}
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
                                <h2 class="text-lg font-bold text-wp-text">
                                    {{ $paymentId ? 'تعديل ' : 'إنشاء ' }}{{ $voucherLabel }}
                                </h2>

                                @if (!$paymentId)
                                <p class="mt-0.5 text-xs text-(--ui-text-muted)">
                                    {{ $isPayment
                                        ? 'سجّل دفعة للمورد أو الجهة مع تحديث الرصيد تلقائياً.'
                                        : 'سجّل قبضاً من الزبون أو الجهة مع تحديث الرصيد تلقائياً.' }}
                                </p>
                                @endif
                            </div>

                        </div>
                    </div>

                </div>
            </div>

            {{-- Archive: browse saved vouchers like the invoice archive --}}
            <div data-voucher-archive class="flex shrink-0 flex-wrap items-center gap-2 border-b border-wp-border bg-wp-surface-alt px-5 py-2 sm:px-6">
                <div class="inline-flex overflow-hidden rounded-md border border-wp-border-strong bg-(--ui-surface)">
                    <button type="button" wire:click="previousVoucher" wire:loading.attr="disabled" wire:target="previousVoucher,nextVoucher" title="السند السابق" class="wp-btn rounded-none border-0 text-wp-text hover:bg-wp-primary-soft hover:text-wp-primary">
                        <flux:icon.chevron-right class="size-4" /> السابق
                    </button>
                    <button type="button" wire:click="nextVoucher" wire:loading.attr="disabled" wire:target="previousVoucher,nextVoucher" @disabled(! $paymentId) title="السند التالي" class="wp-btn rounded-none border-0 border-r border-wp-border-strong text-wp-text hover:bg-wp-primary-soft hover:text-wp-primary">
                        التالي <flux:icon.chevron-left class="size-4" />
                    </button>
                </div>
                <form wire:submit="searchVoucherArchive" class="flex min-w-0 flex-1 items-center gap-1.5 max-sm:basis-full">
                    <input type="text" id="voucher-archive-search" data-voucher-archive-search wire:model="voucherArchiveSearch" maxlength="100" inputmode="search" autocomplete="off" aria-label="بحث في السندات السابقة" placeholder="رقم السند أو اسم الحساب أو الهاتف… (فارغ = كل السندات)" x-on:keydown.f7.window.prevent="$el.focus(); $el.select()" class="h-9 min-w-0 flex-1 rounded-lg border border-(--ui-border-strong) bg-(--ui-surface) px-3 text-sm outline-none focus:border-(--ui-primary) focus:ring-2 focus:ring-(--ui-primary)/30" />
                    <button type="submit" aria-keyshortcuts="F7" class="wp-btn wp-btn-secondary">
                        <flux:icon.magnifying-glass class="size-4" /> استعلام <kbd class="wp-kbd">F7</kbd>
                    </button>
                </form>
                @if ($paymentId && $voucherLocked)
                    <button type="button" data-voucher-unlock wire:click="unlockVoucher" class="wp-btn wp-btn-warning-soft">
                        <flux:icon.pencil-square class="size-4" /> تعديل
                    </button>
                @endif
                @if ($paymentId)
                    <button type="button" wire:click="print({{ $paymentId }})" class="wp-btn wp-btn-secondary">
                        <flux:icon.printer class="size-4" /> طباعة
                    </button>
                    @can($isPayment ? 'accounting.voucher.delete' : 'accounting.receipt.delete')
                        <button type="button" data-voucher-header-delete wire:click="confirmDelete({{ $paymentId }})" class="wp-btn wp-btn-danger-soft">
                            <flux:icon.trash class="size-4" /> حذف
                        </button>
                    @endcan
                    <button type="button" wire:click="openCreate" class="wp-btn wp-btn-secondary">
                        <flux:icon.plus-circle class="size-4 text-wp-primary" /> جديد
                    </button>
                @endif
            </div>

            {{-- Body --}}
            <div class="min-h-0 flex-1 overflow-y-auto">

                <form
                    wire:submit="{{ $saveMethod }}"
                    id="{{ $formId }}"
                    wire:key="{{ $formId }}-{{ $paymentId ?: 'new' }}-{{ $voucherLocked && $paymentId ? 'locked' : 'open' }}"
                    @if ($voucherLocked && $paymentId) inert data-voucher-locked @endif
                    class="space-y-2 p-3 sm:px-4"
                >

                    @if ($isPayment && empty($purchaseId) && (! $paymentId || ! $voucherLocked))
                    <div data-voucher-mode data-payment-kind class="flex flex-wrap items-center justify-between gap-3 rounded-md border border-(--ui-primary)/30 bg-wp-primary-soft px-3 py-1.5">
                        <div class="flex items-center gap-3">
                            <span class="inline-flex size-7 items-center justify-center rounded-md bg-wp-primary text-white"><flux:icon name="document-text" class="size-4" /></span>
                            <div>
                                <p class="text-sm font-black text-(--ui-text)">نوع السند <span class="text-(--ui-danger-text)">*</span></p>
                                <p class="text-xs text-(--ui-text-muted)">{{ $isExpense ? 'مصروف تشغيلي لا يمس رصيد أي حساب.' : 'دفعة تخصم من رصيد المورد أو الجهة.' }}</p>
                            </div>
                        </div>
                        <div class="inline-flex overflow-hidden rounded-md border border-wp-border-strong bg-(--ui-surface) text-sm font-bold" role="group" aria-label="نوع سند الصرف">
                            <button type="button" wire:click="setExpenseMode(false)" aria-pressed="{{ $isExpense ? 'false' : 'true' }}" class="px-4 py-1.5 {{ $isExpense ? 'text-wp-text-muted hover:bg-wp-primary-soft' : 'bg-wp-primary text-white' }}">دفعة لمورد / جهة</button>
                            <button type="button" data-expense-mode wire:click="setExpenseMode(true)" aria-pressed="{{ $isExpense ? 'true' : 'false' }}" class="border-r border-wp-border-strong px-4 py-1.5 {{ $isExpense ? 'bg-wp-danger text-white' : 'text-wp-text-muted hover:bg-wp-danger-soft' }}">مصروف</button>
                        </div>
                    </div>
                    @elseif (!$paymentId)
                    <div data-voucher-mode class="flex items-center justify-between gap-3 rounded-md border border-(--ui-primary)/30 bg-wp-primary-soft px-3 py-1.5">
                        <div class="flex items-center gap-3">
                            <span class="inline-flex size-7 items-center justify-center rounded-md bg-wp-primary text-white"><flux:icon name="document-text" class="size-4" /></span>
                            <div>
                                <p class="text-sm font-black text-(--ui-text)">نوع السند <span class="text-(--ui-danger-text)">*</span></p>
                                <p class="text-xs text-(--ui-text-muted)">{{ $voucherLabel }} مستقل {{ $paymentId ? 'قيد التعديل' : 'جاهز للحفظ' }}</p>
                            </div>
                        </div>
                        <span class="wp-badge wp-badge-primary px-3 py-1 text-sm">{{ $voucherLabel }}</span>
                    </div>
                    @endif

                    {{-- Voucher number / date --}}
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">

                        <div>
                            <label class="wp-label mb-1 block text-sm">
                                رقم السند
                            </label>

                            <input
                                type="text"
                                wire:model="voucherNumber"
                                readonly
                                class="wp-input bg-wp-surface-alt font-mono text-sm font-bold"
                            />

                            @error('voucherNumber')
                                <p class="mt-1.5 text-xs text-(--ui-danger-text)">
                                    {{ $message }}
                                </p>
                            @enderror
                        </div>

                        <div>
                            <label class="wp-label mb-1 block text-sm">
                                التاريخ <span class="text-(--ui-danger-text)">*</span>
                            </label>

                            <input
                                type="date"
                                wire:model="paymentDate"
                                class="wp-input text-sm font-semibold"
                            />

                            @error('paymentDate')
                                <p class="mt-1.5 text-xs text-(--ui-danger-text)">
                                    {{ $message }}
                                </p>
                            @enderror
                        </div>

                    </div>

                    @if ($isExpense)
                    {{-- Expense type: an expense pays no account --}}
                    <div data-expense-category>
                        <label for="voucher-expense-category" class="wp-label mb-1 block text-sm">
                            نوع المصروف <span class="text-(--ui-danger-text)">*</span>
                        </label>
                        <div
                            class="relative"
                            data-expense-category-search
                            x-data="{
                                open: false,
                                typed: false,
                                query: $wire.expenseCategory || '',
                                activeName: '',

                                normalize(text) {
                                    return (text || '').toLowerCase().replace(/[\u064B-\u065F\u0640]/g, '').replace(/[أإآ]/g, 'ا').replace(/ة/g, 'ه').replace(/ى/g, 'ي').trim();
                                },

                                get names() {
                                    const all = JSON.parse(this.$root.dataset.names);
                                    const words = this.typed ? this.normalize(this.query).split(/\s+/).filter(Boolean) : [];

                                    return all.filter(name => words.every(word => this.normalize(name).includes(word)));
                                },

                                openList() {
                                    if (this.open) {
                                        return;
                                    }

                                    this.open = true;
                                    this.typed = false;
                                    this.activeName = $wire.expenseCategory || this.names[0];
                                    this.$refs.categoryInput.select();
                                    this.scrollActiveIntoView();
                                },

                                closeList() {
                                    this.open = false;
                                    this.typed = false;
                                    this.query = $wire.expenseCategory || '';
                                },

                                search() {
                                    this.open = true;
                                    this.typed = true;
                                    this.activeName = this.names[0] || '';
                                },

                                move(step) {
                                    if (! this.open) {
                                        this.openList();
                                        return;
                                    }

                                    const names = this.names;

                                    if (names.length) {
                                        this.activeName = names[(names.indexOf(this.activeName) + step + names.length) % names.length];
                                        this.scrollActiveIntoView();
                                    }
                                },

                                choose(name) {
                                    if (! name) {
                                        return;
                                    }

                                    $wire.expenseCategory = name;
                                    this.closeList();
                                    document.getElementById('voucher-amount')?.focus();
                                },

                                scrollActiveIntoView() {
                                    this.$nextTick(() => this.$refs.categoryList.querySelector('[aria-selected=true]')?.scrollIntoView({ block: 'nearest' }));
                                }
                            }"
                            data-names="{{ json_encode(\App\Models\Payment::EXPENSE_CATEGORIES, JSON_UNESCAPED_UNICODE) }}"
                            x-effect="if (! open) { query = $wire.expenseCategory || '' }"
                            x-on:click.outside="closeList()"
                        >
                            <input
                                x-ref="categoryInput"
                                id="voucher-expense-category"
                                type="text"
                                role="combobox"
                                aria-autocomplete="list"
                                aria-controls="voucher-expense-category-options"
                                :aria-expanded="open"
                                x-model="query"
                                x-on:focus="openList()"
                                x-on:click="openList()"
                                x-on:input="search()"
                                x-on:keydown.arrow-down.prevent="move(1)"
                                x-on:keydown.arrow-up.prevent="move(-1)"
                                x-on:keydown.enter.prevent.stop="open ? choose(activeName) : openList()"
                                x-on:keydown.escape="if (open) { $event.preventDefault(); $event.stopPropagation(); closeList() }"
                                x-on:keydown.tab="closeList()"
                                placeholder="ابحث أو اختر نوع المصروف…"
                                autocomplete="off"
                                class="wp-input pe-9 text-sm font-semibold"
                            />
                            <flux:icon.magnifying-glass class="pointer-events-none absolute inset-y-0 end-3 my-auto size-4 text-(--ui-text-muted)" />

                            <div
                                x-show="open"
                                x-cloak
                                x-ref="categoryList"
                                id="voucher-expense-category-options"
                                role="listbox"
                                aria-label="أنواع المصروف"
                                class="absolute inset-x-0 top-full z-50 mt-1 max-h-52 overflow-y-auto overscroll-contain rounded-lg border border-(--ui-border) bg-(--ui-surface) shadow-2xl"
                            >
                                @foreach (\App\Models\Payment::EXPENSE_CATEGORIES as $category)
                                    <button
                                        type="button"
                                        role="option"
                                        tabindex="-1"
                                        data-expense-option="{{ $category }}"
                                        wire:key="{{ $formId }}-expense-option-{{ $loop->index }}"
                                        x-show="names.includes($el.dataset.expenseOption)"
                                        :aria-selected="activeName === $el.dataset.expenseOption ? 'true' : 'false'"
                                        x-on:mousedown.prevent
                                        x-on:click="choose($el.dataset.expenseOption)"
                                        x-on:mouseenter="activeName = $el.dataset.expenseOption"
                                        x-bind:class="activeName === $el.dataset.expenseOption ? 'search-result-active' : ''"
                                        class="block w-full border-b border-(--ui-border) px-3 py-2 text-start text-sm font-semibold text-(--ui-text)"
                                    >{{ $category }}</button>
                                @endforeach
                                <p x-show="! names.length" class="px-3 py-3 text-center text-sm text-(--ui-text-muted)">لا يوجد نوع مصروف مطابق.</p>
                            </div>
                        </div>
                        @error('expenseCategory')
                            <p class="mt-1.5 text-xs text-(--ui-danger-text)">{{ $message }}</p>
                        @enderror
                        <p class="mt-1.5 text-xs leading-5 text-(--ui-text-muted)">
                            يظهر في تقرير «المصروفات التشغيلية» ويُخصم من الربح. لا يُخصم من صندوق الوردية؛ للمصروف من درج الكاشير استخدم «مصروف من الصندوق» في نقطة البيع.
                        </p>
                    </div>
                    @else
                    {{-- Party --}}
                    <div>

                        <label class="wp-label mb-1 block text-sm">
                            {{ $partyLabel }}
                            <span class="text-(--ui-danger-text)">*</span>
                        </label>

                        @if($selectedParty)

                            {{-- Selected party --}}
                            <div class="overflow-hidden rounded-lg border border-{{ $accent }}-200 bg-{{ $accent }}-50/60">

                                <div class="flex items-start justify-between gap-3 px-4 py-2.5">

                                    <div class="flex min-w-0 items-center gap-3">

                                        <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-(--ui-surface) text-{{ $accent }}-600 shadow-sm">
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

                                            <p class="truncate text-sm font-bold text-(--ui-text)">
                                                {{ $selectedParty->name }}
                                                @if ($selectedParty->trashed())
                                                    <span data-voucher-party-deleted class="wp-badge wp-badge-danger ms-1">محذوف</span>
                                                @endif
                                            </p>

                                            <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-(--ui-text-muted)">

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
                                        class="shrink-0 rounded-lg bg-(--ui-surface) px-3 py-2 text-xs font-semibold text-(--ui-text-secondary) shadow-sm ring-1 ring-(--ui-border) hover:bg-(--ui-surface-alt)"
                                    >
                                        تغيير
                                    </button>

                                </div>

                                <div class="grid grid-cols-2 border-t border-{{ $accent }}-100 bg-(--ui-surface)/70">

                                    <div class="p-3">

                                        <p class="text-xs font-medium text-wp-text-muted">
                                            {{ $balanceLabel }}
                                        </p>

                                        <p class="mt-1 text-sm font-bold text-(--ui-text)">
                                            {{ number_format((float) $selectedParty->current_balance, 2) }}
                                        </p>

                                    </div>

                                    <div class="border-s-{{ $accent }}-100 border-s p-3">

                                        <p class="text-xs font-medium text-wp-text-muted">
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
                                    class="flex w-full items-center justify-between gap-3 rounded-xl border border-(--ui-border) bg-(--ui-surface) px-4 py-2 text-start text-sm text-(--ui-text-secondary) outline-none transition hover:border-{{ $accent }}-300 focus:border-{{ $accent }}-500 focus:ring-2 focus:ring-{{ $accent }}-100"
                                >

                                    <span class="flex items-center gap-3">

                                        <span class="flex h-9 w-9 items-center justify-center rounded-lg bg-(--ui-surface-sunken) text-(--ui-text-muted)">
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
                                        class="h-4 w-4 shrink-0 text-(--ui-text-muted) transition-transform"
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
                                    class="absolute inset-x-0 top-full z-50 mt-2 overflow-hidden rounded-lg border border-(--ui-border) bg-(--ui-surface) shadow-2xl"
                                >

                                    {{-- Search --}}
                                    <div class="border-b border-(--ui-border) bg-(--ui-surface-alt)/80 p-3">

                                        <div class="relative">

                                            <div class="pointer-events-none absolute inset-y-0 start-0 flex items-center ps-3">
                                                <svg
                                                    class="h-4 w-4 text-(--ui-text-muted)"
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
                                                class="w-full rounded-xl border border-(--ui-border) bg-(--ui-surface) py-3 ps-10 pe-4 text-sm text-(--ui-text) outline-none transition focus:border-{{ $accent }}-500 focus:ring-2 focus:ring-{{ $accent }}-100"
                                            />

                                        </div>

                                        <div class="mt-2 flex items-center justify-between text-xs text-wp-text-muted">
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
                                                    ? 'search-result-active border-s-4 border-(--ui-primary-hover)'
                                                    : 'border-s-4 border-transparent'"
                                                class="flex w-full items-center gap-3 border-b border-(--ui-border) px-4 py-3 text-start transition hover:bg-(--ui-surface-alt)"
                                            >

                                                <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-(--ui-surface-sunken) text-(--ui-text-muted)">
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

                                                    <p class="truncate text-sm font-semibold text-(--ui-text)">
                                                        {{ $party->name }}
                                                    </p>

                                                    <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-0.5 text-xs text-wp-text-muted">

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

                                                    <p class="text-xs text-wp-text-muted">
                                                        الرصيد
                                                    </p>

                                                    <p class="mt-0.5 text-xs font-bold text-(--ui-text-secondary)">
                                                        {{ number_format((float) $party->current_balance, 2) }}
                                                    </p>

                                                </div>

                                            </button>

                                        @empty

                                            <div class="px-5 py-8 text-center">

                                                <div class="mx-auto flex h-11 w-11 items-center justify-center rounded-xl bg-(--ui-surface-sunken) text-(--ui-text-muted)">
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

                                                    <p class="mt-3 text-sm font-semibold text-(--ui-text-secondary)">
                                                        لا توجد نتائج مطابقة
                                                    </p>

                                                    <p class="mt-1 text-xs text-(--ui-text-muted)">
                                                        جرّب البحث باسم آخر أو رقم هاتف مختلف.
                                                    </p>

                                                @else

                                                    <p class="mt-3 text-sm font-semibold text-(--ui-text-secondary)">
                                                        لا يوجد {{ $partyLabel }} متاح
                                                    </p>

                                                    <p class="mt-1 text-xs text-(--ui-text-muted)">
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
                            <p class="mt-1.5 text-xs text-(--ui-danger-text)">
                                {{ $message }}
                            </p>
                        @enderror
                        @error('partyId')
                            <p class="mt-1.5 text-xs text-(--ui-danger-text)">
                                {{ $message }}
                            </p>
                        @enderror

                    </div>
                    @endif

                    {{-- Amount / payment method --}}
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">

                        <div>

                            <label for="voucher-amount" class="wp-label mb-1 block text-sm">
                                المبلغ
                                <span class="text-(--ui-danger-text)">*</span>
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
                                    class="wp-input wp-input-number h-11 text-xl font-black [appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none"
                                />

                            </div>

                            @error('amount')
                                <p class="mt-1.5 text-xs text-(--ui-danger-text)">
                                    {{ $message }}
                                </p>
                            @enderror

                        </div>

                        <div>

                            <label class="wp-label mb-1 block text-sm">
                                طريقة الدفع
                                <span class="text-(--ui-danger-text)">*</span>
                            </label>

                            <select
                                wire:model="paymentMethod"
                                class="wp-input text-sm font-semibold"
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
                                <p class="mt-1.5 text-xs text-(--ui-danger-text)">
                                    {{ $message }}
                                </p>
                            @enderror

                        </div>

                    </div>

                    {{-- Notes --}}
                    <div>

                            <label class="wp-label mb-1 block text-sm">
                                البيان / السبب
                        </label>

                        <textarea
                            wire:model="notes"
                            data-voucher-notes
                            rows="{{ $paymentId ? 1 : 2 }}"
                            placeholder="أدخل بيان السند أو سبب العملية..."
                            class="wp-textarea min-h-0 resize-none"
                        ></textarea>

                        @error('notes')
                            <p class="mt-1.5 text-xs text-(--ui-danger-text)">
                                {{ $message }}
                            </p>
                        @enderror

                    </div>

                </form>
            </div>

            {{-- Footer --}}
            <div class="shrink-0 border-t border-wp-border bg-wp-surface-alt px-5 py-2.5 sm:px-6">

                <div class="flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-end">

                    <button
                        type="button"
                        data-voucher-cancel
                        wire:click="openCreate"
                        class="wp-btn wp-btn-secondary wp-btn-lg w-full sm:w-auto"
                    >
                        {{ $paymentId ? 'سند جديد' : 'إلغاء' }}
                    </button>

                    @if ($voucherLocked && $paymentId)
                        <span class="text-xs font-bold text-(--ui-warning-text)">السند محفوظ للعرض. اضغط «تعديل» بالأعلى لتغييره.</span>
                    @else
                    @if (!$isPayment && $paymentId)
                        @can('accounting.receipt.delete')
                            <button
                                type="button"
                                data-voucher-delete
                                wire:click="confirmDelete({{ $paymentId }})"
                                wire:loading.attr="disabled"
                                class="wp-btn wp-btn-danger wp-btn-lg w-full sm:w-auto"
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
                        data-voucher-save class="wp-btn wp-btn-save wp-btn-lg w-full sm:w-auto"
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
