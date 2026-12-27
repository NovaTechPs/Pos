<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Tenant::create(['id' => 1, 'name' => 'Wholesale', 'is_active' => true]);
    $this->user = User::factory()->create(['tenant_id' => 1, 'type' => 'tenant_user', 'is_owner' => true, 'is_active' => true]);
    $this->branch = Branch::create(['tenant_id' => 1, 'name' => 'Main']);
    $this->product = Product::create(['tenant_id' => 1, 'name' => 'Wholesale item', 'cost_price' => 3]);
    $this->stock = BranchProduct::create(['tenant_id' => 1, 'branch_id' => $this->branch->id, 'product_id' => $this->product->id, 'stock_quantity' => 20, 'wholesale_price' => 10, 'retail_price' => 12, 'min_wholesale_quantity' => 2]);
    $this->party = Party::create(['tenant_id' => 1, 'branch_id' => $this->branch->id, 'type' => 'customer', 'name' => 'Customer', 'is_active' => true, 'current_balance' => 100]);
    $this->payload = ['branch_id' => $this->branch->id, 'customer_id' => $this->party->id, 'items' => [['product_id' => $this->product->id, 'quantity' => 2, 'price' => 8]],
        'discount_type' => 'percentage', 'discount_rate' => 10, 'paid_amount' => 4, 'payment_method' => 'cash', 'operation_uuid' => (string) Str::uuid()];
    $this->actingAs($this->user);
});

test('wholesale prices discount balances and idempotent edits stay consistent', function () {
    $response = $this->postJson('/api/wholesale/orders', $this->payload)->assertCreated()->assertJsonPath('order.total', 14.4)->assertJsonPath('order.previous_balance', 100);
    $id = $response->json('order.id');
    $number = $response->json('order.invoice_number');
    $this->postJson('/api/wholesale/orders', $this->payload)->assertCreated();
    expect(Order::count())->toBe(1)->and((float) $this->stock->fresh()->stock_quantity)->toBe(18.0)->and((float) $this->party->fresh()->current_balance)->toBe(110.4);
    $edit = array_replace($this->payload, ['invoice_id' => $id, 'items' => [['product_id' => $this->product->id, 'quantity' => 3, 'price' => 9]], 'discount_type' => 'fixed', 'discount_amount' => 2, 'paid_amount' => 5, 'operation_uuid' => (string) Str::uuid()]);
    $this->postJson('/api/wholesale/orders', $edit)->assertCreated()->assertJsonPath('order.id', $id)->assertJsonPath('order.invoice_number', $number)->assertJsonPath('order.total', 25);
    $this->postJson('/api/wholesale/orders', $edit)->assertCreated();
    expect(Order::count())->toBe(1)->and((float) $this->stock->fresh()->stock_quantity)->toBe(17.0)->and((float) $this->party->fresh()->current_balance)->toBe(120.0)->and(Payment::count())->toBe(1);
    $edit['operation_uuid'] = (string) Str::uuid();
    $edit['items'][0]['quantity'] = 4;
    $this->postJson('/api/wholesale/orders', $edit)->assertCreated();
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(16.0)->and((float) $this->party->fresh()->current_balance)->toBe(129.0);
    $this->getJson('/api/wholesale/invoice?branch_id='.$this->branch->id.'&id='.$id)->assertOk()->assertJsonPath('order.id', $id);
    $this->getJson('/api/wholesale/price-history?branch_id='.$this->branch->id.'&customer_id='.$this->party->id.'&product_id='.$this->product->id)->assertOk()->assertJsonCount(1, 'history');
});

test('wholesale checkout records an overpayment as customer credit and reverses it on edit', function () {
    $payment = array_replace($this->payload, ['paid_amount' => 150]);
    $sale = $this->postJson('/api/wholesale/orders', $payment)->assertCreated()
        ->assertJsonPath('order.paid_amount', 14.4)
        ->assertJsonPath('order.collected_amount', 150);
    $id = $sale->json('order.id');
    expect((float) $this->party->fresh()->current_balance)->toBe(-35.6)
        ->and(Payment::count())->toBe(1)
        ->and((float) Payment::sum('amount'))->toBe(150.0);
    $invoice = $this->getJson('/api/wholesale/invoice?branch_id='.$this->branch->id.'&id='.$id)->assertOk();
    expect((float) $invoice->json('order.collected_amount'))->toBe(150.0);

    $edit = array_replace($payment, ['invoice_id' => $id, 'paid_amount' => 5, 'operation_uuid' => (string) Str::uuid()]);
    $this->postJson('/api/wholesale/orders', $edit)->assertCreated();
    expect((float) $this->party->fresh()->current_balance)->toBe(109.4)
        ->and(Payment::count())->toBe(1)
        ->and((float) Payment::sum('amount'))->toBe(5.0);
});

test('an invoice linked receipt is updated separately and keeps one receipt', function () {
    $id = $this->postJson('/api/wholesale/orders', $this->payload)->assertCreated()->json('order.id');

    $this->patchJson('/api/wholesale/invoice/'.$id.'/receipt', [
        'branch_id' => $this->branch->id,
        'customer_id' => $this->party->id,
        'amount' => 20,
        'payment_method' => 'bank_transfer',
        'payment_date' => '2026-11-09',
        'notes' => 'دفعة معدلة',
    ])->assertOk()
        ->assertJsonPath('order.id', $id)
        ->assertJsonPath('order.collected_amount', 20)
        ->assertJsonPath('voucher.amount', '20.00')
        ->assertJsonPath('voucher.payment_method', 'bank_transfer');

    expect((float) Order::find($id)->paid_amount)->toBe(14.4)
        ->and((float) $this->party->fresh()->current_balance)->toBe(94.4)
        ->and(Payment::query()->where('order_id', $id)->count())->toBe(1);
    $this->postJson('/api/wholesale/orders', array_replace($this->payload, [
        'invoice_id' => $id,
        'paid_amount' => 20,
        'payment_method' => 'bank_transfer',
        'operation_uuid' => (string) Str::uuid(),
    ]))->assertCreated();
    $receipt = Payment::query()->where('order_id', $id)->sole();
    expect($receipt->notes)->toBe('دفعة معدلة')->and($receipt->payment_date->toDateString())->toBe('2026-11-09');
    $this->getJson('/api/wholesale/invoice?branch_id='.$this->branch->id.'&id='.$id)
        ->assertOk()->assertJsonPath('order.linked_receipt.amount', '20.00');
});

test('invalid edit rolls back the old invoice inventory and balance', function () {
    $id = $this->postJson('/api/wholesale/orders', $this->payload)->assertCreated()->json('order.id');
    $edit = array_replace($this->payload, ['invoice_id' => $id, 'paid_amount' => -1, 'operation_uuid' => (string) Str::uuid()]);
    $this->postJson('/api/wholesale/orders', $edit)->assertUnprocessable();
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(18.0)->and((float) $this->party->fresh()->current_balance)->toBe(110.4)->and(Order::find($id)->items()->count())->toBe(1)->and(Payment::count())->toBe(1);
});

test('standalone receipts can be edited and replayed without double credit', function () {
    $payload = ['branch_id' => $this->branch->id, 'customer_id' => $this->party->id, 'amount' => 30, 'payment_method' => 'cash', 'payment_date' => '2026-10-31', 'operation_uuid' => (string) Str::uuid()];
    $id = $this->postJson('/api/wholesale/receipts', $payload)->assertCreated()->assertJsonPath('voucher.previous_balance', 100)->json('voucher.id');
    $this->postJson('/api/wholesale/receipts', $payload)->assertCreated();
    expect((float) $this->party->fresh()->current_balance)->toBe(70.0);
    $payload = array_replace($payload, ['receipt_id' => $id, 'amount' => 40, 'operation_uuid' => (string) Str::uuid()]);
    $this->postJson('/api/wholesale/receipts', $payload)->assertCreated();
    expect((float) $this->party->fresh()->current_balance)->toBe(60.0)->and(Payment::count())->toBe(1);
    $this->getJson('/api/wholesale/receipts?branch_id='.$this->branch->id.'&id='.$id)->assertOk()->assertJsonPath('voucher.id', $id);
});

test('wholesale workspace rejects foreign branches parties and invoices', function () {
    Tenant::create(['id' => 2, 'name' => 'Other', 'is_active' => true]);
    $branch = Branch::create(['tenant_id' => 2, 'name' => 'Foreign']);
    $this->getJson('/api/wholesale/invoice?branch_id='.$branch->id)->assertNotFound();
    $this->getJson('/api/wholesale/products?branch_id='.$this->branch->id)->assertOk()->assertJsonPath('workspace_version', 1);
    $this->getJson('/api/wholesale/invoice?branch_id='.$this->branch->id.'&id=999999')->assertNotFound();
    $this->payload['customer_id'] = Party::create(['tenant_id' => 2, 'type' => 'customer', 'name' => 'Foreign', 'is_active' => true])->id;
    $this->postJson('/api/wholesale/orders', $this->payload)->assertNotFound();
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(20.0)->and(Order::count())->toBe(0);
});

test('unified stock editing restores each source branch and supports replacing products', function () {
    TenantSetting::set(1, 'unified_stock', '1');
    $second = Branch::create(['tenant_id' => 1, 'name' => 'Second']);
    $otherStock = BranchProduct::create(['tenant_id' => 1, 'branch_id' => $second->id, 'product_id' => $this->product->id, 'stock_quantity' => 10]);
    $this->stock->update(['stock_quantity' => 1]);
    $this->payload['items'][0]['quantity'] = 4;
    $id = $this->postJson('/api/wholesale/orders', $this->payload)->assertCreated()->json('order.id');
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(0.0)->and((float) $otherStock->fresh()->stock_quantity)->toBe(7.0);
    $product = Product::create(['tenant_id' => 1, 'name' => 'Replacement']);
    $stock = BranchProduct::create(['tenant_id' => 1, 'branch_id' => $this->branch->id, 'product_id' => $product->id, 'stock_quantity' => 10, 'retail_price' => 5]);
    $edit = array_replace($this->payload, ['invoice_id' => $id, 'discount_rate' => 0, 'paid_amount' => 0, 'items' => [['product_id' => $product->id, 'quantity' => 2]], 'operation_uuid' => (string) Str::uuid()]);
    $this->postJson('/api/wholesale/orders', $edit)->assertCreated();
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(1.0)->and((float) $otherStock->fresh()->stock_quantity)->toBe(10.0)->and((float) $stock->fresh()->stock_quantity)->toBe(8.0);
    $edit['operation_uuid'] = (string) Str::uuid();
    $edit['items'][0]['quantity'] = 3;
    $this->postJson('/api/wholesale/orders', $edit)->assertCreated();
    expect((float) $stock->fresh()->stock_quantity)->toBe(7.0);
});

test('editing a receipt to another customer reverses the old credit', function () {
    $payload = ['branch_id' => $this->branch->id, 'customer_id' => $this->party->id, 'amount' => 30, 'payment_method' => 'cash', 'payment_date' => '2026-10-31'];
    $id = $this->postJson('/api/wholesale/receipts', $payload)->assertCreated()->json('voucher.id');
    $other = Party::create(['tenant_id' => 1, 'type' => 'customer', 'name' => 'Second customer', 'is_active' => true, 'current_balance' => 80]);
    $payload['receipt_id'] = $id;
    $payload['customer_id'] = $other->id;
    $this->postJson('/api/wholesale/receipts', $payload)->assertCreated();
    expect((float) $this->party->fresh()->current_balance)->toBe(100.0)->and((float) $other->fresh()->current_balance)->toBe(50.0);
});

test('staff with view permission cannot write wholesale sales or receipts', function () {
    $permission = Permission::firstOrCreate(['name' => 'wholesale_sales.view'], ['display_name' => 'Wholesale', 'group' => 'Wholesale']);
    $role = Role::create(['tenant_id' => 1, 'name' => 'View only']);
    $role->permissions()->attach($permission);
    $staff = User::factory()->create(['tenant_id' => 1, 'type' => 'tenant_user', 'role_id' => $role->id, 'is_owner' => false, 'is_active' => true]);
    $this->actingAs($staff)->getJson('/api/wholesale/products?branch_id='.$this->branch->id)->assertOk();
    $this->postJson('/api/wholesale/orders', $this->payload)->assertForbidden();
    $this->getJson('/api/wholesale/receipts?branch_id='.$this->branch->id)->assertForbidden();
    $this->postJson('/api/wholesale/receipts', [])->assertForbidden();
});

test('wholesale parties include all tenant branches and exclude inactive and foreign parties', function () {
    $this->user->update(['is_owner' => false, 'branch_id' => $this->branch->id]);
    $permission = Permission::firstOrCreate(['name' => 'wholesale_sales.view'], ['display_name' => 'Wholesale', 'group' => 'Wholesale']);
    $role = Role::create(['tenant_id' => 1, 'name' => 'Wholesale reader']);
    $role->permissions()->attach($permission);
    $this->user->update(['role_id' => $role->id]);
    $supplier = Party::create(['tenant_id' => 1, 'name' => 'Supplier', 'code' => 'S00000001', 'type' => 'supplier', 'is_active' => true]);
    Party::create(['tenant_id' => 1, 'name' => 'Inactive', 'type' => 'supplier', 'is_active' => false]);
    $otherBranch = Branch::create(['tenant_id' => 1, 'name' => 'Other']);
    Party::create(['tenant_id' => 1, 'branch_id' => $otherBranch->id, 'name' => 'Other branch', 'type' => 'supplier', 'is_active' => true]);
    Tenant::create(['id' => 2, 'name' => 'Other tenant', 'is_active' => true]);
    Party::create(['tenant_id' => 2, 'name' => 'Foreign', 'type' => 'supplier', 'is_active' => true]);
    $this->actingAs($this->user->fresh())->getJson('/api/wholesale/parties')->assertOk()->assertJsonCount(3, 'parties')->assertJsonFragment(['code' => $supplier->code]);
});

test('supplier wholesale sales and edits reduce payable while receipts increase it', function () {
    $this->party->update(['type' => 'supplier']);
    $id = $this->postJson('/api/wholesale/orders', $this->payload)->assertCreated()->json('order.id');
    expect((float) $this->party->fresh()->current_balance)->toBe(89.6);
    $edit = array_replace($this->payload, ['invoice_id' => $id, 'paid_amount' => 0, 'operation_uuid' => (string) Str::uuid()]);
    $this->postJson('/api/wholesale/orders', $edit)->assertCreated();
    expect((float) $this->party->fresh()->current_balance)->toBe(85.6);
    $this->getJson('/api/wholesale/price-history?branch_id='.$this->branch->id.'&customer_id='.$this->party->id.'&product_id='.$this->product->id)->assertOk();
    $payload = ['branch_id' => $this->branch->id, 'customer_id' => $this->party->id, 'amount' => 20, 'payment_method' => 'cash', 'payment_date' => '2026-11-01'];
    $receipt = $this->postJson('/api/wholesale/receipts', $payload)->assertCreated()->json('voucher.id');
    expect((float) $this->party->fresh()->current_balance)->toBe(105.6);
    $payload['receipt_id'] = $receipt;
    $payload['customer_id'] = Party::create(['tenant_id' => 1, 'name' => 'New customer', 'type' => 'customer', 'is_active' => true, 'current_balance' => 50])->id;
    $this->postJson('/api/wholesale/receipts', $payload)->assertCreated();
    expect((float) $this->party->fresh()->current_balance)->toBe(85.6);
});

test('staff can invoice tenant parties from another branch and update their linked receipts', function (string $endpoint, string $type) {
    $otherBranch = Branch::create(['tenant_id' => 1, 'name' => 'Party branch']);
    $this->party->update(['branch_id' => $otherBranch->id, 'type' => $type]);
    $otherStock = BranchProduct::create(['tenant_id' => 1, 'branch_id' => $otherBranch->id, 'product_id' => $this->product->id, 'retail_price' => 12, 'stock_quantity' => 50]);
    $role = Role::create(['tenant_id' => 1, 'name' => 'Tenant party seller']);
    foreach (['wholesale_sales.view', 'wholesale_sales.create', 'wholesale_sales.edit', 'pos.sale.checkout', 'pos.view', 'sales_invoices.edit'] as $name) {
        $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['display_name' => $name, 'group' => 'Sales']));
    }
    $this->user->update(['is_owner' => false, 'branch_id' => $this->branch->id, 'role_id' => $role->id]);
    $this->actingAs($this->user->fresh());
    $payload = array_replace($this->payload, ['items' => [['product_id' => $this->product->id, 'quantity' => 2, 'price' => 12]], 'discount_type' => 'fixed', 'discount_amount' => 0, 'discount_rate' => 0]);
    $id = $this->postJson($endpoint, $payload)->assertCreated()->assertJsonPath('order.customer_id', $this->party->id)->json('order.id');
    expect(Order::findOrFail($id)->branch_id)->toBe($this->branch->id)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(18.0);
    expect((float) $otherStock->fresh()->stock_quantity)->toBe(50.0);
    $receiptEndpoint = $endpoint === '/api/pos/orders' ? '/api/pos/invoices/' : '/api/wholesale/invoice/';
    $this->patchJson($receiptEndpoint.$id.'/receipt', [
        'branch_id' => $this->branch->id, 'customer_id' => $this->party->id,
        'amount' => 6, 'payment_method' => 'cash', 'payment_date' => '2026-11-19',
    ])->assertOk()->assertJsonPath('order.collected_amount', 6);
    $this->getJson('/api/wholesale/price-history?branch_id='.$this->branch->id.'&customer_id='.$this->party->id.'&product_id='.$this->product->id)->assertOk();
    $this->getJson('/api/pos/products?branch_id='.$this->branch->id.'&customer_id='.$this->party->id)->assertOk();
    $this->postJson($endpoint, array_replace($payload, ['branch_id' => $otherBranch->id, 'operation_uuid' => (string) Str::uuid()]))->assertNotFound();
    $this->party->update(['is_active' => false]);
    $this->postJson($endpoint, array_replace($payload, ['operation_uuid' => (string) Str::uuid()]))->assertNotFound();
    Tenant::create(['id' => 2, 'name' => 'Foreign tenant', 'is_active' => true]);
    $foreign = Party::create(['tenant_id' => 2, 'name' => 'Foreign party', 'type' => $type, 'is_active' => true]);
    $this->postJson($endpoint, array_replace($payload, ['customer_id' => $foreign->id, 'operation_uuid' => (string) Str::uuid()]))->assertNotFound();
    expect(Order::count())->toBe(1);
})->with(['/api/pos/orders', '/api/wholesale/orders'])->with(['customer', 'supplier', 'both']);

test('staff can receive from tenant parties across branches but cannot change the transaction branch', function (string $type) {
    $otherBranch = Branch::create(['tenant_id' => 1, 'name' => 'Party branch']);
    $this->party->update(['branch_id' => $otherBranch->id, 'type' => $type]);
    $role = Role::create(['tenant_id' => 1, 'name' => 'Tenant party receipts']);
    $permission = Permission::firstOrCreate(['name' => 'accounting.receipt.create'], ['display_name' => 'Receipts', 'group' => 'Accounting']);
    $role->permissions()->attach($permission);
    $this->user->update(['is_owner' => false, 'branch_id' => $this->branch->id, 'role_id' => $role->id]);
    $this->actingAs($this->user->fresh());
    $payload = ['branch_id' => $this->branch->id, 'customer_id' => $this->party->id, 'amount' => 30, 'payment_method' => 'cash', 'payment_date' => '2026-11-19', 'operation_uuid' => (string) Str::uuid()];
    $id = $this->postJson('/api/wholesale/receipts', $payload)->assertCreated()->json('voucher.id');
    $this->postJson('/api/wholesale/receipts', $payload)->assertCreated();
    expect(Payment::findOrFail($id)->branch_id)->toBe($this->branch->id)
        ->and(Payment::count())->toBe(1)
        ->and((float) $this->party->fresh()->current_balance)->toBe($type === 'supplier' ? 130.0 : 70.0);
    $this->postJson('/api/wholesale/receipts', array_replace($payload, ['branch_id' => $otherBranch->id, 'operation_uuid' => (string) Str::uuid()]))->assertNotFound();
    $this->party->update(['is_active' => false]);
    $this->postJson('/api/wholesale/receipts', array_replace($payload, ['operation_uuid' => (string) Str::uuid()]))->assertNotFound();
    Tenant::create(['id' => 2, 'name' => 'Foreign tenant', 'is_active' => true]);
    $foreign = Party::create(['tenant_id' => 2, 'name' => 'Foreign party', 'type' => $type, 'is_active' => true]);
    $this->postJson('/api/wholesale/receipts', array_replace($payload, ['customer_id' => $foreign->id, 'operation_uuid' => (string) Str::uuid()]))->assertNotFound();
    expect(Payment::count())->toBe(1);
})->with(['customer', 'supplier', 'both']);

test('a standalone receipt without the receipt permission is refused with an Arabic message naming it', function () {
    Permission::create(['name' => 'accounting.receipt.create', 'display_name' => 'إضافة سند قبض', 'group' => 'المحاسبة']);
    $role = Role::create(['tenant_id' => 1, 'name' => 'Rep']);
    $role->permissions()->attach(Permission::create(['name' => 'wholesale_sales.view', 'display_name' => 'Wholesale', 'group' => 'Wholesale'])->id);
    $rep = User::factory()->create(['tenant_id' => 1, 'type' => 'tenant_user', 'is_owner' => false, 'is_active' => true, 'role_id' => $role->id, 'branch_id' => $this->branch->id]);
    $this->actingAs($rep);

    $this->postJson('/api/wholesale/receipts', ['branch_id' => $this->branch->id, 'customer_id' => $this->party->id, 'amount' => 1200,
        'payment_date' => '2026-11-18', 'payment_method' => 'cash', 'operation_uuid' => (string) Str::uuid()])
        ->assertForbidden()
        ->assertJsonPath('message', 'لا تملك صلاحية «إضافة سند قبض». اطلب من صاحب المتجر إضافتها لدورك من «الأدوار والصلاحيات».');

    expect(Payment::count())->toBe(0);
});

test('customer price history spans branches and sellers while excluding unrelated sales', function (string $type): void {
    $otherBranch = Branch::create(['tenant_id' => 1, 'name' => 'Other sales branch']);
    $seller = User::factory()->create(['tenant_id' => 1, 'branch_id' => $otherBranch->id]);
    $role = Role::create(['tenant_id' => 1, 'name' => 'Price reader']);
    $role->permissions()->attach(Permission::firstOrCreate(['name' => 'wholesale_sales.view'], ['display_name' => 'Wholesale', 'group' => 'Sales']));
    $this->user->update(['is_owner' => false, 'branch_id' => $this->branch->id, 'role_id' => $role->id]);
    $this->actingAs($this->user->fresh());
    $otherCustomer = Party::create(['tenant_id' => 1, 'name' => 'Another customer', 'type' => 'customer']);
    $otherProduct = Product::create(['tenant_id' => 1, 'name' => 'Another product']);
    Tenant::create(['id' => 2, 'name' => 'Foreign', 'is_active' => true]);
    $foreignCustomer = Party::create(['tenant_id' => 2, 'name' => 'Foreign customer', 'type' => 'customer']);
    $foreignProduct = Product::create(['tenant_id' => 2, 'name' => 'Foreign product']);

    $createSale = function (array $orderAttributes = [], array $itemAttributes = []): Order {
        $order = Order::create(array_replace([
            'tenant_id' => 1, 'branch_id' => $this->branch->id, 'created_by' => $this->user->id,
            'customer_id' => $this->party->id, 'invoice_number' => (string) Str::uuid(),
            'type' => 'wholesale', 'status' => 'completed', 'subtotal' => 10, 'total' => 10,
        ], $orderAttributes));
        $order->items()->create(array_replace([
            'tenant_id' => $order->tenant_id, 'product_id' => $this->product->id,
            'quantity' => 1, 'unit_price' => 10, 'total_price' => 10,
            'created_at' => '2026-11-18 12:00:00',
        ], $itemAttributes));

        return $order;
    };
    $older = $createSale([], ['created_at' => '2026-11-17 12:00:00']);
    $latest = $createSale(['branch_id' => $otherBranch->id, 'created_by' => $seller->id, 'type' => $type], ['unit_price' => 17]);
    $createSale(['customer_id' => $otherCustomer->id]);
    $createSale([], ['product_id' => $otherProduct->id]);
    $createSale(['type' => 'return']);
    $createSale(['status' => 'pending']);
    $createSale(['status' => 'cancelled']);
    $createSale()->delete();
    $foreignBranch = Branch::create(['tenant_id' => 2, 'name' => 'Foreign branch']);
    $foreignSeller = User::factory()->create(['tenant_id' => 2, 'branch_id' => $foreignBranch->id]);
    $createSale(['tenant_id' => 2, 'branch_id' => $foreignBranch->id, 'created_by' => $foreignSeller->id, 'customer_id' => $foreignCustomer->id], ['product_id' => $foreignProduct->id]);

    $query = '?branch_id='.$this->branch->id.'&customer_id='.$this->party->id.'&product_id='.$this->product->id;
    $response = $this->getJson('/api/wholesale/price-history'.$query)->assertOk()->assertJsonCount(2, 'history')
        ->assertJsonPath('history.0.order_id', $latest->id)->assertJsonPath('history.1.order_id', $older->id);
    expect((float) $response->json('history.0.unit_price'))->toBe(17.0);
    // Every customer's prices come too, with the invoice and customer name.
    $response->assertJsonCount(3, 'sales')->assertJsonPath('sales.2.order_id', $older->id);
    $sales = collect($response->json('sales'))->keyBy('order_id');
    expect($sales[$latest->id]['invoice_number'])->toBe($latest->invoice_number)
        ->and($sales[$latest->id]['customer_name'])->toBe($this->party->name)
        ->and($sales->pluck('customer_name'))->toContain($otherCustomer->name);
    // Without a customer: no customer prices, all customers' prices still listed.
    $this->getJson('/api/wholesale/price-history?branch_id='.$this->branch->id.'&product_id='.$this->product->id)->assertOk()
        ->assertJsonCount(0, 'history')->assertJsonCount(3, 'sales');
    $this->getJson('/api/wholesale/price-history?branch_id='.$this->branch->id.'&customer_id='.$foreignCustomer->id.'&product_id='.$this->product->id)->assertNotFound();
    $this->getJson('/api/wholesale/price-history?branch_id='.$this->branch->id.'&customer_id='.$this->party->id.'&product_id='.$foreignProduct->id)->assertNotFound();
})->with(['wholesale', 'pos', 'online']);
