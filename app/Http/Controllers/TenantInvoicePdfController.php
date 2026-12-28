<?php

namespace App\Http\Controllers;

use App\Models\AccountNote;
use App\Models\Branch;
use App\Models\CustomerOrder;
use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use App\Models\TelegramLink;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\DataScope;
use App\Services\InvoiceBalanceSummary;
use App\Services\InvoicePrintOptions;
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
        $user = $this->staff($request);
        abort_unless($user->can('sales_invoices.view') || $user->can('van_sales.view') || $user->can('pos.view'), 403);

        $order = Order::query()
            ->where('tenant_id', $user->tenant_id)
            ->whereKey($orderId)
            ->with(['items.product', 'user', 'branch'])
            ->withSum('payments as collected_amount', 'amount')
            ->firstOrFail();
        // The data scope decides: per branch, every invoice or only the ones the employee created.
        abort_unless(app(DataScope::class)->canView($user, $order->type === 'return' ? 'returns' : 'sales',
            $order->branch_id ? (int) $order->branch_id : null, $order->created_by ? (int) $order->created_by : null), 404);

        $storeName = $order->branch?->name ?: Tenant::query()->whereKey($order->tenant_id)->value('name') ?: 'المتجر';

        return $this->pdfResponse($request, 'pages.tenant.pos.partials.invoice-pdf', [
            'order' => $order,
            'accountBalance' => $order->customer_id ? Party::query()->where('tenant_id', $order->tenant_id)->whereKey($order->customer_id)->value('current_balance') : null,
            'storeName' => $storeName,
            'telegramStartUrl' => $order->type === 'return' ? null : TelegramLink::printableStartUrl((int) $order->tenant_id, $order->customer_id),
        ], PdfFilename::forDocument($order->customer_name ?: ($order->customer_id ? Party::query()->where('tenant_id', $order->tenant_id)->whereKey($order->customer_id)->value('name') : null), $order->invoice_number, 'زبون نقدي', $order->type === 'return' ? 'مردود مبيعات' : 'فاتورة مبيعات'),
            fn (): array => $this->thermalSale($order, $storeName));
    }

    /** «عرض سعر»: a customer order's A4 PDF; it is not paid and is not on the customer's account. */
    public function quote(Request $request, int $orderId): mixed
    {
        $user = $this->staff($request);
        $order = CustomerOrder::query()->where('tenant_id', $user->tenant_id)->whereKey($orderId)
            ->when(! $user->hasPermission('store.orders.view'), fn ($query) => $query->where('source', 'staff'))
            ->with(['items.product.category', 'branch'])->firstOrFail();
        abort_unless(app(DataScope::class)->canView($user, 'sales', $order->branch_id ? (int) $order->branch_id : null,
            $order->created_by ? (int) $order->created_by : null), 404);

        return $this->pdfResponse($request, 'pages.tenant.sales-orders.quote-pdf', [
            'order' => $order,
            'storeName' => $order->branch?->name ?: Tenant::query()->whereKey($order->tenant_id)->value('name') ?: 'المتجر',
        ], PdfFilename::forDocument($order->customer_name, $order->reference, 'زبون نقدي', 'عرض سعر'));
    }

    /**
     * @return array<string, mixed>
     */
    private function thermalSale(Order $order, string $storeName): array
    {
        $summary = InvoiceBalanceSummary::forOrder($order, max(0, (float) ($order->collected_amount ?? $order->paid_amount ?? 0)));
        $options = InvoicePrintOptions::forTenant((int) $order->tenant_id);

        return [
            'title' => $order->type === 'return' ? 'فاتورة مرتجع' : 'فاتورة مبيعات',
            'storeName' => $storeName,
            'meta' => [
                ['رقم الفاتورة', (string) $order->invoice_number],
                ['التاريخ', $order->invoice_date?->format('Y-m-d') ?? (string) optional($order->created_at)->format('Y-m-d H:i')],
                ['الزبون', $order->customer_name ?: 'زبون نقدي'],
            ],
            'lineHeaders' => ['الكمية', 'السعر', 'المجموع'],
            'lines' => $order->items->map(fn ($item): array => [
                'name' => ($item->product->name ?? 'منتج غير محدد').($item->is_gift ? ' (هدية)' : ''),
                'extra' => $this->thermalBonus($options, $item->bonus_quantity ?? 0),
                'values' => [$this->quantity($item->quantity), $this->money($item->unit_price), $this->money($item->total_price)],
            ])->all(),
            'totals' => $this->thermalTotals(InvoicePrintOptions::totals($options, $summary['total'], $summary['discount'], $summary['payment'],
                round((float) ($order->tax_amount ?? 0), 2), $summary['previous_balance'], $summary['new_balance'])),
            'notes' => $options['notes'] ? $order->notes : null,
        ];
    }

    /**
     * @param  array<string, bool>  $options
     */
    private function thermalBonus(array $options, mixed $bonusQuantity): ?string
    {
        return $options['bonus'] && abs((float) $bonusQuantity) > 0 ? 'بونص: '.$this->quantity($bonusQuantity) : null;
    }

    /**
     * @param  list<array{label: string, value: float, final?: bool, attribute?: string}>  $rows
     * @return list<array{label: string, value: string, final: bool}>
     */
    private function thermalTotals(array $rows): array
    {
        return array_map(fn (array $row): array => ['label' => $row['label'], 'value' => $this->money($row['value']), 'final' => $row['final'] ?? false], $rows);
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
            ->whereNull('deleted_at')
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

        $supplier = $purchase->supplier_id ? Party::query()->where('tenant_id', $purchase->tenant_id)->whereKey($purchase->supplier_id)->first() : null;
        $accountBalance = $supplier?->printedBalance();
        $balanceDirection = $supplier?->purchaseBalanceDirection() ?? 1;
        $options = InvoicePrintOptions::forTenant((int) $purchase->tenant_id);
        $subtotal = $items->sum(fn ($item): float => (float) $item->subtotal);
        $discount = round(max(0, $subtotal + (float) ($purchase->tax_amount ?? 0) - (float) $purchase->total), 2);
        $newBalance = $accountBalance !== null ? round((float) $accountBalance, 2) : null;
        $previousBalance = $newBalance !== null ? round($newBalance - $balanceDirection * ((float) $purchase->total - (float) $purchase->paid_amount), 2) : null;
        $storeName = $branchName ?: Tenant::query()->whereKey($purchase->tenant_id)->value('name') ?: 'المتجر';

        return $this->pdfResponse($request, 'pages.tenant.purchases.partials.invoice-pdf', [
            'purchase' => $purchase,
            'items' => $items,
            'supplierName' => $supplierName ?: 'مورد عام',
            'supplierPhone' => $supplier?->phone,
            'accountBalance' => $accountBalance,
            'balanceDirection' => $balanceDirection,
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
                    'extra' => $this->thermalBonus($options, $item->bonus_quantity ?? 0),
                    'values' => [$this->quantity($item->quantity), $this->money($item->unit_cost), $this->money($item->subtotal)],
                ])->all(),
                'totals' => $this->thermalTotals(InvoicePrintOptions::totals($options, (float) $purchase->total + $discount, $discount, (float) $purchase->paid_amount,
                    round((float) ($purchase->tax_amount ?? 0), 2), $previousBalance, $newBalance)),
                'notes' => $options['notes'] ? ($purchase->notes ?? null) : null,
            ]);
    }

    public function voucher(Request $request, string $type, int $paymentId): mixed
    {
        abort_unless(in_array($type, ['receipt', 'payment'], true), 404);
        $user = $this->staff($request);
        abort_unless($user->can($type === 'receipt' ? 'accounting.receipt.view' : 'accounting.voucher.view'), 403);
        abort_if($type === 'payment' && ! app(PaymentVoucherAccess::class)->available($request), 403);
        $tenantId = (int) (session('active_tenant_id') ?? $user->tenant_id);
        $voucher = Payment::query()->visibleTo($user)->where('tenant_id', $tenantId)->where('type', $type)
            ->with(['party', 'creator', 'branch', 'tenant'])->findOrFail($paymentId);

        return $this->pdfResponse($request, 'pages.tenant.accounting.partials.voucher-pdf', ['voucher' => $voucher],
            PdfFilename::forDocument($voucher->party?->name, $voucher->voucher_number ?: (string) $voucher->id, $type === 'receipt' ? 'سند قبض' : 'سند صرف', $type === 'receipt' ? 'سند قبض' : 'سند صرف'));
    }

    public function accountNote(Request $request, int $noteId): mixed
    {
        $user = $this->staff($request);
        $tenantId = (int) (session('active_tenant_id') ?? $user->tenant_id);
        $note = AccountNote::query()->visibleTo($user)->where('tenant_id', $tenantId)
            ->with(['party', 'branch'])->findOrFail($noteId);

        return $this->pdfResponse($request, 'pages.tenant.accounting.partials.account-note-pdf', [
            'note' => $note,
            'storeName' => Tenant::query()->whereKey($tenantId)->value('name') ?: 'المتجر',
        ], PdfFilename::forDocument($note->party?->name, $note->note_number, $note->label(), $note->label()));
    }

    public function returns(Request $request, string $kind, int $returnId): mixed
    {
        $user = $this->staff($request);
        abort_unless($user->can('returns.view'), 403);
        abort_unless(in_array($kind, ['sale', 'purchase'], true), 404);
        $tenantId = (int) (session('active_tenant_id') ?? $user->tenant_id);
        $query = DB::table($kind === 'sale' ? 'orders' : 'purchase_returns')->where('tenant_id', $tenantId);
        app(DataScope::class)->apply($query, $user, 'returns');
        if ($kind === 'sale') {
            $query->where('type', 'return')->whereNull('deleted_at')->where('source', 'web')->whereNull('original_order_id')->whereNull('shift_id');
        } else {
            $query->whereNull('purchase_id');
        }
        $return = $query->where('id', $returnId)->first();
        abort_unless($return !== null, 404);
        $items = DB::table($kind === 'sale' ? 'order_items as item' : 'purchase_return_items as item')
            ->join('products', function ($join) use ($tenantId): void {
                $join->on('products.id', '=', 'item.product_id')->where('products.tenant_id', $tenantId);
            })->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->where('item.tenant_id', $tenantId)->where($kind === 'sale' ? 'item.order_id' : 'item.purchase_return_id', $returnId)
            ->get(['item.*', 'products.name', 'products.product_number', 'categories.name as category_name']);
        $party = Party::query()->where('tenant_id', $tenantId)->whereKey($kind === 'sale' ? $return->customer_id : $return->supplier_id)->first();
        $branchName = Branch::query()->where('tenant_id', $tenantId)->whereKey($return->branch_id)->value('name');
        $showTax = TenantSetting::getBool($tenantId, 'show_tax', true);
        $options = InvoicePrintOptions::forTenant($tenantId);
        $returnTotal = abs((float) $return->total);
        $returnDiscount = abs((float) $return->discount);
        $returnPaid = abs((float) $return->paid_amount);
        $newBalance = $party?->printedBalance();
        $direction = $party ? ($kind === 'sale' ? $party->saleBalanceDirection() : $party->purchaseBalanceDirection()) : 1;
        $previousBalance = $newBalance !== null ? round($newBalance + $direction * ($returnTotal - $returnPaid), 2) : null;

        return $this->pdfResponse($request, 'pages.tenant.returns.partials.invoice-pdf', compact('return', 'items', 'party', 'branchName', 'kind', 'showTax'),
            PdfFilename::forDocument($party->name ?? ($kind === 'sale' ? ($return->customer_name ?? null) : null), $kind === 'sale' ? $return->invoice_number : $return->reference_number, $kind === 'sale' ? 'زبون' : 'مورد', $kind === 'sale' ? 'مردود مبيعات' : 'مردود مشتريات'),
            fn (): array => [
                'title' => $kind === 'sale' ? 'مردود مبيعات' : 'مردود مشتريات',
                'storeName' => $branchName ?: Tenant::query()->whereKey($tenantId)->value('name') ?: 'المتجر',
                'meta' => [
                    ['رقم المردود', (string) ($kind === 'sale' ? $return->invoice_number : $return->reference_number)],
                    ['التاريخ', Carbon::parse($return->created_at)->format('Y-m-d')],
                    [$kind === 'sale' ? 'الزبون' : 'المورد', $party->name ?? ($return->customer_name ?? '—')],
                ],
                'lineHeaders' => ['الكمية', 'السعر', 'الإجمالي'],
                'lines' => $items->map(fn ($item): array => [
                    'name' => $item->name,
                    'extra' => $this->thermalBonus($options, $item->bonus_quantity ?? 0),
                    'values' => [$this->quantity($item->quantity), $this->money($kind === 'sale' ? $item->unit_price : $item->unit_cost), $this->money(abs((float) ($kind === 'sale' ? $item->total_price : $item->subtotal)))],
                ])->all(),
                'totals' => $this->thermalTotals(InvoicePrintOptions::totals($options, $returnTotal + $returnDiscount, $returnDiscount, $returnPaid,
                    $showTax ? abs((float) ($return->tax_amount ?? 0)) : 0, $previousBalance, $newBalance)),
                'notes' => $options['notes'] ? ($return->notes ?? null) : null,
            ]);
    }

    /** These documents are for staff accounts only, never store customers. */
    private function staff(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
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
