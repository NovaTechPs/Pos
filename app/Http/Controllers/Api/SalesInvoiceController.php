<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\TenantInvoicePdfController;
use App\Models\Branch;
use App\Models\Order;
use App\Models\Payment;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\DataScope;
use App\Services\OfflineSale;
use App\Services\PrintPaper;
use App\Services\ProductMovement;
use App\Services\SalesInvoiceWriter;
use App\Services\ScannedCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The cashier app's «فاتورة مبيعات» on Windows: the same sales invoices as the web page, through the API.
 * They are wholesale-type invoices, and point of sale invoices made for a customer, as the web page lists.
 */
class SalesInvoiceController extends Controller
{
    /** What the invoice screen shows for this user: the tax fields, the cost and profit, and receipts. */
    public function setup(Request $request): JsonResponse
    {
        $user = $this->staffUser($request);

        return response()->json([
            'show_tax' => TenantSetting::getBool((int) $user->tenant_id, 'show_tax', true),
            'tax_percent' => 16,
            'can_view_cost' => $user->hasPermission('products.cost.view'),
            'can_create_receipt' => $user->hasPermission('accounting.receipt.create'),
            'can_edit_receipt' => $user->hasPermission('accounting.receipt.edit'),
            'can_edit' => $user->hasPermission('sales_invoices.edit'),
            'can_delete' => $user->hasPermission('sales_invoices.delete'),
        ]);
    }

    /** One sales invoice: the newest, the one before/after another, one by id, or one found by its number. */
    public function show(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer'],
            'id' => ['nullable', 'integer'],
            'before' => ['nullable', 'integer'],
            'after' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $user = $this->staffUser($request);
        $query = $this->invoices($request);
        if (! empty($validated['id'])) {
            $query->whereKey((int) $validated['id']);
        }
        if (! empty($validated['search'])) {
            $search = $this->digits($validated['search']);
            $query->where(fn (Builder $query) => $query->whereInvoiceNumber($search)
                ->orWhere('id', ctype_digit($search) ? (int) $search : 0));
        }
        if (! empty($validated['before'])) {
            $query->where('id', '<', $validated['before']);
        }
        if (! empty($validated['after'])) {
            $query->where('id', '>', $validated['after'])->orderBy('id');
        } else {
            $query->orderByDesc('id');
        }
        $order = $query->first();
        abort_unless($order !== null, 404, empty($validated['after']) ? 'لا توجد فاتورة مبيعات أقدم.' : 'لا توجد فاتورة مبيعات أحدث.');

        return response()->json(['invoice' => $this->present($user, $order)]);
    }

    /**
     * The web «استعلام» list: up to 100 invoices, newest first, matching a number, a customer's name
     * or phone, or an invoice id.
     */
    public function search(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $query = $this->invoices($request)->with('branch:id,name');
        $search = $this->digits((string) ($validated['search'] ?? ''));
        if ($search !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
            $query->where(function (Builder $query) use ($search, $like): void {
                $query->whereInvoiceNumber($search, partial: true)
                    ->orWhereLike('customer_name', $like)->orWhereLike('customer_phone', $like);
                if (ctype_digit($search)) {
                    $query->orWhere('id', (int) $search);
                }
            });
            $query->orderByRaw('CASE WHEN invoice_number = ? THEN 0 ELSE 1 END', [strtoupper(ScannedCode::documentNumber($search))]);
        }

        return response()->json(['invoices' => $query->orderByDesc('id')->limit(100)->get()
            ->map(fn (Order $order): array => [
                'id' => $order->id,
                'invoice_number' => $order->invoice_number,
                'invoice_date' => ($order->invoice_date ?? $order->created_at)?->format('Y-m-d'),
                'customer_name' => $order->customer_name,
                'branch_name' => $order->branch?->name,
                'type' => $order->type,
                'total' => (float) $order->total,
                'paid_amount' => (float) $order->paid_amount,
            ])->all()]);
    }

    /** Saves a new sales invoice, or edits one when `order_id` is sent. */
    public function store(Request $request, SalesInvoiceWriter $writer): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer'],
            'order_id' => ['nullable', 'integer', 'prohibits:offline_sold_at'],
            'customer_id' => ['required', 'integer'],
            'invoice_date' => ['nullable', 'date'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001', 'max:999999'],
            'items.*.price' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'items.*.cost' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'items.*.bonus' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
            'items.*.total' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'tax_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'paid_amount' => ['nullable', 'numeric', 'min:0', 'max:999999999', 'decimal:0,2'],
            'payment_method' => ['nullable', 'in:cash,card,bank_transfer,cheque'],
            'notes' => ['nullable', 'string', 'max:2000'],
            // The «طلبية» this new invoice is made from; it is closed with the invoice.
            'customer_order_id' => ['nullable', 'integer', 'prohibits:order_id'],
            // A deleted invoice saved back under its own number.
            'restore_order_id' => ['nullable', 'integer', 'prohibits:order_id,offline_sold_at'],
        ] + OfflineSale::rules());
        $user = $this->staffUser($request);
        $editing = ! empty($validated['order_id']);
        abort_unless($user->hasPermission($editing ? 'sales_invoices.edit' : 'sales_invoices.create'), 403,
            'لا تملك صلاحية حفظ أو تعديل فاتورة المبيعات.');
        if ((float) ($validated['paid_amount'] ?? 0) > 0) {
            abort_unless($user->hasPermission('accounting.receipt.create'), 403, 'لا تملك صلاحية إنشاء سند قبض.');
        }
        $branchId = (int) $validated['branch_id'];
        abort_unless(Branch::query()->where('tenant_id', $user->tenant_id)->whereKey($branchId)->exists(), 404);
        if (! $editing && ! DataScope::unrestricted($user)
            && ! in_array($branchId, app(DataScope::class)->creatableBranchIds($user, 'sales'), true)) {
            abort(403, DataScope::refusal('sales'));
        }

        $order = $writer->save($user, $validated, OfflineSale::soldAt($validated));

        return response()->json([
            'message' => $editing ? 'تم تعديل فاتورة المبيعات بنجاح.' : 'تم حفظ فاتورة المبيعات بنجاح.',
            'invoice' => $this->present($user, $order),
        ], $editing ? 200 : 201);
    }

    /** A receipt voucher on a saved invoice, or one of its receipts changed (`payment_id`). */
    public function settle(Request $request, int $order, SalesInvoiceWriter $writer): JsonResponse
    {
        $validated = $request->validate([
            'payment_id' => ['nullable', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999999'],
            'payment_method' => ['required', 'in:cash,card,bank_transfer,cheque'],
            'payment_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);
        $user = $this->staffUser($request);
        $editing = ! empty($validated['payment_id']);
        abort_unless($user->hasPermission($editing ? 'accounting.receipt.edit' : 'accounting.receipt.create'), 403,
            $editing ? 'لا تملك صلاحية تعديل سند القبض.' : 'لا تملك صلاحية إنشاء سند قبض.');
        $saved = $writer->settle($user, $order, (float) $validated['amount'], $validated['payment_method'],
            $validated['payment_date'] ?? null, $validated['notes'] ?? null, $editing ? (int) $validated['payment_id'] : null);

        return response()->json([
            'message' => $editing ? 'تم تعديل سند القبض المرتبط بالفاتورة.' : 'تم حفظ سند القبض وربطه بفاتورة المبيعات.',
            'invoice' => $this->present($user, $saved),
        ]);
    }

    /** Deletes a saved invoice; `delete_receipts` says whether its receipt vouchers go with it. */
    public function destroy(Request $request, int $order, SalesInvoiceWriter $writer): JsonResponse
    {
        $deleteReceipts = $request->boolean('delete_receipts');
        $number = $writer->delete($this->staffUser($request), $order, $deleteReceipts);

        return response()->json(['message' => $deleteReceipts
            ? 'تم حذف فاتورة المبيعات '.$number.' وإرجاع مخزونها وتعديل رصيد الزبون.'
            : 'تم حذف فاتورة المبيعات '.$number.' وإرجاع مخزونها، وبقيت سندات القبض كسندات عادية غير مرتبطة بفاتورة.']);
    }

    /**
     * The sales invoice PDF the web page prints (A4, or the store's thermal roll; `paper=80mm` asks for
     * the roll), with the paper it was laid out on in `X-Print-Paper`.
     */
    public function pdf(Request $request, int $order): mixed
    {
        $paper = PrintPaper::forPrint(is_string($request->query('paper')) ? $request->query('paper') : null,
            (int) $request->user()->tenant_id);
        $response = app(TenantInvoicePdfController::class)->sales($request, $order);
        $response->headers->set('X-Print-Paper', $paper);

        return $response;
    }

    /** «حركة الصنف»: the product's last 100 sales, returns and purchases in the branch asked for, or the user's own. */
    public function movement(Request $request, int $product): JsonResponse
    {
        $user = $this->staffUser($request);
        $validated = $request->validate(['branch_id' => ['nullable', 'integer']]);
        abort_unless(ProductMovement::allowed($user), 403);
        $branchId = isset($validated['branch_id']) ? (int) $validated['branch_id'] : $user->activeBranchId();
        $tenantId = (int) $user->tenant_id;
        $name = DB::table('products')->where('tenant_id', $tenantId)->where('id', $product)->value('name');
        abort_unless($name !== null, 404);

        return response()->json([
            'product' => $name,
            'rows' => ProductMovement::query($user, $tenantId, $branchId, $product)->limit(100)->get()
                ->map(fn (object $row): array => [
                    'date' => substr((string) $row->event_date, 0, 16),
                    'kind' => $row->kind,
                    'label' => ProductMovement::label($row->kind, $row->returned_to_stock),
                    'party' => $row->party_name ?: ($row->kind === 'purchase' ? 'بدون مورد' : 'زبون عام'),
                    'quantity' => (float) $row->quantity,
                    'price' => (float) $row->price,
                    'reference' => (string) $row->reference,
                    'invoice_id' => (int) $row->invoice_id,
                ])->all(),
        ]);
    }

    /** @return Builder<Order> */
    private function invoices(Request $request): Builder
    {
        $user = $this->staffUser($request);
        $query = Order::query()->where('tenant_id', $user->tenant_id)->where('status', 'completed')
            ->where(fn (Builder $query) => $query->where('type', 'wholesale')
                ->orWhere(fn (Builder $pos) => $pos->where('type', 'pos')->whereNotNull('customer_id')));
        app(DataScope::class)->apply($query, $user, 'sales');

        return $query;
    }

    private function digits(string $text): string
    {
        return trim(strtr(trim($text), array_combine(mb_str_split('٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹'), str_split('01234567890123456789'))));
    }

    /** @return array<string, mixed> */
    private function present(User $user, Order $order): array
    {
        $tenantId = (int) $user->tenant_id;
        $seesCost = $user->hasPermission('products.cost.view');
        $items = DB::table('order_items as i')->leftJoin('products as pr', 'pr.id', '=', 'i.product_id')
            ->leftJoin('branch_products as bp', fn ($join) => $join->on('bp.product_id', '=', 'i.product_id')
                ->where('bp.branch_id', '=', $order->branch_id))
            ->where('i.order_id', $order->id)->orderBy('i.id')
            ->get(['i.product_id', 'pr.name', 'pr.product_number', 'i.quantity', 'i.bonus_quantity',
                'i.unit_price', 'i.discount', 'i.total_price', 'i.cost_price', 'bp.stock_quantity']);
        $receipts = Payment::query()->where('tenant_id', $tenantId)->where('order_id', $order->id)->where('type', 'receipt')
            ->orderBy('id')->get();
        $received = (float) $receipts->sum(fn (Payment $payment): float => (float) $payment->amount);
        $customer = $order->customer_id
            ? DB::table('parties')->where('tenant_id', $tenantId)->where('id', $order->customer_id)->first(['name', 'phone', 'current_balance'])
            : null;
        $writer = app(SalesInvoiceWriter::class);
        $mayChange = $writer->mayChange($user, $order);
        $hasReturns = Order::query()->where('tenant_id', $tenantId)->where('original_order_id', $order->id)->exists();

        return [
            'id' => $order->id,
            'type' => $order->type,
            'invoice_number' => $order->invoice_number,
            'invoice_date' => ($order->invoice_date ?? $order->created_at)?->format('Y-m-d'),
            'created_at' => $order->created_at?->toIso8601String(),
            'created_device' => $order->created_device,
            'branch_id' => (int) $order->branch_id,
            'customer_id' => $order->customer_id ? (int) $order->customer_id : null,
            'customer_name' => $order->customer_name ?: $customer?->name,
            'customer_phone' => $order->customer_phone ?: $customer?->phone,
            'customer_balance' => $customer?->current_balance !== null ? (float) $customer->current_balance : null,
            'subtotal' => (float) $order->subtotal,
            'discount' => (float) $order->discount,
            'tax_percent' => (float) ($order->tax_percent ?? 0),
            'tax_amount' => (float) $order->tax_amount,
            'delivery_fee' => (float) $order->delivery_fee,
            'total' => (float) $order->total,
            'total_cost' => $seesCost ? (float) $order->total_cost : null,
            'total_profit' => $seesCost ? (float) $order->total_profit : null,
            'paid_amount' => $received > 0
                ? min((float) $order->total, $received + ($order->type === 'pos' ? (float) $order->delivery_fee : 0))
                : (float) $order->paid_amount,
            'payment_status' => $order->payment_status,
            'notes' => $order->notes,
            'show_tax' => TenantSetting::getBool($tenantId, 'show_tax', true),
            'editable' => $order->type === 'wholesale' && ! $hasReturns && $mayChange && $user->hasPermission('sales_invoices.edit'),
            'deletable' => ! $hasReturns && $mayChange && $user->hasPermission('sales_invoices.delete'),
            'receipts' => $receipts->map(fn (Payment $payment): array => [
                'id' => $payment->id,
                'voucher_number' => $payment->voucher_number,
                'amount' => (float) $payment->amount,
                'payment_method' => $payment->payment_method,
                'payment_date' => $payment->payment_date->format('Y-m-d'),
                'notes' => $payment->notes,
            ])->all(),
            'items' => $items->map(fn ($item): array => [
                'product_id' => (int) $item->product_id,
                'name' => $item->name ?? 'مادة محذوفة',
                'product_number' => $item->product_number,
                'quantity' => (float) $item->quantity,
                'bonus' => (float) ($item->bonus_quantity ?? 0),
                'price' => (float) $item->unit_price,
                'discount' => (float) $item->discount,
                'total' => (float) $item->total_price,
                'cost' => $seesCost ? (float) $item->cost_price : null,
                'stock' => $item->stock_quantity !== null ? (float) $item->stock_quantity : null,
            ])->all(),
        ];
    }
}
