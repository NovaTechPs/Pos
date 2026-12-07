@if ($showHeldModal)
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/70 p-4 backdrop-blur-sm" x-data x-trap.inert.noscroll.noautofocus="true" x-init="$nextTick(() => ($el.querySelector('[data-pos-held-restore]') ?? $el.querySelector('[data-pos-held-close]'))?.focus({ preventScroll: true }))" x-on:keydown.escape.prevent.stop="$wire.set('showHeldModal', false)">
        <div class="w-full max-w-2xl overflow-hidden rounded-2xl bg-white shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="pos-held-title">
            <div class="flex items-center justify-between bg-slate-900 p-4 text-white">
                <div><h2 id="pos-held-title" class="text-sm font-black">الفواتير المعلقة</h2><div class="mt-0.5 text-xs text-slate-400">تبقى محفوظة في جلسة المستخدم والفرع</div></div>
                <button type="button" data-pos-held-close wire:click="$set('showHeldModal', false)" aria-label="إغلاق الفواتير المعلقة" class="flex size-11 items-center justify-center rounded-lg text-slate-400 hover:text-white"><flux:icon.x-mark class="size-5" aria-hidden="true" /></button>
            </div>
            <div class="max-h-[65vh] space-y-2 overflow-y-auto bg-slate-50 p-3">
                @forelse ($heldInvoices as $index => $held)
                    <div class="flex items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white p-3 shadow-sm">
                        <div class="min-w-0">
                            <div class="truncate text-xs font-black text-slate-900">فاتورة معلقة #{{ $index + 1 }}</div>
                            <div class="mt-1 break-words text-xs text-slate-700" style="white-space: pre-wrap">ملاحظة: {{ trim((string) ($held['notes'] ?? '')) !== '' ? $held['notes'] : '—' }}</div>
                            <div class="mt-1 text-xs font-mono text-slate-400">{{ $held['time'] }}</div>
                            <div class="mt-1 font-mono text-sm font-black text-indigo-700">{{ number_format((float) $held['total'], 2) }}</div>
                        </div>
                        <div class="flex gap-1.5">
                            <button type="button" data-pos-held-restore wire:click="restoreHeldInvoice({{ $index }})" aria-label="استرجاع الفاتورة المعلقة رقم {{ $index + 1 }}" class="rounded-lg bg-emerald-600 px-3 py-2 text-xs font-black text-white">استرجاع</button>
                            <button type="button" wire:click="removeHeldInvoice({{ $index }})" aria-label="حذف الفاتورة المعلقة رقم {{ $index + 1 }}" class="rounded-lg bg-rose-50 px-3 py-2 text-xs font-black text-rose-700">حذف</button>
                        </div>
                    </div>
                @empty
                    <div class="py-16 text-center text-xs font-black text-slate-500">لا توجد فواتير معلقة.</div>
                @endforelse
            </div>
        </div>
    </div>
@endif
