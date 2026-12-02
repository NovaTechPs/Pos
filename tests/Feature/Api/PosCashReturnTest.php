<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'Return tenant', 'is_active' => true]);
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'is_owner' => true, 'is_active' => true]);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Main']);
    $this->product = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'Teapot', 'cost_price' => 4]);
    $this->stock = BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'product_id' => $this->product->id, 'stock_quantity' => 20, 'retail_price' => 10]);
    $this->shift = Shift::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'opened_by' => $this->user->id, 'status' => 'open', 'opened_at' => now(), 'opening_cash' => 0]);
    // The cashier app's return-mode invoice: negative quantities and the refund handed back.
    $this->payload = ['branch_id' => $this->branch->id, 'type' => 'return', 'is_return' => true,
        'subtotal' => -20, 'total_amount' => -20, 'paid_amount' => 20, 'payment_method' => 'cash',
        'items' => [['product_id' => $this->product->id, 'quantity' => -2, 'price' => 10, 'condition' => 'resellable']],
        'operation_uuid' => (string) Str::uuid()];
    $this->actingAs($this->user);
});

test('a POS app cash return is saved as a return invoice with stock back and a refund', function (): void {
    $response = $this->postJson('/api/pos/orders', $this->payload)->assertCreated()
        ->assertJsonPath('order.type', 'return');
    $order = Order::findOrFail($response->json('order.id'));
    expect((float) $order->total)->toBe(-20.0)
        ->and($order->shift_id)->toBe($this->shift->id)
        ->and((float) $order->items()->sole()->quantity)->toBe(-2.0)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(22.0)
        ->and((float) Payment::where('order_id', $order->id)->where('type', 'payment')->sum('amount'))->toBe(20.0);
    // Replaying the same operation returns the same return without restocking twice.
    $this->postJson('/api/pos/orders', $this->payload)->assertCreated()
        ->assertHeader('Idempotency-Replayed', 'true')->assertJsonPath('order.id', $order->id);
    expect(Order::count())->toBe(1)->and((float) $this->stock->fresh()->stock_quantity)->toBe(22.0);
});

test('a damaged return stays out of stock and a customer is credited what was not paid out', function (): void {
    $customer = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'Return customer',
        'type' => 'customer', 'is_active' => true, 'opening_balance' => 100, 'current_balance' => 100]);
    $payload = array_replace($this->payload, ['customer_id' => $customer->id, 'paid_amount' => 5]);
    $payload['items'][0]['condition'] = 'damaged';
    $order = Order::findOrFail($this->postJson('/api/pos/orders', $payload)->assertCreated()->json('order.id'));
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(20.0)
        ->and((bool) $order->items()->sole()->returned_to_stock)->toBeFalse()
        ->and((float) Payment::where('order_id', $order->id)->sum('amount'))->toBe(5.0)
        ->and((float) $customer->fresh()->current_balance)->toBe(85.0);
});

test('a cash return needs an open shift and only negative quantities', function (): void {
    $this->postJson('/api/pos/orders', array_replace($this->payload, ['items' => [
        ['product_id' => $this->product->id, 'quantity' => 2, 'price' => 10],
    ]]))->assertUnprocessable()->assertJsonValidationErrors('items.0.quantity');
    $this->shift->update(['status' => 'closed', 'closed_at' => now()]);
    $this->postJson('/api/pos/orders', array_replace($this->payload, ['operation_uuid' => (string) Str::uuid()]))
        ->assertUnprocessable()->assertJsonValidationErrors('shift');
    expect(Order::count())->toBe(0)->and((float) $this->stock->fresh()->stock_quantity)->toBe(20.0);
});
