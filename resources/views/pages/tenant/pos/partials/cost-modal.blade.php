@if ($showCostModal)
    <div data-pos-cost-modal class="fixed inset-0 z-50 flex items-end justify-center bg-(--ui-overlay) p-2 sm:items-center sm:p-4">
        {{-- Arrow keys move a highlight between the item rows; they stay inside this window instead of reaching the cart behind it. --}}
        {{-- Colours are set explicitly so a phone in dark mode never paints white text on this white window. --}}
        <div role="dialog" aria-modal="true" aria-labelledby="pos-cost-title" tabindex="-1" data-pos-cost-modal-dialog class="flex max-h-[92dvh] w-full max-w-4xl flex-col overflow-hidden rounded-lg bg-(--ui-surface) text-(--ui-text) shadow-2xl outline-none [color-scheme:light]"
            x-data="{
                activeLine: 0,
                lineCount: {{ count($cart) }},
                moveLine(target) {
                    if (this.lineCount === 0) return;
                    this.activeLine = Math.max(0, Math.min(this.lineCount - 1, target));
                    this.$refs.costLines?.children[this.activeLine]?.scrollIntoView({ block: 'nearest' });
                },
            }"
            x-init="$nextTick(() => $el.focus())"
            x-on:keydown.arrow-down.prevent.stop="moveLine(activeLine + 1)"
            x-on:keydown.arrow-up.prevent.stop="moveLine(activeLine - 1)"
            x-on:keydown.page-down.prevent.stop="moveLine(activeLine + 10)"
            x-on:keydown.page-up.prevent.stop="moveLine(activeLine - 10)"
            x-on:keydown.home.prevent.stop="moveLine(0)"
            x-on:keydown.end.prevent.stop="moveLine(lineCount - 1)"
            x-on:keydown.arrow-left.stop
            x-on:keydown.arrow-right.stop>
            <div class="flex shrink-0 items-center justify-between bg-wp-navy p-4 text-white"><div id="pos-cost-title" class="text-base font-black">تحليل التكلفة والربح</div><button type="button" wire:click="$set('showCostModal', false)" aria-label="إغلاق تحليل التكلفة" class="flex size-11 items-center justify-center rounded-lg hover:bg-white/10"><flux:icon.x-mark class="size-5" aria-hidden="true" /></button></div>
            <div class="min-h-0 flex-1 overflow-auto bg-(--ui-surface) p-3 max-sm:bg-(--ui-surface-alt)">
                {{-- Below the sm breakpoint each item becomes a card: its name on top, then labelled figures. --}}
                <table class="pos-cost-table w-full text-right text-xs text-(--ui-text) max-sm:block">
                    <thead data-wp-table-head class="sticky top-0 bg-wp-navy text-xs font-bold text-white max-sm:hidden"><tr><th class="p-2">الصنف</th><th class="p-2 text-center">الكمية</th><th class="p-2 text-center">السعر</th><th class="p-2 text-center">التكلفة</th><th class="p-2 text-center">إجمالي التكلفة</th><th class="p-2 text-center">الربح</th></tr></thead>
                    <tbody x-ref="costLines" class="divide-y divide-(--ui-border) max-sm:block max-sm:space-y-2 max-sm:divide-y-0">
                        @foreach ($cart as $item)
                            @php $cost = (float) ($item['cost_price'] ?? 0); $itemCost = $cost * (float) $item['quantity']; $profit = (float) $item['subtotal'] - $itemCost; @endphp
                            <tr data-pos-cost-line x-on:click="activeLine = {{ $loop->index }}" class="cursor-pointer bg-(--ui-surface) max-sm:grid max-sm:grid-cols-5 max-sm:gap-x-1 max-sm:gap-y-2 max-sm:rounded-lg max-sm:border max-sm:border-(--ui-border) max-sm:p-3 max-sm:shadow-sm" x-bind:class="activeLine === {{ $loop->index }} ? 'bg-(--ui-primary-soft) outline outline-2 -outline-offset-2 outline-(--ui-primary) max-sm:outline-0' : 'hover:bg-(--ui-surface-alt)'" x-bind:aria-selected="activeLine === {{ $loop->index }}"><td class="p-2 font-black text-(--ui-text) max-sm:col-span-5 max-sm:p-0 max-sm:text-sm">{{ $item['name'] }}</td><td data-label="الكمية" class="p-2 text-center font-mono text-(--ui-text) max-sm:flex max-sm:flex-col max-sm:gap-0.5 max-sm:p-0 max-sm:text-sm max-sm:before:font-sans max-sm:before:text-xs max-sm:before:font-bold max-sm:before:text-(--ui-text-secondary) max-sm:before:content-[attr(data-label)]">{{ $item['quantity'] }}</td><td data-label="السعر" class="p-2 text-center font-mono text-(--ui-text) max-sm:flex max-sm:flex-col max-sm:gap-0.5 max-sm:p-0 max-sm:text-sm max-sm:before:font-sans max-sm:before:text-xs max-sm:before:font-bold max-sm:before:text-(--ui-text-secondary) max-sm:before:content-[attr(data-label)]">{{ number_format($item['price'],2) }}</td><td data-label="التكلفة" class="p-2 text-center font-mono text-(--ui-text) max-sm:flex max-sm:flex-col max-sm:gap-0.5 max-sm:p-0 max-sm:text-sm max-sm:before:font-sans max-sm:before:text-xs max-sm:before:font-bold max-sm:before:text-(--ui-text-secondary) max-sm:before:content-[attr(data-label)]">{{ number_format($cost,2) }}</td><td data-label="إ. التكلفة" class="p-2 text-center font-mono text-(--ui-danger-text) max-sm:flex max-sm:flex-col max-sm:gap-0.5 max-sm:p-0 max-sm:text-sm max-sm:before:font-sans max-sm:before:text-xs max-sm:before:font-bold max-sm:before:text-(--ui-text-secondary) max-sm:before:content-[attr(data-label)]">{{ number_format($itemCost,2) }}</td><td data-label="الربح" class="p-2 text-center font-mono font-black {{ $profit >= 0 ? 'text-(--ui-success-text)' : 'text-(--ui-danger-text)' }} max-sm:flex max-sm:flex-col max-sm:gap-0.5 max-sm:p-0 max-sm:text-sm max-sm:before:font-sans max-sm:before:text-xs max-sm:before:font-bold max-sm:before:text-(--ui-text-secondary) max-sm:before:content-[attr(data-label)]" dir="ltr">{{ number_format($profit,2) }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="flex shrink-0 flex-wrap items-center justify-between gap-2 border-t border-(--ui-border) bg-(--ui-surface-alt) p-3 text-xs font-black text-(--ui-text) max-sm:grid max-sm:grid-cols-2"><span class="max-sm:flex max-sm:flex-col max-sm:rounded-lg max-sm:bg-(--ui-surface) max-sm:p-2 max-sm:ring-1 max-sm:ring-(--ui-border)">التكلفة: <b class="font-mono text-(--ui-danger-text) max-sm:text-base">{{ number_format($this->total_cost,2) }}</b></span><span class="max-sm:flex max-sm:flex-col max-sm:rounded-lg max-sm:bg-(--ui-surface) max-sm:p-2 max-sm:ring-1 max-sm:ring-(--ui-border)">الربح المتوقع: <b class="font-mono max-sm:text-base {{ $this->expected_profit >= 0 ? 'text-(--ui-success-text)' : 'text-(--ui-danger-text)' }}" dir="ltr">{{ number_format($this->expected_profit,2) }}</b></span><span data-pos-cost-modal-keys class="font-bold text-(--ui-text-secondary) max-sm:hidden">↑ ↓ للتنقل بين الأصناف · Home / End أول وآخر صنف · Esc إغلاق</span><button type="button" wire:click="$set('showCostModal', false)" class="min-h-11 rounded-lg bg-wp-navy px-4 py-2 text-white max-sm:col-span-2">إغلاق</button></div>
        </div>
    </div>
@endif
