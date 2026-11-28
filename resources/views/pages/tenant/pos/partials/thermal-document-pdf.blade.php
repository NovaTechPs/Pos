@php
    /*
     * Thermal-roll PDF (80mm or 58mm) for invoices, returns and statements.
     * Dompdf lays tables out left-to-right, so each row is written in visual order
     * (left cell first) and Arabic text is shaped to read right to left.
     *
     * Expects: $title, $storeName, $meta [[label, value]], $lineHeaders [3 labels, right to left],
     * $lines [['name' => string, 'values' => [3 values, right to left], 'extra' => ?string]],
     * $totals [['label' => string, 'value' => string, 'final' => bool]], $notes, $notices [string].
     */
    $arabic = new \ArPHP\I18N\Arabic();
    $ar = function ($text, ?int $width = null) use ($arabic, $lineCharacters): string {
        $text = (string) ($text ?? '');

        return $text === '' ? '' : nl2br(e($arabic->utf8Glyphs($text, $width ?? $lineCharacters, false, true)));
    };
    $small = $paper === '58mm';
@endphp
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    @isset($documentTitle)<title>{{ $documentTitle }}</title>@endisset
    <style>
        @page { margin: 0; }
        * { box-sizing: border-box; }
        body { margin: 0; padding: 3mm {{ $small ? '2mm' : '4mm' }} 4mm; font-family: DejaVu Sans, sans-serif; font-size: {{ $small ? '8px' : '9.5px' }}; color: #000; }
        table { width: 100%; border-collapse: collapse; }
        .num { direction: ltr; font-family: DejaVu Sans Mono, DejaVu Sans, monospace; white-space: nowrap; }
        .center { text-align: center; }
        .right { text-align: right; }
        .left { text-align: left; }
        .store { font-size: {{ $small ? '12px' : '14px' }}; font-weight: bold; text-align: center; }
        .title { margin-top: 2px; font-size: {{ $small ? '10px' : '11.5px' }}; font-weight: bold; text-align: center; }
        .rule { border-top: 1px dashed #000; margin: 4px 0; }
        .meta td { padding: 1px 0; vertical-align: top; }
        .meta .label { font-weight: bold; text-align: right; width: 38%; }
        .lines th { padding: 2px 1px; font-weight: bold; border-bottom: 1px solid #000; }
        .lines td { padding: 1px; vertical-align: top; }
        .lines .name td { padding-top: 3px; font-weight: bold; text-align: right; }
        .lines .values td { padding-bottom: 3px; border-bottom: 1px dotted #555; }
        .lines .extra td { text-align: right; font-size: {{ $small ? '7px' : '8px' }}; }
        .totals td { padding: 1.5px 0; }
        .totals .label { text-align: right; }
        .totals .final td { font-size: {{ $small ? '10px' : '11.5px' }}; font-weight: bold; border-top: 1px solid #000; border-bottom: 1px solid #000; padding: 3px 0; }
        .notes { margin-top: 4px; text-align: right; }
        .notice { margin-top: 3px; text-align: right; font-size: {{ $small ? '7px' : '8px' }}; }
    </style>
</head>
<body>
    <div class="store">{!! $ar($storeName) !!}</div>
    <div class="title">{!! $ar($title) !!}</div>
    <div class="rule"></div>

    <table class="meta" data-thermal-meta>
        @foreach ($meta as [$label, $value])
            <tr>
                <td class="left">{!! preg_match('/\p{Arabic}/u', (string) $value) ? $ar($value, $lineCharacters - 14) : e((string) $value) !!}</td>
                <td class="label">{!! $ar($label) !!}</td>
            </tr>
        @endforeach
    </table>

    @if ($lines !== [])
        <div class="rule"></div>
        <table class="lines" data-thermal-lines>
            <thead>
                <tr>@foreach (array_reverse($lineHeaders) as $header)<th class="center">{!! $ar($header) !!}</th>@endforeach</tr>
            </thead>
            <tbody>
                @foreach ($lines as $line)
                    <tr class="name"><td colspan="3">{!! $ar($line['name']) !!}</td></tr>
                    @if (! empty($line['extra']))
                        <tr class="extra"><td colspan="3">{!! $ar($line['extra']) !!}</td></tr>
                    @endif
                    <tr class="values">@foreach (array_reverse($line['values']) as $value)<td class="num center">{{ $value }}</td>@endforeach</tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if ($totals !== [])
        <div class="rule"></div>
        <table class="totals" data-thermal-totals>
            @foreach ($totals as $total)
                <tr class="{{ ! empty($total['final']) ? 'final' : '' }}">
                    <td class="num left">{{ $total['value'] }}</td>
                    <td class="label">{!! $ar($total['label']) !!}</td>
                </tr>
            @endforeach
        </table>
    @endif

    @if (! empty($notes))
        <div class="notes"><strong>{!! $ar('ملاحظات') !!}</strong><br>{!! $ar($notes) !!}</div>
    @endif
    @foreach ($notices ?? [] as $notice)
        <div class="notice">{!! $ar($notice) !!}</div>
    @endforeach

    <x-invoice-copyright :pdf="true" />
</body>
</html>
