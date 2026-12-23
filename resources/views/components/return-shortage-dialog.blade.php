@props(['shortages'])

{{-- For components using App\Concerns\ConfirmsReturnStockShortage. --}}
@if ($shortages !== [])
    <div data-return-shortage-dialog class="fixed inset-0 z-[80] flex items-center justify-center bg-(--ui-overlay) p-3" x-data x-trap.inert.noscroll="true" x-on:keydown.escape.prevent.stop="$wire.cancelShortReturnDeletion()">
        <section role="dialog" aria-modal="true" aria-labelledby="return-shortage-title" x-on:keydown.stop class="flex max-h-[90vh] w-full max-w-lg flex-col rounded-lg border border-(--ui-danger)/30 bg-(--ui-surface) p-6 shadow-2xl" dir="rtl">
            <div class="flex items-start justify-between gap-3">
                <h2 id="return-shortage-title" class="text-lg font-black text-(--ui-danger-text)">سيصبح المخزون سالباً</h2>
                <button type="button" wire:click="cancelShortReturnDeletion" aria-label="إلغاء (Esc)" title="إلغاء (Esc)" class="rounded-lg px-2 text-xl font-black leading-none text-(--ui-text-muted) hover:bg-(--ui-surface-sunken) hover:text-(--ui-text-secondary)">×</button>
            </div>
            <p class="mt-4 text-sm text-(--ui-text-secondary)">الكمية المتوفرة في الفرع من الأصناف التالية أقل من الكمية التي سيسحبها حذف المرتجع:</p>
            <div class="mt-4 min-h-0 overflow-y-auto rounded-lg border border-(--ui-border)">
                <table class="w-full text-sm text-(--ui-text)">
                    <thead class="bg-(--ui-surface-alt) text-xs text-(--ui-text-muted)">
                        <tr>
                            <th class="px-3 py-2 text-start">الصنف</th>
                            <th class="px-3 py-2">الرصيد الحالي</th>
                            <th class="px-3 py-2">كمية المرتجع</th>
                            <th class="px-3 py-2">بعد الحذف</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($shortages as $shortage)
                            <tr wire:key="return-shortage-{{ $shortage['product_id'] }}" class="border-t border-(--ui-border)">
                                <td class="px-3 py-2 font-bold">{{ $shortage['name'] }}</td>
                                <td class="px-3 py-2 text-center"><span dir="ltr">{{ $shortage['stock'] }}</span></td>
                                <td class="px-3 py-2 text-center"><span dir="ltr">{{ $shortage['returned'] }}</span></td>
                                <td class="px-3 py-2 text-center font-black text-(--ui-danger-text)"><span dir="ltr">{{ $shortage['after'] }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="mt-6 flex gap-3">
                <button type="button" wire:click="cancelShortReturnDeletion" class="flex-1 rounded-lg border border-(--ui-border) bg-(--ui-surface) px-4 py-3 text-sm font-bold text-(--ui-text-secondary)">إلغاء</button>
                <button type="button" data-delete-short-return wire:click="deleteShortReturn" wire:loading.attr="disabled" class="flex-1 rounded-lg bg-(--ui-danger) px-4 py-3 text-sm font-bold text-white">حذف المرتجع رغم ذلك</button>
            </div>
        </section>
    </div>
@endif
