<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\TenantInvoicePdfController;
use App\Models\Branch;
use App\Models\User;
use App\Services\DataScope;
use App\Services\OfflineSale;
use App\Services\PrintPaper;
use App\Services\PurchaseWriter;
use App\Services\ScannedCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The cashier app's «فاتورة مشتريات»: the same purchase invoices as the web page, through the API. */
class PurchaseInvoiceController extends Controller
{
    /** One purchase invoice: the newest, the one before/after another, or one found by its number. */
    public function show(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer'],
            'before' => ['nullable', 'integer'],
            'after' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $user = $this->staffUser($request);
        $query = DB::table('purchases')->where('tenant_id', $user->tenant_id)->whereNull('deleted_at');
        app(DataScope::class)->apply($query, $user, 'purchases');
        if (! empty($validated['search'])) {
            $search = trim($validated['search']);
            $query->where(fn ($query) => $query->where('reference_number', $search)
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
        $purchase = $query->first();
        abort_unless($purchase !== null, 404, 'لا توجد فاتورة مشتريات مطابقة.');

        return response()->json(['purchase' => $this->present($user, (int) $purchase->id)]);
    }

    /**
     * The web «استعلام» list: up to 100 invoices, newest first, matching a number, a supplier's
     * name or phone, or an invoice id.
     */
    public function search(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $user = $this->staffUser($request);
        $query = DB::table('purchases as p')->leftJoin('parties as s', 's.id', '=', 'p.supplier_id')
            ->leftJoin('branches as b', 'b.id', '=', 'p.branch_id')
            ->where('p.tenant_id', $user->tenant_id)->whereNull('p.deleted_at');
        app(DataScope::class)->apply($query, $user, 'purchases', 'p.branch_id', 'p.created_by');
        $search = trim((string) ($validated['search'] ?? ''));
        if ($search !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
            $query->where(function ($query) use ($search, $like): void {
                $query->whereLike('p.reference_number', $like)
                    ->orWhereLike('p.reference_number', '%'.ScannedCode::documentNumber($search).'%')
                    ->orWhereLike('s.name', $like)->orWhereLike('s.phone', $like);
                if (ctype_digit($search)) {
                    $query->orWhere('p.id', (int) $search);
                }
            });
            $query->orderByRaw('CASE WHEN p.reference_number = ? THEN 0 ELSE 1 END', [ScannedCode::documentNumber($search)])
                ->orderByRaw('CASE WHEN LOWER(p.reference_number) = LOWER(?) THEN 0 ELSE 1 END', [ScannedCode::documentNumber($search)]);
        }

        return response()->json(['purchases' => $query->orderByDesc('p.id')->limit(100)
            ->get(['p.id', 'p.reference_number', 'p.invoice_date', 'p.total', 's.name as supplier_name', 'b.name as branch_name'])
            ->map(fn ($purchase): array => [
                'id' => (int) $purchase->id,
                'reference_number' => $purchase->reference_number,
                'invoice_date' => $purchase->invoice_date ? substr((string) $purchase->invoice_date, 0, 10) : null,
                'supplier_name' => $purchase->supplier_name,
                'branch_name' => $purchase->branch_name,
                'total' => (float) $purchase->total,
            ])->all()]);
    }

    /**
     * The purchase invoice PDF the web page prints (A4, or the store's thermal roll; `paper=80mm`
     * asks for the roll), with the paper it was laid out on in `X-Print-Paper`.
     */
    public function pdf(Request $request, int $purchase): mixed
    {
        $paper = PrintPaper::forPrint(is_string($request->query('paper')) ? $request->query('paper') : null,
            (int) $request->user()->tenant_id);
        $response = app(TenantInvoicePdfController::class)->purchase($request, $purchase);
        $response->headers->set('X-Print-Paper', $paper);

        return $response;
    }

    /** Deletes a saved purchase invoice, as «حذف» on the web page. */
    public function destroy(Request $request, int $purchase, PurchaseWriter $writer): JsonResponse
    {
        $number = $writer->delete($this->staffUser($request), $purchase);

        return response()->json(['message' => 'تم حذف فاتورة المشتريات '.$number.' وسحب مخزونها وتعديل رصيد المورد.']);
    }

    /** Saves a new purchase invoice, or edits one when `purchase_id` is sent. */
    public function store(Request $request, PurchaseWriter $writer): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer'],
            'purchase_id' => ['nullable', 'integer', 'prohibits:offline_sold_at'],
            'supplier_id' => ['required', 'integer'],
            'reference_number' => ['nullable', 'string', 'max:255'],
            'invoice_date' => ['nullable', 'date'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01', 'max:999999'],
            'items.*.price' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'items.*.bonus' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'discount_type' => ['nullable', 'in:fixed,percentage'],
            'paid_amount' => ['nullable', 'numeric', 'min:0', 'max:999999999', 'decimal:0,2'],
            'payment_method' => ['nullable', 'in:cash,card,bank_transfer,cheque'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ] + OfflineSale::rules());
        $user = $this->staffUser($request);
        $editing = ! empty($validated['purchase_id']);
        abort_unless($user->hasPermission($editing ? 'purchases.edit' : 'purchases.create'), 403,
            'لا تملك صلاحية حفظ أو تعديل فاتورة المشتريات.');
        $branchId = (int) $validated['branch_id'];
        abort_unless(Branch::query()->where('tenant_id', $user->tenant_id)->whereKey($branchId)->exists(), 404);
        if (! $editing && ! DataScope::unrestricted($user)
            && ! in_array($branchId, app(DataScope::class)->creatableBranchIds($user, 'purchases'), true)) {
            abort(403, DataScope::refusal('purchases'));
        }

        $purchaseId = $writer->save($user, $validated, OfflineSale::soldAt($validated));

        return response()->json([
            'message' => $editing ? 'تم تعديل فاتورة المشتريات.' : 'تم حفظ فاتورة المشتريات.',
            'purchase' => $this->present($user, $purchaseId),
        ], $editing ? 200 : 201);
    }

    /** @return array<string, mixed> */
    private function present(User $user, int $purchaseId): array
    {
        $purchase = DB::table('purchases as p')->leftJoin('parties as s', 's.id', '=', 'p.supplier_id')
            ->where('p.tenant_id', $user->tenant_id)->where('p.id', $purchaseId)
            ->first(['p.*', 's.name as supplier_name', 's.current_balance as supplier_balance']);
        $items = DB::table('purchase_items as i')->leftJoin('products as pr', 'pr.id', '=', 'i.product_id')
            ->where('i.purchase_id', $purchaseId)->orderBy('i.id')
            ->leftJoin('branch_products as bp', fn ($join) => $join->on('bp.product_id', '=', 'i.product_id')
                ->where('bp.branch_id', '=', $purchase->branch_id))
            ->get(['i.product_id', 'pr.name', 'pr.product_number', 'i.quantity', 'i.bonus_quantity', 'i.unit_cost', 'i.subtotal',
                'bp.stock_quantity']);
        $hasReturns = DB::table('purchase_returns')->where('tenant_id', $user->tenant_id)->where('purchase_id', $purchaseId)->exists();
        $mayChange = app(DataScope::class)->canChange($user, 'purchases',
            $purchase->branch_id ? (int) $purchase->branch_id : null, $purchase->created_by ? (int) $purchase->created_by : null);

        return [
            'id' => (int) $purchase->id,
            'reference_number' => $purchase->reference_number,
            'invoice_number' => $purchase->reference_number,
            'invoice_date' => $purchase->invoice_date ? substr((string) $purchase->invoice_date, 0, 10) : null,
            'created_at' => $purchase->created_at,
            'branch_id' => (int) $purchase->branch_id,
            'supplier_id' => $purchase->supplier_id ? (int) $purchase->supplier_id : null,
            'supplier_name' => $purchase->supplier_name,
            'supplier_balance' => $purchase->supplier_balance !== null ? (float) $purchase->supplier_balance : null,
            'total' => (float) $purchase->total,
            'tax_amount' => (float) ($purchase->tax_amount ?? 0),
            'created_device' => $purchase->created_device ?? null,
            'paid_amount' => (float) $purchase->paid_amount,
            'payment_status' => $purchase->payment_status,
            'notes' => $purchase->notes,
            'editable' => ! $hasReturns && $mayChange && $user->hasPermission('purchases.edit'),
            'items' => $items->map(fn ($item): array => [
                'product_id' => (int) $item->product_id,
                'name' => $item->name ?? 'مادة محذوفة',
                'product_number' => $item->product_number,
                'quantity' => (float) $item->quantity,
                'bonus' => (float) ($item->bonus_quantity ?? 0),
                'price' => (float) $item->unit_cost,
                // What was taken off the line, so the line total stays exactly as saved.
                'discount' => round(max(0, (float) $item->unit_cost * (float) $item->quantity - (float) $item->subtotal), 2),
                'total' => (float) $item->subtotal,
                'stock' => $item->stock_quantity !== null ? (float) $item->stock_quantity : null,
            ])->all(),
        ];
    }
}
