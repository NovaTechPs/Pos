<?php

use App\Models\AccountNote;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\BranchSyncDevice;
use App\Models\Category;
use App\Models\CustomerOrder;
use App\Models\Employee;
use App\Models\EmployeeRecurringTask;
use App\Models\EmployeeTask;
use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductOffer;
use App\Models\Purchase;
use App\Models\PurchaseReturn;
use App\Models\Role;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\StockVoucher;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * PostgreSQL, the database of the live site, tells capital letters from small ones in «like», and SQLite does not. So a
 * search that forgets it passes these tests on SQLite and fails them only in the «postgres» job of the GitHub check.
 */

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'Letter case store', 'is_active' => true]);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Main Hall', 'domain' => 'main-hall']);
    $this->depot = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'North Depot', 'domain' => 'north-depot', 'address' => 'Nablus Street']);
    $this->shop = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'West Shop', 'domain' => 'west-shop']);
    $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true, 'is_active' => true]);
    $this->actingAs($this->owner)->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->branch->id]);
    $this->customer = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'Ahmad Trading', 'code' => 'CUS-7', 'tax_number' => 'TX-9',
        'address' => 'Hebron Road', 'type' => 'customer', 'is_active' => true, 'current_balance' => 50]);
    $this->otherCustomer = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'Basel Stores', 'code' => 'CUS-8', 'type' => 'customer',
        'is_active' => true, 'current_balance' => 30]);
    $this->supplier = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'Zaid Supplies', 'code' => 'SUP-3', 'type' => 'supplier',
        'is_active' => true, 'current_balance' => 20]);
    $product = function (string $name, string $number, string $barcode): Product {
        $product = Product::create(['tenant_id' => $this->tenant->id, 'name' => $name, 'product_number' => $number, 'cost_price' => 4, 'show_in_website' => true]);
        ProductBarcode::create(['tenant_id' => $this->tenant->id, 'product_id' => $product->id, 'barcode' => $barcode]);
        BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'product_id' => $product->id,
            'stock_quantity' => 20, 'retail_price' => 10, 'wholesale_price' => 9]);

        return $product;
    };
    $this->teapot = $product('Green Teapot', 'TEA-42', 'ABC-6291');
    $this->cups = $product('Paper Cups', 'CUP-9', 'XYZ-1180');
    $this->order = fn (string $number, array $values = []): Order => Order::create($values + ['tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id, 'customer_id' => $this->customer->id, 'customer_name' => $this->customer->name, 'created_by' => $this->owner->id,
        'invoice_number' => $number, 'invoice_date' => now(), 'type' => 'wholesale', 'source' => 'web', 'status' => 'completed',
        'subtotal' => 50, 'total' => 50, 'paid_amount' => 0]);
    $this->purchase = fn (string $number, ?int $supplierId = null): Purchase => Purchase::create(['tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id, 'supplier_id' => $supplierId, 'created_by' => $this->owner->id, 'reference_number' => $number,
        'invoice_date' => now(), 'total' => 60, 'paid_amount' => 0, 'payment_status' => 'unpaid']);
    $this->voucher = fn (string $type, string $number, array $values = []): Payment => Payment::create($values + ['tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id, 'created_by' => $this->owner->id, 'type' => $type, 'voucher_number' => $number, 'payment_date' => now(),
        'payment_method' => 'cash', 'amount' => 20]);
    $this->transfer = fn (string $number, Branch $from, Branch $to): StockTransfer => StockTransfer::create(['tenant_id' => $this->tenant->id,
        'from_branch_id' => $from->id, 'to_branch_id' => $to->id, 'transfer_number' => $number, 'status' => 'pending', 'transfer_date' => now()]);
    $this->customerOrder = fn (string $reference, Party $party): CustomerOrder => CustomerOrder::create(['tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id, 'party_id' => $party->id, 'customer_name' => $party->name, 'customer_phone' => '0599000000', 'reference' => $reference,
        'tracking_token' => Str::random(48), 'status' => 'waiting', 'source' => 'staff', 'total' => 10]);
    $this->employee = fn (string $code, string $first, string $last): Employee => Employee::create(['tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id, 'employee_code' => $code, 'first_name' => $first, 'last_name' => $last, 'hire_date' => today(), 'is_active' => true]);
    $this->purchaseReturn = fn (string $number, ?int $supplierId = null): PurchaseReturn => PurchaseReturn::create(['tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id, 'supplier_id' => $supplierId ?? $this->supplier->id, 'reference_number' => $number, 'total' => 10]);
});

/**
 * The ids of a list on a page: a property of the page, or a list it hands to its view.
 *
 * @return list<int>
 */
function idsShown(Testable $page, string $list): array
{
    $component = $page->instance();
    $rows = isset($component->{$list}) ? $component->{$list} : $page->viewData($list);

    return (is_array($rows) ? collect($rows) : $rows)->pluck('id')->all();
}

test('a page finds its records by text typed in the other letter case', function (string $property, string $list, array $typed, array $opened): void {
    [$page, $expected] = $opened;

    foreach ($typed as $text) {
        expect(idsShown($page->set($property, $text), $list))->toBe([$expected], "«{$text}» finds the record");
    }
})->with([
    'customers and suppliers' => ['search', 'parties', ['ahmad', 'cus-7', 'tx-9', 'hebron road'], fn (): array => [
        Livewire::test('pages::tenant.customers.index'), $this->customer->id]],
    'branches' => ['search', 'branches', ['north depot', 'North-Depot', 'nablus street'], fn (): array => [
        Livewire::test('pages::tenant.branches.index'), $this->depot->id]],
    'categories' => ['search', 'categories', ['hot drinks', 'hot-1', 'tea and coffee'], function (): array {
        Category::create(['tenant_id' => $this->tenant->id, 'name' => 'Snacks', 'is_active' => true]);

        return [Livewire::test('pages::tenant.categories.index'), Category::create(['tenant_id' => $this->tenant->id, 'name' => 'Hot Drinks',
            'code' => 'HOT-1', 'description' => 'Tea and Coffee', 'is_active' => true])->id];
    }],
    'staff accounts' => ['search', 'employees', ['rana saleh', 'Rana.Saleh@Example.com', 'senior cashier', 'north depot'], function (): array {
        $role = Role::create(['tenant_id' => $this->tenant->id, 'name' => 'Senior Cashier']);

        return [Livewire::test('pages::tenant.employees.index'), User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->depot->id,
            'role_id' => $role->id, 'name' => 'Rana Saleh', 'email' => 'rana.saleh@example.com', 'is_active' => true])->id];
    }],
    'roles' => ['searchRole', 'roles', ['senior cashier', 'evening shift'], function (): array {
        Role::create(['tenant_id' => $this->tenant->id, 'name' => 'Accountant']);

        return [Livewire::test('pages::tenant.roles.index'),
            Role::create(['tenant_id' => $this->tenant->id, 'name' => 'Senior Cashier', 'description' => 'Evening Shift'])->id];
    }],
    'permissions' => ['searchPermission', 'permissions', ['recount shelves', 'Shelves.Recount', 'back room'], fn (): array => [
        Livewire::test('pages::tenant.roles.index'),
        Permission::create(['name' => 'shelves.recount', 'display_name' => 'Recount Shelves', 'group' => 'Back Room'])->id]],
    'payroll employees' => ['employeeSearchFilter', 'employees', ['rana', 'saleh', 'emp-17'], function (): array {
        ($this->employee)('EMP-18', 'Omar', 'Nasser');

        return [Livewire::test('pages::tenant.hr.payroll-manager'), ($this->employee)('EMP-17', 'Rana', 'Saleh')->id];
    }],
    'staff tasks' => ['search', 'tasks', ['count the shelves', 'north side'], function (): array {
        $employee = ($this->employee)('EMP-17', 'Rana', 'Saleh');
        EmployeeTask::factory()->forEmployee($employee)->create(['title' => 'Open the safe', 'description' => null]);

        return [Livewire::test('pages::tenant.hr.tasks'),
            EmployeeTask::factory()->forEmployee($employee)->create(['title' => 'Count the Shelves', 'description' => 'North Side first'])->id];
    }],
    'recurring staff tasks' => ['search', 'recurringTasks', ['count the shelves'], function (): array {
        $employee = ($this->employee)('EMP-17', 'Rana', 'Saleh');
        $task = fn (string $title): EmployeeRecurringTask => EmployeeRecurringTask::create(['employee_id' => $employee->id, 'title' => $title,
            'frequency' => 'daily', 'starts_on' => today()->addMonth()]);
        $task('Open the safe');

        return [Livewire::test('pages::tenant.hr.tasks'), $task('Count the Shelves')->id];
    }],
    'offers' => ['search', 'offers', ['green', 'tea-42', 'abc-6291'], function (): array {
        $offer = fn (Product $product): ProductOffer => ProductOffer::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
            'product_id' => $product->id, 'offer_quantity' => 2, 'offer_price' => 15, 'start_at' => now(), 'is_active' => true]);
        $offer($this->cups);

        return [Livewire::test('pages::tenant.offers.index'), $offer($this->teapot)->id];
    }],
    'products for an offer' => ['productSearch', 'productResults', ['green', 'tea-42', 'abc-6291'], fn (): array => [
        Livewire::test('pages::tenant.offers.index')->call('openCreateModal'), $this->teapot->id]],
    'stock movements' => ['search', 'movements', ['green', 'tea-42', 'abc-6291'], fn (): array => [
        Livewire::test('pages::tenant.stock-movements.index'), StockMovement::query()->where('product_id', $this->teapot->id)->sole()->id]],
    'stocktake' => ['scanInput', 'results', ['green', 'tea-42', 'abc-6291'], fn (): array => [
        Livewire::test('pages::tenant.stock-counts.index')->call('startCount'), $this->teapot->id]],
    'transfers by number or receiving branch' => ['listSearch', 'transfers', ['tr-7', 'north depot'], function (): array {
        ($this->transfer)('TR-8', $this->shop, $this->branch);

        return [Livewire::test('pages::tenant.stock-transfers.index'), ($this->transfer)('TR-7', $this->branch, $this->depot)->id];
    }],
    'transfers by sending branch' => ['listSearch', 'transfers', ['north depot'], function (): array {
        ($this->transfer)('TR-8', $this->shop, $this->branch);

        return [Livewire::test('pages::tenant.stock-transfers.index'), ($this->transfer)('TR-7', $this->depot, $this->branch)->id];
    }],
    'products for a transfer' => ['productSearch', 'products', ['teapot green', 'tea-42', 'abc-6291'], fn (): array => [
        Livewire::test('pages::tenant.stock-transfers.index')->set('fromBranchId', $this->branch->id), $this->teapot->id]],
    'stock vouchers' => ['historySearch', 'voucherHistory', ['sin-7', 'green', 'tea-42'], function (): array {
        $voucher = function (string $number, Product $product): StockVoucher {
            $voucher = StockVoucher::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'voucher_number' => $number, 'type' => 'in']);
            $voucher->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 4]);

            return $voucher;
        };
        $voucher('SIN-8', $this->cups);

        return [Livewire::test('pages::tenant.stock-vouchers.index'), $voucher('SIN-7', $this->teapot)->id];
    }],
    'products for a stock voucher' => ['productSearch', 'products', ['green', 'tea-42', 'abc-6291'], fn (): array => [
        Livewire::test('pages::tenant.stock-vouchers.index'), $this->teapot->id]],
    'customer orders' => ['search', 'orders', ['ord-7', 'ahmad'], function (): array {
        ($this->customerOrder)('ORD-8', $this->otherCustomer);

        return [Livewire::test('pages::tenant.sales-orders.index'), ($this->customerOrder)('ORD-7', $this->customer)->id];
    }],
    'customers for an order' => ['customerSearch', 'customers', ['ahmad'], fn (): array => [
        Livewire::test('pages::tenant.sales-orders.edit'), $this->customer->id]],
    'products for an order' => ['productSearch', 'products', ['green'], fn (): array => [
        Livewire::test('pages::tenant.sales-orders.edit'), BranchProduct::query()->where('product_id', $this->teapot->id)->sole()->id]],
    'website orders' => ['search', 'orders', ['web-7', 'ahmad', 'hebron road'], function (): array {
        ($this->order)('WEB-8', ['type' => 'online', 'customer_name' => 'Basel Stores']);

        return [Livewire::test('pages::tenant.stores.online'), ($this->order)('WEB-7', ['type' => 'online', 'customer_address' => 'Hebron Road'])->id];
    }],
    'customers to visit' => ['customerSearch', 'customers', ['ahmad', 'cus-7'], fn (): array => [
        Livewire::test('pages::tenant.customer-visits.index')->set('repId', $this->owner->id), $this->customer->id]],
    'account notes' => ['search', 'items', ['cn-7', 'opening gift', 'ahmad'], function (): array {
        AccountNote::factory()->create(['tenant_id' => $this->tenant->id, 'party_id' => $this->supplier->id, 'note_number' => 'CN-8']);

        return [Livewire::test('pages::tenant.accounting.notes'), AccountNote::factory()->create(['tenant_id' => $this->tenant->id,
            'party_id' => $this->customer->id, 'note_number' => 'CN-7', 'notes' => 'Opening Gift'])->id];
    }],
    'accounts for a note' => ['partySearch', 'parties', ['ahmad', 'cus-7'], fn (): array => [
        Livewire::test('pages::tenant.accounting.notes'), $this->customer->id]],
    'receipts' => ['tableSearch', 'items', ['rc-7', 'ahmad', 'tx-9', 'paid at home'], function (): array {
        ($this->voucher)('receipt', 'RC-8', ['party_id' => $this->supplier->id]);

        return [Livewire::test('pages::tenant.accounting.receipts'),
            ($this->voucher)('receipt', 'RC-7', ['party_id' => $this->customer->id, 'notes' => 'Paid at Home'])->id];
    }],
    'accounts for a receipt' => ['partySearch', 'partyResults', ['ahmad', 'tx-9'], fn (): array => [
        Livewire::test('pages::tenant.accounting.receipts')->call('openCreate'), $this->customer->id]],
    'payments' => ['tableSearch', 'items', ['py-7', 'ahmad', 'tx-9', 'office rent'], function (): array {
        ($this->voucher)('payment', 'PY-8', ['party_id' => $this->supplier->id]);

        return [Livewire::test('pages::tenant.accounting.payment'),
            ($this->voucher)('payment', 'PY-7', ['party_id' => $this->customer->id, 'expense_category' => 'Office Rent'])->id];
    }],
    'accounts for a payment' => ['partySearch', 'partyResults', ['ahmad', 'tx-9'], fn (): array => [
        Livewire::test('pages::tenant.accounting.payment')->call('openCreate'), $this->customer->id]],
    'accounts with a statement' => ['partySearch', 'statementParties', ['ahmad', 'cus-7'], fn (): array => [
        Livewire::test('pages::tenant.reports.center'), $this->customer->id]],
    'accounts in a report filter' => ['partySearch', 'parties', ['ahmad', 'cus-7'], fn (): array => [
        Livewire::test('pages::tenant.reports.center')->set('report', 'balances'), $this->customer->id]],
    'walk-in sales in the analysis' => ['search', 'orders', ['ax-7', 'ahmad'], function (): array {
        ($this->order)('AX-8', ['type' => 'pos', 'source' => 'pos', 'customer_id' => null, 'customer_name' => 'Basel']);

        return [Livewire::test('pages::tenant.reports.analytics'),
            ($this->order)('AX-7', ['type' => 'pos', 'source' => 'pos', 'customer_id' => null, 'customer_name' => 'Ahmad'])->id];
    }],
    'wholesale invoices' => ['search', 'orders', ['ax-7', 'ahmad'], function (): array {
        ($this->order)('AX-8', ['customer_name' => 'Basel Stores']);

        return [Livewire::test('pages::tenant.wholesale.invoices'), ($this->order)('AX-7')->id];
    }],
    'products for a wholesale sale' => ['search', 'products', ['green', 'tea-42', 'abc-6291'], fn (): array => [
        Livewire::test('pages::tenant.wholesale.sales'), $this->teapot->id]],
    'customers for a wholesale sale' => ['customerSearch', 'customers', ['ahmad'], fn (): array => [
        Livewire::test('pages::tenant.wholesale.sales'), $this->customer->id]],
    'sales invoices' => ['searchInvoiceQuery', 'invoiceSearchResults', ['ax-7', 'ahmad'], function (): array {
        ($this->order)('AX-8', ['customer_name' => 'Basel Stores']);

        return [Livewire::test('pages::tenant.sales.invoices')->set('showInvoiceSearch', true), ($this->order)('AX-7')->id];
    }],
    'customers for a sales invoice' => ['customerSearch', 'customerResults', ['ahmad'], fn (): array => [
        Livewire::test('pages::tenant.sales.invoices'), $this->customer->id]],
    'purchase invoices' => ['searchPurchaseQuery', 'purchaseSearchResults', ['px-7', 'zaid'], function (): array {
        ($this->purchase)('PX-8', $this->customer->id);

        return [Livewire::test('pages::tenant.purchases.invoices')->set('showPurchaseSearch', true), ($this->purchase)('PX-7', $this->supplier->id)->id];
    }],
    'suppliers for a purchase invoice' => ['supplierSearch', 'supplierResults', ['zaid'], fn (): array => [
        Livewire::test('pages::tenant.purchases.invoices'), $this->supplier->id]],
    'sales returns' => ['returnSearch', 'recentReturns', ['rx-7', 'ahmad'], function (): array {
        ($this->order)('RX-8', ['type' => 'return', 'customer_id' => $this->supplier->id]);

        return [Livewire::test('pages::tenant.returns.index')->set('kind', 'sale')->set('showReturnSearch', true), ($this->order)('RX-7', ['type' => 'return'])->id];
    }],
    'purchase returns' => ['returnSearch', 'recentReturns', ['rx-7', 'zaid'], function (): array {
        ($this->purchaseReturn)('RX-8', $this->customer->id);

        return [Livewire::test('pages::tenant.returns.index')->set('kind', 'purchase')->set('showReturnSearch', true), ($this->purchaseReturn)('RX-7')->id];
    }],
    'accounts for a return' => ['partySearch', 'partyResults', ['ahmad'], fn (): array => [
        Livewire::test('pages::tenant.returns.index'), $this->customer->id]],
    'products for a return' => ['productSearch', 'productResults', ['green', 'tea-42', 'abc-6291'], function (): array {
        TenantSetting::setBool($this->tenant->id, 'returns_without_history', true);

        return [Livewire::test('pages::tenant.returns.index')->call('selectParty', $this->customer->id), $this->teapot->id];
    }],
    'deleted sales invoices' => ['search', 'invoices', ['ax-7', 'ahmad'], function (): array {
        ($this->order)('AX-8', ['customer_name' => 'Basel Stores'])->delete();
        $deleted = ($this->order)('AX-7');
        $deleted->delete();

        return [Livewire::test('pages::tenant.deleted-invoices.index'), $deleted->id];
    }],
    'deleted purchase invoices' => ['search', 'invoices', ['px-7', 'zaid'], function (): array {
        ($this->purchase)('PX-8', $this->customer->id)->delete();
        $deleted = ($this->purchase)('PX-7', $this->supplier->id);
        $deleted->delete();

        return [Livewire::test('pages::tenant.deleted-invoices.index'), $deleted->id];
    }],
    'customers at the cash desk' => ['customerSearch', 'customerResults', ['ahmad'], fn (): array => [
        Livewire::test('pages::tenant.pos.sales'), $this->customer->id]],
    'delivery companies at the cash desk' => ['deliveryCompanySearch', 'deliveryCompanies', ['ahmad'], fn (): array => [
        Livewire::test('pages::tenant.pos.sales'), $this->customer->id]],
    'products for a cash return' => ['cashReturnSearch', 'cashReturnProducts', ['green'], fn (): array => [
        Livewire::test('pages::tenant.pos.sales')->call('openCashReturnModal'), $this->teapot->id]],
    'products for an unknown barcode' => ['missingBarcodeSearch', 'missingBarcodeProducts', ['green', 'tea-42', 'abc-6291'], fn (): array => [
        Livewire::test('pages::tenant.pos.sales')->set('linkMissingBarcode', true), $this->teapot->id]],
]);

test('the store page and the quotation window find a name typed in small letters', function (): void {
    $store = Livewire::new('pages::tenant.stores.index');
    [$store->tenantId, $store->branchId, $store->search] = [$this->tenant->id, $this->branch->id, 'green'];
    expect($store->render()->getData()['products']->pluck('id')->all())->toBe([$this->teapot->id]);
    $store->search = 'abc-6291';
    expect($store->render()->getData()['products']->pluck('id')->all())->toBe([$this->teapot->id]);

    $quotation = Livewire::test('pages::tenant.pos.sales')->set('quoteCustomerSearch', 'ahmad')->instance();
    expect($quotation->quoteCustomerResults()->pluck('id')->all())->toBe([$this->customer->id]);
});

test('the app finds records by text typed in small letters', function (string $address, string $ids, array $typed, int $expected): void {
    foreach ($typed as $text) {
        expect($this->getJson($address.'&branch_id='.$this->branch->id.'&search='.urlencode($text))->assertOk()->json($ids))->toBe([$expected]);
    }
})->with([
    'cash desk sales' => ['/api/sales/orders?', 'orders.data.*.id', ['ax-7', 'ahmad'], function (): int {
        ($this->order)('AX-8', ['type' => 'pos', 'customer_name' => 'Basel Stores']);

        return ($this->order)('AX-7', ['type' => 'pos'])->id;
    }],
    'sales invoices' => ['/api/pos/sales-invoices/search?', 'invoices.*.id', ['ax-7', 'ahmad'], function (): int {
        ($this->order)('AX-8', ['customer_name' => 'Basel Stores']);

        return ($this->order)('AX-7')->id;
    }],
    'purchase invoices' => ['/api/pos/purchases/search?', 'purchases.*.id', ['px-7', 'zaid'], function (): int {
        ($this->purchase)('PX-8', $this->customer->id);

        return ($this->purchase)('PX-7', $this->supplier->id)->id;
    }],
    'customer orders' => ['/api/pos/customer-orders?status=all', 'orders.*.id', ['ord-7', 'ahmad'], function (): int {
        ($this->customerOrder)('ORD-8', $this->otherCustomer);

        return ($this->customerOrder)('ORD-7', $this->customer)->id;
    }],
    'accounts in the reports' => ['/api/reports/parties?', 'parties.*.id', ['ahmad', 'cus-7'], fn (): int => $this->customer->id],
]);

test('a branch device finds a customer by a name typed in small letters', function (): void {
    config(['branch-sync.mode' => 'central']);
    BranchSyncDevice::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'device_uuid' => (string) Str::uuid(),
        'name' => 'Desktop', 'token_hash' => hash('sha256', 'device-secret'), 'is_active' => true]);

    $this->withToken('device-secret')->getJson('/api/branch-sync/pos-catalog?entity=customers&search=ahmad')
        ->assertOk()->assertJsonPath('rows.*.id', [$this->customer->id]);
});

test('a report is filtered by text typed in small letters', function (string $report, array $typed): void {
    ($this->voucher)('receipt', 'RC-7', ['party_id' => $this->customer->id, 'notes' => 'Paid at Home']);
    ($this->voucher)('payment', 'PY-7', ['expense_category' => 'Office Rent', 'notes' => 'Monthly Rent']);
    ($this->voucher)('payment', 'PY-8', ['expense_category' => 'Water']);

    foreach ($typed as $text) {
        expect($this->getJson("/api/reports/{$report}?search=".urlencode($text))->assertOk()->json('total'))->toBe(1, "«{$text}» finds one row");
    }
})->with([
    'balances' => ['balances', ['ahmad', 'cus-7']],
    'stock' => ['inventory', ['green', 'tea-42', 'abc-6291']],
    'cash' => ['cashflow', ['rc-7', 'ahmad', 'paid at home']],
    'expenses' => ['expenses', ['py-7', 'office rent', 'monthly rent']],
]);

test('a whole number typed in small letters opens its document before a newer one that contains it', function (string $type, Closure $open, string $current): void {
    [$document, $longer] = match ($type) {
        'purchase' => [($this->purchase)('NX-1', $this->supplier->id), ($this->purchase)('NX-12', $this->supplier->id)],
        'purchase return' => [($this->purchaseReturn)('NX-1'), ($this->purchaseReturn)('NX-12')],
        'receipt', 'payment' => [($this->voucher)($type, 'NX-1', ['party_id' => $this->customer->id]), ($this->voucher)($type, 'NX-12', ['party_id' => $this->customer->id])],
        default => [($this->order)('NX-1', ['type' => $type]), ($this->order)('NX-12', ['type' => $type])],
    };

    foreach (['NX-1' => $document, 'nx-1' => $document, 'nx-12' => $longer] as $typed => $expected) {
        $open->call($this, $typed)->assertSet($current, $expected->id);
    }
})->with([
    'sales page' => ['wholesale', fn (string $typed): Testable => Livewire::test('pages::tenant.sales.invoices')
        ->set('searchInvoiceQuery', $typed)->call('searchInvoice'), 'currentOrderId'],
    'wholesale screen' => ['wholesale', fn (string $typed): Testable => Livewire::test('pages::tenant.wholesale.sales')
        ->set('invoiceSearch', $typed)->call('searchOldInvoice'), 'currentInvoiceId'],
    'cash desk' => ['pos', fn (string $typed): Testable => Livewire::test('pages::tenant.pos.sales')
        ->set('searchInvoiceQuery', $typed)->call('searchInvoice'), 'currentInvoiceId'],
    'purchases page' => ['purchase', fn (string $typed): Testable => Livewire::test('pages::tenant.purchases.invoices')
        ->set('searchPurchaseQuery', $typed)->call('searchPurchase'), 'currentPurchaseId'],
    'sales returns page' => ['return', fn (string $typed): Testable => Livewire::test('pages::tenant.returns.index')->set('kind', 'sale')
        ->set('returnSearch', $typed)->call('searchReturn'), 'currentReturnId'],
    'purchase returns page' => ['purchase return', fn (string $typed): Testable => Livewire::test('pages::tenant.returns.index')->set('kind', 'purchase')
        ->set('returnSearch', $typed)->call('searchReturn'), 'currentReturnId'],
    'receipts page' => ['receipt', fn (string $typed): Testable => Livewire::test('pages::tenant.accounting.receipts')
        ->set('voucherArchiveSearch', $typed)->call('searchVoucherArchive'), 'paymentId'],
    'payments page' => ['payment', fn (string $typed): Testable => Livewire::test('pages::tenant.accounting.payment')
        ->set('voucherArchiveSearch', $typed)->call('searchVoucherArchive'), 'paymentId'],
    'receipts of the wholesale screen' => ['receipt', fn (string $typed): Testable => Livewire::test('pages::tenant.wholesale.sales')
        ->set('receiptSearch', $typed)->call('searchOldReceipt'), 'editingReceiptId'],
]);

test('the app lists the document with the whole number typed first', function (string $type, string $address, string $first): void {
    [$document] = $type === 'purchase'
        ? [($this->purchase)('NX-1', $this->supplier->id), ($this->purchase)('NX-12', $this->supplier->id)]
        : [($this->order)('NX-1'), ($this->order)('NX-12')];

    foreach (['NX-1', 'nx-1'] as $typed) {
        $this->getJson($address.'?branch_id='.$this->branch->id.'&search='.$typed)->assertOk()->assertJsonPath($first, $document->id);
    }
})->with([
    'purchase invoices' => ['purchase', '/api/pos/purchases/search', 'purchases.0.id'],
    'sales invoices' => ['sale', '/api/pos/sales-invoices/search', 'invoices.0.id'],
]);

test('a name typed in small letters opens the invoice or voucher of that account', function (): void {
    [$sale, $purchase] = [($this->order)('AX-7'), ($this->purchase)('PX-7', $this->supplier->id)];
    $voucher = ($this->voucher)('receipt', 'RC-7', ['party_id' => $this->customer->id]);

    Livewire::test('pages::tenant.sales.invoices')->set('searchInvoiceQuery', 'ahmad')->call('searchInvoice')->assertSet('currentOrderId', $sale->id);
    Livewire::test('pages::tenant.purchases.invoices')->set('searchPurchaseQuery', 'zaid')->call('searchPurchase')->assertSet('currentPurchaseId', $purchase->id);
    Livewire::test('pages::tenant.accounting.receipts')->set('voucherArchiveSearch', 'ahmad')->call('searchVoucherArchive')->assertSet('paymentId', $voucher->id);
    Livewire::test('pages::tenant.wholesale.sales')->set('receiptSearch', 'rc-7')->call('searchOldReceipt')->assertSet('editingReceiptId', $voucher->id);
});

test('a percent sign or an underscore typed after a name is not a wildcard', function (string $typed, int $found): void {
    ($this->order)('AX-7');
    ($this->order)('RX-7', ['type' => 'return']);
    ($this->purchase)('PX-7', $this->customer->id);
    ($this->voucher)('receipt', 'RC-7', ['party_id' => $this->customer->id]);

    foreach (['purchases', 'sales-invoices'] as $documents) {
        $list = $documents === 'purchases' ? 'purchases' : 'invoices';
        $this->getJson("/api/pos/{$documents}/search?branch_id={$this->branch->id}&search=".urlencode($typed))->assertOk()->assertJsonCount($found, $list);
    }
    $return = Livewire::test('pages::tenant.returns.index')->set('kind', 'sale')->set('returnSearch', $typed)->call('searchReturn');
    $voucher = Livewire::test('pages::tenant.accounting.receipts')->set('voucherArchiveSearch', $typed)->call('searchVoucherArchive');
    expect(count(array_filter([$return->get('currentReturnId'), $voucher->get('paymentId')])))->toBe($found * 2);
})->with([['ahmad', 1], ['ahmad%', 0], ['ahmad_', 0]]);

test('a percent sign in a saved name is found when it is typed', function (): void {
    $party = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'Fifty 50% Off_Shop', 'type' => 'both', 'is_active' => true]);
    ($this->order)('AX-7');
    $sale = ($this->order)('AX-8', ['customer_id' => $party->id, 'customer_name' => $party->name]);
    ($this->purchase)('PX-7', $this->supplier->id);
    $purchase = ($this->purchase)('PX-8', $party->id);

    foreach (['50% off', 'off_shop'] as $typed) {
        $this->getJson('/api/pos/purchases/search?branch_id='.$this->branch->id.'&search='.urlencode($typed))->assertOk()->assertJsonPath('purchases.*.id', [$purchase->id]);
        $this->getJson('/api/pos/sales-invoices/search?branch_id='.$this->branch->id.'&search='.urlencode($typed))->assertOk()->assertJsonPath('invoices.*.id', [$sale->id]);
    }
})->skip(fn (): bool => DB::getDriverName() !== 'pgsql', 'SQLite has no default escape character in «like».');
