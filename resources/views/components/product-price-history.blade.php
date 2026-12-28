@if ($showPriceHistory)
    @php($history = $this->productPriceHistory)
    <flux:modal wire:model="showPriceHistory" class="w-full md:w-[64rem]" name="product-price-history">
        <div dir="rtl" class="space-y-5" x-data="{ activePriceTab: '{{ $priceHistoryCustomerId ? 'customerSales' : 'costs' }}' }">
            <flux:heading size="lg">سجل الأسعار — {{ $history['product']->name }}</flux:heading>
            <div class="rounded-lg bg-(--ui-surface-alt) p-3 font-bold text-(--ui-text)">التكلفة الحالية: {{ number_format((float) $history['product']->cost_price, 2) }}</div>
            @if ($history['branchPrices']->isNotEmpty())
                <div data-price-history-branch-prices class="overflow-x-auto rounded-lg border border-(--ui-border)">
                    <table class="w-full text-right text-sm">
                        <thead data-wp-table-head class="bg-wp-navy text-xs font-bold text-white"><tr><th class="p-2">الفرع</th><th class="p-2">سعر البيع (مفرق)</th><th class="p-2">سعر الجملة</th><th class="p-2">المخزون</th></tr></thead>
                        <tbody>
                            @foreach ($history['branchPrices'] as $branchPrice)
                                <tr wire:key="price-branch-{{ $loop->index }}" class="border-t border-(--ui-border)"><td class="p-2">{{ $branchPrice->branch }}</td><td class="p-2 font-bold">{{ number_format((float) $branchPrice->retail_price, 2) }}</td><td class="p-2">{{ number_format((float) $branchPrice->wholesale_price, 2) }}</td><td class="p-2">{{ number_format((float) $branchPrice->stock_quantity, 2) }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            <div role="tablist" aria-label="الأسعار والتكلفة" class="flex gap-2 overflow-x-auto border-b border-(--ui-border) pb-2">
                @foreach (['costs' => 'التكلفة', 'customerSales' => 'أسعار هذا الزبون', 'sales' => 'أسعار كل الزبائن'] as $tab => $label)
                    <button type="button" role="tab" id="price-tab-{{ $tab }}" aria-controls="price-panel-{{ $tab }}"
                        x-bind:aria-selected="activePriceTab === '{{ $tab }}'"
                        x-bind:tabindex="activePriceTab === '{{ $tab }}' ? 0 : -1"
                        x-on:click="activePriceTab = '{{ $tab }}'"
                        x-on:keydown.arrow-left.prevent="activePriceTab = '{{ ['costs' => 'customerSales', 'customerSales' => 'sales', 'sales' => 'costs'][$tab] }}'; $nextTick(() => document.getElementById('price-tab-' + activePriceTab).focus())"
                        x-on:keydown.arrow-right.prevent="activePriceTab = '{{ ['costs' => 'sales', 'customerSales' => 'costs', 'sales' => 'customerSales'][$tab] }}'; $nextTick(() => document.getElementById('price-tab-' + activePriceTab).focus())"
                        x-bind:class="activePriceTab === '{{ $tab }}' ? 'border-(--ui-primary) bg-(--ui-primary-soft) text-(--ui-primary-text)' : 'border-transparent text-(--ui-text-muted) hover:bg-(--ui-surface-alt)'"
                        class="shrink-0 rounded-lg border px-4 py-2 text-sm font-bold">
                        {{ $label }}
                    </button>
                @endforeach
            </div>
            <label x-show="activePriceTab === 'customerSales'" x-cloak class="block text-sm font-bold">الزبون
                <select wire:model.live="priceHistoryCustomerId" class="mt-2 w-full rounded-lg border border-(--ui-border) p-2">
                    <option value="">اختر الزبون لعرض أسعاره</option>
                    @foreach ($history['customers'] as $customer)
                        <option value="{{ $customer->id }}">{{ $customer->name }}</option>
                    @endforeach
                </select>
            </label>
            <div wire:loading class="text-sm text-(--ui-primary-text)">جارٍ تحميل الأسعار...</div>
            @foreach (['costs' => 'أسعار التكلفة السابقة', 'customerSales' => 'أسعار البيع لهذا الزبون', 'sales' => 'أسعار البيع لكل الزبائن'] as $section => $title)
                <section wire:key="price-section-{{ $section }}" role="tabpanel" id="price-panel-{{ $section }}" aria-labelledby="price-tab-{{ $section }}" tabindex="0" x-show="activePriceTab === '{{ $section }}'" x-cloak class="space-y-2">
                    <h3 class="font-bold text-(--ui-text)">{{ $title }}</h3>
                    <div class="overflow-x-auto rounded-lg border border-(--ui-border)">
                        <table class="w-full text-right text-sm">
                            <thead data-wp-table-head class="bg-wp-navy text-xs font-bold text-white"><tr><th class="p-2">التاريخ</th><th class="p-2">الفاتورة</th><th class="p-2">{{ $section === 'costs' ? 'المورّد' : 'الزبون' }}</th><th class="p-2">الكمية</th><th class="p-2">سعر الوحدة قبل الخصم والضريبة</th></tr></thead>
                            <tbody>
                                @forelse (($history[$section] ?? []) as $row)
                                    <tr wire:key="price-{{ $section }}-{{ $row->id }}" class="border-t border-(--ui-border)"><td class="p-2">{{ substr($row->date, 0, 10) }}</td><td class="p-2">{{ $row->invoice }}</td><td class="p-2">{{ $row->party ?: 'زبون نقدي' }}</td><td class="p-2">{{ number_format((float) $row->quantity, 2) }}</td><td class="p-2 font-bold">{{ number_format((float) $row->price, 2) }}</td></tr>
                                @empty
                                    <tr><td colspan="5" class="p-4 text-center text-(--ui-text-muted)">{{ $section === 'customerSales' && !$priceHistoryCustomerId ? 'اختر زبوناً لعرض سجل أسعاره.' : 'لا توجد أسعار سابقة لهذا الصنف.' }}</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    @if ($history[$section])
                        {{ $history[$section]->links() }}
                    @endif
                </section>
            @endforeach
            <flux:button wire:click="$set('showPriceHistory', false)">إغلاق</flux:button>
        </div>
    </flux:modal>
@endif
