{{-- Shared look of the A4 sales, purchase and return invoice PDFs: a ruled grid like a printed supplier invoice. --}}
<style>
    @page { size: A4; margin: 12mm 10mm 14mm; }
    * { box-sizing: border-box; }
    body { margin: 0; font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #111827; }
    table { border-collapse: collapse; }
    .num { direction: ltr; text-align: center; font-family: DejaVu Sans Mono, DejaVu Sans, monospace; }

    .doc-title { font-size: 22px; font-weight: bold; text-align: center; }
    .rule { margin: 10px 0 12px; border-top: 2px solid #6b7280; }

    .head { width: 100%; margin-bottom: 10px; }
    .head > tbody > tr > td { vertical-align: top; }
    .info { width: 100%; border: 1px solid #6b7280; }
    .info td { padding: 5px 8px; font-size: 11px; }
    .info .label { width: 32%; text-align: right; font-weight: bold; }
    .info .value { text-align: right; font-weight: bold; }
    .info .value.num { text-align: right; }

    .items { width: 100%; border: 1px solid #374151; }
    .items th, .items td { border: 1px solid #374151; padding: 4px 4px; }
    .items th { background: #e5e7eb; color: #111827; font-weight: bold; text-align: center; font-size: 9px; }
    .items td { vertical-align: middle; }
    .items td.name { text-align: left; direction: ltr; }
    .items td.name.ar { text-align: right; direction: rtl; }

    .bottom { width: 100%; margin-top: 8px; }
    .bottom > tbody > tr > td { vertical-align: top; }
    .totals { width: 100%; }
    .totals td { padding: 3px 6px; }
    .totals td.num { border: 1px solid #374151; width: 42%; font-weight: bold; }
    .totals .label { text-align: left; }
    .totals tr.final td.num { background: #e5e7eb; font-size: 12px; }
    .totals tr.final .label { font-weight: bold; }
    .account { width: 100%; border: 1px solid #374151; }
    .account td { padding: 6px 8px; font-weight: bold; }
    .account .label { text-align: right; }
    .notes { margin-top: 8px; border: 1px solid #6b7280; padding: 6px 8px; text-align: right; }
</style>
