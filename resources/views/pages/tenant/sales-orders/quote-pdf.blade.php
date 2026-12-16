@php
    $tenantId = (int) $order->tenant_id;
    $options = \App\Services\InvoicePrintOptions::forTenant($tenantId);
    $currencyCode = (string) \App\Models\TenantSetting::get($tenantId, 'currency', 'ILS');

    // «عرض سعر»: the lines and their total only; no payment and no account balance.
    $document = [
        'title' => 'عرض سعر',
        'numberLabel' => 'رقم العرض',
        'number' => (string) $order->reference,
        'date' => optional($order->created_at)->format('Y-m-d'),
        'currencyName' => ['USD' => 'دولار', 'JOD' => 'دينار'][$currencyCode] ?? 'شيكل',
        'partyLabel' => 'الزبون',
        'partyName' => $order->customer_name ?: 'زبون نقدي',
        'partyPhone' => $order->customer_phone,
        'priceLabel' => 'السعر',
        'show' => ['expiry' => false, 'bonus' => false, 'balance' => false] + $options,
        'lines' => $order->items->map(fn ($item): array => [
            'number' => $item->product?->product_number ?: ($item->product_id ?? '—'),
            'name' => $item->product?->name ?? $item->product_name ?? 'منتج غير محدد',
            'category' => $item->product?->category?->name,
            'expiry' => null,
            'quantity' => (float) $item->quantity,
            'bonus' => 0.0,
            'price' => (float) $item->unit_price,
            'discount' => 0.0,
            'total' => (float) $item->total,
        ])->all(),
        'totals' => [['label' => 'الإجمالي', 'value' => (float) $order->total, 'final' => true]],
        'balance' => null,
        'totalQuantity' => $order->items->sum(fn ($item) => (float) $item->quantity),
        'notes' => $order->notes,
    ];
@endphp
@include('pages.tenant.pos.partials.invoice-a4-document', ['document' => $document])
