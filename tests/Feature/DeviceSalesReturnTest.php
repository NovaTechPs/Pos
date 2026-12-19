<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\BranchSyncDevice;
use App\Models\BranchSyncOperation;
use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\DeviceRecords;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->tenant = Tenant::query()->create(['name' => 'متجر المرتجعات أوفلاين']);
    $this->branch = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'الفرع']);
    $role = Role::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'returns_clerk']);
    $role->permissions()->attach(collect(['returns.create', 'returns.view'])->map(fn (string $name): int => Permission::query()
        ->create(['name' => $name, 'display_name' => $name, 'group' => 'Returns'])->id)->all());
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'role_id' => $role->id, 'type' => 'tenant_user']);
    $this->customer = Party::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'زبون المردود', 'type' => 'customer', 'is_active' => true]);
    $this->product = Product::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'صنف', 'cost_price' => 4]);
    $this->stock = BranchProduct::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'product_id' => $this->product->id, 'stock_quantity' => 10, 'retail_price' => 12]);
    $this->actingAs($this->user)->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->branch->id]);
});

function onDesktopDevice(): void
{
    config(['app.desktop' => true, 'branch-sync.mode' => 'edge']);
}

/** Saves a sales return of 3 units at 10 to the customer, 10 of it paid back, from the returns page. */
function saveDeviceSalesReturn(Party $customer, Product $product, bool $restock = true): Testable
{
    return Livewire::test('pages::tenant.returns.index')
        ->set('kind', 'sale')->call('selectParty', $customer->id)
        ->call('addProduct', $product->id, 3, 10)->set('lines.0.returned_to_stock', $restock)
        ->set('paidAmount', 10)->set('taxPercent', 0)
        ->call('saveReturn')->assertHasNoErrors()->assertSet('errorMessage', null);
}

function sendToCentral(BranchSyncOperation $operation, Branch $branch): TestResponse
{
    $token = 'device-token-'.Str::random(8);
    BranchSyncDevice::query()->create(['device_uuid' => (string) Str::uuid(), 'tenant_id' => $branch->tenant_id,
        'branch_id' => $branch->id, 'name' => 'جهاز', 'token_hash' => hash('sha256', $token)]);
    config(['app.desktop' => false, 'branch-sync.mode' => 'central']);

    return test()->withToken($token)->postJson('/api/branch-sync/operations', ['operations' => [[
        'operation_uuid' => $operation->operation_uuid, 'operation_type' => $operation->operation_type, 'payload' => $operation->payload,
    ]]]);
}

/** Removes what the device saved, so the same database stands for the central server receiving it. */
function forgetDeviceCopy(): void
{
    Payment::query()->forceDelete();
    Order::query()->forceDelete();
}

test('a device saves a new sales return locally, without the history limit, and queues it for upload', function (): void {
    onDesktopDevice();
    saveDeviceSalesReturn($this->customer, $this->product);

    $return = Order::query()->where('type', 'return')->sole();
    expect((float) $return->total)->toBe(-30.0)
        ->and((float) $return->paid_amount)->toBe(-10.0)
        ->and($return->sync_uuid)->not->toBeNull()
        ->and($return->invoice_number)->toContain(app(DeviceRecords::class)->code($this->tenant->id))
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(13.0)
        ->and((float) $this->customer->fresh()->current_balance)->toBe(-20.0)
        ->and((float) Payment::query()->where('order_id', $return->id)->sole()->amount)->toBe(10.0);

    $operation = BranchSyncOperation::query()->sole();
    expect($operation->operation_type)->toBe('sale_return.created')
        ->and($operation->status)->toBe('pending')
        ->and($operation->payload['return'])->toMatchArray([
            'sync_uuid' => $return->sync_uuid, 'invoice_number' => $return->invoice_number, 'party_id' => $this->customer->id,
            'paid' => 10.0, 'total' => 30.0, 'created_by' => $this->user->id,
        ])
        ->and($operation->payload['return']['lines'])->toEqual([['product_id' => $this->product->id, 'quantity' => 3, 'bonus' => 0, 'price' => 10, 'returned_to_stock' => true]])
        ->and(DeviceRecords::describe($operation))->toBe(['type' => 'مردود مبيعات', 'title' => $return->invoice_number.' · زبون المردود', 'amount' => 30.0]);
});

test('the central server saves an uploaded sales return once, with the device number', function (bool $restock): void {
    onDesktopDevice();
    saveDeviceSalesReturn($this->customer, $this->product, $restock);
    $operation = BranchSyncOperation::query()->sole();
    $number = Order::query()->sole()->invoice_number;
    forgetDeviceCopy();
    BranchProduct::query()->whereKey($this->stock->id)->update(['stock_quantity' => 10]);
    Party::query()->whereKey($this->customer->id)->update(['current_balance' => 0]);

    sendToCentral($operation, $this->branch)->assertOk()->assertJsonPath("accepted.{$operation->operation_uuid}", 'synced');
    $central = Order::query()->where('type', 'return')->sole();
    sendToCentral($operation, $this->branch)->assertOk()->assertJsonPath("accepted.{$operation->operation_uuid}", 'synced');

    expect(Order::query()->count())->toBe(1)
        ->and($central->invoice_number)->toBe($number)
        ->and($central->sync_uuid)->toBe($operation->payload['return']['sync_uuid'])
        ->and((int) $central->created_by)->toBe($this->user->id)
        ->and((float) $central->total)->toBe(-30.0)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe($restock ? 13.0 : 10.0)
        ->and((float) $this->customer->fresh()->current_balance)->toBe(-20.0)
        ->and(Payment::query()->where('order_id', $central->id)->count())->toBe(1)
        ->and(BranchSyncOperation::query()->where('operation_uuid', $operation->operation_uuid)->sole()->result)
        ->toBe(['order_id' => $central->id]);
})->with(['back to stock' => true, 'damaged' => false]);

test('the central server refuses an uploaded return it cannot save, and changes nothing', function (string $problem): void {
    onDesktopDevice();
    saveDeviceSalesReturn($this->customer, $this->product);
    $operation = BranchSyncOperation::query()->sole();
    $number = Order::query()->sole()->invoice_number;
    forgetDeviceCopy();
    BranchProduct::query()->whereKey($this->stock->id)->update(['stock_quantity' => 10]);
    Party::query()->whereKey($this->customer->id)->update(['current_balance' => 0]);
    $payload = $operation->payload;
    match ($problem) {
        'number taken' => Order::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
            'invoice_number' => $number, 'type' => 'pos', 'status' => 'completed', 'subtotal' => 1, 'total' => 1]),
        'customer not uploaded' => $payload['return']['party_id'] = DeviceRecords::FIRST_LOCAL_ID + 5,
        'unknown product' => $payload['return']['lines'][0]['product_id'] = 999999,
        'no stock row' => $payload['return']['lines'][0]['product_id'] = Product::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'بلا مخزون'])->id,
        'paid above total' => $payload['return']['paid'] = 31,
    };
    $operation->payload = $payload;

    $response = sendToCentral($operation, $this->branch)->assertOk()->assertJsonPath("accepted.{$operation->operation_uuid}", 'conflict');

    expect(Order::query()->where('type', 'return')->count())->toBe(0)
        ->and(Payment::query()->count())->toBe(0)
        ->and((float) $this->customer->fresh()->current_balance)->toBe(0.0)
        ->and($response->json("messages.{$operation->operation_uuid}"))->not->toBe('');
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(10.0);
})->with(['number taken', 'customer not uploaded', 'unknown product', 'no stock row', 'paid above total']);

test('a device does not change saved returns or record purchase returns', function (): void {
    onDesktopDevice();
    saveDeviceSalesReturn($this->customer, $this->product);
    $return = Order::query()->where('type', 'return')->sole();

    Livewire::test('pages::tenant.returns.index')->call('loadReturn', $return->id)->call('editLoadedInvoice')
        ->assertSet('editing', false)->assertSet('errorMessage', 'عدّل المردود من النظام المركزي بعد ترحيله، مثل الفواتير المحفوظة.');
    Livewire::test('pages::tenant.returns.index')->call('loadReturn', $return->id)->call('deleteReturn')
        ->assertSet('errorMessage', 'احذف المردود من النظام المركزي بعد ترحيله، مثل الفواتير المحفوظة.');
    Livewire::test('pages::tenant.returns.index')->set('kind', 'purchase')->assertSet('kind', 'sale')
        ->assertSet('errorMessage', 'مردود المشتريات يُسجَّل من النظام المركزي. على هذا الجهاز يُسجَّل مردود المبيعات فقط.');
    Livewire::test('pages::tenant.returns.index')->call('openDeletedReturn', $return->id, true)
        ->assertSet('errorMessage', 'استرجاع المردودات المحذوفة ونسخها من النظام المركزي.');

    expect(Order::withTrashed()->where('type', 'return')->count())->toBe(1)
        ->and(BranchSyncOperation::query()->count())->toBe(1)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(13.0);
});

test('the website saves sales returns as before, without queueing them', function (): void {
    TenantSetting::set($this->tenant->id, 'returns_without_history', '1');
    saveDeviceSalesReturn($this->customer, $this->product);

    $return = Order::query()->where('type', 'return')->sole();
    expect($return->source)->toBe('web')
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(13.0)
        ->and((float) $this->customer->fresh()->current_balance)->toBe(-20.0)
        ->and(BranchSyncOperation::query()->count())->toBe(0);
});

test('a return uploaded again under another operation is not saved twice', function (): void {
    onDesktopDevice();
    saveDeviceSalesReturn($this->customer, $this->product);
    $operation = BranchSyncOperation::query()->sole();
    forgetDeviceCopy();
    sendToCentral($operation, $this->branch)->assertJsonPath("accepted.{$operation->operation_uuid}", 'synced');

    $again = $operation->replicate(['result', 'status']);
    $again->operation_uuid = (string) Str::uuid();
    sendToCentral($again, $this->branch)->assertJsonPath("accepted.{$again->operation_uuid}", 'synced');

    expect(Order::query()->where('type', 'return')->count())->toBe(1)
        ->and(Payment::query()->count())->toBe(1);
});
