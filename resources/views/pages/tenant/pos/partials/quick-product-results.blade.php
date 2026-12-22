<div data-pos-product-results class="w-full overflow-hidden rounded-lg border border-(--ui-border) bg-(--ui-surface)">
    <table data-pos-product-grid class="w-full table-auto border-collapse text-right text-xs">
        <thead class="sticky top-0 z-[1] bg-wp-navy text-white">
            <tr>
                {{-- The name column fits the longest name (capped), so price and stock sit right next to it; spare width goes to the last column. --}}
                <th class="w-[1%] whitespace-nowrap px-2 py-2">الصنف / رقم الصنف / الباركود</th>
                <th class="w-[1%] whitespace-nowrap px-3 py-2 text-center">سعر البيع</th>
                <th class="w-[1%] whitespace-nowrap px-3 py-2 text-center">المتوفر</th>
                <th class="w-full p-0" aria-hidden="true"></th>
            </tr>
        </thead>
        <tbody class="divide-y divide-(--ui-border)">
            @forelse ($quickProducts as $product)
                @php
                    // Out of stock in this branch, or in all branches when stock is shared.
                    $isOutOfStock = (float) ($unifiedStock && isset($product['shared_stock_quantity']) ? $product['shared_stock_quantity'] : $product['stock_quantity']) <= 0;
                @endphp
                <tr data-pos-product data-product-index="{{ $loop->index }}" @if ($isOutOfStock) data-pos-out-of-stock @endif
                    wire:key="pos-product-row-{{ $product['id'] }}"
                    {{-- The first click selects the item, a click on the selected item (or a double click) adds it; Enter adds the selected one. --}}
                    @unless ($this->invoiceIsLocked()) data-pos-product-two-step
                        x-on:pointerdown="$el.dataset.posClickAdds = document.activeElement === $el ? '1' : '0'"
                        x-on:click="$el.dataset.posClickAdds === '1' ? $wire.selectInlineProduct({{ $product['id'] }}) : $el.focus({ preventScroll: true }); delete $el.dataset.posClickAdds"
                        x-on:pos-add-product="$wire.selectInlineProduct({{ $product['id'] }})" @endunless
                    @if ($this->invoiceIsLocked()) aria-disabled="true" tabindex="-1" @else role="button" tabindex="0" @endif
                    aria-label="{{ $product['name'] }} — انقر مرة للتحديد ومرتين للإضافة إلى الفاتورة"
                    wire:loading.attr="aria-busy" wire:target="productSearchQuery,productPriceSearch,loadQuickProducts,selectInlineProduct"
                    class="{{ $isOutOfStock ? 'bg-(--ui-danger-soft)/70' : '' }} {{ $this->invoiceIsLocked() ? 'cursor-not-allowed opacity-60' : 'cursor-pointer hover:bg-(--ui-primary-soft) focus:bg-(--ui-primary-soft) focus:outline-none focus:ring-2 focus:ring-inset focus:ring-(--ui-primary)' }}">
                    <td class="px-2 py-2">
                        <div data-pos-product-name-cell class="w-max min-w-[10rem] max-w-[min(24rem,55vw)]">
                        <div class="whitespace-normal break-words font-black leading-4 {{ $isOutOfStock ? 'text-(--ui-text-muted)' : 'text-(--ui-text)' }}">{{ $product['name'] }}@if ($isOutOfStock)<span class="ms-1.5 inline-block rounded-md bg-(--ui-danger-soft) px-1.5 py-0.5 align-middle text-xs font-black text-(--ui-danger-text)">نافد</span>@endif @include('pages.tenant.pos.partials.expiry-badge', ['productId' => (int) $product['id']])</div>
                        <div class="mt-1 flex min-w-0 flex-wrap gap-x-2 gap-y-0.5 text-xs leading-3 text-(--ui-text-muted)">
                            <span>رقم: <bdi dir="ltr" class="font-mono">{{ $product['product_number'] ?? $product['id'] }}</bdi></span>
                            <span>باركود: <bdi dir="ltr" class="break-all font-mono">{{ $product['barcode_value'] ?: '—' }}</bdi></span>
                        </div>
                        @if (!empty($product['has_offer']))
                            <span class="mt-1 block whitespace-normal text-xs font-bold text-(--ui-warning-text)">عرض {{ $product['offer_quantity_value'] + 0 }} بـ {{ number_format($product['offer_price_value'], 2) }}</span>
                        @endif
                        </div>
                    </td>
                    <td class="whitespace-nowrap px-3 py-2 text-center font-mono font-black text-(--ui-primary-text)">{{ number_format((float) $product['retail_price'], 2) }}</td>
                    <td class="whitespace-nowrap px-3 py-2 text-center">@include('pages.tenant.pos.partials.stock-badge')</td>
                    <td class="p-0" aria-hidden="true"></td>
                </tr>
            @empty
                <tr>
                    <td colspan="4" class="whitespace-normal px-3 py-10 text-center text-xs font-bold text-(--ui-text-muted)">
                        {{ trim($productSearchQuery) !== '' || trim($productPriceSearch) !== '' ? 'لم نجد صنفاً مطابقاً' : 'لا توجد أصناف' }}
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
