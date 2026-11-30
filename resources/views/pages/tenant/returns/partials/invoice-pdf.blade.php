@php
    /*
     * Dompdf lays tables out left-to-right, so every row is written in visual
     * order (left cell first) to read correctly from right to left in Arabic.
     */
    $arabic = new \ArPHP\I18N\Arabic();

    /** Shapes Arabic text (Latin digits kept) and wraps long text at $width characters. */
    $ar = static function (mixed $value, int $width = 150) use ($arabic): string {
        $text = (string) ($value ?? '');

        return $text === '' ? '' : nl2br(e($arabic->utf8Glyphs($text, $width, false, true)));
    };
    $isSale = $kind === 'sale';
    $totalQuantity = $items->sum(fn ($item) => abs((float) $item->quantity) + abs((float) ($item->bonus_quantity ?? 0)));
    $tenantId = $return->tenant_id ?? $party?->tenant_id ?? null;
    $currencyCode = $tenantId ? (string) \App\Models\TenantSetting::get($tenantId, 'currency', 'ILS') : 'ILS';
    $currencyName = ['USD' => 'دولار', 'JOD' => 'دينار'][$currencyCode] ?? 'شيكل';
    $showBonus = \App\Services\InvoiceBonus::shows($tenantId ? (int) $tenantId : null, ! empty($return->branch_id) ? (int) $return->branch_id : null, $items->pluck('bonus_quantity'));
    $summaryLines = ['subtotal' => 'المجموع الفرعي', 'discount' => 'الخصم', 'tax_amount' => 'الضريبة المضمنة', 'total' => 'إجمالي المردود', 'paid_amount' => 'الدفعة'];
    $partyName = $party?->name ?? ($return->customer_name ?? null) ?? ($isSale ? 'زبون عام' : 'مورد عام');
@endphp
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    @isset($documentTitle)<title>{{ $documentTitle }}</title>@endisset
    @include('pages.tenant.pos.partials.invoice-a4-styles')
</head>
<body>

    <div class="doc-title">{!! $ar($isSale ? 'مردود مبيعات' : 'مردود مشتريات') !!}</div>
    <div class="rule"></div>

    <table class="head">
        <tr>
            <td style="width: 38%;">
                <table class="info">
                    <tr><td class="value">{!! $ar($currencyName) !!}</td><td class="label">{!! $ar('العملة') !!}</td></tr>
                    <tr><td class="value num">{{ \Illuminate\Support\Carbon::parse($return->created_at)->format('Y-m-d') }}</td><td class="label">{!! $ar('التاريخ') !!}</td></tr>
                    <tr><td class="value num">{{ $isSale ? $return->invoice_number : $return->reference_number }}</td><td class="label">{!! $ar('رقم المردود') !!}</td></tr>
                </table>
            </td>
            <td style="width: 4%;"></td>
            <td style="width: 58%;">
                <table class="info">
                    <tr>
                        <td class="value">{!! $ar($partyName) !!}</td>
                        <td class="label" style="width: 18%;">{!! $ar($isSale ? 'الزبون' : 'المورد') !!}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <table class="items">
        <thead>
            <tr>
                <th style="width: 11%;">{!! $ar('المجموع') !!}</th>
                <th style="width: 10%;">{!! $ar($isSale ? 'السعر' : 'التكلفة') !!}</th>
                @if ($showBonus)<th style="width: 7%;">{!! $ar('بونص') !!}</th>@endif
                <th style="width: 8%;">{!! $ar('الكمية') !!}</th>
                <th style="width: 11%;">{!! $ar('التصنيف') !!}</th>
                <th>{!! $ar('اسم الصنف') !!}</th>
                <th style="width: 10%;">{!! $ar('رقم الصنف') !!}</th>
                <th style="width: 4%;">#</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($items as $item)
                @php
                    $productName = (string) ($item->name ?? 'مادة غير محددة');
                    $hasArabicName = preg_match('/\p{Arabic}/u', $productName) === 1;
                    $bonusQuantity = abs((float) ($item->bonus_quantity ?? 0));
                @endphp
                <tr>
                    <td class="num">{{ number_format(abs((float) ($isSale ? $item->total_price : $item->subtotal)), 2) }}</td>
                    <td class="num">{{ number_format((float) ($isSale ? $item->unit_price : $item->unit_cost), 2) }}</td>
                    @if ($showBonus)<td class="num" @if ($bonusQuantity > 0) data-pdf-bonus @endif>{{ number_format($bonusQuantity, 2) }}</td>@endif
                    <td class="num">{{ number_format(abs((float) $item->quantity), 2) }}</td>
                    <td style="text-align: center;">{!! $ar($item->category_name ?? '', 18) !!}</td>
                    <td class="name {{ $hasArabicName ? 'ar' : '' }}">{!! $hasArabicName ? $ar($productName, 45) : e($productName) !!}</td>
                    <td class="num">{{ ($item->product_number ?? null) ?: $item->product_id }}</td>
                    <td class="num">{{ $loop->iteration }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="bottom">
        <tr>
            <td style="width: 42%;">
                <table class="totals">
                    @foreach ($summaryLines as $field => $label)
                        @if ($field !== 'tax_amount' || $showTax)
                            <tr @class(['final' => $field === 'total'])><td class="num">{{ number_format(abs((float) ($return->$field ?? 0)), 2) }}</td><td class="label">{!! $ar($label) !!}</td></tr>
                        @endif
                    @endforeach
                </table>
            </td>
            <td style="width: 18%;"></td>
            <td style="width: 40%;">
                <table class="account" data-invoice-quantity-total>
                    @if ($party)
                        <tr><td class="num">{{ number_format((float) $party->current_balance, 2) }}</td><td class="label">{!! $ar('الرصيد الحالي') !!}</td></tr>
                    @endif
                    <tr><td class="num">{{ number_format($totalQuantity, 2) }}</td><td class="label">{!! $ar('مجموع الكميات') !!}</td></tr>
                </table>

                @if (! empty($return->notes))
                    <div class="notes">
                        <strong>{!! $ar('ملاحظات') !!}</strong><br>
                        {!! $ar($return->notes, 55) !!}
                    </div>
                @endif
            </td>
        </tr>
    </table>

</body>
</html>
