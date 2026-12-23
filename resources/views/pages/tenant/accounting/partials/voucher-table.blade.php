@php
    $isPayment = $mode === 'payment';
    $partyLabel = $isPayment ? 'المورد / الجهة' : 'الزبون / الجهة';
    $voucherLabel = $isPayment ? 'سند صرف' : 'سند قبض';
    $emptyTitle = $isPayment ? 'لا توجد سندات صرف' : 'لا توجد سندات قبض';
    $emptyDescription = $isPayment ? 'أنشئ أول سند صرف لتظهر حركات الموردين والجهات هنا.' : 'أنشئ أول سند قبض لتظهر المقبوضات وحركات الزباين هنا.';
    $methodLabels = [
        'cash' => 'نقدي',
        'card' => 'بطاقة',
        'bank_transfer' => 'تحويل بنكي',
        'bank' => 'تحويل بنكي',
        'cheque' => 'شيك',
        'check' => 'شيك',
    ];
@endphp

<div data-voucher-workspace data-search-nav class="mx-auto w-full max-w-[1600px] p-4 sm:p-6 lg:p-8" dir="rtl">
    <header class="mb-3 flex flex-col gap-3 rounded-lg border border-wp-border bg-(--ui-surface) px-4 py-3 shadow-sm lg:flex-row lg:items-center lg:justify-between">
        <div class="min-w-0">
            <div class="mb-1 flex items-center gap-2 text-xs font-bold text-wp-text-muted">
                <span>الرئيسية</span><span>/</span><span>السندات المالية</span>
            </div>
            <div class="flex items-center gap-3">
                <span class="inline-flex size-11 shrink-0 items-center justify-center rounded-lg bg-wp-primary-soft text-wp-primary"><flux:icon name="document-text" class="size-6" /></span>
                <div>
                    <h1 class="text-lg font-bold text-wp-text">{{ $title }}</h1>
                    <p class="mt-0.5 text-sm text-wp-text-muted">{{ $subtitle }}</p>
                </div>
            </div>
        </div>

        <button type="button" wire:click="openCreate" class="wp-btn wp-btn-primary shrink-0">
            <flux:icon name="plus" class="size-5" />{{ $createLabel }}
        </button>
    </header>

    <section class="mb-3 rounded-lg border border-wp-border bg-(--ui-surface) p-3 shadow-sm" aria-label="فلاتر {{ $voucherLabel }}">
        <div class="grid grid-cols-1 items-end gap-3 md:grid-cols-2 xl:grid-cols-[minmax(260px,1.8fr)_repeat(3,minmax(150px,1fr))_auto]">
            <label class="block">
                <span class="wp-label mb-1 block">بحث سريع</span>
                <span class="relative block">
                    <flux:icon name="magnifying-glass" class="pointer-events-none absolute end-3 top-1/2 size-4 -translate-y-1/2 text-wp-text-muted" />
                    <input type="search" data-search-input wire:model.live.debounce.300ms="tableSearch" placeholder="ابحث برقم السند أو اسم {{ $partyLabel }} أو الهاتف..." class="wp-input pe-9 font-semibold">
                </span>
            </label>
            <label class="block">
                <span class="wp-label mb-1 block">من تاريخ</span>
                <input type="date" wire:model.live="filterDateFrom" class="wp-input font-semibold">
            </label>
            <label class="block">
                <span class="wp-label mb-1 block">إلى تاريخ</span>
                <input type="date" wire:model.live="filterDateTo" class="wp-input font-semibold">
            </label>
            <label class="block">
                <span class="wp-label mb-1 block">طريقة الدفع</span>
                <select wire:model.live="filterMethod" class="wp-select font-semibold">
                    <option value="">الكل</option><option value="cash">نقدي</option><option value="card">بطاقة</option><option value="bank_transfer">تحويل بنكي</option><option value="cheque">شيك</option>
                </select>
            </label>
            <details class="relative self-end" data-voucher-advanced-filters>
                <summary class="wp-btn wp-btn-soft cursor-pointer list-none"><span>فلاتر متقدمة</span><span class="text-lg leading-none">⌄</span></summary>
                <div class="absolute end-0 z-20 mt-2 grid w-[min(92vw,420px)] grid-cols-1 gap-3 rounded-lg border border-wp-border bg-(--ui-surface) p-3 shadow-xl sm:grid-cols-2">
                    <label class="wp-label">مصدر السند
                        <select wire:model.live="filterSource" class="wp-select mt-1 font-semibold"><option value="">الكل</option><option value="invoice">مرتبط بفاتورة</option><option value="manual">سند مستقل</option></select>
                    </label>
                    <label class="wp-label">المبلغ من<input type="number" min="0" step="0.01" wire:model.live.debounce.300ms="filterMinAmount" class="wp-input wp-input-number mt-1"></label>
                    <label class="wp-label">المبلغ إلى<input type="number" min="0" step="0.01" wire:model.live.debounce.300ms="filterMaxAmount" class="wp-input wp-input-number mt-1"></label>
                    <button type="button" wire:click="clearVoucherFilters" class="wp-btn wp-btn-secondary mt-auto">إعادة التعيين</button>
                </div>
            </details>
        </div>
    </section>

    @if (($deletedVoucherNumber ?? null) !== null)
        <x-deleted-number-notice class="mb-3" :message="'السند '.$deletedVoucherNumber.' محذوف.'" />
    @endif

    <section class="overflow-hidden rounded-lg border border-wp-border bg-(--ui-surface) shadow-sm">
        @if ($items->count())
            <div class="app-table-scroll overflow-x-auto" role="region" aria-label="جدول {{ $title }} — اسحب لعرض بقية الأعمدة" tabindex="0">
                <table class="w-full min-w-[980px] text-right">
                    <thead data-wp-table-head class="bg-wp-navy">
                        <tr>
                            <th class="px-4 py-2.5 text-xs font-bold text-white">رقم السند</th>
                            <th class="px-4 py-2.5 text-xs font-bold text-white">{{ $partyLabel }}</th>
                            <th class="px-4 py-2.5 text-xs font-bold text-white">التاريخ</th>
                            <th class="px-4 py-2.5 text-xs font-bold text-white">الطريقة</th>
                            <th class="px-4 py-2.5 text-xs font-bold text-white">المبلغ</th>
                            <th class="px-4 py-2.5 text-xs font-bold text-white">الرصيد الحالي</th>
                            <th class="px-4 py-2.5 text-center text-xs font-bold text-white">إجراءات</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-(--ui-border)">
                        @foreach ($items as $item)
                            @php
                                $method = $methodLabels[$item->payment_method] ?? ($item->payment_method ?: '-');
                                $linkedDocument = $item->order_id ? ($item->linked_invoice_number ?? ('#'.$item->order_id)) : ($item->purchase_id ? 'فاتورة مشتريات #'.$item->purchase_id : 'سند مستقل');
                            @endphp
                            <tr data-search-option wire:key="{{ $mode }}-voucher-{{ $item->id }}" class="group transition hover:bg-wp-primary-soft">
                                <td class="px-4 py-2.5 align-top"><p class="font-mono text-sm font-black text-(--ui-text)" dir="ltr">{{ $item->voucher_number }}</p><p class="mt-1 text-xs font-medium text-(--ui-text-muted)">{{ $linkedDocument }}</p></td>
                                <td class="px-4 py-2.5">
                                    <div class="flex min-w-[180px] items-center gap-3">
                                        <span class="inline-flex size-9 shrink-0 items-center justify-center rounded-full bg-(--ui-surface-sunken) text-(--ui-text-muted)"><flux:icon name="user" class="size-4" /></span>
                                        <div class="min-w-0"><p class="truncate text-sm font-bold text-(--ui-text)">{{ $item->accountName() }}</p>@if ($item->party?->phone)<p class="mt-0.5 text-xs text-(--ui-text-muted)" dir="ltr">{{ $item->party->phone }}</p>@endif</div>
                                    </div>
                                </td>
                                <td class="px-4 py-2.5 text-sm font-semibold text-(--ui-text-secondary)">{{ optional($item->payment_date)->format('Y-m-d') ?: '-' }}</td>
                                <td class="px-4 py-2.5"><span class="wp-badge wp-badge-primary">{{ $method }}</span></td>
                                <td class="px-4 py-2.5"><span class="font-mono text-base font-black text-wp-text" dir="ltr">{{ number_format((float) $item->amount, 2) }}</span></td>
                                <td class="px-4 py-2.5"><span class="text-sm font-bold text-(--ui-text-secondary)" dir="ltr">{{ $item->party ? number_format((float) $item->party->current_balance, 2) : '—' }}</span></td>
                                <td class="px-4 py-2.5">
                                    <div class="flex items-center justify-center gap-1.5">
                                        @if (!$item->purchase_return_id && $item->order?->type !== 'return')
                                            <button type="button" data-search-open wire:click="editVoucherNow({{ $item->id }})" title="تعديل" class="inline-flex size-9 items-center justify-center rounded-lg text-(--ui-text-muted) transition hover:bg-(--ui-primary-soft) hover:text-(--ui-primary-text)"><flux:icon name="pencil-square" class="size-4" /></button>
                                        @endif
                                        <a href="{{ route('tenant.vouchers.pdf', ['type' => $item->type, 'paymentId' => $item->id]) }}" class="inline-flex h-9 items-center gap-1 rounded-lg bg-(--ui-surface-sunken) px-2.5 text-xs font-bold text-(--ui-text-secondary) transition hover:bg-(--ui-border)">PDF</a>
                                        <button type="button" wire:click="print({{ $item->id }})" title="طباعة السند" aria-label="طباعة السند" class="inline-flex size-9 items-center justify-center rounded-lg text-(--ui-text-secondary) transition hover:bg-(--ui-surface-sunken)"><flux:icon name="printer" class="size-4" /></button>
                                        <button type="button" wire:click="sendWhatsapp({{ $item->id }})" title="إرسال واتساب" class="inline-flex size-9 items-center justify-center rounded-lg text-(--ui-text-muted) transition hover:bg-(--ui-success-soft) hover:text-(--ui-success-text)"><flux:icon name="chat-bubble-left-right" class="size-4" /></button>
                                        @if (!$item->purchase_return_id && $item->order?->type !== 'return' && auth()->user()->can($mode === 'payment' ? 'accounting.voucher.delete' : 'accounting.receipt.delete'))
                                            <button type="button" data-voucher-row-delete wire:click="confirmDelete({{ $item->id }})" title="حذف" class="inline-flex size-9 items-center justify-center rounded-lg text-(--ui-danger-text) transition hover:bg-(--ui-danger-soft) hover:text-(--ui-danger-text)"><flux:icon name="trash" class="size-4" /></button>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="flex flex-col gap-3 border-t border-(--ui-border) px-4 py-2.5 text-sm text-(--ui-text-muted) sm:flex-row sm:items-center sm:justify-between">
                <p>عرض {{ $items->firstItem() }} إلى {{ $items->lastItem() }} من أصل {{ $items->total() }} سند</p><div>{{ $items->links() }}</div>
            </div>
        @else
            <div class="flex min-h-[360px] flex-col items-center justify-center px-6 text-center">
                <span class="inline-flex size-16 items-center justify-center rounded-lg bg-wp-primary-soft text-wp-primary"><flux:icon name="document-text" class="size-8" /></span>
                <h2 class="mt-5 text-lg font-black text-(--ui-text)">{{ $emptyTitle }}</h2>
                <p class="mt-2 max-w-md text-sm leading-6 text-(--ui-text-muted)">{{ $emptyDescription }}</p>
                <button type="button" wire:click="openCreate" class="wp-btn wp-btn-primary mt-5"><flux:icon name="plus" class="size-5" />{{ $createLabel }}</button>
            </div>
        @endif
    </section>
</div>
