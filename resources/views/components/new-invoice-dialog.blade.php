{{-- Asked before leaving an invoice that may hold unsaved work: save it, empty it, or go back (× or Esc). --}}
<div class="fixed inset-0 z-[95] flex items-center justify-center bg-(--ui-overlay) p-3" x-data x-trap.inert.noscroll="true"
    x-on:keydown.escape.prevent.stop="$wire.cancelNewInvoiceDialog()">
    <section role="dialog" aria-modal="true" aria-labelledby="new-invoice-dialog-title" tabindex="-1" data-new-invoice-dialog dir="rtl"
        x-init="$nextTick(() => $el.querySelector('[data-dialog-default]')?.focus({ preventScroll: true }))"
        x-on:keydown.stop
        x-on:keydown.arrow-left.prevent="const actions = [...$el.querySelectorAll('[data-dialog-action]:not(:disabled)')]; const index = actions.indexOf(document.activeElement); if (actions.length) actions[(index + 1) % actions.length].focus()"
        x-on:keydown.arrow-right.prevent="const actions = [...$el.querySelectorAll('[data-dialog-action]:not(:disabled)')]; const index = actions.indexOf(document.activeElement); if (actions.length) actions[(index - 1 + actions.length) % actions.length].focus()"
        class="w-full max-w-lg rounded-lg border border-(--ui-warning)/30 bg-(--ui-surface) p-6 shadow-2xl">
        <div class="flex items-start justify-between gap-3">
            <h2 id="new-invoice-dialog-title" class="text-lg font-black text-(--ui-warning-text)">تأكيد إفراغ الفاتورة</h2>
            <button type="button" wire:click="cancelNewInvoiceDialog" aria-label="رجوع إلى الفاتورة (Esc)" title="رجوع إلى الفاتورة (Esc)" class="rounded-lg px-2 text-xl font-black leading-none text-(--ui-text-muted) hover:bg-(--ui-surface-sunken) hover:text-(--ui-text-secondary)">×</button>
        </div>
        <p class="mt-4 text-sm text-(--ui-text-secondary)">احفظ الفاتورة الحالية أو أفرغها لبدء فاتورة جديدة.</p>
        <div class="mt-6 flex gap-3">
            <button type="button" data-dialog-action data-new-invoice-save wire:click="saveAndStartNewInvoice" wire:loading.attr="disabled" class="flex-1 rounded-lg bg-(--ui-success) px-4 py-3 text-sm font-bold text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ui-success) disabled:opacity-50">حفظ</button>
            <button type="button" data-dialog-action data-dialog-default data-new-invoice-discard wire:click="discardAndStartNewInvoice" wire:loading.attr="disabled" class="flex-1 rounded-lg bg-(--ui-danger) px-4 py-3 text-sm font-bold text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ui-danger) disabled:opacity-50">إفراغ الفاتورة</button>
        </div>
    </section>
</div>
