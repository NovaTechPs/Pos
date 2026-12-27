<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Employee;
use App\Models\EmployeePayment;
use App\Models\EmployeePayroll;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Party;
use App\Models\Payment;
use App\Models\PayrollPeriod;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\Purchase;
use App\Models\PurchaseReturn;
use App\Models\Role;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ReportingService;
use App\Services\StockMovementContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->travelTo(now()->setDate(2026, 10, 30)->setTime(12, 0));
    $this->tenant = Tenant::create(['name' => 'متجر التقارير', 'is_active' => true]);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'الرئيسي']);
    $this->otherBranch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'فرع ثان']);
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'tenant_user', 'is_owner' => true, 'branch_id' => null]);
    $this->actingAs($this->user)->withSession(['active_tenant_id' => $this->tenant->id]);
    $this->filters = ['from' => '2026-10-10', 'to' => '2026-10-20', 'party_id' => null, 'product_id' => null, 'search' => '', 'party_type' => 'all', 'balance_side' => 'all', 'stock_filter' => 'all', 'source' => '', 'sale_kind' => ''];
    $this->product = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'قهوة التقارير', 'product_number' => 'P-42', 'cost_price' => 900]);
    $this->customer = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'زبون التقرير', 'type' => 'customer', 'opening_balance' => 10, 'created_at' => '2026-10-01']);
    $this->supplier = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'مورد التقرير', 'type' => 'supplier', 'opening_balance' => 100, 'created_at' => '2026-10-01']);
    $this->makeOrder = function (array $attributes = []): Order {
        return Order::create($attributes + ['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'customer_id' => $this->customer->id,
            'invoice_number' => 'RPT-'.str()->uuid(), 'type' => 'pos', 'status' => 'completed', 'subtotal' => 200, 'total' => 200, 'total_cost' => 100, 'tax_amount' => 0, 'discount' => 0, 'delivery_fee' => 0, 'paid_amount' => 0, 'created_at' => '2026-10-15 12:00:00']);
    };
    $this->makePayment = function (array $attributes = []): Payment {
        return Payment::create($attributes + ['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'party_id' => $this->customer->id,
            'type' => 'receipt', 'voucher_number' => 'V-'.str()->uuid(), 'amount' => 50, 'payment_method' => 'cash', 'payment_date' => '2026-10-16 12:00:00']);
    };
});

test('product history filters actual sales and purchases by product date and branch and opens invoices', function (): void {
    $sale = ($this->makeOrder)(['invoice_number' => 'HISTORY-SALE', 'customer_name' => $this->customer->name, 'created_at' => '2026-10-20 23:59:59']);
    $sale->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id, 'quantity' => 2.5, 'unit_price' => 40, 'total_price' => 100, 'cost_price' => 20, 'total_cost' => 50]);
    $purchase = Purchase::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'supplier_id' => $this->supplier->id, 'reference_number' => 'HISTORY-PURCHASE', 'total' => 200, 'paid_amount' => 0, 'created_at' => '2026-10-10 00:00:00']);
    $purchase->items()->create(['product_id' => $this->product->id, 'quantity' => 10, 'unit_cost' => 20, 'subtotal' => 200]);
    foreach ([['created_at' => '2026-10-21 00:00:00'], ['status' => 'cancelled'], ['deleted_at' => now()], ['branch_id' => $this->otherBranch->id], ['type' => 'return']] as $attributes) {
        $excluded = ($this->makeOrder)($attributes);
        $excluded->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id, 'quantity' => 99, 'unit_price' => 40, 'total_price' => 3960, 'cost_price' => 20, 'total_cost' => 1980]);
    }
    $otherProduct = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'صنف آخر']);
    $purchase->items()->create(['product_id' => $otherProduct->id, 'quantity' => 99, 'unit_cost' => 20, 'subtotal' => 1980]);
    $filters = array_replace($this->filters, ['product_id' => $this->product->id]);
    $definition = (new ReportingService($this->user, $this->branch->id))->prepare('product-history', $filters);
    $rows = $definition['query']->get();
    expect($rows)->toHaveCount(2)->and($rows->pluck('reference')->all())->toBe(['HISTORY-PURCHASE', 'HISTORY-SALE'])
        ->and((float) $definition['summary']['الكمية المباعة'])->toBe(2.5)
        ->and((float) $definition['summary']['الكمية المشتراة'])->toBe(10.0)
        ->and($rows->pluck('party_name')->all())->toBe([$this->supplier->name, $this->customer->name]);
    Livewire::test('pages::tenant.reports.center')->set('report', 'product-history')
        ->set('from', $filters['from'])->set('to', $filters['to'])->set('branchId', $this->branch->id)
        ->set('productSearch', 'P-42')->assertSee($this->product->name)->set('productId', $this->product->id)->call('applyFilters')
        ->assertSee('HISTORY-SALE')->assertSee('HISTORY-PURCHASE')->assertSee('الكمية المشتراة')
        ->assertSee(route('tenant.pos', ['invoice' => $sale->id]))->assertSee(route('tenant.purchase-invoices', ['purchase' => $purchase->id]))
        ->call('exportCsv')->assertFileDownloaded('report-product-history-2026-10-10-2026-10-20.csv');
    $response = $this->get(route('tenant.reports.print', ['report' => 'product-history', 'branch_id' => $this->branch->id] + $filters))
        ->assertSuccessful();
    expect($response->streamedContent())->toContain('HISTORY-PURCHASE', 'HISTORY-SALE');
    $purchase->delete();
    expect((new ReportingService($this->user, $this->branch->id))->prepare('product-history', $filters)['query']->count())->toBe(1);
});

test('product reports distinguish damaged returns from usable returns per invoice line', function (): void {
    $order = ($this->makeOrder)(['type' => 'return', 'total' => -170]);
    foreach ([[15, false], [2, true]] as [$quantity, $restocked]) {
        $order->items()->create([
            'tenant_id' => $this->tenant->id, 'product_id' => $this->product->id,
            'quantity' => -$quantity, 'unit_price' => 10, 'total_price' => -$quantity * 10,
            'cost_price' => 5, 'total_cost' => $restocked ? -$quantity * 5 : 0,
            'returned_to_stock' => $restocked,
        ]);
    }
    $definition = (new ReportingService($this->user))->prepare('product-sales', $this->filters);
    $row = $definition['query']->sole();
    expect((float) $row->returned)->toBe(17.0)
        ->and((float) $row->returned_damaged)->toBe(15.0)
        ->and((float) $row->returned_usable)->toBe(2.0)
        ->and((float) $definition['summary']['الكمية'])->toBe(-17.0)
        ->and((float) $definition['summary']['مجموع البيع'])->toBe(-170.0)
        ->and(array_keys($definition['columns']))->toBe(['product_number', 'name', 'net_quantity', 'unit_price', 'revenue', 'invoice_discount', 'cost_price', 'cost', 'gross_profit'])
        ->and($definition['columns']['revenue'])->toBe('مجموع البيع')
        ->and($definition['summary'])->not->toHaveKeys(['الهدايا', 'مرتجع تالف', 'مرتجع سليم']);

    Livewire::test('product-history')->call('openHistory', $this->product->id)
        ->assertSee('مرتجع تالف')->assertSee('مرتجع سليم')
        ->assertViewHas('rows', fn ($rows): bool => $rows->count() === 2);
    Livewire::test('pages::tenant.reports.center')->set('report', 'product-sales')
        ->set('from', $this->filters['from'])->set('to', $this->filters['to'])->call('applyFilters')
        ->assertSee('سعر البيع')->assertSee('مجموع البيع')->assertSee('تكلفة القطعة')
        ->assertSee('إجمالي التكلفة')->assertSee('إجمالي ربح الصنف')
        ->assertDontSee('كمية الهدايا')->assertDontSee('مرتجع تالف')->assertDontSee('مرتجع سليم')
        ->assertDontSee('قيمة السطور الصافية')
        ->call('exportCsv')->assertFileDownloaded('report-product-sales-2026-10-10-2026-10-20.csv');
    $response = $this->get(route('tenant.reports.print', ['report' => 'product-sales'] + $this->filters))->assertSuccessful();
    expect($response->streamedContent())->toContain('مجموع البيع', 'تكلفة القطعة', 'إجمالي التكلفة', 'إجمالي ربح الصنف')
        ->not->toContain('كمية الهدايا', 'مرتجع تالف', 'مرتجع سليم', 'قيمة السطور الصافية');
});

test('product history searches barcodes and rejects products from another tenant', function (): void {
    ProductBarcode::create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id, 'barcode' => '9876543210123']);
    Livewire::test('pages::tenant.reports.center')->set('report', 'product-history')->set('productSearch', '9876543210123')
        ->assertViewHas('products', fn ($products): bool => $products->pluck('id')->all() === [$this->product->id]);
    $otherTenant = Tenant::create(['name' => 'متجر آخر']);
    $otherProduct = Product::create(['tenant_id' => $otherTenant->id, 'name' => 'صنف مخفي']);
    Livewire::test('pages::tenant.reports.center')->set('report', 'product-history')->set('productId', $otherProduct->id)->assertNotFound();
});

test('customer statement has brought-forward opening and correct running balance across pages', function (): void {
    ($this->makeOrder)(['total' => 100, 'created_at' => '2026-10-01']);
    ($this->makePayment)(['amount' => 20, 'payment_date' => '2026-10-02']);
    ($this->makeOrder)();
    ($this->makeOrder)(['type' => 'return', 'total' => -40, 'created_at' => '2026-10-17']);
    ($this->makePayment)();
    ($this->makePayment)(['type' => 'payment', 'amount' => 10, 'payment_date' => '2026-10-18']);
    ($this->makeOrder)(['status' => 'pending', 'total' => 999]);
    $definition = (new ReportingService($this->user))->prepare('statement', $this->filters + []);
    expect($definition['query']->count())->toBe(0);
    $definition = (new ReportingService($this->user))->prepare('statement', array_replace($this->filters, ['party_id' => $this->customer->id]));
    expect((float) $definition['summary']['رصيد أول الفترة'])->toBe(90.0)
        ->and((float) $definition['summary']['رصيد آخر الفترة'])->toBe(210.0);
    $query = $definition['query'];
    $page = $query->paginate(2, ['*'], 'page', 2);
    expect((float) $page->items()[1]->balance)->toBe(210.0);
});

test('supplier and mixed-party ledgers normalize debit and credit without treating payments as sales', function (): void {
    Purchase::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'supplier_id' => $this->supplier->id, 'reference_number' => 'PUR-1', 'total' => 200, 'paid_amount' => 50, 'created_at' => '2026-10-12']);
    ($this->makePayment)(['party_id' => $this->supplier->id, 'type' => 'payment', 'amount' => 30]);
    PurchaseReturn::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'supplier_id' => $this->supplier->id, 'reference_number' => 'RET-1', 'total' => 20, 'created_at' => '2026-10-17']);
    $service = new ReportingService($this->user);
    $statement = $service->prepare('statement', array_replace($this->filters, ['party_id' => $this->supplier->id]));
    expect((float) $statement['summary']['رصيد آخر الفترة'])->toBe(-200.0);
    $balances = $service->prepare('balances', array_replace($this->filters, ['balance_side' => 'credit']));
    expect($balances['query']->get()->pluck('name')->all())->toBe(['مورد التقرير']);
    expect((float) $balances['summary']['الذمم الدائنة'])->toBe(200.0);
    $mixed = Party::create(['tenant_id' => $this->tenant->id, 'type' => 'both', 'name' => 'زبون ومورد', 'created_at' => '2026-10-01']);
    ($this->makeOrder)(['customer_id' => $mixed->id, 'total' => 100]);
    Purchase::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'supplier_id' => $mixed->id, 'reference_number' => 'PUR-2', 'total' => 40, 'paid_amount' => 0, 'created_at' => '2026-10-12']);
    ($this->makePayment)(['party_id' => $mixed->id, 'amount' => 20]);
    ($this->makePayment)(['party_id' => $mixed->id, 'type' => 'payment', 'amount' => 10]);
    $statement = $service->prepare('statement', array_replace($this->filters, ['party_id' => $mixed->id]));
    expect((float) $statement['summary']['رصيد آخر الفترة'])->toBe(50.0);
});

test('the balances report hides settled parties unless zero balances are asked for', function (): void {
    $settled = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'زبون مسدد', 'type' => 'customer', 'opening_balance' => 0]);
    $this->filters['to'] = '2026-10-31';
    $service = new ReportingService($this->user);

    expect($service->prepare('balances', $this->filters)['query']->pluck('name')->all())->toBe([$this->customer->name, $this->supplier->name])
        ->and($service->prepare('balances', array_replace($this->filters, ['balance_side' => 'with_zero']))['query']->pluck('name')->all())
        ->toEqualCanonicalizing([$settled->name, $this->customer->name, $this->supplier->name])
        ->and($service->prepare('balances', array_replace($this->filters, ['balance_side' => 'settled']))['query']->pluck('name')->all())->toBe([$settled->name]);

    Livewire::test('pages::tenant.reports.center')->set('report', 'balances')
        ->assertSeeHtml('<option value="with_zero">مدين ودائن مع الأرصدة الصفرية</option>');
    expect($this->get(route('tenant.reports.print', ['report' => 'balances'] + $this->filters))->assertSuccessful()->streamedContent())->not->toContain('زبون مسدد')
        ->and($this->get(route('tenant.reports.print', ['report' => 'balances', 'balance_side' => 'with_zero'] + $this->filters))->assertSuccessful()->streamedContent())->toContain('زبون مسدد');
});

test('a branch report counts vouchers saved without a branch under the paid invoice or the party branch', function (): void {
    $this->supplier->update(['branch_id' => $this->branch->id]);
    $otherPurchase = Purchase::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->otherBranch->id, 'supplier_id' => $this->supplier->id, 'reference_number' => 'PUR-OTHER', 'total' => 40, 'paid_amount' => 0, 'created_at' => '2026-10-12']);
    ($this->makePayment)(['branch_id' => null, 'party_id' => $this->supplier->id, 'type' => 'payment', 'amount' => 30, 'voucher_number' => 'NO-BRANCH-PAY']);
    ($this->makePayment)(['branch_id' => null, 'party_id' => null, 'purchase_id' => $otherPurchase->id, 'type' => 'payment', 'amount' => 25, 'voucher_number' => 'OTHER-PURCHASE-PAY']);
    $filters = array_replace($this->filters, ['party_id' => $this->supplier->id]);

    $statement = (new ReportingService($this->user, $this->branch->id, false))->prepare('statement', $filters);
    expect($statement['query']->pluck('reference')->all())->toBe(['NO-BRANCH-PAY'])
        ->and((float) $statement['summary']['رصيد آخر الفترة'])->toBe(-70.0);
    // The balances report counts the party's movements in every branch, like the all-branch statement.
    $balances = (new ReportingService($this->user, $this->branch->id, false))->prepare('balances', $this->filters);
    expect((float) $balances['query']->get()->firstWhere('id', $this->supplier->id)->balance)->toBe(-85.0);

    $this->supplier->update(['branch_id' => null]);
    $other = (new ReportingService($this->user, $this->otherBranch->id, false))->prepare('statement', $filters);
    expect($other['query']->pluck('reference')->all())->toBe(['PUR-OTHER', 'OTHER-PURCHASE-PAY']);
    $this->supplier->update(['branch_id' => $this->branch->id]);
    $all = (new ReportingService($this->user, null, false))->prepare('balances', $this->filters);
    expect((float) $all['query']->get()->firstWhere('id', $this->supplier->id)->balance)->toBe(-85.0);
});

test('product sales report includes final-day sales and fractional returns but excludes cancelled and deleted invoices', function (): void {
    $sale = ($this->makeOrder)(['created_at' => '2026-10-20 23:59:59']);
    OrderItem::create(['tenant_id' => $this->tenant->id, 'order_id' => $sale->id, 'product_id' => $this->product->id, 'quantity' => 4.5, 'unit_price' => 40, 'total_price' => 180, 'cost_price' => 20, 'total_cost' => 90]);
    $return = ($this->makeOrder)(['type' => 'return', 'total' => -20]);
    OrderItem::create(['tenant_id' => $this->tenant->id, 'order_id' => $return->id, 'product_id' => $this->product->id, 'quantity' => -.5, 'unit_price' => 40, 'total_price' => -20, 'cost_price' => 20, 'total_cost' => -10]);
    foreach ([['status' => 'cancelled'], ['deleted_at' => now()], ['created_at' => '2026-10-21 00:00:00']] as $attributes) {
        $excluded = ($this->makeOrder)($attributes);
        OrderItem::create(['tenant_id' => $this->tenant->id, 'order_id' => $excluded->id, 'product_id' => $this->product->id, 'quantity' => 100, 'unit_price' => 40, 'total_price' => 4000]);
    }
    $report = (new ReportingService($this->user))->prepare('product-sales', $this->filters);
    $row = $report['query']->first();
    expect((float) $row->sold)->toBe(4.5)->and((float) $row->returned)->toBe(.5)->and((float) $row->net_quantity)->toBe(4.0)->and((float) $row->revenue)->toBe(160.0);
});

test('product pricing columns reconcile mixed prices gifts returns and zero net quantities', function (string $report): void {
    foreach ([[2, 60, 20, false], [1, 60, 25, false], [1, 0, 10, true], [-1, -60, -25, false]] as [$quantity, $revenue, $cost, $gift]) {
        $order = ($this->makeOrder)(['type' => $quantity < 0 ? 'return' : 'pos']);
        $order->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id,
            'quantity' => $quantity, 'unit_price' => $revenue / $quantity, 'total_price' => $revenue,
            'cost_price' => $cost / $quantity, 'total_cost' => $cost, 'is_gift' => $gift]);
    }
    $definition = (new ReportingService($this->user))->prepare($report, $this->filters);
    $row = $definition['query']->sole();
    expect(array_values($definition['columns']))->toBe(['رقم الصنف', 'الصنف', 'الكمية', 'سعر البيع', 'مجموع البيع', 'حصة خصم الفاتورة', 'تكلفة القطعة', 'إجمالي التكلفة', 'إجمالي ربح الصنف'])
        ->and((float) $row->net_quantity)->toBe(3.0)
        ->and((float) $row->unit_price)->toBe(20.0)
        ->and((float) $row->revenue)->toBe(60.0)
        ->and((float) $row->cost_price)->toBe(10.0)
        ->and((float) $row->cost)->toBe(30.0)
        ->and((float) $row->gross_profit)->toBe(30.0);

    $return = ($this->makeOrder)(['type' => 'return']);
    $return->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id,
        'quantity' => -3, 'unit_price' => 10, 'total_price' => -30, 'cost_price' => 5, 'total_cost' => -15]);
    $row = (new ReportingService($this->user))->prepare($report, $this->filters)['query']->sole();
    expect($row->unit_price)->toBeNull()->and($row->cost_price)->toBeNull()
        ->and((float) $row->revenue)->toBe(30.0)->and((float) $row->cost)->toBe(15.0)
        ->and((float) $row->gross_profit)->toBe(15.0)
        ->and(ReportingService::formatCell('unit_price', $row->unit_price))->toBe('—');
})->with(['product-sales', 'product-profit']);

test('product profit is counted per invoice line and each line takes its share of the invoice discount', function (): void {
    $tea = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'شاي التقارير', 'product_number' => 'P-43']);
    // Coffee sells at 3 in one invoice and at 4 in another; the second invoice also has tea and a discount of 10.
    $cheap = ($this->makeOrder)(['invoice_number' => 'PRICE-3', 'subtotal' => 30, 'total' => 30]);
    $cheap->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id, 'quantity' => 10, 'unit_price' => 3, 'total_price' => 30, 'cost_price' => 2, 'total_cost' => 20]);
    $discounted = ($this->makeOrder)(['invoice_number' => 'PRICE-4', 'subtotal' => 100, 'discount' => 10, 'total' => 90]);
    $discounted->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id, 'quantity' => 10, 'unit_price' => 4, 'total_price' => 40, 'cost_price' => 2, 'total_cost' => 20]);
    $discounted->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $tea->id, 'quantity' => 6, 'unit_price' => 10, 'total_price' => 60, 'cost_price' => 5, 'total_cost' => 30]);
    // A returned coffee from the discounted invoice gives its discount share back.
    $return = ($this->makeOrder)(['invoice_number' => 'RETURN-4', 'type' => 'return', 'subtotal' => -8, 'discount' => -0.8, 'total' => -7.2]);
    $return->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id, 'quantity' => -2, 'unit_price' => 4, 'total_price' => -8, 'cost_price' => 2, 'total_cost' => -4]);

    $definition = (new ReportingService($this->user))->prepare('product-profit', $this->filters);
    $rows = $definition['query']->get()->keyBy('name');
    // Coffee: 30 + 40 − 8 = 62 sold, 10 × 40/100 − 0.8 = 3.2 discount, 36 cost → 22.8 profit.
    expect(round((float) $rows[$this->product->name]->revenue, 2))->toBe(62.0)
        ->and(round((float) $rows[$this->product->name]->invoice_discount, 2))->toBe(3.2)
        ->and(round((float) $rows[$this->product->name]->gross_profit, 2))->toBe(22.8)
        // Tea: 60 sold, 10 × 60/100 = 6 discount, 30 cost → 24 profit.
        ->and(round((float) $rows[$tea->name]->invoice_discount, 2))->toBe(6.0)
        ->and(round((float) $rows[$tea->name]->gross_profit, 2))->toBe(24.0)
        ->and(round((float) $definition['summary']['خصم الفواتير الموزع'], 2))->toBe(9.2)
        ->and(round((float) $definition['summary']['إجمالي الربح'], 2))->toBe(46.8);

    $lines = (new ReportingService($this->user))->prepare('product-profit', $this->filters + ['product_view' => 'detailed'])['query']->get()
        ->where('id', $this->product->id)->keyBy('invoice_number');
    expect(round((float) $lines['PRICE-3']->gross_profit, 2))->toBe(10.0)
        ->and(round((float) $lines['PRICE-4']->gross_profit, 2))->toBe(16.0)
        ->and(round((float) $lines['RETURN-4']->gross_profit, 2))->toBe(-3.2);
});

test('product report detail groups by invoice product and sale price while preserving summary totals', function (string $report, string $method): void {
    $first = ($this->makeOrder)(['invoice_number' => 'DETAIL-FIRST']);
    $second = ($this->makeOrder)(['invoice_number' => 'DETAIL-SECOND']);
    $return = ($this->makeOrder)(['invoice_number' => 'DETAIL-RETURN', 'type' => 'return']);
    foreach ([[$first, 2, 10, 10], [$first, 1, 10, 5], [$first, 1, 20, 8], [$second, 1, 10, 4], [$return, -0.5, 20, -4]] as [$order, $quantity, $price, $cost]) {
        $order->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id,
            'quantity' => $quantity, 'unit_price' => $price, 'total_price' => $quantity * $price,
            'cost_price' => $cost / $quantity, 'total_cost' => $cost]);
    }
    $filters = $this->filters + ['cost_method' => $method];
    $service = new ReportingService($this->user);
    $summary = $service->prepare($report, $filters);
    $summaryRow = $summary['query']->sole();
    $detail = $service->prepare($report, $filters + ['product_view' => 'detailed']);
    $rows = $detail['query']->get();
    expect($rows)->toHaveCount(4)
        ->and(array_keys($detail['columns']))->toBe(['invoice_number', 'invoice_date', 'party_name', 'product_number', 'name', 'net_quantity', 'unit_price', 'revenue', 'invoice_discount', 'cost_price', 'cost', 'gross_profit'])
        ->and($detail['summary'])->toBe($summary['summary'])
        ->and($rows->where('invoice_number', 'DETAIL-FIRST'))->toHaveCount(2);
    $firstPrice = $rows->first(fn (object $row): bool => $row->order_id === $first->id && (float) $row->unit_price === 10.0);
    expect((float) $firstPrice->net_quantity)->toBe(3.0)->and((float) $firstPrice->revenue)->toBe(30.0)
        ->and((float) $firstPrice->cost)->toBe(15.0)->and((float) $firstPrice->gross_profit)->toBe(15.0);
    foreach (['net_quantity', 'revenue', 'cost', 'gross_profit'] as $column) {
        expect((float) $rows->sum($column))->toBe((float) $summaryRow->{$column});
    }
    expect((float) $summaryRow->net_quantity)->toBe(4.5)
        ->and((float) $summaryRow->revenue)->toBe(50.0)->and((float) $summaryRow->cost)->toBe(23.0);
})->with(['product-sales', 'product-profit'])->with(['recorded', 'latest_purchase', 'weighted_average']);

test('product detail selection is shared by screen print export and reset and rejects invalid modes', function (): void {
    $order = ($this->makeOrder)(['invoice_number' => 'DETAIL-EXPORT']);
    $order->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id,
        'quantity' => 2, 'unit_price' => 20, 'total_price' => 40, 'cost_price' => 5, 'total_cost' => 10]);
    Livewire::test('pages::tenant.reports.center')->set('report', 'product-sales')
        ->set('from', $this->filters['from'])->set('to', $this->filters['to'])
        ->set('columnFilters', ['invoice_number' => 'old'])->set('productView', 'detailed')->assertSet('columnFilters', [])
        ->call('applyFilters')->assertSee('DETAIL-EXPORT')->assertSee('تاريخ الفاتورة')->assertSee('product_view=detailed')
        ->call('exportCsv')->assertFileDownloaded('report-product-sales-2026-10-10-2026-10-20.csv')
        ->call('resetFilters')->assertSet('productView', 'summary');
    $response = $this->get(route('tenant.reports.print', ['report' => 'product-sales', 'product_view' => 'detailed'] + $this->filters))->assertSuccessful();
    expect($response->streamedContent())->toContain('DETAIL-EXPORT', 'تاريخ الفاتورة');
    expect(fn () => (new ReportingService($this->user))->prepare('product-sales', $this->filters + ['product_view' => 'invalid']))->toThrow(ValidationException::class);
});

test('profit uses sale-time costs reverses return cost excludes tax and supplier payments and keeps advances separate', function (): void {
    ($this->makeOrder)(['total' => 220, 'tax_amount' => 20, 'total_cost' => 100]);
    $return = ($this->makeOrder)(['type' => 'return', 'total' => -55, 'tax_amount' => -5]);
    OrderItem::create(['tenant_id' => $this->tenant->id, 'order_id' => $return->id, 'product_id' => $this->product->id, 'quantity' => -1, 'unit_price' => 50, 'total_price' => -50, 'cost_price' => 25, 'total_cost' => -25]);
    ($this->makePayment)(['type' => 'payment', 'party_id' => null, 'amount' => 10]);
    ($this->makePayment)(['type' => 'payment', 'party_id' => $this->supplier->id, 'amount' => 900]);
    $employee = Employee::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'first_name' => 'موظف', 'last_name' => 'التقرير', 'employee_code' => 'EMP-1', 'hire_date' => '2026-01-01']);
    EmployeePayment::create(['employee_id' => $employee->id, 'payment_type' => 'payroll', 'amount' => 15, 'payment_date' => '2026-10-15']);
    EmployeePayment::create(['employee_id' => $employee->id, 'payment_type' => 'advance', 'amount' => 9, 'payment_date' => '2026-10-15']);
    $report = (new ReportingService($this->user))->prepare('profit', $this->filters);
    $values = $report['query']->get()->pluck('amount', 'label');
    expect((float) $values['مجمل الربح'])->toBe(75.0)
        ->and((float) $values['صافي تقديري بعد الرواتب المصروفة'])->toBe(50.0);
});

test('shift report shows sales profit and operating expenses for each shift', function (): void {
    $shift = Shift::create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'opened_by' => $this->user->id,
        'opening_cash' => 25,
        'status' => 'closed',
        'opened_at' => '2026-10-15 08:00:00',
        'closed_at' => '2026-10-15 17:00:00',
    ]);
    ($this->makeOrder)(['shift_id' => $shift->id, 'total' => 120, 'total_cost' => 70]);
    ($this->makePayment)(['shift_id' => $shift->id, 'type' => 'payment', 'party_id' => null, 'amount' => 15]);

    $report = (new ReportingService($this->user))->prepare('shifts', $this->filters);
    $row = $report['query']->sole();

    expect((float) $row->sales)->toBe(120.0)
        ->and((float) $row->gross_profit)->toBe(50.0)
        ->and((float) $row->expenses)->toBe(15.0)
        ->and((float) $row->net_profit)->toBe(35.0);
});

test('branch-bound users cannot widen reports or import a different tenant from session', function (): void {
    ($this->makeOrder)(['source' => 'pos', 'total' => 25]);
    ($this->makeOrder)(['branch_id' => $this->otherBranch->id, 'total' => 500]);
    $outsider = Tenant::create(['name' => 'متجر آخر']);
    $this->withSession(['active_tenant_id' => $outsider->id]);
    $this->user->branch_id = $this->branch->id;
    $this->user->save();
    $service = new ReportingService($this->user, $this->otherBranch->id);
    expect($service->tenantId)->toBe($this->tenant->id)->and($service->branchId)->toBe($this->branch->id);
    // Only the user's own branch: its 25 sale, never the other branch's 500.
    expect((float) $service->prepare('sales', $this->filters)['summary']['صافي المبيعات'])->toBe(25.0);
    // Shared parties remain available to their branch without allocating global opening balances.
    $statement = $service->prepare('statement', array_replace($this->filters, ['party_id' => $this->customer->id]));
    expect((float) $statement['summary']['رصيد آخر الفترة'])->toBe(25.0);
    expect($statement['summary'])->not->toHaveKey('الرصيد المسجل حالياً');
});

test('shop sales report includes only walk-in point-of-sale invoices and returns', function (): void {
    ($this->makeOrder)(['customer_id' => null, 'source' => 'pos', 'invoice_number' => 'SHOP-POS-1', 'total' => 80]);
    ($this->makeOrder)(['customer_id' => $this->customer->id, 'source' => 'pos', 'invoice_number' => 'NAMED-POS-1', 'total' => 120]);
    ($this->makeOrder)(['customer_id' => null, 'type' => 'wholesale', 'invoice_number' => 'WHOLESALE-1', 'total' => 200]);
    ($this->makeOrder)(['customer_id' => null, 'source' => 'pos', 'type' => 'return', 'invoice_number' => 'SHOP-RETURN-1', 'total' => -10]);
    ($this->makeOrder)(['customer_id' => $this->customer->id, 'source' => 'pos', 'type' => 'return', 'invoice_number' => 'NAMED-RETURN-1', 'total' => -15]);

    $report = (new ReportingService($this->user))->prepare('sales', array_replace($this->filters, ['invoice_scope' => 'walk_in']));
    $rows = $report['query']->get();

    expect($rows)->toHaveCount(1)
        ->and((float) $rows->sole()->sales)->toBe(80.0)
        ->and((float) $rows->sole()->returns)->toBe(10.0)
        ->and((float) $rows->sole()->net)->toBe(70.0)
        ->and($report['notes'][0])->toContain('غير المرتبطة بزبون أو مورد مسجل');
});

test('point-of-sale reports include invoices sold from the cashier app', function (): void {
    ($this->makeOrder)(['customer_id' => null, 'source' => 'pos', 'invoice_number' => 'WEB-POS-1', 'total' => 80]);
    ($this->makeOrder)(['customer_id' => null, 'source' => 'api', 'invoice_number' => 'APP-POS-1', 'total' => 50]);
    ($this->makeOrder)(['customer_id' => null, 'source' => 'api', 'type' => 'wholesale', 'invoice_number' => 'APP-WHOLESALE-1', 'total' => 300]);
    $service = new ReportingService($this->user);

    expect((float) $service->prepare('sales', array_replace($this->filters, ['invoice_scope' => 'walk_in']))['summary']['صافي المبيعات'])->toBe(130.0)
        // By default the daily summary counts every invoice, the wholesale one included.
        ->and((float) $service->prepare('sales', $this->filters)['summary']['صافي المبيعات'])->toBe(430.0)
        ->and($service->prepare('pos-invoices', $this->filters)['query']->pluck('reference')->sort()->values()->all())->toBe(['APP-POS-1', 'WEB-POS-1'])
        ->and($service->prepare('sales', array_replace($this->filters, ['source' => 'pos', 'invoice_scope' => 'all']))['summary']['صافي المبيعات'])->toEqual(130);
});

test('the daily sales summary shows the cash of walk-in POS invoices and the receipt vouchers of each day', function (): void {
    // Walk-in POS: 80 in cash, 50 by card, and a delivery invoice whose 10 fee the delivery company keeps.
    ($this->makeOrder)(['customer_id' => null, 'source' => 'pos', 'total' => 80, 'paid_amount' => 80, 'payment_method' => 'cash']);
    ($this->makeOrder)(['customer_id' => null, 'source' => 'pos', 'total' => 50, 'paid_amount' => 50, 'payment_method' => 'card']);
    ($this->makeOrder)(['customer_id' => null, 'source' => 'pos', 'total' => 40, 'paid_amount' => 40, 'delivery_fee' => 10, 'payment_method' => 'cash']);
    // A customer's unpaid invoice is collected by receipt vouchers; a payment voucher is not a receipt.
    ($this->makeOrder)(['total' => 300]);
    ($this->makePayment)(['amount' => 120, 'payment_date' => '2026-10-15 13:00:00']);
    ($this->makePayment)(['amount' => 30, 'payment_method' => 'bank_transfer', 'payment_date' => '2026-10-15 14:00:00']);
    ($this->makePayment)(['type' => 'payment', 'amount' => 70, 'payment_date' => '2026-10-15 15:00:00']);
    ($this->makePayment)(['amount' => 999, 'payment_date' => '2026-10-21 12:00:00']);

    $report = (new ReportingService($this->user))->prepare('sales', $this->filters);
    $row = $report['query']->sole();
    expect(array_keys($report['columns']))->toBe(['day', 'invoices', 'sales', 'returns', 'net', 'pos_cash', 'receipts'])
        ->and((float) $row->net)->toBe(470.0)
        ->and((float) $row->pos_cash)->toBe(110.0)
        ->and((float) $row->receipts)->toBe(150.0)
        ->and((float) $report['summary']['كاش نقطة البيع'])->toBe(110.0)
        ->and((float) $report['summary']['صافي سندات القبض'])->toBe(150.0);

    $printed = $this->get(route('tenant.reports.print', ['report' => 'sales'] + $this->filters))->assertSuccessful()->streamedContent();
    expect($printed)->toContain('كاش نقطة البيع', 'صافي سندات القبض');
});

test('the daily sales summary can show walk-in, customer-linked or all invoices', function (): void {
    ($this->makeOrder)(['customer_id' => null, 'source' => 'pos', 'invoice_number' => 'SCOPE-WALKIN', 'total' => 80]);
    ($this->makeOrder)(['customer_id' => $this->customer->id, 'source' => 'pos', 'invoice_number' => 'SCOPE-NAMED-POS', 'total' => 120]);
    ($this->makeOrder)(['customer_id' => $this->customer->id, 'source' => 'web', 'invoice_number' => 'SCOPE-INVOICE', 'total' => 200]);
    ($this->makeOrder)(['customer_id' => $this->customer->id, 'source' => 'pos', 'type' => 'return', 'invoice_number' => 'SCOPE-NAMED-RETURN', 'total' => -15]);
    $net = fn (string $scope): float => (float) (new ReportingService($this->user))->prepare('sales', array_replace($this->filters, ['invoice_scope' => $scope]))['summary']['صافي المبيعات'];

    // The summary starts on every invoice; «all» from older links still means every invoice.
    expect($net(''))->toBe(385.0)
        ->and($net('all'))->toBe(385.0)
        ->and($net('walk_in'))->toBe(80.0)
        ->and($net('customer'))->toBe(305.0);

    Livewire::test('pages::tenant.reports.center')->set('report', 'sales')
        ->assertSeeHtml('data-report-invoice-scope')->assertSee('فواتير مربوطة بزبون')
        ->assertSeeHtml('<option value="">كل الفواتير</option><option value="walk_in">فواتير الزبون النقدي</option>')
        ->set('from', $this->filters['from'])->set('to', $this->filters['to'])
        ->call('applyFilters')
        ->assertSee('385.00')->assertSee('كل فواتير البيع المكتملة')
        ->set('invoiceScope', 'customer')->call('applyFilters')
        ->assertSee('305.00')->assertSee('المرتبطة بزبون مسجل')
        ->set('invoiceScope', 'walk_in')->call('applyFilters')
        ->assertSee('80.00')->assertSee('للزبون النقدي فقط');

    $posInvoices = fn (string $scope): array => (new ReportingService($this->user))->prepare('pos-invoices', array_replace($this->filters, ['invoice_scope' => $scope]))['query']->pluck('reference')->sort()->values()->all();
    expect($posInvoices(''))->toBe(['SCOPE-NAMED-POS', 'SCOPE-NAMED-RETURN', 'SCOPE-WALKIN'])
        ->and($posInvoices('walk_in'))->toBe(['SCOPE-WALKIN'])
        ->and($posInvoices('customer'))->toBe(['SCOPE-NAMED-POS', 'SCOPE-NAMED-RETURN']);
    Livewire::test('pages::tenant.reports.center')->set('report', 'pos-invoices')
        ->assertSeeHtml('data-report-invoice-scope')
        ->set('from', $this->filters['from'])->set('to', $this->filters['to'])
        ->set('invoiceScope', 'walk_in')->call('applyFilters')
        ->assertSee('SCOPE-WALKIN')->assertDontSee('SCOPE-NAMED-POS');
});

test('an invoice issued to a customer shows the customer, not the parcel recipient', function (): void {
    ($this->makeOrder)(['customer_id' => $this->customer->id, 'customer_name' => 'صاحب الطرد', 'source' => 'pos', 'invoice_number' => 'PARCEL-1', 'total' => 119]);
    ($this->makeOrder)(['customer_id' => null, 'customer_name' => 'مستلم نقدي', 'source' => 'pos', 'invoice_number' => 'WALKIN-NAMED', 'total' => 20]);

    $names = (new ReportingService($this->user))->prepare('pos-invoices', $this->filters)['query']->pluck('party_name', 'reference');

    expect($names['PARCEL-1'])->toBe($this->customer->name)
        ->and($names['WALKIN-NAMED'])->toBe('مستلم نقدي');
});

test('customer profit reports show each invoice profit and one line per customer', function (): void {
    $other = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'زبون ثان', 'type' => 'customer', 'code' => 'C-2']);
    $line = fn (Order $order, float $price, float $cost) => $order->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => $price, 'total_price' => $price, 'cost_price' => $cost, 'total_cost' => $cost]);
    $first = ($this->makeOrder)(['invoice_number' => 'CP-1', 'source' => 'pos', 'total' => 200, 'created_at' => '2026-10-11 10:00:00']);
    $line($first, 200, 120);
    $second = ($this->makeOrder)(['invoice_number' => 'CP-2', 'type' => 'wholesale', 'source' => 'web', 'total' => 330, 'tax_amount' => 20, 'delivery_fee' => 10, 'created_at' => '2026-10-12 10:00:00']);
    $line($second, 300, 200);
    $return = ($this->makeOrder)(['invoice_number' => 'CP-R', 'type' => 'return', 'source' => 'pos', 'total' => -50, 'created_at' => '2026-10-13 10:00:00']);
    $line($return, 50, 30);
    $line(($this->makeOrder)(['invoice_number' => 'CP-OTHER', 'customer_id' => $other->id, 'total' => 100]), 100, 90);
    ($this->makeOrder)(['invoice_number' => 'CP-WALKIN', 'customer_id' => null, 'total' => 999]);
    ($this->makeOrder)(['invoice_number' => 'CP-OUTSIDE', 'created_at' => '2026-10-25 10:00:00']);

    $invoices = (new ReportingService($this->user))->prepare('customer-invoice-profit', array_replace($this->filters, ['party_id' => $this->customer->id]));
    $rows = $invoices['query']->get()->keyBy('reference');

    expect($rows->keys()->all())->toBe(['CP-1', 'CP-2', 'CP-R'])
        ->and((float) $rows['CP-1']->revenue)->toBe(200.0)
        ->and((float) $rows['CP-1']->gross_profit)->toBe(80.0)
        ->and((float) $rows['CP-1']->profit_margin)->toBe(40.0)
        ->and((float) $rows['CP-2']->revenue)->toBe(300.0)
        ->and((float) $rows['CP-2']->gross_profit)->toBe(100.0)
        ->and((float) $rows['CP-R']->revenue)->toBe(-50.0)
        ->and((float) $rows['CP-R']->gross_profit)->toBe(-20.0)
        ->and($invoices['summary']['عدد الفواتير'])->toBe(2)
        ->and((float) $invoices['summary']['الربح'])->toBe(160.0);

    $customers = (new ReportingService($this->user))->prepare('customer-profit', $this->filters)['query']->get();

    expect($customers->pluck('party_name')->all())->toBe([$this->customer->name, 'زبون ثان'])
        ->and((int) $customers[0]->invoices)->toBe(2)
        ->and((float) $customers[0]->revenue)->toBe(450.0)
        ->and((float) $customers[0]->cost)->toBe(290.0)
        ->and((float) $customers[0]->gross_profit)->toBe(160.0)
        ->and((int) $customers[1]->invoices)->toBe(1)
        ->and((float) $customers[1]->gross_profit)->toBe(10.0);

    Livewire::test('pages::tenant.reports.center')->set('report', 'customer-profit')
        ->set('from', $this->filters['from'])->set('to', $this->filters['to'])->call('applyFilters')
        ->assertSeeHtml('data-customer-invoices-link')->assertSee('160.00')->assertSee('زبون ثان');
    Livewire::withQueryParams(['report' => 'customer-invoice-profit', 'party_id' => $other->id, 'from' => $this->filters['from'], 'to' => $this->filters['to']])
        ->test('pages::tenant.reports.center')
        ->assertSet('partyId', $other->id)->assertSee('CP-OTHER')->assertDontSee('CP-1');
});

test('point-of-sale analytics exclude invoices linked to a saved customer or supplier', function (): void {
    ($this->makeOrder)(['customer_id' => null, 'source' => 'pos', 'invoice_number' => 'SHOP-WALKIN', 'total' => 80]);
    ($this->makeOrder)(['customer_id' => $this->customer->id, 'source' => 'pos', 'invoice_number' => 'SHOP-NAMED', 'total' => 120]);

    Livewire::test('pages::tenant.reports.analytics')
        ->set('date_from', $this->filters['from'])
        ->set('date_to', $this->filters['to'])
        ->assertViewHas('stats', fn (array $stats): bool => (int) $stats['orders_count'] === 1 && (float) $stats['total'] === 80.0)
        ->assertSee('SHOP-WALKIN')
        ->assertDontSee('SHOP-NAMED');
});

test('every report renders and exports its columns without changing financial data', function (string $report): void {
    $employee = Employee::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'first_name' => 'موظف', 'last_name' => 'تقرير', 'employee_code' => 'EMP-1', 'hire_date' => '2026-01-01']);
    $period = PayrollPeriod::create(['tenant_id' => $this->tenant->id, 'title' => 'تشرين الأول', 'start_date' => '2026-10-01', 'end_date' => '2026-10-20', 'status' => 'approved']);
    EmployeePayroll::create(['employee_id' => $employee->id, 'payroll_period_id' => $period->id, 'basic_salary' => 1000, 'net_salary' => 900, 'paid_amount' => 100]);
    EmployeePayment::create(['employee_id' => $employee->id, 'payment_type' => 'payroll', 'amount' => 100, 'payment_date' => '2026-10-15']);
    ($this->makeOrder)();
    Purchase::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'supplier_id' => $this->supplier->id, 'reference_number' => 'PUR-1', 'total' => 20, 'paid_amount' => 0, 'created_at' => '2026-10-15']);
    ($this->makePayment)();
    BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'product_id' => $this->product->id, 'stock_quantity' => 2, 'alert_quantity' => 5, 'retail_price' => 20]);

    Livewire::test('pages::tenant.reports.center')->set('report', $report)->set('from', $this->filters['from'])->set('to', $this->filters['to'])
        ->set('partyId', $report === 'statement' ? $this->customer->id : null)->call('applyFilters')->assertHasNoErrors()->assertSee(ReportingService::REPORTS[$report][0])
        ->call('exportCsv')->assertFileDownloaded('report-'.$report.'-2026-10-10-2026-10-20.csv');
    expect((float) $this->customer->fresh()->opening_balance)->toBe(10.0);
})->with(array_keys(ReportingService::REPORTS));

test('report dates reject invalid and reversed ranges and recover after correction', function (): void {
    Livewire::test('pages::tenant.reports.center')->set('partyId', $this->customer->id)->set('from', '2026-10-30')->set('to', '2026-10-01')->call('applyFilters')
        ->assertHasErrors(['to'])->set('to', '2026-10-31')->call('applyFilters')->assertHasNoErrors();
});

test('statement directory lists customers and selecting one uses the selected date range', function (): void {
    $this->customer->update(['code' => 'C-LEDGER', 'phone' => '0599000000']);
    $supplier = $this->supplier;
    ($this->makeOrder)(['total' => 75, 'invoice_number' => 'LEDGER-CUSTOMER']);
    Purchase::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'supplier_id' => $supplier->id, 'reference_number' => 'LEDGER-SUPPLIER', 'total' => 25, 'paid_amount' => 0, 'created_at' => '2026-10-15']);

    Livewire::test('pages::tenant.reports.center')
        ->set('report', 'statement')
        ->set('from', '2026-10-10')
        ->set('to', '2026-10-20')
        ->assertSee('دليل الحسابات')
        ->assertSee($this->customer->name)
        ->call('selectStatementParty', $this->customer->id)
        ->assertSet('partyId', $this->customer->id)
        ->assertDontSee('LEDGER-CUSTOMER')->call('applyFilters')
        ->assertSee('LEDGER-CUSTOMER')
        ->set('statementPartyType', 'supplier')
        ->assertSee($supplier->name);
});

test('statement rows open their linked sales invoice or payment document', function (): void {
    $order = ($this->makeOrder)(['invoice_number' => 'OPEN-ORDER']);
    $payment = ($this->makePayment)(['voucher_number' => 'OPEN-PAYMENT']);

    Livewire::test('pages::tenant.reports.center')
        ->call('openStatementDocument', 1, $order->id)
        ->assertDispatched('open-statement-document', url: route('tenant.sale-invoices', ['invoice' => $order->id]), title: 'فاتورة مبيعات OPEN-ORDER')
        ->call('openStatementDocument', 5, $payment->id)
        ->assertDispatched('open-statement-document', url: route($payment->type === 'receipt' ? 'tenant.receipts' : 'tenant.payment', ['voucher' => $payment->id]));
});

test('print streams the complete report rather than just the visible page and safely escapes names', function (): void {
    $this->customer->update(['name' => '<script>unsafe</script>']);
    for ($i = 0; $i < 36; $i++) {
        ($this->makeOrder)(['invoice_number' => 'PRINT-'.$i]);
    }
    $response = $this->get(route('tenant.reports.print', ['report' => 'statement'] + array_replace($this->filters, ['party_id' => $this->customer->id])))->assertOk();
    $html = $response->streamedContent();
    expect($html)->toContain('PRINT-35')->toContain('&lt;script&gt;unsafe&lt;/script&gt;')->not->toContain('<script>unsafe</script>');
});

test('the printed statement leaves out totals notes and times and ends with the balance', function (): void {
    ($this->makeOrder)(['invoice_number' => 'STATEMENT-LAST']);
    $filters = ['report' => 'statement'] + array_replace($this->filters, ['party_id' => $this->customer->id]);
    $closing = (new ReportingService($this->user))->prepare('statement', array_replace($this->filters, ['party_id' => $this->customer->id]))['summary']['رصيد آخر الفترة'];
    $html = $this->get(route('tenant.reports.print', $filters))->assertOk()->streamedContent();

    expect($html)->toContain('الحساب: '.e($this->customer->name))->toContain('STATEMENT-LAST')
        ->toContain('الرصيد: <bdi dir="ltr">'.number_format((float) $closing, 2).'</bdi>')->toContain('data-rp-section="balance"')
        ->not->toContain('إجمالي المدين')->not->toContain('فرق المطابقة')->not->toContain('تم الإنشاء')
        ->not->toContain('data-print-section="summary"')->not->toContain('data-print-section="notes"')
        ->toMatch('/<td data-col="event_date">\d{4}-\d{2}-\d{2}<\/td>/')->not->toMatch('/<td data-col="event_date">[^<]*:/')
        ->and(strpos($html, 'data-print-section="balance"'))->toBeGreaterThan(strpos($html, '</tbody></table>'));

    $this->get(route('tenant.reports.print', $filters + ['format' => 'pdf']))->assertOk()->streamedContent();
});

test('the printable report opens a preview that chooses its sections columns and rows before printing', function (): void {
    ($this->makeOrder)(['invoice_number' => 'PREVIEW-DEBT']);
    $html = $this->get(route('tenant.reports.print', ['report' => 'balances'] + $this->filters))->assertOk()->streamedContent();

    expect($html)->toContain('data-rp-panel')->toContain('معاينة الطباعة')->toContain('window.reportPrintPreview.open()')
        ->toContain("'report-print:' + \"balances\"")->toContain('localStorage')->toContain('@media print')
        ->toContain('إخفاء الصفوف الصفرية')->toContain('data-rp-print')->toContain('data-rp-reset')->toContain('إعادة الضبط')->toContain('@page{size:A4 portrait')->toContain('td[data-num]{white-space:nowrap')->toContain('max-width:210mm;padding:10mm')->toContain('calc(320px + max(24px, (100vw - 320px - 210mm) / 2))')->not->toContain('A4 landscape')
        ->and(substr_count($html, '<aside class="rp-panel"'))->toBe(1)
        ->and($html)->toContain('    open();
})();')
        ->and($html)->toContain($this->customer->name)
        ->and($html)->toContain('التنسيق')->toContain('حجم خط الجدول')->toContain('ارتفاع السطر')->toContain('حجم العنوان')->toContain('كتابة الجدول بخط عريض')->toContain('اتجاه الورقة')
        ->toContain('data-rp-format="font" min="7" max="16" step="0.5" value="9"')->toContain('data-rp-format="row" min="1" max="12" step="1" value="3"')
        ->toContain('data-rp-format="orientation" value="landscape"')->toContain('format: readFormat()')->toContain('writeFormat(formatDefaults)');
    foreach (['header', 'summary', 'notes', 'table', 'footer'] as $section) {
        expect($html)->toContain('data-print-section="'.$section.'"')->toContain('data-rp-section="'.$section.'"');
    }
    foreach (['code', 'name', 'party_kind', 'phone', 'debit', 'credit', 'balance'] as $column) {
        expect($html)->toContain('<th data-col="'.$column.'">')->toContain('data-rp-column="'.$column.'"');
    }
    expect($html)->toContain('<td data-col="debit" data-num >')->toContain('<td data-col="name">')
        ->and(strpos($html, '<aside class="rp-panel"'))->toBeGreaterThan(strpos($html, '<td data-col="name">'.$this->customer->name));
});

test('the print preview leaves out the zero row choice and empty sections when a report has neither', function (): void {
    $html = $this->get(route('tenant.reports.print', ['report' => 'statement'] + array_replace($this->filters, ['party_id' => $this->customer->id])))->assertOk()->streamedContent();

    expect(ReportingService::isNumericColumn('debit'))->toBeTrue()->and(ReportingService::isNumericColumn('quantity'))->toBeTrue()
        ->and(ReportingService::isNumericColumn('phone'))->toBeFalse()->and(ReportingService::isNumericColumn('code'))->toBeFalse()
        ->and($html)->toContain('data-rp-panel')->toContain('<input type="checkbox" data-rp-hide-zero>');

    $definition = (new ReportingService($this->user))->prepare('balances', $this->filters);
    $definition['summary'] = [];
    $definition['notes'] = [];
    $definition['columns'] = ['name' => 'الطرف'];
    $preview = view('pages.tenant.reports.print-preview', ['report' => 'balances', 'definition' => $definition])->render();
    expect($preview)->not->toContain('data-rp-section="summary"')->not->toContain('data-rp-section="notes"')
        ->not->toContain('<input type="checkbox" data-rp-hide-zero>')->toContain('data-rp-section="table"');
});

test('CSV neutralizes spreadsheet formulas without translating product names as statuses', function (): void {
    expect(ReportingService::csvValue('name', '=HYPERLINK("bad")'))->toStartWith("'")
        ->and(ReportingService::csvValue('reference', '  +CMD'))->toStartWith("'")
        ->and(ReportingService::formatCell('name', 'paid'))->toBe('paid');
});

test('purchase-linked vouchers are not counted twice and payments without party IDs inherit their document party', function (): void {
    $purchase = Purchase::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'supplier_id' => $this->supplier->id, 'reference_number' => 'LINK-PUR', 'total' => 100, 'paid_amount' => 50, 'created_at' => '2026-10-12']);
    ($this->makePayment)(['party_id' => null, 'purchase_id' => $purchase->id, 'type' => 'payment', 'amount' => 50]);
    $service = new ReportingService($this->user);
    $supplier = $service->prepare('statement', array_replace($this->filters, ['party_id' => $this->supplier->id]));
    expect((float) $supplier['summary']['رصيد آخر الفترة'])->toBe(-150.0);
    $sale = ($this->makeOrder)(['total' => 100]);
    ($this->makePayment)(['party_id' => null, 'order_id' => $sale->id, 'amount' => 100]);
    $customer = $service->prepare('statement', array_replace($this->filters, ['party_id' => $this->customer->id]));
    expect((float) $customer['summary']['رصيد آخر الفترة'])->toBe(10.0);
});

test('search matches saved product barcodes for sales and product options without requiring a products barcode column', function (): void {
    $this->product->barcodes()->create(['tenant_id' => $this->tenant->id, 'barcode' => '000123']);
    $sale = ($this->makeOrder)();
    OrderItem::create(['tenant_id' => $this->tenant->id, 'order_id' => $sale->id, 'product_id' => $this->product->id, 'quantity' => 2.5, 'unit_price' => 40, 'total_price' => 100]);
    $report = (new ReportingService($this->user))->prepare('product-sales', array_replace($this->filters, ['search' => '000123']));
    expect($report['query']->get())->toHaveCount(1);
    expect((float) $report['summary']['الكمية'])->toBe(2.5);
    Livewire::test('pages::tenant.reports.center')->set('report', 'product-sales')->set('productSearch', '000123')->assertSee('قهوة التقارير')->assertSee('data-report-product')->call('selectReportProduct', $this->product->id)->assertSet('productId', $this->product->id);
});

test('an employee allowed to see account statements sees every branch in the statement but only their branch elsewhere', function (): void {
    $role = Role::create(['tenant_id' => $this->tenant->id, 'name' => 'Statements']);
    foreach (['reports.analytics', 'reports.sales', 'customers.statement'] as $name) {
        $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['display_name' => $name, 'group' => 'reports'])->id);
    }
    $staff = User::factory()->create(['tenant_id' => $this->tenant->id, 'role_id' => $role->id, 'branch_id' => $this->branch->id, 'is_owner' => false, 'type' => 'tenant_user']);
    ($this->makeOrder)(['invoice_number' => 'HERE-SALE', 'total' => 160]);
    ($this->makePayment)(['branch_id' => $this->otherBranch->id, 'voucher_number' => 'OTHER-BRANCH-RECEIPT', 'amount' => 160]);
    ($this->makeOrder)(['branch_id' => $this->otherBranch->id, 'customer_id' => null, 'source' => 'pos', 'invoice_number' => 'OTHER-BRANCH-SALE', 'total' => 500]);

    $statement = (new ReportingService($staff, null, false, 'statement'))->prepare('statement', array_replace($this->filters, ['party_id' => $this->customer->id]));
    expect($statement['query']->pluck('reference')->all())->toContain('HERE-SALE', 'OTHER-BRANCH-RECEIPT');
    expect((new ReportingService($staff, $this->otherBranch->id, false, 'sales'))->branchId)->toBe($this->branch->id);

    Livewire::actingAs($staff)->test('pages::tenant.reports.center', ['report' => 'statement'])
        ->assertSet('branchId', null)->assertSeeHtml('statement-branch-'.$this->otherBranch->id)
        ->call('showStatementParty', $this->customer->id)->assertSee('OTHER-BRANCH-RECEIPT')
        ->set('branchId', $this->otherBranch->id)->assertSet('branchId', $this->otherBranch->id)
        ->call('selectReport', 'sales')->assertSet('branchId', $this->branch->id)->call('applyFilters')->assertDontSee('500.00');
    $printed = $this->actingAs($staff)->get(route('tenant.reports.print', ['report' => 'statement', 'branch_id' => 0, 'party_id' => $this->customer->id] + $this->filters))
        ->assertOk()->streamedContent();
    expect($printed)->toContain('OTHER-BRANCH-RECEIPT');
});

test('a report opens the account card read-only and its edit button saves the details and the opening balance', function (): void {
    $this->customer->update(['current_balance' => 210]);
    ($this->makeOrder)();

    Livewire::test('pages::tenant.reports.center')->set('report', 'statement')
        ->set('from', $this->filters['from'])->set('to', $this->filters['to'])
        ->call('showStatementParty', $this->customer->id)
        ->assertSeeHtml('data-statement-party-details')->assertSeeHtml('data-statement-opening-edit')->assertSeeHtml('data-statement-opening-button')
        ->call('openPartyDetails', $this->customer->id)
        ->assertSet('showPartyDetails', true)->assertSet('editingPartyDetails', false)
        ->assertSeeHtml('data-report-party-card')->assertSeeHtml('data-report-party-edit')->assertDontSeeHtml('data-report-party-form')
        ->call('startPartyDetailsEdit')
        ->assertSeeHtml('data-report-party-form')->assertSeeHtml('data-report-party-opening')
        ->set('partyDetails.name', '')->call('savePartyDetails')->assertHasErrors('partyDetails.name')
        ->set('partyDetails.name', 'زبون معدّل')->set('partyDetails.phone', '0599000000')->set('partyDetails.opening_balance', '25')
        ->set('partyDetails.current_balance', 9999)
        ->call('savePartyDetails')->assertHasNoErrors()
        ->assertSet('editingPartyDetails', false)
        ->assertSeeHtml('data-report-party-card')->assertSee('زبون معدّل');

    // The opening balance moves the stored balance by the same 15; the shown current balance is never saved.
    $customer = $this->customer->fresh();
    expect($customer->name)->toBe('زبون معدّل')->and($customer->phone)->toBe('0599000000')
        ->and((float) $customer->opening_balance)->toBe(25.0)->and((float) $customer->current_balance)->toBe(225.0);
    $statement = (new ReportingService($this->user))->prepare('statement', array_replace($this->filters, ['party_id' => $this->customer->id]));
    expect((float) $statement['summary']['رصيد أول الفترة'])->toBe(25.0);

    Livewire::test('pages::tenant.reports.center')->set('report', 'balances')
        ->set('from', $this->filters['from'])->set('to', $this->filters['to'])->call('applyFilters')
        ->assertSeeHtml('data-report-party-details')
        ->call('openPartyDetails', $this->supplier->id, true)->assertSet('editingPartyDetails', true);
});

test('only users allowed to edit customers get the edit button on the report account card', function (): void {
    $role = Role::create(['tenant_id' => $this->tenant->id, 'name' => 'Report Viewers']);
    foreach (['reports.analytics', 'customers.view', 'customers.statement'] as $name) {
        $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['display_name' => $name, 'group' => 'reports'])->id);
    }
    $staff = User::factory()->create(['tenant_id' => $this->tenant->id, 'role_id' => $role->id, 'branch_id' => null, 'is_owner' => false, 'type' => 'tenant_user']);

    Livewire::actingAs($staff)->test('pages::tenant.reports.center')->set('report', 'statement')
        ->call('showStatementParty', $this->customer->id)
        ->assertSeeHtml('data-statement-party-details')->assertDontSeeHtml('data-statement-opening-button')
        ->call('openPartyDetails', $this->customer->id, true)
        ->assertSet('editingPartyDetails', false)->assertDontSeeHtml('data-report-party-edit')
        ->call('startPartyDetailsEdit')->assertForbidden();
    $otherTenant = Tenant::create(['name' => 'متجر آخر']);
    $foreign = Party::create(['tenant_id' => $otherTenant->id, 'name' => 'زبون غريب', 'type' => 'customer']);
    Livewire::test('pages::tenant.reports.center')->call('openPartyDetails', $foreign->id)->assertNotFound();
    expect((float) $this->customer->fresh()->opening_balance)->toBe(10.0);
});

test('the account statement needs the statement permission of the party type, not just viewing customers', function (): void {
    $role = Role::create(['tenant_id' => $this->tenant->id, 'name' => 'Customer Statements']);
    foreach (['reports.analytics', 'customers.view', 'suppliers.view'] as $name) {
        $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['display_name' => $name, 'group' => 'reports'])->id);
    }
    $staff = User::factory()->create(['tenant_id' => $this->tenant->id, 'role_id' => $role->id, 'branch_id' => null, 'is_owner' => false, 'type' => 'tenant_user']);
    $customerFilters = array_replace($this->filters, ['party_id' => $this->customer->id]);

    expect(ReportingService::canSeeStatement($staff))->toBeFalse()
        ->and((new ReportingService($staff, null, false))->availableReports())->not->toHaveKey('statement');
    $this->actingAs($staff)->get(route('tenant.reports.print', ['report' => 'statement'] + $customerFilters))->assertForbidden();

    $role->permissions()->attach(Permission::firstOrCreate(['name' => 'customers.statement'], ['display_name' => 'customers.statement', 'group' => 'reports'])->id);
    $staff->unsetRelation('role');
    expect(ReportingService::canSeeStatement($staff, 'customer'))->toBeTrue()
        ->and(ReportingService::canSeeStatement($staff, 'supplier'))->toBeFalse()
        ->and((new ReportingService($staff, null, false))->availableReports())->toHaveKey('statement');
    $this->actingAs($staff)->get(route('tenant.reports.print', ['report' => 'statement'] + $customerFilters))->assertOk();
    $this->actingAs($staff)->get(route('tenant.reports.print', ['report' => 'statement'] + array_replace($this->filters, ['party_id' => $this->supplier->id])))->assertForbidden();
    Livewire::actingAs($staff)->test('pages::tenant.reports.center', ['report' => 'statement'])
        ->assertSee('زبون التقرير')->assertDontSee('مورد التقرير')->assertDontSeeHtml('statement-party-type-supplier');
});

test('report permissions are enforced on livewire selection exports and direct print endpoints', function (): void {
    $role = Role::create(['tenant_id' => $this->tenant->id, 'name' => 'Sales Reports Only']);
    foreach (['reports.analytics', 'reports.sales'] as $name) {
        $role->permissions()->attach(Permission::create(['name' => $name, 'display_name' => $name, 'group' => 'reports'])->id);
    }
    $staff = User::factory()->create(['tenant_id' => $this->tenant->id, 'role_id' => $role->id, 'branch_id' => $this->branch->id, 'is_owner' => false, 'type' => 'tenant_user']);
    $definition = (new ReportingService($staff))->prepare('product-sales', $this->filters);
    expect(array_keys($definition['columns']))->toBe(['product_number', 'name', 'net_quantity', 'unit_price', 'revenue']);
    Livewire::actingAs($staff)->test('pages::tenant.reports.center')->set('report', 'product-sales')
        ->set('from', $this->filters['from'])->set('to', $this->filters['to'])->call('applyFilters')
        ->assertDontSee('تكلفة القطعة')->assertDontSee('إجمالي ربح الصنف')->assertDontSee('طريقة احتساب تكلفة الصنف');
    Livewire::actingAs($staff)->test('pages::tenant.reports.center')->assertSet('report', 'sales')->set('report', 'profit')->assertForbidden();
    $this->actingAs($staff)->get(route('tenant.reports.print', ['report' => 'payroll'] + $this->filters))->assertForbidden();
    $this->get(route('tenant.reports.print', ['report' => 'profit'] + $this->filters))->assertForbidden();
    $staff->role_id = null;
    $staff->save();
    $staff->unsetRelation('role');
    $this->actingAs($staff)->get(route('tenant.reports'))->assertForbidden();
});

test('foreign tenant branches and parties cannot be selected or exported', function (): void {
    $foreign = Tenant::create(['name' => 'متجر محجوب']);
    $branch = Branch::withoutGlobalScopes()->create(['tenant_id' => $foreign->id, 'name' => 'فرع محجوب']);
    $party = Party::create(['tenant_id' => $foreign->id, 'name' => 'طرف محجوب', 'type' => 'customer']);
    $this->get(route('tenant.reports.print', ['report' => 'sales', 'branch_id' => $branch->id] + $this->filters))->assertNotFound();
    $this->get(route('tenant.reports.print', ['report' => 'statement'] + array_replace($this->filters, ['party_id' => $party->id])))->assertNotFound();
    Livewire::test('pages::tenant.reports.center')->call('selectStatementParty', $party->id)->assertNotFound();
    $this->get(route('tenant.reports'))->assertOk()->assertDontSee('طرف محجوب');
});

test('stock movement reports preserve before after and period totals and inventory explicitly reports current value', function (): void {
    $stock = BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'product_id' => $this->product->id, 'stock_quantity' => 10, 'alert_quantity' => 5, 'retail_price' => 20]);
    $stock->decrement('stock_quantity', 2.5);
    $stock->increment('stock_quantity', 1);
    // Stock ledger triggers use the database clock rather than Carbon's test clock.
    $databaseDate = (string) DB::scalar('SELECT CURRENT_DATE');
    $filters = array_replace($this->filters, ['from' => $databaseDate, 'to' => $databaseDate]);
    $service = new ReportingService($this->user);
    $movement = $service->prepare('movements', $filters);
    $rows = $movement['query']->get();
    expect((float) $rows->last()->quantity_before)->toBe(7.5)->and((float) $rows->last()->quantity_after)->toBe(8.5);
    expect((float) $movement['summary']['إجمالي الصادر'])->toBe(2.5);
    $summary = $service->prepare('movement-summary', $filters)['query']->first();
    expect((float) $summary->net_quantity)->toBe(8.5);
    $inventory = $service->prepare('inventory', $filters);
    expect((float) $inventory['summary']['قيمة المخزون الحالي'])->toBe(7650.0);
    expect($service->prepare('inventory', array_replace($filters, ['stock_filter' => 'low']))['query']->count())->toBe(0);
});

test('item movement report carries the opening balance and shows in out running balance price and party of each document', function (): void {
    $main = BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'product_id' => $this->product->id, 'stock_quantity' => 10, 'alert_quantity' => 0, 'retail_price' => 40]);
    $other = BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->otherBranch->id, 'product_id' => $this->product->id, 'stock_quantity' => 4, 'alert_quantity' => 0, 'retail_price' => 40]);
    $sale = ($this->makeOrder)(['invoice_number' => 'CARD-SALE']);
    $sale->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id, 'quantity' => 3, 'unit_price' => 40, 'total_price' => 120, 'cost_price' => 20, 'total_cost' => 60]);
    StockMovementContext::forDocument($sale, fn () => $main->decrement('stock_quantity', 3));
    $purchase = Purchase::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'supplier_id' => $this->supplier->id, 'reference_number' => 'CARD-PURCHASE', 'total' => 100, 'paid_amount' => 0]);
    $purchase->items()->create(['product_id' => $this->product->id, 'quantity' => 5, 'unit_cost' => 20, 'subtotal' => 100]);
    StockMovementContext::forDocument($purchase, fn () => $main->increment('stock_quantity', 5));
    $otherProduct = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'صنف بلا حركة']);
    BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'product_id' => $otherProduct->id, 'stock_quantity' => 0, 'alert_quantity' => 0, 'retail_price' => 1]);
    // Stock ledger triggers use the database clock rather than Carbon's test clock.
    $databaseDate = (string) DB::scalar('SELECT CURRENT_DATE');
    $filters = array_replace($this->filters, ['from' => $databaseDate, 'to' => $databaseDate, 'product_id' => $this->product->id]);

    $definition = (new ReportingService($this->user))->prepare('movements', $filters);
    $rows = $definition['query']->get();

    expect($rows->pluck('source_type')->all())->toBe(['carried_forward', 'opening', 'opening', 'order', 'purchase'])
        ->and($rows->map(fn (object $row): float => (float) $row->stock_balance)->all())->toBe([0.0, 10.0, 14.0, 11.0, 16.0])
        ->and((float) $rows[3]->outgoing)->toBe(3.0)->and((float) $rows[3]->incoming)->toBe(0.0)
        ->and((float) $rows[3]->unit_price)->toBe(40.0)->and((float) $rows[3]->amount)->toBe(120.0)
        ->and($rows[3]->party_name)->toBe($this->customer->name)->and((int) $rows[3]->invoice_id)->toBe($sale->id)
        ->and((float) $rows[4]->incoming)->toBe(5.0)->and((float) $rows[4]->unit_price)->toBe(20.0)
        ->and($rows[4]->party_name)->toBe($this->supplier->name)->and($rows[4]->invoice_type)->toBe('purchase')
        ->and((float) $definition['summary']['رصيد أول المدة'])->toBe(0.0)
        ->and((float) $definition['summary']['رصيد آخر المدة'])->toBe(16.0);

    $mainOnly = (new ReportingService($this->user, $this->branch->id))->prepare('movements', $filters)['query']->get();
    expect($mainOnly->map(fn (object $row): float => (float) $row->stock_balance)->all())->toBe([0.0, 10.0, 7.0, 12.0]);

    $allItems = (new ReportingService($this->user))->prepare('movements', array_replace($filters, ['product_id' => null]))['query']->get();
    expect($allItems->pluck('name')->unique()->values()->all())->toBe([$this->product->name]);

    $nextDay = Carbon\Carbon::parse($databaseDate)->addDay()->toDateString();
    $later = (new ReportingService($this->user))->prepare('movements', array_replace($filters, ['from' => $nextDay, 'to' => $nextDay]));
    expect($later['query']->get()->map(fn (object $row): float => (float) $row->stock_balance)->all())->toBe([16.0])
        ->and((float) $later['summary']['رصيد أول المدة'])->toBe(16.0);

    Livewire::test('pages::tenant.reports.center')->set('report', 'movements')
        ->set('from', $databaseDate)->set('to', $databaseDate)->set('productId', $this->product->id)->call('applyFilters')
        ->assertSee('الرصيد المدوّر')->assertSee('CARD-PURCHASE')->assertSee($this->supplier->name)
        ->assertSee(route('tenant.purchase-invoices', ['purchase' => $purchase->id]));
});

test('product report separates gifted units from paid sales', function (): void {
    $sale = ($this->makeOrder)();
    OrderItem::create(['tenant_id' => $this->tenant->id, 'order_id' => $sale->id, 'product_id' => $this->product->id, 'quantity' => 2, 'unit_price' => 40, 'total_price' => 80]);
    OrderItem::create(['tenant_id' => $this->tenant->id, 'order_id' => $sale->id, 'product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 0, 'total_price' => 0, 'is_gift' => true]);
    $row = (new ReportingService($this->user))->prepare('product-sales', $this->filters)['query']->first();
    expect((float) $row->sold)->toBe(2.0)->and((float) $row->gift_quantity)->toBe(1.0)->and((float) $row->net_quantity)->toBe(3.0);
});

test('profit costing supports latest purchase and quantity weighted averages through the report end date', function (string $method, float $expectedCost): void {
    $sale = ($this->makeOrder)(['total_cost' => 35]);
    $sale->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id, 'quantity' => 5, 'unit_price' => 40, 'total_price' => 200, 'cost_price' => 7, 'total_cost' => 35]);
    foreach ([['2026-09-01', 1, 10], ['2026-10-19', 3, 20], ['2026-10-21', 50, 500]] as [$date, $quantity, $price]) {
        $purchase = Purchase::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'reference_number' => 'COST-'.$date, 'invoice_date' => $date, 'total' => $quantity * $price]);
        $purchase->items()->create(['product_id' => $this->product->id, 'quantity' => $quantity, 'unit_cost' => $price, 'subtotal' => $quantity * $price]);
    }
    $filters = $this->filters + ['cost_method' => $method];
    $service = new ReportingService($this->user, $this->branch->id, false);
    $definition = $service->prepare('product-profit', $filters);
    $row = $definition['query']->sole();
    expect((float) $row->cost)->toBe($expectedCost)->and((float) $row->gross_profit)->toBe(200 - $expectedCost)
        ->and((float) $definition['summary']['إجمالي التكلفة'])->toBe($expectedCost);
    $profit = $service->prepare('profit', $filters)['query']->get()->keyBy('label');
    expect((float) $profit['تكلفة البضاعة بعد عكس تكلفة المردود']->amount)->toBe($expectedCost);
    expect((float) $sale->fresh()->total_cost)->toBe(35.0);
})->with([['recorded', 35.0], ['latest_purchase', 100.0], ['weighted_average', 87.5]]);

test('purchase costing isolates branches tenants and deleted purchases and falls back to recorded cost', function (string $method): void {
    $sale = ($this->makeOrder)();
    $sale->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id, 'quantity' => 2, 'unit_price' => 40, 'total_price' => 80, 'cost_price' => 7, 'total_cost' => 14]);
    $otherTenant = Tenant::create(['name' => 'متجر آخر']);
    $foreignBranch = Branch::create(['tenant_id' => $otherTenant->id, 'name' => 'فرع آخر']);
    $foreignProduct = Product::create(['tenant_id' => $otherTenant->id, 'name' => $this->product->name, 'cost_price' => 900]);
    foreach ([[$this->tenant->id, $this->otherBranch->id, null], [$otherTenant->id, $foreignBranch->id, null], [$this->tenant->id, $this->branch->id, now()]] as [$tenant, $branch, $deleted]) {
        $purchase = Purchase::withoutEvents(fn () => Purchase::create(['tenant_id' => $tenant, 'branch_id' => $branch, 'reference_number' => 'EXCLUDED-'.str()->uuid(), 'invoice_date' => '2026-10-10', 'total' => 900, 'deleted_at' => $deleted]));
        $purchase->items()->create(['product_id' => $tenant === $otherTenant->id ? $foreignProduct->id : $this->product->id, 'quantity' => 1, 'unit_cost' => 900, 'subtotal' => 900]);
    }
    $filters = $this->filters + ['cost_method' => $method];
    $row = (new ReportingService($this->user, $this->branch->id, false))->prepare('product-profit', $filters)['query']->sole();
    expect((float) $row->cost)->toBe(14.0);
    $row = (new ReportingService($this->user, null, false))->prepare('product-profit', $filters)['query']->sole();
    expect((float) $row->cost)->toBe(1800.0);
})->with(['latest_purchase', 'weighted_average']);

test('purchase based costs include gifts and reverse fractional sales returns', function (string $method): void {
    $purchase = Purchase::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'reference_number' => 'FRACTION', 'invoice_date' => '2026-10-01', 'total' => 30]);
    $purchase->items()->create(['product_id' => $this->product->id, 'quantity' => 2.5, 'unit_cost' => 12, 'subtotal' => 30]);
    foreach ([[false, 2.5, 100, false], [false, 1, 0, true], [true, -0.5, -20, false]] as [$returned, $quantity, $total, $gift]) {
        $order = ($this->makeOrder)(['type' => $returned ? 'return' : 'pos']);
        $order->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id, 'quantity' => $quantity, 'unit_price' => $gift ? 0 : 40, 'total_price' => $total, 'cost_price' => 7, 'total_cost' => $quantity * 7, 'is_gift' => $gift]);
    }
    $row = (new ReportingService($this->user))->prepare('product-profit', $this->filters + ['cost_method' => $method])['query']->sole();
    expect((float) $row->cost)->toBe(36.0)->and((float) $row->gross_profit)->toBe(44.0);
})->with(['latest_purchase', 'weighted_average']);

test('costing choice is validated and shared by the report screen print and csv export', function (): void {
    Livewire::test('pages::tenant.reports.center')->set('report', 'product-profit')->set('costMethod', 'weighted_average')
        ->set('from', $this->filters['from'])->set('to', $this->filters['to'])->call('applyFilters')
        ->assertSee('متوسط أسعار الشراء المرجّح بالكميات')->assertSee('cost_method=weighted_average')
        ->call('exportCsv')->assertFileDownloaded('report-product-profit-2026-10-10-2026-10-20.csv');
    $response = $this->get(route('tenant.reports.print', ['report' => 'product-profit', 'cost_method' => 'weighted_average'] + $this->filters))->assertSuccessful();
    expect($response->streamedContent())->toContain('متوسط أسعار الشراء المرجّح بالكميات');
    expect(fn () => (new ReportingService($this->user))->prepare('profit', $this->filters + ['cost_method' => 'invalid']))->toThrow(ValidationException::class);
});

test('statement directory starts with all parties and supports keyboard navigation into the ledger', function (): void {
    ($this->makeOrder)(['invoice_number' => 'KEYBOARD-ROW']);
    $component = Livewire::test('pages::tenant.reports.center')->set('report', 'statement')
        ->set('from', '2026-10-10')->set('to', '2026-10-20')
        ->assertSet('statementPartyType', 'all')
        ->assertSee($this->customer->name)->assertSee($this->supplier->name)
        ->assertSeeHtml('data-statement-party')
        ->assertSeeHtml('data-statement-directory-end')
        ->assertSee('نهاية قائمة الحسابات')
        ->assertSee('تقارير الحسابات')->assertSee('المبيعات')->assertSee('المشتريات')
        ->assertSeeHtml('reports-account-sidebar')->assertSeeHtml('reports-category-tabs')
        ->assertSeeHtml('x-on:keydown.arrow-left.prevent="toStatement()"')
        ->call('selectStatementParty', $this->customer->id)
        ->assertSeeHtml('data-selected="true"')->assertDontSee('KEYBOARD-ROW')
        ->call('showStatementParty', $this->customer->id)
        ->assertSeeHtml('x-on:keydown.arrow-right.prevent="toParties()"')
        ->assertSeeHtml('data-statement-row tabindex="0"')
        ->assertSeeHtml('data-statement-filter-panel')
        ->assertDontSeeHtml('reports-ledger-footer')
        ->assertSee('KEYBOARD-ROW');

    $html = $component->html();
    expect(substr_count($html, 'x-on:keydown.enter.prevent="$el.click()"'))->toBeGreaterThan(0)
        ->and(strpos($html, 'statement-party-type-all'))->toBeLessThan(strpos($html, 'statement-party-type-customer'))
        ->and(strpos($html, 'statement-party-type-customer'))->toBeLessThan(strpos($html, 'statement-party-type-supplier'));
});

test('report pages enable arrow key navigation across their tables', function (): void {
    ($this->makeOrder)(['invoice_number' => 'ARROW-ROW']);

    Livewire::test('pages::tenant.reports.center')->set('report', 'sales')->set('from', '2026-10-10')->set('to', '2026-10-20')
        ->assertSeeHtml('data-keyboard-tables');
    Livewire::test('pages::tenant.reports.analytics')->assertSeeHtml('data-keyboard-tables');

    $script = file_get_contents(resource_path('js/table-keyboard.js'));
    expect(file_get_contents(resource_path('js/app.js')))->toContain("import './table-keyboard.js';")
        ->and($script)->toContain('ArrowDown', 'ArrowUp', 'Home', 'End', "event.key === 'Enter'", 'event.defaultPrevented', 'data-statement-row');
});

test('the stagnant items report lists stock that did not sell in the period with its last sale', function (): void {
    $stock = function (string $name, float $quantity, ?Branch $branch = null): BranchProduct {
        $product = Product::create(['tenant_id' => $this->tenant->id, 'name' => $name, 'cost_price' => 10]);

        return BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => ($branch ?? $this->branch)->id, 'product_id' => $product->id, 'stock_quantity' => $quantity, 'retail_price' => 15]);
    };
    $selling = $stock('صنف يُباع', 10);
    $order = ($this->makeOrder)();
    StockMovementContext::forDocument($order, fn () => $selling->decrement('stock_quantity', 2));
    $neverSold = $stock('صنف لم يُبع أبداً', 5);
    $oldSale = $stock('صنف بيع قديماً', 3);
    DB::table('stock_movements')->insert(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'product_id' => $oldSale->product_id,
        'branch_product_id' => $oldSale->id, 'quantity_before' => 4, 'quantity_after' => 3, 'quantity' => -1, 'source_type' => 'order', 'created_at' => '2026-01-05 10:00:00']);
    $stock('صنف نافد', 0);
    $stock('صنف في فرع آخر', 7, $this->otherBranch);
    // Stock movements are stamped by the database clock, so the period follows the real date.
    $filters = array_replace($this->filters, ['from' => date('Y-m-d', strtotime('-1 day')), 'to' => date('Y-m-d', strtotime('+1 day'))]);

    $definition = (new ReportingService($this->user, $this->branch->id))->prepare('stagnant', $filters);
    $rows = $definition['query']->get()->keyBy('name');

    expect($rows->keys()->all())->toBe(['صنف لم يُبع أبداً', 'صنف بيع قديماً'])
        ->and($rows['صنف لم يُبع أبداً']->last_sale_at)->toBeNull()
        ->and((string) $rows['صنف بيع قديماً']->last_sale_at)->toStartWith('2026-01-05')
        ->and($definition['summary']['عدد الأصناف الراكدة'])->toBe(2)
        ->and($definition['summary']['قيمة المخزون الراكد'])->toBe(80.0)
        ->and((new ReportingService($this->user))->prepare('stagnant', $filters)['query']->count())->toBe(3);
});

test('the employees report ranks staff by net revenue and counts returns against whoever recorded them', function (): void {
    $cashier = User::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'tenant_user', 'name' => 'سامي الكاشير']);
    $rep = User::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'tenant_user', 'name' => 'خالد المندوب']);
    ($this->makeOrder)(['created_by' => $cashier->id, 'subtotal' => 100, 'total' => 100, 'total_cost' => 60]);
    ($this->makeOrder)(['created_by' => $cashier->id, 'subtotal' => 50, 'total' => 50, 'total_cost' => 30]);
    ($this->makeOrder)(['created_by' => $rep->id, 'subtotal' => 400, 'total' => 400, 'total_cost' => 250]);
    $return = ($this->makeOrder)(['created_by' => $rep->id, 'type' => 'return', 'subtotal' => -40, 'total' => -40, 'total_cost' => -25]);
    $return->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id, 'quantity' => -1, 'unit_price' => 40, 'total_price' => -40, 'cost_price' => 25, 'total_cost' => -25]);
    ($this->makeOrder)(['created_by' => $cashier->id, 'created_at' => '2026-09-01 10:00:00', 'subtotal' => 999, 'total' => 999]);

    $definition = (new ReportingService($this->user))->prepare('employees', $this->filters);
    $rows = $definition['query']->get();

    expect($rows->pluck('employee_name')->all())->toBe(['خالد المندوب', 'سامي الكاشير'])
        ->and((int) $rows[0]->invoices)->toBe(1)
        ->and((float) $rows[0]->revenue)->toBe(360.0)
        ->and((float) $rows[0]->gross_profit)->toBe(135.0)
        ->and((int) $rows[1]->invoices)->toBe(2)
        ->and((float) $rows[1]->revenue)->toBe(150.0)
        ->and((float) $rows[1]->average_invoice)->toBe(75.0)
        ->and($definition['summary']['عدد الموظفين'])->toBe(2);
});

test('the analytics cards link to the report behind each number, and the reports centre opens on that period', function (): void {
    $seller = User::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'tenant_user', 'name' => 'منى البائعة']);
    ($this->makeOrder)(['created_by' => $seller->id, 'created_at' => now()->toDateTimeString()]);

    Livewire::test('pages::tenant.reports.analytics')
        ->set('date_from', '2026-10-01')->set('date_to', '2026-10-31')
        ->assertSee('data-kpi-link="profit"', false)
        ->assertSee(route('tenant.reports', ['report' => 'profit', 'from' => '2026-10-01', 'to' => '2026-10-31']))
        ->assertSee(route('tenant.reports', ['report' => 'balances', 'from' => '2026-10-01', 'to' => '2026-10-31']))
        ->assertSee('data-top-employees', false)
        ->assertSee('منى البائعة');

    Livewire::withQueryParams(['report' => 'profit', 'from' => '2026-10-01', 'to' => '2026-10-31', 'branch_id' => $this->branch->id])
        ->test('pages::tenant.reports.center')
        ->assertSet('from', '2026-10-01')->assertSet('to', '2026-10-31')->assertSet('branchId', $this->branch->id);
});

test('report dates change independently and an inverted range is rejected with arabic field names', function (): void {
    Livewire::withQueryParams(['report' => 'movements', 'from' => '2026-10-01', 'to' => '2026-10-31', 'branch_id' => $this->branch->id])
        ->test('pages::tenant.reports.center')
        ->assertSeeHtml('data-report-date-from')
        ->assertDontSeeHtml('$wire.to = $event.target.value')
        ->assertDontSeeHtml('$wire.from = $event.target.value')
        ->set('from', '2026-10-05')
        ->assertSet('to', '2026-10-31')
        ->set('to', '2026-10-20')
        ->assertSet('from', '2026-10-05');

    expect(fn () => (new ReportingService($this->user, $this->branch->id))->prepare('movements', array_replace($this->filters, ['from' => '2026-11-24', 'to' => '2026-11-16'])))
        ->toThrow(ValidationException::class, 'إلى تاريخ');
});

test('pos invoices report lists each pos invoice of the day and opens it', function (): void {
    $walkIn = ($this->makeOrder)(['invoice_number' => 'POS-WALKIN', 'source' => 'pos', 'customer_id' => null, 'total' => 120, 'paid_amount' => 120, 'created_by' => $this->user->id, 'created_at' => '2026-10-15 09:00:00']);
    $registered = ($this->makeOrder)(['invoice_number' => 'POS-CUSTOMER', 'source' => 'pos', 'total' => 80, 'created_at' => '2026-10-15 10:00:00']);
    ($this->makeOrder)(['invoice_number' => 'POS-RETURN', 'source' => 'pos', 'customer_id' => null, 'type' => 'return', 'total' => -20, 'created_at' => '2026-10-15 11:00:00']);
    ($this->makeOrder)(['invoice_number' => 'POS-OTHER-DAY', 'source' => 'pos', 'created_at' => '2026-10-16 09:00:00']);
    ($this->makeOrder)(['invoice_number' => 'NOT-POS', 'source' => 'web', 'created_at' => '2026-10-15 09:30:00']);
    ($this->makeOrder)(['invoice_number' => 'POS-CANCELLED', 'source' => 'pos', 'status' => 'cancelled', 'created_at' => '2026-10-15 09:40:00']);
    $filters = array_replace($this->filters, ['from' => '2026-10-15', 'to' => '2026-10-15']);

    $definition = (new ReportingService($this->user, $this->branch->id))->prepare('pos-invoices', $filters);
    $rows = $definition['query']->get();
    expect($rows->pluck('reference')->all())->toBe(['POS-WALKIN', 'POS-CUSTOMER', 'POS-RETURN'])
        ->and($rows->pluck('party_name')->all())->toBe(['زبون نقدي', $this->customer->name, 'زبون نقدي'])
        ->and($rows->pluck('kind')->all())->toBe(['بيع', 'بيع', 'مرتجع'])
        ->and($rows->first()->cashier_name)->toBe($this->user->name)
        ->and((float) $rows->last()->total)->toBe(-20.0)
        ->and($definition['summary']['عدد فواتير البيع'])->toBe(2)
        ->and((float) $definition['summary']['صافي المبيعات'])->toBe(180.0);

    Livewire::test('pages::tenant.reports.center')->set('report', 'pos-invoices')
        ->set('from', '2026-10-15')->set('to', '2026-10-15')->set('branchId', $this->branch->id)->call('applyFilters')
        ->assertSee('POS-WALKIN')->assertDontSee('POS-OTHER-DAY')->assertDontSee('NOT-POS')
        // The invoice opens in a new browser tab next to the report.
        ->assertSeeHtml('target="_blank" rel="noopener" href="'.e(route('tenant.pos', ['invoice' => $walkIn->id])).'"')->assertSee('POS-WALKIN ↗')
        ->assertSee(route('tenant.pos', ['invoice' => $walkIn->id]))->assertSee(route('tenant.pos', ['invoice' => $registered->id]));

    Livewire::test('pages::tenant.reports.center')->set('report', 'sales')
        ->set('from', '2026-10-10')->set('to', '2026-10-20')->set('branchId', $this->branch->id)->call('applyFilters')
        ->assertSeeHtml(e(route('tenant.reports', ['report' => 'pos-invoices', 'from' => '2026-10-15', 'to' => '2026-10-15', 'branch_id' => $this->branch->id])));
});

test('report center navigation groups preserve report selection dates and permissions', function (): void {
    $page = Livewire::test('pages::tenant.reports.center')->assertSeeHtml('reports-category-tabs')->assertSeeHtml('reports-subnavigation')
        ->assertSeeHtml('wire:click="selectReportGroup(\'الحسابات\')"')->assertSeeHtml('reports-report-tabs')
        ->assertSee('reports-account-directory', false)->set('from', '2026-10-10')->call('selectReportGroup', 'المشتريات')->assertSet('report', 'purchases')->assertSet('from', '2026-10-10');
    $page->call('selectReportGroup', 'المخزون')->assertSet('report', 'product-history')->assertSet('from', '2026-10-10')
        ->call('selectReport', 'inventory')->assertSet('report', 'inventory');
    $page->call('setPeriod', 'last-30')->assertSet('from', '2026-10-01')->assertSet('to', '2026-10-30');
    $page->set('search', 'قهوة')->set('stockFilter', 'low')->call('resetFilters')->assertSet('search', '')->assertSet('stockFilter', 'all');
    Livewire::test('pages::tenant.reports.center')->call('selectReport', 'unknown')->assertForbidden();
    Livewire::test('pages::tenant.reports.center')->call('selectReportGroup', 'unknown')->assertForbidden();
});

test('report navigation only exposes permitted groups and rejects unauthorized actions', function (): void {
    $role = Role::create(['tenant_id' => $this->tenant->id, 'name' => 'Report navigation sales only']);
    foreach (['reports.analytics', 'reports.sales'] as $name) {
        $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['display_name' => $name, 'group' => 'reports'])->id);
    }
    $staff = User::factory()->create(['tenant_id' => $this->tenant->id, 'role_id' => $role->id, 'branch_id' => $this->branch->id, 'is_owner' => false, 'type' => 'tenant_user']);
    Livewire::actingAs($staff)->test('pages::tenant.reports.center')->assertDontSee('report-menu-payroll', false)
        ->assertDontSee('report-menu-profit', false)->call('selectReportGroup', 'الموظفون')->assertForbidden();
    Livewire::actingAs($staff)->test('pages::tenant.reports.center')->call('selectReport', 'profit')->assertForbidden();
});

test('report center shows the actual selected account statement in the redesigned layout', function (): void {
    ($this->makeOrder)(['invoice_number' => 'REPORT-DESIGN-01']);
    ($this->makePayment)();
    $page = Livewire::test('pages::tenant.reports.center')->call('showStatementParty', $this->customer->id)
        ->assertSee('REPORT-DESIGN-01')->assertDontSee('reports-result-heading', false)->assertDontSee('كشف حساب: ')->assertSee('طباعة التقرير')->assertSee('تصدير Excel')->assertSee('تصدير PDF');
    if ($previewPath = getenv('CODEX_REPORT_PREVIEW')) {
        $manifest = json_decode(file_get_contents(public_path('build/manifest.json')), true);
        $css = file_get_contents(public_path('build/'.$manifest['resources/css/app.css']['file']));
        $markup = preg_replace('/<script\b[^>]*>[\s\S]*?<\/script>/i', '', $page->html());
        file_put_contents($previewPath, '<!doctype html><html lang="ar" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>'.$css.'</style><body>'.$markup.'</body></html>');
    }
});

test('statements of a supplier who also buys from the store match the recorded balance and open legacy invoice payments as receipts', function (): void {
    // Opening 100 owed to the supplier; a 600 sale paid at the till without a voucher; an unpaid 1800 sale; an unpaid 112 purchase.
    $paidSaleOrder = ($this->makeOrder)(['customer_id' => $this->supplier->id, 'invoice_number' => 'SUP-SALE-PAID', 'total' => 600, 'paid_amount' => 600, 'type' => 'wholesale']);
    ($this->makeOrder)(['customer_id' => $this->supplier->id, 'invoice_number' => 'SUP-SALE-OPEN', 'total' => 1800, 'type' => 'wholesale']);
    Purchase::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'supplier_id' => $this->supplier->id, 'reference_number' => 'SUP-PUR', 'total' => 112, 'paid_amount' => 0, 'created_at' => '2026-10-16']);
    ($this->makeOrder)(['customer_id' => $this->supplier->id, 'invoice_number' => 'SUP-DRAFT', 'total' => 999, 'status' => 'pending']);
    // As the app records it for a supplier: positive means we owe them.
    $this->supplier->update(['current_balance' => 100 + 112 - 1800]);

    $component = Livewire::test('pages::tenant.customers.index')->call('openStatementModal', $this->supplier->id)
        ->assertDontSee('يوجد اختلاف في الرصيد')->assertSee('سند قبض — فاتورة المبيعات #SUP-SALE-PAID');
    $statement = (fn () => $this->buildStatementData($this->selectedPartyForStatement))->call($component->instance());
    expect($statement['final_balance'])->toBe(-1588.0)->and($statement['difference'])->toBe(0.0)
        ->and($statement['transactions']->pluck('description')->implode('|'))->not->toContain('SUP-DRAFT');

    $report = (new ReportingService($this->user))->prepare('statement', array_replace($this->filters, ['party_id' => $this->supplier->id]));
    $rows = $report['query']->get();
    $paidSale = $rows->where('reference', 'SUP-SALE-PAID');
    expect($paidSale->pluck('debit')->map(fn ($value): float => (float) $value)->max())->toBe(600.0)
        ->and($paidSale->pluck('credit')->map(fn ($value): float => (float) $value)->max())->toBe(600.0)
        ->and($paidSale->pluck('description')->all())->toBe(['فاتورة مبيعات', 'سند قبض'])
        ->and((float) $report['summary']['رصيد آخر الفترة'])->toBe(1588.0)
        ->and((float) $report['summary']['فرق المطابقة الحالي'])->toBe(0.0);

    $page = Livewire::test('pages::tenant.reports.center')->call('openStatementDocument', 6, $paidSale->last()->source_id);
    $receipt = Payment::query()->where('tenant_id', $this->tenant->id)->where('order_id', $paidSaleOrder->id)->where('type', 'receipt')->sole();

    $page->assertDispatched('open-statement-document', url: route('tenant.receipts', ['voucher' => $receipt->id]), title: 'سند قبض '.$receipt->voucher_number);
});

test('customer statement dialog keeps all balance columns and responsive transaction cards', function (): void {
    ($this->makeOrder)(['invoice_number' => 'CUSTOMER-STMT-01']);
    ($this->makePayment)();
    $page = Livewire::test('pages::tenant.customers.index')->call('openStatementModal', $this->customer->id)
        ->assertSee('CUSTOMER-STMT-01')->assertSee('customer-statement-dialog', false)->assertSee('data-label="الرصيد"', false)
        ->assertSee('الإجمالي مع الرصيد الافتتاحي')->assertSee('طباعة حرارية')->assertSee('إرسال واتساب');
    $html = $page->html();
    expect($html)->toContain('aria-labelledby="customer-statement-title"')->toContain('data-label="مدين" dir="ltr"')
        ->toContain('data-label="دائن" dir="ltr"');
    if ($previewPath = getenv('CODEX_CUSTOMER_STATEMENT_PREVIEW')) {
        $manifest = json_decode(file_get_contents(public_path('build/manifest.json')), true);
        $css = file_get_contents(public_path('build/'.$manifest['resources/css/app.css']['file']));
        $markup = preg_replace('/<script\b[^>]*>[\s\S]*?<\/script>/i', '', $html);
        file_put_contents($previewPath, '<!doctype html><html lang="ar" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>'.$css.'</style><body>'.$markup.'</body></html>');
    }
    $page->call('closeStatementModal')->assertSet('showStatementModal', false)->assertDontSee('customer-statement-dialog', false);
});

test('parties list and statement rows can be walked with the arrow keys', function (): void {
    ($this->makeOrder)(['invoice_number' => 'ARROW-ORDER']);
    Livewire::test('pages::tenant.customers.index')
        ->assertSee('data-party-row="'.$this->customer->id.'"', false)
        ->assertSeeHtml('data-bold-rows')
        ->assertSeeHtml('data-party-type-badge')
        ->assertSeeHtml('focus:[&>td_*:not([data-party-type-badge])]:text-white!')
        ->assertSeeHtml('group-focus:bg-white!')
        ->assertSee('x-on:keydown.arrow-down.prevent', false)
        ->call('openStatementModal', $this->customer->id)
        ->assertSee('data-statement-row', false)
        ->call('closeStatementModal')
        ->assertDispatched('statement-closed', id: $this->customer->id);
});

test('customer statement totals include the opening balance and the delivery company gets no fee line', function (): void {
    $order = ($this->makeOrder)(['invoice_number' => 'TOTALS-ORDER']);
    $page = Livewire::test('pages::tenant.customers.index')->call('openStatementModal', $this->customer->id);
    $totals = str($page->html())->after('data-statement-totals')->before('</tfoot>')->toString();
    $expectedDebit = number_format(10 + max(0, (float) $order->total - (float) $order->delivery_fee), 2);
    expect($totals)->toContain($expectedDebit);

    $courier = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'شركة توصيل', 'type' => 'supplier']);
    $order->forceFill(['delivery_party_id' => $courier->id, 'delivery_fee' => 5])->save();
    Livewire::test('pages::tenant.customers.index')->call('openStatementModal', $courier->id)
        ->assertDontSee('رسوم توصيل')->assertDontSee('TOTALS-ORDER');
});

test('statement stays empty until explicitly displayed and clears when selecting another account or period', function (): void {
    ($this->makeOrder)(['invoice_number' => 'EXPLICIT-STATEMENT']);
    $page = Livewire::test('pages::tenant.reports.center')
        ->assertSeeHtml('data-statement-pending')->assertDontSee('EXPLICIT-STATEMENT')
        ->assertViewHas('printUrl', null)
        ->call('applyFilters')->assertHasErrors('partyId')
        ->call('selectStatementParty', $this->customer->id)->assertHasNoErrors()
        ->assertSeeHtml('data-selected="true"')->assertDontSee('EXPLICIT-STATEMENT')
        ->assertSeeHtml('wire:keydown.enter.prevent.stop="showStatementParty('.$this->customer->id.')"')
        ->assertSeeHtml('wire:click="showStatementParty('.$this->customer->id.')"')
        ->assertSeeHtml('x-on:statement-shown.window')
        ->call('applyFilters')->assertSee('EXPLICIT-STATEMENT')->assertViewHas('statementReady', true)
        ->call('selectStatementParty', $this->supplier->id)->assertDontSee('EXPLICIT-STATEMENT')
        ->assertViewHas('statementReady', false)->assertViewHas('printUrl', null)
        ->call('showStatementParty', $this->customer->id)->assertSee('EXPLICIT-STATEMENT')->assertDispatched('statement-shown')
        ->call('setPeriod', 'today')->assertDontSee('EXPLICIT-STATEMENT')->assertViewHas('statementReady', false)
        ->call('resetFilters')->assertSet('partyId', null)->assertSet('appliedStatementSignature', null);
});

test('statement directory filters nonzero customer and supplier balances without loading a statement', function (): void {
    $this->customer->update(['current_balance' => 45]);
    $this->supplier->update(['current_balance' => -12]);
    $zero = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'حساب مسدد', 'type' => 'both', 'current_balance' => 0]);
    $other = Party::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->otherBranch->id, 'name' => 'حساب فرع آخر', 'type' => 'customer', 'current_balance' => 50]);
    Livewire::test('pages::tenant.reports.center')->set('branchId', $this->branch->id)
        ->assertSee($zero->name)->set('statementBalanceFilter', 'nonzero')
        ->assertSee($this->customer->name)->assertSee($this->supplier->name)->assertDontSee($zero->name)->assertDontSee($other->name)
        ->set('statementPartyType', 'customer')->assertSee($this->customer->name)->assertDontSee($this->supplier->name)
        ->set('statementPartyType', 'supplier')->assertSee($this->supplier->name)->assertDontSee($this->customer->name)
        ->set('partySearch', 'غير موجود')->assertDontSee($this->supplier->name)
        ->assertViewHas('statementReady', false)->assertViewHas('rows', fn ($rows): bool => $rows->isEmpty());
});

test('statement cannot be exported or loaded through a query string before explicit display', function (): void {
    ($this->makeOrder)(['invoice_number' => 'UNREQUESTED-STATEMENT']);
    Livewire::withQueryParams(['party_id' => $this->customer->id])->test('pages::tenant.reports.center')
        ->assertSet('partyId', $this->customer->id)->assertDontSee('UNREQUESTED-STATEMENT')
        ->assertViewHas('printUrl', null)->call('exportCsv')->assertStatus(422);
});

test('statement purchase returns open loaded on the purchase returns page', function (): void {
    $return = PurchaseReturn::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'supplier_id' => $this->supplier->id, 'reference_number' => 'OPEN-PRET', 'total' => 20, 'created_at' => '2026-10-17']);
    $url = route('tenant.purchase-returns', ['return' => $return->id]);

    Livewire::test('pages::tenant.reports.center')->call('openStatementDocument', 4, $return->id)
        ->assertDispatched('open-statement-document', url: $url, title: 'مردود مشتريات OPEN-PRET');
    $this->get($url)->assertOk()->assertSee('OPEN-PRET');
});

test('the parties list can show every party on one page', function (): void {
    foreach (range(1, 12) as $index) {
        Party::create(['tenant_id' => $this->tenant->id, 'name' => 'طرف القائمة '.$index, 'type' => 'customer']);
    }

    $paged = Livewire::test('pages::tenant.customers.index')->assertSeeHtml('<option value="0">');
    expect(substr_count($paged->html(), 'data-party-row="'))->toBe(10);

    $all = Livewire::test('pages::tenant.customers.index')->set('perPage', 0);
    expect(substr_count($all->html(), 'data-party-row="'))->toBe(Party::query()->where('tenant_id', $this->tenant->id)->count());
});

test('customers and suppliers cannot be deleted, only deactivated', function (): void {
    Livewire::test('pages::tenant.customers.index')
        ->assertDontSeeHtml('wire:click="deleteParty(')
        ->assertSeeHtml('title="تعطيل"')
        ->call('deleteParty', $this->customer->id);

    expect(Party::query()->whereKey($this->customer->id)->exists())->toBeTrue();
});

test('the statement shows the paid part of each invoice only when «المدفوع من الفاتورة» is ticked', function (): void {
    ($this->makeOrder)(['invoice_number' => 'PAID-PART-01', 'total' => 300, 'paid_amount' => 120]);
    ($this->makeOrder)(['invoice_number' => 'PAID-PART-RETURN', 'type' => 'return', 'total' => -50, 'paid_amount' => 0]);

    Livewire::test('pages::tenant.reports.center')->call('showStatementParty', $this->customer->id)
        ->assertSeeHtml('data-statement-invoice-paid-toggle')
        ->assertSee('PAID-PART-01')->assertDontSeeHtml('data-statement-invoice-paid>')
        ->set('showInvoicePaid', true)
        ->assertSeeHtml('data-statement-invoice-paid>(مدفوع 120.00)')
        ->assertSeeHtmlInOrder(['PAID-PART-01', 'فاتورة مبيعات', '(مدفوع 120.00)'])
        ->call('resetFilters')->assertSet('showInvoicePaid', false);

    Purchase::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'supplier_id' => $this->supplier->id, 'reference_number' => 'PAID-PURCHASE', 'total' => 400, 'paid_amount' => 150, 'created_at' => now()]);

    Livewire::test('pages::tenant.reports.center')->set('showInvoicePaid', true)->call('showStatementParty', $this->supplier->id)
        ->assertSeeHtmlInOrder(['PAID-PURCHASE', 'فاتورة مشتريات', '(مدفوع 150.00)']);
});

test('«بيانات التوصيل» shows each delivery invoice recipient in the statement and the POS invoices report', function (): void {
    $company = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'شركة السهم للتوصيل', 'type' => 'supplier']);
    ($this->makeOrder)(['invoice_number' => 'DELIVERY-01', 'total' => 210, 'delivery_fee' => 10, 'delivery_party_id' => $company->id,
        'customer_name' => 'نعمة البدوي', 'customer_phone' => '0505210395', 'customer_address' => 'الداخل جسر الزرقاء']);
    ($this->makeOrder)(['invoice_number' => 'PLAIN-01', 'customer_name' => 'زبون التقرير']);

    Livewire::test('pages::tenant.reports.center')->call('showStatementParty', $this->customer->id)
        ->assertSeeHtml('data-report-delivery-toggle')->assertDontSeeHtml('data-statement-invoice-delivery>')
        ->set('showDeliveryDetails', true)
        ->assertSeeHtml('data-statement-invoice-delivery>🚚 نعمة البدوي · 0505210395 · الداخل جسر الزرقاء · شركة السهم للتوصيل · رسوم 10.00')
        ->assertSeeHtmlInOrder(['DELIVERY-01', 'نعمة البدوي', 'PLAIN-01'])
        ->call('resetFilters')->assertSet('showDeliveryDetails', false);

    $html = Livewire::test('pages::tenant.reports.center')->set('from', '2026-10-01')->set('to', '2026-10-31')
        ->call('selectReport', 'pos-invoices')->set('showDeliveryDetails', true)->html();
    expect($html)->toContain('data-report-delivery-toggle', 'بيانات التوصيل', 'نعمة البدوي · 0505210395')
        ->and(substr_count($html, 'شركة السهم للتوصيل'))->toBe(1);
});

test('a customer balance includes a voucher another employee saved in another branch, like the statement', function (): void {
    $this->customer->update(['branch_id' => $this->branch->id]);
    ($this->makeOrder)(['total' => 70, 'subtotal' => 70]);
    ($this->makePayment)(['branch_id' => $this->otherBranch->id, 'amount' => 30, 'voucher_number' => 'OTHER-BRANCH-RCP']);

    $statement = (new ReportingService($this->user, null, false))->prepare('statement', array_replace($this->filters, ['party_id' => $this->customer->id]));
    $balances = (new ReportingService($this->user, $this->branch->id, false))->prepare('balances', $this->filters);
    $row = $balances['query']->get()->firstWhere('id', $this->customer->id);

    expect((float) $statement['summary']['رصيد آخر الفترة'])->toBe(50.0)
        ->and((float) $row->balance)->toBe(50.0)
        ->and((new ReportingService($this->user, $this->otherBranch->id, false))->prepare('balances', $this->filters)['query']->pluck('id')->all())
        ->not->toContain($this->customer->id);
});

test('statement directory loads more parties on scroll instead of previous and next pages', function (): void {
    for ($index = 1; $index <= 45; $index++) {
        Party::create(['tenant_id' => $this->tenant->id, 'name' => sprintf('زبون متتابع %02d', $index), 'type' => 'customer']);
    }

    $component = Livewire::test('pages::tenant.reports.center')->set('report', 'statement')->set('statementPartyType', 'customer')
        ->assertSee('زبون متتابع 39')->assertDontSee('زبون متتابع 40')
        ->assertSeeHtml('data-statement-parties-more')->assertSeeHtml('x-intersect')
        ->assertDontSeeHtml('data-statement-directory-end')->assertDontSeeHtml('reports-account-pagination');

    $component->call('loadMoreStatementParties')
        ->assertSee('زبون متتابع 45')->assertSee($this->customer->name)
        ->assertDontSeeHtml('data-statement-parties-more')->assertSeeHtml('data-statement-directory-end');

    $component->set('partySearch', 'متتابع')->assertSet('statementPartiesLimit', 40)
        ->set('statementPartiesLimit', 1000000)->assertSee('زبون متتابع 45');
    expect($component->get('statementPartiesLimit'))->toBe(5000);
});

test('an open report refreshes on its own after a new sale and stays as it is when nothing changed', function (): void {
    ($this->makeOrder)(['invoice_number' => 'LIVE-FIRST']);

    $component = Livewire::test('pages::tenant.reports.center')->set('report', 'pos-invoices')
        ->set('from', '2026-10-10')->set('to', '2026-10-20')->set('branchId', $this->branch->id)->call('applyFilters')
        ->assertSee('LIVE-FIRST')->assertDontSee('LIVE-SECOND')
        ->assertSeeHtml('wire:poll.30s.visible="refreshIfDataChanged"')
        ->assertSeeHtml('data-report-refresh');
    $version = $component->get('dataVersion');

    // Nothing new: the poll does not rebuild the report.
    $component->call('refreshIfDataChanged')->assertSet('dataVersion', $version);

    ($this->makeOrder)(['invoice_number' => 'LIVE-SECOND']);
    $component->call('refreshIfDataChanged')->assertSee('LIVE-SECOND');
    expect($component->get('dataVersion'))->not->toBe($version);

    // An edited voucher changes the report too.
    $payment = ($this->makePayment)();
    $version = $component->call('refreshIfDataChanged')->get('dataVersion');
    $this->travel(1)->minutes();
    $payment->update(['amount' => 75]);
    $component->call('refreshIfDataChanged');
    expect($component->get('dataVersion'))->not->toBe($version);
});

test('report rows have a tick that colours them and an icon that opens their invoice', function (): void {
    $order = ($this->makeOrder)(['invoice_number' => 'MARK-ORDER']);

    $statement = Livewire::test('pages::tenant.reports.center')->set('report', 'statement')
        ->set('from', '2026-10-10')->set('to', '2026-10-20')
        ->call('selectStatementParty', $this->customer->id)->call('applyFilters')
        ->assertSee('MARK-ORDER')
        ->assertSeeHtml('x-data="reportRowMarks(')
        ->assertSeeHtml('report-marks:statement:'.$this->customer->id)
        ->assertSeeHtml('data-report-mark')
        ->assertSeeHtml("toggleMark('1-{$order->id}')")
        ->assertSeeHtml('wire:click.stop="openStatementDocument(1, '.$order->id.')"');

    $statement->call('openStatementDocument', 1, $order->id)
        ->assertDispatched('open-statement-document', url: route('tenant.sale-invoices', ['invoice' => $order->id]));

    Livewire::test('pages::tenant.reports.center')->set('report', 'pos-invoices')
        ->set('from', '2026-10-10')->set('to', '2026-10-20')->set('branchId', $this->branch->id)->call('applyFilters')
        ->assertSee('MARK-ORDER')
        ->assertSeeHtml('report-marks:pos-invoices')
        ->assertSeeHtml('data-report-open')
        ->assertSeeHtml('href="'.route('tenant.pos', ['invoice' => $order->id]).'" data-report-open');
});

test('product sales can be limited to one customer with each invoice, its customer and a link in the detailed view', function (string $report): void {
    $otherCustomer = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'زبون آخر', 'type' => 'customer']);
    $otherProduct = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'شاي آخر', 'product_number' => 'P-77', 'cost_price' => 1]);
    $mine = ($this->makeOrder)(['invoice_number' => 'MINE-1', 'type' => 'wholesale']);
    $mine->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id, 'quantity' => 3, 'unit_price' => 10, 'total_price' => 30, 'cost_price' => 4, 'total_cost' => 12]);
    $theirs = ($this->makeOrder)(['invoice_number' => 'THEIRS-1', 'customer_id' => $otherCustomer->id]);
    $theirs->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id, 'quantity' => 5, 'unit_price' => 10, 'total_price' => 50, 'cost_price' => 4, 'total_cost' => 20]);
    $theirs->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $otherProduct->id, 'quantity' => 1, 'unit_price' => 7, 'total_price' => 7, 'cost_price' => 1, 'total_cost' => 1]);

    $service = new ReportingService($this->user);
    $summary = $service->prepare($report, ['party_id' => $this->customer->id] + $this->filters);
    $row = $summary['query']->sole();
    expect((float) $row->net_quantity)->toBe(3.0)->and((float) $row->revenue)->toBe(30.0)->and((float) $row->cost)->toBe(12.0);

    $detail = $service->prepare($report, ['party_id' => $this->customer->id, 'product_view' => 'detailed'] + $this->filters);
    $line = $detail['query']->sole();
    expect($line->invoice_number)->toBe('MINE-1')->and($line->party_name)->toBe('زبون التقرير')
        ->and((int) $line->invoice_id)->toBe($mine->id)->and($line->invoice_type)->toBe('wholesale');

    Livewire::withQueryParams(['report' => $report, 'party_id' => $this->customer->id, 'from' => $this->filters['from'], 'to' => $this->filters['to'], 'product_view' => 'detailed'])->test('pages::tenant.reports.center')
        ->assertSet('partyId', $this->customer->id)->assertSet('partySearch', 'زبون التقرير')
        ->assertSeeHtml('data-report-customer-filter')
        ->assertSeeHtml('data-report-product')->assertSee('قهوة التقارير')->assertDontSee('شاي آخر')
        ->call('applyFilters')
        ->assertSeeHtml('data-report-invoice-link')
        ->assertSeeHtml(route('tenant.sale-invoices', ['invoice' => $mine->id]))
        ->assertDontSee('THEIRS-1');
})->with(['product-sales', 'product-profit']);

test('the report text search follows the customer and product pickers and names what it filters', function (): void {
    $productSales = Livewire::test('pages::tenant.reports.center')->set('report', 'product-sales')
        ->assertSeeHtml('data-report-text-search')->assertSee('تصفية الأصناف بكلمة')->assertDontSee('بحث في التقرير')->html();
    expect(strpos($productSales, 'data-report-customer-filter'))->toBeLessThan(strpos($productSales, 'data-report-text-search'))
        ->and(strpos($productSales, 'data-report-product-filter'))->toBeLessThan(strpos($productSales, 'data-report-text-search'));

    Livewire::test('pages::tenant.reports.center')->set('report', 'balances')->assertSee('تصفية الأطراف بكلمة');
    Livewire::test('pages::tenant.reports.center')->set('report', 'sales')->assertDontSeeHtml('data-report-text-search');
});

test('a long statement shows every movement on one page so its last balance equals the total', function (): void {
    foreach (range(1, 35) as $number) {
        ($this->makeOrder)(['invoice_number' => sprintf('ONE-PAGE-%02d', $number), 'total' => 10, 'subtotal' => 10]);
    }

    $page = Livewire::test('pages::tenant.reports.center')->set('from', '2026-10-01')->set('to', '2026-10-30')
        ->call('showStatementParty', $this->customer->id)
        ->assertSee('ONE-PAGE-01')->assertSee('ONE-PAGE-35');

    expect($page->viewData('rows')->count())->toBe(35)
        ->and($page->viewData('rows')->hasPages())->toBeFalse();
});

test('the owner can set a party stored balance to its statement from the account statement', function (): void {
    ($this->makeOrder)(['invoice_number' => 'DRIFT-SALE', 'total' => 200]);
    // A receipt deleted without restoring the balance left the stored figure 593 below the documents.
    DB::table('parties')->where('id', $this->customer->id)->update(['current_balance' => 210 - 593]);

    $component = Livewire::test('pages::tenant.reports.center', ['report' => 'statement'])
        ->set('from', '2026-10-10')->set('to', '2026-10-20')
        ->call('showStatementParty', $this->customer->id)
        ->assertSeeHtml('data-statement-balance-difference')
        ->assertSeeHtml('data-statement-reconcile')
        ->assertSee('593.00')
        ->call('reconcileStatementParty')
        ->assertDispatched('toast')
        ->assertDontSeeHtml('data-statement-balance-difference');

    expect((float) $this->customer->fresh()->current_balance)->toBe(210.0)
        ->and(DB::table('party_balance_corrections')->where('party_id', $this->customer->id)->first())
        ->previous_balance->toEqual(-383)
        ->corrected_balance->toEqual(210)
        ->reason->toBe('reports-statement-reconcile');

    // A statement of one branch cannot change the balance every branch shares.
    DB::table('parties')->where('id', $this->customer->id)->update(['current_balance' => 0]);
    $component->set('branchId', $this->branch->id)->call('reconcileStatementParty')->assertStatus(422);
    expect((float) $this->customer->fresh()->current_balance)->toBe(0.0);
});

test('only the store owner sees and uses the statement balance correction', function (): void {
    $role = Role::create(['tenant_id' => $this->tenant->id, 'name' => 'Statements']);
    foreach (['reports.analytics', 'reports.sales', 'customers.statement'] as $name) {
        $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['display_name' => $name, 'group' => 'reports'])->id);
    }
    $staff = User::factory()->create(['tenant_id' => $this->tenant->id, 'role_id' => $role->id, 'branch_id' => $this->branch->id, 'is_owner' => false, 'type' => 'tenant_user']);
    ($this->makeOrder)(['invoice_number' => 'STAFF-DRIFT', 'total' => 200]);
    DB::table('parties')->where('id', $this->customer->id)->update(['current_balance' => 5]);

    Livewire::actingAs($staff)->test('pages::tenant.reports.center', ['report' => 'statement'])
        ->set('from', '2026-10-10')->set('to', '2026-10-20')
        ->call('showStatementParty', $this->customer->id)
        ->assertSeeHtml('data-statement-balance-difference')
        ->assertDontSeeHtml('data-statement-reconcile')
        ->call('reconcileStatementParty')
        ->assertForbidden();

    expect((float) $this->customer->fresh()->current_balance)->toBe(5.0);
});

test('with a branch chosen the report customer list includes customers of other branches who bought there', function (): void {
    $here = Party::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->otherBranch->id, 'name' => 'زبون الجملة المسجل هنا', 'type' => 'customer']);
    $boughtHere = Party::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'name' => 'زبون فرع آخر اشترى هنا', 'type' => 'customer']);
    $elsewhere = Party::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'name' => 'زبون لم يشتر من هنا', 'type' => 'customer']);
    // A cashier app sale in the wholesale branch to a customer registered in another branch.
    ($this->makeOrder)(['branch_id' => $this->otherBranch->id, 'customer_id' => $boughtHere->id, 'invoice_number' => 'A3-33', 'total' => 1600, 'created_at' => '2026-10-15 12:00:00']);

    Livewire::test('pages::tenant.reports.center', ['report' => 'product-sales'])
        ->set('branchId', $this->otherBranch->id)
        ->assertSeeHtml('wire:key="report-party-'.$here->id.'"')
        ->assertSeeHtml('wire:key="report-party-'.$boughtHere->id.'"')
        ->assertDontSeeHtml('wire:key="report-party-'.$elsewhere->id.'"')
        ->set('branchId', '')
        ->assertSeeHtml('wire:key="report-party-'.$elsewhere->id.'"');
});

test('a name typed in one report search is not left in the next report', function (): void {
    Livewire::test('pages::tenant.reports.center', ['report' => 'statement'])
        ->set('partySearch', 'زبون التقرير')
        ->call('selectStatementParty', $this->customer->id)
        ->call('selectReport', 'customer-invoice-profit')
        ->assertSet('partySearch', '')
        ->assertSet('partyId', null)
        ->set('partySearch', 'مورد')
        ->set('productSearch', 'قهوة')
        ->call('selectReport', 'statement')
        ->assertSet('partySearch', '')
        ->assertSet('productSearch', '')
        ->assertSee($this->customer->name);
});

it('labels a reversed sale as a sales return', function () {
    expect(ReportingService::formatCell('source_type', 'sale_reversal'))->toBe('مردود مبيعات');
});

test('the statement shows the invoice of each voucher in its own column apart from the notes', function (): void {
    $order = ($this->makeOrder)(['invoice_number' => 'A2-325', 'notes' => 'ملاحظة الفاتورة']);
    ($this->makePayment)(['order_id' => $order->id, 'voucher_number' => 'RC-1', 'notes' => 'سند قبض مرتبط بفاتورة المبيعات A2-325']);
    ($this->makePayment)(['order_id' => $order->id, 'voucher_number' => 'RC-2', 'notes' => 'سند قبض للفاتورة #A2-325']);
    ($this->makePayment)(['order_id' => $order->id, 'voucher_number' => 'RC-3', 'notes' => 'دفعة من احمد']);
    ($this->makePayment)(['voucher_number' => 'RC-4', 'notes' => 'هوفي 7 صوبات']);
    $filters = array_replace($this->filters, ['party_id' => $this->customer->id]);

    $definition = (new ReportingService($this->user))->prepare('statement', $filters);
    $rows = $definition['query']->get()->keyBy('reference');

    expect($definition['columns'])->toMatchArray(['linked_invoice' => 'فاتورة مرتبطة', 'notes' => 'ملاحظات'])
        ->and($rows->map(fn (object $row): array => [$row->linked_invoice, $row->notes])->all())->toBe([
            'A2-325' => [null, 'ملاحظة الفاتورة'],
            'RC-1' => ['A2-325', null],
            'RC-2' => ['A2-325', null],
            'RC-3' => ['A2-325', 'دفعة من احمد'],
            'RC-4' => [null, 'هوفي 7 صوبات'],
        ]);

    $searched = (new ReportingService($this->user))->prepare('statement', $filters + ['column_filters' => ['linked_invoice' => 'A2-325']]);
    expect($searched['query']->pluck('reference')->all())->toBe(['RC-1', 'RC-2', 'RC-3']);

    Livewire::test('pages::tenant.reports.center')->set('report', 'statement')
        ->set('from', $filters['from'])->set('to', $filters['to'])->call('selectReportParty', $this->customer->id)->call('applyFilters')
        ->assertSee('فاتورة مرتبطة')->assertSeeHtml('data-statement-linked-invoice')
        ->assertSeeHtml('openStatementDocument(1, '.$order->id.')')
        ->assertDontSee('سند قبض مرتبط بفاتورة المبيعات');
});

test('the statement links a supplier voucher to its purchase invoice', function (): void {
    $purchase = Purchase::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'supplier_id' => $this->supplier->id, 'reference_number' => 'PUR-9', 'total' => 200, 'paid_amount' => 80, 'created_at' => '2026-10-12 10:00:00']);
    ($this->makePayment)(['type' => 'payment', 'party_id' => $this->supplier->id, 'purchase_id' => $purchase->id, 'voucher_number' => 'PV-1', 'notes' => 'سند صرف مرتبط بفاتورة المشتريات PUR-9']);

    $rows = (new ReportingService($this->user))->prepare('statement', array_replace($this->filters, ['party_id' => $this->supplier->id]))['query']->get()->keyBy('source_order');

    expect($rows[3]->linked_invoice)->toBeNull()
        ->and([$rows[5]->linked_invoice, (int) $rows[5]->linked_source, (int) $rows[5]->linked_id, $rows[5]->notes])->toBe(['PUR-9', 3, $purchase->id, null])
        ->and([$rows[7]->linked_invoice, (int) $rows[7]->linked_id])->toBe(['PUR-9', $purchase->id]);
});

test('the purchase link of the item movement report opens that invoice instead of a new one', function (): void {
    $purchase = Purchase::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'supplier_id' => $this->supplier->id, 'reference_number' => 'LINKED-PURCHASE', 'total' => 200, 'paid_amount' => 0, 'created_at' => '2026-10-10 12:00:00']);
    $purchase->items()->create(['product_id' => $this->product->id, 'quantity' => 10, 'unit_cost' => 20, 'subtotal' => 200]);

    $html = Livewire::test('pages::tenant.reports.center')->set('report', 'product-history')
        ->set('from', '2026-10-10')->set('to', '2026-10-20')->set('productId', $this->product->id)->call('applyFilters')
        ->html();
    preg_match_all('/href="([^"]*purchase-invoices\?[^"]*)"/', $html, $links);
    expect($links[1])->toHaveCount(2);

    foreach ($links[1] as $link) {
        parse_str((string) parse_url(html_entity_decode($link), PHP_URL_QUERY), $query);
        Livewire::withQueryParams($query)->test('pages::tenant.purchases.invoices')
            ->assertSet('currentPurchaseId', $purchase->id)
            ->assertSet('invoiceNumber', 'LINKED-PURCHASE');
    }
});
