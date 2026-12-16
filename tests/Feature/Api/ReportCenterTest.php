<?php

use App\Models\Branch;
use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ReportingService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(now()->setDate(2026, 10, 30)->setTime(12, 0));
    $this->tenant = Tenant::create(['name' => 'متجر التقارير', 'is_active' => true]);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'الرئيسي']);
    $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'tenant_user', 'is_owner' => true, 'is_active' => true, 'branch_id' => null]);
    $this->customer = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'زبون التطبيق', 'code' => 'C-1', 'type' => 'customer', 'opening_balance' => 0]);
    $this->order = fn (array $attributes = []): Order => Order::create($attributes + [
        'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'invoice_number' => 'APP-'.str()->uuid(),
        'type' => 'pos', 'source' => 'pos', 'status' => 'completed', 'subtotal' => 120, 'total' => 120, 'total_cost' => 70,
        'tax_amount' => 0, 'discount' => 0, 'delivery_fee' => 0, 'paid_amount' => 120, 'created_at' => '2026-10-15 12:00:00',
    ]);
});

test('lists every report the owner may open, grouped like the web report center', function (): void {
    $response = $this->actingAs($this->owner)->getJson('/api/reports')->assertOk();

    expect(collect($response->json('groups'))->pluck('name')->all())->toBe(array_keys(ReportingService::NAVIGATION_GROUPS))
        ->and(collect($response->json('groups'))->flatMap(fn (array $group) => collect($group['reports'])->pluck('key'))->sort()->values()->all())
        ->toBe(collect(array_keys(ReportingService::REPORTS))->sort()->values()->all())
        ->and($response->json('groups.0.reports.0'))->toMatchArray(['key' => 'statement', 'title' => 'كشف حساب زبون / مورد', 'all_branches' => true])
        ->and($response->json('branches.0.name'))->toBe('الرئيسي');
});

test('a report page carries the web columns, formatted cells and totals', function (): void {
    ($this->order)();
    ($this->order)(['total' => 80, 'subtotal' => 80, 'total_cost' => 30, 'paid_amount' => 80]);
    ($this->order)(['created_at' => '2026-09-01 12:00:00']);

    $response = $this->actingAs($this->owner)
        ->getJson('/api/reports/sales?from=2026-10-01&to=2026-10-30&branch_id='.$this->branch->id)
        ->assertOk()
        ->assertJsonPath('title', 'ملخص المبيعات يوم بيوم')
        ->assertJsonPath('branch_name', 'الرئيسي')
        ->assertJsonPath('total', 1)
        ->assertJsonPath('page', 1);

    $definition = (new ReportingService($this->owner, $this->branch->id, false))->prepare('sales', [
        'from' => '2026-10-01', 'to' => '2026-10-30', 'party_type' => 'all', 'balance_side' => 'all', 'stock_filter' => 'all',
    ]);
    $columns = collect($response->json('columns'));
    $row = array_combine($columns->pluck('key')->all(), $response->json('rows.0'));
    expect($columns->pluck('label')->all())->toBe(array_values($definition['columns']))
        ->and($row['day'])->toBe('2026-10-15')
        ->and(collect($response->json('summary'))->pluck('value', 'label')['صافي المبيعات'])->toBe('200.00');
});

test('the statement needs a customer or supplier, like the web', function (): void {
    $this->actingAs($this->owner)->getJson('/api/reports/statement?from=2026-10-01&to=2026-10-30')
        ->assertUnprocessable()->assertJsonValidationErrors(['party_id' => 'اختر زبوناً أو مورداً أولاً.']);

    ($this->order)(['customer_id' => $this->customer->id, 'paid_amount' => 0]);
    $this->actingAs($this->owner)->getJson('/api/reports/statement?from=2026-10-01&to=2026-10-30&party_id='.$this->customer->id)
        ->assertOk()->assertJsonPath('total', fn (int $total): bool => $total >= 1);
});

test('report filters are validated and unknown reports are not found', function (): void {
    $this->actingAs($this->owner)->getJson('/api/reports/sales?from=2026-10-20&to=2026-10-01')
        ->assertUnprocessable()->assertJsonValidationErrors(['to']);
    $this->actingAs($this->owner)->getJson('/api/reports/nothing')->assertNotFound();
});

test('a user without the report permission is refused', function (): void {
    $cashier = User::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'tenant_user', 'is_owner' => false, 'is_active' => true, 'branch_id' => $this->branch->id]);

    $this->actingAs($cashier)->getJson('/api/reports')->assertForbidden();
    $this->actingAs($cashier)->getJson('/api/reports/sales')->assertForbidden();
});

test('parties and products can be looked up for the report filters', function (): void {
    Party::create(['tenant_id' => $this->tenant->id, 'name' => 'مورد التطبيق', 'type' => 'supplier', 'opening_balance' => 0]);
    Product::create(['tenant_id' => $this->tenant->id, 'name' => 'كاسات شاي', 'product_number' => 'P-77']);

    $this->actingAs($this->owner)->getJson('/api/reports/parties?search=التطبيق&type=supplier')
        ->assertOk()->assertJsonCount(1, 'parties')->assertJsonPath('parties.0.name', 'مورد التطبيق');
    $this->actingAs($this->owner)->getJson('/api/reports/parties?search=C-1')
        ->assertOk()->assertJsonPath('parties.0.name', 'زبون التطبيق');
    $this->actingAs($this->owner)->getJson('/api/reports/products?search=شاي')
        ->assertOk()->assertJsonPath('products.0.product_number', 'P-77');
});

test('a statement row opens its invoice or voucher in the app', function (): void {
    $product = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'بيبسي']);
    $order = ($this->order)(['customer_id' => $this->customer->id, 'paid_amount' => 0, 'invoice_number' => 'S-77', 'notes' => 'ملاحظة']);
    $order->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $product->id, 'quantity' => 2, 'unit_price' => 60, 'total_price' => 120]);
    $voucher = Payment::create([
        'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'party_id' => $this->customer->id, 'type' => 'receipt',
        'voucher_number' => 'R-5', 'amount' => 50, 'payment_method' => 'cash', 'payment_date' => '2026-10-16',
    ]);

    $statement = $this->actingAs($this->owner)->getJson('/api/reports/statement?from=2026-10-01&to=2026-10-30&party_id='.$this->customer->id)->assertOk();
    $documents = collect($statement->json('documents'));
    expect($documents)->toHaveCount(count($statement->json('rows')))
        ->and($documents)->toContain(['source_order' => 1, 'source_id' => $order->id])
        ->and($documents)->toContain(['source_order' => 5, 'source_id' => $voucher->id]);

    $this->getJson('/api/reports/statement/document?source_order=1&source_id='.$order->id)->assertOk()
        ->assertJsonPath('title', 'فاتورة مبيعات S-77')->assertJsonPath('party', 'زبون التطبيق')->assertJsonPath('notes', 'ملاحظة')
        ->assertJsonPath('lines.0.name', 'بيبسي')->assertJsonPath('lines.0.quantity', 2)->assertJsonPath('lines.0.total', '120.00');
    $this->getJson('/api/reports/statement/document?source_order=5&source_id='.$voucher->id)->assertOk()
        ->assertJsonPath('title', 'سند قبض R-5')->assertJsonPath('lines', [])
        ->assertJsonPath('totals.0', ['label' => 'المبلغ', 'value' => '50.00'])->assertJsonPath('totals.1.value', 'نقداً');

    // Another store's documents, and users without the report, are refused.
    $other = Tenant::create(['name' => 'متجر آخر', 'is_active' => true]);
    $foreign = Order::withoutEvents(fn () => Order::create(['tenant_id' => $other->id, 'branch_id' => Branch::withoutEvents(fn () => Branch::create(['tenant_id' => $other->id, 'name' => 'x']))->id,
        'invoice_number' => 'F-1', 'type' => 'pos', 'status' => 'completed', 'subtotal' => 1, 'total' => 1, 'paid_amount' => 1]));
    $this->getJson('/api/reports/statement/document?source_order=1&source_id='.$foreign->id)->assertNotFound();
    $cashier = User::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'tenant_user', 'is_owner' => false, 'is_active' => true, 'branch_id' => $this->branch->id]);
    $this->actingAs($cashier)->getJson('/api/reports/statement/document?source_order=1&source_id='.$order->id)->assertForbidden();
});

test('a row of the invoice-by-invoice report opens its invoice, walk-in sales included', function (): void {
    $product = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'شيبس']);
    $walkIn = ($this->order)(['invoice_number' => 'W-9']);
    $walkIn->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $product->id, 'quantity' => 3, 'unit_price' => 40, 'total_price' => 120]);
    $customers = ($this->order)(['customer_id' => $this->customer->id, 'invoice_number' => 'C-9']);

    $report = $this->actingAs($this->owner)->getJson('/api/reports/pos-invoices?from=2026-10-01&to=2026-10-30')->assertOk();
    expect($report->json('documents'))->toBe([
        ['source_order' => 1, 'source_id' => $walkIn->id], ['source_order' => 1, 'source_id' => $customers->id],
    ]);
    $this->getJson('/api/reports/statement/document?source_order=1&source_id='.$walkIn->id)->assertOk()
        ->assertJsonPath('title', 'فاتورة مبيعات W-9')->assertJsonPath('party', 'زبون نقدي')->assertJsonPath('lines.0.name', 'شيبس');

    // Reports whose rows are not documents open nothing.
    $this->getJson('/api/reports/sales?from=2026-10-01&to=2026-10-30')->assertOk()->assertJsonPath('documents', null);
});

test('delivery details show as on the web: a column in the invoice report, after the description in the statement', function (): void {
    $company = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'شركة التوصيل', 'code' => 'D-1', 'type' => 'supplier', 'opening_balance' => 0]);
    ($this->order)(['invoice_number' => 'N-1']);
    $delivered = ($this->order)([
        'invoice_number' => 'D-9', 'customer_id' => $this->customer->id, 'delivery_fee' => 15, 'total' => 135, 'paid_amount' => 0,
        'customer_name' => 'سامي', 'customer_phone' => '0599000000', 'customer_address' => 'رام الله', 'delivery_party_id' => $company->id,
    ]);
    $details = 'سامي · 0599000000 · رام الله · شركة التوصيل · رسوم 15.00';

    $plain = $this->actingAs($this->owner)->getJson('/api/reports/pos-invoices?from=2026-10-01&to=2026-10-30')->assertOk();
    expect(collect($plain->json('columns'))->pluck('key'))->not->toContain('delivery_details');

    $report = $this->getJson('/api/reports/pos-invoices?from=2026-10-01&to=2026-10-30&delivery_details=1')->assertOk();
    $column = collect($report->json('columns'))->search(fn (array $column): bool => $column['key'] === 'delivery_details');
    expect($report->json('columns.'.$column.'.label'))->toBe('بيانات التوصيل')
        ->and(collect($report->json('rows'))->pluck($column)->sort()->values()->all())->toBe([$details, '—']);

    $statement = $this->getJson('/api/reports/statement?from=2026-10-01&to=2026-10-30&delivery_details=1&party_id='.$this->customer->id)->assertOk();
    $description = collect($statement->json('columns'))->search(fn (array $column): bool => $column['key'] === 'description');
    expect(collect($statement->json('rows'))->pluck($description)->contains(fn (string $text): bool => str_contains($text, '🚚 '.$details)))->toBeTrue()
        ->and($delivered->delivery_party_id)->toBe($company->id);
});

test('delivery details never include the invoices of another store', function (): void {
    $otherTenant = Tenant::create(['name' => 'متجر آخر', 'is_active' => true]);
    $own = ($this->order)(['delivery_fee' => 15, 'customer_name' => 'سامي']);
    $foreign = ($this->order)(['tenant_id' => $otherTenant->id, 'branch_id' => null, 'delivery_fee' => 20, 'customer_name' => 'زبون متجر آخر']);

    $details = (new ReportingService($this->owner, null, false))->invoiceDeliveryDetails([
        (object) ['source_order' => 1, 'source_id' => $own->id],
        (object) ['source_order' => 1, 'source_id' => $foreign->id],
    ]);

    expect($details)->toBe([$own->id => 'سامي · رسوم 15.00']);
});
