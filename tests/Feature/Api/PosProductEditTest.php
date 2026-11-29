<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductOffer;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

function editPayload(array $overrides = []): array
{
    return array_replace_recursive([
        'branch_id' => test()->own->id,
        'name' => 'Renamed',
        'category_id' => null,
        'web_category_id' => null,
        'cost_price' => 2,
        'show_in_website' => false,
        'barcodes' => ['111', '222'],
        'branch_prices' => [test()->own->id => ['retail_price' => 15, 'wholesale_price' => 12, 'min_wholesale_quantity' => 3]],
        'stock_quantity' => 9,
        'alert_quantity' => 4,
    ], $overrides);
}

function staffWith(array $permissions): User
{
    $role = Role::create(['tenant_id' => test()->tenant->id, 'name' => 'Staff '.uniqid()]);
    foreach ($permissions as $name) {
        $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['display_name' => $name, 'group' => 'Products']));
    }

    return User::factory()->create(['tenant_id' => test()->tenant->id, 'branch_id' => test()->own->id,
        'role_id' => $role->id, 'is_owner' => false, 'is_active' => true]);
}

function retailIn(Branch $branch): float
{
    return (float) BranchProduct::where('branch_id', $branch->id)->where('product_id', test()->product->id)->value('retail_price');
}

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'Edit tenant', 'is_active' => true]);
    $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'is_owner' => true, 'is_active' => true]);
    $this->own = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'craze']);
    $this->other = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'fanous']);
    $this->third = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'third']);
    $this->product = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'Item', 'cost_price' => 1]);
    ProductBarcode::create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id, 'barcode' => '111']);
    foreach ([$this->own, $this->other, $this->third] as $index => $branch) {
        BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $branch->id, 'product_id' => $this->product->id,
            'retail_price' => 10 * ($index + 1), 'wholesale_price' => 0, 'stock_quantity' => 5]);
    }
});

test('the edit form lists the current branch first and the other branches the owner may price', function (): void {
    $this->actingAs($this->owner)->getJson("/api/pos/products/{$this->product->id}/edit?branch_id={$this->own->id}")
        ->assertOk()
        ->assertJsonPath('product.name', 'Item')
        ->assertJsonPath('product.barcodes.0', '111')
        ->assertJsonPath('branches.0.id', $this->own->id)
        ->assertJsonPath('branches.0.current', true)
        ->assertJsonCount(3, 'branches')
        ->assertJsonPath('stock_quantity', 5)
        ->assertJsonPath('can_adjust_stock', true);
});

test('saving updates the product, the current branch, the other priced branches, barcodes, stock and the offer', function (): void {
    $this->actingAs($this->owner)->putJson("/api/pos/products/{$this->product->id}", editPayload([
        'branch_prices' => [$this->other->id => ['retail_price' => 21]],
        'offer' => ['quantity' => 3, 'price' => 40, 'start_at' => now()->toDateTimeString()],
    ]))->assertOk()->assertJsonPath('product.name', 'Renamed');

    $row = BranchProduct::where('branch_id', $this->own->id)->where('product_id', $this->product->id)->first();
    expect((float) $row->retail_price)->toBe(15.0)
        ->and((float) $row->wholesale_price)->toBe(12.0)
        ->and((int) $row->min_wholesale_quantity)->toBe(3)
        ->and((float) $row->stock_quantity)->toBe(9.0)
        ->and((float) $row->alert_quantity)->toBe(4.0)
        ->and(retailIn($this->other))->toBe(21.0)
        ->and(retailIn($this->third))->toBe(30.0)
        ->and(ProductBarcode::where('product_id', $this->product->id)->pluck('barcode')->sort()->values()->all())->toBe(['111', '222'])
        ->and(ProductOffer::where('product_id', $this->product->id)->where('branch_id', $this->own->id)->count())->toBe(1)
        ->and($this->product->fresh()->show_in_website)->toBeFalsy();
});

test('an employee changes only the branches they may price; the rest stay as they are', function (): void {
    $staff = staffWith(['pos.view', 'products.edit', 'products.branch_prices.edit', 'products.stock.adjust']);
    DB::table('role_price_branches')->insert(['tenant_id' => $this->tenant->id, 'role_id' => $staff->role_id,
        'branch_id' => $this->other->id, 'created_at' => now(), 'updated_at' => now()]);

    $this->actingAs($staff)->getJson("/api/pos/products/{$this->product->id}/edit?branch_id={$this->own->id}")
        ->assertOk()->assertJsonCount(2, 'branches');
    $this->putJson("/api/pos/products/{$this->product->id}", editPayload([
        'branch_prices' => [$this->other->id => ['retail_price' => 22], $this->third->id => ['retail_price' => 99]],
    ]))->assertOk();

    expect(retailIn($this->own))->toBe(15.0)->and(retailIn($this->other))->toBe(22.0)->and(retailIn($this->third))->toBe(30.0);
});

test('without price permission the current branch prices and offers cannot change, other fields can', function (): void {
    $staff = staffWith(['pos.view', 'products.edit']);
    $same = [$this->own->id => ['retail_price' => 10, 'wholesale_price' => 0, 'min_wholesale_quantity' => 1]];

    $this->actingAs($staff)->putJson("/api/pos/products/{$this->product->id}", editPayload(['stock_quantity' => 5]))->assertForbidden();
    $this->putJson("/api/pos/products/{$this->product->id}", array_replace(editPayload(['stock_quantity' => 5]), ['branch_prices' => $same]))->assertOk();
    $this->putJson("/api/pos/products/{$this->product->id}", array_replace(editPayload(['stock_quantity' => 8]), ['branch_prices' => $same]))
        ->assertForbidden();

    expect(retailIn($this->own))->toBe(10.0)->and($this->product->fresh()->name)->toBe('Renamed');
});

test('cashiers without the edit permission cannot open or save the form', function (): void {
    $staff = staffWith(['pos.view']);
    $this->actingAs($staff)->getJson("/api/pos/products/{$this->product->id}/edit?branch_id={$this->own->id}")->assertForbidden();
    $this->putJson("/api/pos/products/{$this->product->id}", editPayload())->assertForbidden();
    expect($this->product->fresh()->name)->toBe('Item');
});

test('a barcode of another product, a duplicate barcode or a foreign product is refused', function (): void {
    $other = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'Other']);
    ProductBarcode::create(['tenant_id' => $this->tenant->id, 'product_id' => $other->id, 'barcode' => 'TAKEN']);
    $this->actingAs($this->owner)->putJson("/api/pos/products/{$this->product->id}", editPayload(['barcodes' => ['taken']]))
        ->assertUnprocessable();
    $this->putJson("/api/pos/products/{$this->product->id}", array_replace(editPayload(), ['barcodes' => ['A', 'a']]))
        ->assertUnprocessable();

    $foreign = Product::create(['tenant_id' => Tenant::create(['name' => 'F', 'is_active' => true])->id, 'name' => 'Foreign']);
    $this->putJson("/api/pos/products/{$foreign->id}", editPayload())->assertNotFound();
    expect($this->product->fresh()->name)->toBe('Item');
});
