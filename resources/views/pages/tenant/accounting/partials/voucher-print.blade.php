@php
    $isPayment = $mode === 'payment';
@endphp

@teleport('body')
<div
    dir="rtl"
    class="voucher-print-modal app-modal-overlay fixed inset-0 z-[110] flex items-center justify-center bg-(--ui-overlay) p-4"
    x-data
>
    <div class="w-full max-w-2xl overflow-hidden rounded-lg bg-(--ui-surface) shadow-2xl">

        <div class="voucher-print-controls border-b border-(--ui-border) px-6 py-5">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <h2 class="text-xl font-black text-(--ui-text)">
                        {{ $isPayment ? 'سند صرف' : 'سند قبض' }}
                    </h2>

                    <p class="mt-1 text-sm text-(--ui-text-muted)">
                        {{ $voucher->voucher_number }}
                    </p>
                </div>

                <button
                    type="button"
                    wire:click="closePrint"
                    class="flex size-9 items-center justify-center rounded-lg text-(--ui-text-muted) hover:bg-(--ui-surface-sunken) hover:text-(--ui-text-secondary)"
                >
                    <flux:icon name="x-mark" class="size-5" />
                </button>
            </div>
        </div>

        <div id="voucher-print-area" class="p-6">

            <div class="mb-6 text-center">
                <h1 class="text-2xl font-black text-(--ui-text)">
                    {{ $isPayment ? 'سند صرف' : 'سند قبض' }}
                </h1>

                <p class="mt-1 text-sm text-(--ui-text-muted)">
                    رقم السند:
                    <span class="font-bold text-(--ui-text)">
                        {{ $voucher->voucher_number }}
                    </span>
                </p>
            </div>

            <div class="grid grid-cols-2 gap-4">
                <div class="rounded-lg border border-(--ui-border) p-4">
                    <p class="text-xs text-(--ui-text-muted)">
                        {{ $voucher->isExpense() ? 'البند' : ($isPayment ? 'المورد' : 'الزبون') }}
                    </p>

                    <p class="mt-1 font-bold text-(--ui-text)">
                        {{ $voucher->party || $voucher->isExpense() ? $voucher->accountName() : '-' }}
                    </p>
                </div>

                <div class="rounded-lg border border-(--ui-border) p-4">
                    <p class="text-xs text-(--ui-text-muted)">
                        التاريخ
                    </p>

                    <p class="mt-1 font-bold text-(--ui-text)">
                        {{ optional($voucher->payment_date)->format('Y-m-d') }}
                    </p>
                </div>

                <div class="rounded-lg border border-(--ui-border) p-4">
                    <p class="text-xs text-(--ui-text-muted)">
                        طريقة الدفع
                    </p>

                    <p class="mt-1 font-bold text-(--ui-text)">
                        @switch($voucher->payment_method)
                            @case('cash')
                                نقدي
                                @break

                            @case('bank_transfer')
                            @case('bank')
                                تحويل بنكي
                                @break

                            @case('card')
                                بطاقة
                                @break

                            @case('cheque')
                            @case('check')
                                شيك
                                @break

                            @default
                                {{ $voucher->payment_method ?: '-' }}
                        @endswitch
                    </p>
                </div>

                <div class="rounded-lg border border-(--ui-border) p-4">
                    <p class="text-xs text-(--ui-text-muted)">
                        المبلغ
                    </p>

                    <p class="mt-1 text-xl font-black {{ $isPayment ? 'text-(--ui-primary-text)' : 'text-(--ui-success-text)' }}">
                        {{ number_format((float) $voucher->amount, 2) }}
                    </p>
                </div>
            </div>

            @if ($voucher->party)
                <div class="mt-4 rounded-lg border border-(--ui-border) p-4">
                    <p class="text-xs text-(--ui-text-muted)">رصيد الحساب الحالي بعد السند</p>
                    <p class="mt-1 text-xl font-black text-(--ui-text)" dir="ltr">{{ number_format((float) $voucher->party->current_balance, 2) }}</p>
                </div>
            @endif

            @if($voucher->notes)
                <div class="mt-4 rounded-lg border border-(--ui-border) p-4">
                    <p class="text-xs text-(--ui-text-muted)">
                        ملاحظات
                    </p>

                    <p class="mt-1 whitespace-pre-line text-sm text-(--ui-text-secondary)">
                        {{ $voucher->notes }}
                    </p>
                </div>
            @endif

            <x-invoice-copyright />
        </div>

        <div class="voucher-print-controls flex justify-end gap-3 border-t border-(--ui-border) bg-(--ui-surface-alt) px-6 py-4">
            <button
                type="button"
                wire:click="closePrint"
                class="rounded-lg border border-(--ui-border) bg-(--ui-surface) px-5 py-3 text-sm font-semibold text-(--ui-text-secondary) hover:bg-(--ui-surface-alt)"
            >
                إغلاق
            </button>

            <button
                type="button"
                onclick="window.print()"
                class="rounded-lg {{ $isPayment ? 'bg-(--ui-primary) hover:bg-(--ui-primary-hover)' : 'bg-(--ui-success) hover:bg-(--ui-success-hover)' }} px-5 py-3 text-sm font-semibold text-white"
            >
                طباعة
            </button>
            <a href="{{ route('tenant.vouchers.pdf', ['type' => $voucher->type, 'paymentId' => $voucher->id]) }}" class="rounded-lg border border-(--ui-border) bg-(--ui-surface) px-5 py-3 text-sm font-semibold text-(--ui-text-secondary)">تنزيل PDF</a>
        </div>
    </div>
</div>

@endteleport

<style>
    .voucher-print-modal [data-invoice-copyright] { color: var(--ui-text-secondary) !important; }

    @media print {
        html, body {
            display: block !important;
            height: auto !important;
            overflow: visible !important;
        }

        body > :not(.voucher-print-modal) {
            display: none !important;
        }

        .voucher-print-modal {
            display: block !important;
            position: static !important;
            padding: 0 !important;
            background: white !important;
            overflow: visible !important;
        }

        .voucher-print-modal > div {
            max-width: none !important;
            overflow: visible !important;
            border-radius: 0 !important;
            box-shadow: none !important;
        }

        .voucher-print-controls {
            display: none !important;
        }

        #voucher-print-area {
            color: black;
            break-inside: avoid;
        }
    }
</style>
