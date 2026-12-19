<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;

test('sales invoice lines carry the hooks that make them compact on phones', function (): void {
    $tenant = Tenant::create(['name' => 'متجر']);
    $branch = Branch::create(['tenant_id' => $tenant->id, 'name' => 'الفرع']);
    $user = User::factory()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'is_owner' => true]);
    $this->actingAs($user)->withSession(['active_tenant_id' => $tenant->id, 'active_branch_id' => $branch->id]);
    $product = Product::create(['tenant_id' => $tenant->id, 'name' => 'صوبة كهرباء']);
    BranchProduct::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'stock_quantity' => 5, 'retail_price' => 10, 'wholesale_price' => 10]);

    Livewire::test('pages::tenant.sales.invoices')
        ->call('selectProduct', $product->id)
        ->set('selectedQuantity', 1)
        ->call('commitRowToCart')
        ->assertSeeHtml('data-invoice-lines')
        ->assertSeeHtml('data-line-name')
        ->assertSeeHtml('data-line-tools')
        ->assertSeeHtml('data-line-stepper');

    expect(file_get_contents(resource_path('css/app.css')))
        ->toContain('table[data-invoice-lines] :is(th, td) { width: auto; padding: 0.25rem 0.375rem; font-size: 0.75rem;')
        ->toContain('table[data-invoice-lines] tbody tr:not(:focus-within) [data-line-tools] { display: none; }');
});
