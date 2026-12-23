<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseReturn;
use App\Models\Role;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use App\Services\SalesReturnDeletion;
use App\Services\SalesReturnWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'Bin tenant', 'is_active' => true]);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Main']);
    $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true, 'is_active' => true]);
    $this->customer = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'زبون', 'type' => 'customer', 'is_active' => true, 'current_balance' => 0]);
    $this->supplier = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'مورد', 'type' => 'supplier', 'is_active' => true, 'current_balance' => 0]);
    $this->sugar = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'سكر', 'cost_price' => 4]);
    $this->stock = BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'product_id' => $this->sugar->id,
        'stock_quantity' => 50, 'retail_price' => 10]);
    $this->actingAs($this->owner);
});

function binState(): array
{
    return ['stock' => (float) test()->stock->fresh()->stock_quantity, 'customer' => (float) test()->customer->fresh()->current_balance,
        'supplier' => (float) test()->supplier->fresh()->current_balance, 'money' => (float) Payment::query()->sum('amount')];
}

/** Restores or copies a deleted invoice through the API. */
function bringBack(string $kind, int $id, array $body = []): TestResponse
{
    return test()->postJson("/api/deleted-invoices/{$kind}/{$id}", $body + ['mode' => 'restore', 'branch_id' => test()->branch->id, 'operation_uuid' => (string) Str::uuid()]);
}

function deletedSale(): Order
{
    $id = test()->postJson('/api/pos/sales-invoices', ['branch_id' => test()->branch->id, 'customer_id' => test()->customer->id, 'invoice_date' => '2026-12-01',
        'discount' => 5, 'tax_percent' => 0, 'items' => [['product_id' => test()->sugar->id, 'quantity' => 4, 'price' => 10, 'bonus' => 1, 'discount' => 3]]])
        ->assertCreated()->json('invoice.id');
    test()->deleteJson("/api/pos/sales-invoices/{$id}")->assertOk();

    return Order::onlyTrashed()->findOrFail($id);
}

test('a deleted sales invoice is copied, then restored once under its number', function (): void {
    $deleted = deletedSale();
    expect(binState())->toBe(['stock' => 50.0, 'customer' => 0.0, 'supplier' => 0.0, 'money' => 0.0]);

    $this->getJson('/api/deleted-invoices?kind=sale&search='.urlencode('زبون'))->assertOk()->assertJsonCount(1, 'invoices')
        ->assertJsonPath('invoices.0.number', $deleted->invoice_number)->assertJsonPath('kinds.pos', 'فاتورة نقطة بيع');
    $this->getJson("/api/deleted-invoices/sale/{$deleted->id}")->assertOk()->assertJsonPath('invoice.lines.0.name', 'سكر')->assertJsonPath('invoice.total', 32);

    $copy = bringBack('sale', $deleted->id, ['mode' => 'copy'])->assertCreated()->json('invoice');
    expect($copy['number'])->not->toBe($deleted->invoice_number)->and(Order::onlyTrashed()->count())->toBe(1)
        ->and(Order::query()->sole()->invoice_date->toDateString())->toBe(today()->toDateString());

    $body = ['operation_uuid' => (string) Str::uuid(), 'paid' => 12];
    $number = bringBack('sale', $deleted->id, $body)->assertCreated()->json('invoice.number');
    bringBack('sale', $deleted->id, $body)->assertCreated();
    bringBack('sale', $deleted->id)->assertUnprocessable();
    $restored = Order::query()->where('invoice_number', $number)->sole();
    expect($number)->toBe($deleted->invoice_number)->and((float) $restored->total)->toBe(32.0)
        ->and($restored->invoice_date->toDateString())->toBe('2026-12-01')->and(Order::onlyTrashed()->count())->toBe(0)
        ->and(binState())->toBe(['stock' => 40.0, 'customer' => 52.0, 'supplier' => 0.0, 'money' => 12.0]);
});

test('the sales invoice screen opens a deleted invoice and saves it back under its number', function (): void {
    $deleted = deletedSale();
    $this->getJson('/api/pos/sales-invoices/deleted')->assertOk()->assertJsonPath('invoices.0.invoice_number', $deleted->invoice_number);
    $opened = $this->getJson("/api/pos/sales-invoices/deleted/{$deleted->id}")->assertOk()
        ->assertJsonPath('invoice.customer_id', $this->customer->id)->json('invoice');
    $body = ['branch_id' => $this->branch->id, 'customer_id' => $this->customer->id, 'restore_order_id' => $deleted->id, 'items' => $opened['items']];
    $this->postJson('/api/pos/sales-invoices', $body)->assertCreated()->assertJsonPath('invoice.invoice_number', $deleted->invoice_number);
    $this->postJson('/api/pos/sales-invoices', $body)->assertUnprocessable();
    expect(Order::withTrashed()->count())->toBe(1);
});

test('a deleted point of sale invoice is sold again in the open shift', function (): void {
    $shift = Shift::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'opening_cash' => 0, 'status' => 'open',
        'opened_at' => now(), 'opened_by' => $this->owner->id]);
    $order = $this->postJson('/api/pos/orders', ['branch_id' => $this->branch->id, 'items' => [['product_id' => $this->sugar->id, 'quantity' => 3]]])->assertCreated()->json('order');
    $this->deleteJson("/api/pos/invoices/{$order['id']}?branch_id={$this->branch->id}")->assertSuccessful();
    expect(binState()['stock'])->toBe(50.0);

    bringBack('pos', $order['id'])->assertCreated()->assertJsonPath('invoice.number', $order['invoice_number']);
    $restored = Order::query()->sole();
    expect($restored->shift_id)->toBe($shift->id)->and((float) $restored->paid_amount)->toBe(30.0)->and($restored->type)->toBe('pos')
        ->and(Order::onlyTrashed()->count())->toBe(0)->and(binState()['stock'])->toBe(47.0);
});

test('a deleted purchase and its return come back with their stock and balances', function (): void {
    $purchase = $this->postJson('/api/pos/purchases', ['branch_id' => $this->branch->id, 'supplier_id' => $this->supplier->id, 'invoice_date' => '2026-12-02',
        'discount' => 6, 'items' => [['product_id' => $this->sugar->id, 'quantity' => 10, 'price' => 5, 'bonus' => 2]]])->assertCreated()->json('purchase');
    $this->deleteJson("/api/pos/purchases/{$purchase['id']}")->assertOk();
    expect(binState())->toMatchArray(['stock' => 50.0, 'supplier' => 0.0]);
    bringBack('purchase', $purchase['id'], ['date' => '2026-12-05', 'paid' => 4])->assertCreated()->assertJsonPath('invoice.number', $purchase['reference_number']);
    expect((float) Purchase::query()->sole()->total)->toBe(44.0)->and(Purchase::query()->sole()->invoice_date->toDateString())->toBe('2026-12-05')
        ->and(Purchase::onlyTrashed()->count())->toBe(0)
        ->and(binState())->toBe(['stock' => 62.0, 'customer' => 0.0, 'supplier' => 40.0, 'money' => 4.0]);

    $return = $this->postJson('/api/purchase-returns', ['branch_id' => $this->branch->id, 'party_id' => $this->supplier->id, 'date' => '2026-12-06', 'discount_type' => 'fixed',
        'discount_rate' => 0, 'tax_percent' => 0, 'paid' => 0, 'payment_method' => 'cash', 'items' => [['product_id' => $this->sugar->id, 'quantity' => 8, 'price' => 5]]])->assertCreated()->json('return');
    $this->deleteJson("/api/purchase-returns/{$return['id']}?branch_id={$this->branch->id}")->assertOk();
    $deletedId = (int) DB::table('deleted_purchase_returns')->value('id');
    bringBack('purchase_return', $deletedId, ['mode' => 'copy'])->assertCreated();
    // Only 12 units were bought: with the copy saved, the original cannot go back too.
    bringBack('purchase_return', $deletedId)->assertUnprocessable();
    $this->deleteJson('/api/purchase-returns/'.PurchaseReturn::query()->value('id')."?branch_id={$this->branch->id}")->assertOk();
    bringBack('purchase_return', $deletedId)->assertCreated()->assertJsonPath('invoice.number', $return['reference_number']);
    expect(binState())->toMatchArray(['stock' => 54.0, 'supplier' => 0.0]);
});

test('deleted sales returns come back: one saved again, a point of sale one as it was', function (): void {
    Order::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'customer_id' => $this->customer->id, 'invoice_number' => 'S-1',
        'type' => 'wholesale', 'status' => 'completed', 'subtotal' => 50, 'total' => 50, 'paid_amount' => 50])
        ->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $this->sugar->id, 'quantity' => 5, 'unit_price' => 10, 'total_price' => 50, 'cost_price' => 4, 'total_cost' => 20]);
    $data = ['date' => '2026-12-03', 'party_id' => $this->customer->id, 'discount_type' => 'fixed', 'discount_rate' => 0, 'tax_percent' => 0, 'paid' => 0,
        'payment_method' => 'cash', 'notes' => null, 'lines' => [['product_id' => $this->sugar->id, 'quantity' => 3, 'price' => 10]]];
    foreach (['web' => 'sale_return', 'api' => 'pos_return'] as $source => $kind) {
        $return = app(SalesReturnWriter::class)->create($this->tenant->id, $this->branch->id, $this->owner->id, ['invoice_number' => "R-{$source}"] + $data);
        $return->update(['source' => $source]);
        $before = binState();
        app(SalesReturnDeletion::class)->delete($return);
        bringBack($kind, $return->id)->assertCreated()->assertJsonPath('invoice.number', "R-{$source}");
        expect(binState())->toBe($before)->and(Order::onlyTrashed()->count())->toBe(0);
        app(SalesReturnDeletion::class)->delete(Order::query()->where('invoice_number', "R-{$source}")->sole());
        Order::onlyTrashed()->get()->each->forceDelete();
    }
});

test('the bin shows only the kinds and the store the user may restore', function (): void {
    $deleted = deletedSale();
    $role = Role::create(['tenant_id' => $this->tenant->id, 'name' => 'Buyer']);
    $role->permissions()->attach(Permission::firstOrCreate(['name' => 'purchases.create'], ['display_name' => 'p', 'group' => 'p']));
    $buyer = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'role_id' => $role->id, 'is_owner' => false, 'is_active' => true]);
    $this->actingAs($buyer)->getJson('/api/deleted-invoices')->assertOk()->assertJsonCount(0, 'invoices')->assertJsonMissingPath('kinds.sale');
    $this->getJson("/api/deleted-invoices/sale/{$deleted->id}")->assertNotFound();
    bringBack('sale', $deleted->id)->assertForbidden();

    $other = Tenant::create(['name' => 'Other', 'is_active' => true]);
    $this->actingAs(User::factory()->create(['tenant_id' => $other->id, 'is_owner' => true, 'is_active' => true]))
        ->getJson("/api/deleted-invoices/sale/{$deleted->id}")->assertNotFound();
    $this->getJson('/api/deleted-invoices')->assertOk()->assertJsonCount(0, 'invoices');
});
