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
    $subtotal = $items->sum(fn ($item) => (float) $item->subtotal);
    $totalQuantity = $items->sum(fn ($item) => (float) $item->quantity + (float) ($item->bonus_quantity ?? 0));
    $taxAmount = round((float) ($purchase->tax_amount ?? 0), 2);
    $discount = round(max(0, $subtotal + $taxAmount - (float) $purchase->total), 2);
    $remaining = max(0, (float) $purchase->total - (float) $purchase->paid_amount);
    $currencyCode = ! empty($purchase->tenant_id) ? (string) \App\Models\TenantSetting::get($purchase->tenant_id, 'currency', 'ILS') : 'ILS';
    $currencyName = ['USD' => 'دولار', 'JOD' => 'دينار'][$currencyCode] ?? 'شيكل';
    $showBonus = \App\Services\InvoiceBonus::shows(! empty($purchase->tenant_id) ? (int) $purchase->tenant_id : null, ! empty($purchase->branch_id) ? (int) $purchase->branch_id : null, $items->pluck('bonus_quantity'));
@endphp
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    @isset($documentTitle)<title>{{ $documentTitle }}</title>@endisset
    @include('pages.tenant.pos.partials.invoice-a4-styles')
</head>
<body>

    <div class="doc-title">{!! $ar('فاتورة مشتريات') !!}</div>
    <div class="rule"></div>

    <table class="head">
        <tr>
            <td style="width: 38%;">
                <table class="info">
                    <tr><td class="value">{!! $ar($currencyName) !!}</td><td class="label">{!! $ar('العملة') !!}</td></tr>
                    <tr><td class="value num">{{ \Carbon\Carbon::parse($purchase->invoice_date ?: $purchase->created_at)->format('Y-m-d') }}</td><td class="label">{!! $ar('التاريخ') !!}</td></tr>
                    <tr><td class="value num">{{ $purchase->reference_number }}</td><td class="label">{!! $ar('رقم الفاتورة') !!}</td></tr>
                </table>
            </td>
            <td style="width: 4%;"></td>
            <td style="width: 58%;">
                <table class="info">
                    <tr>
                        <td class="value">{!! $ar($supplierName) !!}</td>
                        <td class="label" style="width: 18%;">{!! $ar('المورد') !!}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <table class="items">
        <thead>
            <tr>
                <th style="width: 11%;">{!! $ar('المجموع') !!}</th>
                <th style="width: 10%;">{!! $ar('التكلفة') !!}</th>
                @if ($showBonus)<th style="width: 7%;">{!! $ar('بونص') !!}</th>@endif
                <th style="width: 8%;">{!! $ar('الكمية') !!}</th>
                <th style="width: 10%;">{!! $ar('التصنيف') !!}</th>
                <th style="width: 11%;">{!! $ar('الصلاحية') !!}</th>
                <th>{!! $ar('اسم الصنف') !!}</th>
                <th style="width: 9%;">{!! $ar('رقم الصنف') !!}</th>
                <th style="width: 4%;">#</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($items as $item)
                @php
                    $productName = $item->product_name ?: 'مادة غير محددة';
                    $hasArabicName = preg_match('/\p{Arabic}/u', $productName) === 1;
                @endphp
                <tr>
                    <td class="num">{{ number_format((float) $item->subtotal, 2) }}</td>
                    <td class="num">{{ number_format((float) $item->unit_cost, 2) }}</td>
                    @if ($showBonus)<td class="num" @if ((float) ($item->bonus_quantity ?? 0) > 0) data-pdf-bonus @endif>{{ number_format((float) ($item->bonus_quantity ?? 0), 2) }}</td>@endif
                    <td class="num">{{ number_format((float) $item->quantity, 2) }}</td>
                    <td style="text-align: center;">{!! $ar($item->category_name ?? '', 18) !!}</td>
                    <td class="num">{{ ! empty($item->expiry_date) ? \Carbon\Carbon::parse($item->expiry_date)->format('Y-m-d') : '' }}</td>
                    <td class="name {{ $hasArabicName ? 'ar' : '' }}">{!! $hasArabicName ? $ar($productName, 45) : e($productName) !!}</td>
                    <td class="num">{{ ($item->product_number ?? null) ?: ($item->product_id ?? '—') }}</td>
                    <td class="num">{{ $loop->iteration }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="bottom">
        <tr>
            <td style="width: 42%;">
                <table class="totals">
                    <tr><td class="num">{{ number_format($subtotal, 2) }}</td><td class="label">{!! $ar('المجموع') !!}</td></tr>
                    @if ($discount > 0)
                        <tr><td class="num">{{ number_format($discount, 2) }}</td><td class="label">{!! $ar('الخصم') !!}</td></tr>
                    @endif
                    @if ($taxAmount > 0)
                        <tr data-invoice-tax><td class="num">{{ number_format($taxAmount, 2) }}</td><td class="label">{!! $ar('الضريبة') !!}</td></tr>
                    @endif
                    <tr class="final"><td class="num">{{ number_format((float) $purchase->total, 2) }}</td><td class="label">{!! $ar($taxAmount > 0 ? 'المجموع شامل الضريبة' : 'الإجمالي النهائي') !!}</td></tr>
                    <tr><td class="num">{{ number_format((float) $purchase->paid_amount, 2) }}</td><td class="label">{!! $ar('المدفوع') !!}</td></tr>
                    <tr><td class="num">{{ number_format($remaining, 2) }}</td><td class="label">{!! $ar('المتبقي') !!}</td></tr>
                </table>
            </td>
            <td style="width: 18%;"></td>
            <td style="width: 40%;">
                <table class="account" data-invoice-quantity-total>
                    @if (isset($accountBalance))
                        <tr><td class="num">{{ number_format((float) $accountBalance, 2) }}</td><td class="label">{!! $ar('الرصيد الحالي') !!}</td></tr>
                    @endif
                    <tr><td class="num">{{ number_format($totalQuantity, 2) }}</td><td class="label">{!! $ar('مجموع الكميات') !!}</td></tr>
                </table>

                @if (! empty($purchase->notes))
                    <div class="notes">
                        <strong>{!! $ar('ملاحظات') !!}</strong><br>
                        {!! $ar($purchase->notes, 55) !!}
                    </div>
                @endif
            </td>
        </tr>
    </table>

</body>
</html>
