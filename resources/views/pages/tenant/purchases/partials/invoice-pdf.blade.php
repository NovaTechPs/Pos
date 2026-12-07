@php
    $tenantId = ! empty($purchase->tenant_id) ? (int) $purchase->tenant_id : null;
    $options = \App\Services\InvoicePrintOptions::forTenant($tenantId);
    $subtotal = $items->sum(fn ($item) => (float) $item->subtotal);
    $taxAmount = round((float) ($purchase->tax_amount ?? 0), 2);
    $discount = round(max(0, $subtotal + $taxAmount - (float) $purchase->total), 2);
    $paidAmount = round((float) ($purchase->paid_amount ?? 0), 2);
    $newBalance = isset($accountBalance) ? round((float) $accountBalance, 2) : null;
    $previousBalance = $newBalance !== null ? round($newBalance - ($balanceDirection ?? 1) * ((float) $purchase->total - $paidAmount), 2) : null;
    $currencyCode = $tenantId ? (string) \App\Models\TenantSetting::get($tenantId, 'currency', 'ILS') : 'ILS';

    $document = [
        'title' => 'فاتورة مشتريات',
        'numberLabel' => 'رقم الفاتورة',
        'number' => (string) $purchase->reference_number,
        'date' => \Carbon\Carbon::parse(($purchase->invoice_date ?? null) ?: $purchase->created_at)->format('Y-m-d'),
        'currencyName' => ['USD' => 'دولار', 'JOD' => 'دينار'][$currencyCode] ?? 'شيكل',
        'partyLabel' => 'المورد',
        'partyName' => $supplierName,
        'partyPhone' => $supplierPhone ?? null,
        'priceLabel' => 'التكلفة',
        'show' => ['expiry' => $items->contains(fn ($item) => ! empty($item->expiry_date))] + $options,
        'lines' => $items->map(fn ($item): array => [
            'number' => ($item->product_number ?? null) ?: ($item->product_id ?? '—'),
            'name' => ($item->product_name ?? null) ?: 'مادة غير محددة',
            'category' => $item->category_name ?? null,
            'expiry' => ! empty($item->expiry_date) ? \Carbon\Carbon::parse($item->expiry_date)->format('Y-m-d') : null,
            'quantity' => (float) $item->quantity,
            'bonus' => (float) ($item->bonus_quantity ?? 0),
            'price' => (float) $item->unit_cost,
            'discount' => round(max(0, (float) $item->unit_cost * (float) $item->quantity - (float) $item->subtotal), 2),
            'total' => (float) $item->subtotal,
        ])->all(),
        'totals' => \App\Services\InvoicePrintOptions::totals($options, (float) $purchase->total + $discount, $discount, $paidAmount, $taxAmount, $previousBalance, $newBalance),
        'balance' => $newBalance,
        'totalQuantity' => $items->sum(fn ($item) => (float) $item->quantity + (float) ($item->bonus_quantity ?? 0)),
        'notes' => $purchase->notes ?? null,
    ];
    $document['show']['bonus'] = $options['bonus'] && \App\Services\InvoiceBonus::shows($tenantId, ! empty($purchase->branch_id) ? (int) $purchase->branch_id : null, $items->pluck('bonus_quantity'));
@endphp
@include('pages.tenant.pos.partials.invoice-a4-document', ['document' => $document])
