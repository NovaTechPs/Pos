<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\CustomerOrder;
use App\Services\CustomerOrderBook;
use App\Services\DataScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The cashier app's «الطلبيات»: orders taken for a customer's next visit. Saving one moves neither stock
 * nor the customer's balance; it waits for its goods and is turned into a sales invoice when it is sent.
 */
class CustomerOrderController extends Controller
{
    /** The orders by status (open by default), newest first, after checking the waiting ones against the stock. */
    public function index(Request $request, CustomerOrderBook $book): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'in:open,all,'.implode(',', array_keys(CustomerOrder::STATUSES))],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $tenantId = (int) $request->user()->tenant_id;
        $book->refreshOpen($tenantId);
        $status = $validated['status'] ?? 'open';
        $search = trim((string) ($validated['search'] ?? ''));
        $orders = $this->orders($request)
            ->when($status === 'open', fn (Builder $query) => $query->whereIn('status', CustomerOrder::OPEN))
            ->when(! in_array($status, ['open', 'all'], true), fn (Builder $query) => $query->where('status', $status))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('reference', 'like', '%'.$search.'%')->orWhere('customer_name', 'like', '%'.$search.'%')))
            ->with(['items', 'order:id,invoice_number', 'creator:id,name', 'branch:id,name'])
            ->orderByRaw("CASE status WHEN 'ready' THEN 0 WHEN 'waiting' THEN 1 WHEN 'processing' THEN 2 ELSE 3 END")
            ->latest('id')->limit(100)->get();

        return response()->json([
            'orders' => $orders->map(fn (CustomerOrder $order): array => $this->present($request, $order, $book))->values(),
            'ready_count' => $book->readyCount($tenantId),
        ]);
    }

    public function show(Request $request, int $order, CustomerOrderBook $book): JsonResponse
    {
        $found = $this->orders($request)->with(['items', 'order:id,invoice_number', 'creator:id,name', 'branch:id,name'])->findOrFail($order);

        return response()->json(['order' => $this->present($request, $book->refresh($found), $book)]);
    }

    /** A new order, or an open staff order changed (`order_id`). */
    public function store(Request $request, CustomerOrderBook $book): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer'],
            'order_id' => ['nullable', 'integer'],
            'customer_id' => ['required', 'integer'],
            'visit_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001', 'max:999999'],
            'items.*.price' => ['required', 'numeric', 'min:0', 'max:999999999'],
        ]);
        $user = $this->staffUser($request);
        $branchId = (int) $validated['branch_id'];
        abort_unless(Branch::query()->where('tenant_id', $user->tenant_id)->whereKey($branchId)->exists(), 404);
        $editing = ! empty($validated['order_id']);
        if ($editing) {
            $current = $this->orders($request)->findOrFail((int) $validated['order_id']);
            abort_unless(app(DataScope::class)->canChange($user, 'sales', (int) $current->branch_id, $current->created_by ? (int) $current->created_by : null),
                403, DataScope::refusal('sales'));
            $validated['branch_id'] = (int) $current->branch_id;
        } elseif (! DataScope::unrestricted($user)
            && ! in_array($branchId, app(DataScope::class)->creatableBranchIds($user, 'sales'), true)) {
            abort(403, DataScope::refusal('sales'));
        }

        $order = $book->save($user, $validated)->load(['items', 'order:id,invoice_number', 'creator:id,name', 'branch:id,name']);

        return response()->json([
            'message' => match (true) {
                $editing => 'تم تعديل الطلبية '.$order->reference.'.',
                $order->status === 'ready' => 'تم حفظ الطلبية '.$order->reference.'، وكل أصنافها متوفرة.',
                default => 'تم حفظ الطلبية '.$order->reference.' بانتظار البضاعة.',
            },
            'order' => $this->present($request, $order, $book),
        ], $editing ? 200 : 201);
    }

    /** «قيد التجهيز», «إلغاء», or `open` to check it against the stock again. */
    public function status(Request $request, int $order, CustomerOrderBook $book): JsonResponse
    {
        $validated = $request->validate(['status' => ['required', 'in:processing,cancelled,open']]);
        $user = $this->staffUser($request);
        $found = $this->orders($request)->whereNull('order_id')->whereIn('status', CustomerOrder::OPEN)->findOrFail($order);
        abort_unless($found->source === 'staff' || $user->hasPermission('store.orders.update'), 403);
        abort_unless(app(DataScope::class)->canChange($user, 'sales', (int) $found->branch_id, $found->created_by ? (int) $found->created_by : null),
            403, DataScope::refusal('sales'));
        $found->forceFill(['status' => $validated['status'] === 'open' ? ($found->source === 'staff' ? 'waiting' : 'new') : $validated['status']])->save();
        $book->refresh($found);

        return response()->json([
            'message' => $validated['status'] === 'cancelled' ? 'تم إلغاء الطلبية.' : 'تم تحديث حالة الطلبية.',
            'order' => $this->present($request, $found->load(['items', 'order:id,invoice_number', 'creator:id,name', 'branch:id,name']), $book),
        ]);
    }

    /** @return Builder<CustomerOrder> */
    private function orders(Request $request): Builder
    {
        $user = $this->staffUser($request);
        $query = CustomerOrder::query()->where('tenant_id', $user->tenant_id);
        // Online shop orders stay with those who handle the shop.
        if (! $user->hasPermission('store.orders.view')) {
            $query->where('source', 'staff');
        }

        return app(DataScope::class)->apply($query, $user, 'sales');
    }

    /** @return array<string, mixed> */
    private function present(Request $request, CustomerOrder $order, CustomerOrderBook $book): array
    {
        $lines = $book->lines($order);
        $open = ! $order->order_id && in_array($order->status, CustomerOrder::OPEN, true);
        $invoices = $book->invoices($order);
        $remaining = $lines->sum('remaining');

        return [
            'id' => $order->id,
            'reference' => $order->reference,
            'source' => $order->source,
            'status' => $order->status,
            'status_label' => $order->statusLabel(),
            'branch_id' => (int) $order->branch_id,
            'branch_name' => $order->branch?->name,
            'customer_id' => $order->party_id ? (int) $order->party_id : null,
            'customer_name' => $order->customer_name,
            'customer_phone' => $order->customer_phone,
            'visit_date' => $order->visit_date?->toDateString(),
            'notes' => $order->notes,
            'total' => (float) $order->total,
            'invoice_id' => $order->order_id ? (int) $order->order_id : null,
            'invoice_number' => $order->order?->invoice_number,
            // Every invoice made from it; more than one when it was invoiced in parts.
            'invoices' => $invoices,
            'partly_invoiced' => $open && $invoices !== [],
            'remaining_total' => round($lines->sum(fn (array $line): float => $line['remaining'] * $line['price']), 2),
            'created_by' => $order->creator?->name,
            'created_at' => $order->created_at?->format('Y-m-d H:i'),
            'items' => $lines->all(),
            'short_lines' => $lines->filter(fn (array $line): bool => $line['short'] > 0)->count(),
            // Lines with something in stock now: «فوترة المتوفر» can invoice them before the rest arrives.
            'available_lines' => $lines->filter(fn (array $line): bool => min($line['remaining'], $line['available']) > 0)->count(),
            'editable' => $open && $order->source === 'staff',
            'convertible' => $open && $remaining > 0 && ($order->source === 'staff' || $this->staffUser($request)->hasPermission('store.orders.update')),
        ];
    }
}
