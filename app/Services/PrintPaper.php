<?php

namespace App\Services;

use App\Models\TenantSetting;
use Dompdf\Frame;

/**
 * The paper the store prints invoices, returns and statements on: A4, or a thermal roll (80mm or 58mm)
 * for stores without an A4 printer.
 */
class PrintPaper
{
    public const SETTING = 'print_paper_size';

    public const A4 = 'a4';

    /** @var array<string, string> */
    public const OPTIONS = [
        'a4' => 'A4 — طابعة عادية',
        '80mm' => 'حرارية 80 مم — بحجم فاتورة نقطة البيع',
        '58mm' => 'حرارية 58 مم — طابعة حرارية صغيرة',
    ];

    /** Roll widths in points (1mm = 2.8346pt). */
    private const WIDTHS = ['80mm' => 226.77, '58mm' => 164.41];

    /** The tallest page a PDF reader accepts (200 inches); longer documents continue on the next page. */
    private const MAX_HEIGHT = 14400.0;

    public static function forTenant(int $tenantId): string
    {
        $paper = (string) TenantSetting::get($tenantId, self::SETTING, self::A4);

        return array_key_exists($paper, self::OPTIONS) ? $paper : self::A4;
    }

    /** The store's thermal roll, or the point-of-sale 80mm roll when the store prints on A4. */
    public static function thermalFor(int $tenantId): string
    {
        $paper = self::forTenant($tenantId);

        return self::isThermal($paper) ? $paper : '80mm';
    }

    /** The paper one print asked for (?paper=), otherwise the store's setting. */
    public static function forPrint(?string $requested, int $tenantId): string
    {
        return $requested !== null && array_key_exists($requested, self::OPTIONS) ? $requested : self::forTenant($tenantId);
    }

    public static function isThermal(string $paper): bool
    {
        return isset(self::WIDTHS[$paper]);
    }

    /** How many characters fit on one line of a thermal document, for wrapping shaped Arabic text. */
    public static function lineCharacters(string $paper): int
    {
        return $paper === '58mm' ? 30 : 42;
    }

    /**
     * Renders a view as a PDF exactly as wide as the roll and as tall as its content.
     *
     * The page is laid out once on the tallest allowed page, then its box is cropped to the
     * height the content used, so the printer feeds no blank paper.
     *
     * @param  view-string  $view
     * @param  array<string, mixed>  $data
     */
    public static function renderThermal(string $paper, string $view, array $data): string
    {
        $width = self::WIDTHS[$paper] ?? self::WIDTHS['80mm'];
        $html = view($view, $data + ['paper' => $paper, 'lineCharacters' => self::lineCharacters($paper)])->render();

        $contentHeight = 0.0;
        $pdf = app('dompdf.wrapper');
        $pdf->getDomPDF()->setCallbacks([[
            'event' => 'end_frame',
            'f' => function (Frame $frame) use (&$contentHeight): void {
                if (strtolower((string) $frame->get_node()->nodeName) === 'body') {
                    $contentHeight = max($contentHeight, (float) $frame->get_position('y') + (float) $frame->get_margin_height());
                }
            },
        ]]);
        $pdf->loadHTML($html)->setPaper([0, 0, $width, self::MAX_HEIGHT]);
        $pdf->render();

        $canvas = $pdf->getDomPDF()->getCanvas();
        if ($canvas->get_page_count() === 1 && $contentHeight > 0 && method_exists($canvas, 'get_cpdf')) {
            $height = min(self::MAX_HEIGHT, ceil($contentHeight) + 6);
            $cpdf = $canvas->get_cpdf();
            foreach ($cpdf->objects as $id => $object) {
                if (in_array($object['t'] ?? null, ['page', 'pages'], true) && isset($object['info']['mediaBox'])) {
                    $cpdf->objects[$id]['info']['mediaBox'] = [0, self::MAX_HEIGHT - $height, $width, self::MAX_HEIGHT];
                }
            }
        }

        return $pdf->output();
    }
}
