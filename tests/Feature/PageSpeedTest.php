<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->owner = User::factory()->create(['type' => 'tenant_user', 'is_owner' => true]);
    $this->tenant = Tenant::query()->create(['name' => 'Speed shop', 'owner_id' => $this->owner->id, 'is_active' => true]);
    $this->owner->update(['tenant_id' => $this->tenant->id]);
    $this->branch = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'Main']);
    $this->owner->update(['branch_id' => $this->branch->id]);
    $product = Product::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'سكر', 'cost_price' => 1]);
    BranchProduct::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'product_id' => $product->id, 'stock_quantity' => 0, 'alert_quantity' => 5, 'retail_price' => 2]);

    $this->actingAs($this->owner)->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->branch->id]);
});

test('the side menu and the top bar share their menu, switcher and stock alert queries in one page', function (): void {
    DB::enableQueryLog();
    $this->get(route('tenant.sale-invoices'))->assertOk()->assertSee('سكر');
    $queries = collect(DB::getQueryLog())->pluck('query');

    $countOf = fn (string $needle): int => $queries->filter(fn (string $sql): bool => str_contains($sql, $needle))->count();

    expect($countOf('select "domain" from "branches"'))->toBe(1)
        ->and($countOf('select count(*) as "aggregate" from "branch_products"'))->toBe(1)
        ->and($countOf('"owner_id" is not null and "is_active"'))->toBe(1)
        ->and($countOf('select "id", "name" from "branches" where "tenant_id" = ? and "type" = ?'))->toBe(1);
});

test('the store owner sees the server timing badge on store pages', function (): void {
    $this->get(route('tenant.sale-invoices'))->assertOk()->assertSee('data-server-timing-badge', false);
});

test('employees do not see the server timing badge', function (): void {
    $employee = User::factory()->create(['type' => 'tenant_user', 'is_owner' => false, 'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id]);
    $this->actingAs($employee);

    expect(view('layouts.partials.server-timing-badge')->render())->not->toContain('data-server-timing-badge');
});
