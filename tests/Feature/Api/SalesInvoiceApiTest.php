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
use App\Models\User;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'Sales tenant', 'is_active' => true]);
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'is_owner' => true, 'is_active' => true]);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Main']);
    $this->product = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'Teapot', 'cost_price' => 4]);
    $this->stock = BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'product_id' => $this->product->id, 'stock_quantity' => 20, 'retail_price' => 10]);
    $this->customer = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'Customer', 'type' => 'customer',
        'is_active' => true, 'opening_balance' => 0, 'current_balance' => 0]);
    $this->payload = ['branch_id' => $this->branch->id, 'customer_id' => $this->customer->id,
        'items' => [['product_id' => $this->product->id, 'quantity' => 5, 'bonus' => 1, 'price' => 23]],
        'discount' => 15, 'tax_percent' => 16, 'paid_amount' => 40, 'payment_method' => 'cash', 'notes' => 'App sale',
        'operation_uuid' => (string) Str::uuid()];
    $this->actingAs($this->user);
});

test('a sales invoice from the app is saved like the web page: tax included, bonus from stock, receipt kept', function (): void {
    $response = $this->postJson('/api/pos/sales-invoices', $this->payload)->assertCreated()
        ->assertJsonPath('invoice.type', 'wholesale')
        ->assertJsonPath('invoice.subtotal', 115)
        ->assertJsonPath('invoice.total', 100)
        ->assertJsonPath('invoice.tax_amount', 13.79)
        ->assertJsonPath('invoice.items.0.bonus', 1)
        ->assertJsonPath('invoice.items.0.cost', 4)
        ->assertJsonPath('invoice.paid_amount', 40)
        ->assertJsonPath('invoice.receipts.0.amount', 40)
        ->assertJsonPath('invoice.editable', true);
    $orderId = $response->json('invoice.id');
    $order = Order::find($orderId);
    // 5 sold + 1 bonus leave the stock; the bonus still costs the store.
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(14.0)
        ->and((float) $order->total_cost)->toBe(24.0)
        ->and((float) $order->total_profit)->toBe(round(100 - 13.79 - 24, 2))
        ->and($order->invoice_number)->toStartWith('A'.$this->branch->id.'-')
        ->and((float) $this->customer->fresh()->current_balance)->toBe(60.0);
    // The offline queue may send it again: nothing is sold twice.
    $this->postJson('/api/pos/sales-invoices', $this->payload)->assertCreated()
        ->assertHeader('Idempotency-Replayed', 'true')->assertJsonPath('invoice.id', $orderId);
    expect(Order::count())->toBe(1)->and((float) $this->stock->fresh()->stock_quantity)->toBe(14.0);
});

test('editing a sales invoice moves stock and the customer balance by the difference only', function (): void {
    $orderId = $this->postJson('/api/pos/sales-invoices', $this->payload)->json('invoice.id');
    $edit = array_replace($this->payload, ['order_id' => $orderId, 'operation_uuid' => (string) Str::uuid(),
        'discount' => 0, 'items' => [['product_id' => $this->product->id, 'quantity' => 2, 'price' => 23]]]);
    $this->postJson('/api/pos/sales-invoices', $edit)->assertOk()->assertJsonPath('invoice.total', 46);
    // 6 taken became 2; the 40 already received stays, so 6 is still owed.
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(18.0)
        ->and(Order::count())->toBe(1)
        ->and((float) $this->customer->fresh()->current_balance)->toBe(6.0)
        ->and((float) Payment::where('order_id', $orderId)->sum('amount'))->toBe(40.0);
});

test('a receipt on a saved invoice settles it and lowers the customer balance', function (): void {
    $orderId = $this->postJson('/api/pos/sales-invoices', $this->payload)->json('invoice.id');
    $this->postJson("/api/pos/sales-invoices/{$orderId}/receipts", ['amount' => 60, 'payment_method' => 'card'])
        ->assertOk()->assertJsonPath('invoice.paid_amount', 100)->assertJsonCount(2, 'invoice.receipts');
    expect(Order::find($orderId)->payment_status)->toBe('paid')
        ->and((float) $this->customer->fresh()->current_balance)->toBe(0.0);
    // Changing a receipt moves the balance by the difference only.
    $paymentId = Payment::where('order_id', $orderId)->where('amount', 60)->value('id');
    $this->postJson("/api/pos/sales-invoices/{$orderId}/receipts", ['payment_id' => $paymentId, 'amount' => 50, 'payment_method' => 'cash'])
        ->assertOk()->assertJsonPath('invoice.paid_amount', 90);
    expect((float) $this->customer->fresh()->current_balance)->toBe(10.0);
});

test('sales invoices are browsed, listed and deleted with or without their receipts', function (): void {
    $first = $this->postJson('/api/pos/sales-invoices', $this->payload)->json('invoice.id');
    $second = $this->postJson('/api/pos/sales-invoices', array_replace($this->payload,
        ['operation_uuid' => (string) Str::uuid(), 'paid_amount' => 0]))->json('invoice.id');
    $query = '/api/pos/sales-invoices?branch_id='.$this->branch->id;
    $this->getJson($query)->assertOk()->assertJsonPath('invoice.id', $second);
    $this->getJson($query.'&before='.$second)->assertOk()->assertJsonPath('invoice.id', $first);
    $this->getJson($query.'&after='.$first)->assertOk()->assertJsonPath('invoice.id', $second);
    $this->getJson($query.'&search='.Order::find($first)->invoice_number)->assertOk()->assertJsonPath('invoice.id', $first);
    $this->getJson('/api/pos/sales-invoices/search?branch_id='.$this->branch->id.'&search=Custom')
        ->assertOk()->assertJsonCount(2, 'invoices')->assertJsonPath('invoices.0.id', $second);
    expect((float) $this->customer->fresh()->current_balance)->toBe(160.0);

    // Kept receipts stay the customer's: the balance drops by the whole invoice.
    $this->deleteJson("/api/pos/sales-invoices/{$first}")->assertOk();
    expect(Payment::where('amount', 40)->first()->order_id)->toBeNull()
        ->and((float) $this->customer->fresh()->current_balance)->toBe(60.0)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(14.0);
    $this->deleteJson("/api/pos/sales-invoices/{$second}?delete_receipts=1")->assertOk();
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(20.0)
        ->and((float) $this->customer->fresh()->current_balance)->toBe(-40.0)
        ->and(Order::count())->toBe(0);
});

test('the invoice screen learns what the user may see', function (): void {
    $this->getJson('/api/pos/sales-invoices/setup')->assertOk()
        ->assertJsonPath('show_tax', true)->assertJsonPath('tax_percent', 16)->assertJsonPath('can_view_cost', true);
});

test('a sales invoice needs a customer and the sales permission', function (): void {
    $this->postJson('/api/pos/sales-invoices', array_replace($this->payload, ['customer_id' => 999999]))
        ->assertUnprocessable()->assertJsonValidationErrors('customer_id');
    $cashier = User::factory()->create(['tenant_id' => $this->tenant->id, 'is_owner' => false, 'is_active' => true]);
    $this->actingAs($cashier)->postJson('/api/pos/sales-invoices', array_replace($this->payload,
        ['operation_uuid' => (string) Str::uuid()]))->assertForbidden();
    expect(Order::count())->toBe(0);
});

test('a receipt on a saved invoice sent again from the device queue is saved once', function (): void {
    $orderId = $this->postJson('/api/pos/sales-invoices', $this->payload)->json('invoice.id');
    $receipt = ['branch_id' => $this->branch->id, 'amount' => 60, 'payment_method' => 'cash',
        'operation_uuid' => (string) Str::uuid(), 'offline_sold_at' => now()->subHour()->toIso8601String()];
    $this->postJson("/api/pos/sales-invoices/{$orderId}/receipts", $receipt)->assertOk();
    $this->postJson("/api/pos/sales-invoices/{$orderId}/receipts", $receipt)->assertOk()->assertHeader('Idempotency-Replayed', 'true');
    expect(Payment::where('order_id', $orderId)->where('amount', 60)->count())->toBe(1)
        ->and((float) $this->customer->fresh()->current_balance)->toBe(0.0);
});

test('a product movement lists the branch sales, returns and purchases the user may see', function (): void {
    $sold = fn (int $quantity, int $price) => $this->postJson('/api/pos/sales-invoices', array_replace($this->payload, ['operation_uuid' => (string) Str::uuid(),
        'paid_amount' => 0, 'items' => [['product_id' => $this->product->id, 'quantity' => $quantity, 'price' => $price]]]))->assertCreated();
    $sold(5, 23);
    $this->travel(1)->minutes();
    $supplier = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'Supplier', 'type' => 'supplier', 'is_active' => true]);
    $this->postJson('/api/pos/purchases', ['branch_id' => $this->branch->id, 'supplier_id' => $supplier->id, 'invoice_date' => today()->toDateString(),
        'items' => [['product_id' => $this->product->id, 'quantity' => 10, 'price' => 4]]])->assertCreated();
    $this->travel(1)->minutes();
    $sold(2, 30);
    $movement = "/api/pos/products/{$this->product->id}/movement";
    $this->getJson("{$movement}?branch_id={$this->branch->id}")->assertOk()->assertJsonPath('product', 'Teapot')->assertJsonCount(3, 'rows')
        ->assertJsonPath('rows.0.label', 'بيع')->assertJsonPath('rows.0.party', 'Customer')->assertJsonPath('rows.0.quantity', 2)
        ->assertJsonPath('rows.0.price', 30)->assertJsonPath('rows.1.label', 'شراء')->assertJsonPath('rows.1.party', 'Supplier');

    $this->travel(1)->minutes();
    $return = Order::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'invoice_number' => 'R-1', 'type' => 'return',
        'status' => 'completed', 'subtotal' => -23, 'total' => -23, 'paid_amount' => 0]);
    foreach ([true, false] as $sound) {
        $return->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id, 'quantity' => -1, 'unit_price' => 23,
            'total_price' => -23, 'cost_price' => 4, 'total_cost' => -4, 'returned_to_stock' => $sound]);
    }
    $rows = collect($this->getJson("{$movement}?branch_id={$this->branch->id}")->assertOk()->assertJsonPath('rows.0.party', 'زبون عام')->json('rows'));
    expect($rows)->toHaveCount(5)->and($rows->take(2)->pluck('label')->sort()->values()->all())->toBe(['مرتجع تالف', 'مرتجع سليم']);

    $second = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Second']);
    $this->getJson("{$movement}?branch_id={$second->id}")->assertOk()->assertJsonCount(0, 'rows');

    // Without the purchases permission the cost paid to suppliers stays hidden.
    $role = Role::create(['tenant_id' => $this->tenant->id, 'name' => 'Seller']);
    $seller = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'role_id' => $role->id, 'is_owner' => false, 'is_active' => true]);
    $this->actingAs($seller)->getJson($movement)->assertForbidden();
    $role->permissions()->attach(Permission::firstOrCreate(['name' => 'sales_invoices.view'], ['display_name' => 's', 'group' => 's']));
    $this->actingAs($seller->fresh())->getJson($movement)->assertOk()->assertJsonCount(2, 'rows')->assertJsonMissing(['kind' => 'purchase']);

    $other = Tenant::create(['name' => 'Other', 'is_active' => true]);
    $foreign = Product::create(['tenant_id' => $other->id, 'name' => 'Foreign']);
    $this->getJson("/api/pos/products/{$foreign->id}/movement")->assertNotFound();
});
