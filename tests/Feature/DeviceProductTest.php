<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\BranchSyncDevice;
use App\Models\BranchSyncOperation;
use App\Models\Party;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\Tenant;
use App\Models\User;
use App\Services\DeviceRecords;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->tenant = Tenant::query()->create(['name' => 'متجر الأصناف أوفلاين', 'is_active' => true]);
    $this->branch = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'فرع الجهاز']);
    $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true]);
    $this->actingAs($this->owner)->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->branch->id]);
    $this->product = Product::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'قهوة', 'cost_price' => 4, 'is_price_unified' => false]);
    $this->stock = BranchProduct::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'product_id' => $this->product->id, 'retail_price' => 10, 'wholesale_price' => 9, 'min_wholesale_quantity' => 1, 'stock_quantity' => 50]);
    Http::preventStrayRequests();
});

function productDevice(object $context): void
{
    config(['app.desktop' => true, 'branch-sync.mode' => 'edge', 'branch-sync.server_url' => 'https://central.example',
        'branch-sync.token' => 'device-secret', 'branch-sync.tenant_id' => $context->tenant->id, 'branch-sync.branch_id' => $context->branch->id]);
    Http::fake(fn () => Http::failedConnection());
}

/** A new product typed on the products page: unified price 12, wholesale 11 from 6 pieces, 20 in stock. */
function addProductOnPage(string $name = 'شاي أخضر', string $barcode = '6291041500213'): Testable
{
    return Livewire::test('pages::tenant.products.index')->call('openCreateModal')
        ->set('name', $name)->set('cost_price', 7)->set('is_price_unified', true)
        ->set('retail_price', 12)->set('wholesale_price', 11)->set('min_wholesale_quantity', 6)
        ->set('barcodes', [$barcode])->set('stockQuantity', '20')
        ->call('save')->assertHasNoErrors();
}

/** @param list<array<string, mixed>> $operations */
function receiveProductsOnCentral(object $context, array $operations): TestResponse
{
    config(['app.desktop' => false, 'branch-sync.mode' => 'central']);
    BranchSyncDevice::query()->firstOrCreate(['token_hash' => hash('sha256', 'central-token')], ['device_uuid' => (string) Str::uuid(),
        'tenant_id' => $context->tenant->id, 'branch_id' => $context->branch->id, 'name' => 'Windows POS']);

    return $context->withToken('central-token')->postJson('/api/branch-sync/operations', ['operations' => $operations]);
}

/** @return array{operation_uuid: string, operation_type: string, payload: array<string, mixed>} */
function asSent(BranchSyncOperation $operation): array
{
    return ['operation_uuid' => $operation->operation_uuid, 'operation_type' => $operation->operation_type, 'payload' => $operation->payload];
}

/** @param array<string, mixed> $payload @return array{operation_uuid: string, operation_type: string, payload: array<string, mixed>} */
function productOperation(string $type, array $payload): array
{
    return ['operation_uuid' => (string) Str::uuid(), 'operation_type' => $type, 'payload' => $payload];
}

test('a product added on the device gets a temporary number and waits for the upload', function (): void {
    productDevice($this);
    addProductOnPage();

    $product = Product::query()->where('name', 'شاي أخضر')->sole();
    $code = app(DeviceRecords::class)->code($this->tenant->id);
    expect(DeviceRecords::isLocalId($product->id))->toBeTrue()
        ->and($product->product_number)->toStartWith($code.'-')
        ->and((float) BranchProduct::query()->where('product_id', $product->id)->sole()->stock_quantity)->toBe(20.0);

    $operation = BranchSyncOperation::query()->sole();
    expect($operation->operation_type)->toBe('product.created')
        ->and($operation->payload['product'])->toMatchArray([
            'id' => $product->id, 'name' => 'شاي أخضر', 'cost_price' => 7.0, 'is_price_unified' => true,
            'barcodes' => ['6291041500213'], 'retail_price' => 12.0, 'wholesale_price' => 11.0, 'min_wholesale_quantity' => 6,
            'opening_stock' => 20.0, 'created_by' => $this->owner->id,
        ])
        ->and(DeviceRecords::describe($operation))->toBe(['type' => 'صنف جديد', 'title' => 'شاي أخضر', 'amount' => 12.0]);

    // Corrected before the upload: the waiting operation changes, its opening stock stays.
    Livewire::test('pages::tenant.products.index')->call('edit', $product->id)
        ->set('name', 'شاي أخضر ممتاز')->set('branchPricesInput.'.$this->branch->id.'.retail_price', '13')
        ->call('save')->assertHasNoErrors();
    expect(BranchSyncOperation::query()->sole()->payload['product'])
        ->toMatchArray(['name' => 'شاي أخضر ممتاز', 'retail_price' => 13.0, 'opening_stock' => 20.0]);
});

test('on the device an uploaded product changes its prices only, and the change is queued with the old prices', function (): void {
    productDevice($this);

    Livewire::test('pages::tenant.products.index')->call('edit', $this->product->id)
        ->set('name', 'قهوة تركية')->call('save')
        ->assertHasErrors('device');
    Livewire::test('pages::tenant.products.index')->call('edit', $this->product->id)
        ->set('stockQuantity', '60')->call('save')->assertHasErrors('device');
    expect($this->product->fresh()->name)->toBe('قهوة')->and(BranchSyncOperation::query()->count())->toBe(0);

    Livewire::test('pages::tenant.products.index')->call('edit', $this->product->id)
        ->set('branchPricesInput.'.$this->branch->id.'.retail_price', '11')->call('save')->assertHasNoErrors();
    Livewire::test('pages::tenant.products.index')->call('editBranchPrice', $this->product->id)
        ->set('branchRetailPrice', '11.50')->call('saveBranchPrice')->assertHasNoErrors();

    $changes = BranchSyncOperation::query()->orderBy('id')->get();
    expect($changes->pluck('operation_type')->all())->toBe(['product.prices_updated', 'product.prices_updated'])
        ->and($changes[0]->payload['prices'])->toMatchArray(['product_id' => $this->product->id, 'retail_price' => 11.0,
            'previous' => ['retail_price' => 10.0, 'wholesale_price' => 9.0, 'min_wholesale_quantity' => 1]])
        ->and($changes[1]->payload['prices'])->toMatchArray(['retail_price' => 11.5, 'previous' => ['retail_price' => 11.0, 'wholesale_price' => 9.0, 'min_wholesale_quantity' => 1]])
        ->and(DeviceRecords::describe($changes[1]))->toBe(['type' => 'تغيير سعر', 'title' => 'قهوة', 'amount' => 11.5])
        ->and((float) $this->stock->fresh()->retail_price)->toBe(11.5);
});

test('the device leaves pictures, offers, categories and deleting to the central system', function (string $action): void {
    productDevice($this);
    $page = Livewire::test('pages::tenant.products.index');
    match ($action) {
        'delete' => $page->call('delete', $this->product->id),
        'offer' => $page->call('openOfferModal', $this->product->id)->assertSet('showOfferModal', false),
        'category' => $page->call('saveCategory'),
        'website' => $page->call('toggleWebsiteStatus', $this->product->id),
    };
    $page->assertHasErrors('device');

    expect(Product::query()->whereKey($this->product->id)->exists())->toBeTrue()
        ->and(BranchSyncOperation::query()->count())->toBe(0);
})->with(['delete', 'offer', 'category', 'website']);

test('the server creates the uploaded product in every branch, then reads the device records of it under its number', function (): void {
    $second = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'فرع آخر']);
    productDevice($this);
    addProductOnPage();
    $created = BranchSyncOperation::query()->sole();
    $localId = (int) $created->payload['product']['id'];
    // The device copy stands aside, as if the server had never seen it.
    DB::table('product_barcodes')->where('product_id', $localId)->delete();
    $attachment = productOperation('barcode.attached', ['barcode' => ['product_id' => $localId, 'barcode' => '111222333']]);

    receiveProductsOnCentral($this, [$attachment])->assertOk()->assertJsonPath("accepted.{$attachment['operation_uuid']}", 'conflict')
        ->assertJsonPath("messages.{$attachment['operation_uuid']}", 'لم يُرحّل الصنف الجديد بعد. رحّله أولاً ثم أعد محاولة هذه العملية.');
    receiveProductsOnCentral($this, [asSent($created)])->assertOk()->assertJsonPath("accepted.{$created->operation_uuid}", 'synced');
    receiveProductsOnCentral($this, [asSent($created), $attachment])->assertOk()
        ->assertJsonPath("accepted.{$created->operation_uuid}", 'synced')->assertJsonPath("accepted.{$attachment['operation_uuid']}", 'synced');

    $central = Product::query()->where('name', 'شاي أخضر')->whereKeyNot($localId)->sole();
    $prices = fn (Branch $branch) => BranchProduct::query()->where('product_id', $central->id)->where('branch_id', $branch->id)->sole();
    // One database stands for both sides here, so the central number follows the temporary one.
    expect($central->id)->not->toBe($localId)
        ->and($central->product_number)->toStartWith('i')
        ->and((float) $prices($this->branch)->retail_price)->toBe(12.0)
        ->and((float) $prices($this->branch)->stock_quantity)->toBe(20.0)
        ->and((float) $prices($second)->retail_price)->toBe(12.0)
        ->and((float) $prices($second)->stock_quantity)->toBe(0.0)
        ->and(ProductBarcode::query()->where('product_id', $central->id)->pluck('barcode')->sort()->values()->all())->toBe(['111222333', '6291041500213'])
        ->and((float) DB::table('stock_movements')->where('product_id', $central->id)->where('source_type', 'opening')->sum('quantity'))->toBe(20.0)
        ->and(BranchSyncOperation::query()->where('operation_uuid', $created->operation_uuid)->value('payload')['product']['id'] ?? null)->toBe($localId)
        ->and(BranchSyncOperation::query()->where('operation_uuid', $created->operation_uuid)->first()->result)
        ->toBe(['product_id' => $central->id, 'product_number' => $central->product_number]);
});

test('the server refuses a product whose barcode another product has', function (): void {
    productDevice($this);
    addProductOnPage();
    $created = BranchSyncOperation::query()->sole();
    ProductBarcode::query()->where('product_id', $created->payload['product']['id'])->delete();
    ProductBarcode::query()->create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id, 'barcode' => '6291041500213']);

    receiveProductsOnCentral($this, [asSent($created)])->assertOk()->assertJsonPath("accepted.{$created->operation_uuid}", 'conflict')
        ->assertJsonPath("messages.{$created->operation_uuid}", 'الباركود مستخدم مسبقاً في صنف آخر على النظام المركزي: 6291041500213');
    expect(Product::query()->where('name', 'شاي أخضر')->count())->toBe(1);
});

test('the server applies device prices unless the central system changed them meanwhile', function (): void {
    productDevice($this);
    Livewire::test('pages::tenant.products.index')->call('editBranchPrice', $this->product->id)
        ->set('branchRetailPrice', '11')->set('branchWholesalePrice', '10')->call('saveBranchPrice')->assertHasNoErrors();
    $change = BranchSyncOperation::query()->sole();
    // The server still has the prices the device replaced.
    BranchProduct::query()->whereKey($this->stock->id)->update(['retail_price' => 10, 'wholesale_price' => 9]);

    receiveProductsOnCentral($this, [asSent($change)])->assertOk()->assertJsonPath("accepted.{$change->operation_uuid}", 'synced');
    expect((float) $this->stock->fresh()->retail_price)->toBe(11.0)->and((float) $this->stock->fresh()->wholesale_price)->toBe(10.0)
        ->and($this->product->fresh()->is_price_unified)->toBeFalsy();

    BranchProduct::query()->whereKey($this->stock->id)->update(['retail_price' => 14]);
    $late = productOperation('product.prices_updated', $change->payload);
    receiveProductsOnCentral($this, [$late])->assertOk()->assertJsonPath("accepted.{$late['operation_uuid']}", 'conflict');
    expect((float) $this->stock->fresh()->retail_price)->toBe(14.0)
        ->and(BranchSyncOperation::query()->where('operation_uuid', $late['operation_uuid'])->value('last_error'))->toContain('بقي سعر النظام المركزي (14)');
});

test('after the upload every device record of a new product carries the central number', function (): void {
    productDevice($this);
    addProductOnPage();
    $product = Product::query()->where('name', 'شاي أخضر')->sole();
    $supplier = Party::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'مورد', 'type' => 'supplier', 'is_active' => true]);
    Livewire::test('pages::tenant.purchases.invoices')->call('selectSupplier', $supplier->id)
        ->call('selectProduct', $product->id)->set('selectedQuantity', 5)->set('selectedPurchasePrice', 7)->call('commitRowToCart')
        ->call('saveInvoice')->assertSet('errorMessage', null);

    Http::swap(new Factory);
    Http::fake(function ($request) use ($product) {
        $accepted = $results = [];
        foreach ($request['operations'] ?? [] as $operation) {
            $accepted[$operation['operation_uuid']] = 'synced';
            if ($operation['operation_type'] === 'product.created') {
                $results[$operation['operation_uuid']] = ['product_id' => 7001, 'product_number' => 'i00000042'];
            } else {
                expect(data_get($operation, 'payload.purchase.items.0.product_id'))->toBe($product->id);
            }
        }

        return Http::response(['accepted' => $accepted, 'results' => $results]);
    });
    $this->artisan('branch-sync:push')->assertSuccessful();

    expect(Product::query()->find($product->id))->toBeNull()
        ->and(Product::query()->find(7001)->only(['name', 'product_number']))->toBe(['name' => 'شاي أخضر', 'product_number' => 'i00000042'])
        ->and((float) BranchProduct::query()->where('product_id', 7001)->sole()->stock_quantity)->toBe(25.0)
        ->and(ProductBarcode::query()->where('product_id', 7001)->pluck('barcode')->all())->toBe(['6291041500213'])
        ->and((int) DB::table('purchase_items')->value('product_id'))->toBe(7001)
        ->and(DB::table('stock_movements')->where('product_id', $product->id)->count())->toBe(0)
        ->and((float) DB::table('stock_movements')->where('product_id', 7001)->sum('quantity'))->toBe(25.0)
        ->and(BranchSyncOperation::query()->where('status', 'synced')->count())->toBe(2);
    // The stock ledger stays unchangeable afterwards.
    expect(fn () => DB::table('stock_movements')->where('product_id', 7001)->update(['quantity' => 1]))->toThrow(QueryException::class);
});

test('a catalog download keeps prices changed on the device until they are uploaded', function (): void {
    productDevice($this);
    Livewire::test('pages::tenant.products.index')->call('editBranchPrice', $this->product->id)
        ->set('branchRetailPrice', '11')->call('saveBranchPrice')->assertHasNoErrors();
    $other = Product::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'سكر', 'cost_price' => 2]);
    $otherStock = BranchProduct::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'product_id' => $other->id, 'retail_price' => 3, 'stock_quantity' => 8]);

    $row = fn (Product $product) => ['id' => $product->id, 'tenant_id' => $this->tenant->id, 'name' => $product->name, 'cost_price' => $product->cost_price];
    $price = fn (BranchProduct $stock, float $retail) => ['id' => $stock->id, 'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'product_id' => $stock->product_id, 'retail_price' => $retail, 'wholesale_price' => 0, 'min_wholesale_quantity' => 1, 'stock_quantity' => 999];
    Http::swap(new Factory);
    Http::fake(fn ($request) => Http::response([
        'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'next' => null, 'categories' => [], 'barcodes' => [],
        'rows' => str_contains($request->url(), 'entity=products') ? [$row($this->product), $row($other)] : [],
        'prices' => str_contains($request->url(), 'entity=products') ? [$price($this->stock, 10), $price($otherStock, 4)] : [],
    ]));
    $this->artisan('branch-sync:pull')->assertSuccessful();

    expect((float) $this->stock->fresh()->retail_price)->toBe(11.0)
        ->and((float) $otherStock->fresh()->retail_price)->toBe(4.0)
        ->and((float) $otherStock->fresh()->stock_quantity)->toBe(8.0);
});

test('the products page opens on the device when it works offline', function (): void {
    productDevice($this);

    $this->get('/dashboard/product')->assertOk()->assertSee('data-desktop-central-page', false)->assertSee('data-central-local', false);
    $this->get('/dashboard/product?local=1')->assertOk()->assertDontSee('data-desktop-central-page', false)
        ->assertSee('data-device-local-notice', false);
});
