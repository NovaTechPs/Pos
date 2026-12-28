<span class="inline-flex shrink-0 items-center gap-1 rounded-lg {{ ($isOutOfStock ?? false) ? 'bg-(--ui-danger-soft) ring-1 ring-(--ui-danger)/30' : 'bg-(--ui-surface-alt)' }} px-2 py-1 text-xs font-bold" data-pos-product-stock="{{ $product['id'] }}" title="مخزون فرعك{{ $unifiedStock ? ' / إجمالي جميع الفروع' : '' }}">
    <span class="{{ (float) $product['stock_quantity'] > 0 ? 'text-(--ui-success-text)' : 'text-(--ui-danger-text)' }}" dir="ltr">{{ rtrim(rtrim(number_format((float) $product['stock_quantity'], 3, '.', ','), '0'), '.') }}</span>
    @if ($unifiedStock)
        <span class="text-(--ui-primary-text)" data-pos-product-shared="{{ $product['shared_stock_quantity'] ?? '' }}">/ {{ isset($product['shared_stock_quantity']) ? rtrim(rtrim(number_format((float) $product['shared_stock_quantity'], 3, '.', ','), '0'), '.') : 'غير متاح' }}</span>
    @endif
</span>
