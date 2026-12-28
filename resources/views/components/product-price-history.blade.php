@if ($showPriceHistory)
    @php
        $history = $this->productPriceHistory;
        $tabs = ['sales' => 'أسعار البيع لكل الزبائن', 'customerSales' => 'أسعار البيع لهذا الزبون', 'costs' => 'أسعار الشراء من الموردين', 'branchPrices' => 'أسعار البيع'];
        $tabKeys = array_keys($tabs);
    @endphp
    <flux:modal wire:model.live="showPriceHistory" class="w-full md:w-[64rem]" name="product-price-history">
        {{-- Escape closes only this dialog, so the page behind it keeps the focus on the price field. --}}
        <div dir="rtl" class="space-y-4" x-data="{ activePriceTab: '{{ $priceHistoryTab }}' }" x-on:keydown.escape.stop>
            <div class="flex flex-wrap items-center gap-3">
                <flux:heading size="lg">سجل الأسعار — {{ $history['product']->name }}</flux:heading>
                <span class="rounded-lg bg-(--ui-surface-alt) px-3 py-1 text-sm font-bold text-(--ui-text)">التكلفة الحالية: {{ number_format((float) $history['product']->cost_price, 2) }}</span>
            </div>
            <div class="flex flex-wrap items-center gap-2 border-b border-(--ui-border) pb-3">
                <div role="tablist" aria-label="الأسعار والتكلفة" class="flex flex-wrap gap-2">
                    @foreach ($tabs as $tab => $label)
                        <button type="button" role="tab" id="price-tab-{{ $tab }}" aria-controls="price-panel-{{ $tab }}"
                            @if ($tab === $priceHistoryTab) autofocus @endif
                            x-bind:aria-selected="activePriceTab === '{{ $tab }}'"
                            x-bind:tabindex="activePriceTab === '{{ $tab }}' ? 0 : -1"
                            x-on:click="activePriceTab = '{{ $tab }}'"
                            x-on:keydown.arrow-left.prevent="activePriceTab = '{{ $tabKeys[($loop->index + 1) % count($tabs)] }}'; $nextTick(() => document.getElementById('price-tab-' + activePriceTab).focus())"
                            x-on:keydown.arrow-right.prevent="activePriceTab = '{{ $tabKeys[($loop->index + count($tabs) - 1) % count($tabs)] }}'; $nextTick(() => document.getElementById('price-tab-' + activePriceTab).focus())"
                            x-bind:class="activePriceTab === '{{ $tab }}' ? 'border-(--ui-primary) bg-(--ui-primary-soft) text-(--ui-primary-text)' : 'border-(--ui-border) text-(--ui-text-muted) hover:bg-(--ui-surface-alt)'"
                            class="shrink-0 rounded-lg border px-4 py-2 text-sm font-bold">
                            {{ $label }}
                        </button>
                    @endforeach
                </div>
                <button type="button" data-price-history-movements
                    x-on:click="$wire.set('showPriceHistory', false); $dispatch('show-product-history', { productId: {{ $history['product']->id }} })"
                    class="shrink-0 rounded-lg border border-(--ui-border) px-4 py-2 text-sm font-bold text-(--ui-text-muted) hover:bg-(--ui-surface-alt)">بطاقة الصنف</button>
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
            @foreach (['sales', 'customerSales', 'costs'] as $section)
                @php
                    $rows = $history[$section];
                    $showBonus = $rows && collect($rows->items())->contains(fn (object $row): bool => (float) $row->bonus > 0);
                    $isCost = $section === 'costs';
                @endphp
                <section wire:key="price-section-{{ $section }}" role="tabpanel" id="price-panel-{{ $section }}" aria-labelledby="price-tab-{{ $section }}" tabindex="0" x-show="activePriceTab === '{{ $section }}'" x-cloak class="space-y-2">
                    <div class="overflow-x-auto rounded-lg border border-(--ui-border)">
                        <table class="w-full text-right text-sm">
                            <thead data-wp-table-head class="bg-wp-navy text-xs font-bold text-white">
                                <tr>
                                    <th class="p-2">الفاتورة</th>
                                    <th class="p-2">{{ $isCost ? 'المورّد' : 'الزبون' }}</th>
                                    <th class="p-2">التاريخ</th>
                                    <th class="p-2">الكمية</th>
                                    @if ($showBonus)<th class="p-2">بونص</th>@endif
                                    <th class="p-2" title="سعر الوحدة قبل الخصم والضريبة">السعر</th>
                                    @unless ($isCost)<th class="p-2">الخصم</th>@endunless
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($rows ?? [] as $row)
                                    <tr wire:key="price-{{ $section }}-{{ $row->id }}" class="border-t border-(--ui-border)">
                                        <td class="p-2">{{ $row->invoice }}</td>
                                        <td class="p-2">{{ $row->party ?: ($isCost ? 'بدون مورد' : 'زبون نقدي') }}</td>
                                        <td class="p-2">{{ substr($row->date, 0, 10) }}</td>
                                        <td class="p-2">{{ number_format((float) $row->quantity, 2) }}</td>
                                        @if ($showBonus)<td class="p-2">{{ number_format((float) $row->bonus, 2) }}</td>@endif
                                        <td class="p-2 font-bold">{{ number_format((float) $row->price, 2) }}</td>
                                        @unless ($isCost)<td class="p-2">{{ number_format((float) $row->discount, 2) }}</td>@endunless
                                    </tr>
                                @empty
                                    <tr><td colspan="7" class="p-4 text-center text-(--ui-text-muted)">{{ $section === 'customerSales' && ! $priceHistoryCustomerId ? 'اختر زبوناً لعرض سجل أسعاره.' : 'لا توجد أسعار سابقة لهذا الصنف.' }}</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    @if ($rows)
                        {{ $rows->links() }}
                    @endif
                </section>
            @endforeach
            <section wire:key="price-section-branchPrices" role="tabpanel" id="price-panel-branchPrices" aria-labelledby="price-tab-branchPrices" tabindex="0" x-show="activePriceTab === 'branchPrices'" x-cloak data-price-history-branch-prices>
                <div class="overflow-x-auto rounded-lg border border-(--ui-border)">
                    <table class="w-full text-right text-sm">
                        <thead data-wp-table-head class="bg-wp-navy text-xs font-bold text-white"><tr><th class="p-2">الفرع</th><th class="p-2">سعر البيع (مفرق)</th><th class="p-2">سعر الجملة</th><th class="p-2">المخزون</th></tr></thead>
                        <tbody>
                            @forelse ($history['branchPrices'] as $branchPrice)
                                <tr wire:key="price-branch-{{ $loop->index }}" class="border-t border-(--ui-border)"><td class="p-2">{{ $branchPrice->branch }}</td><td class="p-2 font-bold">{{ number_format((float) $branchPrice->retail_price, 2) }}</td><td class="p-2">{{ number_format((float) $branchPrice->wholesale_price, 2) }}</td><td class="p-2">{{ number_format((float) $branchPrice->stock_quantity, 2) }}</td></tr>
                            @empty
                                <tr><td colspan="4" class="p-4 text-center text-(--ui-text-muted)">الصنف غير مرتبط بأي فرع.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
            <flux:button wire:click="$set('showPriceHistory', false)">إغلاق</flux:button>
        </div>
    </flux:modal>
@endif
