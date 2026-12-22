{{--
    ملخص الدفع السفلي - تصميم POS
    - الإجمالي
    - الخصم
    - الصافي / المطلوب
    - المبلغ المدفوع
    - الباقي / المتبقي
    - طرق الدفع
    - الزبون
    - لوحة أرقام
    - حفظ / حفظ وطباعة / فاتورة جديدة
    - PDF
    - واتساب
--}}

@php
    $invoiceLocked = $this->invoiceIsLocked();

    /*
    |--------------------------------------------------------------------------
    | الزبون ورقم الهاتف لواتساب
    |--------------------------------------------------------------------------
    */

    $whatsappCustomer = null;
    $whatsappPhone = '';

    if ($selectedCustomerId) {
        $whatsappCustomer = \App\Models\Party::query()
            ->where('tenant_id', $this->tenantId())
            ->whereIn('type', ['customer', 'supplier', 'both'])
            ->where('is_active', true)
            ->find((int) $selectedCustomerId);

        if ($whatsappCustomer && filled($whatsappCustomer->phone)) {
            $whatsappPhone = preg_replace(
                '/\D+/',
                '',
                (string) $whatsappCustomer->phone
            );

            /*
            | 00XXXXXXXX
            */
            if (str_starts_with($whatsappPhone, '00')) {
                $whatsappPhone = substr($whatsappPhone, 2);
            }

            /*
            | رقم فلسطيني:
            | 059XXXXXXX
            | يصبح:
            | 97059XXXXXXX
            */
            if (str_starts_with($whatsappPhone, '0')) {
                $whatsappPhone = '972' . substr($whatsappPhone, 1);
            }
        }
    }


    /*
    |--------------------------------------------------------------------------
    | إنشاء نص الفاتورة لواتساب
    |--------------------------------------------------------------------------
    */

    $whatsappMessage = '';

    /*
    | إذا كانت هناك فاتورة محفوظة
    */
    if (!empty($receipt['invoice_no'])) {

        $whatsappMessage .= "🧾 فاتورة بيع\n";

        $whatsappMessage .=
            "رقم الفاتورة: " .
            ($receipt['invoice_no'] ?? '') .
            "\n";

        if (!empty($receipt['date'])) {

            $whatsappMessage .=
                "التاريخ: " .
                $receipt['date'];

            if (!empty($receipt['time'])) {
                $whatsappMessage .=
                    " " .
                    $receipt['time'];
            }

            $whatsappMessage .= "\n";
        }

        $whatsappMessage .= "\n";


        foreach (($receipt['items'] ?? []) as $item) {

            $nameWords = preg_split('/\s+/u', trim((string) ($item['name'] ?? 'منتج')), -1, PREG_SPLIT_NO_EMPTY);
            $shortName = implode(' ', array_slice($nameWords, 0, 2));
            $quantity = (float) ($item['qty'] ?? 0);
            $unitPrice = (float) ($item['price'] ?? 0);
            $lineTotal = (float) ($item['total'] ?? ($unitPrice * $quantity));

            $whatsappMessage .=
                "• " .
                $shortName .
                " ... " .
                number_format($unitPrice, 2) .
                " × " .
                $quantity .
                " = " .
                number_format($lineTotal, 2) .
                "\n";
        }


        $whatsappMessage .= "\n";


        $whatsappMessage .=
            "الإجمالي: " .
            ($receipt['total_amount'] ?? 0) .
            "\n";


        $whatsappMessage .=
            "المدفوع: " .
            ($receipt['paid'] ?? 0) .
            "\n";


        $whatsappMessage .=
            "الباقي: " .
            ($receipt['change'] ?? 0) .
            "\n";


        if (!empty($receipt['notice'])) {

            $whatsappMessage .=
                "\n" .
                $receipt['notice'];
        }

    } else {

        /*
        | الفاتورة الحالية قبل الحفظ
        */

        $whatsappMessage .= "🧾 فاتورة بيع\n\n";


        foreach ($cart as $item) {

            $nameWords = preg_split('/\s+/u', trim((string) ($item['name'] ?? 'منتج')), -1, PREG_SPLIT_NO_EMPTY);
            $shortName = implode(' ', array_slice($nameWords, 0, 2));
            $quantity = (float) ($item['quantity'] ?? 0);
            $unitPrice = (float) ($item['price'] ?? 0);
            $lineTotal = (float) ($item['subtotal'] ?? ($unitPrice * $quantity));

            $whatsappMessage .=
                "• " .
                $shortName .
                " ... " .
                number_format($unitPrice, 2) .
                " × " .
                $quantity .
                " = " .
                number_format($lineTotal, 2) .
                "\n";
        }


        $whatsappMessage .= "\n";


        $whatsappMessage .=
            "الإجمالي: " .
            number_format(
                (float) ($this->subtotal ?? 0),
                2
            ) .
            "\n";


        $whatsappMessage .=
            "الخصم: " .
            number_format(
                (float) ($this->calculated_discount ?? 0),
                2
            ) .
            "\n";


        $whatsappMessage .=
            "الصافي: " .
            number_format(
                (float) ($this->amountDue ?? 0),
                2
            ) .
            "\n";


        $whatsappMessage .=
            "المدفوع: " .
            number_format(
                (float) ($paid_amount ?? 0),
                2
            ) .
            "\n";


        $whatsappMessage .=
            "الباقي: " .
            number_format(
                (float) ($this->change ?? 0),
                2
            ) .
            "\n";


        if (!empty($notes)) {

            $whatsappMessage .=
                "\nملاحظات: " .
                $notes;
        }


        $whatsappMessage .=
            "\n\nشكراً لتعاملكم معنا 🌷";
    }
@endphp


<div
    class="pos-payment min-w-0 shrink-0 rounded-lg border border-(--ui-border) bg-(--ui-surface) p-2.5 shadow-sm"
    x-data="{ paymentSheetOpen: false }"
    x-on:keydown.escape.window="paymentSheetOpen = false"
    dir="rtl"
>
    <div x-cloak x-show="paymentSheetOpen" x-transition.opacity x-on:click="paymentSheetOpen = false" class="pos-payment-sheet-backdrop" aria-hidden="true"></div>

    <div class="pos-payment-grid grid grid-cols-1 gap-2 md:grid-cols-2 lg:grid-cols-[repeat(13,minmax(0,1fr))]">
        {{-- على الجوال: نافذة سفلية لتفاصيل الدفع؛ على الشاشات الكبيرة تذوب داخل الشبكة (display: contents) --}}
        <div data-pos-payment-sheet id="pos-payment-sheet-{{ $this->getId() }}" class="pos-payment-sheet" x-bind:data-open="paymentSheetOpen ? 'true' : 'false'" aria-label="تفاصيل الدفع">
        <div class="pos-payment-sheet-head">
            <span class="pos-payment-sheet-handle" aria-hidden="true"></span>
            <div class="flex items-center justify-between">
                <h3 class="flex items-center gap-2 text-base font-black text-(--ui-text)">
                    <flux:icon.credit-card class="size-5 text-(--ui-primary-text)" />
                    <span>تفاصيل الدفع</span>
                </h3>
                <button type="button" x-on:click="paymentSheetOpen = false" aria-label="إغلاق تفاصيل الدفع" class="flex size-11 items-center justify-center rounded-lg text-(--ui-text-secondary) hover:bg-(--ui-surface-sunken)">
                    <flux:icon.x-mark class="size-5" />
                </button>
            </div>
        </div>


        {{-- =========================================================
             ملخص المبالغ
        ========================================================== --}}

        <div class="pos-payment-totals md:order-1 lg:order-3 grid grid-cols-2 gap-2 sm:grid-cols-3 md:col-span-2 lg:col-span-6 lg:grid-cols-6">


            {{-- الإجمالي --}}

            <div data-pos-total-tile="subtotal" class="rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) p-2">

                <div class="pos-tile-label text-xs font-black text-(--ui-text-muted)">
                    الإجمالي
                </div>

                <div class="mt-1 rounded-lg bg-(--ui-surface) px-2 py-2 text-center">

                    <span class="font-mono text-base font-black text-(--ui-text)">
                        {{ number_format($this->subtotal, 2) }}
                    </span>

                </div>

            </div>


            {{-- الخصم --}}

            <div data-pos-total-tile="discount" class="rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) p-2">

                <div class="flex items-center justify-between">

                    <span class="pos-tile-label text-xs font-black text-(--ui-text-muted)">
                        <flux:icon.tag class="pos-tile-icon size-4" />
                        الخصم
                    </span>


                    <button
                        type="button"
                        wire:click="$set('discount_type', 'fixed')" @disabled($invoiceLocked)
                        class="text-xs font-black text-(--ui-primary-text)"
                    >
                        {{ $discount_type === 'percentage' ? '%' : 'مبلغ' }}
                    </button>

                </div>


                <input
                    type="number"
                    min="0"
                    step="0.01"
                    wire:model.live.debounce.300ms="discount_amount" @disabled($invoiceLocked || ! auth()->user()?->can('pos.discount.use'))
                    class="mt-1 h-[38px] w-full rounded-lg border border-(--ui-border) bg-(--ui-surface) px-2 text-center font-mono text-base font-black text-(--ui-primary-text) outline-none focus:border-(--ui-primary)"
                    placeholder="0.00"
                >

            </div>


            {{-- التوصيل --}}

            <div data-pos-total-tile="delivery" class="rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) p-2">

                <div class="pos-tile-label text-xs font-black text-(--ui-text-muted)">
                    <flux:icon.truck class="pos-tile-icon size-4" />
                    التوصيل
                </div>

                <input
                    type="number"
                    min="0"
                    step="0.01"
                    inputmode="decimal"
                    wire:model.live.debounce.300ms="delivery_fee" @disabled($invoiceLocked)
                    class="mt-1 h-[38px] w-full rounded-lg border border-(--ui-border) bg-(--ui-surface) px-2 text-center font-mono text-base font-black text-(--ui-primary-text) outline-none focus:border-(--ui-primary)"
                    placeholder="0.00"
                >

                @if ($delivery_fee > 0)
                    <button
                        type="button"
                        wire:click="openDeliveryDetails"
                        @disabled($invoiceLocked)
                        class="mt-2 w-full rounded-lg border border-(--ui-primary)/30 bg-(--ui-primary-soft) px-2 py-1.5 text-xs font-black text-(--ui-primary-text) hover:bg-(--ui-primary-soft) disabled:opacity-50"
                    >
                        🚚 بيانات التوصيل
                    </button>
                @endif

            </div>


            {{-- المطلوب --}}

            <div data-pos-total-tile="net" class="rounded-lg border border-(--ui-warning)/30 bg-(--ui-warning-soft) p-2">

                <div class="pos-tile-label text-xs font-black text-(--ui-warning-text)">

                    {{ $this->total < 0 ? 'المسترد' : 'الصافي للدفع' }}

                </div>


                <div class="mt-1 rounded-lg bg-(--ui-surface) px-2 py-2 text-center">

                    <input
                        type="number"
                        min="0"
                        step="0.01"
                        inputmode="decimal"
                        wire:model.live.debounce.300ms="custom_final_total" @disabled($invoiceLocked || ! auth()->user()?->can('pos.discount.use'))
                        class="w-full bg-transparent text-center font-mono text-base font-black text-(--ui-warning-text) outline-none"
                        placeholder="0.00"
                    >

                </div>

            </div>


            {{-- المدفوع --}}

            <div data-pos-total-tile="paid" class="rounded-lg border border-(--ui-primary)/30 bg-(--ui-primary-soft) p-2">

                <div class="pos-tile-label text-xs font-black text-(--ui-primary-text)">
                    <flux:icon.banknotes class="pos-tile-icon size-4" />

                    {{ $isReturnMode ? 'المصروف' : 'المدفوع' }}

                </div>


                <input
                    id="paid-amount-input"
                    type="number"
                    min="0"
                    step="0.01"
                    inputmode="decimal"
                    wire:model.live.debounce.300ms="paid_amount" @disabled($invoiceLocked)
                    class="mt-1 h-[38px] w-full rounded-lg border-2 border-(--ui-primary)/30 bg-(--ui-surface) px-2 text-center font-mono text-base font-black text-(--ui-primary-text) outline-none focus:border-(--ui-primary)"
                    placeholder="0.00"
                >

            </div>


            {{-- الباقي --}}

            <div data-pos-total-tile="change" class="rounded-lg border border-(--ui-success)/30 bg-(--ui-success-soft) p-2">

                <div
                    class="pos-tile-label text-xs font-black
                    {{ $this->remaining > 0
                        ? 'text-(--ui-danger-text)'
                        : 'text-(--ui-success-text)' }}"
                >
                    <flux:icon.wallet class="pos-tile-icon size-4" />
                    {{ $this->remaining > 0 ? 'المتبقي' : 'الباقي' }}

                </div>


                <div class="mt-1 rounded-lg bg-(--ui-surface) px-2 py-2 text-center">

                    <span
                        class="font-mono text-base font-black
                        {{ $this->remaining > 0
                            ? 'text-(--ui-danger-text)'
                            : 'text-(--ui-success-text)' }}"
                    >

                        {{
                            number_format(
                                $this->remaining > 0
                                    ? $this->remaining
                                    : $this->change,
                                2
                            )
                        }}

                    </span>

                </div>

            </div>

        </div>



        {{-- =========================================================
             طرق الدفع
        ========================================================== --}}

        <div data-pos-payment-methods class="md:order-3 lg:order-2 rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) p-2 lg:col-span-3">

            <div class="mb-1.5 flex items-center justify-between">

                <div>

                    <div class="text-xs font-black text-(--ui-text)">
                        طريقة الدفع
                    </div>

                    <div class="text-xs font-bold text-(--ui-text-muted)">

                        {{
                            $isReturnMode
                                ? 'طريقة صرف المرتجع'
                                : 'اختر طريقة الدفع'
                        }}

                    </div>

                </div>


                <span
                    class="rounded-lg px-2 py-1 text-xs font-black
                    {{
                        $isReturnMode
                            ? 'bg-(--ui-danger-soft) text-(--ui-danger-text)'
                            : 'bg-(--ui-success-soft) text-(--ui-success-text)'
                    }}"
                >

                    {{ $isReturnMode ? 'مرتجع' : 'بيع' }}

                </span>

            </div>


            <div class="grid grid-cols-2 gap-1.5">

                @foreach ([
                    ['cash', 'نقدي', 'banknotes'],
                    ['card', 'بطاقة', 'credit-card'],
                    ['bank_transfer', 'تحويل', 'building-library'],
                    ['cheque', 'شيك', 'pencil-square']
                ] as [$value, $label, $methodIcon])

                    <button
                        type="button"
                        wire:click="$set('payment_method', '{{ $value }}')" @disabled($invoiceLocked)
                        class="rounded-lg border px-2 py-2.5 text-xs font-black transition
                            {{
                                $payment_method === $value
                                    ? 'border-(--ui-primary) bg-(--ui-primary) text-white shadow-sm'
                                    : 'border-(--ui-border) bg-(--ui-surface) text-(--ui-text-secondary) hover:border-(--ui-primary)/30 hover:bg-(--ui-primary-soft)'
                            }}"
                    aria-pressed="{{ $payment_method === $value ? 'true' : 'false' }}">

                        <flux:icon :name="$methodIcon" class="pos-method-icon inline size-4 align-text-bottom" aria-hidden="true" />
                        {{ $label }}

                    </button>

                @endforeach

            </div>

        </div>

        <div data-pos-mobile-save class="pos-mobile-save">
            <button type="button" x-on:click="saveAndPrint()" x-bind:disabled="printInProgress || {{ empty($cart) ? 'true' : 'false' }}"
                class="flex min-h-12 items-center justify-center gap-2 rounded-lg border border-(--ui-success)/30 bg-(--ui-success-soft) px-3 py-3 text-sm font-bold text-(--ui-success-text) disabled:opacity-40">
                <flux:icon.printer class="size-5" />
                <span>{{ $invoiceLocked ? 'طباعة' : 'حفظ وطباعة' }}</span>
            </button>
            <button type="button" data-pos-payment-apply x-on:click="paymentSheetOpen = false"
                class="flex min-h-12 items-center justify-center gap-2 rounded-lg bg-(--ui-primary-hover) px-3 py-3 text-sm font-bold text-white">
                <flux:icon.check class="size-5" />
                <span>تطبيق</span>
            </button>
        </div>
        </div>



        {{-- =========================================================
             الزبون
        ========================================================== --}}

        @php
            $customerSummary = $selectedCustomerId
                ? (\App\Models\Party::query()->where('tenant_id', $this->tenantId())->whereKey($selectedCustomerId)->value('name') ?? 'الزبون المحدد')
                : 'زبون نقدي';
        @endphp
        <div data-pos-customer-notes x-data="{ customerOpen: false }" x-bind:data-open="customerOpen ? 'true' : 'false'"
            class="md:order-2 lg:order-1 rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) p-2 lg:col-span-4">
            {{-- Phone only: the customer folds into one row that shows who the invoice is for. --}}
            <button type="button" data-pos-customer-toggle x-on:click="customerOpen = !customerOpen" x-bind:aria-expanded="customerOpen"
                class="pos-customer-toggle">
                <flux:icon.user class="size-5 shrink-0 text-(--ui-text-secondary)" aria-hidden="true" />
                <span class="pos-customer-toggle-title">الزبون</span>
                <span data-pos-customer-summary class="pos-customer-toggle-summary {{ $selectedCustomerId ? 'text-(--ui-primary-text)' : 'text-(--ui-text-muted)' }}">{{ $customerSummary }}</span>
                <flux:icon.chevron-down class="size-4 shrink-0 text-(--ui-text-muted) transition" x-bind:class="customerOpen && 'rotate-180'" aria-hidden="true" />
            </button>
            @if ($selectedCustomerId && \App\Services\ReportingService::canSeeStatement(auth()->user(), 'customer'))
                <a class="text-xs font-bold text-(--ui-primary-text)" href="{{ route('tenant.reports', ['report' => 'statement', 'party_id' => $selectedCustomerId, 'party_type' => 'customer']) }}" target="_blank" rel="noopener">كشف حساب الزبون</a>
            @endif
            @if (filled($deliveryNotes))
                <p class="my-2 whitespace-pre-wrap text-xs text-(--ui-text-secondary)">ملاحظة التوصيل: {{ $deliveryNotes }}</p>
            @endif


            <div class="pos-customer-head mb-1.5 flex items-center justify-between">

                <span class="pos-customer-label text-xs font-black text-(--ui-text)">
                    <flux:icon.user class="pos-tile-icon size-5" />
                    الزبون
                </span>


                @if ($selectedCustomerId)

                    <button
                        type="button"
                        data-pos-remove-customer
                        wire:click="clearCustomer" @disabled($invoiceLocked)
                        title="إزالة الزبون وجعل الفاتورة نقدية"
                        class="inline-flex items-center gap-1 rounded-lg border border-(--ui-danger)/30 bg-(--ui-danger-soft) px-2 py-0.5 text-xs font-black text-(--ui-danger-text) hover:bg-(--ui-danger-soft) disabled:opacity-50"
                    >
                        <flux:icon.x-mark class="size-3.5" />
                        <span class="md:hidden">إزالة</span>
                        <span class="hidden md:inline">إزالة الزبون</span>
                    </button>

                @endif

            </div>


            @if ($selectedCustomerId)

                @php

                    $selectedCustomer =
                        $this->customerResults->firstWhere(
                            'id',
                            $selectedCustomerId
                        );

                    if (!$selectedCustomer) {

                        $selectedCustomer =
                            \App\Models\Party::query()
                                ->where('tenant_id', $this->tenantId())
                                ->whereKey($selectedCustomerId)
                                ->first();

                    }

                @endphp


                <button
                    type="button"
                    wire:click="openCustomerModal" @disabled($invoiceLocked)
                    class="pos-customer-pick pos-customer-selected w-full rounded-lg border border-(--ui-primary)/30 bg-(--ui-primary-soft) px-2 py-2 text-right hover:bg-(--ui-primary-soft)"
                >

                    <div class="truncate text-xs font-black text-(--ui-primary-text)">

                        {{ $selectedCustomer?->name ?? 'الزبون المحدد' }}

                    </div>


                    @if ($selectedCustomer?->phone)

                        <div class="mt-0.5 text-xs font-bold text-(--ui-primary-text)">

                            {{ $selectedCustomer->phone }}

                        </div>

                    @else

                        <div class="mt-0.5 text-xs font-bold text-(--ui-danger-text)">

                            بدون رقم هاتف

                        </div>

                    @endif

                </button>

            @else

                <button
                    type="button"
                    wire:click="openCustomerModal" @disabled($invoiceLocked)
                    class="pos-customer-pick w-full rounded-lg border border-(--ui-primary)/30 bg-(--ui-surface) px-3 py-2.5 text-xs font-black text-(--ui-primary-text) hover:bg-(--ui-primary-soft)"
                >

                    <span class="pos-customer-desktop-label">👤 إضافة زبون للفاتورة</span>
                    <span class="pos-customer-placeholder">اختر زبوناً…</span>
                    <flux:icon.chevron-down class="pos-customer-chevron size-4" />

                </button>

            @endif

            @if ($delivery_fee <= 0)
                <label class="mt-1.5 block text-xs font-black text-(--ui-text-secondary)" data-pos-invoice-recipient>
                    اسم المستلم على الفاتورة
                    <input type="text" maxlength="191" autocomplete="off" wire:model.blur="invoiceRecipientName" @disabled($invoiceLocked)
                        placeholder="{{ $selectedCustomerId ? 'المستلم: اسم الزبون المحدد' : 'المستلم: زبون نقدي' }}" title="اسم المستلم على الفاتورة"
                        class="mt-0.5 h-8 w-full rounded-lg border border-(--ui-border) bg-(--ui-surface) px-2 text-xs font-bold text-(--ui-text) outline-none focus:border-(--ui-primary) disabled:bg-(--ui-surface-sunken)">
                </label>
            @endif

            @can('customers.create')
                <a href="{{ route('tenant.customer') }}" target="_blank" rel="noopener" data-pos-add-customer aria-label="إضافة زبون جديد" title="إضافة زبون جديد"
                    class="pos-add-customer">
                    <flux:icon.user-plus class="size-5" />
                </a>
            @endcan




        </div>



        {{-- Phone only: a row under the customer that opens the payment details sheet. --}}
        @php
            $paymentMethodLabels = ['cash' => 'نقدي', 'card' => 'بطاقة', 'bank_transfer' => 'تحويل', 'cheque' => 'شيك'];
        @endphp
        <button type="button" data-pos-payment-details-row x-on:click="paymentSheetOpen = true" x-bind:aria-expanded="paymentSheetOpen" aria-controls="pos-payment-sheet-{{ $this->getId() }}"
            class="pos-payment-details-row">
            <flux:icon.credit-card class="size-5 shrink-0 text-(--ui-text-secondary)" aria-hidden="true" />
            <span class="pos-payment-details-title">تفاصيل الدفع</span>
            <span data-pos-payment-summary class="pos-payment-details-summary">
                {{ $paymentMethodLabels[$payment_method] ?? $payment_method }} · المدفوع <span dir="ltr">{{ number_format((float) $paid_amount, 2) }}</span>
            </span>
            <flux:icon.chevron-down class="size-4 shrink-0 text-(--ui-text-muted)" aria-hidden="true" />
        </button>

        {{-- =========================================================
             لوحة الأرقام
        ========================================================== --}}




        {{-- =========================================================
             أزرار الفاتورة
        ========================================================== --}}



    </div>

    {{-- شريط الجوال الثابت: حفظ، تفاصيل الدفع، الصافي --}}
    <div data-pos-mobile-bar class="pos-mobile-bar">
        <button type="button" data-pos-mobile-bar-save wire:click="saveOrEditInvoice" wire:loading.attr="disabled" wire:target="saveOrEditInvoice,checkoutAndPrint" @disabled(empty($cart) && !$invoiceLocked)
            class="pos-mobile-bar-save {{ $isReturnMode ? 'bg-(--ui-danger)' : 'bg-(--ui-primary-hover)' }}">
            <flux:icon.check class="size-5 shrink-0" />
            <span>{{ $invoiceLocked ? 'تعديل الفاتورة' : 'حفظ الفاتورة' }}</span>
        </button>
        <button type="button" data-pos-payment-details x-on:click="paymentSheetOpen = !paymentSheetOpen" x-bind:aria-expanded="paymentSheetOpen" aria-controls="pos-payment-sheet-{{ $this->getId() }}"
            class="pos-mobile-bar-details">
            <flux:icon.credit-card class="size-5 shrink-0" />
            <span>تفاصيل الدفع</span>
            <flux:icon.chevron-up class="size-4 shrink-0 transition" x-bind:class="paymentSheetOpen && 'rotate-180'" />
        </button>
        <div data-pos-mobile-net class="pos-mobile-bar-net {{ $this->total < 0 ? 'pos-mobile-bar-net-refund' : '' }}" role="status" aria-live="polite">
            <span class="pos-mobile-bar-net-label">{{ $this->total < 0 ? 'المسترد' : 'الصافي للدفع' }}</span>
            <strong dir="ltr"><span class="pos-mobile-bar-currency">{{ $this->currencySymbol() }}</span> {{ number_format($this->amountDue, 2) }}</strong>
        </div>
    </div>



    {{-- =========================================================
         نافذة اختيار الزبون
    ========================================================== --}}

    @if ($showCustomerModal)

        <div
            class="fixed inset-0 z-[100] flex items-center justify-center bg-(--ui-overlay) p-4"
            wire:key="customer-modal"
        >

            <div
                class="w-full max-w-lg overflow-hidden rounded-lg border border-(--ui-border) bg-(--ui-surface) shadow-2xl"
                dir="rtl"
                @click.stop
                data-pos-customer-picker
                x-trap.inert.noscroll.noautofocus="true"
                role="dialog"
                aria-modal="true"
                aria-label="اختيار الزبون"
                x-data="{
                    move(step) {
                        const results = [...this.$root.querySelectorAll('[data-pos-customer-result]')];
                        const index = results.indexOf(document.activeElement);
                        if (step > 0) {
                            (index === -1 ? results[0] : results[index + 1])?.focus();
                        } else if (index <= 0) {
                            this.$refs.customerSearch?.focus();
                        } else {
                            results[index - 1].focus();
                        }
                    },
                }"
                x-on:keydown.escape.stop="$wire.set('showCustomerModal', false)"
            >

                <div class="flex items-center justify-between border-b border-(--ui-border) px-4 py-3">

                    <div>

                        <div class="text-sm font-black text-(--ui-text)">
                            اختيار الزبون
                        </div>

                        <div class="mt-0.5 text-xs font-bold text-(--ui-text-muted)">
                            يمكنك ترك الفاتورة بدون زبون
                        </div>

                    </div>


                    <button
                        type="button"
                        wire:click="$set('showCustomerModal', false)"
                        aria-label="إغلاق اختيار الزبون"
                        class="rounded-lg p-1.5 text-(--ui-text-muted) hover:bg-(--ui-surface-sunken)"
                    >
                        <flux:icon.x-mark class="size-5" aria-hidden="true" />
                    </button>

                </div>


                <div class="p-3">

                    <input
                        wire:model.live.debounce.180ms="customerSearch"
                        type="text"
                        aria-label="البحث عن زبون بالاسم أو الهاتف"
                        placeholder="ابحث باسم الزبون أو الهاتف..."
                        autocomplete="off"
                        autofocus
                        data-pos-customer-search
                        x-ref="customerSearch"
                        x-init="$nextTick(() => requestAnimationFrame(() => { $el.focus({ preventScroll: true }); $el.select(); }))"
                        x-on:keydown.arrow-down.prevent.stop="move(1)"
                        x-on:keydown.arrow-up.prevent.stop
                        x-on:keydown.enter.prevent.stop="$root.querySelector('[data-pos-customer-result]')?.click()"
                        class="w-full rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) px-4 py-3 text-sm font-bold text-(--ui-text) outline-none focus:border-(--ui-primary) focus:bg-(--ui-surface)"
                    >


                    <div class="mt-2 max-h-80 overflow-y-auto">

                        @forelse ($this->customerResults as $customer)

                            <button
                                type="button"
                                data-pos-customer-result data-search-option
                                wire:key="pos-customer-result-{{ $customer->id }}"
                                wire:click="selectCustomer({{ $customer->id }})"
                                x-on:keydown.arrow-down.prevent.stop="move(1)"
                                x-on:keydown.arrow-up.prevent.stop="move(-1)"
                                class="mb-1 flex w-full items-center justify-between gap-3 rounded-lg border border-transparent px-3 py-3 text-right outline-none hover:border-(--ui-primary)/30 hover:bg-(--ui-primary-soft) focus:border-(--ui-primary)/30 focus:bg-(--ui-primary-soft) focus:ring-2 focus:ring-(--ui-primary)/30"
                            >

                                <div class="min-w-0">

                                    <div class="truncate text-sm font-black text-(--ui-text)">

                                        {{ $customer->name }}

                                    </div>


                                    <div class="mt-0.5 text-xs font-semibold text-(--ui-text-muted)">

                                        {{ $customer->phone ?: 'بدون هاتف' }}

                                    </div>

                                </div>


                                <span class="text-(--ui-primary-text)">
                                    اختيار
                                </span>

                            </button>

                        @empty

                            <div role="status" class="py-8 text-center text-xs font-bold text-(--ui-text-muted)">

                                لا يوجد زبائن مطابقون للبحث

                            </div>

                        @endforelse

                    </div>

                </div>

            </div>

        </div>

    @endif
    {{-- =========================================================
         نافذة رقم هاتف الزبون / فتح واتساب واختيار الاسم
    ========================================================== --}}
    @if ($showCustomerPhoneModal)
        <div
            class="fixed inset-0 z-[130] flex items-center justify-center bg-(--ui-overlay) p-4"
            wire:key="customer-phone-modal"
            x-data x-trap.inert.noscroll.noautofocus="true" x-init="$nextTick(() => $el.querySelector('[data-pos-dialog-initial-focus]')?.focus({ preventScroll: true }))"
            x-on:keydown.escape.prevent.stop="$wire.set('showCustomerPhoneModal', false)"
        >
            <div
                class="w-full max-w-md overflow-hidden rounded-lg border border-(--ui-border) bg-(--ui-surface) shadow-2xl"
                dir="rtl"
                role="dialog"
                aria-modal="true"
                aria-labelledby="pos-customer-phone-title"
                @click.stop
            >
                <div class="flex items-center justify-between border-b border-(--ui-border) px-4 py-3">
                    <div>
                        <h2 id="pos-customer-phone-title" class="text-sm font-black text-(--ui-text)">الزبون لا يملك رقم هاتف</h2>
                        <div class="mt-0.5 text-xs font-bold text-(--ui-text-muted)">أضف الرقم أو افتح واتساب واختر الزبون بالاسم.</div>
                    </div>
                    <button type="button" wire:click="$set('showCustomerPhoneModal', false)" aria-label="إغلاق نافذة رقم الهاتف" class="rounded-lg p-1.5 text-(--ui-text-muted) hover:bg-(--ui-surface-sunken)"><flux:icon.x-mark class="size-5" aria-hidden="true" /></button>
                </div>

                <div class="space-y-3 p-4">
                    <input
                        type="text"
                        wire:model="customerPhoneInput"
                        data-pos-dialog-initial-focus
                        aria-label="رقم هاتف الزبون"
                        inputmode="tel"
                        placeholder="رقم هاتف الزبون..."
                        autocomplete="off"
                        class="w-full rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) px-3 py-3 text-center text-sm font-black outline-none focus:border-(--ui-primary) focus:bg-(--ui-surface)"
                    >

                    @error('customerPhoneInput')
                        <div role="alert" class="text-xs font-bold text-(--ui-danger-text)">{{ $message }}</div>
                    @enderror

                    <div class="grid grid-cols-2 gap-2">
                        <button
                            type="button"
                            wire:click="saveCustomerPhone"
                            wire:loading.attr="disabled"
                            class="rounded-lg bg-(--ui-success) px-3 py-3 text-xs font-black text-white hover:bg-(--ui-success-hover) disabled:opacity-60"
                        >
                            حفظ الرقم
                        </button>

                        <button
                            type="button"
                            onclick="
                                const message = @js($whatsappMessage);
                                if (!message) {
                                    alert('لا توجد بيانات فاتورة لإرسالها.');
                                    return;
                                }
                                window.open(
                                    'https://wa.me/?text=' + encodeURIComponent(message),
                                    '_blank'
                                );
                            "
                            class="rounded-lg border border-(--ui-success)/30 bg-(--ui-success-soft) px-3 py-3 text-xs font-black text-(--ui-success-text) hover:bg-(--ui-success-soft)"
                        >
                            فتح واتساب واختيار الاسم
                        </button>
                    </div>

                    <button
                        type="button"
                        wire:click="$set('showCustomerPhoneModal', false)"
                        class="w-full rounded-lg border border-(--ui-border) px-3 py-2.5 text-xs font-bold text-(--ui-text-secondary) hover:bg-(--ui-surface-alt)"
                    >
                        إلغاء
                    </button>
                </div>
            </div>
        </div>
    @endif

    @if ($showDeliveryDetailsModal)
        <div class="fixed inset-0 z-[110] flex items-center justify-center bg-(--ui-overlay) p-4" role="dialog" aria-modal="true" aria-labelledby="pos-delivery-title" dir="rtl">
            <div class="w-full max-w-lg rounded-lg bg-(--ui-surface) p-5 shadow-2xl">
                <div class="mb-4 flex items-center justify-between gap-3">
                    <div>
                        <h2 id="pos-delivery-title" class="font-black text-(--ui-text)">بيانات التوصيل</h2>
                        <p class="mt-1 text-xs text-(--ui-text-muted)">هذه البيانات ستظهر وتحفظ مع الفاتورة.</p>
                    </div>
                    <button type="button" wire:click="$set('showDeliveryDetailsModal', false)" aria-label="إغلاق بيانات التوصيل" class="flex size-11 items-center justify-center rounded-lg bg-(--ui-surface-sunken) text-(--ui-text-secondary)"><flux:icon.x-mark class="size-5" aria-hidden="true" /></button>
                </div>

                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="text-xs font-black text-(--ui-text-secondary)">الاسم
                        <input autofocus type="text" wire:model="deliveryCustomerName" class="mt-1 w-full rounded-lg border border-(--ui-border) px-3 py-2.5 text-sm outline-none focus:border-(--ui-primary)">
                        @error('deliveryCustomerName')<span class="mt-1 block text-(--ui-danger-text)">{{ $message }}</span>@enderror
                    </label>
                    <label class="text-xs font-black text-(--ui-text-secondary)">رقم الهاتف
                        <input type="text" wire:model="deliveryCustomerPhone" inputmode="tel" class="mt-1 w-full rounded-lg border border-(--ui-border) px-3 py-2.5 text-sm outline-none focus:border-(--ui-primary)">
                        @error('deliveryCustomerPhone')<span class="mt-1 block text-(--ui-danger-text)">{{ $message }}</span>@enderror
                    </label>
                </div>
                <label class="mt-3 block text-xs font-black text-(--ui-text-secondary)">المكان / العنوان
                    <textarea wire:model="deliveryCustomerAddress" rows="2" class="mt-1 w-full rounded-lg border border-(--ui-border) px-3 py-2.5 text-sm outline-none focus:border-(--ui-primary)"></textarea>
                    @error('deliveryCustomerAddress')<span class="mt-1 block text-(--ui-danger-text)">{{ $message }}</span>@enderror
                </label>
                <label class="mt-3 block text-xs font-black text-(--ui-text-secondary)">ملاحظة التوصيل
                    <textarea wire:model="deliveryNotes" rows="2" class="mt-1 w-full rounded-lg border border-(--ui-border) px-3 py-2.5 text-sm outline-none focus:border-(--ui-primary)"></textarea>
                    @error('deliveryNotes')<span class="mt-1 block text-(--ui-danger-text)">{{ $message }}</span>@enderror
                </label>
                <div class="relative mt-3" x-data="{ activeDeliveryCompanyIndex: -1, deliveryCompaniesOpen: false }" x-on:click.outside="deliveryCompaniesOpen = false" x-on:keydown.escape.stop="deliveryCompaniesOpen = false">
                    <label class="text-xs font-black text-(--ui-text-secondary)">شركة التوصيل
                        <input
                            type="search"
                            value="{{ $deliveryCompanySearch }}"
                            wire:model.live.debounce.200ms="deliveryCompanySearch"
                            x-on:focus="deliveryCompaniesOpen = true"
                            x-on:input="activeDeliveryCompanyIndex = -1; deliveryCompaniesOpen = $el.value.trim().length > 0"
                            x-on:keydown.arrow-down.prevent="activeDeliveryCompanyIndex = Math.min(activeDeliveryCompanyIndex + 1, {{ max(0, $this->deliveryCompanies->count() - 1) }})"
                            x-on:keydown.arrow-up.prevent="activeDeliveryCompanyIndex = Math.max(activeDeliveryCompanyIndex - 1, 0)"
                            x-on:keydown.enter.prevent="if (activeDeliveryCompanyIndex >= 0) $refs.deliveryCompanyResults.children[activeDeliveryCompanyIndex]?.click()"
                            placeholder="ابحث بالاسم أو الهاتف"
                            @class(['mt-1 w-full rounded-lg border border-(--ui-border) px-3 py-2.5 text-sm outline-none focus:border-(--ui-primary)', 'font-black text-(--ui-primary-text)' => $deliveryCompanyId !== null])
                        >
                    </label>
                    @if (trim($this->deliveryCompanySearch) !== '')
                        <div x-cloak x-show="deliveryCompaniesOpen" x-ref="deliveryCompanyResults" class="absolute inset-x-0 top-full z-40 mt-1 max-h-40 overflow-y-auto rounded-lg border border-(--ui-border) bg-(--ui-surface) shadow-xl">
                            @forelse ($this->deliveryCompanies as $company)
                                <button
                                    type="button"
                                    wire:key="delivery-company-{{ $company->id }}"
                                    wire:click="selectDeliveryCompany({{ $company->id }})"
                                    x-on:click="deliveryCompaniesOpen = false"
                                    x-on:mouseenter="activeDeliveryCompanyIndex = {{ $loop->index }}"
                                    x-bind:class="activeDeliveryCompanyIndex === {{ $loop->index }} ? 'search-result-active' : ''"
                                    @class(['flex w-full justify-between px-3 py-2 text-right text-sm hover:bg-(--ui-primary-soft)', 'bg-(--ui-primary-soft) font-black text-(--ui-primary-text)' => $deliveryCompanyId === $company->id])
                                ><span>{{ $company->name }}</span><span dir="ltr" class="text-(--ui-text-muted)">{{ $company->phone }}</span></button>
                            @empty
                                <p class="px-3 py-2 text-xs text-(--ui-text-muted)">لا توجد نتائج مطابقة.</p>
                            @endforelse
                        </div>
                    @endif
                    @error('deliveryCompanyId')<span class="mt-1 block text-(--ui-danger-text)">اختر شركة التوصيل.</span>@enderror
                </div>
                <div class="mt-4 grid grid-cols-2 gap-2" data-pos-delivery-actions>
                    <button type="button" wire:click="confirmDeliveryDetails('checkout')" wire:loading.attr="disabled" wire:target="confirmDeliveryDetails"
                        data-pos-delivery-save
                        class="rounded-lg border border-(--ui-primary)/30 bg-(--ui-surface) px-4 py-3 text-sm font-black text-(--ui-primary-text) hover:bg-(--ui-primary-soft) disabled:opacity-50">💾 حفظ</button>
                    <button type="button" wire:click="confirmDeliveryDetails('checkoutAndPrint')" wire:loading.attr="disabled" wire:target="confirmDeliveryDetails"
                        data-pos-delivery-save-print
                        class="rounded-lg bg-(--ui-primary) px-4 py-3 text-sm font-black text-white hover:bg-(--ui-primary-hover) disabled:opacity-50"><flux:icon.printer class="inline size-4 align-text-bottom" aria-hidden="true" /> حفظ وطباعة</button>
                </div>
            </div>
        </div>
    @endif

</div>
