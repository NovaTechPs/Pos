{{-- Asked before leaving an invoice that may hold unsaved work: save it, empty it, or go back (× or Esc). --}}
<div class="fixed inset-0 z-[95] flex items-center justify-center bg-slate-950/60 p-3" x-data x-trap.inert.noscroll="true"
    x-on:keydown.escape.prevent.stop="$wire.cancelNewInvoiceDialog()">
    <section role="dialog" aria-modal="true" aria-labelledby="new-invoice-dialog-title" tabindex="-1" data-new-invoice-dialog dir="rtl"
        x-init="$nextTick(() => $el.querySelector('[data-dialog-default]')?.focus({ preventScroll: true }))"
        x-on:keydown.stop
        x-on:keydown.arrow-left.prevent="const actions = [...$el.querySelectorAll('[data-dialog-action]:not(:disabled)')]; const index = actions.indexOf(document.activeElement); if (actions.length) actions[(index + 1) % actions.length].focus()"
        x-on:keydown.arrow-right.prevent="const actions = [...$el.querySelectorAll('[data-dialog-action]:not(:disabled)')]; const index = actions.indexOf(document.activeElement); if (actions.length) actions[(index - 1 + actions.length) % actions.length].focus()"
        class="w-full max-w-lg rounded-2xl border border-amber-200 bg-white p-6 shadow-2xl">
        <div class="flex items-start justify-between gap-3">
            <h2 id="new-invoice-dialog-title" class="text-lg font-black text-amber-800">تأكيد إفراغ الفاتورة</h2>
            <button type="button" wire:click="cancelNewInvoiceDialog" aria-label="رجوع إلى الفاتورة (Esc)" title="رجوع إلى الفاتورة (Esc)" class="rounded-lg px-2 text-xl font-black leading-none text-slate-400 hover:bg-slate-100 hover:text-slate-600">×</button>
        </div>
        <p class="mt-4 text-sm text-slate-700">احفظ الفاتورة الحالية أو أفرغها لبدء فاتورة جديدة.</p>
        <div class="mt-6 flex gap-3">
            <button type="button" data-dialog-action data-new-invoice-save wire:click="saveAndStartNewInvoice" wire:loading.attr="disabled" class="flex-1 rounded-xl bg-emerald-600 px-4 py-3 text-sm font-bold text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-800 disabled:opacity-50">حفظ</button>
            <button type="button" data-dialog-action data-dialog-default data-new-invoice-discard wire:click="discardAndStartNewInvoice" wire:loading.attr="disabled" class="flex-1 rounded-xl bg-rose-600 px-4 py-3 text-sm font-bold text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-rose-800 disabled:opacity-50">إفراغ الفاتورة</button>
        </div>
    </section>
</div>
