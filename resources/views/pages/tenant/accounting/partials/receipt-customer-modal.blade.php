{{-- An invoice with receipt vouchers moved to another customer: rename the vouchers or delete them. --}}
@if ($showReceiptCustomerModal)
    <div data-receipt-customer-modal class="app-modal-overlay fixed inset-0 z-[120] flex items-center justify-center bg-(--ui-overlay) p-3" x-data x-trap.inert.noscroll="true" x-on:keydown.escape.prevent.stop="$wire.set('showReceiptCustomerModal', false)">
        <section role="dialog" aria-modal="true" aria-labelledby="receipt-customer-title" x-on:keydown.stop x-on:keydown.escape.prevent="$wire.set('showReceiptCustomerModal', false)" class="w-full max-w-lg rounded-lg border border-(--ui-border) bg-(--ui-surface) p-6 shadow-2xl" dir="rtl">
            <h2 id="receipt-customer-title" class="text-lg font-black text-(--ui-text)">تغيّر زبون الفاتورة، ماذا نفعل بسند القبض؟</h2>
            <p class="mt-4 text-sm font-semibold leading-7 text-(--ui-text-secondary)">
                مرتبط بهذه الفاتورة {{ $receiptCustomerChange['count'] ?? 0 }} سند قبض بمبلغ {{ number_format($receiptCustomerChange['amount'] ?? 0, 2) }}
                باسم «{{ $receiptCustomerChange['from'] ?? '' }}». هل تريد تغيير اسمه إلى «{{ $receiptCustomerChange['to'] ?? '' }}» أم حذفه؟
                عند الحذف تبقى الفاتورة غير مدفوعة على حساب الزبون الجديد.
            </p>
            <div class="mt-6 flex flex-wrap justify-end gap-2">
                <button type="button" wire:click="$set('showReceiptCustomerModal', false)" class="rounded-lg border border-(--ui-border) px-4 py-2 text-sm font-black text-(--ui-text-secondary) hover:bg-(--ui-surface-alt)">إلغاء</button>
                @can('accounting.receipt.delete')
                    <button type="button" data-receipt-customer-delete wire:click="answerReceiptCustomer(true)" wire:loading.attr="disabled" class="rounded-lg bg-(--ui-danger) px-4 py-2 text-sm font-black text-white hover:bg-(--ui-danger-hover) disabled:opacity-50">حذف السند</button>
                @endcan
                <button type="button" autofocus data-receipt-customer-move wire:click="answerReceiptCustomer(false)" wire:loading.attr="disabled" class="rounded-lg bg-(--ui-success) px-4 py-2 text-sm font-black text-white hover:bg-(--ui-success-hover) disabled:opacity-50">تغيير الاسم للزبون الجديد</button>
            </div>
        </section>
    </div>
@endif
