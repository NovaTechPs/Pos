{{-- An invoice with receipt vouchers moved to another customer: rename the vouchers or delete them. --}}
@if ($showReceiptCustomerModal)
    <div data-receipt-customer-modal class="app-modal-overlay fixed inset-0 z-[120] flex items-center justify-center bg-slate-950/60 p-3" x-data x-trap.inert.noscroll="true" x-on:keydown.escape.prevent.stop="$wire.set('showReceiptCustomerModal', false)">
        <section role="dialog" aria-modal="true" aria-labelledby="receipt-customer-title" x-on:keydown.stop x-on:keydown.escape.prevent="$wire.set('showReceiptCustomerModal', false)" class="w-full max-w-lg rounded-2xl border border-slate-200 bg-white p-6 shadow-2xl" dir="rtl">
            <h2 id="receipt-customer-title" class="text-lg font-black text-slate-900">تغيّر زبون الفاتورة، ماذا نفعل بسند القبض؟</h2>
            <p class="mt-4 text-sm font-semibold leading-7 text-slate-700">
                مرتبط بهذه الفاتورة {{ $receiptCustomerChange['count'] ?? 0 }} سند قبض بمبلغ {{ number_format($receiptCustomerChange['amount'] ?? 0, 2) }}
                باسم «{{ $receiptCustomerChange['from'] ?? '' }}». هل تريد تغيير اسمه إلى «{{ $receiptCustomerChange['to'] ?? '' }}» أم حذفه؟
                عند الحذف تبقى الفاتورة غير مدفوعة على حساب الزبون الجديد.
            </p>
            <div class="mt-6 flex flex-wrap justify-end gap-2">
                <button type="button" wire:click="$set('showReceiptCustomerModal', false)" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-black text-slate-600 hover:bg-slate-50">إلغاء</button>
                @can('accounting.receipt.delete')
                    <button type="button" data-receipt-customer-delete wire:click="answerReceiptCustomer(true)" wire:loading.attr="disabled" class="rounded-lg bg-rose-600 px-4 py-2 text-sm font-black text-white hover:bg-rose-700 disabled:opacity-50">حذف السند</button>
                @endcan
                <button type="button" autofocus data-receipt-customer-move wire:click="answerReceiptCustomer(false)" wire:loading.attr="disabled" class="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-black text-white hover:bg-emerald-700 disabled:opacity-50">تغيير الاسم للزبون الجديد</button>
            </div>
        </section>
    </div>
@endif
