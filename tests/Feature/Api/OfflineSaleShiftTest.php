<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'Offline tenant', 'is_active' => true]);
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'is_owner' => true, 'is_active' => true]);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Main']);
    $this->product = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'Coffee', 'cost_price' => 4]);
    $this->stock = BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'product_id' => $this->product->id, 'stock_quantity' => 20, 'retail_price' => 10]);
    $this->actingAs($this->user);
    $this->shiftId = $this->postJson('/api/shifts/open', ['branch_id' => $this->branch->id, 'opening_cash' => 0])->assertCreated()->json('shift.id');
    $this->payload = ['branch_id' => $this->branch->id, 'offline_shift_id' => $this->shiftId, 'operation_uuid' => (string) Str::uuid(), 'subtotal' => 20, 'total_amount' => 20, 'items' => [['product_id' => $this->product->id, 'quantity' => 2, 'price' => 10]]];
});

test('offline sync binds atomically to the original shift and remains idempotent after closure', function (): void {
    $first = $this->postJson('/api/pos/orders', $this->payload)->assertCreated()->assertJsonPath('order.shift_id', $this->shiftId);
    $this->postJson('/api/shifts/close', ['shift_id' => $this->shiftId, 'actual_cash' => 20])->assertOk();
    $this->postJson('/api/pos/orders', $this->payload)->assertCreated()->assertHeader('Idempotency-Replayed', 'true')->assertJsonPath('order.id', $first->json('order.id'));
    expect(Order::count())->toBe(1)->and(Payment::count())->toBe(0)->and((float) $this->stock->fresh()->stock_quantity)->toBe(18.0);
});

test('closed or replaced original shift rejects offline sync without stock or cash changes', function (bool $replace): void {
    $this->postJson('/api/shifts/close', ['shift_id' => $this->shiftId, 'actual_cash' => 0])->assertOk();
    if ($replace) {
        $this->postJson('/api/shifts/open', ['branch_id' => $this->branch->id, 'opening_cash' => 0])->assertCreated();
    }
    $this->postJson('/api/pos/orders', $this->payload)->assertUnprocessable()->assertJsonValidationErrors('offline_shift_id');
    expect(Order::count())->toBe(0)->and(Payment::count())->toBe(0)->and((float) $this->stock->fresh()->stock_quantity)->toBe(20.0);
})->with([false, true]);

test('a different cashier cannot assign offline sales to the original cashiers shift', function (): void {
    $other = User::factory()->create(['tenant_id' => $this->tenant->id, 'is_owner' => true, 'is_active' => true]);
    $this->actingAs($other)->postJson('/api/pos/orders', $this->payload)->assertUnprocessable()->assertJsonValidationErrors('offline_shift_id');
    expect(Order::count())->toBe(0)->and((float) $this->stock->fresh()->stock_quantity)->toBe(20.0);
});

test('offline protocol support is advertised by live catalog and shift responses', function (): void {
    $this->getJson('/api/pos/products?branch_id='.$this->branch->id)->assertOk()->assertJsonPath('offline_contract_version', 1);
    $this->getJson('/api/shifts/active?branch_id='.$this->branch->id)->assertOk()->assertJsonPath('offline_contract_version', 1);
});

test('a POS sale keeps the recipient name typed on the invoice, or the customer name when empty', function (): void {
    $named = $this->postJson('/api/pos/orders', ['customer_name' => '  أبو أحمد  ', 'operation_uuid' => (string) Str::uuid()] + $this->payload)
        ->assertCreated();
    expect(Order::query()->findOrFail($named->json('order.id'))->customer_name)->toBe('أبو أحمد');

    $plain = $this->postJson('/api/pos/orders', ['operation_uuid' => (string) Str::uuid()] + $this->payload)->assertCreated();
    expect(Order::query()->findOrFail($plain->json('order.id'))->customer_name)->toBeNull();
});

test('an offline sale synced after its shift closed is kept on that shift with the time it was sold', function (bool $replace): void {
    $soldAt = now()->subHours(3)->startOfMinute();
    $this->postJson('/api/shifts/close', ['shift_id' => $this->shiftId, 'actual_cash' => 20])->assertOk();
    if ($replace) {
        $this->postJson('/api/shifts/open', ['branch_id' => $this->branch->id, 'opening_cash' => 0])->assertCreated();
    }

    $response = $this->postJson('/api/pos/orders', ['offline_sold_at' => $soldAt->copy()->utc()->toIso8601String()] + $this->payload)
        ->assertCreated()->assertJsonPath('order.shift_id', $this->shiftId);

    $order = Order::query()->findOrFail($response->json('order.id'));
    expect($order->created_at->equalTo($soldAt))->toBeTrue()
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(18.0);
})->with([false, true]);

test('an offline sale is never refused for stock and takes the stock below zero', function (): void {
    $this->stock->update(['stock_quantity' => 1]);
    $this->postJson('/api/pos/orders', $this->payload)->assertUnprocessable()->assertJsonValidationErrors('items');

    $this->postJson('/api/pos/orders', ['offline_sold_at' => now()->subMinutes(5)->toIso8601String()] + $this->payload)->assertCreated();
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(-1.0);
});

test('an offline sale from a device with a wrong clock is dated at the sync time', function (string $deviceTime): void {
    $this->freezeTime();
    $response = $this->postJson('/api/pos/orders', ['offline_sold_at' => $deviceTime] + $this->payload)->assertCreated();

    expect(Order::query()->findOrFail($response->json('order.id'))->created_at->toDateTimeString())->toBe(now()->toDateTimeString());
})->with([
    'future' => fn (): string => now()->addDay()->toIso8601String(),
    'too old' => fn (): string => now()->subYears(3)->toIso8601String(),
]);

test('an offline sale cannot be moved to another cashiers shift', function (): void {
    $other = User::factory()->create(['tenant_id' => $this->tenant->id, 'is_owner' => true, 'is_active' => true]);
    $this->actingAs($other)->postJson('/api/pos/orders', ['offline_sold_at' => now()->subMinutes(5)->toIso8601String()] + $this->payload)
        ->assertUnprocessable()->assertJsonValidationErrors('offline_shift_id');
    expect(Order::count())->toBe(0);
});

test('an offline wholesale invoice keeps its sale time and is not refused for stock', function (): void {
    $this->stock->update(['stock_quantity' => 1]);
    $soldAt = now()->subDay()->startOfMinute();
    $response = $this->postJson('/api/wholesale/orders', [
        'branch_id' => $this->branch->id, 'operation_uuid' => (string) Str::uuid(), 'offline_shift_id' => $this->shiftId,
        'offline_sold_at' => $soldAt->toIso8601String(), 'paid_amount' => 20, 'payment_method' => 'cash',
        'items' => [['product_id' => $this->product->id, 'quantity' => 2, 'price' => 10]],
    ])->assertCreated();

    $order = Order::query()->findOrFail($response->json('order.id'));
    expect($order->created_at->equalTo($soldAt))->toBeTrue()->and($order->shift_id)->toBe($this->shiftId)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(-1.0);
});

test('a shift opened and closed without internet arrives with its sales, once and at its own times', function (): void {
    $this->postJson('/api/shifts/close', ['shift_id' => $this->shiftId, 'actual_cash' => 0])->assertOk();
    $openedAt = now()->subHours(3)->startOfMinute();
    $open = ['branch_id' => $this->branch->id, 'opening_cash' => 50, 'operation_uuid' => (string) Str::uuid(), 'offline_sold_at' => $openedAt->toIso8601String()];

    // Sent twice (no answer came back the first time): one shift.
    $shiftId = $this->postJson('/api/shifts/open', $open)->assertCreated()->json('shift.id');
    $this->postJson('/api/shifts/open', $open)->assertCreated()->assertHeader('Idempotency-Replayed', 'true')->assertJsonPath('shift.id', $shiftId);
    expect(Shift::query()->whereKey($shiftId)->value('opened_at'))->toEqual($openedAt);

    // Its sale, then its close: the expected cash is the server's own.
    $this->postJson('/api/pos/orders', ['offline_shift_id' => $shiftId, 'operation_uuid' => (string) Str::uuid(), 'offline_sold_at' => $openedAt->copy()->addHour()->toIso8601String()] + $this->payload)
        ->assertCreated()->assertJsonPath('order.shift_id', $shiftId);
    $closedAt = $openedAt->copy()->addHours(2);
    $close = ['branch_id' => $this->branch->id, 'shift_id' => $shiftId, 'actual_cash' => 65, 'operation_uuid' => (string) Str::uuid(), 'offline_sold_at' => $closedAt->toIso8601String()];
    $this->postJson('/api/shifts/close', $close)->assertOk()->assertJsonPath('shift.expected_cash', '70.00')->assertJsonPath('shift.difference', '-5.00');
    $this->postJson('/api/shifts/close', $close)->assertOk()->assertHeader('Idempotency-Replayed', 'true');
    expect(Shift::query()->whereKey($shiftId)->value('closed_at'))->toEqual($closedAt);
});
