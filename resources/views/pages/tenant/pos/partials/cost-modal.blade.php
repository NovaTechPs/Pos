@if ($showCostModal)
    <div data-pos-cost-modal class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/60 p-4 backdrop-blur-sm">
        {{-- Arrow keys move a highlight between the item rows; they stay inside this window instead of reaching the cart behind it. --}}
        <div role="dialog" aria-modal="true" aria-labelledby="pos-cost-title" tabindex="-1" data-pos-cost-modal-dialog class="w-full max-w-4xl overflow-hidden rounded-2xl bg-white shadow-2xl outline-none"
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
            <div class="flex items-center justify-between bg-indigo-700 p-4 text-white"><div id="pos-cost-title" class="text-sm font-black">تحليل التكلفة والربح</div><button type="button" wire:click="$set('showCostModal', false)" aria-label="إغلاق تحليل التكلفة" class="flex size-11 items-center justify-center rounded-lg"><flux:icon.x-mark class="size-5" aria-hidden="true" /></button></div>
            <div class="max-h-[60vh] overflow-auto p-3">
                <table class="w-full text-right text-xs">
                    <thead class="sticky top-0 bg-slate-100"><tr><th class="p-2">الصنف</th><th class="p-2 text-center">الكمية</th><th class="p-2 text-center">السعر</th><th class="p-2 text-center">التكلفة</th><th class="p-2 text-center">إجمالي التكلفة</th><th class="p-2 text-center">الربح</th></tr></thead>
                    <tbody x-ref="costLines" class="divide-y divide-slate-100">
                        @foreach ($cart as $item)
                            @php $cost = (float) ($item['cost_price'] ?? 0); $itemCost = $cost * (float) $item['quantity']; $profit = (float) $item['subtotal'] - $itemCost; @endphp
                            <tr data-pos-cost-line x-on:click="activeLine = {{ $loop->index }}" class="cursor-pointer" x-bind:class="activeLine === {{ $loop->index }} ? 'bg-indigo-50 outline outline-2 -outline-offset-2 outline-indigo-400' : 'hover:bg-slate-50'" x-bind:aria-selected="activeLine === {{ $loop->index }}"><td class="p-2 font-black">{{ $item['name'] }}</td><td class="p-2 text-center font-mono">{{ $item['quantity'] }}</td><td class="p-2 text-center font-mono">{{ number_format($item['price'],2) }}</td><td class="p-2 text-center font-mono">{{ number_format($cost,2) }}</td><td class="p-2 text-center font-mono text-rose-700">{{ number_format($itemCost,2) }}</td><td class="p-2 text-center font-mono font-black {{ $profit >= 0 ? 'text-emerald-700' : 'text-rose-700' }}">{{ number_format($profit,2) }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 bg-slate-50 p-3 text-xs font-black"><span>التكلفة: <b class="font-mono text-rose-700">{{ number_format($this->total_cost,2) }}</b></span><span>الربح المتوقع: <b class="font-mono {{ $this->expected_profit >= 0 ? 'text-emerald-700' : 'text-rose-700' }}">{{ number_format($this->expected_profit,2) }}</b></span><span data-pos-cost-modal-keys class="font-bold text-slate-500">↑ ↓ للتنقل بين الأصناف · Home / End أول وآخر صنف · Esc إغلاق</span><button type="button" wire:click="$set('showCostModal', false)" class="rounded-lg bg-slate-800 px-4 py-2 text-white">إغلاق</button></div>
        </div>
    </div>
@endif
