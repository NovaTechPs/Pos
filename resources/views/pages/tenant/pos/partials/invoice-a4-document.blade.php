{{--
    The A4 grid shared by the sales, purchase and return invoice PDFs, so all three print alike.

    $document: title, numberLabel, number, date, currencyName, partyLabel, partyName, partyPhone, priceLabel,
    show (discount, bonus, category, product_number, expiry, balance, quantity_total, notes),
    lines (number, name, category, expiry, quantity, bonus, price, discount, total),
    totals (label, value, final, attribute), balance, totalQuantity, notes.

    Dompdf lays tables out left-to-right, so every row is written in visual
    order (left cell first) to read correctly from right to left in Arabic.
--}}
@php
    $arabic = new \ArPHP\I18N\Arabic();

    /** Shapes Arabic text (Latin digits kept) and wraps long text at $width characters. */
    $ar = static function (mixed $value, int $width = 150) use ($arabic): string {
        $text = (string) ($value ?? '');

        return $text === '' ? '' : nl2br(e($arabic->utf8Glyphs($text, $width, false, true)));
    };
    $show = $document['show'];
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
    <div class="doc-title">{!! $ar($document['title']) !!}</div>
    <div class="rule"></div>

    {{-- العملة والتاريخ ورقم الفاتورة يساراً، والزبون أو المورد يميناً --}}
    <table class="head">
        <tr>
            <td style="width: 38%;">
                <table class="info" data-invoice-a4-info>
                    <tr><td class="value">{!! $ar($document['currencyName']) !!}</td><td class="label">{!! $ar('العملة') !!}</td></tr>
                    <tr><td class="value num">{{ $document['date'] }}</td><td class="label">{!! $ar('التاريخ') !!}</td></tr>
                    <tr><td class="value num">{{ $document['number'] }}</td><td class="label">{!! $ar($document['numberLabel']) !!}</td></tr>
                </table>
            </td>
            <td style="width: 4%;"></td>
            <td style="width: 58%;">
                <table class="info">
                    <tr>
                        <td class="value">{!! $ar($document['partyName']) !!}</td>
                        <td class="label" style="width: 18%;">{!! $ar($document['partyLabel']) !!}</td>
                    </tr>
                    @if (! empty($document['partyPhone']))
                        <tr><td class="value num">{{ $document['partyPhone'] }}</td><td class="label" style="width: 18%;">{!! $ar('الهاتف') !!}</td></tr>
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
                @if ($show['discount'])
                    <th style="width: 7%;" data-pdf-discount-column>{!! $ar('الخصم%') !!}</th>
                    <th style="width: 7%;">{!! $ar('الخصم') !!}</th>
                @endif
                <th style="width: 9%;">{!! $ar($document['priceLabel']) !!}</th>
                @if ($show['bonus'])<th style="width: 6%;">{!! $ar('بونص') !!}</th>@endif
                <th style="width: 7%;">{!! $ar('الكمية') !!}</th>
                @if ($show['category'])<th style="width: 10%;">{!! $ar('التصنيف') !!}</th>@endif
                @if ($show['expiry'])<th style="width: 10%;">{!! $ar('الصلاحية') !!}</th>@endif
                <th>{!! $ar('اسم الصنف') !!}</th>
                @if ($show['product_number'])<th style="width: 9%;">{!! $ar('رقم الصنف') !!}</th>@endif
                <th style="width: 4%;">#</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($document['lines'] as $line)
                @php
                    $productName = (string) $line['name'];
                    $hasArabicName = preg_match('/\p{Arabic}/u', $productName) === 1;
                    $grossAmount = abs((float) $line['quantity'] * (float) $line['price']);
                @endphp
                <tr>
                    <td class="num">{{ number_format((float) $line['total'], 2) }}</td>
                    @if ($show['discount'])
                        <td class="num">{{ number_format($grossAmount > 0 ? (float) $line['discount'] / $grossAmount * 100 : 0, 2) }}</td>
                        <td class="num">{{ number_format((float) $line['discount'], 2) }}</td>
                    @endif
                    <td class="num">{{ number_format((float) $line['price'], 2) }}</td>
                    @if ($show['bonus'])<td class="num" @if ((float) $line['bonus'] > 0) data-pdf-bonus @endif>{{ number_format((float) $line['bonus'], 2) }}</td>@endif
                    <td class="num">{{ number_format((float) $line['quantity'], 2) }}</td>
                    @if ($show['category'])<td style="text-align: center;">{!! $ar($line['category'] ?? '', 18) !!}</td>@endif
                    @if ($show['expiry'])<td class="num">{{ $line['expiry'] ?? '' }}</td>@endif
                    <td class="name {{ $hasArabicName ? 'ar' : '' }}">{!! $hasArabicName ? $ar($productName, 45) : e($productName) !!}</td>
                    @if ($show['product_number'])<td class="num">{{ $line['number'] }}</td>@endif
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
                    @foreach ($document['totals'] as $row)
                        <tr @class(['final' => $row['final'] ?? false]) @if (! empty($row['attribute'])) {{ $row['attribute'] }} @endif><td class="num">{{ number_format((float) $row['value'], 2) }}</td><td class="label">{!! $ar($row['label']) !!}</td></tr>
                    @endforeach
                </table>
            </td>
            <td style="width: 18%;"></td>
            <td style="width: 40%;">
                @if (($show['balance'] && $document['balance'] !== null) || $show['quantity_total'])
                    <table class="account" data-invoice-quantity-total>
                        @if ($show['balance'] && $document['balance'] !== null)
                            <tr><td class="num">{{ number_format((float) $document['balance'], 2) }}</td><td class="label">{!! $ar('الرصيد الحالي') !!}</td></tr>
                        @endif
                        @if ($show['quantity_total'])
                            <tr><td class="num">{{ number_format((float) $document['totalQuantity'], 2) }}</td><td class="label">{!! $ar('مجموع الكميات') !!}</td></tr>
                        @endif
                    </table>
                @endif
                @if ($show['notes'] && ! empty($document['notes']))
                    <div class="notes">
                        <strong>{!! $ar('ملاحظات') !!}</strong><br>
                        {!! $ar($document['notes'], 55) !!}
                    </div>
                @endif
            </td>
        </tr>
    </table>

</body>
</html>
