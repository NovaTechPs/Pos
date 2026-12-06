@php
    /*
     * The print preview shared by every report: it is always open, so the page shows the report exactly as it
     * will print on an A4 portrait sheet, and what is left unticked is left off the paper.
     */
    $sections = array_filter([
        'header' => 'العنوان واسم المتجر والفرع',
        'summary' => $definition['summary'] ? 'سطر الإجماليات' : null,
        'notes' => $definition['notes'] ? 'الملاحظات' : null,
        'table' => 'الجدول',
        'footer' => 'تاريخ الإنشاء',
    ]);
    $hasAmounts = collect(array_keys($definition['columns']))->contains(fn (string $key): bool => \App\Services\ReportingService::isNumericColumn($key));
@endphp
<style>
.rp-pick{display:none;width:28px;text-align:center}body.rp-active .rp-pick{display:table-cell}
body.rp-active .actions{display:none}
body.rp-active .rp-off,body.rp-active tr.rp-zero-off{display:none!important}
body.rp-active tr.rp-row-off td:not(.rp-pick){opacity:.35;text-decoration:line-through}
.rp-panel{display:none;position:fixed;top:0;left:0;bottom:0;width:320px;max-width:90vw;overflow-y:auto;background:#fff;border-right:1px solid #cbd5e1;box-shadow:4px 0 18px rgba(15,23,42,.12);padding:18px;box-sizing:border-box;z-index:50;font-size:12px}
body.rp-active .rp-panel{display:block}
.rp-panel h2{font-size:16px;margin:0 0 4px}.rp-panel h3{font-size:12px;margin:16px 0 6px;color:#334155}.rp-panel p{margin:0;color:#475569}
.rp-panel label{display:flex;align-items:center;gap:8px;padding:4px 0;cursor:pointer}
.rp-panel input[type=checkbox]{width:16px;height:16px;margin:0}
.rp-links{display:flex;gap:10px;margin-top:4px}.rp-links button{background:none;border:0;padding:0;color:#1d4ed8;cursor:pointer;font:inherit;text-decoration:underline}
.rp-buttons{position:sticky;bottom:-18px;display:flex;gap:8px;margin:18px -18px -18px;padding:12px 18px;background:#fff;border-top:1px solid #e2e8f0}
.rp-buttons button{flex:1;padding:9px;border-radius:8px;border:1px solid #cbd5e1;background:#fff;font:inherit;font-weight:bold;cursor:pointer}
.rp-buttons button[data-rp-print]{background:#0f172a;border-color:#0f172a;color:#fff}.rp-buttons button:disabled{opacity:.45;cursor:not-allowed}
@media screen{html.rp-active-page{background:#e2e8f0}body.rp-active{box-sizing:border-box;max-width:210mm;padding:10mm;margin:24px auto 24px calc(320px + max(24px, (100vw - 320px - 210mm) / 2));background:#fff;box-shadow:0 2px 14px rgba(15,23,42,.15);font-size:9px}body.rp-active table{margin-top:10px}body.rp-active th,body.rp-active td{padding:3px 4px;overflow-wrap:anywhere}body.rp-active td[data-num]{white-space:nowrap;overflow-wrap:normal}}
@media screen and (max-width:760px){body.rp-active{margin-left:24px}}
@media print{.rp-panel,.rp-pick{display:none!important}body.rp-active{margin:0;padding:0;max-width:none;box-shadow:none}body.rp-active tr.rp-row-off{display:none!important}}
</style>
<aside class="rp-panel" data-rp-panel role="complementary" aria-labelledby="rp-title">
    <h2 id="rp-title">معاينة الطباعة</h2>
    <p>اختر ما يُطبع؛ الصفحة تعرض النتيجة كما ستخرج على الورق.</p>

    <h3>الأقسام</h3>
    @foreach ($sections as $key => $label)
        <label><input type="checkbox" data-rp-section="{{ $key }}" checked> {{ $label }}</label>
    @endforeach

    <div data-rp-table-options>
        <h3>الأعمدة</h3>
        @foreach ($definition['columns'] as $key => $label)
            <label><input type="checkbox" data-rp-column="{{ $key }}" checked> {{ $label }}</label>
        @endforeach
        <div class="rp-links"><button type="button" data-rp-columns="all">كل الأعمدة</button><button type="button" data-rp-columns="none">لا شيء</button></div>

        <h3>الصفوف</h3>
        @if ($hasAmounts)
            <label><input type="checkbox" data-rp-hide-zero> إخفاء الصفوف الصفرية</label>
        @endif
        <p>أزل علامة الصح بجانب أي صف لاستبعاده من الطباعة.</p>
        <div class="rp-links"><button type="button" data-rp-rows="all">تحديد كل الصفوف</button><button type="button" data-rp-rows="none">إلغاء كل الصفوف</button></div>
        <p data-rp-count style="margin-top:8px;font-weight:bold"></p>
    </div>

    <div class="rp-buttons"><button type="button" data-rp-print>طباعة</button><button type="button" data-rp-reset>إعادة الضبط</button></div>
</aside>
<script>
(function () {
    var storageKey = 'report-print:' + @json($report);
    var body = document.body;
    var panel = document.querySelector('[data-rp-panel]');
    var table = document.querySelector('[data-print-table]');
    var rows = table ? Array.prototype.slice.call(table.tBodies[0].rows) : [];
    var columnStyle = document.createElement('style');
    document.head.appendChild(columnStyle);
    var picksAdded = false;

    function readSaved() {
        try { return JSON.parse(window.localStorage.getItem(storageKey) || '{}') || {}; } catch (error) { return {}; }
    }

    function save() {
        var state = { sections: {}, hiddenColumns: [], hideZero: false };
        panel.querySelectorAll('[data-rp-section]').forEach(function (box) { state.sections[box.dataset.rpSection] = box.checked; });
        panel.querySelectorAll('[data-rp-column]').forEach(function (box) { if (!box.checked) { state.hiddenColumns.push(box.dataset.rpColumn); } });
        var zero = panel.querySelector('[data-rp-hide-zero]');
        state.hideZero = !!(zero && zero.checked);
        try { window.localStorage.setItem(storageKey, JSON.stringify(state)); } catch (error) { /* storage unavailable: the choice lasts this visit only */ }
    }

    function restore() {
        var saved = readSaved();
        panel.querySelectorAll('[data-rp-section]').forEach(function (box) {
            box.checked = !saved.sections || saved.sections[box.dataset.rpSection] !== false;
        });
        var hidden = Array.isArray(saved.hiddenColumns) ? saved.hiddenColumns : [];
        panel.querySelectorAll('[data-rp-column]').forEach(function (box) { box.checked = hidden.indexOf(box.dataset.rpColumn) === -1; });
        var zero = panel.querySelector('[data-rp-hide-zero]');
        if (zero) { zero.checked = !!saved.hideZero; }
    }

    function isZeroRow(row) {
        var amounts = row.querySelectorAll('td[data-num]');
        if (!amounts.length) { return false; }
        return Array.prototype.every.call(amounts, function (cell) {
            var value = parseFloat(cell.textContent.replace(/,/g, ''));
            return isNaN(value) || value === 0;
        });
    }

    function addRowPicks() {
        if (picksAdded || !table) { return; }
        picksAdded = true;
        var head = table.tHead && table.tHead.rows[0];
        if (head) {
            var th = document.createElement('th');
            th.className = 'rp-pick';
            th.textContent = '✓';
            head.insertBefore(th, head.firstChild);
        }
        rows.forEach(function (row) {
            row.dataset.rpZero = isZeroRow(row) ? '1' : '0';
            var cell = document.createElement('td');
            cell.className = 'rp-pick';
            var box = document.createElement('input');
            box.type = 'checkbox';
            box.checked = true;
            box.setAttribute('aria-label', 'طباعة هذا الصف');
            box.setAttribute('data-rp-row', '');
            cell.appendChild(box);
            row.insertBefore(cell, row.firstChild);
        });
    }

    function apply() {
        var anySection = false;
        panel.querySelectorAll('[data-rp-section]').forEach(function (box) {
            anySection = anySection || box.checked;
            document.querySelectorAll('[data-print-section="' + box.dataset.rpSection + '"]').forEach(function (element) {
                element.classList.toggle('rp-off', !box.checked);
            });
        });
        var tableBox = panel.querySelector('[data-rp-section="table"]');
        panel.querySelector('[data-rp-table-options]').style.display = tableBox && tableBox.checked ? '' : 'none';

        var rules = [];
        panel.querySelectorAll('[data-rp-column]').forEach(function (box) {
            if (box.checked) { return; }
            rules.push('body.rp-active [data-col="' + CSS.escape(box.dataset.rpColumn) + '"]');
        });
        columnStyle.textContent = rules.length ? rules.join(',') + '{display:none!important}' : '';

        var zero = panel.querySelector('[data-rp-hide-zero]');
        var hideZero = !!(zero && zero.checked);
        var printed = 0;
        rows.forEach(function (row) {
            var box = row.querySelector('[data-rp-row]');
            var zeroHidden = hideZero && row.dataset.rpZero === '1';
            row.classList.toggle('rp-zero-off', zeroHidden);
            row.classList.toggle('rp-row-off', !!box && !box.checked);
            if (!zeroHidden && (!box || box.checked)) { printed++; }
        });
        panel.querySelector('[data-rp-count]').textContent = 'سيُطبع ' + printed + ' من ' + rows.length + ' صف';
        panel.querySelector('[data-rp-print]').disabled = !anySection;
    }

    function open() {
        addRowPicks();
        restore();
        body.classList.add('rp-active');
        document.documentElement.classList.add('rp-active-page');
        apply();
    }

    function reset() {
        panel.querySelectorAll('[data-rp-section], [data-rp-column]').forEach(function (box) { box.checked = true; });
        var zero = panel.querySelector('[data-rp-hide-zero]');
        if (zero) { zero.checked = false; }
        rows.forEach(function (row) { var box = row.querySelector('[data-rp-row]'); if (box) { box.checked = true; } });
        save();
        apply();
    }

    panel.addEventListener('change', function (event) {
        if (event.target.matches('[data-rp-section], [data-rp-column], [data-rp-hide-zero]')) { save(); }
        apply();
    });
    if (table) {
        table.addEventListener('change', function (event) { if (event.target.matches('[data-rp-row]')) { apply(); } });
    }
    panel.querySelectorAll('[data-rp-columns]').forEach(function (button) {
        button.addEventListener('click', function () {
            var on = button.dataset.rpColumns === 'all';
            panel.querySelectorAll('[data-rp-column]').forEach(function (box) { box.checked = on; });
            save();
            apply();
        });
    });
    panel.querySelectorAll('[data-rp-rows]').forEach(function (button) {
        button.addEventListener('click', function () {
            var on = button.dataset.rpRows === 'all';
            rows.forEach(function (row) { var box = row.querySelector('[data-rp-row]'); if (box) { box.checked = on; } });
            apply();
        });
    });
    panel.querySelector('[data-rp-print]').addEventListener('click', function () { window.print(); });
    panel.querySelector('[data-rp-reset]').addEventListener('click', reset);

    window.reportPrintPreview = { open: open, reset: reset };
    open();
})();
</script>
