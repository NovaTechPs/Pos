<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = Tenant::query()->create(['name' => 'Permission store']);
    $this->branch = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'Main']);
    $this->role = Role::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'كاشير']);
    $this->grant = function (string ...$names): void {
        foreach ($names as $name) {
            $this->role->permissions()->attach(Permission::query()->firstOrCreate(['name' => $name], ['display_name' => $name, 'group' => 'test']));
        }
    };
    ($this->grant)('pos.view', 'pos.sale.create', 'pos.sale.checkout', 'pos.product.add', 'pos.product.quantity');
    $this->cashier = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'role_id' => $this->role->id, 'is_owner' => false]);
    $this->actingAs($this->cashier)->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->branch->id]);
    Shift::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'opening_cash' => 0,
        'status' => 'open', 'opened_at' => now(), 'opened_by' => $this->cashier->id]);
    $this->product = Product::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'Item', 'cost_price' => 40]);
    BranchProduct::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'product_id' => $this->product->id, 'retail_price' => 100, 'stock_quantity' => 10]);
});

test('a cashier without the discount permission cannot sell at a discount on the web POS', function (): void {
    Livewire::test('pages::tenant.pos.sales')->call('selectInlineProduct', $this->product->id)
        ->assertSeeHtml('wire:model.live.debounce.300ms="discount_amount" disabled')
        ->set('discount_amount', 30)->set('custom_final_total', 70)->set('paid_amount', 70)->call('checkout')
        ->assertSet('errorMessage', 'لا تملك صلاحية الخصم. احذف الخصم أو اطلب من المسؤول.');

    expect(Order::query()->count())->toBe(0);
});

test('a cashier with the discount permission can sell at a discount', function (): void {
    ($this->grant)('pos.discount.use');

    Livewire::test('pages::tenant.pos.sales')->call('selectInlineProduct', $this->product->id)
        ->set('discount_amount', 30)->set('custom_final_total', 70)->set('paid_amount', 70)->call('checkout')
        ->assertSet('errorMessage', null);

    expect((float) Order::query()->sole()->total)->toBe(70.0);
});

test('a cost changed in the browser is ignored without the cost-edit permission', function (): void {
    $pos = Livewire::test('pages::tenant.pos.sales')->call('selectInlineProduct', $this->product->id);
    $lineKey = (string) array_key_first($pos->get('cart'));

    Livewire::test('pages::tenant.pos.sales')->call('selectInlineProduct', $this->product->id)->call('updateCostPrice', $lineKey, '1')->assertForbidden();

    $pos->set("cart.{$lineKey}.cost_price", 1)->set('paid_amount', 100)->call('checkout')->assertSet('errorMessage', null);

    $order = Order::query()->with('items')->sole();
    expect((float) $order->total_cost)->toBe(40.0)
        ->and((float) $order->items->sole()->cost_price)->toBe(40.0);
});

test('a price below the real cost is refused even when the browser lowers the cost', function (): void {
    ($this->grant)('pos.price.edit');
    $pos = Livewire::test('pages::tenant.pos.sales')->call('selectInlineProduct', $this->product->id);
    $lineKey = (string) array_key_first($pos->get('cart'));

    $pos->call('updateCartField', $lineKey, 'price', '30')->set("cart.{$lineKey}.cost_price", 1)
        ->set('paid_amount', 30)->call('checkout')
        ->assertSet('errorMessage', 'لا تملك صلاحية البيع بأقل من التكلفة: Item');

    expect(Order::query()->count())->toBe(0);
});
