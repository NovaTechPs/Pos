<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccountNote;
use App\Models\Branch;
use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseReturn;
use App\Models\User;
use App\Services\PosProductSearch;
use App\Services\ReportingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The web «مركز التقارير» for the POS app: the same reports, filters, columns and totals,
 * built by the same ReportingService, as JSON.
 */
class ReportCenterController extends Controller
{
    private const PER_PAGE = 30;

    /** Reports are for staff accounts only, never store customers. */
    private function staff(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /** Reports the user may open, grouped as on the web, and the branches they may pick. */
    public function index(Request $request): JsonResponse
    {
        $user = $this->staff($request);
        $allowed = (new ReportingService($user, null, false))->availableReports();
        abort_if($allowed === [], 403, 'لا تملك صلاحية على أي تقرير.');
        $groups = [];
        foreach (ReportingService::NAVIGATION_GROUPS as $group => $keys) {
            $reports = [];
            foreach ($keys as $key) {
                if (! isset($allowed[$key])) {
                    continue;
                }
                $allowedBranchIds = ReportingService::allowedBranchIds($user, $key);
                $reports[] = [
                    'key' => $key,
                    'title' => $allowed[$key][0],
                    'all_branches' => $allowedBranchIds === null,
                    'branch_ids' => $allowedBranchIds,
                ];
            }
            if ($reports !== []) {
                $groups[] = ['name' => $group, 'reports' => $reports];
            }
        }

        return response()->json([
            'groups' => $groups,
            'branches' => Branch::query()->where('tenant_id', $user->tenant_id)->orderBy('name')->get(['id', 'name']),
            'own_branch_id' => $user->branch_id ? (int) $user->branch_id : null,
            'can_see_profit' => $user->can('reports.profit'),
        ]);
    }

    /** One page of a report, its columns, totals and notes, with cells formatted as on the web. */
    public function show(Request $request, string $report): JsonResponse
    {
        abort_unless(isset(ReportingService::REPORTS[$report]), 404);
        $request->validate([
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'delivery_details' => ['nullable', 'boolean'],
        ]);
        if ($report === 'statement') {
            $request->validate(['party_id' => ['required', 'integer', 'min:1']], ['party_id.required' => 'اختر زبوناً أو مورداً أولاً.']);
        }
        $branchId = $request->integer('branch_id') ?: null;
        $service = new ReportingService($this->staff($request), $branchId, false, $report);
        $filters = [
            'from' => $request->query('from', today()->startOfMonth()->toDateString()),
            'to' => $request->query('to', today()->toDateString()),
            'party_id' => $request->query('party_id'),
            'product_id' => $request->query('product_id'),
            'search' => (string) $request->query('search', ''),
            'column_filters' => (array) $request->query('column_filters', []),
            'party_type' => $request->query('party_type', 'all'),
            'balance_side' => $request->query('balance_side', 'all'),
            'stock_filter' => $request->query('stock_filter', 'all'),
            'source' => (string) $request->query('source', ''),
            'sale_kind' => (string) $request->query('sale_kind', ''),
            'invoice_scope' => (string) $request->query('invoice_scope', ''),
            'cost_method' => $request->query('cost_method', 'recorded'),
            'product_view' => $request->query('product_view', 'summary'),
            'voucher_type' => (string) $request->query('voucher_type', ''),
            'payment_method' => (string) $request->query('payment_method', ''),
        ];
        $definition = $service->prepare($report, $filters);
        $rows = $definition['query']->paginate(self::PER_PAGE);
        $columns = $definition['columns'];
        // «بيانات التوصيل» as on the web: its own column in the invoice reports, after the
        // description of a sales invoice in the statement.
        if ($request->boolean('delivery_details') && in_array($report, ReportingService::DELIVERY_DETAIL_REPORTS, true)) {
            $delivery = $service->invoiceDeliveryDetails($rows->items());
            foreach ($rows->items() as $row) {
                if ($report === 'statement') {
                    if ((int) ($row->source_order ?? 0) === 1 && isset($delivery[(int) ($row->source_id ?? 0)])) {
                        $row->description = trim(($row->description ?? '').' 🚚 '.$delivery[(int) $row->source_id]);
                    }
                } else {
                    $row->delivery_details = ($row->invoice_type ?? '') !== 'purchase' ? ($delivery[(int) ($row->invoice_id ?? 0)] ?? null) : null;
                }
            }
            if ($report !== 'statement') {
                $columns['delivery_details'] = 'بيانات التوصيل';
            }
        }

        return response()->json([
            'key' => $report,
            'title' => ReportingService::REPORTS[$report][0],
            'from' => $filters['from'],
            'to' => $filters['to'],
            'branch_id' => $service->branchId,
            'branch_name' => $service->branchId
                ? Branch::query()->whereKey($service->branchId)->value('name')
                : 'كل الفروع',
            'columns' => collect($columns)->map(fn (string $label, string $key): array => ['key' => $key, 'label' => $label])->values(),
            'rows' => collect($rows->items())->map(fn (object $row): array => collect($columns)
                ->map(fn (string $label, string $key): string => ReportingService::formatCell($key, $row->{$key} ?? null))
                ->values()->all())->all(),
            'summary' => collect($definition['summary'])->map(fn (mixed $value, string $label): array => [
                'label' => $label,
                'value' => number_format((float) $value, 2, '.', ','),
            ])->values(),
            'notes' => $definition['notes'],
            // Rows open their invoice or voucher in the app: [source_order, source_id] per row (the statement's
            // documents, and the invoice of reports listed invoice by invoice).
            'documents' => self::documents($report, $rows->items()),
            'page' => $rows->currentPage(),
            'last_page' => $rows->lastPage(),
            'total' => $rows->total(),
        ]);
    }

    /**
     * What each row of a page opens, or null for a report whose rows open nothing.
     *
     * @param  array<int, object>  $rows
     * @return list<array{source_order: int, source_id: int}|null>|null
     */
    private static function documents(string $report, array $rows): ?array
    {
        if ($report === 'statement') {
            return array_values(collect($rows)->map(fn (object $row): ?array => isset($row->source_order, $row->source_id)
                ? ['source_order' => (int) $row->source_order, 'source_id' => (int) $row->source_id] : null)->all());
        }
        if (! collect($rows)->contains(fn (object $row): bool => isset($row->invoice_id))) {
            return null;
        }

        // A sales invoice or return opens as source 1, a purchase invoice as source 3.
        return array_values(collect($rows)->map(fn (object $row): ?array => isset($row->invoice_id)
            ? ['source_order' => ($row->invoice_type ?? null) === 'purchase' ? 3 : 1, 'source_id' => (int) $row->invoice_id] : null)->all());
    }

    /**
     * The invoice, return, voucher or note behind a statement row, read-only, as the app shows it:
     * the same documents the web statement opens (see the reports center's openStatementDocument).
     */
    public function statementDocument(Request $request): JsonResponse
    {
        $user = $this->staff($request);
        $reports = (new ReportingService($user, null, false))->availableReports();
        $data = $request->validate([
            'source_order' => ['required', 'integer', 'between:1,8'],
            'source_id' => ['required', 'integer', 'min:1'],
        ]);
        $data['source_order'] = (int) $data['source_order'];
        $tenantId = $user->tenant_id;
        $id = (int) $data['source_id'];
        $money = fn (mixed $value): string => number_format((float) $value, 2, '.', ',');
        $date = fn (mixed $value): ?string => $value ? substr((string) $value, 0, 10) : null;
        $lines = fn (string $table, string $key, string $price, string $total) => DB::table($table)
            ->leftJoin('products', 'products.id', '=', $table.'.product_id')->where($table.'.'.$key, $id)->orderBy($table.'.id')
            ->get(['products.name', $table.'.quantity', $table.'.'.$price.' as price', $table.'.'.$total.' as total'])
            ->map(fn (object $line): array => ['name' => $line->name ?? 'صنف', 'quantity' => (float) $line->quantity, 'price' => $money($line->price), 'total' => $money(abs((float) $line->total))])->all();
        /** @var array<string, string> $methods */
        $methods = ['cash' => 'نقداً', 'card' => 'بطاقة', 'bank_transfer' => 'تحويل بنكي', 'transfer' => 'تحويل', 'cheque' => 'شيك', 'check' => 'شيك'];

        $document = match (true) {
            in_array($data['source_order'], [1, 2, 6], true) => (function () use ($tenantId, $id, $data, $money, $date, $lines): array {
                $order = Order::query()->where('tenant_id', $tenantId)->with('party:id,name,type')->findOrFail($id);
                $isReturn = $order->type === 'return';
                if ($data['source_order'] === 6) {
                    return ['party' => $order->party, 'document' => [
                        'title' => 'سند قبض — دفعة على الفاتورة '.$order->invoice_number, 'number' => $order->invoice_number,
                        'date' => $date($order->invoice_date ?? $order->created_at), 'notes' => null, 'lines' => [],
                        'totals' => [['label' => 'المدفوع على الفاتورة', 'value' => $money($order->paid_amount)]],
                    ]];
                }

                return ['party' => $order->party, 'document' => [
                    'title' => ($isReturn ? 'مردود مبيعات ' : 'فاتورة مبيعات ').$order->invoice_number, 'number' => $order->invoice_number,
                    'date' => $date($order->invoice_date ?? $order->created_at), 'notes' => $order->notes,
                    'lines' => $lines('order_items', 'order_id', 'unit_price', 'total_price'),
                    'totals' => array_values(array_filter([
                        ['label' => 'المجموع', 'value' => $money(abs((float) $order->subtotal))],
                        (float) $order->discount ? ['label' => 'الخصم', 'value' => $money($order->discount)] : null,
                        (float) $order->tax_amount ? ['label' => 'الضريبة', 'value' => $money($order->tax_amount)] : null,
                        (float) $order->delivery_fee ? ['label' => 'التوصيل', 'value' => $money($order->delivery_fee)] : null,
                        ['label' => 'الإجمالي', 'value' => $money(abs((float) $order->total))],
                        ['label' => $isReturn ? 'المبلغ المسترد' : 'المدفوع', 'value' => $money(abs((float) $order->paid_amount))],
                    ])),
                ]];
            })(),
            in_array($data['source_order'], [3, 7], true) => (function () use ($tenantId, $id, $money, $date, $lines): array {
                $purchase = Purchase::query()->where('tenant_id', $tenantId)->with('supplier:id,name,type')->findOrFail($id);

                return ['party' => $purchase->supplier, 'document' => [
                    'title' => 'فاتورة مشتريات '.$purchase->reference_number, 'number' => $purchase->reference_number,
                    'date' => $date($purchase->invoice_date ?? $purchase->created_at), 'notes' => $purchase->notes,
                    'lines' => $lines('purchase_items', 'purchase_id', 'unit_cost', 'subtotal'),
                    'totals' => array_values(array_filter([
                        (float) $purchase->tax_amount ? ['label' => 'الضريبة', 'value' => $money($purchase->tax_amount)] : null,
                        ['label' => 'الإجمالي', 'value' => $money(abs((float) $purchase->total))],
                        ['label' => 'المدفوع', 'value' => $money($purchase->paid_amount)],
                    ])),
                ]];
            })(),
            $data['source_order'] === 4 => (function () use ($tenantId, $id, $money, $date, $lines): array {
                $return = PurchaseReturn::query()->where('tenant_id', $tenantId)->with('supplier:id,name,type')->findOrFail($id);

                return ['party' => $return->supplier, 'document' => [
                    'title' => 'مردود مشتريات '.$return->reference_number, 'number' => $return->reference_number,
                    'date' => $date($return->created_at), 'notes' => $return->notes,
                    'lines' => $lines('purchase_return_items', 'purchase_return_id', 'unit_cost', 'subtotal'),
                    'totals' => array_values(array_filter([
                        (float) $return->discount ? ['label' => 'الخصم', 'value' => $money($return->discount)] : null,
                        ['label' => 'الإجمالي', 'value' => $money(abs((float) $return->total))],
                        ['label' => 'المسترد', 'value' => $money($return->paid_amount)],
                    ])),
                ]];
            })(),
            $data['source_order'] === 5 => (function () use ($tenantId, $id, $money, $date, $methods): array {
                $payment = Payment::query()->where('tenant_id', $tenantId)->with(['party:id,name,type', 'order:id,invoice_number', 'purchase:id,reference_number'])->findOrFail($id);
                $linked = $payment->order->invoice_number ?? $payment->purchase?->reference_number;

                return ['party' => $payment->party, 'document' => [
                    'title' => ($payment->type === 'receipt' ? 'سند قبض ' : 'سند صرف ').$payment->voucher_number, 'number' => $payment->voucher_number,
                    'date' => $date($payment->payment_date ?? $payment->created_at), 'notes' => $payment->notes, 'lines' => [],
                    'totals' => array_filter([
                        ['label' => 'المبلغ', 'value' => $money(abs((float) $payment->amount))],
                        ['label' => 'طريقة الدفع', 'value' => $methods[$payment->payment_method] ?? (string) $payment->payment_method],
                        $linked ? ['label' => 'على الفاتورة', 'value' => $linked] : null,
                    ]),
                ]];
            })(),
            default => (function () use ($tenantId, $id, $money, $date): array {
                $note = AccountNote::query()->where('tenant_id', $tenantId)->with('party:id,name,type')->findOrFail($id);

                return ['party' => $note->party, 'document' => [
                    'title' => $note->label().' '.$note->note_number, 'number' => $note->note_number,
                    'date' => $date($note->note_date), 'notes' => $note->notes, 'lines' => [],
                    'totals' => [['label' => 'المبلغ', 'value' => $money($note->amount)]],
                ]];
            })(),
        };
        // Documents of parties whose statement this user may open, and the invoices of the reports listed
        // invoice by invoice that this user may open (walk-in sales have no party).
        $onStatement = isset($reports['statement']) && $document['party'] !== null
            && in_array($document['party']->type, ReportingService::statementPartyTypes($user), true);
        $listing = match ($data['source_order']) {
            1, 2 => ['pos-invoices', 'customer-invoice-profit', 'product-history'],
            3 => ['purchases', 'product-history'],
            default => [],
        };
        abort_unless($onStatement || array_intersect($listing, array_keys($reports)) !== [], 403);

        return response()->json([...$document['document'], 'party' => $document['party']->name ?? 'زبون نقدي']);
    }

    /** Customers and suppliers for the report filters, by name, code or phone. */
    public function parties(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'type' => ['nullable', 'in:all,customer,supplier'],
        ]);
        $search = trim($validated['search'] ?? '');
        $types = match ($validated['type'] ?? 'all') {
            'customer' => ['customer', 'both'],
            'supplier' => ['supplier', 'both'],
            default => ['customer', 'supplier', 'both'],
        };
        $parties = Party::query()->where('tenant_id', $this->staff($request)->tenant_id)
            ->whereIn('type', $types)
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('name', 'like', '%'.$search.'%')
                ->orWhere('code', 'like', '%'.$search.'%')
                ->orWhere('phone', 'like', '%'.$search.'%')))
            ->orderBy('name')->orderBy('id')->limit(50)
            ->get(['id', 'name', 'code', 'type', 'current_balance']);

        return response()->json(['parties' => $parties]);
    }

    /** Products for the report filters, matched like the POS search (name, number or barcode). */
    public function products(Request $request, PosProductSearch $search): JsonResponse
    {
        $validated = $request->validate(['search' => ['required', 'string', 'max:120']]);
        $tenantId = (int) $this->staff($request)->tenant_id;
        $text = trim($validated['search']);
        $find = fn (callable $match) => Product::withoutGlobalScopes()->where('tenant_id', $tenantId)->whereNull('deleted_at')
            ->tap(fn ($query) => $match($query->getQuery()))
            ->orderBy('name')->limit(30)->get(['id', 'name', 'product_number']);
        // Prefix matches first, then any part of the name, as the POS search does.
        $products = $find(fn ($query) => $search->apply($query, $text, $tenantId));
        if ($products->isEmpty()) {
            $products = $find(fn ($query) => $search->applyContains($query, $text));
        }

        return response()->json(['products' => $products]);
    }
}
