@if ($showClearInvoiceModal)
    <div class="fixed inset-0 z-[80] flex items-center justify-center bg-(--ui-overlay) p-3" x-data x-trap.inert.noscroll="true" x-on:keydown.escape.prevent.stop="$wire.cancelInvoiceDialogs()">
        <section role="dialog" aria-modal="true" aria-labelledby="clear-invoice-title" tabindex="-1" x-init="$nextTick(() => $el.querySelector('[data-pos-dialog-default]')?.focus({ preventScroll: true }))" x-on:keydown.stop x-on:keydown.arrow-down.prevent="const actions = [...$el.querySelectorAll('[data-pos-dialog-action]:not(:disabled)')]; const index = actions.indexOf(document.activeElement); if (actions.length) actions[(index + 1) % actions.length].focus()" x-on:keydown.arrow-up.prevent="const actions = [...$el.querySelectorAll('[data-pos-dialog-action]:not(:disabled)')]; const index = actions.indexOf(document.activeElement); if (actions.length) actions[(index - 1 + actions.length) % actions.length].focus()" x-on:keydown.arrow-right.prevent="const actions = [...$el.querySelectorAll('[data-pos-dialog-action]:not(:disabled)')]; const index = actions.indexOf(document.activeElement); if (actions.length) actions[(index + 1) % actions.length].focus()" x-on:keydown.arrow-left.prevent="const actions = [...$el.querySelectorAll('[data-pos-dialog-action]:not(:disabled)')]; const index = actions.indexOf(document.activeElement); if (actions.length) actions[(index - 1 + actions.length) % actions.length].focus()" class="w-full max-w-lg rounded-lg border border-(--ui-warning)/30 bg-(--ui-surface) p-6 shadow-2xl" dir="rtl">
            <div class="flex items-start justify-between gap-3">
                <h2 id="clear-invoice-title" class="text-lg font-black text-(--ui-warning-text)">تأكيد إفراغ الفاتورة</h2>
                <button type="button" wire:click="cancelInvoiceDialogs" aria-label="رجوع إلى الفاتورة (Esc)" title="رجوع إلى الفاتورة (Esc)" class="rounded-lg px-2 text-xl font-black leading-none text-(--ui-text-muted) hover:bg-(--ui-surface-sunken) hover:text-(--ui-text-secondary)">×</button>
            </div>
            <p class="mt-4 text-sm text-(--ui-text-secondary)">احفظ الفاتورة الحالية أو أفرغها لبدء فاتورة جديدة.</p>
            <div class="mt-6 flex gap-3">
                <button type="button" data-pos-dialog-action data-pos-clear-dialog-save wire:click="saveFromClearDialog" wire:loading.attr="disabled" class="flex-1 rounded-lg bg-(--ui-success) px-4 py-3 text-sm font-bold text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ui-success)">حفظ</button>
                <button type="button" data-pos-dialog-action data-pos-dialog-default wire:click="confirmClearCart" wire:loading.attr="disabled" class="flex-1 rounded-lg bg-(--ui-danger) px-4 py-3 text-sm font-bold text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ui-danger)">إفراغ الفاتورة</button>
            </div>
        </section>
    </div>
@endif

@include('pages.tenant.accounting.partials.receipt-customer-modal')
@include('pages.tenant.pos.partials.convert-to-quote-modal')

<x-return-shortage-dialog :shortages="$returnShortages" />

@if ($showDeleteReceiptsModal)
    <div data-pos-delete-receipts-modal class="fixed inset-0 z-[80] flex items-center justify-center bg-(--ui-overlay) p-3" x-data x-trap.inert.noscroll="true" x-on:keydown.escape.prevent.stop="$wire.set('showDeleteReceiptsModal', false)">
        <section role="dialog" aria-modal="true" aria-labelledby="delete-receipts-title" x-on:keydown.stop class="w-full max-w-lg rounded-lg border border-(--ui-danger)/30 bg-(--ui-surface) p-6 shadow-2xl" dir="rtl">
            <div class="flex items-start justify-between gap-3">
                <h2 id="delete-receipts-title" class="text-lg font-black text-(--ui-danger-text)">حذف سندات القبض؟</h2>
                <button type="button" wire:click="$set('showDeleteReceiptsModal', false)" aria-label="إلغاء (Esc)" title="إلغاء (Esc)" class="rounded-lg px-2 text-xl font-black leading-none text-(--ui-text-muted) hover:bg-(--ui-surface-sunken) hover:text-(--ui-text-secondary)">×</button>
            </div>
            <p class="mt-4 text-sm text-(--ui-text-secondary)">
                مرتبط بهذه الفاتورة {{ $deleteReceiptsCount }} سند قبض بمبلغ {{ number_format($deleteReceiptsAmount, 2) }}. هل تريد حذفها مع الفاتورة؟
                إذا اخترت «لا» تبقى سندات عادية للزبون غير مرتبطة بأي فاتورة.
            </p>
            <div class="mt-6 flex gap-3">
                <button type="button" wire:click="$set('showDeleteReceiptsModal', false)" class="rounded-lg border border-(--ui-border) bg-(--ui-surface) px-4 py-3 text-sm font-bold text-(--ui-text-secondary)">إلغاء</button>
                <button type="button" data-pos-delete-keep-receipts wire:click="deleteInvoice(false)" wire:loading.attr="disabled" class="flex-1 rounded-lg border border-(--ui-border-strong) bg-(--ui-surface) px-4 py-3 text-sm font-bold text-(--ui-text)">لا، أبقِ السندات</button>
                <button type="button" data-pos-delete-with-receipts wire:click="deleteInvoice(true)" wire:loading.attr="disabled" class="flex-1 rounded-lg bg-(--ui-danger) px-4 py-3 text-sm font-bold text-white">نعم، احذف السندات</button>
            </div>
        </section>
    </div>
@endif

@if ($showHoldNotesModal)
    <div class="fixed inset-0 z-[80] flex items-center justify-center bg-(--ui-overlay) p-3" x-data x-trap.inert.noscroll="true" x-on:keydown.escape.prevent.stop="$wire.cancelInvoiceDialogs()">
        <section role="dialog" aria-modal="true" aria-labelledby="hold-note-title" x-on:keydown.stop class="w-full max-w-lg rounded-lg bg-(--ui-surface) p-6 shadow-2xl" dir="rtl">
            <h2 id="hold-note-title" class="text-lg font-black text-(--ui-text)">ملاحظة الفاتورة المعلقة</h2>
            <form wire:submit="confirmHoldInvoice">
                <label for="hold-invoice-note" class="mt-4 block text-sm text-(--ui-text-secondary)">اكتب ملاحظة لتمييز الفاتورة في قائمة المعلقات</label>
                <textarea id="hold-invoice-note" wire:model="holdNotes" maxlength="500" rows="3" autofocus class="mt-2 w-full rounded-lg border border-(--ui-border) bg-(--ui-surface) p-3 text-sm" placeholder="اسم الزبون أو وصف الفاتورة..."></textarea>
                @error('holdNotes') <p role="alert" class="mt-2 text-sm text-(--ui-danger-text)">{{ $message }}</p> @enderror
                <div class="mt-6 flex gap-3">
                    <button type="button" wire:click="cancelInvoiceDialogs" class="flex-1 rounded-lg border border-(--ui-border) bg-(--ui-surface) px-4 py-3 text-sm font-bold text-(--ui-text-secondary)">إلغاء</button>
                    <button type="submit" wire:loading.attr="disabled" class="flex-1 rounded-lg bg-(--ui-primary) px-4 py-3 text-sm font-bold text-white">تعليق الفاتورة</button>
                </div>
            </form>
        </section>
    </div>
@endif
