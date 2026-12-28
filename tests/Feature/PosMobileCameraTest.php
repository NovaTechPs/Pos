<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;

test('mobile point of sale exposes search and accepts a camera barcode through the existing cart action', function (): void {
    $tenant = Tenant::query()->create(['name' => 'Camera store']);
    $branch = Branch::query()->create(['tenant_id' => $tenant->id, 'name' => 'Main']);
    $user = User::factory()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'is_owner' => true]);
    $this->actingAs($user)->withSession(['active_tenant_id' => $tenant->id]);
    Shift::query()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'opened_by' => $user->id, 'opening_cash' => 0, 'status' => 'open', 'opened_at' => now()]);
    $product = Product::query()->create(['tenant_id' => $tenant->id, 'name' => 'Camera product', 'cost_price' => 4]);
    BranchProduct::query()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'retail_price' => 10, 'stock_quantity' => 5]);
    ProductBarcode::query()->create(['tenant_id' => $tenant->id, 'product_id' => $product->id, 'barcode' => '0012345678905']);

    $component = Livewire::test('pages::tenant.pos.sales')
        ->assertSee('data-pos-product-search-header', false)
        ->assertSee('البحث عن صنف بالاسم أو الرقم أو الباركود')
        ->assertSee('data-pos-camera-button', false)
        ->assertSee('playsinline', false)
        ->assertSee('أدوات الفاتورة')
        ->set('productSearchQuery', 'Camera product');
    $dom = new DOMDocument;
    $dom->loadHTML('<?xml encoding="UTF-8">'.$component->html(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);
    expect($xpath->query('//*[@data-pos-toolbar-content]')->length)->toBe(1)
        ->and($xpath->query('//*[@data-pos-toolbar-content]//*[@id="pos-products-panel" or @id="pos-cart-panel"]')->length)->toBe(0)
        ->and($xpath->query('//*[@id="pos-products-panel"]')->length)->toBe(1)
        ->and($xpath->query('//*[@id="pos-cart-panel"]')->length)->toBe(1);
    expect($component->get('quickProducts'))->toHaveCount(1);
    $component->call('scanBarcode', '0012345678905');
    expect($component->get('cart'))->toHaveCount(1)
        ->and(collect($component->get('cart'))->first()['id'])->toBe($product->id);
});

test('mobile search results give the product name its own dark text color so it stays readable in dark mode', function (): void {
    $tenant = Tenant::query()->create(['name' => 'Dark mode store']);
    $branch = Branch::query()->create(['tenant_id' => $tenant->id, 'name' => 'Main']);
    $user = User::factory()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'is_owner' => true]);
    $this->actingAs($user)->withSession(['active_tenant_id' => $tenant->id]);
    Shift::query()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'opened_by' => $user->id, 'opening_cash' => 0, 'status' => 'open', 'opened_at' => now()]);
    $product = Product::query()->create(['tenant_id' => $tenant->id, 'name' => 'مكنسة ارض جامبو', 'cost_price' => 4]);
    BranchProduct::query()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'retail_price' => 8, 'stock_quantity' => 0]);

    $html = Livewire::test('pages::tenant.pos.sales')->set('productSearchQuery', 'مكنسة')->html();
    $dom = new DOMDocument;
    $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $name = (new DOMXPath($dom))->query('//*[@data-pos-mobile-result-name]');

    expect($name->length)->toBe(1)
        ->and(trim($name->item(0)->textContent))->toBe('مكنسة ارض جامبو')
        ->and($name->item(0)->getAttribute('class'))->toContain('text-(--ui-text)');
});
