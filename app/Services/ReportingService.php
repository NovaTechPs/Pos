<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Order;
use App\Models\Party;
use App\Models\User;
use Illuminate\Contracts\Database\Query\Builder as QueryBuilder;
use Illuminate\Contracts\Database\Query\Expression as ExpressionContract;
use Illuminate\Database\Grammar;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * @phpstan-type ReportDefinition array{query: Builder, columns: array<string, string>, summary: array<string, mixed>, notes: list<string>}
 */
class ReportingService
{
    public readonly int $tenantId;

    public readonly ?int $branchId;

    /** @var array<string, mixed> */
    private array $filters = [];

    /** @var array{from: string, to: string} */
    private const DATE_ATTRIBUTES = ['from' => 'من تاريخ', 'to' => 'إلى تاريخ'];

    public const REPORTS = [
        'statement' => ['كشف حساب زبون / مورد', 'customers.statement'],
        'balances' => ['الذمم المدينة والدائنة', 'customers.view'],
        'sales' => ['ملخص المبيعات يوم بيوم', 'reports.sales'],
        'pos-invoices' => ['فواتير نقطة البيع فاتورة فاتورة', 'reports.sales'],
        'product-sales' => ['مبيعات الأصناف خلال فترة', 'reports.sales'],
        'product-profit' => ['أرباح الأصناف خلال فترة', 'reports.profit'],
        'product-history' => ['حركة صنف — مبيعات ومشتريات', 'reports.inventory'],
        'profit' => ['الأرباح والمصروفات', 'reports.profit'],
        'shifts' => ['تقرير الشيفتات: البيع والربح', 'reports.profit'],
        'purchases' => ['المشتريات ومردوداتها', 'reports.purchases'],
        'payroll' => ['مسيرات الرواتب والمستحقات', 'payroll.view'],
        'salary-payments' => ['الرواتب والسلف المصروفة', 'payroll.view'],
        'movements' => ['حركة صنف / فترة', 'reports.inventory'],
        'movement-summary' => ['ملخص حركة المخزون', 'reports.inventory'],
        'inventory' => ['تقييم المخزون والنواقص', 'reports.inventory'],
        'stagnant' => ['الأصناف الراكدة (بلا مبيعات خلال الفترة)', 'reports.inventory'],
        'expiring' => ['الصلاحية: أصناف منتهية أو تنتهي حتى تاريخ النهاية', 'reports.inventory'],
        'cashflow' => ['المقبوضات والمدفوعات', 'accounting.payments.view'],
        'daily-cash' => ['حركة الصندوق اليومية حسب طريقة الدفع', 'accounting.payments.view'],
        'daily-summary' => ['الملخص اليومي: المبيعات والمشتريات والسندات', 'reports.sales'],
        'expenses' => ['المصروفات التشغيلية', 'accounting.payments.view'],
        'aging' => ['أعمار الذمم المدينة والدائنة', 'customers.view'],
        'tax' => ['تقرير الضريبة: المبيعات والمشتريات', 'reports.sales'],
        'branches' => ['ملخص أداء الفروع', 'reports.profit'],
        'employees' => ['أفضل الموظفين: المبيعات والربح لكل موظف', 'reports.profit'],
        'customer-invoice-profit' => ['أرباح فواتير زبون: ربح كل فاتورة', 'reports.profit'],
        'customer-profit' => ['أرباح الزبائن: سطر لكل زبون', 'reports.profit'],
        'settlements' => ['سجل التسويات اليومية', 'reports.daily_settlement'],
    ];

    /** @var array<string, list<string>> */
    public const REPORT_GROUPS = [
        'الحسابات والذمم' => ['statement', 'balances', 'aging', 'cashflow', 'daily-cash', 'daily-summary', 'expenses', 'settlements'],
        'المبيعات والأرباح' => ['sales', 'pos-invoices', 'product-sales', 'product-profit', 'customer-invoice-profit', 'customer-profit', 'profit', 'shifts', 'branches', 'employees', 'tax'],
        'المشتريات والمخزون' => ['purchases', 'product-history', 'movements', 'movement-summary', 'inventory', 'stagnant', 'expiring'],
        'الموظفون' => ['payroll', 'salary-payments'],
    ];

    /** The web report center tabs, also sent to the POS app: every report appears once. */
    public const NAVIGATION_GROUPS = [
        'الحسابات' => ['statement', 'balances', 'aging', 'cashflow', 'daily-cash', 'expenses', 'settlements'],
        'المبيعات' => ['sales', 'pos-invoices', 'product-sales', 'product-profit', 'customer-invoice-profit', 'customer-profit', 'profit', 'shifts'],
        'المشتريات' => ['purchases'],
        'المخزون' => ['product-history', 'movements', 'movement-summary', 'inventory', 'stagnant', 'expiring'],
        'الموظفون' => ['payroll', 'salary-payments', 'employees'],
        'المالية' => ['daily-summary', 'branches', 'tax'],
    ];

    /** Reports whose rows are invoices and can show their delivery details. */
    public const DELIVERY_DETAIL_REPORTS = ['statement', 'pos-invoices', 'product-history'];

    /** @var list<string> */
    public const FILTER_KEYS = ['from', 'to', 'party_id', 'product_id', 'search', 'party_type', 'balance_side', 'stock_filter', 'source', 'sale_kind', 'invoice_scope', 'cost_method', 'product_view', 'voucher_type', 'payment_method', 'column_filters'];

    /**
     * Amount a walk-in POS invoice put in the drawer. Walk-in POS invoices no longer create
     * receipt vouchers, and delivery fees are collected by the delivery company.
     */
    private const WALK_IN_COLLECTION_SQL = "CASE WHEN orders.source = 'api' AND orders.delivery_party_id IS NULL THEN orders.paid_amount WHEN orders.paid_amount > orders.delivery_fee THEN orders.paid_amount - orders.delivery_fee ELSE 0 END";

    /** Purchase invoices are dated by their invoice date, like the supplier statement. */
    private const PURCHASE_DATE_SQL = 'COALESCE(purchases.invoice_date, purchases.created_at)';

    /** Net revenue of a sales document without tax and without the delivery fee collected by the courier. */
    public const ORDER_REVENUE_SQL = "CASE WHEN orders.type = 'return' THEN -(ABS(orders.total) - ABS(orders.tax_amount) - ABS(orders.delivery_fee)) ELSE orders.total - orders.tax_amount - orders.delivery_fee END";

    /**
     * Party types whose account statement the user may open: customers with «customers.statement»,
     * suppliers with «suppliers.statement», and parties that are both with either of them.
     *
     * @return list<string>
     */
    public static function statementPartyTypes(User $user): array
    {
        $types = array_keys(array_filter(['customer' => $user->can('customers.statement'), 'supplier' => $user->can('suppliers.statement')]));

        return $types === [] ? [] : [...$types, 'both'];
    }

    /** Whether the user may open the account statement of this party type, or of any party when none is given. */
    public static function canSeeStatement(User $user, ?string $partyType = null): bool
    {
        $types = self::statementPartyTypes($user);

        return $user->can('reports.analytics') && ($partyType === null ? $types !== [] : in_array($partyType, $types, true));
    }

    /** Whether the user's permissions allow this report: the account statement follows its own statement permissions. */
    public static function canSeeReport(User $user, string $report): bool
    {
        return $report === 'statement' ? self::statementPartyTypes($user) !== [] : $user->can(self::REPORTS[$report][1]);
    }

    /** The data scope area of a report: the account statement has its own, every other report shares «التقارير». */
    public static function scopeArea(?string $report): string
    {
        return $report === 'statement' ? 'statement' : 'reports';
    }

    /**
     * Branches the user may see this report for (data scope); null means every branch, with «كل الفروع».
     *
     * @return list<int>|null
     */
    public static function allowedBranchIds(User $user, ?string $report = null): ?array
    {
        return app(DataScope::class)->visibleBranchIds($user, self::scopeArea($report));
    }

    /** Whether the user picks the branch: allowed in every branch, or in more than one. */
    public static function choosesBranch(User $user, ?string $report = null): bool
    {
        $allowed = self::allowedBranchIds($user, $report);

        return $allowed === null || count($allowed) > 1;
    }

    public function __construct(public readonly User $user, ?int $branchId = null, bool $useActiveBranchWhenUnspecified = true, ?string $report = null)
    {
        $tenant = $user->isSaaSAdmin() ? session('active_tenant_id') : $user->tenant_id;
        abort_unless($tenant && DB::table('tenants')->where('id', $tenant)->exists(), 403, 'حدد المتجر أولاً.');
        $this->tenantId = (int) $tenant;
        $allowed = self::allowedBranchIds($user, $report);
        if ($allowed === null) {
            // Every branch: the chosen one, the active one, or all of them.
            $activeBranchId = $user->activeBranchId();
            $this->branchId = DataScope::unrestricted($user) && $useActiveBranchWhenUnspecified && $activeBranchId
                ? (int) $activeBranchId
                : $branchId;
        } else {
            // Only some branches: one of them, never «all», starting with the employee's own.
            abort_if($allowed === [], 403, 'لا تملك صلاحية على هذا التقرير في أي فرع.');
            $ownBranch = $user->branch_id ? (int) $user->branch_id : null;
            $this->branchId = $branchId !== null && in_array($branchId, $allowed, true)
                ? $branchId
                : ($ownBranch !== null && in_array($ownBranch, $allowed, true) ? $ownBranch : $allowed[0]);
        }
        if ($this->branchId) {
            abort_unless(Branch::withoutGlobalScopes()->where('tenant_id', $this->tenantId)->whereKey($this->branchId)->exists(), 404);
        }
    }

    /**
     * The balance a party's documents add up to across every branch, in the same sign as
     * parties.current_balance. This is the figure the statement report compares as «فرق المطابقة».
     */
    public function partyLedgerBalance(int $partyId): float
    {
        abort_unless($this->branchId === null, 422, 'Reconciliation covers every branch.');
        $party = $this->table('parties')->where('id', $partyId)->first(['id', 'type', 'opening_balance']);
        abort_unless($party !== null, 404);
        $this->filters = ['party_type' => 'all', 'party_id' => $partyId, 'search' => ''];
        $sign = $party->type === 'supplier' ? -1 : 1;
        $ledger = $sign * (float) $party->opening_balance + (float) $this->partyEvents()->sum('amount');

        return round($sign * $ledger, 2);
    }

    /**
     * Every party's statement balance across all branches in one query, keyed by party id,
     * in the same sign as parties.current_balance.
     *
     * @return array<int, float>
     */
    public function partyLedgerBalances(): array
    {
        abort_unless($this->branchId === null, 422, 'Reconciliation covers every branch.');
        $this->filters = ['party_type' => 'all', 'party_id' => null, 'search' => ''];
        $movements = $this->partyEvents()->select('party_id')
            ->selectRaw('SUM(amount) as movement')->groupBy('party_id')->pluck('movement', 'party_id');

        return $this->table('parties')->get(['id', 'type', 'opening_balance'])->mapWithKeys(function (object $party) use ($movements): array {
            $sign = $party->type === 'supplier' ? -1 : 1;

            return [(int) $party->id => round($sign * ($sign * (float) $party->opening_balance + (float) ($movements[$party->id] ?? 0)), 2)];
        })->all();
    }

    /**
     * A party's statement lines across every branch, oldest first, in the statement's order. Each line
     * carries `balance`: the balance after it, in the same sign as parties.current_balance.
     *
     * @return array{opening: float, lines: list<\stdClass>}
     */
    public function partyLedgerLines(int $partyId): array
    {
        abort_unless($this->branchId === null, 422, 'Reconciliation covers every branch.');
        $party = $this->table('parties')->where('id', $partyId)->first(['id', 'type', 'opening_balance']);
        abort_unless($party !== null, 404);
        $this->filters = ['party_type' => 'all', 'party_id' => $partyId, 'search' => ''];
        $sign = $party->type === 'supplier' ? -1 : 1;
        $running = $sign * (float) $party->opening_balance;
        $lines = $this->partyEvents()->orderBy('event_date')->orderBy('source_order')->orderBy('source_id')
            ->get(['event_date', 'reference', 'description', 'amount', 'source_order', 'source_id'])
            ->map(function (\stdClass $line) use (&$running, $sign): \stdClass {
                $running += (float) $line->amount;
                $line->balance = round($sign * $running, 2);

                return $line;
            })->all();

        return ['opening' => round((float) $party->opening_balance, 2), 'lines' => array_values($lines)];
    }

    /** @return array<string, array{string, string}> */
    public function availableReports(): array
    {
        return array_filter(self::REPORTS, fn (string $key): bool => $this->user->can('reports.analytics') && self::canSeeReport($this->user, $key), ARRAY_FILTER_USE_KEY);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return ReportDefinition
     */
    public function prepare(string $report, array $filters): array
    {
        abort_unless(isset(self::REPORTS[$report]), 404);
        Gate::forUser($this->user)->authorize('reports.analytics');
        abort_unless(self::canSeeReport($this->user, $report), 403);
        $this->filters = Validator::make($filters, [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'party_id' => ['nullable', 'integer', 'min:1'],
            'product_id' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:200'],
            'column_filters' => ['sometimes', 'array', 'max:30'],
            'column_filters.*' => ['nullable', 'string', 'max:200'],
            'party_type' => ['required', Rule::in(['all', 'customer', 'supplier', 'both'])],
            'balance_side' => ['required', Rule::in(['all', 'with_zero', 'debit', 'credit', 'settled'])],
            'stock_filter' => ['required', Rule::in(['all', 'low', 'zero', 'negative'])],
            'source' => ['nullable', Rule::in(['', 'pos', 'web', 'api', 'online'])],
            'sale_kind' => ['nullable', Rule::in(['', 'retail', 'wholesale'])],
            'invoice_scope' => ['nullable', Rule::in(['', 'walk_in', 'customer', 'all'])],
            'cost_method' => ['nullable', Rule::in(['recorded', 'latest_purchase', 'weighted_average'])],
            'product_view' => ['nullable', Rule::in(['summary', 'detailed'])],
            'voucher_type' => ['nullable', Rule::in(['', 'receipt', 'payment'])],
            'payment_method' => ['nullable', Rule::in(['', 'cash', 'card', 'bank_transfer', 'cheque'])],
        ], [], self::DATE_ATTRIBUTES)->validate();
        foreach (['party_id' => 'parties', 'product_id' => 'products'] as $key => $table) {
            if (! empty($this->filters[$key])) {
                abort_unless($this->table($table)->where('id', $this->filters[$key])->exists(), 404);
            }
        }

        $definition = match ($report) {
            'statement' => $this->statement(), 'balances' => $this->balances(),
            'sales' => $this->sales(), 'pos-invoices' => $this->posInvoices(), 'product-sales' => $this->user->can('reports.profit') ? $this->productProfit(false) : $this->productSales(),
            'product-history' => $this->productHistory(), 'product-profit' => $this->productProfit(),
            'profit' => $this->profit(), 'shifts' => $this->shifts(), 'purchases' => $this->purchases(),
            'payroll' => $this->payroll(), 'salary-payments' => $this->salaryPayments(),
            'movements' => $this->movements(), 'movement-summary' => $this->movementSummary(),
            'inventory' => $this->inventory(), 'stagnant' => $this->stagnant(), 'expiring' => $this->expiring(), 'cashflow' => $this->cashflow(),
            'daily-cash' => $this->dailyCash(), 'daily-summary' => $this->dailySummary(), 'expenses' => $this->expenses(), 'aging' => $this->aging(),
            'tax' => $this->tax(), 'branches' => $this->branches(), 'employees' => $this->employees(), 'settlements' => $this->settlements(),
            'customer-invoice-profit' => $this->customerInvoiceProfit(), 'customer-profit' => $this->customerProfit(),
        };

        $definition['query'] = $this->filterColumns($definition['query'], $definition['columns']);

        return $definition;
    }

    /**
     * Arabic letter variants treated as the same letter in column searches (e.g. "فاطمة" finds "فاطمه").
     *
     * @var array<string, string>
     */
    private const ARABIC_SEARCH_LETTERS = ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ة' => 'ه', 'ـ' => ''];

    /**
     * SQL that reads a column as full text for a column search. PostgreSQL treats CAST(... AS CHAR) as a
     * single character, so a search of two letters or more never matched there; it takes TEXT instead.
     */
    public static function castToText(string $wrappedColumn, string $driver): string
    {
        return in_array($driver, ['mysql', 'mariadb'], true)
            ? "CAST({$wrappedColumn} AS CHAR)"
            : "CAST({$wrappedColumn} AS TEXT)";
    }

    /** SQL around one of the report's own columns, already quoted; the searched text is bound, never written into it. */
    private static function columnSql(string $sql): ExpressionContract
    {
        return new class($sql) implements ExpressionContract
        {
            public function __construct(private readonly string $sql) {}

            public function getValue(Grammar $grammar): string
            {
                return $this->sql;
            }
        };
    }

    /** @param array<string, string> $columns */
    private function filterColumns(Builder $query, array $columns): Builder
    {
        $filters = array_filter(array_intersect_key($this->filters['column_filters'] ?? [], $columns), fn (?string $value): bool => trim($value ?? '') !== '');
        if ($filters === []) {
            return $query;
        }

        $ordered = clone $query;
        $result = DB::query();
        foreach ($query->orders ?? [] as $index => $order) {
            $column = $order['column'];
            if (is_string($column) && str_contains($column, '.')) {
                $alias = '__report_sort_'.$index;
                $ordered->addSelect($column.' as '.$alias);
                $column = $alias;
            }
            $result->orderBy($column, $order['direction']);
        }
        $result->fromSub($ordered->reorder(), 'filtered_report');

        foreach ($filters as $column => $value) {
            $term = trim($value);
            $wrapped = $result->getGrammar()->wrap($column);
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], strtr($term, self::ARABIC_SEARCH_LETTERS)).'%';
            $normalized = 'LOWER('.self::castToText($wrapped, DB::connection()->getDriverName()).')';
            foreach (self::ARABIC_SEARCH_LETTERS as $from => $to) {
                $normalized = "REPLACE({$normalized}, '{$from}', '{$to}')";
            }
            $result->where(function (Builder $match) use ($column, $wrapped, $normalized, $pattern, $term): void {
                $match->whereRaw(self::columnSql("{$normalized} LIKE LOWER(?) ESCAPE '!'"), [$pattern]);
                if (is_numeric($term) && self::formatCell($column, 1) !== '1') {
                    $match->whereRaw(self::columnSql("CAST({$wrapped} AS DECIMAL(24, 6)) = CAST(? AS DECIMAL(24, 6))"), [$term], 'or');
                }
                if (in_array($column, ['status', 'payment_method', 'source_type'], true)) {
                    foreach (['approved', 'paid', 'draft', 'processing', 'cash', 'card', 'bank_transfer', 'cheque', 'check', 'opening', 'manual', 'order', 'purchase', 'sales_return', 'purchase_return', 'stock_in', 'stock_out', 'stock_transfer', 'stock_count', 'transfer_reversal', 'sale_reversal', 'sync', 'stock_voucher_reversal', 'carried_forward', 'open', 'closed'] as $code) {
                        if (str_contains(self::formatCell($column, $code), $term)) {
                            $match->orWhere($column, $code);
                        }
                    }
                }
            });
        }

        return $result;
    }

    /** Columns printed as quantities with three decimals. */
    private const QUANTITY_COLUMNS = ['quantity', 'quantity_before', 'quantity_after', 'sold', 'returned', 'net_quantity', 'stock_quantity', 'alert_quantity', 'incoming', 'outgoing', 'gift_quantity', 'stock_balance'];

    /** Columns printed as money with two decimals. */
    private const MONEY_COLUMNS = ['debit', 'credit', 'balance', 'sales', 'returns', 'net', 'revenue', 'basic_salary', 'total_allowances', 'total_deductions', 'advance_deduction', 'net_salary', 'paid_amount', 'remaining', 'amount', 'unit_price', 'cost_price', 'retail_price', 'valuation', 'opening_cash', 'expected_cash', 'actual_cash', 'difference', 'cost', 'gross_profit', 'invoice_discount', 'pos_cash', 'receipts', 'expenses', 'net_profit', 'average_invoice',
        'cash_in', 'cash_out', 'net_cash', 'card_in', 'transfer_in', 'cheque_in', 'total_in', 'total_out', 'net_total', 'taxable', 'output_tax', 'input_tax', 'total',
        'age_0_30', 'age_31_60', 'age_61_90', 'age_over_90', 'purchases_total', 'delivery_fees', 'tax_amount', 'total_sales', 'total_returns', 'total_cash', 'total_card', 'profit_margin'];

    /**
     * Delivery details of the sales invoices among the rows, keyed by order id.
     *
     * @param  array<int, \stdClass>  $rows
     * @return array<int, string>
     */
    public function invoiceDeliveryDetails(array $rows): array
    {
        $orderIds = collect($rows)->map(fn (\stdClass $row): ?int => match (true) {
            isset($row->source_order) => (int) $row->source_order === 1 ? (int) $row->source_id : null,
            isset($row->invoice_id) => ($row->invoice_type ?? '') !== 'purchase' ? (int) $row->invoice_id : null,
            default => null,
        })->filter()->unique()->values()->all();
        if ($orderIds === []) {
            return [];
        }

        $orders = Order::query()->where('tenant_id', $this->tenantId)->whereKey($orderIds)->where('delivery_fee', '>', 0)
            ->get(['id', 'customer_name', 'customer_phone', 'customer_address', 'delivery_party_id', 'delivery_fee']);
        $companies = Party::query()->where('tenant_id', $this->tenantId)->whereKey($orders->pluck('delivery_party_id')->filter()->unique())->pluck('name', 'id');

        return $orders->mapWithKeys(fn (Order $order): array => [$order->id => collect([
            $order->customer_name, $order->customer_phone, $order->customer_address,
            $order->delivery_party_id ? $companies[$order->delivery_party_id] ?? null : null,
            'رسوم '.number_format((float) $order->delivery_fee, 2),
        ])->filter(fn ($part): bool => filled($part))->implode(' · ')])->all();
    }

    /** Whether a column holds an amount or quantity, so a row of zeros in it can be left out of a print. */
    public static function isNumericColumn(string $column): bool
    {
        return in_array($column, self::QUANTITY_COLUMNS, true) || in_array($column, self::MONEY_COLUMNS, true);
    }

    public static function formatCell(string $column, mixed $value): string
    {
        if ($value === null) {
            return '—';
        }
        if (in_array($column, self::QUANTITY_COLUMNS, true)) {
            return number_format((float) $value, 3, '.', '');
        }
        if (in_array($column, self::MONEY_COLUMNS, true)) {
            return number_format((float) $value, 2, '.', '');
        }
        if (! in_array($column, ['status', 'payment_method', 'source_type'], true)) {
            return (string) $value;
        }

        return match ((string) $value) {
            'approved' => 'معتمد', 'paid' => 'مدفوع', 'draft' => 'مسودة', 'processing' => 'قيد المعالجة',
            'cash' => 'نقدي', 'card' => 'بطاقة', 'bank_transfer' => 'تحويل', 'cheque', 'check' => 'شيك',
            'opening' => 'افتتاحي', 'manual' => 'تصحيح', 'order' => 'بيع', 'purchase' => 'شراء',
            'sales_return' => 'مردود بيع', 'purchase_return' => 'مردود شراء', 'stock_in' => 'سند إدخال', 'stock_out' => 'سند إخراج', 'stock_transfer' => 'تحويل مخزون', 'stock_count' => 'جرد',
            'transfer_reversal' => 'عكس تحويل', 'sale_reversal' => 'مردود مبيعات', 'sync' => 'مزامنة', 'stock_voucher_reversal' => 'تعديل سند مخزون', 'carried_forward' => 'الرصيد المدوّر',
            'open' => 'مفتوح', 'closed' => 'مغلق',
            default => (string) $value,
        };
    }

    public static function csvValue(string $column, mixed $value): string
    {
        $text = self::formatCell($column, $value);

        return preg_match('/^[\s]*[=+\-@]/u', $text) ? "'".$text : $text;
    }

    private function table(string $table): Builder
    {
        $query = DB::table($table)->where("$table.tenant_id", $this->tenantId);
        if (in_array($table, ['orders', 'purchases', 'payments', 'parties', 'products', 'account_notes'])) {
            $query->whereNull("$table.deleted_at");
        }

        return $query;
    }

    private function branch(Builder $query, string $column): Builder
    {
        return $query->when($this->branchId, fn (Builder $query): Builder => $query->where($column, $this->branchId));
    }

    private function period(Builder $query, string|ExpressionContract $column): Builder
    {
        return $query->where($column, '>=', $this->filters['from'].' 00:00:00')
            ->where($column, '<', Carbon::parse($this->filters['to'])->addDay()->toDateString().' 00:00:00');
    }

    /**
     * @param  array<string, string>  $columns
     * @param  array<string, mixed>  $summary
     * @param  list<string>  $notes
     * @return ReportDefinition
     */
    private function definition(Builder $query, array $columns, array $summary = [], array $notes = []): array
    {
        return compact('query', 'columns', 'summary', 'notes');
    }

    private function parties(): Builder
    {
        return $this->table('parties')->when($this->branchId, fn (Builder $q): Builder => $q->where(fn (Builder $q): Builder => $q->where('parties.branch_id', $this->branchId)->orWhereNull('parties.branch_id')))
            ->when($this->filters['party_type'] !== 'all', fn (Builder $q): Builder => $q->where('type', $this->filters['party_type']))
            ->when(! empty($this->filters['party_id']), fn (Builder $q): Builder => $q->where('id', $this->filters['party_id']))
            ->when(trim($this->filters['search'] ?? '') !== '', fn (Builder $q): Builder => $q->where(fn (Builder $q): Builder => $q->where('name', 'like', '%'.$this->filters['search'].'%')->orWhere('code', 'like', '%'.$this->filters['search'].'%')->orWhere('phone', 'like', '%'.$this->filters['search'].'%')));
    }

    /**
     * The wording around the invoice number in the notes the system writes on an invoice's voucher.
     *
     * @var list<string>
     */
    private const AUTOMATIC_VOUCHER_NOTES = [
        'سند قبض مرتبط بفاتورة المبيعات ', 'سند صرف مرتبط بفاتورة المشتريات ', 'سند قبض لفاتورة ', 'سند قبض للفاتورة #',
        'دفعة على الفاتورة رقم: ', ' — تمت معالجته تلقائياً كسند قبض تاريخي.',
    ];

    /**
     * Every document that moves a party balance. With $acrossBranches the movements of every branch
     * count, so a customer owes one balance wherever an invoice or voucher was saved.
     */
    private function partyEvents(bool $acrossBranches = false): Builder
    {
        $branch = fn (Builder $query, string $column): Builder => $acrossBranches ? $query : $this->branch($query, $column);
        // Party balance is expressed uniformly: positive = receivable, negative = payable.
        $partyIds = $this->parties()->select('parties.id');
        // A sale paid on the invoice itself without a receipt voucher (older invoices) is settled by that
        // payment, like purchases below; vouchers linked to the invoice appear separately on their own date.
        $linkedOrderReceipts = $this->table('payments')->whereNotNull('order_id')->where('type', 'receipt')
            ->select('order_id')->selectRaw('SUM(amount) as linked_received')->groupBy('order_id');
        $unlinkedPaid = 'CASE WHEN orders.paid_amount - orders.delivery_fee - COALESCE(order_paid.linked_received, 0) > 0 THEN orders.paid_amount - orders.delivery_fee - COALESCE(order_paid.linked_received, 0) ELSE 0 END';
        $orders = $branch($this->table('orders'), 'orders.branch_id')->where('orders.status', 'completed')
            ->whereIn('orders.type', ['pos', 'wholesale', 'online', 'return'])->whereIn('orders.customer_id', clone $partyIds)
            ->leftJoinSub($linkedOrderReceipts, 'order_paid', 'order_paid.order_id', '=', 'orders.id')
            ->selectRaw("orders.customer_id as party_id, COALESCE(orders.invoice_date, orders.created_at) as event_date, orders.invoice_number as reference, CASE WHEN orders.type = 'return' THEN 'مردود مبيعات' ELSE 'فاتورة مبيعات' END as description, CASE WHEN orders.type = 'return' THEN -(CASE WHEN ABS(orders.total) > orders.delivery_fee THEN ABS(orders.total) - orders.delivery_fee ELSE 0 END) ELSE (CASE WHEN orders.total > orders.delivery_fee THEN orders.total - orders.delivery_fee ELSE 0 END) END as amount, 1 as source_order, orders.id as source_id, orders.notes as notes, NULL as linked_invoice, NULL as linked_source, NULL as linked_id");
        // What was paid on a sale invoice itself, without a receipt voucher, appears as its own line after the invoice.
        $invoiceNet = 'CASE WHEN orders.total > orders.delivery_fee THEN orders.total - orders.delivery_fee ELSE 0 END';
        $orderPaid = $branch($this->table('orders'), 'orders.branch_id')->where('orders.status', 'completed')
            ->whereIn('orders.type', ['pos', 'wholesale', 'online'])->whereIn('orders.customer_id', clone $partyIds)
            ->leftJoinSub(clone $linkedOrderReceipts, 'order_paid', 'order_paid.order_id', '=', 'orders.id')
            ->whereRaw("({$unlinkedPaid}) > 0")
            ->selectRaw("orders.customer_id as party_id, COALESCE(orders.invoice_date, orders.created_at) as event_date, orders.invoice_number as reference, 'سند قبض' as description, -(CASE WHEN ({$unlinkedPaid}) < ({$invoiceNet}) THEN ({$unlinkedPaid}) ELSE ({$invoiceNet}) END) as amount, 6 as source_order, orders.id as source_id, NULL as notes, orders.invoice_number as linked_invoice, 1 as linked_source, orders.id as linked_id");
        $linkedPurchasePayments = $this->table('payments')->whereNotNull('purchase_id')->select('purchase_id')
            ->selectRaw("SUM(CASE WHEN type = 'payment' THEN amount ELSE -amount END) as linked_paid")->groupBy('purchase_id');
        $purchases = $branch($this->table('purchases'), 'purchases.branch_id')->whereIn('supplier_id', clone $partyIds)
            ->leftJoinSub($linkedPurchasePayments, 'purchase_paid', 'purchase_paid.purchase_id', '=', 'purchases.id')
            ->selectRaw("supplier_id as party_id, COALESCE(purchases.invoice_date, purchases.created_at) as event_date, reference_number as reference, 'فاتورة مشتريات' as description, -ABS(total) as amount, 3 as source_order, purchases.id as source_id, purchases.notes as notes, NULL as linked_invoice, NULL as linked_source, NULL as linked_id");
        // What was paid on a purchase invoice itself, without a payment voucher, appears as its own line after the invoice.
        $purchaseUnlinkedPaid = 'CASE WHEN purchases.paid_amount > COALESCE(purchase_paid.linked_paid, 0) THEN purchases.paid_amount - COALESCE(purchase_paid.linked_paid, 0) ELSE 0 END';
        $purchasePaid = $branch($this->table('purchases'), 'purchases.branch_id')->whereIn('supplier_id', clone $partyIds)
            ->leftJoinSub(clone $linkedPurchasePayments, 'purchase_paid', 'purchase_paid.purchase_id', '=', 'purchases.id')
            ->whereRaw("({$purchaseUnlinkedPaid}) > 0")
            ->selectRaw("supplier_id as party_id, COALESCE(purchases.invoice_date, purchases.created_at) as event_date, reference_number as reference, 'سند صرف' as description, CASE WHEN ({$purchaseUnlinkedPaid}) < ABS(purchases.total) THEN ({$purchaseUnlinkedPaid}) ELSE ABS(purchases.total) END as amount, 7 as source_order, purchases.id as source_id, NULL as notes, purchases.reference_number as linked_invoice, 3 as linked_source, purchases.id as linked_id");
        $returns = $branch($this->table('purchase_returns'), 'purchase_returns.branch_id')->whereIn('supplier_id', clone $partyIds)
            ->selectRaw("supplier_id as party_id, created_at as event_date, reference_number as reference, 'مردود مشتريات' as description, ABS(total) as amount, 4 as source_order, id as source_id, purchase_returns.notes as notes, NULL as linked_invoice, NULL as linked_source, NULL as linked_id");
        // A voucher saved without a branch belongs to the branch of the invoice it pays, otherwise to its party's branch.
        $voucherParty = 'COALESCE(payments.party_id, paid_order.customer_id, paid_purchase.supplier_id)';
        $linkedInvoice = 'COALESCE(paid_order.invoice_number, paid_purchase.reference_number)';
        // The note written automatically on an invoice's voucher only repeats the invoice number, which has its own column.
        $noteInvoice = 'payments.notes';
        foreach (self::AUTOMATIC_VOUCHER_NOTES as $text) {
            $noteInvoice = "REPLACE({$noteInvoice}, '{$text}', '')";
        }
        $voucherNotes = "CASE WHEN TRIM({$noteInvoice}) = {$linkedInvoice} THEN NULL ELSE payments.notes END";
        $payments = $this->table('payments')
            ->leftJoin('orders as paid_order', function ($join): void {
                $join->on('paid_order.id', '=', 'payments.order_id')->where('paid_order.tenant_id', $this->tenantId);
            })
            ->leftJoin('purchases as paid_purchase', function ($join): void {
                $join->on('paid_purchase.id', '=', 'payments.purchase_id')->where('paid_purchase.tenant_id', $this->tenantId);
            })
            ->leftJoin('parties as voucher_party', function ($join) use ($voucherParty): void {
                $join->on('voucher_party.id', '=', DB::raw($voucherParty))->where('voucher_party.tenant_id', $this->tenantId);
            })
            ->when($this->branchId && ! $acrossBranches, fn (Builder $q): Builder => $q->whereRaw('COALESCE(payments.branch_id, paid_purchase.branch_id, paid_order.branch_id, voucher_party.branch_id) = ?', [$this->branchId]))
            ->whereIn(DB::raw($voucherParty), clone $partyIds)
            ->selectRaw("{$voucherParty} as party_id, COALESCE(payments.payment_date, payments.created_at) as event_date, voucher_number as reference, CASE WHEN payments.type = 'receipt' THEN 'سند قبض' ELSE 'سند صرف' END as description, CASE WHEN payments.type = 'receipt' THEN -ABS(amount) ELSE ABS(amount) END as amount, 5 as source_order, payments.id as source_id, {$voucherNotes} as notes, {$linkedInvoice} as linked_invoice, CASE WHEN paid_order.id IS NOT NULL THEN 1 WHEN paid_purchase.id IS NOT NULL THEN 3 END as linked_source, COALESCE(paid_order.id, paid_purchase.id) as linked_id");

        // Credit and debit notes: a debit note debits the account, a credit note credits it; no cash moves.
        $accountNotes = $branch($this->table('account_notes'), 'account_notes.branch_id')->whereIn('party_id', clone $partyIds)
            ->selectRaw("party_id, note_date as event_date, note_number as reference, CASE WHEN type = 'debit' THEN 'إشعار مدين' ELSE 'إشعار دائن' END as description, CASE WHEN type = 'debit' THEN ABS(amount) ELSE -ABS(amount) END as amount, 8 as source_order, id as source_id, account_notes.notes as notes, NULL as linked_invoice, NULL as linked_source, NULL as linked_id");

        return DB::query()->fromSub($orders->unionAll($orderPaid)->unionAll($purchases)->unionAll($purchasePaid)->unionAll($returns)->unionAll($payments)->unionAll($accountNotes), 'events');
    }

    /** @return ReportDefinition */
    private function statement(): array
    {
        $columns = ['event_date' => 'التاريخ', 'reference' => 'المستند', 'description' => 'البيان', 'linked_invoice' => 'فاتورة مرتبطة', 'notes' => 'ملاحظات', 'debit' => 'مدين', 'credit' => 'دائن', 'balance' => 'الرصيد'];
        if (empty($this->filters['party_id'])) {
            return $this->definition(DB::query()->fromSub($this->partyEvents(), 'ledger')->whereRaw('1 = 0'), $columns, [], ['اختر الطرف لعرض كشف الحساب.']);
        }
        $party = $this->parties()->first();
        abort_unless($party !== null, 404);
        abort_unless(in_array($party->type, self::statementPartyTypes($this->user), true), 403);
        $opening = $this->branchId && $party->branch_id === null ? 0.0 : ($party->type === 'supplier' ? -1 : 1) * (float) $party->opening_balance;
        $events = $this->partyEvents();
        $opening += (float) (clone $events)->where('event_date', '<', $this->filters['from'].' 00:00:00')->sum('amount');
        $period = $this->period(clone $events, 'event_date');
        $sums = (clone $period)->selectRaw('COALESCE(SUM(CASE WHEN amount > 0 THEN amount ELSE 0 END), 0) as debit, COALESCE(SUM(CASE WHEN amount < 0 THEN -amount ELSE 0 END), 0) as credit')->first();
        $query = $period->select('event_date', 'reference', 'description', 'linked_invoice', 'linked_source', 'linked_id', 'notes', 'source_order', 'source_id')
            ->selectRaw('CASE WHEN amount > 0 THEN amount ELSE 0 END as debit, CASE WHEN amount < 0 THEN -amount ELSE 0 END as credit')
            ->selectRaw('? + SUM(amount) OVER (ORDER BY event_date, source_order, source_id ROWS UNBOUNDED PRECEDING) as balance', [$opening])
            ->orderBy('event_date')->orderBy('source_order')->orderBy('source_id');
        $closing = $opening + (float) $sums->debit - (float) $sums->credit;
        $recorded = ($party->type === 'supplier' ? -1 : 1) * (float) $party->current_balance;
        $allBalance = ($this->branchId && $party->branch_id === null ? 0 : ($party->type === 'supplier' ? -1 : 1) * (float) $party->opening_balance) + (float) $this->partyEvents()->sum('amount');

        return $this->definition($query, $columns, ['رصيد أول الفترة' => $opening, 'إجمالي المدين' => $sums->debit, 'إجمالي الدائن' => $sums->credit, 'رصيد آخر الفترة' => $closing, ...(! $this->branchId ? ['الرصيد المسجل حالياً' => $recorded, 'فرق المطابقة الحالي' => round($allBalance - $recorded, 2)] : [])], [
            $party->name.' — موجب: مستحق لنا؛ سالب: مستحق علينا.',
            'المدفوع غير المربوط بسند يُحتسب داخل فاتورة الشراء؛ السندات المرتبطة والمستقلة في تاريخها دون تكرار. دقة توقيت الدفعات القديمة غير الموثقة بسند تعتمد على البيانات الأصلية. فرق المطابقة تنبيه للمراجعة ولا يعدّل أي رصيد.',
            'عند تحديد فرع، لا يوزع الرصيد الافتتاحي العام عليه؛ يُعرض فقط افتتاحي الطرف المرتبط بهذا الفرع. المطابقة مع الرصيد العام متاحة عبر كل الفروع.',
            'الأطراف المسجلة كزبون ومورد معاً تُعرض بحركاتها في الاتجاهين؛ الرصيد الافتتاحي الموجب يُعامل كمستحق لنا.',
        ]);
    }

    /** @return ReportDefinition */
    private function balances(): array
    {
        $events = $this->partyEvents(acrossBranches: true)->where('event_date', '<', Carbon::parse($this->filters['to'])->addDay()->toDateString().' 00:00:00')
            ->select('party_id')->selectRaw('SUM(amount) as movement')->groupBy('party_id');
        $base = $this->parties()->leftJoinSub($events, 'totals', 'totals.party_id', '=', 'parties.id')
            ->where(fn (Builder $q): Builder => $q->where('parties.created_at', '<', Carbon::parse($this->filters['to'])->addDay()->toDateString().' 00:00:00')->orWhereNotNull('totals.movement'))
            ->select('parties.id', 'parties.code', 'parties.name', 'parties.phone')
            ->selectRaw("CASE WHEN parties.type = 'supplier' THEN 'مورد' WHEN parties.type = 'both' THEN 'زبون ومورد' ELSE 'زبون' END as party_kind")
            ->selectRaw("(CASE WHEN parties.type = 'supplier' THEN -parties.opening_balance ELSE parties.opening_balance END) + COALESCE(totals.movement, 0) as balance");
        $query = DB::query()->fromSub($base, 'balances');
        match ($this->filters['balance_side']) {
            'debit' => $query->whereRaw('balance > 0.005'),
            'credit' => $query->whereRaw('balance < -0.005'),
            'settled' => $query->whereRaw('ABS(balance) <= 0.005'),
            'with_zero' => null,
            // Parties with nothing owed either way stay out unless the "with zero balances" option is chosen.
            default => $query->whereRaw('ABS(balance) > 0.005'),
        };
        $sums = (clone $query)->selectRaw('COALESCE(SUM(CASE WHEN balance > 0 THEN balance ELSE 0 END),0) as debit, COALESCE(SUM(CASE WHEN balance < 0 THEN -balance ELSE 0 END),0) as credit')->first();

        return $this->definition($query->select('*')->selectRaw('CASE WHEN balance > 0 THEN balance ELSE 0 END as debit, CASE WHEN balance < 0 THEN -balance ELSE 0 END as credit')->orderBy('name')->orderBy('id'),
            ['code' => 'الرمز', 'name' => 'الطرف', 'party_kind' => 'النوع', 'phone' => 'الهاتف', 'debit' => 'مدين / لنا', 'credit' => 'دائن / علينا', 'balance' => 'الصافي'],
            ['الذمم المدينة' => $sums->debit, 'الذمم الدائنة' => $sums->credit, 'الصافي' => (float) $sums->debit - (float) $sums->credit],
            ['أرصدة معاد بناؤها من المستندات حتى نهاية '.$this->filters['to'].'؛ تاريخ البداية لا يغيّر رصيد الذمم.', 'اختيار الفرع يعرض الأطراف المرتبطة به والعامة، ورصيد كل طرف يشمل حركاته في كل الفروع كما في كشف الحساب.']);
    }

    private function orders(): Builder
    {
        return $this->period($this->branch($this->table('orders'), 'orders.branch_id'), 'orders.created_at')
            ->where('orders.status', 'completed')->whereIn('orders.type', ['pos', 'wholesale', 'online', 'return'])
            ->when(! empty($this->filters['source']), fn (Builder $q): Builder => $this->sourceFilter($q))
            ->when(! empty($this->filters['sale_kind']), fn (Builder $q): Builder => $q->where('orders.sale_kind', $this->filters['sale_kind']));
    }

    /**
     * Invoices sold from a POS screen: the web POS, and the cashier app, which saves its POS
     * sales with the «api» source.
     *
     * @template TQuery of QueryBuilder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function wherePosScreen(QueryBuilder $query): QueryBuilder
    {
        $query->where(fn (QueryBuilder $q): QueryBuilder => $q->where('orders.source', 'pos')
            ->orWhere(fn (QueryBuilder $q): QueryBuilder => $q->where('orders.source', 'api')->where('orders.type', 'pos')));

        return $query;
    }

    /**
     * POS sales are walk-in invoices only. A POS invoice issued to a registered customer stays
     * editable from the POS screen but is reported with the sales invoices.
     */
    private function sourceFilter(Builder $query): Builder
    {
        return match ($this->filters['source']) {
            'pos' => self::wherePosScreen($query)->whereNull('orders.customer_id'),
            'web' => $query->where(fn (Builder $q): Builder => $q->where('orders.source', 'web')
                ->orWhere(fn (Builder $q): Builder => self::wherePosScreen($q)->whereNotNull('orders.customer_id'))),
            default => $query->where('orders.source', $this->filters['source']),
        };
    }

    private function shopSalesOrders(): Builder
    {
        return self::wherePosScreen($this->orders())->whereNull('orders.customer_id');
    }

    /**
     * Day-by-day sales. By default every completed sales invoice; the «الفواتير» filter can narrow it to
     * walk-in POS invoices or to the invoices issued to a registered customer (from the POS or as sales invoices).
     *
     * @return ReportDefinition
     */
    private function sales(): array
    {
        $scope = $this->filters['invoice_scope'] ?? '';
        $orders = match ($scope) {
            'customer' => $this->orders()->whereNotNull('orders.customer_id'),
            'walk_in' => $this->shopSalesOrders(),
            default => $this->orders(),
        };
        $daily = $orders->selectRaw("DATE(orders.created_at) as day, SUM(CASE WHEN type != 'return' THEN 1 ELSE 0 END) as invoices, SUM(CASE WHEN type != 'return' THEN ABS(total) ELSE 0 END) as sales, SUM(CASE WHEN type = 'return' THEN ABS(total) ELSE 0 END) as returns, SUM(CASE WHEN type = 'return' THEN -ABS(total) ELSE total END) as net")
            ->groupByRaw('DATE(orders.created_at)');
        // The same money as the daily cash report: cash the walk-in POS invoices put in the drawer, and the receipt vouchers of the day.
        $collections = $this->cashEvents()->selectRaw('DATE(event_date) as day')
            ->selectRaw("SUM(CASE WHEN source_order = 2 AND payment_method = 'cash' THEN amount ELSE 0 END) as pos_cash")
            ->selectRaw("SUM(CASE WHEN source_order = 1 AND voucher_type = 'receipt' THEN amount ELSE 0 END) as receipts")
            ->groupByRaw('DATE(event_date)');
        $query = DB::query()->fromSub($daily, 'daily_sales')
            ->leftJoinSub($collections, 'daily_collections', 'daily_collections.day', '=', 'daily_sales.day')
            ->select('daily_sales.*')->selectRaw('COALESCE(daily_collections.pos_cash, 0) as pos_cash, COALESCE(daily_collections.receipts, 0) as receipts')
            ->orderBy('daily_sales.day');
        $totals = DB::query()->fromSub(clone $query, 'daily_totals')->selectRaw('COALESCE(SUM(sales),0) as sales, COALESCE(SUM(returns),0) as returns, COALESCE(SUM(net),0) as net, COALESCE(SUM(pos_cash),0) as pos_cash, COALESCE(SUM(receipts),0) as receipts')->first();

        return $this->definition($query, ['day' => 'التاريخ', 'invoices' => 'عدد فواتير البيع', 'sales' => 'المبيعات', 'returns' => 'المردودات', 'net' => 'صافي المبيعات', 'pos_cash' => 'كاش نقطة البيع', 'receipts' => 'صافي سندات القبض'],
            ['إجمالي المبيعات' => $totals->sales, 'المردودات' => $totals->returns, 'صافي المبيعات' => $totals->net, 'كاش نقطة البيع' => $totals->pos_cash, 'صافي سندات القبض' => $totals->receipts], [match ($scope) {
                'customer' => 'فواتير البيع المكتملة المرتبطة بزبون مسجل، من نقطة البيع أو فواتير المبيعات؛ مرتجعاتهم تُخصم من الصافي.',
                'walk_in' => 'فواتير نقطة البيع للزبون النقدي فقط (غير المرتبطة بزبون أو مورد مسجل)؛ المرتجعات غير المرتبطة بطرف تُخصم من الصافي.',
                default => 'كل فواتير البيع المكتملة: الزبون النقدي والفواتير المرتبطة بزبون؛ المرتجعات تُخصم من الصافي.',
            }, 'صافي المبيعات يشمل الضريبة ورسوم التوصيل كما في الفاتورة.',
                'كاش نقطة البيع = ما دفعه الزبون النقدي نقداً في فواتير نقطة البيع، دون رسوم التوصيل. صافي سندات القبض = مجموع سندات القبض في اليوم بكل طرق الدفع. العمودان لا يتأثران بفلتر الفواتير، ويطابقان تقرير الحركة النقدية اليومية؛ يوم بلا مبيعات لا يظهر هنا.']);
    }

    /**
     * Every invoice issued from the POS screen, one row each, so a day can be read invoice by invoice.
     *
     * @return ReportDefinition
     */
    private function posInvoices(): array
    {
        $query = self::wherePosScreen($this->orders())
            ->when(($this->filters['invoice_scope'] ?? '') === 'walk_in', fn (Builder $q): Builder => $q->whereNull('orders.customer_id'))
            ->when(($this->filters['invoice_scope'] ?? '') === 'customer', fn (Builder $q): Builder => $q->whereNotNull('orders.customer_id'))
            ->leftJoin('parties', fn ($join) => $join->on('parties.id', '=', 'orders.customer_id')->where('parties.tenant_id', $this->tenantId))
            ->leftJoin('users', 'users.id', '=', 'orders.created_by')
            ->leftJoin('branches', 'branches.id', '=', 'orders.branch_id');
        $totals = (clone $query)->selectRaw("COALESCE(SUM(CASE WHEN orders.type != 'return' THEN 1 ELSE 0 END), 0) as invoices, COALESCE(SUM(CASE WHEN orders.type != 'return' THEN ABS(orders.total) ELSE 0 END), 0) as sales, COALESCE(SUM(CASE WHEN orders.type = 'return' THEN ABS(orders.total) ELSE 0 END), 0) as returns")->first();
        $query->select('orders.id as invoice_id', 'orders.type as invoice_type', 'orders.created_at', 'orders.invoice_number as reference', 'branches.name as branch_name', 'orders.paid_amount')
            ->selectRaw("CASE WHEN orders.type = 'return' THEN 'مرتجع' ELSE 'بيع' END as kind, COALESCE(parties.name, NULLIF(orders.customer_name, ''), 'زبون نقدي') as party_name, COALESCE(users.name, '—') as cashier_name, CASE WHEN orders.type = 'return' THEN -ABS(orders.total) ELSE orders.total END as total")
            ->orderBy('orders.created_at')->orderBy('orders.id');

        return $this->definition($query,
            ['created_at' => 'التاريخ والوقت', 'reference' => 'رقم الفاتورة', 'kind' => 'النوع', 'party_name' => 'الزبون', 'cashier_name' => 'الموظف', 'branch_name' => 'الفرع', 'total' => 'الإجمالي', 'paid_amount' => 'المدفوع'],
            ['عدد فواتير البيع' => (int) $totals->invoices, 'إجمالي المبيعات' => $totals->sales, 'المردودات' => $totals->returns, 'صافي المبيعات' => (float) $totals->sales - (float) $totals->returns],
            ['كل الفواتير المكتملة الصادرة من شاشة نقطة البيع، ومنها فواتير الزبائن المسجلين. اضغط رقم الفاتورة لفتحها.']);
    }

    /** @return ReportDefinition */
    private function productHistory(): array
    {
        $sales = $this->orders()->where('orders.type', '!=', 'return')
            ->join('order_items', 'order_items.order_id', '=', 'orders.id')->where('order_items.tenant_id', $this->tenantId)
            ->join('products', 'products.id', '=', 'order_items.product_id')->where('products.tenant_id', $this->tenantId)
            ->leftJoin('parties', fn ($join) => $join->on('parties.id', '=', 'orders.customer_id')->where('parties.tenant_id', $this->tenantId));
        $this->productFilters($sales, 'products.id');
        $sales->select('orders.id as invoice_id', 'orders.type as invoice_type', 'orders.created_at as event_date', 'orders.invoice_number as reference', 'products.product_number', 'products.name', 'order_items.id as line_id', 'order_items.quantity', 'order_items.unit_price', 'order_items.total_price as amount')
            ->selectRaw("'بيع' as kind, COALESCE(parties.name, NULLIF(orders.customer_name, ''), 'زبون نقدي') as party_name, CASE WHEN order_items.is_gift = true THEN 0 ELSE order_items.quantity END as sold, 0 as incoming, CASE WHEN order_items.is_gift = true THEN order_items.quantity ELSE 0 END as gift_quantity");
        $purchases = $this->period($this->branch($this->table('purchases'), 'purchases.branch_id'), 'purchases.created_at')
            ->join('purchase_items', 'purchase_items.purchase_id', '=', 'purchases.id')
            ->join('products', 'products.id', '=', 'purchase_items.product_id')->where('products.tenant_id', $this->tenantId)
            ->leftJoin('parties', fn ($join) => $join->on('parties.id', '=', 'purchases.supplier_id')->where('parties.tenant_id', $this->tenantId));
        $this->productFilters($purchases, 'products.id');
        $purchases->select('purchases.id as invoice_id')->selectRaw("'purchase' as invoice_type")
            ->addSelect('purchases.created_at as event_date', 'purchases.reference_number as reference', 'products.product_number', 'products.name', 'purchase_items.id as line_id', 'purchase_items.quantity', 'purchase_items.unit_cost as unit_price', 'purchase_items.subtotal as amount')
            ->selectRaw("'شراء' as kind, COALESCE(parties.name, 'بدون مورد') as party_name, 0 as sold, purchase_items.quantity as incoming, 0 as gift_quantity");
        $query = DB::query()->fromSub($sales->unionAll($purchases), 'product_history');
        $summary = (clone $query)->selectRaw('COALESCE(SUM(sold), 0) as sold, COALESCE(SUM(incoming), 0) as incoming, COALESCE(SUM(gift_quantity), 0) as gift_quantity')->first();

        return $this->definition($query->orderBy('event_date')->orderBy('invoice_type')->orderBy('invoice_id')->orderBy('line_id'),
            ['event_date' => 'التاريخ', 'kind' => 'الحركة', 'reference' => 'الفاتورة', 'product_number' => 'رقم الصنف', 'name' => 'الصنف', 'party_name' => 'الزبون / المورد', 'quantity' => 'الكمية', 'gift_quantity' => 'الهدايا', 'unit_price' => 'سعر الوحدة', 'amount' => 'قيمة السطر'],
            ['الكمية المباعة' => $summary->sold, 'الكمية المشتراة' => $summary->incoming, 'كمية الهدايا' => $summary->gift_quantity],
            ['فواتير المبيعات المكتملة والمشتريات خلال الفترة المحددة، دون المرتجعات أو الفواتير الملغاة والمحذوفة. قيمة السطر قبل توزيع خصم الفاتورة العام والضريبة والتوصيل.']);
    }

    /** @return ReportDefinition */
    private function productSales(): array
    {
        $detailed = ($this->filters['product_view'] ?? 'summary') === 'detailed';
        $query = $this->orders()->join('order_items', 'order_items.order_id', '=', 'orders.id')->where('order_items.tenant_id', $this->tenantId)
            ->join('products', 'products.id', '=', 'order_items.product_id')->where('products.tenant_id', $this->tenantId);
        $this->productFilters($query, 'products.id');
        $this->customerFilter($query);
        // Every line carries its share of the invoice's extra discount, in proportion to the line's value in that invoice.
        $invoiceLines = DB::table('order_items')->where('tenant_id', $this->tenantId)
            ->select('order_id')->selectRaw('SUM(ABS(total_price)) as lines_total')->groupBy('order_id');
        $query->leftJoinSub($invoiceLines, 'invoice_lines', 'invoice_lines.order_id', '=', 'orders.id');
        $query->select('products.id', 'products.product_number', 'products.name')
            ->selectRaw("SUM(CASE WHEN invoice_lines.lines_total > 0 THEN (CASE WHEN orders.type = 'return' THEN -1 ELSE 1 END) * ABS(COALESCE(orders.discount, 0)) * ABS(order_items.total_price) / invoice_lines.lines_total ELSE 0 END) as invoice_discount")
            ->selectRaw("SUM(CASE WHEN orders.type != 'return' AND COALESCE(order_items.is_gift, false) = false THEN ABS(order_items.quantity) ELSE 0 END) as sold, SUM(CASE WHEN orders.type != 'return' AND order_items.is_gift = true THEN ABS(order_items.quantity) ELSE 0 END) as gift_quantity, SUM(CASE WHEN orders.type = 'return' THEN ABS(order_items.quantity) ELSE 0 END) as returned, SUM(CASE WHEN orders.type = 'return' AND order_items.returned_to_stock = true THEN ABS(order_items.quantity) ELSE 0 END) as returned_usable, SUM(CASE WHEN orders.type = 'return' AND order_items.returned_to_stock = false THEN ABS(order_items.quantity) ELSE 0 END) as returned_damaged, SUM(CASE WHEN orders.type = 'return' THEN -ABS(order_items.quantity) ELSE order_items.quantity END) as net_quantity, SUM(CASE WHEN orders.type = 'return' THEN -ABS(order_items.total_price) ELSE order_items.total_price END) as revenue")
            ->groupBy('products.id', 'products.product_number', 'products.name')->orderByDesc('sold')->orderBy('products.id');
        if ($detailed) {
            $query->leftJoin('parties', fn (JoinClause $join) => $join->on('parties.id', '=', 'orders.customer_id')->where('parties.tenant_id', $this->tenantId))
                ->addSelect('orders.id as order_id', 'orders.id as invoice_id', 'orders.type as invoice_type', 'orders.invoice_number', 'orders.created_at as invoice_date', 'order_items.unit_price as sale_price')
                ->selectRaw("COALESCE(parties.name, NULLIF(orders.customer_name, ''), 'زبون نقدي') as party_name")
                ->groupBy('orders.id', 'orders.type', 'orders.invoice_number', 'orders.created_at', 'order_items.unit_price', 'parties.name', 'orders.customer_name');
        }
        $totals = DB::query()->fromSub(clone $query, 'product_totals')->selectRaw('COALESCE(SUM(sold),0) as sold, COALESCE(SUM(gift_quantity),0) as gift_quantity, COALESCE(SUM(returned),0) as returned, COALESCE(SUM(returned_usable),0) as returned_usable, COALESCE(SUM(returned_damaged),0) as returned_damaged, COALESCE(SUM(net_quantity),0) as net_quantity, COALESCE(SUM(revenue),0) as revenue')->first();

        $query = DB::query()->fromSub($query->reorder(), 'sales_totals')->select('sales_totals.*')
            ->selectRaw($detailed ? 'sale_price as unit_price' : '1.0 * revenue / NULLIF(net_quantity, 0) as unit_price')
            ->orderByDesc('sold')->orderBy('id');
        if ($detailed) {
            $query->reorder()->orderBy('invoice_date')->orderBy('order_id')->orderBy('id')->orderBy('sale_price');
        }

        return $this->definition($query,
            ($detailed ? ['invoice_number' => 'رقم الفاتورة', 'invoice_date' => 'تاريخ الفاتورة', 'party_name' => 'الزبون'] : []) + ['product_number' => 'رقم الصنف', 'name' => 'الصنف', 'net_quantity' => 'الكمية', 'unit_price' => 'سعر البيع', 'revenue' => 'مجموع البيع'],
            ['الكمية' => $totals->net_quantity, 'مجموع البيع' => $totals->revenue],
            ['اختر التاريخ نفسه للبداية والنهاية لتقرير يوم واحد. الكمية هي صافي الكمية بعد المرتجعات وتشمل الهدايا. مجموع البيع بعد طرح المرتجعات وقبل توزيع خصم الفاتورة العام والضريبة والتوصيل.',
                $detailed ? 'العرض التفصيلي: سطر لكل صنف داخل كل فاتورة ولكل سعر بيع مختلف مع اسم الزبون ورابط الفاتورة؛ سعر البيع هو السعر المسجل في الفاتورة.' : 'العرض الإجمالي: سطر واحد لكل صنف بجميع أسعار بيعه. سعر البيع = مجموع البيع ÷ الكمية؛ عند صافي كمية صفر يظهر سعر القطعة بشرطة.']);
    }

    /** @return ReportDefinition */
    private function productProfit(bool $sortByProfit = true): array
    {
        $sales = $this->productSales();
        $detailed = ($this->filters['product_view'] ?? 'summary') === 'detailed';
        $costs = DB::query()->fromSub($this->itemCosts(forCustomer: true), 'cost_lines')->select('product_id')->selectRaw('SUM(signed_cost) as cost')->groupBy('product_id');
        if ($detailed) {
            $costs->addSelect('order_id', 'sale_price')->groupBy('order_id', 'sale_price');
        }
        $query = DB::query()->fromSub($sales['query']->reorder(), 'product_sales')
            ->leftJoinSub($costs, 'product_costs', function (JoinClause $join) use ($detailed): void {
                $join->on('product_costs.product_id', '=', 'product_sales.id');
                if ($detailed) {
                    $join->on('product_costs.order_id', '=', 'product_sales.order_id')
                        ->on('product_costs.sale_price', '=', 'product_sales.sale_price');
                }
            })
            ->select('product_sales.*')->selectRaw('COALESCE(product_costs.cost, 0) as cost, revenue - invoice_discount - COALESCE(product_costs.cost, 0) as gross_profit')
            ->selectRaw('1.0 * COALESCE(product_costs.cost, 0) / NULLIF(net_quantity, 0) as cost_price')
            ->orderByDesc($sortByProfit ? 'gross_profit' : 'sold')->orderBy('product_sales.id');
        if ($detailed) {
            $query->reorder()->orderBy('product_sales.invoice_date')->orderBy('product_sales.order_id')->orderBy('product_sales.id')->orderBy('product_sales.sale_price');
        }
        $totals = DB::query()->fromSub(clone $query, 'product_profit_totals')
            ->selectRaw('COALESCE(SUM(invoice_discount), 0) as invoice_discount, COALESCE(SUM(cost), 0) as cost, COALESCE(SUM(gross_profit), 0) as gross_profit')->first();

        return $this->definition($query, $sales['columns'] + ['invoice_discount' => 'حصة خصم الفاتورة', 'cost_price' => 'تكلفة القطعة', 'cost' => 'إجمالي التكلفة', 'gross_profit' => 'إجمالي ربح الصنف'],
            $sales['summary'] + ['خصم الفواتير الموزع' => $totals->invoice_discount, 'إجمالي التكلفة' => $totals->cost, 'إجمالي الربح' => $totals->gross_profit],
            [...$sales['notes'], ...$this->costNotes(), 'الربح محسوب من كل سطر في كل فاتورة بسعر بيعه فيها. حصة خصم الفاتورة = خصم الفاتورة العام × (قيمة سطر الصنف ÷ مجموع سطور الفاتورة).', 'تكلفة القطعة = إجمالي التكلفة ÷ الكمية. إجمالي ربح الصنف = مجموع البيع − حصة خصم الفاتورة − إجمالي التكلفة، قبل المصروفات.']);
    }

    /**
     * Limits sales lines to the invoices of the customer chosen in the product sales and profit reports.
     */
    private function customerFilter(Builder $query): void
    {
        $query->when(! empty($this->filters['party_id']), fn (Builder $q): Builder => $q->where('orders.customer_id', $this->filters['party_id']));
    }

    private function itemCosts(bool $forCustomer = false): Builder
    {
        $items = $this->orders()->join('order_items', 'order_items.order_id', '=', 'orders.id')
            ->where('order_items.tenant_id', $this->tenantId)
            ->when($forCustomer, fn (Builder $q): Builder => tap($q, fn (Builder $q) => $this->customerFilter($q)))
            ->select('order_items.product_id', 'order_items.order_id', 'order_items.unit_price as sale_price', 'orders.type', 'order_items.quantity', 'order_items.total_cost');
        $method = $this->filters['cost_method'] ?? 'recorded';
        if ($method === 'recorded') {
            return DB::query()->fromSub($items, 'cost_items')->select('product_id', 'order_id', 'sale_price')
                ->selectRaw("CASE WHEN type = 'return' THEN -ABS(total_cost) ELSE ABS(total_cost) END as signed_cost");
        }

        $purchaseCost = $this->branch($this->table('purchases'), 'purchases.branch_id')
            ->join('purchase_items', 'purchase_items.purchase_id', '=', 'purchases.id')
            ->whereColumn('purchase_items.product_id', 'order_items.product_id')
            ->where('purchase_items.quantity', '>', 0)
            ->whereRaw('COALESCE(purchases.invoice_date, purchases.created_at) < ?', [Carbon::parse($this->filters['to'])->addDay()->toDateString()]);
        if ($method === 'latest_purchase') {
            $purchaseCost->select('purchase_items.unit_cost')->orderByRaw('COALESCE(purchases.invoice_date, purchases.created_at) DESC')
                ->orderByDesc('purchases.id')->orderByDesc('purchase_items.id')->limit(1);
        } else {
            $purchaseCost->selectRaw('1.0 * SUM(purchase_items.quantity * purchase_items.unit_cost) / NULLIF(SUM(purchase_items.quantity), 0)');
        }
        $items->selectSub($purchaseCost, 'purchase_cost');

        return DB::query()->fromSub($items, 'cost_items')->select('product_id', 'order_id', 'sale_price')
            ->selectRaw("(CASE WHEN type = 'return' THEN -1 ELSE 1 END) * COALESCE(ABS(quantity) * purchase_cost, ABS(total_cost)) as signed_cost");
    }

    /** @return list<string> */
    private function costNotes(): array
    {
        $method = $this->filters['cost_method'] ?? 'recorded';
        if ($method === 'recorded') {
            return ['طريقة التكلفة: التكلفة المسجلة وقت البيع.'];
        }

        return [
            $method === 'latest_purchase' ? 'طريقة التكلفة: آخر سعر شراء.' : 'طريقة التكلفة: متوسط أسعار الشراء المرجّح بالكميات = مجموع (سعر الوحدة × الكمية المشتراة) ÷ مجموع الكميات المشتراة.',
            'تُستخدم فواتير الشراء غير المحذوفة للفرع المختار حتى نهاية الفترة، بما فيها المشتريات السابقة لبداية الفترة. عند اختيار كل الفروع تُجمع مشترياتها. لا تُطرح مردودات الشراء من أوزان المتوسط.',
            'عند عدم وجود مشتريات للصنف تُستخدم تكلفته المسجلة وقت البيع. تشمل التكلفة الهدايا وتُعكس تكلفة مردودات البيع. هذا تقييم تقديري ولا يغيّر تكاليف الفواتير المحفوظة.',
        ];
    }

    private function productFilters(Builder $query, string $idColumn): void
    {
        $query->when(! empty($this->filters['product_id']), fn (Builder $q): Builder => $q->where($idColumn, $this->filters['product_id']))
            ->when(trim($this->filters['search'] ?? '') !== '', fn (Builder $q): Builder => $q->where(fn (Builder $q): Builder => $q->where('products.name', 'like', '%'.$this->filters['search'].'%')->orWhere('products.product_number', 'like', '%'.$this->filters['search'].'%')->orWhereExists(fn (Builder $codes): Builder => $codes->selectRaw('1')->from('product_barcodes')->whereColumn('product_barcodes.product_id', 'products.id')->where('product_barcodes.tenant_id', $this->tenantId)->where('product_barcodes.barcode', 'like', '%'.$this->filters['search'].'%'))));
    }

    private function employeeQuery(string $table): Builder
    {
        return DB::table($table)->join('employees', 'employees.id', '=', "$table.employee_id")
            ->where('employees.tenant_id', $this->tenantId)
            ->when($this->branchId, fn (Builder $q): Builder => $q->where('employees.branch_id', $this->branchId));
    }

    /** @return ReportDefinition */
    private function payroll(): array
    {
        $query = $this->employeeQuery('employee_payrolls')->join('payroll_periods', 'payroll_periods.id', '=', 'employee_payrolls.payroll_period_id')
            ->where('payroll_periods.tenant_id', $this->tenantId)->whereBetween('payroll_periods.end_date', [$this->filters['from'], $this->filters['to']]);
        $summary = (clone $query)->selectRaw('COALESCE(SUM(employee_payrolls.net_salary),0) as due, COALESCE(SUM(employee_payrolls.paid_amount),0) as paid')->first();

        return $this->definition($query->select('employee_payrolls.id', 'employees.first_name', 'employees.last_name', 'payroll_periods.title', 'payroll_periods.status', 'employee_payrolls.basic_salary', 'employee_payrolls.total_allowances', 'employee_payrolls.total_deductions', 'employee_payrolls.advance_deduction', 'employee_payrolls.net_salary', 'employee_payrolls.paid_amount')
            ->selectRaw('employee_payrolls.net_salary - employee_payrolls.paid_amount as remaining')->orderBy('payroll_periods.end_date')->orderBy('employee_payrolls.id'),
            ['first_name' => 'اسم الموظف', 'last_name' => 'العائلة', 'title' => 'مسير الراتب', 'status' => 'حالة المسير', 'basic_salary' => 'الأساسي', 'total_allowances' => 'البدلات', 'total_deductions' => 'الخصومات', 'advance_deduction' => 'قسط السلفة', 'net_salary' => 'صافي المستحق', 'paid_amount' => 'المدفوع حالياً', 'remaining' => 'المتبقي حالياً'],
            ['صافي الرواتب' => $summary->due, 'المدفوع حالياً' => $summary->paid, 'المتبقي حالياً' => (float) $summary->due - (float) $summary->paid],
            ['الفترة تُحدَّد بتاريخ نهاية المسير، وتشمل المسودات مع عرض حالتها. المدفوع والمتبقي يعكسان الوضع الحالي؛ استخدم تقرير الصرف للدفعات خلال الفترة.']);
    }

    /** @return ReportDefinition */
    private function salaryPayments(): array
    {
        $query = $this->period($this->employeeQuery('employee_payments'), 'employee_payments.payment_date');
        $summary = (clone $query)->selectRaw("COALESCE(SUM(CASE WHEN payment_type = 'payroll' THEN amount ELSE 0 END),0) as salaries, COALESCE(SUM(CASE WHEN payment_type = 'advance' THEN amount ELSE 0 END),0) as advances")->first();

        return $this->definition($query->select('employee_payments.id', 'employees.first_name', 'employees.last_name', 'payment_date', 'reference_number', 'payment_method', 'amount')
            ->selectRaw("CASE WHEN payment_type = 'payroll' THEN 'راتب' ELSE 'سلفة' END as kind")->orderBy('payment_date')->orderBy('employee_payments.id'),
            ['payment_date' => 'التاريخ', 'first_name' => 'اسم الموظف', 'last_name' => 'العائلة', 'kind' => 'النوع', 'reference_number' => 'المرجع', 'payment_method' => 'الطريقة', 'amount' => 'المبلغ'],
            ['الرواتب المصروفة' => $summary->salaries, 'السلف المصروفة' => $summary->advances]);
    }

    /** @return ReportDefinition */
    private function profit(): array
    {
        ['sales' => $sales, 'cost' => $cost, 'gross' => $gross] = $this->profitFigures();
        $expenses = $this->expenseVouchers()->sum('payments.amount');
        $rows = [
            ['label' => 'إجمالي فواتير البيع (شامل الضريبة والتوصيل)', 'amount' => $sales->gross_sales],
            ['label' => 'مردودات المبيعات', 'amount' => $sales->returns],
            ['label' => 'الخصومات الممنوحة على الفواتير (للعرض؛ مخصومة من الفواتير)', 'amount' => $sales->discount],
            ['label' => 'رسوم التوصيل المحصلة لشركة التوصيل (تُستبعد)', 'amount' => $sales->delivery],
            ['label' => 'ضريبة المبيعات الصافية (تُستبعد)', 'amount' => $sales->tax],
            ['label' => 'صافي الإيرادات دون ضريبة وتوصيل', 'amount' => $sales->revenue],
            ['label' => 'تكلفة البضاعة بعد عكس تكلفة المردود', 'amount' => $cost],
            ['label' => 'مجمل الربح', 'amount' => $gross],
            ['label' => 'المصروفات التشغيلية المسجلة', 'amount' => $expenses],
            ['label' => 'الربح بعد المصروفات وقبل الرواتب', 'amount' => $gross - (float) $expenses],
        ];
        if ($this->user->can('payroll.view')) {
            $salaries = $this->employeeQuery('employee_payments')->where('payment_type', 'payroll')
                ->whereDate('employee_payments.payment_date', '>=', $this->filters['from'])
                ->whereDate('employee_payments.payment_date', '<=', $this->filters['to'])->sum('amount');
            $rows[] = ['label' => 'رواتب مصروفة خلال الفترة (دون السلف)', 'amount' => $salaries];
            $rows[] = ['label' => 'صافي تقديري بعد الرواتب المصروفة', 'amount' => $gross - (float) $expenses - (float) $salaries];
        }
        $query = null;
        foreach ($rows as $index => $row) {
            $part = DB::query()->selectRaw('? as label, CAST(? AS DECIMAL(18,2)) as amount, ? as row_index', [$row['label'], $row['amount'], $index]);
            $query = $query ? $query->unionAll($part) : $part;
        }

        return $this->definition(DB::query()->fromSub($query, 'profit')->orderBy('row_index'), ['label' => 'البند', 'amount' => 'القيمة'], [], [
            ...$this->costNotes(),
            'تقرير إداري تقديري؛ لا يعتبر شراء المخزون مصروفاً فورياً.',
            'رسوم التوصيل تحصّلها شركة التوصيل ولا تدخل في الإيراد أو الربح؛ الضريبة أمانة مستحقة ولا تُعدّ إيراداً.',
            'الرواتب هنا على أساس الصرف، وليست تسوية استحقاق محاسبية. السلف وسداد الموردين ليست مصروفات تشغيلية. لا تسجّل الراتب نفسه مرة ثانية كمصروف عام.',
            'التكاليف التاريخية الناقصة أو المصروفات غير المسجلة تؤثر على الدقة. لا يُحسب هذا التقرير من المقبوضات بدلاً من المبيعات.',
        ]);
    }

    /**
     * Headline figures of the report center for the chosen period and branch. A figure the user
     * may not see is null.
     *
     * @param  array<string, mixed>  $filters
     * @return array{sales: ?float, purchases: ?float, profit: ?float}
     */
    public function overview(array $filters): array
    {
        Gate::forUser($this->user)->authorize('reports.analytics');
        $this->filters = Validator::make($filters, [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ], [], self::DATE_ATTRIBUTES)->validate() + ['source' => '', 'sale_kind' => '', 'cost_method' => 'recorded'];

        return [
            'sales' => $this->user->can('reports.sales')
                ? (float) $this->orders()->sum(DB::raw("CASE WHEN orders.type = 'return' THEN -ABS(orders.total) ELSE orders.total END"))
                : null,
            'purchases' => $this->user->can('reports.purchases')
                ? (float) $this->purchases()['summary']['صافي المشتريات']
                : null,
            'profit' => $this->user->can('reports.profit') ? $this->profitFigures()['gross'] : null,
        ];
    }

    /**
     * Sales totals, cost of goods sold and gross profit shared by the profit report and the overview.
     *
     * @return array{sales: \stdClass, cost: float, gross: float}
     */
    private function profitFigures(): array
    {
        $orders = $this->orders();
        $sales = (clone $orders)->selectRaw('COALESCE(SUM('.self::ORDER_REVENUE_SQL.'),0) as revenue')
            ->selectRaw("COALESCE(SUM(CASE WHEN type != 'return' THEN ABS(total) ELSE 0 END),0) as gross_sales, COALESCE(SUM(CASE WHEN type = 'return' THEN ABS(total) ELSE 0 END),0) as returns")
            ->selectRaw("COALESCE(SUM(CASE WHEN type = 'return' THEN -ABS(tax_amount) ELSE tax_amount END),0) as tax, COALESCE(SUM(CASE WHEN type = 'return' THEN -ABS(delivery_fee) ELSE delivery_fee END),0) as delivery")
            ->selectRaw("COALESCE(SUM(CASE WHEN type != 'return' THEN discount ELSE 0 END),0) as discount, COALESCE(SUM(CASE WHEN type != 'return' THEN total_cost ELSE 0 END),0) as cost")->first();
        $returnCost = (clone $orders)->where('orders.type', 'return')->join('order_items', 'order_items.order_id', '=', 'orders.id')->where('order_items.tenant_id', $this->tenantId)->sum(DB::raw('ABS(order_items.total_cost)'));
        $cost = ($this->filters['cost_method'] ?? 'recorded') === 'recorded'
            ? (float) $sales->cost - (float) $returnCost
            : (float) DB::query()->fromSub($this->itemCosts(), 'cost_lines')->sum('signed_cost');

        return ['sales' => $sales, 'cost' => $cost, 'gross' => (float) $sales->revenue - $cost];
    }

    /** @return ReportDefinition */
    private function shifts(): array
    {
        $shiftIds = $this->period($this->branch($this->table('shifts'), 'shifts.branch_id'), 'shifts.opened_at')->select('shifts.id');
        $orders = $this->branch($this->table('orders'), 'orders.branch_id')
            ->where('orders.status', 'completed')
            ->whereIn('orders.shift_id', clone $shiftIds)
            ->whereIn('orders.type', ['pos', 'wholesale', 'online', 'return'])
            ->when(! empty($this->filters['source']), fn (Builder $query): Builder => $this->sourceFilter($query))
            ->when(! empty($this->filters['sale_kind']), fn (Builder $query): Builder => $query->where('orders.sale_kind', $this->filters['sale_kind']))
            ->select('orders.shift_id')
            ->selectRaw("SUM(CASE WHEN orders.type != 'return' THEN 1 ELSE 0 END) as invoices")
            ->selectRaw("SUM(CASE WHEN orders.type != 'return' THEN ABS(orders.total) ELSE 0 END) as sales")
            ->selectRaw("SUM(CASE WHEN orders.type = 'return' THEN ABS(orders.total) ELSE 0 END) as returns")
            ->selectRaw("SUM(CASE WHEN orders.type = 'return' THEN -ABS(orders.total) ELSE orders.total END) as net")
            ->selectRaw('SUM('.self::ORDER_REVENUE_SQL.') as revenue')
            ->selectRaw("SUM(CASE WHEN orders.type = 'return' THEN -ABS(orders.total_cost) ELSE orders.total_cost END) as cost")
            ->groupBy('orders.shift_id');

        $expenses = $this->branch($this->table('payments'), 'payments.branch_id')
            ->where('payments.type', 'payment')
            ->whereIn('payments.shift_id', clone $shiftIds)
            ->whereNull('payments.party_id')
            ->whereNull('payments.order_id')
            ->whereNull('payments.purchase_id')
            ->whereNull('payments.purchase_return_id')
            ->select('payments.shift_id')
            ->selectRaw('SUM(payments.amount) as expenses')
            ->groupBy('payments.shift_id');

        $query = $this->period($this->branch($this->table('shifts'), 'shifts.branch_id'), 'shifts.opened_at')
            ->join('branches', function ($join): void {
                $join->on('branches.id', '=', 'shifts.branch_id')->where('branches.tenant_id', $this->tenantId);
            })
            ->leftJoin('users as shift_user', 'shift_user.id', '=', 'shifts.opened_by')
            ->leftJoinSub($orders, 'shift_orders', 'shift_orders.shift_id', '=', 'shifts.id')
            ->leftJoinSub($expenses, 'shift_expenses', 'shift_expenses.shift_id', '=', 'shifts.id')
            ->select('shifts.id', 'shifts.opened_at', 'shifts.closed_at', 'shifts.status', 'branches.name as branch_name', 'shift_user.name as cashier_name', 'shifts.opening_cash', 'shifts.expected_cash', 'shifts.actual_cash', 'shifts.difference')
            ->selectRaw('COALESCE(shift_orders.invoices, 0) as invoices')
            ->selectRaw('COALESCE(shift_orders.sales, 0) as sales')
            ->selectRaw('COALESCE(shift_orders.returns, 0) as returns')
            ->selectRaw('COALESCE(shift_orders.net, 0) as net')
            ->selectRaw('COALESCE(shift_orders.cost, 0) as cost')
            ->selectRaw('COALESCE(shift_orders.revenue, 0) - COALESCE(shift_orders.cost, 0) as gross_profit')
            ->selectRaw('COALESCE(shift_expenses.expenses, 0) as expenses')
            ->selectRaw('COALESCE(shift_orders.revenue, 0) - COALESCE(shift_orders.cost, 0) - COALESCE(shift_expenses.expenses, 0) as net_profit');

        $totals = DB::query()->fromSub(clone $query, 'shift_totals')
            ->selectRaw('COALESCE(SUM(sales), 0) as sales, COALESCE(SUM(returns), 0) as returns, COALESCE(SUM(net), 0) as net, COALESCE(SUM(gross_profit), 0) as gross_profit, COALESCE(SUM(expenses), 0) as expenses, COALESCE(SUM(net_profit), 0) as net_profit')
            ->first();

        return $this->definition($query->orderByDesc('shifts.opened_at')->orderByDesc('shifts.id'), [
            'id' => 'رقم الشيفت', 'opened_at' => 'وقت الفتح', 'closed_at' => 'وقت الإغلاق', 'branch_name' => 'الفرع', 'cashier_name' => 'الكاشير', 'status' => 'الحالة', 'invoices' => 'فواتير البيع', 'sales' => 'المبيعات', 'returns' => 'المردودات', 'net' => 'صافي المبيعات', 'cost' => 'التكلفة', 'gross_profit' => 'مجمل الربح', 'expenses' => 'مصروفات الشيفت', 'net_profit' => 'الربح بعد المصروفات', 'opening_cash' => 'افتتاحي الصندوق', 'expected_cash' => 'النقد المتوقع', 'actual_cash' => 'النقد الفعلي', 'difference' => 'فرق الصندوق',
        ], [
            'إجمالي المبيعات' => $totals->sales, 'المردودات' => $totals->returns, 'صافي المبيعات' => $totals->net, 'مجمل الربح' => $totals->gross_profit, 'مصروفات الشيفت' => $totals->expenses, 'الربح بعد المصروفات' => $totals->net_profit,
        ], [
            'الفترة تُحدَّد بوقت فتح الشيفت، وتُحتسب كل فواتير الشيفت ومصروفاته حتى لو تجاوزت منتصف الليل. مجمل الربح دون الضريبة ورسوم التوصيل.',
            'يعتمد التقرير على الفواتير المكتملة المرتبطة بالشيفت. تقرير اليوم متاح أيضاً من تقريري «ملخص المبيعات يوم بيوم» و«الأرباح والمصروفات» باختيار زر اليوم.',
            'التكلفة هي تكلفة البيع المحفوظة وقت الفاتورة. مصروفات الشيفت تشمل سندات الصرف التشغيلية غير المرتبطة بطرف أو فاتورة، ولا تشمل الرواتب أو سداد الموردين.',
        ]);
    }

    /** @return ReportDefinition */
    private function purchases(): array
    {
        $purchases = $this->period($this->branch($this->table('purchases'), 'purchases.branch_id'), DB::raw(self::PURCHASE_DATE_SQL))
            ->leftJoin('parties', function ($join): void {
                $join->on('parties.id', '=', 'purchases.supplier_id')->where('parties.tenant_id', $this->tenantId);
            })
            ->selectRaw('purchases.id, '.self::PURCHASE_DATE_SQL." as event_date, reference_number as reference, parties.name as name, 'شراء' as kind, total as amount, paid_amount, total - paid_amount as remaining");
        $returns = $this->period($this->branch($this->table('purchase_returns'), 'purchase_returns.branch_id'), 'purchase_returns.created_at')
            ->leftJoin('parties', function ($join): void {
                $join->on('parties.id', '=', 'purchase_returns.supplier_id')->where('parties.tenant_id', $this->tenantId);
            })
            ->selectRaw("purchase_returns.id, purchase_returns.created_at as event_date, reference_number as reference, parties.name as name, 'مردود شراء' as kind, -ABS(total) as amount, -ABS(paid_amount) as paid_amount, -ABS(total) + ABS(paid_amount) as remaining");
        $query = DB::query()->fromSub($purchases->unionAll($returns), 'purchase_report');
        $sum = (float) (clone $query)->sum('amount');

        return $this->definition($query->orderBy('event_date')->orderBy('kind')->orderBy('id'), ['event_date' => 'التاريخ', 'reference' => 'المرجع', 'name' => 'المورد', 'kind' => 'النوع', 'amount' => 'القيمة', 'paid_amount' => 'المدفوع بالفاتورة', 'remaining' => 'المتبقي بالفاتورة'], ['صافي المشتريات' => $sum], ['السندات المستقلة في كشف المورد؛ المردود يخفض صافي المشتريات ولا يُفترض أنه قُبض نقداً.']);
    }

    private function movementBase(): Builder
    {
        $query = $this->period($this->branch($this->table('stock_movements'), 'stock_movements.branch_id'), 'stock_movements.created_at')
            ->join('products', 'products.id', '=', 'stock_movements.product_id')->where('products.tenant_id', $this->tenantId)
            ->join('branches', 'branches.id', '=', 'stock_movements.branch_id')->where('branches.tenant_id', $this->tenantId);
        $this->productFilters($query, 'products.id');

        return $query;
    }

    /**
     * Item movement card: a carried-forward balance row per item, then every stock movement of the period
     * with its incoming and outgoing quantity, the running balance, the document's price, total and party.
     *
     * @return ReportDefinition
     */
    private function movements(): array
    {
        $from = $this->filters['from'].' 00:00:00';
        $base = $this->movementBase();
        $sums = (clone $base)->selectRaw('COALESCE(SUM(CASE WHEN quantity > 0 THEN quantity ELSE 0 END),0) as incoming, COALESCE(SUM(CASE WHEN quantity < 0 THEN -quantity ELSE 0 END),0) as outgoing')->first();

        $movementRows = $base
            ->leftJoin('orders as movement_order', fn (JoinClause $join) => $join->on('movement_order.id', '=', 'stock_movements.source_id')
                ->whereIn('stock_movements.source_type', ['order', 'sales_return'])->where('movement_order.tenant_id', $this->tenantId))
            ->leftJoin('purchases as movement_purchase', fn (JoinClause $join) => $join->on('movement_purchase.id', '=', 'stock_movements.source_id')
                ->where('stock_movements.source_type', 'purchase')->where('movement_purchase.tenant_id', $this->tenantId))
            ->leftJoin('purchase_returns as movement_purchase_return', fn (JoinClause $join) => $join->on('movement_purchase_return.id', '=', 'stock_movements.source_id')
                ->where('stock_movements.source_type', 'purchase_return')->where('movement_purchase_return.tenant_id', $this->tenantId))
            ->leftJoin('parties as movement_party', fn (JoinClause $join) => $join->whereRaw('movement_party.id = COALESCE(movement_order.customer_id, movement_purchase.supplier_id, movement_purchase_return.supplier_id)')
                ->where('movement_party.tenant_id', $this->tenantId))
            ->select('stock_movements.id as movement_id', 'stock_movements.product_id', 'stock_movements.created_at as event_date', 'stock_movements.source_type', 'stock_movements.source_reference',
                'products.product_number', 'products.name', 'branches.name as branch_name', 'stock_movements.quantity', 'stock_movements.quantity_before', 'stock_movements.quantity_after')
            ->selectRaw('1 as row_order')
            ->selectRaw("COALESCE(movement_party.name, NULLIF(movement_order.customer_name, ''), CASE WHEN movement_order.id IS NOT NULL THEN 'زبون نقدي' END) as party_name")
            ->selectRaw("CASE WHEN movement_order.id IS NOT NULL THEN movement_order.id WHEN movement_purchase.id IS NOT NULL THEN movement_purchase.id END as invoice_id, CASE WHEN movement_order.id IS NOT NULL THEN movement_order.type WHEN movement_purchase.id IS NOT NULL THEN 'purchase' END as invoice_type")
            ->selectRaw('CASE stock_movements.source_type
                WHEN \'order\' THEN (SELECT SUM(ABS(order_items.total_price)) / NULLIF(SUM(ABS(order_items.quantity)), 0) FROM order_items WHERE order_items.order_id = stock_movements.source_id AND order_items.product_id = stock_movements.product_id)
                WHEN \'sales_return\' THEN (SELECT SUM(ABS(order_items.total_price)) / NULLIF(SUM(ABS(order_items.quantity)), 0) FROM order_items WHERE order_items.order_id = stock_movements.source_id AND order_items.product_id = stock_movements.product_id)
                WHEN \'purchase\' THEN (SELECT SUM(purchase_items.subtotal) / NULLIF(SUM(purchase_items.quantity), 0) FROM purchase_items WHERE purchase_items.purchase_id = stock_movements.source_id AND purchase_items.product_id = stock_movements.product_id)
                WHEN \'purchase_return\' THEN (SELECT SUM(purchase_return_items.subtotal) / NULLIF(SUM(purchase_return_items.quantity), 0) FROM purchase_return_items WHERE purchase_return_items.purchase_return_id = stock_movements.source_id AND purchase_return_items.product_id = stock_movements.product_id)
                WHEN \'stock_in\' THEN (SELECT SUM(stock_voucher_items.quantity * stock_voucher_items.unit_cost) / NULLIF(SUM(stock_voucher_items.quantity), 0) FROM stock_voucher_items WHERE stock_voucher_items.stock_voucher_id = stock_movements.source_id AND stock_voucher_items.product_id = stock_movements.product_id)
                WHEN \'stock_out\' THEN (SELECT SUM(stock_voucher_items.quantity * stock_voucher_items.unit_cost) / NULLIF(SUM(stock_voucher_items.quantity), 0) FROM stock_voucher_items WHERE stock_voucher_items.stock_voucher_id = stock_movements.source_id AND stock_voucher_items.product_id = stock_movements.product_id)
            END as unit_price');

        // Stock of each branch item when the period starts: what its first movement since then found, or its stock now when it has not moved since.
        $branchOpenings = $this->branch($this->table('branch_products'), 'branch_products.branch_id')
            ->select('branch_products.product_id')
            ->selectRaw('COALESCE((SELECT first_movement.quantity_before FROM stock_movements as first_movement WHERE first_movement.branch_product_id = branch_products.id AND first_movement.created_at >= ? ORDER BY first_movement.created_at, first_movement.id LIMIT 1), branch_products.stock_quantity) as opening_quantity', [$from]);
        $openingRows = DB::query()->fromSub($branchOpenings, 'branch_openings')
            ->join('products', 'products.id', '=', 'branch_openings.product_id')->where('products.tenant_id', $this->tenantId)->whereNull('products.deleted_at')
            ->when(empty($this->filters['product_id']), fn (Builder $query): Builder => $query->whereIn('products.id', (clone $this->movementBase())->select('stock_movements.product_id')))
            ->groupBy('branch_openings.product_id', 'products.product_number', 'products.name')
            ->selectRaw('NULL as movement_id')->addSelect('branch_openings.product_id')->selectRaw('? as event_date', [$from])
            ->selectRaw("'carried_forward' as source_type, NULL as source_reference")->addSelect('products.product_number', 'products.name')
            ->selectRaw('NULL as branch_name, SUM(branch_openings.opening_quantity) as quantity, NULL as quantity_before, NULL as quantity_after, 0 as row_order, NULL as party_name, NULL as invoice_id, NULL as invoice_type, NULL as unit_price');
        $this->productFilters($openingRows, 'products.id');
        $opening = ! empty($this->filters['product_id']) ? (float) DB::query()->fromSub(clone $openingRows, 'opening_rows')->sum('quantity') : null;

        $card = DB::query()->fromSub((clone $openingRows)->unionAll($movementRows), 'item_card')
            ->select('item_card.*')
            ->selectRaw('CASE WHEN row_order = 1 AND quantity > 0 THEN quantity WHEN row_order = 1 THEN 0 END as incoming, CASE WHEN row_order = 1 AND quantity < 0 THEN -quantity WHEN row_order = 1 THEN 0 END as outgoing')
            ->selectRaw('CASE WHEN unit_price IS NULL THEN NULL ELSE ROUND(unit_price * ABS(quantity), 2) END as amount')
            ->selectRaw('SUM(quantity) OVER (PARTITION BY product_id ORDER BY event_date, row_order, movement_id ROWS UNBOUNDED PRECEDING) as stock_balance');
        $query = DB::query()->fromSub($card, 'item_movements')
            ->orderBy('name')->orderBy('product_id')->orderBy('event_date')->orderBy('row_order')->orderBy('movement_id');

        $summary = ['إجمالي الوارد' => $sums->incoming, 'إجمالي الصادر' => $sums->outgoing];
        if ($opening !== null) {
            $summary = ['رصيد أول المدة' => $opening] + $summary + ['رصيد آخر المدة' => $opening + (float) $sums->incoming - (float) $sums->outgoing];
        }

        return $this->definition($query,
            ['event_date' => 'التاريخ', 'source_type' => 'نوع المستند', 'source_reference' => 'رقم المستند', 'product_number' => 'رقم الصنف', 'name' => 'الصنف', 'branch_name' => 'الفرع', 'incoming' => 'داخل', 'outgoing' => 'خارج', 'stock_balance' => 'الرصيد', 'unit_price' => 'السعر', 'amount' => 'المجموع', 'party_name' => 'الزبون / المورد'],
            $summary,
            ['أول سطر لكل صنف هو الرصيد المدوّر في بداية الفترة، ثم كل حركة بالداخل والخارج والرصيد بعدها عبر الفروع المختارة. الخارج يشمل التحويلات والتصحيحات وليس المبيعات فقط.', 'السعر هو سعر الصنف في المستند (البيع أو التكلفة) قبل خصم الفاتورة العام والضريبة.']);
    }

    /** @return ReportDefinition */
    private function movementSummary(): array
    {
        $query = $this->movementBase()->select('products.id', 'products.product_number', 'products.name', 'branches.name as branch_name', 'stock_movements.branch_id')
            ->selectRaw('SUM(CASE WHEN quantity > 0 THEN quantity ELSE 0 END) as incoming, SUM(CASE WHEN quantity < 0 THEN -quantity ELSE 0 END) as outgoing, SUM(quantity) as net_quantity, COUNT(*) as movements')
            ->groupBy('products.id', 'products.product_number', 'products.name', 'branches.name', 'stock_movements.branch_id')->orderBy('products.name')->orderBy('stock_movements.branch_id');

        return $this->definition($query, ['product_number' => 'رقم الصنف', 'name' => 'الصنف', 'branch_name' => 'الفرع', 'incoming' => 'الوارد', 'outgoing' => 'الصادر', 'net_quantity' => 'صافي الحركة', 'movements' => 'عدد الحركات'], [], ['ملخص الحركات المسجلة خلال الفترة فقط. اعرض حركة الصنف لمعرفة الرصيد قبل وبعد كل مستند.']);
    }

    /** @return ReportDefinition */
    private function inventory(): array
    {
        $query = $this->branch($this->table('branch_products'), 'branch_products.branch_id')
            ->join('products', 'products.id', '=', 'branch_products.product_id')->where('products.tenant_id', $this->tenantId)
            ->join('branches', 'branches.id', '=', 'branch_products.branch_id')->where('branches.tenant_id', $this->tenantId);
        $this->productFilters($query, 'products.id');
        match ($this->filters['stock_filter']) {
            'low' => $query->whereColumn('stock_quantity', '<=', 'alert_quantity'),
            'zero' => $query->where('stock_quantity', 0), 'negative' => $query->where('stock_quantity', '<', 0), default => null,
        };
        $sum = (float) (clone $query)->sum(DB::raw('branch_products.stock_quantity * products.cost_price'));

        return $this->definition($query->select('branch_products.id', 'products.product_number', 'products.name', 'branches.name as branch_name', 'stock_quantity', 'alert_quantity', 'products.cost_price', 'retail_price')->selectRaw('stock_quantity * products.cost_price as valuation')->orderBy('stock_quantity')->orderBy('branch_products.id'),
            ['product_number' => 'رقم الصنف', 'name' => 'الصنف', 'branch_name' => 'الفرع', 'stock_quantity' => 'الرصيد الحالي', 'alert_quantity' => 'حد التنبيه', 'cost_price' => 'التكلفة الحالية', 'retail_price' => 'سعر البيع', 'valuation' => 'قيمة المخزون'], ['قيمة المخزون الحالي' => $sum], ['هذا رصيد حالي وتقييم بالتكلفة الحالية، وليس تقييم مخزون تاريخياً في نهاية الفترة. استخدم حركة الصنف للأرصدة التاريخية.']);
    }

    /**
     * Stock that did not sell during the period, with the last sale ever recorded for it, so idle
     * capital can be cleared with offers or returned to the supplier.
     *
     * @return ReportDefinition
     */
    private function stagnant(): array
    {
        $sales = fn (Builder $query): Builder => $query->from('stock_movements as sold')
            ->whereColumn('sold.branch_product_id', 'branch_products.id')
            ->where('sold.source_type', 'order')->where('sold.quantity', '<', 0);
        $query = $this->branch($this->table('branch_products'), 'branch_products.branch_id')
            ->join('products', 'products.id', '=', 'branch_products.product_id')->where('products.tenant_id', $this->tenantId)->whereNull('products.deleted_at')
            ->join('branches', 'branches.id', '=', 'branch_products.branch_id')->where('branches.tenant_id', $this->tenantId)
            ->where('branch_products.stock_quantity', '>', 0)
            ->whereNotExists(fn (Builder $sold): Builder => $this->period($sales($sold)->selectRaw('1'), 'sold.created_at'));
        $this->productFilters($query, 'products.id');
        $totals = (clone $query)->selectRaw('COUNT(*) as items, COALESCE(SUM(branch_products.stock_quantity * products.cost_price), 0) as valuation')->first();

        return $this->definition($query->select('branch_products.id', 'products.product_number', 'products.name', 'branches.name as branch_name', 'branch_products.stock_quantity', 'products.cost_price')
            ->selectRaw('branch_products.stock_quantity * products.cost_price as valuation')
            ->selectSub(fn (Builder $last): Builder => $sales($last)->selectRaw('MAX(sold.created_at)'), 'last_sale_at')
            ->orderByDesc('valuation')->orderBy('branch_products.id'),
            ['product_number' => 'رقم الصنف', 'name' => 'الصنف', 'branch_name' => 'الفرع', 'stock_quantity' => 'الرصيد الحالي', 'cost_price' => 'التكلفة الحالية', 'valuation' => 'قيمة المخزون الراكد', 'last_sale_at' => 'آخر بيع'],
            ['عدد الأصناف الراكدة' => (int) $totals->items, 'قيمة المخزون الراكد' => (float) $totals->valuation],
            ['أصناف لها رصيد في الفرع ولم يُبع منها شيء خلال الفترة المختارة، مرتبة من الأعلى قيمة. «آخر بيع» فارغ يعني أن الصنف لم يُبع أبداً في هذا الفرع.']);
    }

    /**
     * Purchased batches whose expiry date falls on or before the end of the period while the branch
     * still holds the product. The stock is the product's whole branch balance, not the batch alone.
     *
     * @return ReportDefinition
     */
    private function expiring(): array
    {
        $today = Carbon::today()->toDateString();
        $query = $this->branch(DB::table('purchase_items'), 'purchases.branch_id')
            ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')->where('purchases.tenant_id', $this->tenantId)->whereNull('purchases.deleted_at')
            ->join('products', 'products.id', '=', 'purchase_items.product_id')->where('products.tenant_id', $this->tenantId)->whereNull('products.deleted_at')
            ->join('branches', 'branches.id', '=', 'purchases.branch_id')
            ->join('branch_products', fn ($join) => $join->on('branch_products.branch_id', '=', 'purchases.branch_id')->on('branch_products.product_id', '=', 'purchase_items.product_id'))
            ->where('branch_products.tenant_id', $this->tenantId)->where('branch_products.stock_quantity', '>', 0)
            ->whereNotNull('purchase_items.expiry_date')->whereDate('purchase_items.expiry_date', '<=', $this->filters['to']);
        $this->productFilters($query, 'products.id');
        $expired = (clone $query)->whereDate('purchase_items.expiry_date', '<', $today)->count();
        $total = (clone $query)->count();

        return $this->definition($query->select('purchase_items.id', 'products.product_number', 'products.name', 'branches.name as branch_name', 'purchase_items.expiry_date', 'purchases.reference_number as reference')
            ->selectRaw("CASE WHEN purchase_items.expiry_date < ? THEN 'منتهية' ELSE 'تنتهي قريباً' END as expiry_status", [$today])
            ->selectRaw('purchase_items.quantity as quantity, branch_products.stock_quantity as stock_quantity')
            ->orderBy('purchase_items.expiry_date')->orderBy('purchase_items.id'),
            ['product_number' => 'رقم الصنف', 'name' => 'الصنف', 'branch_name' => 'الفرع', 'expiry_date' => 'تاريخ الصلاحية', 'expiry_status' => 'الحالة', 'quantity' => 'الكمية المشتراة', 'stock_quantity' => 'رصيد الصنف الحالي', 'reference' => 'فاتورة الشراء'],
            ['دفعات منتهية' => $expired, 'دفعات تنتهي حتى تاريخ النهاية' => $total - $expired],
            ['يعرض دفعات الشراء التي لها تاريخ صلاحية حتى «تاريخ النهاية»، بما فيها المنتهية، ما دام للصنف رصيد في الفرع. الرصيد هو رصيد الصنف كله في الفرع وليس الدفعة وحدها؛ تأكد على الرف.']);
    }

    /** @return ReportDefinition */
    private function cashflow(): array
    {
        $query = $this->cashEvents();
        $sums = (clone $query)->selectRaw("COALESCE(SUM(CASE WHEN voucher_type = 'receipt' THEN amount ELSE 0 END),0) as incoming, COALESCE(SUM(CASE WHEN voucher_type = 'payment' THEN amount ELSE 0 END),0) as outgoing")
            ->selectRaw("COALESCE(SUM(CASE WHEN payment_method = 'cash' THEN (CASE WHEN voucher_type = 'receipt' THEN amount ELSE -amount END) ELSE 0 END),0) as net_cash")->first();

        return $this->definition($query->select('event_date', 'reference', 'party_name', 'source_label', 'payment_method', 'notes', 'source_order', 'row_id')
            ->selectRaw("CASE WHEN voucher_type = 'receipt' THEN 'قبض' ELSE 'صرف' END as kind, CASE WHEN voucher_type = 'receipt' THEN amount ELSE -amount END as amount")
            ->orderBy('event_date')->orderBy('source_order')->orderBy('row_id'),
            ['event_date' => 'التاريخ', 'reference' => 'السند / الفاتورة', 'kind' => 'النوع', 'source_label' => 'المصدر', 'party_name' => 'الطرف', 'payment_method' => 'الطريقة', 'notes' => 'البيان', 'amount' => 'الحركة'],
            ['المقبوضات' => $sums->incoming, 'المدفوعات' => $sums->outgoing, 'صافي الحركة' => (float) $sums->incoming - (float) $sums->outgoing, 'صافي النقد' => $sums->net_cash],
            ['يشمل سندات القبض والصرف وتحصيل فواتير نقطة البيع للزبون النقدي (لم تعد تُنشئ سند قبض)، دون رسوم التوصيل التي تحصّلها شركة التوصيل.', 'ليس رصيد الصندوق أو الربح. دفعات الموظفين لها تقرير مستقل؛ مدفوع فواتير الشراء القديمة غير الموثق بسند لا يظهر هنا.']);
    }

    /**
     * Money that entered or left the business in the period: vouchers plus walk-in POS collections.
     * Vouchers that belong to a walk-in POS invoice are skipped because the invoice itself carries the collection.
     */
    private function cashEvents(): Builder
    {
        $payments = $this->period($this->branch($this->table('payments'), 'payments.branch_id'), 'payments.payment_date')
            ->leftJoin('orders as linked_order', function ($join): void {
                $join->on('linked_order.id', '=', 'payments.order_id')->where('linked_order.tenant_id', $this->tenantId)->whereNull('linked_order.deleted_at');
            })
            ->leftJoin('parties', function ($join): void {
                $join->on('parties.id', '=', 'payments.party_id')->where('parties.tenant_id', $this->tenantId);
            })
            ->where(fn (Builder $q): Builder => $q->whereNull('linked_order.id')->orWhere('linked_order.type', '!=', 'pos')->orWhereNotNull('linked_order.customer_id'))
            ->selectRaw("payments.branch_id, payments.payment_date as event_date, payments.voucher_number as reference, payments.type as voucher_type, payments.payment_method, COALESCE(parties.name, '') as party_name, payments.party_id, payments.notes, ABS(payments.amount) as amount")
            ->selectRaw("CASE WHEN payments.party_id IS NULL AND payments.type = 'payment' AND payments.order_id IS NULL AND payments.purchase_id IS NULL AND payments.purchase_return_id IS NULL THEN 'مصروف' WHEN payments.type = 'receipt' THEN 'سند قبض' ELSE 'سند صرف' END as source_label")
            ->selectRaw('payments.id as row_id, 1 as source_order');
        $walkIn = $this->period($this->branch($this->table('orders'), 'orders.branch_id'), 'orders.created_at')
            ->where('orders.status', 'completed')->where('orders.type', 'pos')->whereNull('orders.customer_id')
            ->whereRaw('('.self::WALK_IN_COLLECTION_SQL.') > 0')
            ->selectRaw("orders.branch_id, orders.created_at as event_date, orders.invoice_number as reference, 'receipt' as voucher_type, COALESCE(orders.payment_method, 'cash') as payment_method, COALESCE(NULLIF(orders.customer_name, ''), 'زبون نقدي') as party_name, NULL as party_id, orders.notes")
            ->selectRaw('('.self::WALK_IN_COLLECTION_SQL.") as amount, 'تحصيل فاتورة نقطة بيع' as source_label, orders.id as row_id, 2 as source_order");
        $search = trim($this->filters['search'] ?? '');

        return DB::query()->fromSub($payments->unionAll($walkIn), 'cash_events')
            ->when(! empty($this->filters['voucher_type']), fn (Builder $q): Builder => $q->where('voucher_type', $this->filters['voucher_type']))
            ->when(! empty($this->filters['payment_method']), fn (Builder $q): Builder => $q->where('payment_method', $this->filters['payment_method']))
            ->when(! empty($this->filters['party_id']), fn (Builder $q): Builder => $q->where('party_id', $this->filters['party_id']))
            ->when($search !== '', fn (Builder $q): Builder => $q->where(fn (Builder $q): Builder => $q->where('reference', 'like', '%'.$search.'%')->orWhere('notes', 'like', '%'.$search.'%')->orWhere('party_name', 'like', '%'.$search.'%')));
    }

    /** @return ReportDefinition */
    private function dailyCash(): array
    {
        $signed = "CASE WHEN voucher_type = 'receipt' THEN amount ELSE -amount END";
        $query = $this->cashEvents()->selectRaw('DATE(event_date) as day')
            ->selectRaw("SUM(CASE WHEN payment_method = 'cash' AND voucher_type = 'receipt' THEN amount ELSE 0 END) as cash_in")
            ->selectRaw("SUM(CASE WHEN payment_method = 'cash' AND voucher_type = 'payment' THEN amount ELSE 0 END) as cash_out")
            ->selectRaw("SUM(CASE WHEN payment_method = 'cash' THEN $signed ELSE 0 END) as net_cash")
            ->selectRaw("SUM(CASE WHEN payment_method = 'card' THEN $signed ELSE 0 END) as card_in")
            ->selectRaw("SUM(CASE WHEN payment_method = 'bank_transfer' THEN $signed ELSE 0 END) as transfer_in")
            ->selectRaw("SUM(CASE WHEN payment_method IN ('cheque', 'check') THEN $signed ELSE 0 END) as cheque_in")
            ->selectRaw("SUM(CASE WHEN voucher_type = 'receipt' THEN amount ELSE 0 END) as total_in")
            ->selectRaw("SUM(CASE WHEN voucher_type = 'payment' THEN amount ELSE 0 END) as total_out")
            ->selectRaw("SUM($signed) as net_total")
            ->groupByRaw('DATE(event_date)')->orderBy('day');
        $totals = DB::query()->fromSub(clone $query, 'daily_cash')
            ->selectRaw('COALESCE(SUM(cash_in),0) as cash_in, COALESCE(SUM(cash_out),0) as cash_out, COALESCE(SUM(net_cash),0) as net_cash, COALESCE(SUM(card_in),0) as card_in, COALESCE(SUM(transfer_in),0) as transfer_in, COALESCE(SUM(cheque_in),0) as cheque_in, COALESCE(SUM(net_total),0) as net_total')->first();

        return $this->definition($query,
            ['day' => 'اليوم', 'cash_in' => 'مقبوضات نقدية', 'cash_out' => 'مدفوعات نقدية', 'net_cash' => 'صافي النقد', 'card_in' => 'صافي البطاقة', 'transfer_in' => 'صافي التحويل', 'cheque_in' => 'صافي الشيكات', 'total_in' => 'إجمالي المقبوض', 'total_out' => 'إجمالي المدفوع', 'net_total' => 'صافي الحركة'],
            ['مقبوضات نقدية' => $totals->cash_in, 'مدفوعات نقدية' => $totals->cash_out, 'صافي النقد' => $totals->net_cash, 'صافي البطاقة' => $totals->card_in, 'صافي التحويل' => $totals->transfer_in, 'صافي الشيكات' => $totals->cheque_in, 'صافي الحركة لكل الطرق' => $totals->net_total],
            ['يجمع سندات القبض والصرف وتحصيلات نقطة البيع لكل يوم حسب طريقة الدفع. صافي النقد = المقبوض نقداً − المدفوع نقداً، ولا يشمل رصيد افتتاح الصندوق.', 'لمطابقة الصندوق مع الجرد الفعلي استخدم تقرير الشيفتات أو شاشة التسوية اليومية.']);
    }

    /**
     * Every document of the period that the daily summary counts: sales and their returns, purchases and
     * their returns, receipt vouchers and payment vouchers, one row each with a positive amount.
     */
    private function dailySummaryDocuments(): Builder
    {
        $partyJoin = fn (string $column): \Closure => function (JoinClause $join) use ($column): void {
            $join->on('parties.id', '=', $column)->where('parties.tenant_id', $this->tenantId);
        };
        $sales = $this->orders()->leftJoin('parties', $partyJoin('orders.customer_id'))
            ->selectRaw("orders.created_at as event_date, orders.invoice_number as reference, CASE WHEN orders.type = 'return' THEN 'sales_return' ELSE 'sale' END as kind_code, CASE WHEN orders.type = 'return' THEN 2 ELSE 1 END as kind_order, COALESCE(parties.name, NULLIF(orders.customer_name, ''), 'زبون نقدي') as party_name, orders.payment_method, ABS(orders.total) as amount, orders.notes, orders.id as invoice_id, orders.type as invoice_type");
        $purchases = $this->period($this->branch($this->table('purchases'), 'purchases.branch_id'), DB::raw(self::PURCHASE_DATE_SQL))
            ->leftJoin('parties', $partyJoin('purchases.supplier_id'))
            ->selectRaw(self::PURCHASE_DATE_SQL." as event_date, purchases.reference_number as reference, 'purchase' as kind_code, 3 as kind_order, COALESCE(parties.name, '') as party_name, NULL as payment_method, ABS(purchases.total) as amount, purchases.notes, purchases.id as invoice_id, 'purchase' as invoice_type");
        $purchaseReturns = $this->period($this->branch($this->table('purchase_returns'), 'purchase_returns.branch_id'), 'purchase_returns.created_at')
            ->leftJoin('parties', $partyJoin('purchase_returns.supplier_id'))
            ->selectRaw("purchase_returns.created_at as event_date, purchase_returns.reference_number as reference, 'purchase_return' as kind_code, 4 as kind_order, COALESCE(parties.name, '') as party_name, NULL as payment_method, ABS(purchase_returns.total) as amount, purchase_returns.notes, NULL as invoice_id, NULL as invoice_type");
        $vouchers = $this->period($this->branch($this->table('payments'), 'payments.branch_id'), 'payments.payment_date')
            ->leftJoin('parties', $partyJoin('payments.party_id'))
            ->selectRaw("payments.payment_date as event_date, payments.voucher_number as reference, CASE WHEN payments.type = 'receipt' THEN 'receipt' ELSE 'payment' END as kind_code, CASE WHEN payments.type = 'receipt' THEN 5 ELSE 6 END as kind_order, COALESCE(parties.name, payments.expense_category, '') as party_name, payments.payment_method, ABS(payments.amount) as amount, payments.notes, NULL as invoice_id, NULL as invoice_type");

        return DB::query()->fromSub($sales->unionAll($purchases)->unionAll($purchaseReturns)->unionAll($vouchers), 'daily_documents');
    }

    /**
     * The day's work at a glance: what was sold and bought, and the receipt and payment vouchers.
     * «إجمالي» shows one line per kind with its count and total; «تفصيلي» lists every document.
     *
     * @return ReportDefinition
     */
    private function dailySummary(): array
    {
        $kindLabel = "CASE kind_code WHEN 'sale' THEN 'مبيعات' WHEN 'sales_return' THEN 'مردود مبيعات' WHEN 'purchase' THEN 'مشتريات' WHEN 'purchase_return' THEN 'مردود مشتريات' WHEN 'receipt' THEN 'سند قبض' ELSE 'سند صرف' END";
        $documents = $this->dailySummaryDocuments();
        $totals = (clone $documents)->select('kind_code')->selectRaw('COALESCE(SUM(amount), 0) as total')->groupBy('kind_code')->pluck('total', 'kind_code')
            ->map(fn ($total): float => (float) $total);
        $total = fn (string $kind): float => $totals[$kind] ?? 0.0;
        $summary = [
            'المبيعات' => $total('sale'), 'مردود المبيعات' => $total('sales_return'), 'صافي المبيعات' => $total('sale') - $total('sales_return'),
            'المشتريات' => $total('purchase'), 'مردود المشتريات' => $total('purchase_return'), 'صافي المشتريات' => $total('purchase') - $total('purchase_return'),
            'سندات القبض' => $total('receipt'), 'سندات الصرف' => $total('payment'), 'صافي السندات' => $total('receipt') - $total('payment'),
        ];
        $notes = ['المبيعات: فواتير البيع المكتملة من نقطة البيع وفواتير المبيعات والمتجر، بالإجمالي شاملاً الضريبة والتوصيل. المشتريات بتاريخ فاتورة الشراء.',
            'السندات: كل سندات القبض والصرف المسجلة في الفترة، ومنها المصروفات وسداد الموردين. تحصيل فواتير الزبون النقدي داخل المبيعات ولا يُعد سند قبض.'];

        if (($this->filters['product_view'] ?? 'summary') === 'detailed') {
            $query = $documents->select('event_date', 'reference', 'party_name', 'payment_method', 'amount', 'notes', 'invoice_id', 'invoice_type', 'kind_order')
                ->selectRaw("{$kindLabel} as kind")
                ->orderBy('kind_order')->orderBy('event_date')->orderBy('reference');

            return $this->definition($query, ['event_date' => 'التاريخ', 'kind' => 'النوع', 'reference' => 'رقم المستند', 'party_name' => 'الطرف / البند', 'payment_method' => 'طريقة الدفع', 'notes' => 'ملاحظات', 'amount' => 'المبلغ'], $summary, $notes);
        }

        $query = $documents->selectRaw("kind_order, {$kindLabel} as kind, COUNT(*) as documents, COALESCE(SUM(amount), 0) as amount, COALESCE(SUM(CASE WHEN payment_method = 'cash' THEN amount ELSE 0 END), 0) as cash_in")
            ->groupBy('kind_order', 'kind_code')->orderBy('kind_order');

        return $this->definition($query, ['kind' => 'البيان', 'documents' => 'عدد المستندات', 'amount' => 'الإجمالي', 'cash_in' => 'منه نقداً'], $summary, $notes);
    }

    private function expenseVouchers(): Builder
    {
        return $this->period($this->branch($this->table('payments'), 'payments.branch_id'), 'payments.payment_date')
            ->where('payments.type', 'payment')->whereNull('payments.party_id')->whereNull('payments.order_id')
            ->whereNull('payments.purchase_id')->whereNull('payments.purchase_return_id')
            // Salaries have their own line in the profit report and advances are loans, not expenses.
            ->whereNull('payments.employee_payment_id');
    }

    /** @return ReportDefinition */
    private function expenses(): array
    {
        $search = trim($this->filters['search'] ?? '');
        $query = $this->expenseVouchers()
            ->when(! empty($this->filters['payment_method']), fn (Builder $q): Builder => $q->where('payments.payment_method', $this->filters['payment_method']))
            ->when($search !== '', fn (Builder $q): Builder => $q->where(fn (Builder $q): Builder => $q->where('payments.notes', 'like', '%'.$search.'%')->orWhere('payments.voucher_number', 'like', '%'.$search.'%')->orWhere('payments.expense_category', 'like', '%'.$search.'%')))
            ->leftJoin('branches', function ($join): void {
                $join->on('branches.id', '=', 'payments.branch_id')->where('branches.tenant_id', $this->tenantId);
            })
            ->leftJoin('users as expense_user', 'expense_user.id', '=', 'payments.created_by');
        $sums = (clone $query)->selectRaw("COALESCE(SUM(payments.amount),0) as total, COALESCE(SUM(CASE WHEN payments.payment_method = 'cash' THEN payments.amount ELSE 0 END),0) as cash, COUNT(*) as vouchers")->first();
        // One total per expense type, largest first, e.g. «دعاية وإعلان».
        $byCategory = (clone $query)->selectRaw("COALESCE(payments.expense_category, 'غير مصنف') as category, SUM(payments.amount) as total")
            ->groupBy('category')->orderByDesc('total')->pluck('total', 'category')
            ->mapWithKeys(fn ($total, $category): array => [$category => (float) $total])->all();

        return $this->definition($query->select('payments.id', 'payments.payment_date', 'payments.voucher_number', DB::raw("COALESCE(payments.expense_category, 'غير مصنف') as expense_category"), 'payments.notes', 'payments.payment_method', 'payments.shift_id', 'payments.amount', 'branches.name as branch_name', 'expense_user.name as user_name')
            ->orderBy('payments.payment_date')->orderBy('payments.id'),
            ['payment_date' => 'التاريخ', 'voucher_number' => 'السند', 'expense_category' => 'نوع المصروف', 'notes' => 'البيان', 'branch_name' => 'الفرع', 'shift_id' => 'الشيفت', 'user_name' => 'المستخدم', 'payment_method' => 'الطريقة', 'amount' => 'المبلغ'],
            ['إجمالي المصروفات' => $sums->total, 'منها نقداً' => $sums->cash, 'عدد السندات' => $sums->vouchers] + $byCategory,
            ['سندات الصرف غير المرتبطة بطرف أو فاتورة أو مردود فقط. سداد الموردين والرواتب والسلف ليست مصروفات تشغيلية ولها تقاريرها.']);
    }

    /** @return ReportDefinition */
    private function aging(): array
    {
        $end = Carbon::parse($this->filters['to'])->addDay();
        $cutoffs = [$end->copy()->subDays(30)->toDateString().' 00:00:00', $end->copy()->subDays(60)->toDateString().' 00:00:00', $end->copy()->subDays(90)->toDateString().' 00:00:00'];
        $events = $this->partyEvents()->where('event_date', '<', $end->toDateString().' 00:00:00')->select('party_id')
            ->selectRaw('SUM(amount) as movement')
            ->selectRaw('SUM(CASE WHEN amount > 0 AND event_date >= ? THEN amount ELSE 0 END) as debit_0', [$cutoffs[0]])
            ->selectRaw('SUM(CASE WHEN amount > 0 AND event_date >= ? AND event_date < ? THEN amount ELSE 0 END) as debit_1', [$cutoffs[1], $cutoffs[0]])
            ->selectRaw('SUM(CASE WHEN amount > 0 AND event_date >= ? AND event_date < ? THEN amount ELSE 0 END) as debit_2', [$cutoffs[2], $cutoffs[1]])
            ->selectRaw('SUM(CASE WHEN amount < 0 AND event_date >= ? THEN -amount ELSE 0 END) as credit_0', [$cutoffs[0]])
            ->selectRaw('SUM(CASE WHEN amount < 0 AND event_date >= ? AND event_date < ? THEN -amount ELSE 0 END) as credit_1', [$cutoffs[1], $cutoffs[0]])
            ->selectRaw('SUM(CASE WHEN amount < 0 AND event_date >= ? AND event_date < ? THEN -amount ELSE 0 END) as credit_2', [$cutoffs[2], $cutoffs[1]])
            ->groupBy('party_id');
        $balances = $this->parties()->leftJoinSub($events, 'totals', 'totals.party_id', '=', 'parties.id')
            ->select('parties.id', 'parties.code', 'parties.name', 'parties.phone')
            ->selectRaw("CASE WHEN parties.type = 'supplier' THEN 'مورد' WHEN parties.type = 'both' THEN 'زبون ومورد' ELSE 'زبون' END as party_kind")
            ->selectRaw("(CASE WHEN ? = 1 AND parties.branch_id IS NULL THEN 0 WHEN parties.type = 'supplier' THEN -parties.opening_balance ELSE parties.opening_balance END) + COALESCE(totals.movement, 0) as balance", [$this->branchId ? 1 : 0])
            ->selectRaw('COALESCE(totals.debit_0,0) as debit_0, COALESCE(totals.debit_1,0) as debit_1, COALESCE(totals.debit_2,0) as debit_2, COALESCE(totals.credit_0,0) as credit_0, COALESCE(totals.credit_1,0) as credit_1, COALESCE(totals.credit_2,0) as credit_2');
        // Open balance is matched against the newest documents first (oldest documents are assumed settled first).
        $level1 = DB::query()->fromSub($balances, 'aging_balances')->whereRaw('ABS(balance) > 0.005')
            ->select('id', 'code', 'name', 'phone', 'party_kind', 'balance')
            ->selectRaw('CASE WHEN balance < 0 THEN -balance ELSE balance END as open_amount')
            ->selectRaw('CASE WHEN balance < 0 THEN credit_0 ELSE debit_0 END as bucket_0, CASE WHEN balance < 0 THEN credit_1 ELSE debit_1 END as bucket_1, CASE WHEN balance < 0 THEN credit_2 ELSE debit_2 END as bucket_2');
        $level2 = DB::query()->fromSub($level1, 'aging_1')->select('*')->selectRaw('CASE WHEN open_amount < bucket_0 THEN open_amount ELSE bucket_0 END as part_0');
        $level3 = DB::query()->fromSub($level2, 'aging_2')->select('*')->selectRaw('CASE WHEN open_amount - part_0 < bucket_1 THEN open_amount - part_0 ELSE bucket_1 END as part_1');
        $level4 = DB::query()->fromSub($level3, 'aging_3')->select('*')->selectRaw('CASE WHEN open_amount - part_0 - part_1 < bucket_2 THEN open_amount - part_0 - part_1 ELSE bucket_2 END as part_2');
        $query = DB::query()->fromSub($level4, 'aging_4')->select('id', 'code', 'name', 'phone', 'party_kind', 'balance')
            ->selectRaw('CASE WHEN balance < 0 THEN -1 ELSE 1 END * part_0 as age_0_30, CASE WHEN balance < 0 THEN -1 ELSE 1 END * part_1 as age_31_60, CASE WHEN balance < 0 THEN -1 ELSE 1 END * part_2 as age_61_90')
            ->selectRaw('CASE WHEN balance < 0 THEN -1 ELSE 1 END * (open_amount - part_0 - part_1 - part_2) as age_over_90');
        $query = DB::query()->fromSub($query, 'aging');
        match ($this->filters['balance_side']) {
            'debit' => $query->whereRaw('balance > 0.005'),
            'credit' => $query->whereRaw('balance < -0.005'),
            'settled' => $query->whereRaw('1 = 0'),
            default => null,
        };
        $sums = (clone $query)->selectRaw('COALESCE(SUM(CASE WHEN balance > 0 THEN balance ELSE 0 END),0) as debit, COALESCE(SUM(CASE WHEN balance < 0 THEN -balance ELSE 0 END),0) as credit')
            ->selectRaw('COALESCE(SUM(CASE WHEN balance > 0 THEN age_over_90 ELSE 0 END),0) as overdue_debit, COALESCE(SUM(CASE WHEN balance < 0 THEN -age_over_90 ELSE 0 END),0) as overdue_credit')->first();

        return $this->definition($query->select('*')->orderByDesc(DB::raw('ABS(balance)'))->orderBy('id'),
            ['code' => 'الرمز', 'name' => 'الطرف', 'party_kind' => 'النوع', 'phone' => 'الهاتف', 'balance' => 'الرصيد', 'age_0_30' => 'حتى 30 يوم', 'age_31_60' => '31 - 60 يوم', 'age_61_90' => '61 - 90 يوم', 'age_over_90' => 'أكثر من 90 يوم'],
            ['إجمالي الذمم المدينة (لنا)' => $sums->debit, 'ذمم مدينة أقدم من 90 يوماً' => $sums->overdue_debit, 'إجمالي الذمم الدائنة (علينا)' => $sums->credit, 'ذمم دائنة أقدم من 90 يوماً' => $sums->overdue_credit],
            ['الأعمار محسوبة حتى '.$this->filters['to'].': يُطابق الرصيد المفتوح مع أحدث المستندات، باعتبار أن السداد يغطي الأقدم أولاً. الرصيد الافتتاحي يُعدّ أقدم من 90 يوماً.', 'موجب: مستحق لنا؛ سالب: مستحق علينا. الأطراف المسددة لا تظهر.']);
    }

    /** @return ReportDefinition */
    private function tax(): array
    {
        $sales = $this->orders()->leftJoin('parties', function ($join): void {
            $join->on('parties.id', '=', 'orders.customer_id')->where('parties.tenant_id', $this->tenantId);
        })->selectRaw("orders.created_at as event_date, orders.invoice_number as reference, CASE WHEN orders.type = 'return' THEN 'مردود مبيعات' ELSE 'مبيعات' END as kind, COALESCE(parties.name, NULLIF(orders.customer_name, ''), 'زبون نقدي') as name, parties.tax_number")
            ->selectRaw('('.self::ORDER_REVENUE_SQL.') as taxable')
            ->selectRaw("CASE WHEN orders.type = 'return' THEN -ABS(orders.tax_amount) ELSE orders.tax_amount END as output_tax, 0 as input_tax, 1 as source_order, orders.id as row_id");
        $purchases = $this->period($this->branch($this->table('purchases'), 'purchases.branch_id'), DB::raw(self::PURCHASE_DATE_SQL))
            ->leftJoin('parties', function ($join): void {
                $join->on('parties.id', '=', 'purchases.supplier_id')->where('parties.tenant_id', $this->tenantId);
            })->selectRaw(self::PURCHASE_DATE_SQL." as event_date, purchases.reference_number as reference, 'مشتريات' as kind, COALESCE(parties.name, 'بدون مورد') as name, parties.tax_number")
            ->selectRaw('purchases.total - COALESCE(purchases.tax_amount, 0) as taxable, 0 as output_tax, COALESCE(purchases.tax_amount, 0) as input_tax, 2 as source_order, purchases.id as row_id');
        $returns = $this->period($this->branch($this->table('purchase_returns'), 'purchase_returns.branch_id'), 'purchase_returns.created_at')
            ->leftJoin('parties', function ($join): void {
                $join->on('parties.id', '=', 'purchase_returns.supplier_id')->where('parties.tenant_id', $this->tenantId);
            })->selectRaw("purchase_returns.created_at as event_date, purchase_returns.reference_number as reference, 'مردود مشتريات' as kind, COALESCE(parties.name, 'بدون مورد') as name, parties.tax_number")
            ->selectRaw('-(ABS(purchase_returns.total) - ABS(COALESCE(purchase_returns.tax_amount, 0))) as taxable, 0 as output_tax, -ABS(COALESCE(purchase_returns.tax_amount, 0)) as input_tax, 3 as source_order, purchase_returns.id as row_id');
        $query = DB::query()->fromSub($sales->unionAll($purchases)->unionAll($returns), 'tax_documents');
        $sums = (clone $query)->selectRaw('COALESCE(SUM(CASE WHEN source_order = 1 THEN taxable ELSE 0 END),0) as sales_taxable, COALESCE(SUM(output_tax),0) as output_tax, COALESCE(SUM(CASE WHEN source_order > 1 THEN taxable ELSE 0 END),0) as purchase_taxable, COALESCE(SUM(input_tax),0) as input_tax')->first();

        return $this->definition($query->select('*')->orderBy('event_date')->orderBy('source_order')->orderBy('row_id'),
            ['event_date' => 'التاريخ', 'kind' => 'المستند', 'reference' => 'الرقم', 'name' => 'الطرف', 'tax_number' => 'الرقم الضريبي', 'taxable' => 'المبلغ قبل الضريبة', 'output_tax' => 'ضريبة المبيعات', 'input_tax' => 'ضريبة المشتريات'],
            ['المبيعات الخاضعة قبل الضريبة' => $sums->sales_taxable, 'ضريبة المبيعات (المخرجات)' => $sums->output_tax, 'المشتريات قبل الضريبة' => $sums->purchase_taxable, 'ضريبة المشتريات (المدخلات)' => $sums->input_tax, 'صافي الضريبة المستحقة' => (float) $sums->output_tax - (float) $sums->input_tax],
            ['المبيعات المكتملة ومردوداتها حسب تاريخ الإنشاء، والمشتريات حسب تاريخ الفاتورة، ومردودات المشتريات. المبلغ قبل الضريبة لا يشمل رسوم التوصيل.', 'صافي الضريبة الموجب مستحق للدفع، والسالب رصيد قابل للخصم. راجع المحاسب قبل تقديم الإقرار الضريبي.']);
    }

    /** @return ReportDefinition */
    private function branches(): array
    {
        $orders = $this->orders()->select('orders.branch_id')
            ->selectRaw("SUM(CASE WHEN orders.type != 'return' THEN 1 ELSE 0 END) as invoices")
            ->selectRaw("SUM(CASE WHEN orders.type != 'return' THEN ABS(orders.total) ELSE 0 END) as sales")
            ->selectRaw("SUM(CASE WHEN orders.type = 'return' THEN ABS(orders.total) ELSE 0 END) as returns")
            ->selectRaw('SUM('.self::ORDER_REVENUE_SQL.') as revenue')
            ->selectRaw("SUM(CASE WHEN orders.type != 'return' THEN orders.total_cost ELSE 0 END) as cost")
            ->groupBy('orders.branch_id');
        $returnCosts = $this->orders()->where('orders.type', 'return')->join('order_items', 'order_items.order_id', '=', 'orders.id')
            ->where('order_items.tenant_id', $this->tenantId)->select('orders.branch_id')->selectRaw('SUM(ABS(order_items.total_cost)) as return_cost')->groupBy('orders.branch_id');
        $expenses = $this->expenseVouchers()->select('payments.branch_id')->selectRaw('SUM(payments.amount) as expenses')->groupBy('payments.branch_id');
        $purchases = DB::query()->fromSub(
            $this->period($this->branch($this->table('purchases'), 'purchases.branch_id'), DB::raw(self::PURCHASE_DATE_SQL))->selectRaw('purchases.branch_id, purchases.total as amount')
                ->unionAll($this->period($this->branch($this->table('purchase_returns'), 'purchase_returns.branch_id'), 'purchase_returns.created_at')->selectRaw('purchase_returns.branch_id, -ABS(purchase_returns.total) as amount')),
            'branch_purchases')->select('branch_id')->selectRaw('SUM(amount) as purchases_total')->groupBy('branch_id');
        $cash = $this->cashEvents()->select('branch_id')
            ->selectRaw("SUM(CASE WHEN voucher_type = 'receipt' THEN amount ELSE 0 END) as total_in, SUM(CASE WHEN voucher_type = 'payment' THEN amount ELSE 0 END) as total_out")->groupBy('branch_id');
        $query = $this->table('branches')->when($this->branchId, fn (Builder $q): Builder => $q->where('branches.id', $this->branchId))
            ->leftJoinSub($orders, 'branch_orders', 'branch_orders.branch_id', '=', 'branches.id')
            ->leftJoinSub($returnCosts, 'branch_return_costs', 'branch_return_costs.branch_id', '=', 'branches.id')
            ->leftJoinSub($expenses, 'branch_expenses', 'branch_expenses.branch_id', '=', 'branches.id')
            ->leftJoinSub($purchases, 'branch_purchase_totals', 'branch_purchase_totals.branch_id', '=', 'branches.id')
            ->leftJoinSub($cash, 'branch_cash', 'branch_cash.branch_id', '=', 'branches.id')
            ->where(fn (Builder $q): Builder => $q->whereNull('branches.deleted_at')->orWhereNotNull('branch_orders.branch_id')->orWhereNotNull('branch_expenses.branch_id')
                ->orWhereNotNull('branch_purchase_totals.branch_id')->orWhereNotNull('branch_cash.branch_id'))
            ->select('branches.id', 'branches.name as branch_name')
            ->selectRaw('COALESCE(branch_orders.invoices, 0) as invoices, COALESCE(branch_orders.sales, 0) as sales, COALESCE(branch_orders.returns, 0) as returns, COALESCE(branch_orders.revenue, 0) as revenue')
            ->selectRaw('COALESCE(branch_orders.cost, 0) - COALESCE(branch_return_costs.return_cost, 0) as cost')
            ->selectRaw('COALESCE(branch_orders.revenue, 0) - COALESCE(branch_orders.cost, 0) + COALESCE(branch_return_costs.return_cost, 0) as gross_profit')
            ->selectRaw('COALESCE(branch_expenses.expenses, 0) as expenses')
            ->selectRaw('COALESCE(branch_orders.revenue, 0) - COALESCE(branch_orders.cost, 0) + COALESCE(branch_return_costs.return_cost, 0) - COALESCE(branch_expenses.expenses, 0) as net_profit')
            ->selectRaw('COALESCE(branch_purchase_totals.purchases_total, 0) as purchases_total, COALESCE(branch_cash.total_in, 0) as total_in, COALESCE(branch_cash.total_out, 0) as total_out');
        $totals = DB::query()->fromSub(clone $query, 'branch_totals')
            ->selectRaw('COALESCE(SUM(sales),0) as sales, COALESCE(SUM(returns),0) as returns, COALESCE(SUM(revenue),0) as revenue, COALESCE(SUM(gross_profit),0) as gross_profit, COALESCE(SUM(expenses),0) as expenses, COALESCE(SUM(net_profit),0) as net_profit, COALESCE(SUM(purchases_total),0) as purchases_total')->first();

        return $this->definition($query->orderBy('branches.name')->orderBy('branches.id'),
            ['branch_name' => 'الفرع', 'invoices' => 'فواتير البيع', 'sales' => 'المبيعات', 'returns' => 'المردودات', 'revenue' => 'صافي الإيراد', 'cost' => 'التكلفة', 'gross_profit' => 'مجمل الربح', 'expenses' => 'المصروفات', 'net_profit' => 'الربح بعد المصروفات', 'purchases_total' => 'صافي المشتريات', 'total_in' => 'المقبوضات', 'total_out' => 'المدفوعات'],
            ['إجمالي المبيعات' => $totals->sales, 'المردودات' => $totals->returns, 'صافي الإيراد' => $totals->revenue, 'مجمل الربح' => $totals->gross_profit, 'المصروفات' => $totals->expenses, 'الربح بعد المصروفات' => $totals->net_profit, 'صافي المشتريات' => $totals->purchases_total],
            ['صافي الإيراد دون الضريبة ورسوم التوصيل؛ التكلفة هي المسجلة وقت البيع بعد عكس تكلفة المردود. الرواتب غير موزعة على الفروع.', 'المقبوضات والمدفوعات تشمل السندات وتحصيل فواتير نقطة البيع، ولا تعني الربح.']);
    }

    /**
     * Sales and profit by the employee who created each invoice, best first. Returns count against the
     * employee who recorded them.
     *
     * @return ReportDefinition
     */
    private function employees(): array
    {
        $orders = $this->orders()->select('orders.created_by')
            ->selectRaw("SUM(CASE WHEN orders.type != 'return' THEN 1 ELSE 0 END) as invoices")
            ->selectRaw("SUM(CASE WHEN orders.type != 'return' THEN ABS(orders.total) ELSE 0 END) as sales")
            ->selectRaw("SUM(CASE WHEN orders.type = 'return' THEN ABS(orders.total) ELSE 0 END) as returns")
            ->selectRaw('SUM('.self::ORDER_REVENUE_SQL.') as revenue')
            ->selectRaw("SUM(CASE WHEN orders.type != 'return' THEN orders.total_cost ELSE 0 END) as cost")
            ->groupBy('orders.created_by');
        $returnCosts = $this->orders()->where('orders.type', 'return')->join('order_items', 'order_items.order_id', '=', 'orders.id')
            ->where('order_items.tenant_id', $this->tenantId)->select('orders.created_by')->selectRaw('SUM(ABS(order_items.total_cost)) as return_cost')->groupBy('orders.created_by');
        $query = DB::query()->fromSub($orders, 'employee_orders')
            ->leftJoinSub($returnCosts, 'employee_return_costs', fn ($join) => $join->whereColumn('employee_return_costs.created_by', 'employee_orders.created_by')
                ->orWhere(fn ($both) => $both->whereNull('employee_return_costs.created_by')->whereNull('employee_orders.created_by')))
            ->leftJoin('users', 'users.id', '=', 'employee_orders.created_by')
            ->select('employee_orders.created_by as id')
            ->selectRaw("COALESCE(users.name, 'غير محدد') as employee_name")
            ->selectRaw('employee_orders.invoices, employee_orders.sales, employee_orders.returns, employee_orders.revenue')
            ->selectRaw('employee_orders.cost - COALESCE(employee_return_costs.return_cost, 0) as cost')
            ->selectRaw('employee_orders.revenue - employee_orders.cost + COALESCE(employee_return_costs.return_cost, 0) as gross_profit')
            ->selectRaw('CASE WHEN employee_orders.invoices > 0 THEN employee_orders.sales / employee_orders.invoices ELSE 0 END as average_invoice');
        $totals = DB::query()->fromSub(clone $query, 'employee_totals')
            ->selectRaw('COUNT(*) as employees, COALESCE(SUM(revenue),0) as revenue, COALESCE(SUM(gross_profit),0) as gross_profit')->first();

        return $this->definition($query->orderByDesc('revenue')->orderBy('employee_orders.created_by'),
            ['employee_name' => 'الموظف', 'invoices' => 'فواتير البيع', 'sales' => 'المبيعات', 'returns' => 'المردودات', 'revenue' => 'صافي الإيراد', 'cost' => 'التكلفة', 'gross_profit' => 'مجمل الربح', 'average_invoice' => 'متوسط الفاتورة'],
            ['عدد الموظفين' => (int) $totals->employees, 'صافي الإيراد' => $totals->revenue, 'مجمل الربح' => $totals->gross_profit],
            ['مرتبة من الأعلى صافي إيراد. كل فاتورة تُحسب لمن أنشأها، وكل مردود لمن سجّله. صافي الإيراد دون الضريبة ورسوم التوصيل، والتكلفة هي المسجلة وقت البيع.']);
    }

    /**
     * Completed invoices and returns of registered customers with the cost and profit of each.
     * Returns are negative rows so a customer's rows add up to its net profit.
     */
    private function customerInvoices(): Builder
    {
        $costs = DB::query()->fromSub($this->itemCosts(), 'cost_lines')->select('order_id')->selectRaw('SUM(signed_cost) as cost')->groupBy('order_id');

        return $this->orders()->whereNotNull('orders.customer_id')
            ->when(! empty($this->filters['party_id']), fn (Builder $q): Builder => $q->where('orders.customer_id', $this->filters['party_id']))
            ->join('parties', fn (JoinClause $join) => $join->on('parties.id', '=', 'orders.customer_id')->where('parties.tenant_id', $this->tenantId))
            ->leftJoinSub($costs, 'invoice_costs', 'invoice_costs.order_id', '=', 'orders.id')
            ->select('orders.id as invoice_id', 'orders.type as invoice_type', 'orders.created_at', 'orders.invoice_number as reference', 'orders.customer_id', 'parties.code as party_code', 'parties.name as party_name', 'parties.phone')
            ->selectRaw("CASE WHEN orders.type = 'return' THEN 'مرتجع' ELSE 'بيع' END as kind")
            ->selectRaw(self::ORDER_REVENUE_SQL.' as revenue')
            ->selectRaw('COALESCE(invoice_costs.cost, 0) as cost')
            ->selectRaw('('.self::ORDER_REVENUE_SQL.') - COALESCE(invoice_costs.cost, 0) as gross_profit');
    }

    /** @return list<string> */
    private function customerProfitNotes(): array
    {
        return ['فواتير البيع المكتملة المرتبطة بزبون مسجل من نقطة البيع وفواتير المبيعات؛ المرتجعات تظهر بالسالب وتُخصم من الربح.',
            'القيمة بعد خصم الفاتورة ودون الضريبة ورسوم التوصيل. الربح = القيمة − التكلفة. نسبة الربح = الربح ÷ القيمة × 100.', ...$this->costNotes()];
    }

    /** @return ReportDefinition */
    private function customerInvoiceProfit(): array
    {
        $query = DB::query()->fromSub($this->customerInvoices(), 'customer_invoices')->select('customer_invoices.*')
            ->selectRaw('100.0 * gross_profit / NULLIF(revenue, 0) as profit_margin')
            ->orderBy('created_at')->orderBy('invoice_id');
        $totals = DB::query()->fromSub($this->customerInvoices(), 'customer_invoice_totals')
            ->selectRaw("COALESCE(SUM(CASE WHEN invoice_type != 'return' THEN 1 ELSE 0 END), 0) as invoices, COALESCE(SUM(revenue), 0) as revenue, COALESCE(SUM(cost), 0) as cost, COALESCE(SUM(gross_profit), 0) as gross_profit")->first();

        return $this->definition($query,
            ['created_at' => 'التاريخ', 'reference' => 'رقم الفاتورة', 'kind' => 'النوع', 'party_name' => 'الزبون', 'revenue' => 'قيمة الفاتورة', 'cost' => 'التكلفة', 'gross_profit' => 'الربح', 'profit_margin' => 'نسبة الربح %'],
            ['عدد الفواتير' => (int) $totals->invoices, 'قيمة الفواتير' => $totals->revenue, 'التكلفة' => $totals->cost, 'الربح' => $totals->gross_profit],
            ['اختر الزبون لعرض فواتيره فقط، أو اتركه فارغاً لعرض فواتير كل الزبائن.', ...$this->customerProfitNotes()]);
    }

    /** @return ReportDefinition */
    private function customerProfit(): array
    {
        $query = DB::query()->fromSub($this->customerInvoices(), 'customer_invoices')
            ->select('customer_id as id', 'party_code', 'party_name', 'phone')
            ->selectRaw("SUM(CASE WHEN invoice_type != 'return' THEN 1 ELSE 0 END) as invoices, SUM(revenue) as revenue, SUM(cost) as cost, SUM(gross_profit) as gross_profit")
            ->selectRaw('100.0 * SUM(gross_profit) / NULLIF(SUM(revenue), 0) as profit_margin')
            ->groupBy('customer_id', 'party_code', 'party_name', 'phone')
            ->orderByDesc('gross_profit')->orderBy('customer_id');
        $totals = DB::query()->fromSub(clone $query, 'customer_totals')
            ->selectRaw('COUNT(*) as customers, COALESCE(SUM(invoices), 0) as invoices, COALESCE(SUM(revenue), 0) as revenue, COALESCE(SUM(cost), 0) as cost, COALESCE(SUM(gross_profit), 0) as gross_profit')->first();

        return $this->definition($query,
            ['party_code' => 'الرمز', 'party_name' => 'الزبون', 'phone' => 'الهاتف', 'invoices' => 'عدد الفواتير', 'revenue' => 'قيمة الفواتير', 'cost' => 'التكلفة', 'gross_profit' => 'الربح', 'profit_margin' => 'نسبة الربح %'],
            ['عدد الزبائن' => (int) $totals->customers, 'عدد الفواتير' => (int) $totals->invoices, 'قيمة الفواتير' => $totals->revenue, 'التكلفة' => $totals->cost, 'الربح' => $totals->gross_profit],
            ['سطر لكل زبون اشترى خلال الفترة، مرتبة من الأعلى ربحاً. اضغط اسم الزبون لعرض فواتيره وربح كل فاتورة.', ...$this->customerProfitNotes()]);
    }

    /** @return ReportDefinition */
    private function settlements(): array
    {
        $query = $this->branch($this->table('daily_settlements'), 'daily_settlements.branch_id')
            ->whereDate('daily_settlements.settlement_date', '>=', $this->filters['from'])
            ->whereDate('daily_settlements.settlement_date', '<=', $this->filters['to'])
            ->leftJoin('branches', function ($join): void {
                $join->on('branches.id', '=', 'daily_settlements.branch_id')->where('branches.tenant_id', $this->tenantId);
            })
            ->leftJoin('users as settlement_user', 'settlement_user.id', '=', 'daily_settlements.closed_by');
        $sums = (clone $query)->selectRaw('COALESCE(SUM(daily_settlements.total_sales),0) as sales, COALESCE(SUM(daily_settlements.total_returns),0) as returns, COALESCE(SUM(daily_settlements.total_cash),0) as cash, COALESCE(SUM(daily_settlements.total_card),0) as card')->first();

        return $this->definition($query->select('daily_settlements.id', 'daily_settlements.settlement_date', 'branches.name as branch_name', 'daily_settlements.total_shifts_count', 'daily_settlements.total_sales', 'daily_settlements.total_returns', 'daily_settlements.total_cash', 'daily_settlements.total_card', 'daily_settlements.closed_at', 'settlement_user.name as user_name', 'daily_settlements.notes')
            ->orderBy('daily_settlements.settlement_date')->orderBy('daily_settlements.id'),
            ['settlement_date' => 'تاريخ التسوية', 'branch_name' => 'الفرع', 'total_shifts_count' => 'عدد الشيفتات', 'total_sales' => 'المبيعات', 'total_returns' => 'المردودات', 'total_cash' => 'النقد المعتمد', 'total_card' => 'البطاقات', 'closed_at' => 'وقت الاعتماد', 'user_name' => 'اعتمد بواسطة', 'notes' => 'ملاحظات'],
            ['المبيعات' => $sums->sales, 'المردودات' => $sums->returns, 'النقد المعتمد' => $sums->cash, 'البطاقات' => $sums->card],
            ['التسويات اليومية المعتمدة كما حُفظت وقت الإغلاق. لتفاصيل كل شيفت استخدم تقرير الشيفتات.']);
    }
}
