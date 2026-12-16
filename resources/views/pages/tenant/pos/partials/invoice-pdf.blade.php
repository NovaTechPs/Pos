@php
    $tenantId = $order->tenant_id ? (int) $order->tenant_id : null;
    $options = \App\Services\InvoicePrintOptions::forTenant($tenantId);
    $receivedAmount = max(0, (float) ($order->collected_amount ?? $order->paid_amount ?? 0));
    $summary = \App\Services\InvoiceBalanceSummary::forOrder($order, $receivedAmount);
    $currencyCode = $tenantId ? (string) \App\Models\TenantSetting::get($tenantId, 'currency', 'ILS') : 'ILS';

    $document = [
        'title' => $order->type === 'return' ? 'فاتورة مرتجع' : 'فاتورة مبيعات',
        'numberLabel' => 'رقم الفاتورة',
        'number' => (string) $order->invoice_number,
        'date' => $order->invoice_date?->format('Y-m-d') ?? optional($order->created_at)->format('Y-m-d'),
        'currencyName' => ['USD' => 'دولار', 'JOD' => 'دينار'][$currencyCode] ?? 'شيكل',
        'partyLabel' => 'الزبون',
        'partyName' => $order->customer_name ?: 'زبون نقدي',
        'partyPhone' => $order->customer_phone,
        'priceLabel' => 'السعر',
        'show' => ['expiry' => false] + $options,
        'lines' => $order->items->map(fn ($item): array => [
            'number' => $item->product?->product_number ?: ($item->product_id ?? '—'),
            'name' => ($item->product?->name ?? 'منتج غير محدد').($item->is_gift ? ' (هدية)' : ''),
            'category' => $item->product?->category?->name,
            'expiry' => null,
            'quantity' => (float) $item->quantity,
            'bonus' => (float) ($item->bonus_quantity ?? 0),
            'price' => (float) $item->unit_price,
            'discount' => (float) ($item->discount ?? 0),
            'total' => (float) $item->total_price,
        ])->all(),
        'totals' => \App\Services\InvoicePrintOptions::totals($options, $summary['total'], $summary['discount'], $summary['payment'],
            round((float) ($order->tax_amount ?? 0), 2), $summary['previous_balance'], $summary['new_balance']),
        'balance' => $summary['new_balance'],
        'totalQuantity' => $order->items->sum(fn ($item) => (float) $item->quantity + (float) ($item->bonus_quantity ?? 0)),
        'notes' => $order->notes,
    ];
    $document['show']['bonus'] = $options['bonus'] && \App\Services\InvoiceBonus::shows($tenantId, $order->branch_id, $order->items->pluck('bonus_quantity'));
@endphp
@include('pages.tenant.pos.partials.invoice-a4-document', ['document' => $document])
