@php
    $isSale = $kind === 'sale';
    $tenantId = ($return->tenant_id ?? $party?->tenant_id ?? null) ? (int) ($return->tenant_id ?? $party?->tenant_id) : null;
    $options = \App\Services\InvoicePrintOptions::forTenant($tenantId);
    $returnTotal = abs((float) ($return->total ?? 0));
    $discount = abs((float) ($return->discount ?? 0));
    $paidAmount = abs((float) ($return->paid_amount ?? 0));
    $taxAmount = $showTax ? abs((float) ($return->tax_amount ?? 0)) : 0;
    $newBalance = $party ? round((float) $party->current_balance, 2) : null;
    // The return lowered the account by what it took back and did not pay out.
    $direction = $party ? ($isSale ? $party->saleBalanceDirection() : $party->purchaseBalanceDirection()) : 1;
    $previousBalance = $newBalance !== null ? round($newBalance + $direction * ($returnTotal - $paidAmount), 2) : null;
    $currencyCode = $tenantId ? (string) \App\Models\TenantSetting::get($tenantId, 'currency', 'ILS') : 'ILS';

    $document = [
        'title' => $isSale ? 'مردود مبيعات' : 'مردود مشتريات',
        'numberLabel' => 'رقم المردود',
        'number' => (string) ($isSale ? $return->invoice_number : $return->reference_number),
        'date' => \Illuminate\Support\Carbon::parse($return->created_at)->format('Y-m-d'),
        'currencyName' => ['USD' => 'دولار', 'JOD' => 'دينار'][$currencyCode] ?? 'شيكل',
        'partyLabel' => $isSale ? 'الزبون' : 'المورد',
        'partyName' => $party?->name ?? ($return->customer_name ?? null) ?? ($isSale ? 'زبون عام' : 'مورد عام'),
        'partyPhone' => $party?->phone ?? ($return->customer_phone ?? null),
        'priceLabel' => $isSale ? 'السعر' : 'التكلفة',
        'show' => ['expiry' => false] + $options,
        'lines' => $items->map(function ($item) use ($isSale): array {
            $quantity = abs((float) $item->quantity);
            $price = (float) ($isSale ? $item->unit_price : $item->unit_cost);
            $total = abs((float) ($isSale ? $item->total_price : $item->subtotal));

            return [
                'number' => ($item->product_number ?? null) ?: $item->product_id,
                'name' => (string) ($item->name ?? 'مادة غير محددة'),
                'category' => $item->category_name ?? null,
                'expiry' => null,
                'quantity' => $quantity,
                'bonus' => abs((float) ($item->bonus_quantity ?? 0)),
                'price' => $price,
                'discount' => $isSale ? abs((float) ($item->discount ?? 0)) : round(max(0, $price * $quantity - $total), 2),
                'total' => $total,
            ];
        })->all(),
        'totals' => \App\Services\InvoicePrintOptions::totals($options, $returnTotal + $discount, $discount, $paidAmount, $taxAmount, $previousBalance, $newBalance),
        'balance' => $newBalance,
        'totalQuantity' => $items->sum(fn ($item) => abs((float) $item->quantity) + abs((float) ($item->bonus_quantity ?? 0))),
        'notes' => $return->notes ?? null,
    ];
    $document['show']['bonus'] = $options['bonus'] && \App\Services\InvoiceBonus::shows($tenantId, ! empty($return->branch_id) ? (int) $return->branch_id : null, $items->pluck('bonus_quantity'));
@endphp
@include('pages.tenant.pos.partials.invoice-a4-document', ['document' => $document])
