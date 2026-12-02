<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use App\Models\TelegramLink;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Services\DataScope;
use App\Services\InvoiceBalanceSummary;
use App\Services\PaymentVoucherAccess;
use App\Services\PdfFilename;
use App\Services\PrintPaper;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TenantInvoicePdfController extends Controller
{
    public function sales(Request $request, int $orderId): mixed
    {
        abort_unless($request->user()?->can('sales_invoices.view') || $request->user()?->can('van_sales.view') || $request->user()?->can('pos.view'), 403);

        $order = Order::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->whereKey($orderId)
            ->with(['items.product', 'user', 'branch'])
            ->withSum('payments as collected_amount', 'amount')
            ->firstOrFail();
        // The data scope decides: per branch, every invoice or only the ones the employee created.
        abort_unless(app(DataScope::class)->canView($request->user(), $order->type === 'return' ? 'returns' : 'sales',
            $order->branch_id ? (int) $order->branch_id : null, $order->created_by ? (int) $order->created_by : null), 404);

        $storeName = $order->branch?->name ?: Tenant::query()->whereKey($order->tenant_id)->value('name') ?: 'المتجر';

        return $this->pdfResponse($request, 'pages.tenant.pos.partials.invoice-pdf', [
            'order' => $order,
            'accountBalance' => $order->customer_id ? Party::query()->where('tenant_id', $order->tenant_id)->whereKey($order->customer_id)->value('current_balance') : null,
            'storeName' => $storeName,
            'telegramStartUrl' => $order->type === 'return' ? null : TelegramLink::printableStartUrl((int) $order->tenant_id, $order->customer_id),
        ], PdfFilename::forDocument($order->customer_name ?: ($order->customer_id ? Party::query()->where('tenant_id', $order->tenant_id)->whereKey($order->customer_id)->value('name') : null), $order->invoice_number, 'زبون عام', $order->type === 'return' ? 'مردود مبيعات' : 'فاتورة مبيعات'),
            fn (): array => $this->thermalSale($order, $storeName));
    }

    /**
     * @return array<string, mixed>
     */
    private function thermalSale(Order $order, string $storeName): array
    {
        $summary = InvoiceBalanceSummary::forOrder($order, max(0, (float) ($order->collected_amount ?? $order->paid_amount ?? 0)));
        $totals = [
            ['label' => 'المجموع', 'value' => $this->money($summary['total'])],
            ['label' => 'الخصم', 'value' => $this->money($summary['discount'])],
            ['label' => 'الصافي', 'value' => $this->money($summary['total'] - $summary['discount']), 'final' => true],
            ['label' => 'دفعة', 'value' => $this->money($summary['payment'])],
        ];
        if ($summary['previous_balance'] !== null) {
            $totals[] = ['label' => 'رصيد سابق', 'value' => $this->money($summary['previous_balance'])];
            $totals[] = ['label' => 'رصيد جديد', 'value' => $this->money($summary['new_balance']), 'final' => true];
        }

        return [
            'title' => $order->type === 'return' ? 'فاتورة مرتجع' : 'فاتورة مبيعات',
            'storeName' => $storeName,
            'meta' => [
                ['رقم الفاتورة', (string) $order->invoice_number],
                ['التاريخ', $order->invoice_date?->format('Y-m-d') ?? (string) optional($order->created_at)->format('Y-m-d H:i')],
                ['الزبون', $order->customer_name ?: 'زبون عام'],
            ],
            'lineHeaders' => ['الكمية', 'السعر', 'المجموع'],
            'lines' => $order->items->map(fn ($item): array => [
                'name' => ($item->product?->name ?? 'منتج غير محدد').($item->is_gift ? ' (هدية)' : ''),
                'extra' => (float) ($item->bonus_quantity ?? 0) > 0 ? 'بونص: '.$this->quantity($item->bonus_quantity) : null,
                'values' => [$this->quantity($item->quantity), $this->money($item->unit_price), $this->money($item->total_price)],
            ])->all(),
            'totals' => $totals,
            'notes' => $order->notes,
        ];
    }

    private function money(mixed $value): string
    {
        return number_format((float) $value, 2);
    }

    private function quantity(mixed $value): string
    {
        return rtrim(rtrim(number_format(abs((float) $value), 3, '.', ''), '0'), '.');
    }

    public function purchase(Request $request, int $purchaseId): mixed
    {
        abort_unless($request->user()?->can('purchases.view'), 403);

        $purchase = DB::table('purchases')
            ->where('tenant_id', $request->user()->tenant_id)
            ->where('id', $purchaseId)
            ->firstOrFail();
        $items = DB::table('purchase_items as pi')
            ->leftJoin('products as p', 'p.id', '=', 'pi.product_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->where('pi.purchase_id', $purchase->id)
            ->orderBy('pi.id')
            ->get(['pi.product_id', 'pi.quantity', 'pi.bonus_quantity', 'pi.unit_cost', 'pi.subtotal', 'pi.expiry_date', 'p.name as product_name', 'p.product_number', 'c.name as category_name']);
        $supplierName = $purchase->supplier_id
            ? Party::query()->where('tenant_id', $purchase->tenant_id)->whereKey($purchase->supplier_id)->value('name')
            : null;
        $branchName = Branch::query()
            ->where('tenant_id', $purchase->tenant_id)
            ->whereKey($purchase->branch_id)
            ->value('name');

        $accountBalance = $purchase->supplier_id ? Party::query()->where('tenant_id', $purchase->tenant_id)->whereKey($purchase->supplier_id)->value('current_balance') : null;
        $storeName = $branchName ?: Tenant::query()->whereKey($purchase->tenant_id)->value('name') ?: 'المتجر';

        return $this->pdfResponse($request, 'pages.tenant.purchases.partials.invoice-pdf', [
            'purchase' => $purchase,
            'items' => $items,
            'supplierName' => $supplierName ?: 'مورد عام',
            'accountBalance' => $accountBalance,
            'storeName' => $storeName,
        ], PdfFilename::forDocument($supplierName, $purchase->reference_number, 'مورد عام', 'فاتورة مشتريات'),
            fn (): array => [
                'title' => 'فاتورة مشتريات',
                'storeName' => $storeName,
                'meta' => [
                    ['رقم الفاتورة', (string) $purchase->reference_number],
                    ['التاريخ', Carbon::parse($purchase->invoice_date ?? $purchase->created_at)->format('Y-m-d')],
                    ['المورد', $supplierName ?: 'مورد عام'],
                ],
                'lineHeaders' => ['الكمية', 'التكلفة', 'المجموع'],
                'lines' => $items->map(fn ($item): array => [
                    'name' => $item->product_name ?: 'مادة غير محددة',
                    'extra' => (float) ($item->bonus_quantity ?? 0) > 0 ? 'بونص: '.$this->quantity($item->bonus_quantity) : null,
                    'values' => [$this->quantity($item->quantity), $this->money($item->unit_cost), $this->money($item->subtotal)],
                ])->all(),
                'totals' => array_values(array_filter([
                    ['label' => 'المجموع', 'value' => $this->money($items->sum(fn ($item): float => (float) $item->subtotal))],
                    ['label' => 'الإجمالي النهائي', 'value' => $this->money($purchase->total), 'final' => true],
                    ['label' => 'المدفوع', 'value' => $this->money($purchase->paid_amount)],
                    ['label' => 'المتبقي', 'value' => $this->money(max(0, (float) $purchase->total - (float) $purchase->paid_amount))],
                    $accountBalance !== null ? ['label' => 'رصيد الحساب بعد الفاتورة', 'value' => $this->money($accountBalance)] : null,
                ])),
                'notes' => $purchase->notes ?? null,
            ]);
    }

    public function voucher(Request $request, string $type, int $paymentId): mixed
    {
        abort_unless(in_array($type, ['receipt', 'payment'], true), 404);
        abort_unless($request->user()?->can($type === 'receipt' ? 'accounting.receipt.view' : 'accounting.voucher.view'), 403);
        abort_if($type === 'payment' && ! app(PaymentVoucherAccess::class)->available($request), 403);
        $tenantId = (int) (session('active_tenant_id') ?? $request->user()->tenant_id);
        $voucher = Payment::query()->visibleTo($request->user())->where('tenant_id', $tenantId)->where('type', $type)
            ->with(['party', 'creator', 'branch', 'tenant'])->findOrFail($paymentId);

        return $this->pdfResponse($request, 'pages.tenant.accounting.partials.voucher-pdf', ['voucher' => $voucher],
            PdfFilename::forDocument($voucher->party?->name, $voucher->voucher_number ?: (string) $voucher->id, $type === 'receipt' ? 'سند قبض' : 'سند صرف', $type === 'receipt' ? 'سند قبض' : 'سند صرف'));
    }

    public function returns(Request $request, string $kind, int $returnId): mixed
    {
        abort_unless($request->user()?->can('returns.view'), 403);
        abort_unless(in_array($kind, ['sale', 'purchase'], true), 404);
        $tenantId = (int) (session('active_tenant_id') ?? $request->user()->tenant_id);
        $query = DB::table($kind === 'sale' ? 'orders' : 'purchase_returns')->where('tenant_id', $tenantId);
        app(DataScope::class)->apply($query, $request->user(), 'returns');
        if ($kind === 'sale') {
            $query->where('type', 'return')->whereNull('deleted_at')->where('source', 'web')->whereNull('original_order_id')->whereNull('shift_id');
        } else {
            $query->whereNull('purchase_id');
        }
        $return = $query->where('id', $returnId)->first();
        abort_unless($return, 404);
        $items = DB::table($kind === 'sale' ? 'order_items as item' : 'purchase_return_items as item')
            ->join('products', function ($join) use ($tenantId): void {
                $join->on('products.id', '=', 'item.product_id')->where('products.tenant_id', $tenantId);
            })->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->where('item.tenant_id', $tenantId)->where($kind === 'sale' ? 'item.order_id' : 'item.purchase_return_id', $returnId)
            ->get(['item.*', 'products.name', 'products.product_number', 'categories.name as category_name']);
        $party = Party::query()->where('tenant_id', $tenantId)->find($kind === 'sale' ? $return->customer_id : $return->supplier_id);
        $branchName = Branch::query()->where('tenant_id', $tenantId)->whereKey($return->branch_id)->value('name');
        $showTax = TenantSetting::getBool($tenantId, 'show_tax', true);

        return $this->pdfResponse($request, 'pages.tenant.returns.partials.invoice-pdf', compact('return', 'items', 'party', 'branchName', 'kind', 'showTax'),
            PdfFilename::forDocument($party?->name ?? ($kind === 'sale' ? ($return->customer_name ?? null) : null), $kind === 'sale' ? $return->invoice_number : $return->reference_number, $kind === 'sale' ? 'زبون' : 'مورد', $kind === 'sale' ? 'مردود مبيعات' : 'مردود مشتريات'),
            fn (): array => [
                'title' => $kind === 'sale' ? 'مردود مبيعات' : 'مردود مشتريات',
                'storeName' => $branchName ?: Tenant::query()->whereKey($tenantId)->value('name') ?: 'المتجر',
                'meta' => [
                    ['رقم المردود', (string) ($kind === 'sale' ? $return->invoice_number : $return->reference_number)],
                    ['التاريخ', Carbon::parse($return->created_at)->format('Y-m-d')],
                    [$kind === 'sale' ? 'الزبون' : 'المورد', $party?->name ?? ($return->customer_name ?? '—')],
                ],
                'lineHeaders' => ['الكمية', 'السعر', 'الإجمالي'],
                'lines' => $items->map(fn ($item): array => [
                    'name' => $item->name,
                    'extra' => abs((float) ($item->bonus_quantity ?? 0)) > 0 ? 'بونص: '.$this->quantity($item->bonus_quantity) : null,
                    'values' => [$this->quantity($item->quantity), $this->money($kind === 'sale' ? $item->unit_price : $item->unit_cost), $this->money(abs((float) ($kind === 'sale' ? $item->total_price : $item->subtotal)))],
                ])->all(),
                'totals' => array_values(array_filter([
                    ['label' => 'المجموع الفرعي', 'value' => $this->money(abs((float) $return->subtotal))],
                    ['label' => 'الخصم', 'value' => $this->money(abs((float) $return->discount))],
                    $showTax ? ['label' => 'الضريبة المضمنة', 'value' => $this->money(abs((float) ($return->tax_amount ?? 0)))] : null,
                    ['label' => 'إجمالي المردود', 'value' => $this->money(abs((float) $return->total)), 'final' => true],
                    ['label' => 'الدفعة', 'value' => $this->money(abs((float) $return->paid_amount))],
                    ['label' => 'رصيد الحساب الحالي', 'value' => $this->money($party?->current_balance ?? 0)],
                ])),
                'notes' => $return->notes ?? null,
            ]);
    }

    /**
     * Renders a document PDF. With "?inline=1" the browser shows it so the print button prints this exact PDF.
     *
     * When the store prints on a thermal roll, or one print asks for it with "?paper=80mm", $thermal
     * supplies the receipt-width layout's data instead.
     *
     * @param  array<string, mixed>  $data
     * @param  (callable(): array<string, mixed>)|null  $thermal
     */
    private function pdfResponse(Request $request, string $view, array $data, string $filename, ?callable $thermal = null): StreamedResponse
    {
        $data['documentTitle'] = Str::beforeLast($filename, '.pdf');
        $paper = PrintPaper::forPrint(is_string($request->query('paper')) ? $request->query('paper') : null, (int) (session('active_tenant_id') ?? $request->user()->tenant_id));

        return response()->streamDownload(function () use ($view, $data, $paper, $thermal): void {
            if ($thermal && PrintPaper::isThermal($paper)) {
                echo PrintPaper::renderThermal($paper, 'pages.tenant.pos.partials.thermal-document-pdf', $thermal() + ['documentTitle' => $data['documentTitle']]);

                return;
            }
            $pdf = app('dompdf.wrapper');
            $pdf->loadView($view, $data);
            echo $pdf->output();
        }, $filename, ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store'], $request->boolean('inline') ? 'inline' : 'attachment');
    }
}
