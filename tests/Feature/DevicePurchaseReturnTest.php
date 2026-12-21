<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\BranchSyncDevice;
use App\Models\BranchSyncOperation;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\DeviceRecords;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->tenant = Tenant::query()->create(['name' => 'مردود مشتريات أوفلاين', 'is_active' => true]);
    $this->branch = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'الفرع']);
    $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true]);
    $this->actingAs($this->owner)->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->branch->id]);
    $this->supplier = Party::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'مورد', 'type' => 'supplier', 'is_active' => true, 'current_balance' => 100]);
    $this->product = Product::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'صنف', 'cost_price' => 4]);
    $this->stock = BranchProduct::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'product_id' => $this->product->id, 'stock_quantity' => 10, 'retail_price' => 12]);
    // The website limits a return to what was bought from the supplier; these tests have no purchases.
    TenantSetting::setBool($this->tenant->id, 'returns_without_history', true);
});

/** Returns 3 units at 4 with 1 free to the supplier, 5 of the 12 received back in cash. */
function returnToSupplier(Party $supplier, Product $product): Testable
{
    return Livewire::test('pages::tenant.returns.index')->set('kind', 'purchase')->assertSet('kind', 'purchase')
        ->call('selectParty', $supplier->id)->call('addProduct', $product->id, 3, 4)->set('lines.0.bonus', 1)
        ->set('paidAmount', 5)->set('taxPercent', 0)
        ->call('saveReturn')->assertHasNoErrors()->assertSet('errorMessage', null);
}

function uploadPurchaseReturn(object $context, BranchSyncOperation $operation, ?string $uuid = null): TestResponse
{
    config(['app.desktop' => false, 'branch-sync.mode' => 'central']);
    BranchSyncDevice::query()->firstOrCreate(['token_hash' => hash('sha256', 'return-token')], ['device_uuid' => (string) Str::uuid(),
        'tenant_id' => $context->tenant->id, 'branch_id' => $context->branch->id, 'name' => 'Windows POS']);

    return $context->withToken('return-token')->postJson('/api/branch-sync/operations', ['operations' => [[
        'operation_uuid' => $uuid ?? $operation->operation_uuid, 'operation_type' => $operation->operation_type, 'payload' => $operation->payload,
    ]]]);
}

/** @return array<string, mixed> what one purchase return did */
function purchaseReturnEffects(int $returnId): array
{
    $return = DB::table('purchase_returns')->find($returnId);

    return [
        'total' => (float) $return->total, 'paid' => (float) $return->paid_amount,
        'lines' => DB::table('purchase_return_items')->where('purchase_return_id', $returnId)->get()
            ->map(fn (object $line): array => [(float) $line->quantity, (float) $line->bonus_quantity, (float) $line->unit_cost])->all(),
        'stock_out' => (float) DB::table('stock_movements')->where('source_type', 'purchase_return')->where('source_id', $returnId)->sum('quantity'),
        'receipts' => Payment::query()->where('purchase_return_id', $returnId)->pluck('amount')->map(fn ($amount): float => (float) $amount)->all(),
    ];
}

test('a device saves a purchase return locally under its own number and queues it', function (): void {
    config(['app.desktop' => true, 'branch-sync.mode' => 'edge']);
    returnToSupplier($this->supplier, $this->product);

    $return = DB::table('purchase_returns')->sole();
    $code = app(DeviceRecords::class)->code($this->tenant->id);
    expect($return->reference_number)->toBe('PR'.$code.'-1')
        ->and(purchaseReturnEffects((int) $return->id))->toBe(['total' => 12.0, 'paid' => 5.0, 'lines' => [[3.0, 1.0, 4.0]], 'stock_out' => -4.0, 'receipts' => [5.0]])
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(6.0)
        ->and((float) $this->supplier->fresh()->current_balance)->toBe(93.0);

    $operation = BranchSyncOperation::query()->sole();
    expect($operation->operation_type)->toBe('purchase_return.created')
        ->and($operation->payload['return'])->toMatchArray(['reference_number' => 'PR'.$code.'-1', 'party_id' => $this->supplier->id,
            'total' => 12.0, 'paid' => 5.0, 'created_by' => $this->owner->id])
        ->and(DeviceRecords::describe($operation))->toBe(['type' => 'مردود مشتريات', 'title' => 'PR'.$code.'-1 · مورد', 'amount' => 12.0]);
});

test('the server saves an uploaded purchase return once, as the returns page does', function (): void {
    returnToSupplier($this->supplier, $this->product);
    $onTheWebsite = purchaseReturnEffects((int) DB::table('purchase_returns')->value('id'));
    expect(BranchSyncOperation::query()->count())->toBe(0);

    config(['app.desktop' => true, 'branch-sync.mode' => 'edge']);
    returnToSupplier($this->supplier, $this->product);
    $operation = BranchSyncOperation::query()->sole();
    $number = $operation->payload['return']['reference_number'];
    DB::table('purchase_returns')->where('reference_number', $number)->update(['reference_number' => 'DEVICE-COPY']);
    BranchProduct::query()->whereKey($this->stock->id)->update(['stock_quantity' => 10]);
    $balance = (float) $this->supplier->fresh()->current_balance;

    uploadPurchaseReturn($this, $operation)->assertOk()->assertJsonPath("accepted.{$operation->operation_uuid}", 'synced');
    $again = (string) Str::uuid();
    uploadPurchaseReturn($this, $operation, $again)->assertOk()->assertJsonPath("accepted.{$again}", 'synced');

    $central = DB::table('purchase_returns')->where('reference_number', $number)->sole();
    expect(purchaseReturnEffects((int) $central->id))->toBe($onTheWebsite)
        ->and((float) $this->supplier->fresh()->current_balance)->toBe($balance - 7.0)
        ->and(DB::table('purchase_returns')->count())->toBe(3);
});

test('the server refuses an uploaded purchase return it cannot save, and changes nothing', function (string $problem): void {
    config(['app.desktop' => true, 'branch-sync.mode' => 'edge']);
    returnToSupplier($this->supplier, $this->product);
    $operation = BranchSyncOperation::query()->sole();
    $number = $operation->payload['return']['reference_number'];
    DB::table('purchase_returns')->update(['reference_number' => 'DEVICE-COPY']);
    match ($problem) {
        'not enough stock' => BranchProduct::query()->whereKey($this->stock->id)->update(['stock_quantity' => 2]),
        'number of another return' => DB::table('purchase_returns')->update(['reference_number' => $number]),
        'supplier inactive' => Party::query()->whereKey($this->supplier->id)->update(['is_active' => false]),
    };
    $stock = (float) $this->stock->fresh()->stock_quantity;
    $returns = DB::table('purchase_returns')->count();
    DB::table('purchase_returns')->where('reference_number', $number)->update(['total' => 99]);

    uploadPurchaseReturn($this, $operation)->assertOk()->assertJsonPath("accepted.{$operation->operation_uuid}", 'conflict');
    expect((float) $this->stock->fresh()->stock_quantity)->toBe($stock)->and(DB::table('purchase_returns')->count())->toBe($returns);
})->with(['not enough stock', 'number of another return', 'supplier inactive']);

test('the purchase returns page opens on the device when it works offline', function (): void {
    config(['app.desktop' => true, 'branch-sync.mode' => 'edge']);

    $this->get('/dashboard/purchase-returns')->assertOk()->assertSee('data-desktop-central-page', false)->assertSee('data-central-local', false);
    $this->get('/dashboard/purchase-returns?local=1')->assertOk()->assertDontSee('data-desktop-central-page', false)
        ->assertSee('data-device-local-notice', false);
});
