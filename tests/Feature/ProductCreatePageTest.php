<?php

use App\Models\Branch;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = Tenant::query()->create(['name' => 'Product page store']);
    $this->branch = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'Main']);
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true]);
    $this->actingAs($this->user)->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->branch->id]);
    $this->product = Product::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'قهوة محفوظة']);
    Product::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'شاي محفوظ']);
});

test('the products page opens on a new product and shows the list only from «استعلام»', function (): void {
    $this->get(route('tenant.product'))->assertOk()
        ->assertSee('data-product-create-page', false)->assertSee('إضافة منتج جديد')->assertDontSee('data-product-number', false);

    $page = Livewire::test('pages::tenant.products.index')
        ->assertSeeHtml('aria-keyshortcuts="F7"')->assertSee('استعلام')
        ->set('search', 'قهوة')->call('searchProducts')
        ->assertDontSeeHtml('data-product-create-page')
        ->assertSee('قهوة محفوظة')->assertDontSee('شاي محفوظ');

    // Editing opens over the list, which stays as it was filtered.
    $page->call('edit', $this->product->id)->assertSet('showModal', true)
        ->assertDontSeeHtml('data-product-create-page')
        ->call('closeModal')->assertSet('showModal', false)->assertSet('search', 'قهوة')->assertSee('قهوة محفوظة');

    $page->call('openCreateModal')->assertSeeHtml('data-product-create-page')->assertSet('name', '');
});

test('saving a new product leaves the page ready for the next one', function (): void {
    Livewire::test('pages::tenant.products.index')
        ->set('name', 'سكر')->set("branchPricesInput.{$this->branch->id}.retail_price", '5')
        ->call('save')->assertHasNoErrors()
        ->assertSet('name', '')->assertSet('showModal', true)
        ->assertDispatched('product-form-ready')
        ->assertSee('تم إضافة المنتج بنجاح.')->assertSeeHtml('data-product-create-page');

    expect(Product::query()->where('name', 'سكر')->count())->toBe(1);
});

test('users who cannot add products open on the list', function (): void {
    $view = Permission::query()->create(['name' => 'products.view', 'display_name' => 'View', 'group' => 'Products']);
    $role = Role::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'Viewer']);
    $role->permissions()->attach($view);
    $this->actingAs(User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => false, 'role_id' => $role->id]));

    Livewire::test('pages::tenant.products.index')
        ->assertSet('showModal', false)->assertDontSeeHtml('data-product-create-page')->assertSee('قهوة محفوظة');
});

test('the form learns which barcodes belong to another product before saving', function (): void {
    $this->product->barcodes()->create(['tenant_id' => $this->tenant->id, 'barcode' => '0697447']);
    $otherTenant = Tenant::query()->create(['name' => 'Other store']);
    Product::query()->create(['tenant_id' => $otherTenant->id, 'name' => 'Hidden'])
        ->barcodes()->create(['tenant_id' => $otherTenant->id, 'barcode' => '555']);

    Livewire::test('pages::tenant.products.index')->assertSeeHtml('data-product-barcode-warnings')
        ->assertSeeHtml('data-taken-barcodes-url="'.route('tenant.product.taken-barcodes', absolute: false).'"');
    $this->getJson(route('tenant.product.taken-barcodes', ['barcodes' => ['0697447', '555', '123']]))
        ->assertOk()->assertExactJson([['barcode' => '0697447', 'product' => 'قهوة محفوظة']]);

    // Its own barcodes are not a conflict while a product is edited.
    $this->getJson(route('tenant.product.taken-barcodes', ['barcodes' => ['0697447'], 'product' => $this->product->id]))
        ->assertOk()->assertExactJson([]);

    $role = Role::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'No products']);
    $this->actingAs(User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => false, 'role_id' => $role->id]))
        ->getJson(route('tenant.product.taken-barcodes', ['barcodes' => ['0697447']]))->assertForbidden();
});
