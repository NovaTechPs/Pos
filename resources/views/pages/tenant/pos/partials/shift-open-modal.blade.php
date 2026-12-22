@if ($showOpenShiftModal)
    <div class="fixed inset-0 z-[60] flex items-center justify-center bg-(--ui-overlay) p-4" x-data x-trap.inert.noscroll.noautofocus="true" x-init="$nextTick(() => $el.querySelector('[data-pos-dialog-initial-focus]')?.focus({ preventScroll: true }))" x-on:keydown.escape.prevent.stop="$wire.cancelOpenShift()">
        <div class="w-full max-w-md overflow-hidden rounded-lg bg-(--ui-surface) shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="pos-shift-open-title" aria-describedby="pos-shift-open-help">
            <div class="bg-(--ui-success) p-4 text-white">
                <div id="pos-shift-open-title" class="flex items-center gap-1.5 text-sm font-black"><flux:icon.lock-open class="size-4" aria-hidden="true" /> فتح الشيفت</div>
                <div id="pos-shift-open-help" class="mt-1 text-xs font-bold text-white">الشيفت مرتبط بالمستخدم والفرع الحالي وسيبقى معروفاً بعد تحديث الصفحة.</div>
            </div>
            <div class="space-y-4 p-4">
                <div>
                    <label for="pos-opening-cash" class="mb-1 block text-xs font-black text-(--ui-text-secondary)">الرصيد الافتتاحي للصندوق</label>
                    <input id="pos-opening-cash" data-pos-dialog-initial-focus wire:model="opening_cash" type="number" step="0.01" min="0" max="9999999999.99" inputmode="decimal" class="w-full rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) px-3 py-3 text-center font-mono text-xl font-black focus:border-(--ui-success) focus:outline-none">
                    @error('opening_cash')
                        <div class="mt-1 text-xs font-bold text-(--ui-danger-text)">{{ $message }}</div>
                    @enderror
                </div>
                <div>
                    <label for="pos-shift-open-notes" class="mb-1 block text-xs font-black text-(--ui-text-secondary)">ملاحظة</label>
                    <textarea id="pos-shift-open-notes" wire:model="shift_notes" maxlength="5000" rows="2" class="w-full rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) px-3 py-2 text-xs font-bold focus:border-(--ui-success) focus:outline-none"></textarea>
                    @error('shift_notes')
                        <div class="mt-1 text-xs font-bold text-(--ui-danger-text)">{{ $message }}</div>
                    @enderror
                </div>
                <div class="grid grid-cols-2 gap-2">
                    <button type="button" wire:click="openShift" wire:loading.attr="disabled" wire:target="openShift" class="rounded-lg bg-(--ui-success) px-3 py-3 text-xs font-black text-white disabled:cursor-wait disabled:opacity-60">
                        <span wire:loading.remove wire:target="openShift">بدء الشيفت</span>
                        <span wire:loading wire:target="openShift">جارٍ فتح الشيفت...</span>
                    </button>
                    <button type="button" wire:click="cancelOpenShift" class="rounded-lg bg-(--ui-surface-sunken) px-3 py-3 text-xs font-black text-(--ui-text-secondary)">إلغاء</button>
                </div>
            </div>
        </div>
    </div>
@endif
