<?php

namespace App\Http\Controllers;

use App\Services\PdfFilename;
use App\Services\PrintPaper;
use App\Services\ReportingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportPrintController extends Controller
{
    /** Rows a PDF export holds at most; the printable page streams the full report. */
    public const PDF_ROW_LIMIT = 2000;

    /** Movements a thermal-roll statement holds at most, to keep the receipt and its memory use small. */
    public const THERMAL_ROW_LIMIT = 300;

    public function __invoke(Request $request): StreamedResponse
    {
        $request->validate(['report' => ['required', 'string'], 'branch_id' => ['nullable', 'integer', 'min:0'], 'format' => ['nullable', 'in:html,pdf']]);
        $hasBranchFilter = $request->filled('branch_id');
        $branchId = $hasBranchFilter && $request->integer('branch_id') > 0 ? $request->integer('branch_id') : null;
        $report = $request->string('report')->toString();
        $service = new ReportingService($this->staffUser($request), $branchId, ! $hasBranchFilter, $report);
        $definition = $service->prepare($report, $request->only(ReportingService::FILTER_KEYS));
        $data = ['report' => $report, 'title' => ReportingService::REPORTS[$report][0], 'definition' => $definition,
            'from' => $request->string('from')->toString(), 'to' => $request->string('to')->toString(),
            'tenantName' => DB::table('tenants')->where('id', $service->tenantId)->value('name'),
            'branchName' => $service->branchId ? DB::table('branches')->where('tenant_id', $service->tenantId)->where('id', $service->branchId)->value('name') : 'كل الفروع'];

        $partyName = $request->integer('party_id') > 0
            ? DB::table('parties')->where('tenant_id', $service->tenantId)->where('id', $request->integer('party_id'))->value('name')
            : null;
        $data['closingBalance'] = null;
        if ($report === 'statement' && $definition['summary'] !== []) {
            $data['partyName'] = $partyName;
            $data['closingBalance'] = (float) $definition['summary']['رصيد آخر الفترة'];
            $definition = $data['definition'] = ['summary' => [], 'notes' => []] + $definition;
        }

        $paper = PrintPaper::forTenant((int) $service->tenantId);
        $thermalStatement = $report === 'statement' && PrintPaper::isThermal($paper);
        if ($request->input('format') === 'pdf' || $thermalStatement) {
            $data['filename'] = PdfFilename::forReport($report === 'statement' ? 'كشف حساب' : $data['title'], $partyName, $data['from'], $data['to']);

            return $thermalStatement
                ? $this->thermalStatement($paper, $data, $partyName, $request->input('format') !== 'pdf')
                : $this->pdf($report, $data);
        }

        return response()->stream(function () use ($definition, $data, $report): void {
            echo view('pages.tenant.reports.print-header', $data)->render();
            foreach ($definition['query']->cursor() as $row) {
                echo view('pages.tenant.reports.print-row', ['row' => $this->printableRow($report, $row), 'columns' => $definition['columns']])->render();
            }
            echo '</tbody></table>';
            echo $data['closingBalance'] === null
                ? '<footer data-print-section="footer">تم الإنشاء: '.e(now()->format('Y-m-d H:i')).' — '.e(config('app.timezone')).'</footer>'
                : '<div class="closing-balance" data-print-section="balance">الرصيد: <bdi dir="ltr">'.number_format($data['closingBalance'], 2).'</bdi></div>';
            echo view('pages.tenant.reports.print-preview', $data)->render();
            echo '</body></html>';
        }, 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** The account statement prints the day of each movement without its time. */
    private function printableRow(string $report, object $row): object
    {
        if ($report === 'statement' && isset($row->event_date)) {
            $row->event_date = substr((string) $row->event_date, 0, 10);
        }

        return $row;
    }

    /**
     * The account statement on a thermal roll: shown in the browser to print, or downloaded as a PDF.
     *
     * @param  array<string, mixed>  $data
     */
    private function thermalStatement(string $paper, array $data, ?string $partyName, bool $inline): StreamedResponse
    {
        $rows = $data['definition']['query']->limit(self::THERMAL_ROW_LIMIT + 1)->get();
        $money = fn (mixed $value): string => number_format((float) $value, 2);
        $document = [
            'title' => 'كشف حساب',
            'storeName' => (string) $data['tenantName'],
            'documentTitle' => Str::beforeLast($data['filename'], '.pdf'),
            'meta' => array_values(array_filter([
                $partyName ? ['الحساب', $partyName] : null,
                ['من', $data['from'] ?: '—'],
                ['إلى', $data['to'] ?: '—'],
                ['الفرع', (string) $data['branchName']],
            ])),
            'lineHeaders' => ['مدين', 'دائن', 'الرصيد'],
            'lines' => $rows->take(self::THERMAL_ROW_LIMIT)->map(fn (object $row): array => [
                'name' => trim(($row->description ?? '').' '.($row->reference ?? '')),
                'extra' => trim(substr((string) ($row->event_date ?? ''), 0, 10).(! empty($row->linked_invoice) ? ' — فاتورة '.$row->linked_invoice : '').(! empty($row->notes) ? ' — '.$row->notes : '')),
                'values' => [$money($row->debit ?? 0), $money($row->credit ?? 0), $money($row->balance ?? 0)],
            ])->all(),
            'totals' => $data['closingBalance'] === null ? [] : [['label' => 'الرصيد', 'value' => $money($data['closingBalance']), 'final' => true]],
            'notes' => null,
            'notices' => array_merge($data['definition']['notes'] ?? [], $rows->count() > self::THERMAL_ROW_LIMIT
                ? ['يعرض الكشف أول '.self::THERMAL_ROW_LIMIT.' حركة فقط؛ اختر فترة أقصر لطباعة الباقي.'] : []),
        ];

        return response()->streamDownload(function () use ($paper, $document): void {
            echo PrintPaper::renderThermal($paper, 'pages.tenant.pos.partials.thermal-document-pdf', $document);
        }, $data['filename'], ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store'], $inline ? 'inline' : 'attachment');
    }

    /**
     * Downloads the report as an A4 landscape PDF.
     *
     * @param  array<string, mixed>  $data
     */
    private function pdf(string $report, array $data): StreamedResponse
    {
        $rows = $data['definition']['query']->limit(self::PDF_ROW_LIMIT + 1)->get();
        $data['truncated'] = $rows->count() > self::PDF_ROW_LIMIT;
        $data['rows'] = $rows->take(self::PDF_ROW_LIMIT)->map(fn (object $row): object => $this->printableRow($report, $row));

        return response()->streamDownload(function () use ($data): void {
            echo app('dompdf.wrapper')->loadView('pages.tenant.reports.pdf', $data)->setPaper('a4', 'landscape')->output();
        }, $data['filename'], ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store']);
    }
}
