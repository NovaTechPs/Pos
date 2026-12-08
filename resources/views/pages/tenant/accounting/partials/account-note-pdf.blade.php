@php
    $arabic = new \ArPHP\I18N\Arabic();
    $ar = static fn (mixed $text): string => filled($text) ? $arabic->utf8Glyphs((string) $text, 150, true, true) : '';
    $isSupplier = $note->party?->type === 'supplier';
    $effect = $note->type === 'debit'
        ? ($isSupplier ? 'خُصم المبلغ مما علينا للمورد' : 'أُضيف المبلغ إلى ما على الزبون')
        : ($isSupplier ? 'أُضيف المبلغ إلى ما علينا للمورد' : 'خُصم المبلغ مما على الزبون');
@endphp
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    @isset($documentTitle)<title>{{ $documentTitle }}</title>@endisset
    <style>
        @page { margin: 18mm; }
        body { font-family: DejaVu Sans, sans-serif; direction: rtl; font-size: 12px; color: #172033; }
        h1, h2 { text-align: center; }
        h1 { font-size: 22px; }
        h2 { font-size: 18px; margin-bottom: 26px; }
        table { width: 100%; border-collapse: collapse; }
        td { border: 1px solid #cbd5e1; padding: 12px; text-align: right; }
        .label { width: 36%; background: #f1f5f9; }
        .number { direction: ltr; }
        .amount { font-weight: bold; font-size: 18px; }
        .notes { margin-top: 24px; line-height: 1.8; }
        .signatures { margin-top: 60px; }
    </style>
</head>
<body>
    <h1>{{ $ar($note->branch?->name ?: $storeName) }}</h1>
    <h2 data-account-note-title>{{ $ar($note->label()) }}</h2>
    <table>
        <tr><td class="number">{{ $note->note_number }}</td><td class="label">{{ $ar('رقم الإشعار') }}</td></tr>
        <tr><td class="number">{{ $note->note_date->format('Y-m-d') }}</td><td class="label">{{ $ar('التاريخ') }}</td></tr>
        <tr><td>{{ $ar($note->party?->name ?? '—') }}</td><td class="label">{{ $ar($isSupplier ? 'المورد' : 'الزبون') }}</td></tr>
        <tr><td class="number amount">{{ number_format((float) $note->amount, 2) }}</td><td class="label">{{ $ar('المبلغ') }}</td></tr>
        <tr><td>{{ $ar($effect) }}</td><td class="label">{{ $ar('الأثر على الحساب') }}</td></tr>
        @if ($note->party)
            <tr><td class="number">{{ number_format((float) $note->party->current_balance, 2) }}</td><td class="label">{{ $ar('رصيد الحساب الحالي') }}</td></tr>
        @endif
    </table>
    @if ($note->notes)
        <div class="notes">{{ $ar('البيان:') }}<br>{{ $ar($note->notes) }}</div>
    @endif
    <table class="signatures"><tr><td>{{ $ar('توقيع الطرف') }}</td><td>{{ $ar('توقيع المحاسب') }}</td></tr></table>
    <x-invoice-copyright :pdf="true" />
</body>
</html>
