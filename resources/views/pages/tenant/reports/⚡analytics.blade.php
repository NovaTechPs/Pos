<?php

use Livewire\Component;
use Livewire\WithPagination;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Branch;
use App\Models\Party;
use App\Models\BranchProduct;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Services\ReportingService;
use Illuminate\Validation\ValidationException;

new class extends Component {
    use WithPagination;

    // ============================================================
    // Filters
    // ============================================================

    public string $search = '';
    public string $date_from = '';
    public string $date_to = '';
    public string $payment_status = '';
    public string $invoiceSource = '';
    public string $saleKind = '';
    public ?int $selectedBranchId = null;

    // ============================================================
    // UI state
    // ============================================================

    public ?Order $selectedOrder = null;
    public bool $showDetailsModal = false;
    public bool $showAdvanced = false;

    // ============================================================
    // Mount
    // ============================================================

    public function mount(): void
    {
        $today = Carbon::today()->format('Y-m-d');

        $this->date_from = $today;
        $this->date_to = $today;

        $user = Auth::user();

        $this->selectedBranchId = ($user?->isTenantOwner() || $user?->isSaaSAdmin()) ? null : $user?->activeBranchId();
    }

    // ============================================================
    // Filter updates
    // ============================================================

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedDateFrom(): void
    {
        $this->normalizeDates();
        $this->resetPage();
    }

    public function updatedDateTo(): void
    {
        $this->normalizeDates();
        $this->resetPage();
    }

    public function updatedPaymentStatus(): void
    {
        $this->resetPage();
    }

    public function updatedInvoiceSource(): void
    {
        $this->resetPage();
    }

    public function updatedSaleKind(): void
    {
        $this->resetPage();
    }

    private function normalizeDates(): void
    {
        if ($this->date_from && $this->date_to && $this->date_from > $this->date_to) {
            [$this->date_from, $this->date_to] = [$this->date_to, $this->date_from];
        }
    }

    // ============================================================
    // Quick date ranges
    // ============================================================

    public function setDateRange(string $range): void
    {
        $today = Carbon::today();

        match ($range) {
            'today' => [
                $this->date_from = $today->format('Y-m-d'),
                $this->date_to = $today->format('Y-m-d'),
            ],
            'yesterday' => [
                $this->date_from = $today->copy()->subDay()->format('Y-m-d'),
                $this->date_to = $today->copy()->subDay()->format('Y-m-d'),
            ],
            'week' => [
                $this->date_from = $today->copy()->startOfWeek()->format('Y-m-d'),
                $this->date_to = $today->format('Y-m-d'),
            ],
            'month' => [
                $this->date_from = $today->copy()->startOfMonth()->format('Y-m-d'),
                $this->date_to = $today->format('Y-m-d'),
            ],
            'last_month' => [
                $this->date_from = $today->copy()->subMonth()->startOfMonth()->format('Y-m-d'),
                $this->date_to = $today->copy()->subMonth()->endOfMonth()->format('Y-m-d'),
            ],
            'year' => [
                $this->date_from = $today->copy()->startOfYear()->format('Y-m-d'),
                $this->date_to = $today->format('Y-m-d'),
            ],
            default => null,
        };

        $this->resetPage();
    }

    // ============================================================
    // Reset
    // ============================================================

    public function resetFilters(): void
    {
        $today = Carbon::today()->format('Y-m-d');
        $user = Auth::user();

        $this->search = '';
        $this->date_from = $today;
        $this->date_to = $today;
        $this->payment_status = '';
        $this->invoiceSource = '';
        $this->saleKind = '';
        $this->selectedBranchId = ($user?->isTenantOwner() || $user?->isSaaSAdmin()) ? null : $user?->activeBranchId();

        $this->resetPage();
    }

    // ============================================================
    // Tenant + branch helpers
    // ============================================================

    private function tenantId(): ?int
    {
        $tenantId = session('active_tenant_id');

        if (!$tenantId) {
            $tenantId = Auth::user()?->tenant_id;
        }

        return $tenantId ? (int) $tenantId : null;
    }

    private function validateBranchSelection(): void
    {
        $tenantId = $this->tenantId();
        $user = Auth::user();

        if (! $user?->isTenantOwner() && ! $user?->isSaaSAdmin()) {
            $this->selectedBranchId = $user?->activeBranchId();
            return;
        }

        if (!$tenantId || !$this->selectedBranchId) {
            return;
        }

        $exists = Branch::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($this->selectedBranchId)
            ->exists();

        if (!$exists) {
            $this->selectedBranchId = null;
        }
    }

    public function updatedSelectedBranchId(): void
    {
        $this->validateBranchSelection();
        $this->resetPage();
    }

    private function effectiveBranchId(): ?int
    {
        $user = Auth::user();
        if ($user?->isTenantOwner() || $user?->isSaaSAdmin()) {
            return $this->selectedBranchId ? (int) $this->selectedBranchId : null;
        }

        return $user?->activeBranchId() ?? ($this->selectedBranchId ? (int) $this->selectedBranchId : null);
    }

    // ============================================================
    // Query helpers
    // ============================================================

    private function applyOrderFilters($query, array $types = ['pos', 'wholesale', 'online'])
    {
        $tenantId = $this->tenantId();

        if (!$tenantId) {
            return $query->whereRaw('1 = 0');
        }

        $query
            ->where('orders.tenant_id', $tenantId)
            ->whereIn('orders.type', $types)
            ->where('orders.status', 'completed');

        $branchId = $this->effectiveBranchId();

        if ($branchId) {
            $query->where('orders.branch_id', $branchId);
        }

        if ($this->date_from) {
            $query->whereDate('orders.created_at', '>=', $this->date_from);
        }

        if ($this->date_to) {
            $query->whereDate('orders.created_at', '<=', $this->date_to);
        }

        if ($this->payment_status !== '' && $this->payment_status !== 'all') {
            $query->where('orders.payment_status', $this->payment_status);
        }

        if (in_array($this->invoiceSource, ['pos', 'web', 'api', 'online', 'sync'], true)) {
            $query->where('orders.source', $this->invoiceSource);
        }
        if (in_array($this->saleKind, ['retail', 'wholesale'], true)) {
            $query->where('orders.sale_kind', $this->saleKind);
        }

        $search = trim($this->search);

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('orders.invoice_number', 'like', '%' . $search . '%')
                    ->orWhere('orders.invoice_number', 'like', '%' . \App\Services\ScannedCode::documentNumber($search) . '%')
                    ->orWhere('orders.customer_name', 'like', '%' . $search . '%')
                    ->orWhere('orders.customer_phone', 'like', '%' . $search . '%');
            });
        }

        return $query;
    }

    private function salesQuery()
    {
        return $this->applyOrderFilters(
            Order::query(),
            ['pos', 'wholesale', 'online']
        )->where(fn ($q) => ReportingService::wherePosScreen($q))->whereNull('orders.customer_id');
    }

    private function returnsQuery()
    {
        return $this->applyOrderFilters(
            Order::query(),
            ['return']
        )->where(fn ($q) => ReportingService::wherePosScreen($q))->whereNull('orders.customer_id');
    }

    // ============================================================
    // View order details
    // ============================================================

    public function viewOrderDetails(int $orderId): void
    {
        $tenantId = $this->tenantId();

        if (!$tenantId) {
            return;
        }

        $query = Order::query()
            ->where('tenant_id', $tenantId)
            ->with(['items.product']);

        $branchId = $this->effectiveBranchId();

        if ($branchId) {
            $query->where('branch_id', $branchId);
        }

        $this->selectedOrder = $query->findOrFail($orderId);
        $this->showDetailsModal = true;
    }

    public function closeModal(): void
    {
        $this->showDetailsModal = false;
        $this->selectedOrder = null;
    }

    // ============================================================
    // Export CSV
    // ============================================================

    public function exportCsv()
    {
        $tenantId = $this->tenantId();

        if (!$tenantId) {
            return null;
        }

        $query = $this->salesQuery()->orderBy('orders.id');
        $filename = 'pos-report-' . now()->format('Y-m-d-H-i-s') . '.csv';

        return response()->streamDownload(function () use ($query) {
            $handle = fopen('php://output', 'w');

            // UTF-8 BOM for Arabic in Excel.
            fwrite($handle, "\xEF\xBB\xBF");

            fputcsv($handle, [
                'رقم الفاتورة',
                'التاريخ',
                'الزبون',
                'الهاتف',
                'المجموع الفرعي',
                'الخصم',
                'الضريبة',
                'الإجمالي',
                'المدفوع',
                'المتبقي',
                'حالة الدفع',
                'التكلفة',
                'الربح',
            ]);

            $query->chunkById(500, function ($orders) use ($handle) {
                foreach ($orders as $order) {
                    fputcsv($handle, [
                        $order->invoice_number,
                        $order->created_at?->format('Y-m-d H:i:s'),
                        $order->customer_name ?: 'زبون نقدي',
                        $order->customer_phone,
                        (float) ($order->subtotal ?? 0),
                        (float) ($order->discount ?? 0),
                        (float) ($order->tax_amount ?? 0),
                        (float) ($order->total ?? 0),
                        (float) ($order->paid_amount ?? 0),
                        max(0, (float) ($order->total ?? 0) - (float) ($order->paid_amount ?? 0)),
                        match ($order->payment_status) {
                            'paid' => 'مدفوع',
                            'partial' => 'مدفوع جزئياً',
                            'unpaid' => 'غير مدفوع',
                            default => $order->payment_status,
                        },
                        (float) ($order->total_cost ?? 0),
                        (float) ($order->total_profit ?? 0),
                    ]);
                }
            }, 'orders.id');

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    // ============================================================
    // Render
    // ============================================================

    public function render()
    {
        $tenantId = $this->tenantId();
        $user = Auth::user();

        if (!$tenantId) {
            return $this->view([
                'orders' => Order::query()->whereRaw('1 = 0')->paginate(20),
                'stats' => $this->emptyStats(),
                'dailySales' => collect(),
                'topProducts' => collect(),
                'topEmployees' => collect(),
                'paymentBreakdown' => collect(),
                'purchaseStats' => (object) ['count' => 0, 'total' => 0, 'paid' => 0, 'remaining' => 0],
                'topCustomers' => collect(),
                'topSuppliers' => collect(),
                'topPurchasedProducts' => collect(),
                'topReturnedProducts' => collect(),
                'lowStockProducts' => collect(),
            ])->layout('layouts::tenant');
        }

        $this->validateBranchSelection();

        // --------------------------------------------------------
        // Sales statistics
        // --------------------------------------------------------

        $salesStats = (clone $this->salesQuery())
            ->selectRaw('COUNT(*) as orders_count')
            ->selectRaw('COALESCE(SUM(subtotal),0) as subtotal')
            ->selectRaw('COALESCE(SUM(discount),0) as discount')
            ->selectRaw('COALESCE(SUM(tax_amount),0) as tax')
            ->selectRaw('COALESCE(SUM(total),0) as total')
            ->selectRaw('COALESCE(SUM(paid_amount),0) as paid')
            ->selectRaw('COALESCE(SUM(total_cost),0) as total_cost')
            ->selectRaw('COALESCE(SUM(total_profit),0) as total_profit')
            ->first();

        $ordersCount = (int) ($salesStats->orders_count ?? 0);
        $subtotal = (float) ($salesStats->subtotal ?? 0);
        $discount = (float) ($salesStats->discount ?? 0);
        $tax = (float) ($salesStats->tax ?? 0);
        $total = (float) ($salesStats->total ?? 0);
        $paid = (float) ($salesStats->paid ?? 0);
        $totalCost = (float) ($salesStats->total_cost ?? 0);
        $profit = (float) ($salesStats->total_profit ?? 0);
        $receivable = max(0, $total - $paid);
        $avgOrderValue = $ordersCount > 0 ? $total / $ordersCount : 0;
        $profitMargin = $total > 0 ? ($profit / $total) * 100 : 0;

        // --------------------------------------------------------
        // Quantity sold
        // --------------------------------------------------------

        $quantityQuery = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereNull('orders.deleted_at');

        $this->applyOrderFilters($quantityQuery, ['pos', 'wholesale', 'online']);
        ReportingService::wherePosScreen($quantityQuery)->whereNull('orders.customer_id');

        $totalUnits = (float) $quantityQuery->sum('order_items.quantity');

        // --------------------------------------------------------
        // Returns
        // --------------------------------------------------------

        $returnsStats = (clone $this->returnsQuery())
            ->selectRaw('COUNT(*) as orders_count')
            ->selectRaw('COALESCE(SUM(total),0) as total')
            ->selectRaw('COALESCE(SUM(total_profit),0) as total_profit')
            ->selectRaw('COALESCE(SUM(paid_amount),0) as paid')
            ->first();

        $returnsCount = (int) ($returnsStats->orders_count ?? 0);
        $returnsTotal = abs((float) ($returnsStats->total ?? 0));
        $returnsProfit = abs((float) ($returnsStats->total_profit ?? 0));
        $returnsPaid = abs((float) ($returnsStats->paid ?? 0));

        $netSalesAfterReturns = $total - $returnsTotal;
        $netProfitAfterReturns = $profit - $returnsProfit;
        $netCollectedAfterReturns = $paid - $returnsPaid;

        // --------------------------------------------------------
        // Payment breakdown
        // --------------------------------------------------------

        $paymentBreakdown = (clone $this->salesQuery())
            ->select('payment_status')
            ->selectRaw('COUNT(*) as count')
            ->selectRaw('COALESCE(SUM(total),0) as total')
            ->groupBy('payment_status')
            ->get()
            ->mapWithKeys(function ($row) {
                return [
                    $row->payment_status => [
                        'count' => (int) $row->count,
                        'total' => (float) $row->total,
                    ],
                ];
            });

        // --------------------------------------------------------
        // Daily sales chart
        // --------------------------------------------------------

        $dailySales = (clone $this->salesQuery())
            ->selectRaw('DATE(orders.created_at) as day')
            ->selectRaw('COUNT(*) as orders_count')
            ->selectRaw('COALESCE(SUM(orders.total),0) as total')
            ->groupBy(DB::raw('DATE(orders.created_at)'))
            ->orderBy('day')
            ->get();

        $maxDailySales = max(
            1,
            (float) $dailySales->max(fn ($row) => (float) $row->total)
        );

        // --------------------------------------------------------
        // Top products
        // --------------------------------------------------------

        $topProductsQuery = OrderItem::query()
            ->select('order_items.product_id')
            ->addSelect('products.name')
            ->selectRaw('SUM(order_items.quantity) as quantity')
            ->selectRaw('SUM(order_items.total_price) as total_sales')
            ->selectRaw('SUM(order_items.total_cost) as total_cost')
            ->selectRaw('SUM(order_items.total_price - order_items.total_cost) as profit')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereNull('orders.deleted_at')
            ->leftJoin('products', 'products.id', '=', 'order_items.product_id');

        $this->applyOrderFilters($topProductsQuery, ['pos', 'wholesale', 'online']);
        ReportingService::wherePosScreen($topProductsQuery)->whereNull('orders.customer_id');

        $topProducts = $topProductsQuery
            ->groupBy('order_items.product_id', 'products.name')
            ->orderByDesc('total_sales')
            ->limit(8)
            ->get();

        // --------------------------------------------------------
        // Purchases, parties and stock reports share the active period
        // and branch filters so figures can be reconciled together.
        // --------------------------------------------------------

        $purchasesQuery = DB::table('purchases')
            ->where('purchases.tenant_id', $tenantId)
            ->whereNull('purchases.deleted_at');

        if ($branchId = $this->effectiveBranchId()) {
            $purchasesQuery->where('purchases.branch_id', $branchId);
        }

        if ($this->date_from) {
            $purchasesQuery->whereDate('purchases.created_at', '>=', $this->date_from);
        }

        if ($this->date_to) {
            $purchasesQuery->whereDate('purchases.created_at', '<=', $this->date_to);
        }

        $purchaseStats = (clone $purchasesQuery)
            ->selectRaw('COUNT(*) as count')
            ->selectRaw('COALESCE(SUM(total), 0) as gross_total')
            ->selectRaw('COALESCE(SUM(paid_amount), 0) as paid')
            ->selectRaw('COALESCE(SUM(CASE WHEN total > paid_amount THEN total - paid_amount ELSE 0 END), 0) as remaining')
            ->first();

        $purchaseReturnsQuery = DB::table('purchase_returns')
            ->where('purchase_returns.tenant_id', $tenantId);

        if ($branchId = $this->effectiveBranchId()) {
            $purchaseReturnsQuery->where('purchase_returns.branch_id', $branchId);
        }

        if ($this->date_from) {
            $purchaseReturnsQuery->whereDate('purchase_returns.created_at', '>=', $this->date_from);
        }

        if ($this->date_to) {
            $purchaseReturnsQuery->whereDate('purchase_returns.created_at', '<=', $this->date_to);
        }

        $purchaseStats->returns = (float) (clone $purchaseReturnsQuery)->sum(DB::raw('ABS(total)'));
        $purchaseStats->total = (float) $purchaseStats->gross_total - $purchaseStats->returns;

        $topSuppliers = (clone $purchasesQuery)
            ->whereNotNull('purchases.supplier_id')
            ->leftJoin('parties', function ($join) use ($tenantId): void {
                $join->on('parties.id', '=', 'purchases.supplier_id')
                    ->where('parties.tenant_id', '=', $tenantId)
                    ->whereNull('parties.deleted_at');
            })
            ->select('purchases.supplier_id')
            ->selectRaw("COALESCE(parties.name, 'مورد محذوف') as name")
            ->selectRaw('COUNT(*) as invoices_count')
            ->selectRaw('COALESCE(SUM(purchases.total), 0) as total')
            ->selectRaw('COALESCE(SUM(purchases.paid_amount), 0) as paid')
            ->selectRaw('COALESCE(SUM(CASE WHEN purchases.total > purchases.paid_amount THEN purchases.total - purchases.paid_amount ELSE 0 END), 0) as remaining')
            ->selectRaw('COALESCE(parties.current_balance, 0) as current_balance')
            ->groupBy('purchases.supplier_id', 'parties.name', 'parties.current_balance')
            ->orderByDesc('total')
            ->limit(8)
            ->get();

        $topCustomers = Order::query()
            ->where('orders.tenant_id', $tenantId)
            ->whereIn('orders.type', ['pos', 'wholesale', 'online', 'return'])
            ->where('orders.status', 'completed')
            ->whereNotNull('orders.customer_id')
            ->whereNull('orders.deleted_at')
            ->when($this->effectiveBranchId(), fn ($query, $branchId) => $query->where('orders.branch_id', $branchId))
            ->when($this->date_from, fn ($query, $date) => $query->whereDate('orders.created_at', '>=', $date))
            ->when($this->date_to, fn ($query, $date) => $query->whereDate('orders.created_at', '<=', $date))
            ->leftJoin('parties', function ($join) use ($tenantId): void {
                $join->on('parties.id', '=', 'orders.customer_id')
                    ->where('parties.tenant_id', '=', $tenantId)
                    ->whereNull('parties.deleted_at');
            })
            ->select('orders.customer_id')
            ->selectRaw("COALESCE(parties.name, MAX(orders.customer_name), 'زبون محذوف') as name")
            ->selectRaw('COUNT(*) as invoices_count')
            ->selectRaw("SUM(CASE WHEN orders.type = 'return' THEN -ABS(orders.total) ELSE orders.total END) as net_sales")
            ->selectRaw("SUM(CASE WHEN orders.type = 'return' THEN -ABS(orders.paid_amount) ELSE orders.paid_amount END) as net_paid")
            ->groupBy('orders.customer_id', 'parties.name')
            ->orderByDesc('net_sales')
            ->limit(8)
            ->get();

        $topPurchasedProductsQuery = DB::table('purchase_items')
            ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->join('products', 'products.id', '=', 'purchase_items.product_id')
            ->where('purchases.tenant_id', $tenantId)
            ->where('products.tenant_id', $tenantId)
            ->whereNull('purchases.deleted_at')
            ->whereNull('products.deleted_at');

        if ($branchId = $this->effectiveBranchId()) {
            $topPurchasedProductsQuery->where('purchases.branch_id', $branchId);
        }

        if ($this->date_from) {
            $topPurchasedProductsQuery->whereDate('purchases.created_at', '>=', $this->date_from);
        }

        if ($this->date_to) {
            $topPurchasedProductsQuery->whereDate('purchases.created_at', '<=', $this->date_to);
        }

        $topPurchasedProducts = $topPurchasedProductsQuery
            ->select('products.name')
            ->selectRaw('SUM(purchase_items.quantity) as quantity')
            ->selectRaw('SUM(purchase_items.subtotal) as total')
            ->groupBy('products.name')
            ->orderByDesc('quantity')
            ->limit(8)
            ->get();

        $topReturnedProductsQuery = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereNull('orders.deleted_at')
            ->join('products', 'products.id', '=', 'order_items.product_id')
            ->where('order_items.tenant_id', $tenantId)
            ->where('orders.tenant_id', $tenantId)
            ->where('products.tenant_id', $tenantId)
            ->where('orders.type', 'return')
            ->where('orders.status', 'completed')
            ->whereNull('products.deleted_at')
            ->when($this->effectiveBranchId(), fn ($query, $branchId) => $query->where('orders.branch_id', $branchId))
            ->when($this->date_from, fn ($query, $date) => $query->whereDate('orders.created_at', '>=', $date))
            ->when($this->date_to, fn ($query, $date) => $query->whereDate('orders.created_at', '<=', $date));

        $topReturnedProducts = $topReturnedProductsQuery
            ->select('products.name')
            ->selectRaw('SUM(ABS(order_items.quantity)) as quantity')
            ->selectRaw('SUM(ABS(order_items.total_price)) as total')
            ->groupBy('products.name')
            ->orderByDesc('quantity')
            ->limit(8)
            ->get();

        $lowStockProducts = BranchProduct::query()
            ->join('products', 'products.id', '=', 'branch_products.product_id')
            ->where('branch_products.tenant_id', $tenantId)
            ->where('products.tenant_id', $tenantId)
            ->whereNull('products.deleted_at')
            ->whereColumn('branch_products.stock_quantity', '<=', 'branch_products.alert_quantity')
            ->when($this->effectiveBranchId(), fn ($query, $branchId) => $query->where('branch_products.branch_id', $branchId))
            ->select('products.name', 'branch_products.stock_quantity', 'branch_products.alert_quantity')
            ->orderBy('branch_products.stock_quantity')
            ->limit(12)
            ->get();

        // --------------------------------------------------------
        // Main order list
        // --------------------------------------------------------

        $orders = $this->salesQuery()
            ->with(['items.product'])
            ->select('orders.*')
            ->latest('orders.id')
            ->paginate(20);

        $stats = [
            'subtotal' => $subtotal,
            'discount' => $discount,
            'tax' => $tax,
            'total' => $total,
            'paid' => $paid,
            'receivable' => $receivable,
            'total_cost' => $totalCost,
            'profit' => $profit,
            'profit_margin' => $profitMargin,
            'orders_count' => $ordersCount,
            'avg_order_value' => $avgOrderValue,
            'total_units' => $totalUnits,
            'returns_count' => $returnsCount,
            'returns_total' => $returnsTotal,
            'returns_profit' => $returnsProfit,
            'returns_paid' => $returnsPaid,
            'net_sales_after_returns' => $netSalesAfterReturns,
            'net_profit_after_returns' => $netProfitAfterReturns,
            'net_collected_after_returns' => $netCollectedAfterReturns,
        ];

        // Same period and branch as the dashboard, from the employees report.
        $topEmployees = collect();
        if ($user->can('reports.profit')) {
            try {
                $topEmployees = (new ReportingService($user, $this->effectiveBranchId(), false))->prepare('employees', [
                    'from' => $this->date_from, 'to' => $this->date_to, 'party_type' => 'all', 'balance_side' => 'all', 'stock_filter' => 'all',
                ])['query']->limit(5)->get();
            } catch (ValidationException) {
                $topEmployees = collect();
            }
        }

        return $this->view([
            'orders' => $orders,
            'topEmployees' => $topEmployees,
            'branches' => Branch::query()->where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name']),
            'stats' => $stats,
            'dailySales' => $dailySales,
            'maxDailySales' => $maxDailySales,
            'topProducts' => $topProducts,
            'paymentBreakdown' => $paymentBreakdown,
            'purchaseStats' => $purchaseStats,
            'topCustomers' => $topCustomers,
            'topSuppliers' => $topSuppliers,
            'topPurchasedProducts' => $topPurchasedProducts,
            'topReturnedProducts' => $topReturnedProducts,
            'lowStockProducts' => $lowStockProducts,
        ])->layout('layouts::tenant');
    }

    private function emptyStats(): array
    {
        return [
            'subtotal' => 0,
            'discount' => 0,
            'tax' => 0,
            'total' => 0,
            'paid' => 0,
            'receivable' => 0,
            'total_cost' => 0,
            'profit' => 0,
            'profit_margin' => 0,
            'orders_count' => 0,
            'avg_order_value' => 0,
            'total_units' => 0,
            'returns_count' => 0,
            'returns_total' => 0,
            'returns_profit' => 0,
            'returns_paid' => 0,
            'net_sales_after_returns' => 0,
            'net_profit_after_returns' => 0,
            'net_collected_after_returns' => 0,
        ];
    }
};
?>

<flux:main class="min-h-screen bg-(--ui-surface-alt) p-4 font-sans sm:p-6 bg-wp-bg" dir="rtl" data-keyboard-tables>
    <div class="mb-4"><a href="{{ route('tenant.reports') }}" wire:navigate class="inline-flex rounded-lg bg-wp-primary px-4 py-2 font-bold text-white">مركز التقارير وكشوف الحساب</a></div>


    {{-- ============================================================
         Header
    ============================================================= --}}
    <div class="mb-5 flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
        <div>
            <div class="flex flex-wrap items-center gap-2">
                <h1 class="text-2xl font-black tracking-tight text-(--ui-text)">
                    تقارير مبيعات نقاط البيع
                </h1>
                <span class="rounded-full border border-wp-primary/40 bg-wp-primary-soft px-2.5 py-1 text-xs font-black text-wp-primary">
                    تقرير تشغيلي
                </span>
            </div>
            <p class="mt-1 text-xs font-semibold text-(--ui-text-muted)">
                تحليل المبيعات، المدفوعات، الأرباح، المرتجعات، حركة المنتجات وسجل الفواتير.
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <button
                type="button"
                wire:click="exportCsv"
                wire:loading.attr="disabled"
                wire:target="exportCsv"
                class="inline-flex items-center gap-2 rounded-lg border border-wp-border bg-(--ui-surface) px-4 py-2.5 text-xs font-black text-(--ui-text-secondary) shadow-sm transition hover:border-(--ui-success)/30 hover:bg-(--ui-success-soft) disabled:cursor-not-allowed disabled:opacity-60"
            >
                <flux:icon icon="arrow-down-tray" class="h-4 w-4" />
                <span wire:loading.remove wire:target="exportCsv">تصدير Excel / CSV</span>
                <span wire:loading wire:target="exportCsv">جاري التصدير...</span>
            </button>

            <button
                type="button"
                onclick="window.print()"
                class="inline-flex items-center gap-2 rounded-lg border border-wp-border bg-(--ui-surface) px-4 py-2.5 text-xs font-black text-(--ui-text-secondary) shadow-sm transition hover:bg-(--ui-surface-sunken)"
            >
                <flux:icon icon="printer" class="h-4 w-4" />
                طباعة التقرير
            </button>

            <button
                type="button"
                wire:click="resetFilters"
                class="wp-btn wp-btn-secondary"
            >
                <flux:icon icon="arrow-path" class="h-4 w-4" />
                إعادة ضبط
            </button>
        </div>
    </div>

    {{-- ============================================================
         Filter panel
    ============================================================= --}}
    <section class="mb-5 rounded-lg border border-wp-border bg-(--ui-surface) p-4 shadow-sm sm:p-5">
        <div class="mb-4 flex flex-col gap-3 xl:flex-row xl:items-center xl:justify-between">
            <div>
                <h2 class="text-sm font-black text-(--ui-text)">فلاتر التقرير</h2>
                <p class="mt-0.5 text-xs font-semibold text-(--ui-text-muted)">كل المؤشرات والنتائج أسفل هذا القسم تتأثر بالفلاتر المحددة.</p>
            </div>

            <div class="flex flex-wrap gap-2 text-xs font-black">
                <button type="button" wire:click="setDateRange('today')" class="rounded-lg border border-wp-border bg-(--ui-surface-alt) px-3 py-2 text-(--ui-text-secondary) transition hover:border-wp-primary/40 hover:bg-wp-primary-soft">اليوم</button>
                <button type="button" wire:click="setDateRange('yesterday')" class="rounded-lg border border-wp-border bg-(--ui-surface-alt) px-3 py-2 text-(--ui-text-secondary) transition hover:border-wp-primary/40 hover:bg-wp-primary-soft">أمس</button>
                <button type="button" wire:click="setDateRange('week')" class="rounded-lg border border-wp-border bg-(--ui-surface-alt) px-3 py-2 text-(--ui-text-secondary) transition hover:border-wp-primary/40 hover:bg-wp-primary-soft">هذا الأسبوع</button>
                <button type="button" wire:click="setDateRange('month')" class="rounded-lg border border-wp-border bg-(--ui-surface-alt) px-3 py-2 text-(--ui-text-secondary) transition hover:border-wp-primary/40 hover:bg-wp-primary-soft">هذا الشهر</button>
                <button type="button" wire:click="setDateRange('last_month')" class="rounded-lg border border-wp-border bg-(--ui-surface-alt) px-3 py-2 text-(--ui-text-secondary) transition hover:border-wp-primary/40 hover:bg-wp-primary-soft">الشهر الماضي</button>
                <button type="button" wire:click="setDateRange('year')" class="rounded-lg border border-wp-border bg-(--ui-surface-alt) px-3 py-2 text-(--ui-text-secondary) transition hover:border-wp-primary/40 hover:bg-wp-primary-soft">هذه السنة</button>
            </div>
        </div>

        <div class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-5">
            @if (auth()->user()->isTenantOwner() || auth()->user()->isSaaSAdmin())
                <div>
                    <label class="mb-1.5 block text-xs font-black text-(--ui-text-secondary)">الفرع</label>
                    <select wire:model.live="selectedBranchId" class="w-full rounded-lg border border-wp-border bg-(--ui-surface-alt) px-3 py-3 text-sm">
                        <option value="">كل الفروع</option>
                        @foreach ($branches as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach
                    </select>
                </div>
            @endif
            <div class="xl:col-span-2">
                <label class="mb-1.5 block text-xs font-black text-(--ui-text-secondary)">بحث</label>
                <div class="relative">
                    <flux:icon icon="magnifying-glass" class="pointer-events-none absolute right-3 top-1/2 h-4 w-4 -translate-y-1/2 text-(--ui-text-muted)" />
                    <input
                        type="text"
                        wire:model.live.debounce.350ms="search"
                        placeholder="رقم الفاتورة، اسم الزبون أو الهاتف..."
                        class="w-full rounded-lg border border-wp-border bg-(--ui-surface-alt) py-3 pe-10 ps-3 text-sm font-semibold text-(--ui-text) outline-none transition focus:border-wp-primary focus:bg-(--ui-surface)"
                    >
                </div>
            </div>

            <div>
                <label class="mb-1.5 block text-xs font-black text-(--ui-text-secondary)">من تاريخ</label>
                <input type="date" wire:model.live="date_from" class="w-full rounded-lg border border-wp-border bg-(--ui-surface-alt) px-3 py-3 text-sm font-bold text-(--ui-text) outline-none focus:border-wp-primary focus:bg-(--ui-surface)">
            </div>

            <div>
                <label class="mb-1.5 block text-xs font-black text-(--ui-text-secondary)">إلى تاريخ</label>
                <input type="date" wire:model.live="date_to" class="w-full rounded-lg border border-wp-border bg-(--ui-surface-alt) px-3 py-3 text-sm font-bold text-(--ui-text) outline-none focus:border-wp-primary focus:bg-(--ui-surface)">
            </div>

            <div>
                <label class="mb-1.5 block text-xs font-black text-(--ui-text-secondary)">مصدر الفاتورة</label>
                <select wire:model.live="invoiceSource" class="w-full rounded-lg border border-wp-border bg-(--ui-surface-alt) px-3 py-3 text-sm">
                    <option value="">كل المصادر</option>
                    <option value="pos">نقطة البيع</option><option value="web">الموقع</option>
                    <option value="api">التطبيق</option><option value="online">المتجر الإلكتروني</option><option value="sync">المزامنة</option>
                </select>
                <label class="mb-1.5 mt-2 block text-xs font-black text-(--ui-text-secondary)">نوع البيع</label>
                <select wire:model.live="saleKind" class="w-full rounded-lg border border-wp-border bg-(--ui-surface-alt) px-3 py-3 text-sm">
                    <option value="">كل الأنواع</option><option value="retail">مفرق</option><option value="wholesale">جملة</option>
                </select>
                <label class="mb-1.5 mt-2 block text-xs font-black text-(--ui-text-secondary)">حالة الدفع</label>
                <select wire:model.live="payment_status" class="w-full rounded-lg border border-wp-border bg-(--ui-surface-alt) px-3 py-3 text-sm font-bold text-(--ui-text) outline-none focus:border-wp-primary focus:bg-(--ui-surface)">
                    <option value="">الكل</option>
                    <option value="paid">مدفوع</option>
                    <option value="partial">مدفوع جزئياً</option>
                    <option value="unpaid">غير مدفوع</option>
                </select>
            </div>
        </div>

        <div class="mt-3 grid grid-cols-1 gap-3">
            <div class="flex items-end">
                <button
                    type="button"
                    wire:click="$toggle('showAdvanced')"
                    class="w-full rounded-lg border border-dashed border-(--ui-border-strong) bg-(--ui-surface-alt) px-4 py-3 text-xs font-black text-(--ui-text-secondary) transition hover:border-wp-primary/40 hover:bg-wp-primary-soft hover:text-wp-primary"
                >
                    <span class="inline-flex items-center gap-2">
                        <flux:icon icon="adjustments-horizontal" class="h-4 w-4" />
                        {{ $showAdvanced ? 'إخفاء المعلومات الإضافية' : 'إظهار معلومات التقرير' }}
                    </span>
                </button>
            </div>
        </div>

        @if($showAdvanced)
            <div class="mt-4 grid grid-cols-1 gap-3 border-t border-(--ui-border) pt-4 sm:grid-cols-3">
                <div class="rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) p-3">
                    <div class="text-xs font-black text-(--ui-text-muted)">فترة التقرير</div>
                    <div class="mt-1 text-sm font-black text-(--ui-text)">{{ $date_from }} → {{ $date_to }}</div>
                </div>
                <div class="rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) p-3">
                    <div class="text-xs font-black text-(--ui-text-muted)">النطاق</div>
                    <div class="mt-1 text-sm font-black text-(--ui-text)">{{ $selectedBranchId ? 'فرع محدد' : 'كل الفروع المسموحة' }}</div>
                </div>
                <div class="rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) p-3">
                    <div class="text-xs font-black text-(--ui-text-muted)">الفاتورة المعروضة</div>
                    <div class="mt-1 text-sm font-black text-(--ui-text)">{{ number_format($orders->total()) }} فاتورة</div>
                </div>
            </div>
        @endif
    </section>

    {{-- ============================================================
         Primary KPIs
    ============================================================= --}}
    @php
        $reportLink = fn (string $report): ?string => \App\Services\ReportingService::canSeeReport(auth()->user(), $report)
            ? route('tenant.reports', ['report' => $report, 'from' => $date_from, 'to' => $date_to] + ($selectedBranchId ? ['branch_id' => $selectedBranchId] : []))
            : null;
        $kpiLinks = ['sales' => $reportLink('branches'), 'net' => $reportLink('product-sales'), 'receivable' => $reportLink('balances'), 'profit' => $reportLink('profit')];
    @endphp
    <section class="mb-5 grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4" data-analytics-kpis>
        <div class="relative rounded-lg border border-(--ui-border) bg-(--ui-surface) p-4 shadow-sm transition hover:shadow-md">
            @if ($kpiLinks['sales'])
                <a href="{{ $kpiLinks['sales'] }}" wire:navigate data-kpi-link="sales" class="absolute inset-0 rounded-lg focus:outline-none focus:ring-2 focus:ring-(--ui-success)" aria-label="تفاصيل: إجمالي المبيعات حسب الفروع" title="تفاصيل: إجمالي المبيعات حسب الفروع"></a>
            @endif
            <div class="flex items-center justify-between gap-3">
                <div>
                    <div class="text-xs font-black text-(--ui-success-text)">إجمالي المبيعات</div>
                    <div class="mt-1 text-2xl font-black tracking-tight text-(--ui-text)">{{ number_format($stats['total'], 2) }}</div>
                    <div class="mt-1 text-xs font-bold text-(--ui-text-muted)">بعد الخصم والضريبة حسب الفواتير المحفوظة</div>
                </div>
                <div class="rounded-lg bg-(--ui-success-soft) p-3 text-(--ui-success-text)">
                    <flux:icon icon="banknotes" class="h-6 w-6" />
                </div>
            </div>
        </div>

        <div class="relative rounded-lg border border-(--ui-border) bg-(--ui-surface) p-4 shadow-sm transition hover:shadow-md">
            @if ($kpiLinks['net'])
                <a href="{{ $kpiLinks['net'] }}" wire:navigate data-kpi-link="net" class="absolute inset-0 rounded-lg focus:outline-none focus:ring-2 focus:ring-wp-primary" aria-label="تفاصيل: مبيعات الأصناف خلال الفترة" title="تفاصيل: مبيعات الأصناف خلال الفترة"></a>
            @endif
            <div class="flex items-center justify-between gap-3">
                <div>
                    <div class="text-xs font-black text-wp-primary">صافي المبيعات بعد المرتجعات</div>
                    <div class="mt-1 text-2xl font-black tracking-tight text-(--ui-text)">{{ number_format($stats['net_sales_after_returns'], 2) }}</div>
                    <div class="mt-1 text-xs font-bold text-(--ui-text-muted)">المبيعات ناقص قيمة المرتجعات</div>
                </div>
                <div class="rounded-lg bg-wp-primary-soft p-3 text-wp-primary">
                    <flux:icon icon="chart-bar" class="h-6 w-6" />
                </div>
            </div>
        </div>

        <div class="relative rounded-lg border border-(--ui-border) bg-(--ui-surface) p-4 shadow-sm transition hover:shadow-md">
            @if ($kpiLinks['receivable'])
                <a href="{{ $kpiLinks['receivable'] }}" wire:navigate data-kpi-link="receivable" class="absolute inset-0 rounded-lg focus:outline-none focus:ring-2 focus:ring-(--ui-warning)" aria-label="تفاصيل: الذمم المدينة والدائنة" title="تفاصيل: الذمم المدينة والدائنة"></a>
            @endif
            <div class="flex items-center justify-between gap-3">
                <div>
                    <div class="text-xs font-black text-(--ui-warning-text)">الذمم المستحقة</div>
                    <div class="mt-1 text-2xl font-black tracking-tight text-(--ui-text)">{{ number_format($stats['receivable'], 2) }}</div>
                    <div class="mt-1 text-xs font-bold text-(--ui-text-muted)">إجمالي الفواتير ناقص المدفوع</div>
                </div>
                <div class="rounded-lg bg-(--ui-warning-soft) p-3 text-(--ui-warning-text)">
                    <flux:icon icon="clock" class="h-6 w-6" />
                </div>
            </div>
        </div>

        <div class="relative rounded-lg border border-(--ui-border) bg-(--ui-surface) p-4 shadow-sm transition hover:shadow-md">
            @if ($kpiLinks['profit'])
                <a href="{{ $kpiLinks['profit'] }}" wire:navigate data-kpi-link="profit" class="absolute inset-0 rounded-lg focus:outline-none focus:ring-2 focus:ring-wp-primary" aria-label="تفاصيل: الأرباح والمصروفات" title="تفاصيل: الأرباح والمصروفات"></a>
            @endif
            <div class="flex items-center justify-between gap-3">
                <div>
                    <div class="text-xs font-black text-wp-primary">صافي الربح بعد المرتجعات</div>
                    <div class="mt-1 text-2xl font-black tracking-tight text-(--ui-text)">{{ number_format($stats['net_profit_after_returns'], 2) }}</div>
                    <div class="mt-1 text-xs font-bold text-(--ui-text-muted)">الهامش التقريبي: {{ number_format($stats['profit_margin'], 1) }}%</div>
                </div>
                <div class="rounded-lg bg-wp-primary-soft p-3 text-wp-primary">
                    <flux:icon icon="presentation-chart-line" class="h-6 w-6" />
                </div>
            </div>
        </div>
    </section>

    {{-- ============================================================
         Secondary KPIs
    ============================================================= --}}
    <section class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4 xl:grid-cols-8">
        @php
            $miniCards = [
                ['label' => 'عدد الفواتير', 'value' => number_format($stats['orders_count']), 'icon' => 'document-text', 'tone' => 'indigo'],
                ['label' => 'متوسط الفاتورة', 'value' => number_format($stats['avg_order_value'], 2), 'icon' => 'calculator', 'tone' => 'slate'],
                ['label' => 'إجمالي الكميات', 'value' => number_format($stats['total_units'], 2), 'icon' => 'cube', 'tone' => 'sky'],
                ['label' => 'إجمالي التكلفة', 'value' => number_format($stats['total_cost'], 2), 'icon' => 'scale', 'tone' => 'rose'],
                ['label' => 'إجمالي الخصم', 'value' => number_format($stats['discount'], 2), 'icon' => 'tag', 'tone' => 'orange'],
                ['label' => 'الضريبة', 'value' => number_format($stats['tax'], 2), 'icon' => 'receipt-percent', 'tone' => 'fuchsia'],
                ['label' => 'المرتجعات', 'value' => number_format($stats['returns_total'], 2), 'icon' => 'arrow-uturn-right', 'tone' => 'red'],
                ['label' => 'عدد المرتجعات', 'value' => number_format($stats['returns_count']), 'icon' => 'arrow-path', 'tone' => 'slate'],
            ];
        @endphp

        @foreach($miniCards as $card)
            <div class="rounded-lg border border-wp-border bg-(--ui-surface) p-3 shadow-sm">
                <div class="mb-2 flex items-center justify-between">
                    <div class="text-xs font-black text-(--ui-text-muted)">{{ $card['label'] }}</div>
                    <flux:icon icon="{{ $card['icon'] }}" class="h-4 w-4 text-(--ui-text-muted)" />
                </div>
                <div class="text-sm font-black text-(--ui-text)">{{ $card['value'] }}</div>
            </div>
        @endforeach
    </section>

    {{-- ============================================================
         Analytics row
    ============================================================= --}}
    <section class="mb-5 grid grid-cols-1 gap-5 xl:grid-cols-3">
        {{-- Daily sales --}}
        <div class="xl:col-span-2 rounded-lg border border-wp-border bg-(--ui-surface) p-4 shadow-sm sm:p-5">
            <div class="mb-5 flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h3 class="text-sm font-black text-(--ui-text)">حركة المبيعات اليومية</h3>
                    <p class="mt-0.5 text-xs font-semibold text-(--ui-text-muted)">إجمالي المبيعات وعدد الفواتير لكل يوم ضمن الفترة المحددة.</p>
                </div>
                <div class="rounded-lg bg-(--ui-surface-alt) px-3 py-1.5 text-xs font-black text-(--ui-text-muted)">
                    {{ $dailySales->count() }} يوم
                </div>
            </div>

            @if($dailySales->isNotEmpty())
                <div class="space-y-3">
                    @foreach($dailySales as $day)
                        @php
                            $width = min(100, (($day->total ?? 0) / $maxDailySales) * 100);
                        @endphp
                        <div>
                            <div class="mb-1 flex items-center justify-between gap-3 text-xs font-black">
                                <div class="text-(--ui-text-muted)">{{ Carbon::parse($day->day)->format('Y-m-d') }}</div>
                                <div class="text-(--ui-text)">{{ number_format((float) $day->total, 2) }} ر.س <span class="text-(--ui-text-muted)">({{ number_format((int) $day->orders_count) }} فاتورة)</span></div>
                            </div>
                            <div class="h-2.5 overflow-hidden rounded-full bg-(--ui-surface-sunken)">
                                <div class="h-full rounded-full bg-wp-primary transition-all" style="width: {{ $width }}%"></div>
                            </div>
                        </div>
                    @endforeach
                </div>
            @else
                <div class="flex min-h-44 items-center justify-center rounded-lg border border-dashed border-wp-border bg-(--ui-surface-alt) text-center text-xs font-bold text-(--ui-text-muted)">
                    لا توجد بيانات يومية ضمن الفلاتر الحالية.
                </div>
            @endif
        </div>

        {{-- Payment mix --}}
        <div class="rounded-lg border border-wp-border bg-(--ui-surface) p-4 shadow-sm sm:p-5">
            <div class="mb-5">
                <h3 class="text-sm font-black text-(--ui-text)">توزيع حالات الدفع</h3>
                <p class="mt-0.5 text-xs font-semibold text-(--ui-text-muted)">عدد الفواتير وقيمتها حسب حالة السداد.</p>
            </div>

            @php
                $paymentRows = [
                    'paid' => ['label' => 'مدفوع', 'icon' => 'check-circle'],
                    'partial' => ['label' => 'مدفوع جزئياً', 'icon' => 'clock'],
                    'unpaid' => ['label' => 'غير مدفوع', 'icon' => 'exclamation-circle'],
                ];
            @endphp

            <div class="space-y-3">
                @foreach($paymentRows as $key => $row)
                    @php
                        $data = $paymentBreakdown->get($key, ['count' => 0, 'total' => 0]);
                    @endphp
                    <div class="rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) p-3">
                        <div class="flex items-center justify-between gap-3">
                            <div class="flex items-center gap-2">
                                <div class="rounded-lg bg-(--ui-surface) p-2 text-(--ui-text-muted) shadow-sm">
                                    <flux:icon icon="{{ $row['icon'] }}" class="h-4 w-4" />
                                </div>
                                <div>
                                    <div class="text-xs font-black text-(--ui-text-secondary)">{{ $row['label'] }}</div>
                                    <div class="text-xs font-semibold text-(--ui-text-muted)">{{ number_format($data['count']) }} فاتورة</div>
                                </div>
                            </div>
                            <div class="text-left font-mono text-xs font-black text-(--ui-text)">{{ number_format($data['total'], 2) }}</div>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    {{-- ============================================================
         Top products + profit panel
    ============================================================= --}}
    <section class="mb-5 grid grid-cols-1 gap-5 xl:grid-cols-3">
        <div class="xl:col-span-2 rounded-lg border border-wp-border bg-(--ui-surface) p-4 shadow-sm sm:p-5">
            <div class="mb-4 flex items-center justify-between">
                <div>
                    <h3 class="text-sm font-black text-(--ui-text)">أفضل المنتجات مبيعاً</h3>
                    <p class="mt-0.5 text-xs font-semibold text-(--ui-text-muted)">المنتجات الأعلى مساهمة في قيمة مبيعات نقاط البيع.</p>
                </div>
                <flux:icon icon="cube" class="h-5 w-5 text-(--ui-text-muted)" />
            </div>

            @if($topProducts->isNotEmpty())
                <div class="overflow-x-auto">
                    <div class="app-table-scroll" role="region" aria-label="جدول البيانات — اسحب لعرض بقية الأعمدة" tabindex="0">
                    <table class="min-w-full text-right text-xs">
                        <thead data-wp-table-head class="bg-wp-navy text-xs font-bold text-white">
                            <tr>
                                <th class="px-3 py-2.5">#</th>
                                <th class="px-3 py-2.5">المنتج</th>
                                <th class="px-3 py-2.5 text-center">الكمية</th>
                                <th class="px-3 py-2.5">المبيعات</th>
                                <th class="px-3 py-2.5">التكلفة</th>
                                <th class="px-3 py-2.5">الربح</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-(--ui-border)">
                            @foreach($topProducts as $index => $product)
                                <tr class="transition hover:bg-(--ui-surface-alt)">
                                    <td class="px-3 py-3 font-black text-(--ui-text-muted)">{{ $index + 1 }}</td>
                                    <td class="px-3 py-3">
                                        <div class="max-w-[260px] truncate font-black text-(--ui-text)">{{ $product->name ?: 'منتج محذوف' }}</div>
                                    </td>
                                    <td class="px-3 py-3 text-center font-mono font-black text-(--ui-text-secondary)">{{ number_format((float) $product->quantity, 2) }}</td>
                                    <td class="px-3 py-3 font-mono font-black text-wp-primary">{{ number_format((float) $product->total_sales, 2) }}</td>
                                    <td class="px-3 py-3 font-mono font-bold text-(--ui-text-muted)">{{ number_format((float) $product->total_cost, 2) }}</td>
                                    <td class="px-3 py-3 font-mono font-black text-(--ui-success-text)">{{ number_format((float) $product->profit, 2) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    </div>
                </div>
            @else
                <div class="flex min-h-40 items-center justify-center rounded-lg border border-dashed border-wp-border bg-(--ui-surface-alt) text-xs font-bold text-(--ui-text-muted)">
                    لا توجد حركة منتجات ضمن الفترة المحددة.
                </div>
            @endif
        </div>

        <div class="rounded-lg border border-wp-border bg-(--ui-surface) p-4 shadow-sm sm:p-5">
            <h3 class="text-sm font-black text-(--ui-text)">ملخص مالي</h3>
            <p class="mt-0.5 text-xs font-semibold text-(--ui-text-muted)">قراءة سريعة للأرقام الأساسية للتقرير.</p>

            <div class="mt-4 space-y-2">
                <div class="flex items-center justify-between rounded-lg bg-(--ui-surface-alt) px-3 py-2.5 text-xs">
                    <span class="font-bold text-(--ui-text-muted)">المجموع الفرعي</span>
                    <span class="font-mono font-black text-(--ui-text)">{{ number_format($stats['subtotal'], 2) }}</span>
                </div>
                <div class="flex items-center justify-between rounded-lg bg-(--ui-surface-alt) px-3 py-2.5 text-xs">
                    <span class="font-bold text-(--ui-text-muted)">الخصومات</span>
                    <span class="font-mono font-black text-(--ui-danger-text)">-{{ number_format($stats['discount'], 2) }}</span>
                </div>
                <div class="flex items-center justify-between rounded-lg bg-(--ui-surface-alt) px-3 py-2.5 text-xs">
                    <span class="font-bold text-(--ui-text-muted)">الضريبة</span>
                    <span class="font-mono font-black text-(--ui-text)">{{ number_format($stats['tax'], 2) }}</span>
                </div>
                <div class="flex items-center justify-between rounded-lg bg-wp-primary-soft px-3 py-3 text-xs">
                    <span class="font-black text-wp-primary">إجمالي المبيعات</span>
                    <span class="font-mono font-black text-wp-primary">{{ number_format($stats['total'], 2) }}</span>
                </div>
                <div class="flex items-center justify-between rounded-lg bg-(--ui-success-soft) px-3 py-3 text-xs">
                    <span class="font-black text-(--ui-success-text)">المدفوع</span>
                    <span class="font-mono font-black text-(--ui-success-text)">{{ number_format($stats['paid'], 2) }}</span>
                </div>
                <div class="flex items-center justify-between rounded-lg bg-(--ui-warning-soft) px-3 py-3 text-xs">
                    <span class="font-black text-(--ui-warning-text)">المتبقي</span>
                    <span class="font-mono font-black text-(--ui-warning-text)">{{ number_format($stats['receivable'], 2) }}</span>
                </div>
                <div class="flex items-center justify-between rounded-lg bg-wp-primary-soft px-3 py-3 text-xs">
                    <span class="font-black text-wp-primary">الربح</span>
                    <span class="font-mono font-black text-wp-primary">{{ number_format($stats['profit'], 2) }}</span>
                </div>
            </div>
        </div>
    </section>

    {{-- ============================================================
         Best employees
    ============================================================= --}}
    @if ($topEmployees->isNotEmpty())
        <section class="mb-5 rounded-lg border border-wp-border bg-(--ui-surface) p-4 shadow-sm sm:p-5" data-top-employees>
            <div class="mb-4 flex items-center justify-between gap-3">
                <div>
                    <h3 class="text-sm font-black text-(--ui-text)">أفضل الموظفين</h3>
                    <p class="mt-0.5 text-xs font-semibold text-(--ui-text-muted)">حسب صافي الإيراد في الفترة المحددة؛ كل فاتورة لمن أنشأها.</p>
                </div>
                @if ($employeesLink = $reportLink('employees'))
                    <a href="{{ $employeesLink }}" wire:navigate class="text-xs font-bold text-wp-primary hover:underline">كل الموظفين ←</a>
                @endif
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full text-right text-xs">
                    <thead data-wp-table-head class="bg-wp-navy text-xs font-bold text-white">
                        <tr><th class="px-3 py-2.5">#</th><th class="px-3 py-2.5">الموظف</th><th class="px-3 py-2.5 text-center">الفواتير</th><th class="px-3 py-2.5">صافي الإيراد</th><th class="px-3 py-2.5">مجمل الربح</th><th class="px-3 py-2.5">متوسط الفاتورة</th></tr>
                    </thead>
                    <tbody class="divide-y divide-(--ui-border)">
                        @foreach ($topEmployees as $index => $employee)
                            <tr class="transition hover:bg-(--ui-surface-alt)">
                                <td class="px-3 py-3 font-black text-(--ui-text-muted)">{{ $index + 1 }}</td>
                                <td class="px-3 py-3 font-black text-(--ui-text)">{{ $employee->employee_name }}</td>
                                <td class="px-3 py-3 text-center font-mono font-black text-(--ui-text-secondary)">{{ number_format((int) $employee->invoices) }}</td>
                                <td class="px-3 py-3 font-mono font-black text-wp-primary">{{ number_format((float) $employee->revenue, 2) }}</td>
                                <td class="px-3 py-3 font-mono font-black text-(--ui-success-text)">{{ number_format((float) $employee->gross_profit, 2) }}</td>
                                <td class="px-3 py-3 font-mono font-bold text-(--ui-text-muted)">{{ number_format((float) $employee->average_invoice, 2) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    {{-- ============================================================
         Purchases, customer and supplier reports
    ============================================================= --}}
    <section class="mb-5 space-y-5">
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-3">
            <div class="rounded-lg border border-(--ui-primary)/30 bg-(--ui-primary-soft) p-4">
                <div class="text-xs font-black text-(--ui-primary-text)">فواتير المشتريات / Purchase invoices</div>
                <div class="mt-1 text-2xl font-black text-(--ui-text)">{{ number_format((int) $purchaseStats->count) }}</div>
            </div>
            <div class="rounded-lg border border-(--ui-primary)/30 bg-(--ui-primary-soft) p-4">
                <div class="text-xs font-black text-(--ui-primary-text)">إجمالي المشتريات قبل المرتجعات / Gross purchases</div>
                <div class="mt-1 text-2xl font-black text-(--ui-text)">₪ {{ number_format((float) $purchaseStats->gross_total, 2) }}</div>
            </div>
            <div class="rounded-lg border border-(--ui-danger)/30 bg-(--ui-danger-soft) p-4">
                <div class="text-xs font-black text-(--ui-danger-text)">مردودات المشتريات / Purchase returns</div>
                <div class="mt-1 text-2xl font-black text-(--ui-text)">₪ {{ number_format((float) $purchaseStats->returns, 2) }}</div>
            </div>
            <div class="rounded-lg border border-(--ui-primary)/30 bg-(--ui-primary-soft) p-4">
                <div class="text-xs font-black text-(--ui-primary-text)">صافي المشتريات / Net purchases</div>
                <div class="mt-1 text-2xl font-black text-(--ui-text)">₪ {{ number_format((float) $purchaseStats->total, 2) }}</div>
            </div>
            <div class="rounded-lg border border-(--ui-success)/30 bg-(--ui-success-soft) p-4">
                <div class="text-xs font-black text-(--ui-success-text)">المدفوع للموردين / Paid to suppliers</div>
                <div class="mt-1 text-2xl font-black text-(--ui-text)">₪ {{ number_format((float) $purchaseStats->paid, 2) }}</div>
            </div>
            <div class="rounded-lg border border-(--ui-warning)/30 bg-(--ui-warning-soft) p-4">
                <div class="text-xs font-black text-(--ui-warning-text)">المستحق للموردين / Due to suppliers</div>
                <div class="mt-1 text-2xl font-black text-(--ui-text)">₪ {{ number_format((float) $purchaseStats->remaining, 2) }}</div>
            </div>
        </div>

        <div class="grid grid-cols-1 gap-5 xl:grid-cols-2">
            <div class="overflow-hidden rounded-lg border border-wp-border bg-(--ui-surface) shadow-sm">
                <div class="border-b border-(--ui-border) p-4">
                    <h3 class="text-sm font-black text-(--ui-text)">تقرير الزباين / Customer report</h3>
                    <p class="mt-1 text-xs font-semibold text-(--ui-text-muted)">صافي الفواتير بعد المرتجعات ضمن الفترة والفرع المحددين / Net invoices after returns for the selected period and branch.</p>
                </div>
                <div class="overflow-x-auto">
                    <div class="app-table-scroll" role="region" aria-label="جدول البيانات — اسحب لعرض بقية الأعمدة" tabindex="0">
                    <table class="min-w-full text-right text-xs">
                        <thead data-wp-table-head class="bg-wp-navy text-xs font-bold text-white"><tr><th class="px-4 py-3">الزبون / Customer</th><th class="px-4 py-3">الفواتير / Invoices</th><th class="px-4 py-3">صافي المبيعات / Net sales</th><th class="px-4 py-3">صافي المقبوض / Net received</th></tr></thead>
                        <tbody class="divide-y divide-(--ui-border)">
                            @forelse($topCustomers as $customer)
                                <tr><td class="px-4 py-3 font-bold text-(--ui-text)">{{ $customer->name }}</td><td class="px-4 py-3">{{ number_format((int) $customer->invoices_count) }}</td><td class="px-4 py-3 font-mono font-black">₪ {{ number_format((float) $customer->net_sales, 2) }}</td><td class="px-4 py-3 font-mono">₪ {{ number_format((float) $customer->net_paid, 2) }}</td></tr>
                            @empty
                                <tr><td colspan="4" class="p-6 text-center text-(--ui-text-muted)">لا توجد فواتير مرتبطة بزباين خلال هذه الفترة / No customer invoices in this period.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                    </div>
                </div>
            </div>

            <div class="overflow-hidden rounded-lg border border-wp-border bg-(--ui-surface) shadow-sm">
                <div class="border-b border-(--ui-border) p-4">
                    <h3 class="text-sm font-black text-(--ui-text)">تقرير الموردين / Supplier report</h3>
                    <p class="mt-1 text-xs font-semibold text-(--ui-text-muted)">قيمة فواتير الشراء، المدفوع، والمستحق لكل مورد / Purchase totals, paid amounts, and balances due.</p>
                </div>
                <div class="overflow-x-auto">
                    <div class="app-table-scroll" role="region" aria-label="جدول البيانات — اسحب لعرض بقية الأعمدة" tabindex="0">
                    <table class="min-w-full text-right text-xs">
                        <thead data-wp-table-head class="bg-wp-navy text-xs font-bold text-white"><tr><th class="px-4 py-3">المورد / Supplier</th><th class="px-4 py-3">الفواتير / Invoices</th><th class="px-4 py-3">المشتريات / Purchases</th><th class="px-4 py-3">المتبقي بالفترة / Period due</th><th class="px-4 py-3">الرصيد الحالي / Current balance</th></tr></thead>
                        <tbody class="divide-y divide-(--ui-border)">
                            @forelse($topSuppliers as $supplier)
                                <tr><td class="px-4 py-3 font-bold text-(--ui-text)">{{ $supplier->name }}</td><td class="px-4 py-3">{{ number_format((int) $supplier->invoices_count) }}</td><td class="px-4 py-3 font-mono font-black">₪ {{ number_format((float) $supplier->total, 2) }}</td><td class="px-4 py-3 font-mono font-black text-(--ui-warning-text)">₪ {{ number_format((float) $supplier->remaining, 2) }}</td><td class="px-4 py-3 font-mono font-black">₪ {{ number_format((float) $supplier->current_balance, 2) }}</td></tr>
                            @empty
                                <tr><td colspan="5" class="p-6 text-center text-(--ui-text-muted)">لا توجد فواتير شراء مرتبطة بموردين خلال هذه الفترة / No supplier purchase invoices in this period.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                    </div>
                </div>
            </div>

            <div class="overflow-hidden rounded-lg border border-wp-border bg-(--ui-surface) shadow-sm">
                <div class="border-b border-(--ui-border) p-4"><h3 class="text-sm font-black text-(--ui-text)">الأكثر شراءً / Most purchased items</h3><p class="mt-1 text-xs font-semibold text-(--ui-text-muted)">حسب الكمية وقيمة فواتير المشتريات / Ranked by quantity and purchase value.</p></div>
                <div class="overflow-x-auto"><div class="app-table-scroll" role="region" aria-label="جدول البيانات — اسحب لعرض بقية الأعمدة" tabindex="0">
<table class="min-w-full text-right text-xs"><thead data-wp-table-head class="bg-wp-navy text-xs font-bold text-white"><tr><th class="px-4 py-3">الصنف / Product</th><th class="px-4 py-3">الكمية / Quantity</th><th class="px-4 py-3">القيمة / Value</th></tr></thead><tbody class="divide-y divide-(--ui-border)">
                    @forelse($topPurchasedProducts as $product)
                        <tr><td class="px-4 py-3 font-bold">{{ $product->name }}</td><td class="px-4 py-3 font-mono">{{ number_format((float) $product->quantity, 2) }}</td><td class="px-4 py-3 font-mono font-black">₪ {{ number_format((float) $product->total, 2) }}</td></tr>
                    @empty
                        <tr><td colspan="3" class="p-6 text-center text-(--ui-text-muted)">لا توجد أصناف مشتراة خلال هذه الفترة / No purchased items in this period.</td></tr>
                    @endforelse
                </tbody></table>
</div></div>
            </div>

            <div class="overflow-hidden rounded-lg border border-(--ui-warning)/30 bg-(--ui-surface) shadow-sm">
                <div class="border-b border-(--ui-warning)/30 p-4"><h3 class="text-sm font-black text-(--ui-text)">الأكثر إرجاعًا / Most returned items</h3><p class="mt-1 text-xs font-semibold text-(--ui-text-muted)">الأصناف الأعلى كمية وقيمة في مرتجعات نقطة البيع / POS returns ranked by quantity and value.</p></div>
                <div class="overflow-x-auto"><div class="app-table-scroll" role="region" aria-label="جدول البيانات — اسحب لعرض بقية الأعمدة" tabindex="0">
<table class="min-w-full text-right text-xs"><thead data-wp-table-head class="bg-wp-navy text-xs font-bold text-white"><tr><th class="px-4 py-3">الصنف / Product</th><th class="px-4 py-3">الكمية المرتجعة / Returned</th><th class="px-4 py-3">القيمة / Value</th></tr></thead><tbody class="divide-y divide-(--ui-border)">
                    @forelse($topReturnedProducts as $product)
                        <tr><td class="px-4 py-3 font-bold">{{ $product->name }}</td><td class="px-4 py-3 font-mono">{{ number_format((float) $product->quantity, 2) }}</td><td class="px-4 py-3 font-mono font-black">₪ {{ number_format((float) $product->total, 2) }}</td></tr>
                    @empty
                        <tr><td colspan="3" class="p-6 text-center text-(--ui-text-muted)">لا توجد مرتجعات خلال هذه الفترة / No returns in this period.</td></tr>
                    @endforelse
                </tbody></table>
</div></div>
            </div>

            <div class="overflow-hidden rounded-lg border border-(--ui-danger)/30 bg-(--ui-surface) shadow-sm xl:col-span-2">
                <div class="flex items-center justify-between border-b border-(--ui-danger)/30 p-4">
                    <div><h3 class="text-sm font-black text-(--ui-text)">الأصناف التي وصلت حد التنبيه / Low stock</h3><p class="mt-1 text-xs font-semibold text-(--ui-text-muted)">المخزون الحالي مقارنة بحد التنبيه، مع مراعاة الفرع المحدد / Current quantity versus the alert threshold for the selected branch.</p></div>
                    <span class="rounded-full bg-(--ui-danger-soft) px-3 py-1 text-xs font-black text-(--ui-danger-text)">{{ number_format($lowStockProducts->count()) }} صنف / items</span>
                </div>
                <div class="grid grid-cols-1 gap-2 p-4 sm:grid-cols-2 lg:grid-cols-3">
                    @forelse($lowStockProducts as $product)
                        <div class="flex items-center justify-between gap-3 rounded-lg border border-(--ui-danger)/30 bg-(--ui-danger-soft)/60 p-3"><span class="truncate text-xs font-bold text-(--ui-text)">{{ $product->name }}</span><span class="shrink-0 font-mono text-xs font-black text-(--ui-danger-text)">{{ number_format((float) $product->stock_quantity, 2) }} / {{ number_format((float) $product->alert_quantity, 2) }}</span></div>
                    @empty
                        <p class="col-span-full p-5 text-center text-xs font-bold text-(--ui-success-text)">لا توجد أصناف تحت حد التنبيه في النطاق المحدد / No products below the alert threshold.</p>
                    @endforelse
                </div>
            </div>
        </div>
    </section>

    {{-- ============================================================
         Invoice list
    ============================================================= --}}
    <section class="overflow-hidden rounded-lg border border-wp-border bg-(--ui-surface) shadow-sm">
        <div class="flex flex-col gap-3 border-b border-(--ui-border) p-4 sm:flex-row sm:items-center sm:justify-between sm:p-5">
            <div>
                <h3 class="text-sm font-black text-(--ui-text)">سجل فواتير نقاط البيع</h3>
                <p class="mt-0.5 text-xs font-semibold text-(--ui-text-muted)">عرض تفصيلي لكل فاتورة ضمن الفلاتر الحالية.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2 text-xs font-black">
                <span class="rounded-full bg-(--ui-surface-sunken) px-3 py-1.5 text-(--ui-text-secondary)">{{ number_format($orders->total()) }} فاتورة</span>
                <span class="rounded-full bg-(--ui-success-soft) px-3 py-1.5 text-(--ui-success-text)">ربح {{ number_format($stats['profit'], 2) }}</span>
            </div>
        </div>

        <div class="overflow-x-auto">
            <div class="app-table-scroll" role="region" aria-label="جدول البيانات — اسحب لعرض بقية الأعمدة" tabindex="0">
            <table class="min-w-[1100px] w-full text-right text-xs">
                <thead data-wp-table-head class="bg-wp-navy text-xs font-bold text-white">
                    <tr>
                        <th class="px-4 py-3">الفاتورة</th>
                        <th class="px-4 py-3">الزبون</th>
                        <th class="px-4 py-3">التاريخ</th>
                        <th class="px-4 py-3 text-center">الأصناف</th>
                        <th class="px-4 py-3">الإجمالي</th>
                        <th class="px-4 py-3">المدفوع</th>
                        <th class="px-4 py-3">المتبقي</th>
                        <th class="px-4 py-3">الربح</th>
                        <th class="px-4 py-3">الدفع</th>
                        <th class="px-4 py-3 text-center">التفاصيل</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-(--ui-border)">
                    @forelse($orders as $order)
                        @php
                            $orderItemsQty = $order->items->sum(fn ($item) => (float) ($item->quantity ?? 0));
                            $remaining = max(0, (float) ($order->total ?? 0) - (float) ($order->paid_amount ?? 0));
                        @endphp
                        <tr class="transition hover:bg-(--ui-surface-alt)/80">
                            <td class="px-4 py-3">
                                <div class="font-mono font-black text-wp-primary">{{ $order->invoice_number }}</div>
                                <div class="mt-0.5 text-xs font-bold text-(--ui-text-muted)">#{{ $order->id }}</div>
                            </td>
                            <td class="px-4 py-3">
                                <div class="max-w-[180px] truncate font-black text-(--ui-text)">{{ $order->customer_name ?: 'زبون نقدي' }}</div>
                                @if($order->customer_phone)
                                    <div class="mt-0.5 font-mono text-xs text-(--ui-text-muted)">{{ $order->customer_phone }}</div>
                                @endif
                            </td>
                            <td class="px-4 py-3 font-mono text-xs font-bold text-(--ui-text-muted)">
                                {{ $order->created_at?->format('Y-m-d') }}
                                <div class="mt-0.5 text-(--ui-text-muted)">{{ $order->created_at?->format('h:i A') }}</div>
                            </td>
                            <td class="px-4 py-3 text-center">
                                <span class="rounded-lg bg-(--ui-surface-sunken) px-2.5 py-1.5 font-mono font-black text-(--ui-text-secondary)">{{ number_format($orderItemsQty, 2) }}</span>
                            </td>
                            <td class="px-4 py-3 font-mono font-black text-(--ui-text)">{{ number_format((float) $order->total, 2) }} ر.س</td>
                            <td class="px-4 py-3 font-mono font-black text-(--ui-success-text)">{{ number_format((float) ($order->paid_amount ?? 0), 2) }}</td>
                            <td class="px-4 py-3 font-mono font-black {{ $remaining > 0 ? 'text-(--ui-warning-text)' : 'text-(--ui-text-muted)' }}">{{ number_format($remaining, 2) }}</td>
                            <td class="px-4 py-3 font-mono font-black text-wp-primary">{{ number_format((float) ($order->total_profit ?? 0), 2) }}</td>
                            <td class="px-4 py-3">
                                @switch($order->payment_status)
                                    @case('paid')
                                        <span class="inline-flex rounded-full border border-(--ui-success)/30 bg-(--ui-success-soft) px-2.5 py-1 text-xs font-black text-(--ui-success-text)">مدفوع</span>
                                        @break
                                    @case('partial')
                                        <span class="inline-flex rounded-full border border-(--ui-warning)/30 bg-(--ui-warning-soft) px-2.5 py-1 text-xs font-black text-(--ui-warning-text)">جزئي</span>
                                        @break
                                    @case('unpaid')
                                        <span class="inline-flex rounded-full border border-(--ui-danger)/30 bg-(--ui-danger-soft) px-2.5 py-1 text-xs font-black text-(--ui-danger-text)">غير مدفوع</span>
                                        @break
                                    @default
                                        <span class="inline-flex rounded-full border border-wp-border bg-(--ui-surface-alt) px-2.5 py-1 text-xs font-black text-(--ui-text-secondary)">غير محدد</span>
                                @endswitch
                            </td>
                            <td class="px-4 py-3 text-center">
                                <button
                                    type="button"
                                    wire:click="viewOrderDetails({{ $order->id }})"
                                    class="inline-flex rounded-lg border border-wp-border bg-(--ui-surface) p-2 text-(--ui-text-muted) shadow-sm transition hover:border-wp-primary/40 hover:bg-wp-primary-soft hover:text-wp-primary"
                                    title="عرض التفاصيل"
                                >
                                    <flux:icon icon="eye" class="h-4 w-4" />
                                </button>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10" class="py-16 text-center">
                                <div class="mx-auto flex max-w-sm flex-col items-center">
                                    <div class="rounded-lg bg-(--ui-surface-sunken) p-4 text-(--ui-text-muted)">
                                        <flux:icon icon="document-magnifying-glass" class="h-10 w-10" />
                                    </div>
                                    <div class="mt-3 text-sm font-black text-(--ui-text-secondary)">لا توجد نتائج</div>
                                    <div class="mt-1 text-xs font-semibold text-(--ui-text-muted)">جرّب تغيير التاريخ أو البحث أو حالة الدفع.</div>
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
            </div>
        </div>

        @if($orders->hasPages())
            <div class="border-t border-(--ui-border) p-4">
                {{ $orders->links() }}
            </div>
        @endif
    </section>

    {{-- ============================================================
         Details modal
    ============================================================= --}}
    @if($showDetailsModal && $selectedOrder)
        <div
            class="app-modal-overlay fixed inset-0 z-50 flex items-center justify-center bg-(--ui-overlay) p-4"
            wire:click.self="closeModal"
        >
            <div class="flex max-h-[94vh] w-full max-w-5xl flex-col overflow-hidden rounded-lg border border-wp-border bg-(--ui-surface) shadow-2xl">
                <div class="flex items-center justify-between gap-4 border-b border-(--ui-border) bg-(--ui-surface-alt) p-4 sm:p-5">
                    <div>
                        <div class="flex flex-wrap items-center gap-2">
                            <h3 class="text-base font-black text-(--ui-text)">تفاصيل الفاتورة</h3>
                            <span class="rounded-full bg-wp-primary-soft px-2.5 py-1 font-mono text-xs font-black text-wp-primary">{{ $selectedOrder->invoice_number }}</span>
                        </div>
                        <div class="mt-1 flex flex-wrap gap-3 text-xs font-semibold text-(--ui-text-muted)">
                            <span>{{ $selectedOrder->created_at?->format('Y-m-d h:i A') }}</span>
                            <span>المعرف #{{ $selectedOrder->id }}</span>
                            <span>النوع: {{ $selectedOrder->type }}</span>
                        </div>
                    </div>

                    <button type="button" wire:click="closeModal" class="rounded-lg p-2 text-(--ui-text-muted) transition hover:bg-(--ui-border) hover:text-(--ui-text-secondary)">
                        <flux:icon icon="x-mark" class="h-5 w-5" />
                    </button>
                </div>

                <div class="overflow-y-auto p-4 sm:p-5">
                    <div class="mb-5 grid grid-cols-1 gap-3 md:grid-cols-4">
                        <div class="rounded-lg border border-wp-border bg-(--ui-surface-alt) p-3">
                            <div class="text-xs font-black text-(--ui-text-muted)">الزبون</div>
                            <div class="mt-1 font-black text-(--ui-text)">{{ $selectedOrder->customer_name ?: 'زبون نقدي' }}</div>
                            @if($selectedOrder->customer_phone)
                                <div class="mt-0.5 font-mono text-xs text-(--ui-text-muted)">{{ $selectedOrder->customer_phone }}</div>
                            @endif
                        </div>

                        <div class="rounded-lg border border-wp-border bg-(--ui-surface-alt) p-3">
                            <div class="text-xs font-black text-(--ui-text-muted)">المجموع الفرعي</div>
                            <div class="mt-1 font-mono text-lg font-black text-(--ui-text)">{{ number_format((float) ($selectedOrder->subtotal ?? 0), 2) }}</div>
                        </div>

                        <div class="rounded-lg border border-wp-border bg-(--ui-surface-alt) p-3">
                            <div class="text-xs font-black text-(--ui-text-muted)">المدفوع</div>
                            <div class="mt-1 font-mono text-lg font-black text-(--ui-success-text)">{{ number_format((float) ($selectedOrder->paid_amount ?? 0), 2) }}</div>
                        </div>

                        <div class="rounded-lg border border-wp-border bg-wp-primary-soft p-3">
                            <div class="text-xs font-black text-wp-primary">الإجمالي النهائي</div>
                            <div class="mt-1 font-mono text-lg font-black text-wp-primary">{{ number_format((float) ($selectedOrder->total ?? 0), 2) }}</div>
                        </div>
                    </div>

                    <div class="overflow-x-auto rounded-lg border border-wp-border">
                        <div class="app-table-scroll" role="region" aria-label="جدول البيانات — اسحب لعرض بقية الأعمدة" tabindex="0">
                        <table class="min-w-[900px] w-full text-right text-xs">
                            <thead data-wp-table-head class="bg-wp-navy text-xs font-bold text-white">
                                <tr>
                                    <th class="px-3 py-3 text-center">#</th>
                                    <th class="px-3 py-3">المنتج</th>
                                    <th class="px-3 py-3 text-center">الكمية</th>
                                    <th class="px-3 py-3">سعر الوحدة</th>
                                    <th class="px-3 py-3">الخصم</th>
                                    <th class="px-3 py-3">التكلفة</th>
                                    <th class="px-3 py-3">الإجمالي</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-(--ui-border)">
                                @foreach($selectedOrder->items as $index => $item)
                                    <tr>
                                        <td class="px-3 py-3 text-center font-black text-(--ui-text-muted)">{{ $index + 1 }}</td>
                                        <td class="px-3 py-3 font-black text-(--ui-text)">{{ $item->product?->name ?? 'منتج محذوف' }}</td>
                                        <td class="px-3 py-3 text-center font-mono font-black text-(--ui-text-secondary)">{{ number_format((float) ($item->quantity ?? 0), 2) }}</td>
                                        <td class="px-3 py-3 font-mono font-bold text-(--ui-text-secondary)">{{ number_format((float) ($item->unit_price ?? 0), 2) }}</td>
                                        <td class="px-3 py-3 font-mono font-bold text-(--ui-danger-text)">{{ number_format((float) ($item->discount ?? 0), 2) }}</td>
                                        <td class="px-3 py-3 font-mono font-bold text-(--ui-text-muted)">{{ number_format((float) ($item->total_cost ?? 0), 2) }}</td>
                                        <td class="px-3 py-3 font-mono font-black text-(--ui-success-text)">{{ number_format((float) ($item->total_price ?? 0), 2) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                        </div>
                    </div>

                    <div class="mt-5 grid grid-cols-1 gap-4 lg:grid-cols-2">
                        <div class="space-y-2">
                            <div class="flex items-center justify-between rounded-lg bg-(--ui-surface-alt) px-3 py-2.5 text-xs">
                                <span class="font-bold text-(--ui-text-muted)">الخصم</span>
                                <span class="font-mono font-black text-(--ui-danger-text)">{{ number_format((float) ($selectedOrder->discount ?? 0), 2) }}</span>
                            </div>
                            <div class="flex items-center justify-between rounded-lg bg-(--ui-surface-alt) px-3 py-2.5 text-xs">
                                <span class="font-bold text-(--ui-text-muted)">الضريبة</span>
                                <span class="font-mono font-black text-(--ui-text)">{{ number_format((float) ($selectedOrder->tax_amount ?? 0), 2) }}</span>
                            </div>
                            <div class="flex items-center justify-between rounded-lg bg-(--ui-surface-alt) px-3 py-2.5 text-xs">
                                <span class="font-bold text-(--ui-text-muted)">إجمالي التكلفة</span>
                                <span class="font-mono font-black text-(--ui-text)">{{ number_format((float) ($selectedOrder->total_cost ?? 0), 2) }}</span>
                            </div>
                            <div class="flex items-center justify-between rounded-lg bg-(--ui-success-soft) px-3 py-3 text-xs">
                                <span class="font-black text-(--ui-success-text)">الربح</span>
                                <span class="font-mono text-sm font-black text-(--ui-success-text)">{{ number_format((float) ($selectedOrder->total_profit ?? 0), 2) }}</span>
                            </div>
                        </div>

                        <div class="rounded-lg border border-wp-border bg-(--ui-surface) p-4">
                            <div class="mb-2 text-xs font-black text-(--ui-text-muted)">ملاحظات الفاتورة</div>
                            <div class="min-h-20 whitespace-pre-line text-xs font-semibold leading-6 text-(--ui-text-secondary)">
                                {{ $selectedOrder->notes ?: 'لا توجد ملاحظات مسجلة.' }}
                            </div>
                        </div>
                    </div>
                </div>

                <div class="flex items-center justify-end gap-2 border-t border-(--ui-border) bg-(--ui-surface-alt) p-4">
                    <button type="button" onclick="window.print()" class="wp-btn wp-btn-primary">
                        <flux:icon icon="printer" class="h-4 w-4" />
                        طباعة
                    </button>
                    <button type="button" wire:click="closeModal" class="rounded-lg border border-(--ui-border-strong) bg-(--ui-surface) px-4 py-2.5 text-xs font-black text-(--ui-text-secondary) transition hover:bg-(--ui-surface-sunken)">
                        إغلاق
                    </button>
                </div>
            </div>
        </div>
    @endif

    {{-- ============================================================
         Print styles
    ============================================================= --}}
    <style>
        @media print {
            body {
                background: white !important;
            }

            body * {
                visibility: hidden !important;
            }

            flux\:main,
            flux\:main * {
                visibility: visible !important;
            }

            flux\:main {
                position: absolute !important;
                inset: 0 !important;
                width: 100% !important;
                padding: 0 !important;
                background: white !important;
            }

            button,
            input,
            select,
            textarea {
                display: none !important;
            }

            .fixed {
                position: static !important;
            }

            .shadow-sm,
            .shadow-xl,
            .shadow-2xl {
                box-shadow: none !important;
            }

            @page {
                size: A4 landscape;
                margin: 10mm;
            }
        }
    </style>
</flux:main>
