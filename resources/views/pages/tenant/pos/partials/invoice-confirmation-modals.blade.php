@if ($showClearInvoiceModal)
    <div class="fixed inset-0 z-[80] flex items-center justify-center bg-slate-950/60 p-3" x-data x-trap.inert.noscroll="true" x-on:keydown.escape.prevent.stop="$wire.cancelInvoiceDialogs()">
        <section role="dialog" aria-modal="true" aria-labelledby="clear-invoice-title" tabindex="-1" x-init="$nextTick(() => $el.querySelector('[data-pos-dialog-default]')?.focus({ preventScroll: true }))" x-on:keydown.stop x-on:keydown.arrow-down.prevent="const actions = [...$el.querySelectorAll('[data-pos-dialog-action]:not(:disabled)')]; const index = actions.indexOf(document.activeElement); if (actions.length) actions[(index + 1) % actions.length].focus()" x-on:keydown.arrow-up.prevent="const actions = [...$el.querySelectorAll('[data-pos-dialog-action]:not(:disabled)')]; const index = actions.indexOf(document.activeElement); if (actions.length) actions[(index - 1 + actions.length) % actions.length].focus()" x-on:keydown.arrow-right.prevent="const actions = [...$el.querySelectorAll('[data-pos-dialog-action]:not(:disabled)')]; const index = actions.indexOf(document.activeElement); if (actions.length) actions[(index + 1) % actions.length].focus()" x-on:keydown.arrow-left.prevent="const actions = [...$el.querySelectorAll('[data-pos-dialog-action]:not(:disabled)')]; const index = actions.indexOf(document.activeElement); if (actions.length) actions[(index - 1 + actions.length) % actions.length].focus()" class="w-full max-w-lg rounded-2xl border border-amber-200 bg-white p-6 shadow-2xl" dir="rtl">
            <div class="flex items-start justify-between gap-3">
                <h2 id="clear-invoice-title" class="text-lg font-black text-amber-800">تأكيد إفراغ الفاتورة</h2>
                <button type="button" wire:click="cancelInvoiceDialogs" aria-label="رجوع إلى الفاتورة (Esc)" title="رجوع إلى الفاتورة (Esc)" class="rounded-lg px-2 text-xl font-black leading-none text-slate-400 hover:bg-slate-100 hover:text-slate-600">×</button>
            </div>
            <p class="mt-4 text-sm text-slate-700">احفظ الفاتورة الحالية أو أفرغها لبدء فاتورة جديدة.</p>
            <div class="mt-6 flex gap-3">
                <button type="button" data-pos-dialog-action data-pos-clear-dialog-save wire:click="saveFromClearDialog" wire:loading.attr="disabled" class="flex-1 rounded-xl bg-emerald-600 px-4 py-3 text-sm font-bold text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-800">حفظ</button>
                <button type="button" data-pos-dialog-action data-pos-dialog-default wire:click="confirmClearCart" wire:loading.attr="disabled" class="flex-1 rounded-xl bg-rose-600 px-4 py-3 text-sm font-bold text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-rose-800">إفراغ الفاتورة</button>
            </div>
        </section>
    </div>
@endif

@include('pages.tenant.accounting.partials.receipt-customer-modal')

@if ($showDeleteReceiptsModal)
    <div data-pos-delete-receipts-modal class="fixed inset-0 z-[80] flex items-center justify-center bg-slate-950/60 p-3" x-data x-trap.inert.noscroll="true" x-on:keydown.escape.prevent.stop="$wire.set('showDeleteReceiptsModal', false)">
        <section role="dialog" aria-modal="true" aria-labelledby="delete-receipts-title" x-on:keydown.stop class="w-full max-w-lg rounded-2xl border border-rose-200 bg-white p-6 shadow-2xl" dir="rtl">
            <div class="flex items-start justify-between gap-3">
                <h2 id="delete-receipts-title" class="text-lg font-black text-rose-800">حذف سندات القبض؟</h2>
                <button type="button" wire:click="$set('showDeleteReceiptsModal', false)" aria-label="إلغاء (Esc)" title="إلغاء (Esc)" class="rounded-lg px-2 text-xl font-black leading-none text-slate-400 hover:bg-slate-100 hover:text-slate-600">×</button>
            </div>
            <p class="mt-4 text-sm text-slate-700">
                مرتبط بهذه الفاتورة {{ $deleteReceiptsCount }} سند قبض بمبلغ {{ number_format($deleteReceiptsAmount, 2) }}. هل تريد حذفها مع الفاتورة؟
                إذا اخترت «لا» تبقى سندات عادية للزبون غير مرتبطة بأي فاتورة.
            </p>
            <div class="mt-6 flex gap-3">
                <button type="button" wire:click="$set('showDeleteReceiptsModal', false)" class="rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm font-bold text-slate-700">إلغاء</button>
                <button type="button" data-pos-delete-keep-receipts wire:click="deleteInvoice(false)" wire:loading.attr="disabled" class="flex-1 rounded-xl border border-slate-300 bg-white px-4 py-3 text-sm font-bold text-slate-800">لا، أبقِ السندات</button>
                <button type="button" data-pos-delete-with-receipts wire:click="deleteInvoice(true)" wire:loading.attr="disabled" class="flex-1 rounded-xl bg-rose-600 px-4 py-3 text-sm font-bold text-white">نعم، احذف السندات</button>
            </div>
        </section>
    </div>
@endif

@if ($showHoldNotesModal)
    <div class="fixed inset-0 z-[80] flex items-center justify-center bg-slate-950/60 p-3" x-data x-trap.inert.noscroll="true" x-on:keydown.escape.prevent.stop="$wire.cancelInvoiceDialogs()">
        <section role="dialog" aria-modal="true" aria-labelledby="hold-note-title" x-on:keydown.stop class="w-full max-w-lg rounded-2xl bg-white p-6 shadow-2xl" dir="rtl">
            <h2 id="hold-note-title" class="text-lg font-black text-slate-900">ملاحظة الفاتورة المعلقة</h2>
            <form wire:submit="confirmHoldInvoice">
                <label for="hold-invoice-note" class="mt-4 block text-sm text-slate-700">اكتب ملاحظة لتمييز الفاتورة في قائمة المعلقات</label>
                <textarea id="hold-invoice-note" wire:model="holdNotes" maxlength="500" rows="3" autofocus class="mt-2 w-full rounded-xl border border-slate-200 bg-white p-3 text-sm" placeholder="اسم الزبون أو وصف الفاتورة..."></textarea>
                @error('holdNotes') <p role="alert" class="mt-2 text-sm text-rose-700">{{ $message }}</p> @enderror
                <div class="mt-6 flex gap-3">
                    <button type="button" wire:click="cancelInvoiceDialogs" class="flex-1 rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm font-bold text-slate-700">إلغاء</button>
                    <button type="submit" wire:loading.attr="disabled" class="flex-1 rounded-xl bg-indigo-600 px-4 py-3 text-sm font-bold text-white">تعليق الفاتورة</button>
                </div>
            </form>
        </section>
    </div>
@endif
