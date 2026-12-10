<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Product;
use App\Models\StockVoucher;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'سندات بالكيبورد']);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'المخزن']);
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true]);
    $this->product = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'صنف بالكيبورد', 'product_number' => 'KB-1']);
    BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'product_id' => $this->product->id, 'stock_quantity' => 10]);
    $this->actingAs($this->user)->withSession(['active_tenant_id' => $this->tenant->id]);
});

test('the stock voucher page lists its keyboard shortcuts and marks the controls they reach', function (): void {
    $component = Livewire::test('pages::tenant.stock-vouchers.index')
        ->set('branchId', $this->branch->id)
        ->set('lines', [['product_id' => (string) $this->product->id, 'quantity' => 2, 'unit_cost' => 3]]);

    $component->assertSeeHtml('x-data="stockVoucherKeyboard"')
        ->assertSeeHtml('data-stock-voucher-shortcuts')
        ->assertSeeHtml('data-stock-voucher-product-search')
        ->assertSeeHtml('data-stock-voucher-history-search')
        ->assertSeeHtml('data-voucher-line="0"')
        ->assertSeeHtml('data-voucher-line-field data-col="0"')
        ->assertSeeHtml('data-voucher-line-field data-col="1"')
        ->assertSeeHtml('data-voucher-line-field data-col="2"')
        ->assertSeeHtml('data-voucher-line-remove')
        ->assertSeeHtml('aria-keyshortcuts="F3"')
        ->assertSeeHtml('aria-keyshortcuts="F7"')
        ->assertSeeHtml('id="stock-voucher-type"')
        ->assertSeeHtml('id="stock-voucher-notes"');

    foreach (['F9', 'F8', 'F4', 'F3', 'Shift+F2', 'F7', 'Ctrl+Delete'] as $key) {
        $component->assertSeeHtml('<kbd class="wp-kbd">'.$key.'</kbd>');
    }
});

test('Shift+F2 starts an empty voucher and returns the cursor to the product search', function (): void {
    Livewire::test('pages::tenant.stock-vouchers.index')
        ->set('branchId', $this->branch->id)
        ->set('lines', [['product_id' => (string) $this->product->id, 'quantity' => 2, 'unit_cost' => 3]])
        ->call('save');
    $voucher = StockVoucher::query()->where('tenant_id', $this->tenant->id)->firstOrFail();

    Livewire::test('pages::tenant.stock-vouchers.index')
        ->call('editVoucher', $voucher->id)
        ->assertSet('editingVoucherId', $voucher->id)
        ->assertDispatched('stock-voucher-focus-product-search')
        ->set('productSearch', 'صنف')
        ->call('newVoucher')
        ->assertSet('editingVoucherId', null)
        ->assertSet('lines', [])
        ->assertSet('productSearch', '')
        ->assertDispatched('stock-voucher-focus-product-search');

    expect($voucher->fresh()->items)->toHaveCount(1);
});

test('saving a voucher returns the cursor to the product search for the next one', function (): void {
    Livewire::test('pages::tenant.stock-vouchers.index')
        ->set('branchId', $this->branch->id)
        ->set('type', 'in')
        ->set('lines', [['product_id' => (string) $this->product->id, 'quantity' => 1, 'unit_cost' => 2]])
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('stock-voucher-focus-product-search');
});
