<?php

use App\Models\Product;
use App\Models\Tenant;
use App\Services\PosProductSearch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

test('stock lookup has a tenant product branch index', function (): void {
    $index = collect(Schema::getIndexes('branch_products'))->firstWhere('name', 'branch_products_tenant_product_branch_index');
    expect($index['columns'])->toBe(['tenant_id', 'product_id', 'branch_id']);
});

test('stored search names follow the same Arabic spelling rules as a search made by the database', function (): void {
    $names = ['أإآٱىةـًٌٍَُِّْٰ', 'علبة قَهْوَة تركية', 'إبريق أزرق', 'عَلـِيّ', 'Coffee 12', 'أَكوابْ'];
    $tenant = Tenant::create(['name' => 'متجر البحث']);
    foreach ($names as $name) {
        Product::create(['tenant_id' => $tenant->id, 'name' => $name]);
    }
    $normalized = 'LOWER(name)';
    foreach ((new ReflectionClass(PosProductSearch::class))->getConstant('LETTERS') as $from => $to) {
        $normalized = "REPLACE({$normalized}, '{$from}', '{$to}')";
    }

    expect(Product::query()->whereRaw("search_name = {$normalized}")->orderBy('id')->pluck('name')->all())->toBe($names);
});

test('PostgreSQL has an index for barcodes in either letter case', function (): void {
    expect(collect(Schema::getIndexes('product_barcodes'))->pluck('name'))->toContain('product_barcodes_lower_lookup_index');
})->skip(fn (): bool => DB::getDriverName() !== 'pgsql', 'Only PostgreSQL has this index.');
