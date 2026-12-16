<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\CustomerOrder;
use App\Models\Order;
use App\Models\Party;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CustomerOrderBook;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'Orders tenant', 'is_active' => true]);
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'is_owner' => true, 'is_active' => true]);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Main']);
    $this->teapot = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'Teapot', 'cost_price' => 4]);
    $this->cup = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'Cup', 'cost_price' => 1]);
    $this->teapotStock = BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'product_id' => $this->teapot->id, 'stock_quantity' => 10, 'retail_price' => 10]);
    $this->cupStock = BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'product_id' => $this->cup->id, 'stock_quantity' => 0, 'retail_price' => 3]);
    $this->customer = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'Shop owner', 'phone' => '0599000000',
        'type' => 'customer', 'is_active' => true, 'opening_balance' => 0, 'current_balance' => 0]);
    $this->payload = ['branch_id' => $this->branch->id, 'customer_id' => $this->customer->id, 'visit_date' => '2026-12-15',
        'notes' => 'Next visit', 'operation_uuid' => (string) Str::uuid(),
        'items' => [['product_id' => $this->teapot->id, 'quantity' => 4, 'price' => 9], ['product_id' => $this->cup->id, 'quantity' => 12, 'price' => 2.5]]];
    $this->actingAs($this->user);
});

test('an order waits for its goods without moving stock or the customer balance', function (): void {
    $response = $this->postJson('/api/pos/customer-orders', $this->payload)->assertCreated()
        ->assertJsonPath('order.status', 'waiting')
        ->assertJsonPath('order.status_label', 'بانتظار البضاعة')
        ->assertJsonPath('order.source', 'staff')
        ->assertJsonPath('order.total', 66)
        ->assertJsonPath('order.visit_date', '2026-12-15')
        ->assertJsonPath('order.short_lines', 1)
        ->assertJsonPath('order.items.1.short', 12)
        ->assertJsonPath('order.editable', true);
    expect($response->json('order.reference'))->toStartWith('ORD-')
        ->and((float) $this->teapotStock->fresh()->stock_quantity)->toBe(10.0)
        ->and((float) $this->customer->fresh()->current_balance)->toBe(0.0)
        ->and(Order::count())->toBe(0);
    // The device may send it again from its queue: it is one order.
    $this->postJson('/api/pos/customer-orders', $this->payload)->assertCreated()->assertHeader('Idempotency-Replayed', 'true');
    expect(CustomerOrder::count())->toBe(1);
});

test('a waiting order becomes ready when its goods arrive', function (): void {
    $id = $this->postJson('/api/pos/customer-orders', $this->payload)->json('order.id');
    $this->getJson('/api/pos/customer-orders?status=waiting')->assertOk()->assertJsonCount(1, 'orders');
    $this->cupStock->update(['stock_quantity' => 20]);
    $this->getJson('/api/pos/customer-orders')->assertOk()
        ->assertJsonPath('orders.0.id', $id)->assertJsonPath('orders.0.status', 'ready')->assertJsonPath('ready_count', 1);
    expect(CustomerOrder::find($id)->status)->toBe('ready');
});

test('an order is edited and cancelled while it is open', function (): void {
    $id = $this->postJson('/api/pos/customer-orders', $this->payload)->json('order.id');
    $this->postJson('/api/pos/customer-orders', array_replace($this->payload, ['order_id' => $id, 'operation_uuid' => (string) Str::uuid(),
        'items' => [['product_id' => $this->teapot->id, 'quantity' => 2, 'price' => 9]]]))
        ->assertOk()->assertJsonPath('order.status', 'ready')->assertJsonPath('order.total', 18)->assertJsonCount(1, 'order.items');
    $this->postJson("/api/pos/customer-orders/{$id}/status", ['status' => 'cancelled'])->assertOk()->assertJsonPath('order.status', 'cancelled');
    $this->postJson('/api/pos/customer-orders', array_replace($this->payload, ['order_id' => $id, 'operation_uuid' => (string) Str::uuid()]))
        ->assertUnprocessable();
});

test('the sales invoice made from an order closes it, and deleting the invoice opens it again', function (): void {
    $this->cupStock->update(['stock_quantity' => 20]);
    $id = $this->postJson('/api/pos/customer-orders', $this->payload)->assertJsonPath('order.status', 'ready')->json('order.id');
    $invoice = $this->postJson('/api/pos/sales-invoices', ['branch_id' => $this->branch->id, 'customer_id' => $this->customer->id,
        'customer_order_id' => $id, 'tax_percent' => 0, 'operation_uuid' => (string) Str::uuid(),
        'items' => [['product_id' => $this->teapot->id, 'quantity' => 4, 'price' => 9], ['product_id' => $this->cup->id, 'quantity' => 12, 'price' => 2.5]]])
        ->assertCreated()->json('invoice.id');
    $order = CustomerOrder::find($id);
    expect($order->status)->toBe('invoiced')->and((int) $order->order_id)->toBe($invoice)
        ->and((float) $this->cupStock->fresh()->stock_quantity)->toBe(8.0)
        ->and((float) $this->customer->fresh()->current_balance)->toBe(66.0);
    $this->getJson("/api/pos/customer-orders/{$id}")->assertOk()->assertJsonPath('order.editable', false)
        ->assertJsonPath('order.invoice_number', Order::find($invoice)->invoice_number);
    $this->deleteJson("/api/pos/sales-invoices/{$invoice}?delete_receipts=1")->assertOk();
    expect(CustomerOrder::find($id)->status)->toBe('ready')->and(CustomerOrder::find($id)->order_id)->toBeNull();
});

test('orders refuse a customer or a product the branch does not have', function (): void {
    $this->postJson('/api/pos/customer-orders', array_replace($this->payload, ['customer_id' => 999999]))
        ->assertUnprocessable()->assertJsonValidationErrors('customer_id');
    $other = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'Elsewhere', 'cost_price' => 1]);
    $this->postJson('/api/pos/customer-orders', array_replace($this->payload, ['operation_uuid' => (string) Str::uuid(),
        'items' => [['product_id' => $other->id, 'quantity' => 1, 'price' => 1]]]))
        ->assertUnprocessable()->assertJsonValidationErrors('items');
});

test('an order is invoiced in parts: what is in stock now, then the rest when it arrives', function (): void {
    $id = $this->postJson('/api/pos/customer-orders', $this->payload)->assertJsonPath('order.status', 'waiting')
        ->assertJsonPath('order.available_lines', 1)->json('order.id');
    $invoice = fn (array $items) => $this->postJson('/api/pos/sales-invoices', ['branch_id' => $this->branch->id,
        'customer_id' => $this->customer->id, 'customer_order_id' => $id, 'tax_percent' => 0,
        'operation_uuid' => (string) Str::uuid(), 'items' => $items])->assertCreated()->json('invoice.id');

    // The teapots are in stock: they go now, the cups stay on the order.
    $first = $invoice([['product_id' => $this->teapot->id, 'quantity' => 4, 'price' => 9]]);
    $this->getJson("/api/pos/customer-orders/{$id}")->assertOk()
        ->assertJsonPath('order.status', 'waiting')->assertJsonPath('order.partly_invoiced', true)
        ->assertJsonPath('order.items.0.delivered', 4)->assertJsonPath('order.items.0.remaining', 0)
        ->assertJsonPath('order.items.1.remaining', 12)->assertJsonPath('order.remaining_total', 30)
        ->assertJsonPath('order.invoices.0.id', $first)->assertJsonPath('order.convertible', true);

    // The cups arrive (a purchase writes the stock directly): the scheduler finds the order ready.
    DB::table('branch_products')->where('id', $this->cupStock->id)->update(['stock_quantity' => 20]);
    app(CustomerOrderBook::class)->refreshAll();
    expect(CustomerOrder::find($id)->status)->toBe('ready');

    $second = $invoice([['product_id' => $this->cup->id, 'quantity' => 12, 'price' => 2.5]]);
    $order = CustomerOrder::find($id);
    expect($order->status)->toBe('invoiced')->and((int) $order->order_id)->toBe($second);
    $this->getJson("/api/pos/customer-orders/{$id}")->assertJsonCount(2, 'order.invoices')->assertJsonPath('order.convertible', false);

    // Deleting the first invoice gives the teapots back to the order.
    $this->deleteJson("/api/pos/sales-invoices/{$first}?delete_receipts=1")->assertOk();
    $this->getJson("/api/pos/customer-orders/{$id}")->assertJsonPath('order.status', 'ready')
        ->assertJsonPath('order.items.0.remaining', 4)->assertJsonPath('order.items.1.remaining', 0)
        ->assertJsonCount(1, 'order.invoices');
});

test('an order status sent again from the device queue is not refused', function (): void {
    $id = $this->postJson('/api/pos/customer-orders', $this->payload)->json('order.id');
    $cancel = ['branch_id' => $this->branch->id, 'status' => 'cancelled', 'operation_uuid' => (string) Str::uuid()];
    $this->postJson("/api/pos/customer-orders/{$id}/status", $cancel)->assertOk();
    $this->postJson("/api/pos/customer-orders/{$id}/status", $cancel)->assertOk()
        ->assertHeader('Idempotency-Replayed', 'true')->assertJsonPath('order.status', 'cancelled');
});
