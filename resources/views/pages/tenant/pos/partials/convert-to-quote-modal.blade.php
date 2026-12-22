{{-- A saved invoice turned into a quotation: the user chooses whether the invoice stays or is cancelled. --}}
@if ($showConvertToQuoteModal)
    <div data-convert-to-quote-modal class="app-modal-overlay fixed inset-0 z-[120] flex items-center justify-center bg-(--ui-overlay) p-3" x-data x-trap.inert.noscroll="true" x-on:keydown.escape.prevent.stop="$wire.set('showConvertToQuoteModal', false)">
        <section role="dialog" aria-modal="true" aria-labelledby="convert-to-quote-title" x-on:keydown.stop x-on:keydown.escape.prevent="$wire.set('showConvertToQuoteModal', false)" class="w-full max-w-lg rounded-lg border border-(--ui-border) bg-(--ui-surface) p-6 shadow-2xl" dir="rtl">
            <h2 id="convert-to-quote-title" class="text-lg font-black text-(--ui-text)">تحويل الفاتورة {{ $quoteSource['number'] ?? '' }} إلى عرض سعر</h2>
            @if ($quoteCustomerId)
                <p class="mt-4 text-sm font-semibold leading-7 text-(--ui-text-secondary)">
                    يُحفظ عرض السعر في «الطلبيات» باسم «{{ $quoteSource['customer'] ?? '' }}» بنفس الأصناف والأسعار. ماذا نفعل بالفاتورة؟
                    عند إلغائها يرجع مخزونها ويتعدّل رصيد الزبون.
                </p>
                @if (($quoteSource['discount'] ?? 0) > 0 || ($quoteSource['delivery'] ?? 0) > 0)
                    <p data-quote-leaves-out class="mt-2 text-sm font-bold text-(--ui-warning-text)">خصم الفاتورة والتوصيل لا يُحفظان في عرض السعر.</p>
                @endif
            @else
                <label for="quote-customer-search" class="mt-4 block text-sm font-semibold text-(--ui-text-secondary)">الفاتورة بلا زبون محفوظ. اختر زبون عرض السعر:</label>
                <input id="quote-customer-search" type="search" wire:model.live.debounce.300ms="quoteCustomerSearch" autofocus autocomplete="off" placeholder="اسم الزبون أو هاتفه" class="mt-2 w-full rounded-lg border border-(--ui-border) bg-(--ui-surface) p-3 text-sm">
                <div class="mt-2 max-h-64 overflow-y-auto">
                    @forelse ($this->quoteCustomerResults() as $quoteCustomer)
                        <button type="button" wire:key="quote-customer-{{ $quoteCustomer->id }}" wire:click="pickQuoteCustomer({{ $quoteCustomer->id }})" class="flex w-full items-center justify-between gap-2 rounded-lg px-3 py-2 text-right text-sm font-bold text-(--ui-text) hover:bg-(--ui-surface-alt)">
                            <span>{{ $quoteCustomer->name }}</span><span dir="ltr" class="text-xs text-(--ui-text-muted)">{{ $quoteCustomer->phone }}</span>
                        </button>
                    @empty
                        <p class="px-3 py-2 text-sm text-(--ui-text-muted)">لا يوجد زبون مطابق.</p>
                    @endforelse
                </div>
            @endif
            <div class="mt-6 flex flex-wrap justify-end gap-2">
                <button type="button" wire:click="$set('showConvertToQuoteModal', false)" class="rounded-lg border border-(--ui-border) px-4 py-2 text-sm font-black text-(--ui-text-secondary) hover:bg-(--ui-surface-alt)">رجوع</button>
                @if ($quoteCustomerId)
                    @can('sales_invoices.delete')
                        <button type="button" data-quote-cancel-invoice wire:click="convertToQuote(true)" wire:loading.attr="disabled" class="rounded-lg bg-(--ui-danger) px-4 py-2 text-sm font-black text-white hover:bg-(--ui-danger-hover) disabled:opacity-50">تحويل وإلغاء الفاتورة</button>
                    @endcan
                    <button type="button" autofocus data-quote-keep-invoice wire:click="convertToQuote(false)" wire:loading.attr="disabled" class="rounded-lg bg-(--ui-success) px-4 py-2 text-sm font-black text-white hover:bg-(--ui-success-hover) disabled:opacity-50">تحويل وإبقاء الفاتورة</button>
                @endif
            </div>
        </section>
    </div>
@endif
