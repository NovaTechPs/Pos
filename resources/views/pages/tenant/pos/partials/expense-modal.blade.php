@if ($showExpenseModal)
    <div class="fixed inset-0 z-[70] flex items-center justify-center bg-slate-950/75 p-4 backdrop-blur-sm" dir="rtl" x-data x-trap.inert.noscroll.noautofocus="true" x-init="$nextTick(() => $el.querySelector('[data-pos-dialog-initial-focus]')?.focus({ preventScroll: true }))" x-on:keydown.escape.prevent.stop="$wire.set('showExpenseModal', false)">
        <div class="w-full max-w-md overflow-hidden rounded-2xl bg-white shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="pos-expense-title" aria-describedby="pos-expense-help">
            <div class="bg-rose-600 p-4 text-white">
                <div id="pos-expense-title" class="text-sm font-black">تسجيل مصروف من الصندوق</div>
                <div id="pos-expense-help" class="mt-1 text-xs font-bold text-rose-100">يسجّل كصرف نقدي ضمن الشيفت ويُنقص المبلغ المتوقع في الدرج.</div>
            </div>
            <div class="space-y-3 p-4">
                <div>
                    <label for="pos-expense-category" class="mb-1 block text-xs font-black text-slate-700">نوع المصروف</label>
                    <select id="pos-expense-category" wire:model="expense_category" class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-sm font-bold focus:border-rose-500 focus:outline-none">
                        @foreach (\App\Models\Payment::EXPENSE_CATEGORIES as $category)<option>{{ $category }}</option>@endforeach
                    </select>
                    @error('expense_category') <div class="mt-1 text-xs font-bold text-rose-600">{{ $message }}</div> @enderror
                </div>
                <div>
                    <label for="pos-expense-amount" class="mb-1 block text-xs font-black text-slate-700">المبلغ النقدي</label>
                    <input id="pos-expense-amount" data-pos-dialog-initial-focus wire:model="expense_amount" type="number" min="0.01" max="9999999999.99" step="0.01" inputmode="decimal" autofocus class="w-full rounded-xl border-2 border-rose-200 bg-white px-3 py-3 text-center font-mono text-xl font-black text-rose-700 focus:border-rose-500 focus:outline-none">
                    @error('expense_amount') <div class="mt-1 text-xs font-bold text-rose-600">{{ $message }}</div> @enderror
                </div>
                <div>
                    <label for="pos-expense-notes" class="mb-1 block text-xs font-black text-slate-700">ملاحظة (اختياري)</label>
                    <textarea id="pos-expense-notes" wire:model="expense_notes" maxlength="5000" rows="2" placeholder="مثال: فاتورة كهرباء شهر تشرين الأول" class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-xs font-bold focus:border-rose-500 focus:outline-none"></textarea>
                    @error('expense_notes') <div class="mt-1 text-xs font-bold text-rose-600">{{ $message }}</div> @enderror
                </div>
                <div class="grid grid-cols-2 gap-2">
                    <button type="button" wire:click="saveExpense" wire:loading.attr="disabled" wire:target="saveExpense" class="rounded-xl bg-rose-600 px-3 py-3 text-xs font-black text-white disabled:opacity-60">حفظ وخصم من الصندوق</button>
                    <button type="button" wire:click="$set('showExpenseModal', false)" class="rounded-xl bg-slate-100 px-3 py-3 text-xs font-black text-slate-700">إلغاء</button>
                </div>
            </div>
        </div>
    </div>
@endif
