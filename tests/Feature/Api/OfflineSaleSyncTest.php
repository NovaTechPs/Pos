<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductOffer;
use App\Models\Role;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Str;

/*
 * A sale made in the cashier app without internet reaches the server later. It already happened, so
 * prices, costs, offers or permissions that changed since then must not refuse it and drop it from
 * the books.
 */
beforeEach(function (): void {
    $this->tenant = Tenant::query()->create(['name' => 'Offline store']);
    $this->branch = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'Main']);
    $role = Role::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'كاشير']);
    foreach (['pos.view', 'pos.sale.create', 'pos.sale.checkout', 'returns.create'] as $name) {
        $role->permissions()->attach(Permission::query()->firstOrCreate(['name' => $name], ['display_name' => $name, 'group' => 'test']));
    }
    $this->cashier = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'role_id' => $role->id, 'is_owner' => false]);
    Shift::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'opening_cash' => 0,
        'status' => 'open', 'opened_at' => now()->subDay(), 'opened_by' => $this->cashier->id]);
    $this->product = Product::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'Item', 'cost_price' => 40]);
    BranchProduct::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'product_id' => $this->product->id, 'retail_price' => 100, 'stock_quantity' => 10]);
    $this->actingAs($this->cashier);
    // Sold at 30 with 5 off: the price has since become 100 and the cost 40, and this cashier
    // has neither the price, below-cost nor discount permission.
    $this->sale = fn (array $extra = []): array => ['branch_id' => $this->branch->id,
        'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'price' => 30]],
        'subtotal' => 30, 'discount' => 5, 'total_amount' => 25, 'paid_amount' => 25,
        'operation_uuid' => (string) Str::uuid()] + $extra;
});

test('online, a changed price, a sale under cost and a discount are still refused', function (): void {
    $this->postJson('/api/pos/orders', ($this->sale)())->assertUnprocessable();
    expect(Order::query()->count())->toBe(0);
});

test('an offline sale is recorded at the price, cost and discount it was sold with', function (): void {
    $soldAt = now()->subHours(3)->startOfMinute();
    $order = $this->postJson('/api/pos/orders', ($this->sale)(['offline_sold_at' => $soldAt->toIso8601String()]))
        ->assertCreated()->json('order');
    expect((float) $order['total'])->toBe(25.0)
        ->and(Order::query()->sole()->created_at->format('Y-m-d H:i'))->toBe($soldAt->format('Y-m-d H:i'));
});

test('an offline sale keeps the offer that was running when it was sold', function (): void {
    // 3 for 50, ended an hour ago; the sale was made two hours ago.
    ProductOffer::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'product_id' => $this->product->id, 'offer_quantity' => 3, 'offer_price' => 50, 'is_active' => true,
        'start_at' => now()->subDay(), 'end_at' => now()->subHour(), 'created_by' => $this->cashier->id]);
    $payload = ['branch_id' => $this->branch->id, 'operation_uuid' => (string) Str::uuid(),
        'items' => [['product_id' => $this->product->id, 'quantity' => 3, 'price' => 100, 'use_offer' => true]],
        'subtotal' => 50, 'total_amount' => 50, 'paid_amount' => 50];
    // Synced now, the offer has ended: online the same lines no longer add up.
    $this->postJson('/api/pos/orders', $payload)->assertUnprocessable();
    $this->postJson('/api/pos/orders', array_replace($payload, ['operation_uuid' => (string) Str::uuid(),
        'offline_sold_at' => now()->subHours(2)->toIso8601String()]))
        ->assertCreated()->assertJsonPath('order.total', 50);
});

test('a cash return from the app is a point-of-sale return, so the POS reports count it', function (): void {
    $this->postJson('/api/pos/orders', ['branch_id' => $this->branch->id, 'is_return' => true, 'paid_amount' => 100,
        'items' => [['product_id' => $this->product->id, 'quantity' => -1, 'price' => 100]],
        'operation_uuid' => (string) Str::uuid()])->assertCreated();
    expect(Order::query()->sole()->only(['type', 'source']))->toBe(['type' => 'return', 'source' => 'pos']);
});
