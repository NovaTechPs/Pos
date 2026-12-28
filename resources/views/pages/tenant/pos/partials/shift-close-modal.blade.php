@if ($showCloseShiftModal)
    @php $difference = round((float) $actual_cash - (float) $shift_expected_cash, 2); @endphp
    <div class="fixed inset-0 z-[60] flex items-center justify-center bg-(--ui-overlay) p-4" x-data x-trap.inert.noscroll.noautofocus="true" x-init="$nextTick(() => $el.querySelector('[data-pos-dialog-initial-focus]')?.focus({ preventScroll: true }))" x-on:keydown.escape.prevent.stop="$wire.cancelCloseShift()">
        <div class="w-full max-w-lg overflow-hidden rounded-lg bg-(--ui-surface) shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="pos-shift-close-title" aria-describedby="pos-shift-close-help">
            <div class="bg-wp-navy p-4 text-white">
                <div id="pos-shift-close-title" class="flex items-center gap-1.5 text-sm font-black"><flux:icon.lock-closed class="size-4" aria-hidden="true" /> إغلاق الشيفت وتسوية الصندوق</div>
                <div id="pos-shift-close-help" class="mt-1 text-xs font-bold text-white/75">راجع حركة النقد ثم أدخل المبلغ الفعلي الموجود في الدرج.</div>
            </div>
            <div class="space-y-3 p-4">
                @if ($errorMessage)
                    <div role="alert" class="rounded-lg border border-(--ui-danger)/30 bg-(--ui-danger-soft) px-3 py-2 text-xs font-bold text-(--ui-danger-text)">{{ $errorMessage }}</div>
                @endif
                <div class="grid grid-cols-2 gap-2">
                    <div class="rounded-lg bg-(--ui-surface-alt) p-3"><div class="text-xs font-bold text-(--ui-text-muted)">افتتاحي</div><div class="mt-1 font-mono font-black">{{ number_format($shift_opening_cash, 2) }}</div></div>
                    <div class="rounded-lg bg-(--ui-success-soft) p-3"><div class="text-xs font-bold text-(--ui-success-text)">قبض نقدي</div><div class="mt-1 font-mono font-black text-(--ui-success-text)">{{ number_format($shift_cash_receipts, 2) }}</div></div>
                    <div class="rounded-lg bg-(--ui-danger-soft) p-3"><div class="text-xs font-bold text-(--ui-danger-text)">صرف نقدي</div><div class="mt-1 font-mono font-black text-(--ui-danger-text)">{{ number_format($shift_cash_payments, 2) }}</div></div>
                    <div class="rounded-lg bg-(--ui-primary-soft) p-3"><div class="text-xs font-bold text-(--ui-primary-text)">مبيعات / مرتجعات</div><div class="mt-1 font-mono text-xs font-black text-(--ui-primary-text)">{{ number_format($shift_total_sales, 2) }} / {{ number_format($shift_total_returns, 2) }}</div></div>
                    <div class="rounded-lg bg-(--ui-primary-soft) p-3"><div class="text-xs font-bold text-(--ui-primary-text)">البنك — بطاقات وتحويل</div><div class="mt-1 font-mono font-black text-(--ui-primary-text)">{{ number_format($shift_bank_receipts, 2) }}</div><div class="mt-0.5 text-xs font-bold text-(--ui-primary-text)">بطاقات {{ number_format($shift_card_receipts, 2) }} · تحويل {{ number_format($shift_bank_transfer_receipts, 2) }}</div></div>
                </div>
                <div class="rounded-lg border border-(--ui-warning)/30 bg-(--ui-warning-soft) p-3 text-center">
                    <div class="text-xs font-black text-(--ui-warning-text)">المتوقع في الدرج</div>
                    <div class="mt-1 font-mono text-2xl font-black text-(--ui-warning-text)">{{ number_format($shift_expected_cash, 2) }}</div>
                </div>
                <div>
                    <label for="pos-actual-cash" class="mb-1 block text-xs font-black text-(--ui-text-secondary)">المبلغ الفعلي</label>
                    <input id="pos-actual-cash" data-pos-dialog-initial-focus wire:model.live.debounce.250ms="actual_cash" type="number" step="0.01" min="0" max="9999999999.99" inputmode="decimal" class="w-full rounded-lg border-2 border-(--ui-border) bg-(--ui-surface-alt) px-3 py-3 text-center font-mono text-xl font-black focus:border-(--ui-primary) focus:outline-none">
                    @error('actual_cash')
                        <div class="mt-1 text-xs font-bold text-(--ui-danger-text)">{{ $message }}</div>
                    @enderror
                </div>
                <div role="status" aria-live="polite" class="rounded-lg p-3 text-center text-xs font-black {{ $difference == 0 ? 'bg-(--ui-success-soft) text-(--ui-success-text)' : ($difference < 0 ? 'bg-(--ui-danger-soft) text-(--ui-danger-text)' : 'bg-(--ui-warning-soft) text-(--ui-warning-text)') }}">
                    {{ $difference == 0 ? 'الصندوق مطابق تماماً' : ($difference < 0 ? 'عجز: '.number_format(abs($difference),2) : 'زيادة: '.number_format($difference,2)) }}
                </div>
                <div>
                    <label for="pos-shift-close-notes" class="mb-1 block text-xs font-black text-(--ui-text-secondary)">ملاحظات الإغلاق</label>
                    <textarea id="pos-shift-close-notes" wire:model="shift_notes" maxlength="5000" rows="2" placeholder="ملاحظات الإغلاق..." class="w-full rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) px-3 py-2 text-xs font-bold focus:border-(--ui-primary) focus:outline-none"></textarea>
                    @error('shift_notes')
                        <div class="mt-1 text-xs font-bold text-(--ui-danger-text)">{{ $message }}</div>
                    @enderror
                </div>
                <div class="grid grid-cols-2 gap-2">
                    <button type="button" wire:click="closeShift" wire:loading.attr="disabled" wire:target="closeShift" class="rounded-lg bg-(--ui-danger) px-3 py-3 text-xs font-black text-white disabled:cursor-wait disabled:opacity-60">
                        <span wire:loading.remove wire:target="closeShift">تأكيد الإغلاق</span>
                        <span wire:loading wire:target="closeShift">جارٍ إغلاق الشيفت...</span>
                    </button>
                    <button type="button" wire:click="cancelCloseShift" class="rounded-lg bg-(--ui-surface-sunken) px-3 py-3 text-xs font-black text-(--ui-text-secondary)">إلغاء</button>
                </div>
            </div>
        </div>
    </div>
@endif
