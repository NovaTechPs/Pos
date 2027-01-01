<?php

use App\Http\Middleware\BlockComingSoonPages;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\BranchSyncDevice;
use App\Models\BranchSyncOperation;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\StockCount;
use App\Models\StockVoucher;
use App\Models\Tenant;
use App\Models\User;
use App\Services\DeviceRecords;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->tenant = Tenant::query()->create(['name' => 'مخزون أوفلاين', 'is_active' => true]);
    $this->branch = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'المخزن']);
    $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true]);
    $this->actingAs($this->owner)->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->branch->id]);
    $this->product = Product::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'سكر', 'cost_price' => 4]);
    ProductBarcode::query()->create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id, 'barcode' => '111']);
    $this->stock = BranchProduct::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'product_id' => $this->product->id, 'stock_quantity' => 10, 'retail_price' => 6]);
});

function stockDevice(): void
{
    config(['app.desktop' => true, 'branch-sync.mode' => 'edge']);
}

/** @param list<array<string, mixed>> $operations */
function receiveStockOnCentral(object $context, array $operations): TestResponse
{
    config(['app.desktop' => false, 'branch-sync.mode' => 'central']);
    BranchSyncDevice::query()->firstOrCreate(['token_hash' => hash('sha256', 'stock-token')], ['device_uuid' => (string) Str::uuid(),
        'tenant_id' => $context->tenant->id, 'branch_id' => $context->branch->id, 'name' => 'Windows POS']);

    return $context->withToken('stock-token')->postJson('/api/branch-sync/operations', ['operations' => $operations]);
}

/** @return array{operation_uuid: string, operation_type: string, payload: array<string, mixed>} */
function sentStock(BranchSyncOperation $operation): array
{
    return ['operation_uuid' => $operation->operation_uuid, 'operation_type' => $operation->operation_type, 'payload' => $operation->payload];
}

function stockOf(BranchProduct $stock): float
{
    return (float) BranchProduct::query()->whereKey($stock->id)->value('stock_quantity');
}

test('a stock voucher saved on the device moves local stock and is queued', function (): void {
    stockDevice();
    Livewire::test('pages::tenant.stock-vouchers.index')->set('branchId', $this->branch->id)->set('type', 'out')
        ->set('notes', 'تالف')->set('lines', [['product_id' => (string) $this->product->id, 'quantity' => 3, 'unit_cost' => 4]])
        ->call('save')->assertHasNoErrors()->assertSet('errorMessage', null);

    $voucher = StockVoucher::query()->sole();
    $operation = BranchSyncOperation::query()->sole();
    expect(stockOf($this->stock))->toBe(7.0)
        ->and($operation->operation_type)->toBe('stock_voucher.created')
        ->and($operation->payload['voucher'])->toMatchArray(['voucher_number' => $voucher->voucher_number, 'type' => 'out', 'notes' => 'تالف',
            'created_by' => $this->owner->id])
        ->and($operation->payload['voucher']['lines'])->toEqual([['product_id' => $this->product->id, 'quantity' => 3, 'unit_cost' => 4]])
        ->and(DeviceRecords::describe($operation))->toBe(['type' => 'سند إخراج مخزون', 'title' => $voucher->voucher_number, 'amount' => null]);

    Livewire::test('pages::tenant.stock-vouchers.index')->call('editVoucher', $voucher->id)
        ->assertSet('editingVoucherId', null)->assertSet('errorMessage', 'عدّل سندات المخزون من النظام المركزي بعد ترحيلها.');
    Livewire::test('pages::tenant.stock-vouchers.index')->call('deleteVoucher', $voucher->id)
        ->assertSet('errorMessage', 'احذف سندات المخزون من النظام المركزي بعد ترحيلها.');
    expect(StockVoucher::query()->count())->toBe(1)->and(stockOf($this->stock))->toBe(7.0);
});

test('the server saves an uploaded stock voucher once, as the stock vouchers page does', function (): void {
    stockDevice();
    Livewire::test('pages::tenant.stock-vouchers.index')->set('branchId', $this->branch->id)->set('type', 'in')
        ->set('lines', [['product_id' => (string) $this->product->id, 'quantity' => 5, 'unit_cost' => 4.5]])->call('save')->assertHasNoErrors();
    $operation = BranchSyncOperation::query()->sole();
    $number = $operation->payload['voucher']['voucher_number'];
    // The device copy stands aside, as if the server had never seen it.
    StockVoucher::query()->update(['voucher_number' => 'DEVICE-COPY']);

    receiveStockOnCentral($this, [sentStock($operation)])->assertOk()->assertJsonPath("accepted.{$operation->operation_uuid}", 'synced');
    $again = ['operation_uuid' => (string) Str::uuid()] + sentStock($operation);
    receiveStockOnCentral($this, [$again])->assertOk()->assertJsonPath("accepted.{$again['operation_uuid']}", 'synced');

    $central = StockVoucher::query()->where('voucher_number', $number)->sole();
    expect(stockOf($this->stock))->toBe(20.0)
        ->and($central->type)->toBe('in')
        ->and((int) $central->created_by)->toBe($this->owner->id)
        ->and((float) $central->items()->sole()->unit_cost)->toBe(4.5)
        ->and((float) DB::table('stock_movements')->where('source_type', 'stock_in')->where('source_id', $central->id)->sum('quantity'))->toBe(5.0)
        ->and(BranchSyncOperation::query()->where('operation_uuid', $operation->operation_uuid)->first()->result)->toBe(['stock_voucher_id' => $central->id]);
});

test('the server refuses an uploaded stock out voucher larger than its stock, and changes nothing', function (): void {
    stockDevice();
    Livewire::test('pages::tenant.stock-vouchers.index')->set('branchId', $this->branch->id)->set('type', 'out')
        ->set('lines', [['product_id' => (string) $this->product->id, 'quantity' => 8, 'unit_cost' => 4]])->call('save')->assertHasNoErrors();
    $operation = BranchSyncOperation::query()->sole();
    StockVoucher::query()->update(['voucher_number' => 'DEVICE-COPY']);
    BranchProduct::query()->whereKey($this->stock->id)->update(['stock_quantity' => 5]);

    receiveStockOnCentral($this, [sentStock($operation)])->assertOk()->assertJsonPath("accepted.{$operation->operation_uuid}", 'conflict')
        ->assertJsonPath("messages.{$operation->operation_uuid}", 'كمية الإخراج أكبر من المتبقي للصنف المحدد.');
    expect(stockOf($this->stock))->toBe(5.0)->and(StockVoucher::query()->count())->toBe(1);
});

test('a stock count approved on the device sets local stock and is queued with what the device held', function (): void {
    stockDevice();
    Livewire::test('pages::tenant.stock-counts.index')->call('startCount')
        ->call('scanBarcode', '6*111')->call('approve')->assertHasNoErrors()->assertSee('تم اعتماد الجرد');

    $count = StockCount::query()->sole();
    $operation = BranchSyncOperation::query()->sole();
    expect(stockOf($this->stock))->toBe(6.0)
        ->and($operation->operation_type)->toBe('stock_count.approved')
        ->and($operation->payload['count'])->toMatchArray(['count_number' => $count->count_number, 'approved_by' => $this->owner->id])
        ->and($operation->payload['count']['items'])->toEqual([['product_id' => $this->product->id, 'counted_quantity' => 6,
            'system_quantity' => 10, 'unit_cost' => 4]])
        ->and(DeviceRecords::describe($operation))->toBe(['type' => 'جرد مخزون', 'title' => $count->count_number.' · 1 صنف', 'amount' => null]);
});

test('the server applies the difference an uploaded count found, keeping what reached it meanwhile', function (): void {
    stockDevice();
    Livewire::test('pages::tenant.stock-counts.index')->call('startCount')->call('scanBarcode', '6*111')->call('approve')->assertHasNoErrors();
    $operation = BranchSyncOperation::query()->sole();
    $number = $operation->payload['count']['count_number'];
    StockCount::query()->update(['count_number' => 'DEVICE-COPY']);
    // On the server the shelf also received 3 pieces from the website meanwhile: 13 before the count arrives.
    BranchProduct::query()->whereKey($this->stock->id)->update(['stock_quantity' => 13]);

    receiveStockOnCentral($this, [sentStock($operation)])->assertOk()->assertJsonPath("accepted.{$operation->operation_uuid}", 'synced');
    $again = ['operation_uuid' => (string) Str::uuid()] + sentStock($operation);
    receiveStockOnCentral($this, [$again])->assertOk()->assertJsonPath("accepted.{$again['operation_uuid']}", 'synced');

    $central = StockCount::query()->where('count_number', $number)->sole();
    expect(stockOf($this->stock))->toBe(9.0)
        ->and($central->status)->toBe('approved')
        ->and((float) $central->items()->sole()->counted_quantity)->toBe(6.0)
        ->and((float) DB::table('stock_movements')->where('source_type', 'stock_count')->where('source_id', $central->id)->sum('quantity'))->toBe(-4.0);
});

test('stock vouchers and counts open on the device when it works offline', function (string $path): void {
    // Pages that are coming soon are closed to browsers, and stay covered here until they open.
    $this->withoutMiddleware(BlockComingSoonPages::class);
    stockDevice();

    $this->get($path)->assertOk()->assertSee('data-desktop-central-page', false)->assertSee('data-central-local', false);
    $this->get($path.'?local=1')->assertOk()->assertDontSee('data-desktop-central-page', false)->assertSee('data-device-local-notice', false);
})->with(['/dashboard/stock-vouchers', '/dashboard/stock-counts']);
