@php
    /*
     * Dompdf lays tables out left-to-right, so every row is written in visual
     * order (left cell first) to read correctly from right to left in Arabic.
     */
    $arabic = new \ArPHP\I18N\Arabic();

    $receivedAmount = max(0, (float) ($order->collected_amount ?? $order->paid_amount ?? 0));
    $summary = \App\Services\InvoiceBalanceSummary::forOrder($order, $receivedAmount);
    $taxAmount = round((float) ($order->tax_amount ?? 0), 2);
    $totalQuantity = $order->items->sum(fn ($item) => (float) $item->quantity + (float) ($item->bonus_quantity ?? 0));
    $currencyCode = $order->tenant_id ? (string) \App\Models\TenantSetting::get($order->tenant_id, 'currency', 'ILS') : 'ILS';
    $currencyName = ['USD' => 'دولار', 'JOD' => 'دينار'][$currencyCode] ?? 'شيكل';
    $showBonus = \App\Services\InvoiceBonus::shows($order->tenant_id, $order->branch_id, $order->items->pluck('bonus_quantity'));

    /** Shapes Arabic text (Latin digits kept) and wraps long text at $width characters. */
    $ar = function ($text, int $width = 150) use ($arabic): string {
        $text = (string) ($text ?? '');

        return $text === '' ? '' : nl2br(e($arabic->utf8Glyphs($text, $width, false, true)));
    };
@endphp

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    @isset($documentTitle)<title>{{ $documentTitle }}</title>@endisset
    @include('pages.tenant.pos.partials.invoice-a4-styles')
</head>
<body>

    {{-- الرأس: عنوان الفاتورة في المنتصف ثم خط فاصل --}}
    <div class="doc-title">{!! $ar($order->type === 'return' ? 'فاتورة مرتجع' : 'فاتورة مبيعات') !!}</div>
    <div class="rule"></div>

    {{-- العملة والتاريخ ورقم الفاتورة يساراً، والزبون يميناً --}}
    <table class="head">
        <tr>
            <td style="width: 38%;">
                <table class="info" data-invoice-a4-info>
                    <tr><td class="value">{!! $ar($currencyName) !!}</td><td class="label">{!! $ar('العملة') !!}</td></tr>
                    <tr><td class="value num">{{ $order->invoice_date?->format('Y-m-d') ?? optional($order->created_at)->format('Y-m-d') }}</td><td class="label">{!! $ar('التاريخ') !!}</td></tr>
                    <tr><td class="value num">{{ $order->invoice_number }}</td><td class="label">{!! $ar('رقم الفاتورة') !!}</td></tr>
                </table>
            </td>
            <td style="width: 4%;"></td>
            <td style="width: 58%;">
                <table class="info">
                    <tr>
                        <td class="value">{!! $ar($order->customer_name ?: 'زبون عام') !!}</td>
                        <td class="label" style="width: 18%;">{!! $ar('الزبون') !!}</td>
                    </tr>
                    @if ($order->customer_phone)
                        <tr><td class="value num">{{ $order->customer_phone }}</td><td class="label" style="width: 18%;">{!! $ar('الهاتف') !!}</td></tr>
                    @endif
                </table>
            </td>
        </tr>
    </table>

    {{-- الأصناف بجدول مخطط: من اليمين # ثم رقم الصنف ثم الاسم ... حتى المجموع --}}
    <table class="items">
        <thead>
            <tr>
                <th style="width: 10%;">{!! $ar('المجموع') !!}</th>
                <th style="width: 7%;">{!! $ar('الخصم%') !!}</th>
                <th style="width: 7%;">{!! $ar('الخصم') !!}</th>
                <th style="width: 9%;">{!! $ar('السعر') !!}</th>
                @if ($showBonus)<th style="width: 6%;">{!! $ar('بونص') !!}</th>@endif
                <th style="width: 7%;">{!! $ar('الكمية') !!}</th>
                <th style="width: 10%;">{!! $ar('التصنيف') !!}</th>
                <th>{!! $ar('اسم الصنف') !!}</th>
                <th style="width: 9%;">{!! $ar('رقم الصنف') !!}</th>
                <th style="width: 4%;">#</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($order->items as $item)
                @php
                    $grossAmount = abs((float) $item->quantity * (float) $item->unit_price);
                    $lineDiscount = (float) ($item->discount ?? 0);
                    $productName = ($item->product?->name ?? 'منتج غير محدد').($item->is_gift ? ' (هدية)' : '');
                    $hasArabicName = preg_match('/\p{Arabic}/u', $productName) === 1;
                @endphp
                <tr>
                    <td class="num">{{ number_format((float) $item->total_price, 2) }}</td>
                    <td class="num">{{ number_format($grossAmount > 0 ? $lineDiscount / $grossAmount * 100 : 0, 2) }}</td>
                    <td class="num">{{ number_format($lineDiscount, 2) }}</td>
                    <td class="num">{{ number_format((float) $item->unit_price, 2) }}</td>
                    @if ($showBonus)<td class="num" @if ((float) ($item->bonus_quantity ?? 0) > 0) data-pdf-bonus @endif>{{ number_format((float) ($item->bonus_quantity ?? 0), 2) }}</td>@endif
                    <td class="num">{{ number_format((float) $item->quantity, 2) }}</td>
                    <td style="text-align: center;">{!! $ar($item->product?->category?->name ?? '', 18) !!}</td>
                    <td class="name {{ $hasArabicName ? 'ar' : '' }}">{!! $hasArabicName ? $ar($productName, 45) : e($productName) !!}</td>
                    <td class="num">{{ $item->product?->product_number ?: ($item->product_id ?? '—') }}</td>
                    <td class="num">{{ $loop->iteration }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    {{-- تحت الجدول: المجموع والخصم والدفعة والأرصدة يساراً، والرصيد الحالي ومجموع الكميات يميناً --}}
    <table class="bottom">
        <tr>
            <td style="width: 42%;">
                <table class="totals" data-invoice-balance-summary>
                    @if ($taxAmount > 0)
                        <tr><td class="num">{{ number_format($summary['total'] - $taxAmount, 2) }}</td><td class="label">{!! $ar('المجموع') !!}</td></tr>
                        <tr data-invoice-tax><td class="num">{{ number_format($taxAmount, 2) }}</td><td class="label">{!! $ar('الضريبة') !!}</td></tr>
                        <tr><td class="num">{{ number_format($summary['total'], 2) }}</td><td class="label">{!! $ar('المجموع شامل الضريبة') !!}</td></tr>
                    @else
                        <tr><td class="num">{{ number_format($summary['total'], 2) }}</td><td class="label">{!! $ar('المجموع') !!}</td></tr>
                    @endif
                    <tr><td class="num">{{ number_format($summary['discount'], 2) }}</td><td class="label">{!! $ar('الخصم') !!}</td></tr>
                    <tr><td class="num">{{ number_format($summary['payment'], 2) }}</td><td class="label">{!! $ar('دفعة') !!}</td></tr>
                    @if ($summary['previous_balance'] !== null)
                        <tr><td class="num">{{ number_format($summary['previous_balance'], 2) }}</td><td class="label">{!! $ar('رصيد سابق') !!}</td></tr>
                        <tr class="final"><td class="num">{{ number_format($summary['new_balance'], 2) }}</td><td class="label">{!! $ar('رصيد جديد') !!}</td></tr>
                    @endif
                </table>
            </td>
            <td style="width: 18%;"></td>
            <td style="width: 40%;">
                <table class="account" data-invoice-quantity-total>
                    @if ($summary['new_balance'] !== null)
                        <tr><td class="num">{{ number_format($summary['new_balance'], 2) }}</td><td class="label">{!! $ar('الرصيد الحالي') !!}</td></tr>
                    @endif
                    <tr><td class="num">{{ number_format($totalQuantity, 2) }}</td><td class="label">{!! $ar('مجموع الكميات') !!}</td></tr>
                </table>
                @if ($order->notes)
                    <div class="notes">
                        <strong>{!! $ar('ملاحظات') !!}</strong><br>
                        {!! $ar($order->notes, 55) !!}
                    </div>
                @endif
            </td>
        </tr>
    </table>

</body>
</html>
