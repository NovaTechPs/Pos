<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\BranchSyncDevice;
use App\Models\BranchSyncOperation;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use App\Services\DeviceRecords;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->tenant = Tenant::query()->create(['name' => 'متجر المشتريات أوفلاين', 'is_active' => true]);
    $this->branch = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'الفرع']);
    $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true]);
    $this->actingAs($this->owner)->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->branch->id]);
    $this->supplier = Party::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'مورد', 'type' => 'supplier', 'is_active' => true]);
    $this->product = Product::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'صنف', 'cost_price' => 3]);
    $this->stock = BranchProduct::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'product_id' => $this->product->id, 'stock_quantity' => 5, 'retail_price' => 6]);
});

/** Buys 12 units at 3 with 2 free, 6 off the invoice and 10 paid: a 30 invoice that leaves 20 owed and adds 14 units. */
function buyOnPurchasesPage(Party $supplier, Product $product): Testable
{
    $page = Livewire::test('pages::tenant.purchases.invoices')->call('selectSupplier', $supplier->id)
        ->call('selectProduct', $product->id)->set('selectedQuantity', 12)->set('selectedPurchasePrice', 3)->call('commitRowToCart');

    return $page->call('updateItemBonus', array_key_first($page->get('cart')), 2)
        ->call('setInvoiceDiscount', 6)->set('paidAmount', 10)
        ->call('saveInvoice')->assertSet('errorMessage', null);
}

function uploadPurchase(BranchSyncOperation $operation, Branch $branch): TestResponse
{
    $token = 'device-token-'.Str::random(8);
    BranchSyncDevice::query()->create(['device_uuid' => (string) Str::uuid(), 'tenant_id' => $branch->tenant_id,
        'branch_id' => $branch->id, 'name' => 'جهاز', 'token_hash' => hash('sha256', $token)]);
    config(['app.desktop' => false, 'branch-sync.mode' => 'central']);

    return test()->withToken($token)->postJson('/api/branch-sync/operations', ['operations' => [[
        'operation_uuid' => $operation->operation_uuid, 'operation_type' => $operation->operation_type, 'payload' => $operation->payload,
    ]]]);
}

/**
 * Sets the device's own copy aside, as if it were another invoice, so the same database stands for the central
 * server receiving it. Stock movements cannot be deleted, so the copy stays under another identifier.
 */
function setDeviceCopyAside(): void
{
    DB::table('purchases')->pluck('id')->each(fn (int $id) => DB::table('purchases')->where('id', $id)
        ->update(['sync_uuid' => (string) Str::uuid(), 'reference_number' => 'DEVICE-COPY-'.$id]));
}

/**
 * What one purchase invoice did: its amounts, payments, lines, and how it moved stock and the supplier's balance.
 *
 * @return array<string, mixed>
 */
function purchaseEffects(int $purchaseId, float $balanceBefore, Party $supplier): array
{
    $purchase = DB::table('purchases')->find($purchaseId);

    return [
        'total' => (float) $purchase->total,
        'paid' => (float) $purchase->paid_amount,
        'payments' => Payment::query()->where('purchase_id', $purchaseId)->pluck('amount')->map(fn ($amount): float => (float) $amount)->all(),
        'lines' => DB::table('purchase_items')->where('purchase_id', $purchaseId)->get()->map(fn (object $line): array => [
            'quantity' => (float) $line->quantity, 'bonus' => (float) $line->bonus_quantity,
            'unit_cost' => (float) $line->unit_cost, 'subtotal' => (float) $line->subtotal,
        ])->all(),
        'stock_in' => (float) DB::table('stock_movements')->where('source_type', 'purchase')->where('source_id', $purchaseId)->sum('quantity'),
        'balance_change' => round((float) $supplier->fresh()->current_balance - $balanceBefore, 2),
    ];
}

test('a device saves a new purchase invoice locally with its own number and queues it', function (): void {
    config(['app.desktop' => true, 'branch-sync.mode' => 'edge']);
    buyOnPurchasesPage($this->supplier, $this->product);

    $purchase = DB::table('purchases')->sole();
    $code = app(DeviceRecords::class)->code($this->tenant->id);
    expect($purchase->reference_number)->toBe('P'.$code.'-1')
        ->and($purchase->sync_uuid)->not->toBeNull()
        ->and(purchaseEffects((int) $purchase->id, 0, $this->supplier))
        ->toMatchArray(['stock_in' => 14.0, 'total' => 30.0, 'paid' => 10.0, 'payments' => [10.0], 'balance_change' => 20.0])
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(19.0);

    $operation = BranchSyncOperation::query()->sole();
    expect($operation->operation_type)->toBe('purchase.created')
        ->and($operation->payload['purchase'])->toMatchArray([
            'sync_uuid' => $purchase->sync_uuid, 'reference_number' => 'P'.$code.'-1', 'supplier_id' => $this->supplier->id,
            'total' => 30.0, 'discount' => 6.0, 'discount_type' => 'fixed', 'paid_amount' => 10.0, 'created_by' => $this->owner->id,
        ])
        ->and($operation->payload['purchase']['items'])->toEqual([['product_id' => $this->product->id, 'quantity' => 12, 'bonus' => 2,
            'price' => 3, 'total' => 36, 'expiry_date' => null]])
        ->and(DeviceRecords::describe($operation))->toBe(['type' => 'فاتورة مشتريات', 'title' => 'P'.$code.'-1 · مورد', 'amount' => 30.0]);

    // The next one follows the device's own sequence.
    buyOnPurchasesPage($this->supplier, $this->product);
    expect(DB::table('purchases')->orderBy('id')->pluck('reference_number')->all())->toBe(['P'.$code.'-1', 'P'.$code.'-2']);
});

test('the central server saves an uploaded purchase once, exactly as the purchases page does', function (): void {
    buyOnPurchasesPage($this->supplier, $this->product);
    $onTheWebsite = purchaseEffects((int) DB::table('purchases')->max('id'), 0, $this->supplier);

    config(['app.desktop' => true, 'branch-sync.mode' => 'edge']);
    $balance = (float) $this->supplier->fresh()->current_balance;
    buyOnPurchasesPage($this->supplier, $this->product);
    $onTheDevice = purchaseEffects((int) DB::table('purchases')->max('id'), $balance, $this->supplier);
    $operation = BranchSyncOperation::query()->sole();
    $payload = $operation->payload;
    $payload['purchase']['items'][0]['expiry_date'] = '2027-06-30';
    $operation->forceFill(['payload' => $payload])->save();
    setDeviceCopyAside();

    $balance = (float) $this->supplier->fresh()->current_balance;
    uploadPurchase($operation, $this->branch)->assertOk()->assertJsonPath("accepted.{$operation->operation_uuid}", 'synced');
    uploadPurchase($operation, $this->branch)->assertOk()->assertJsonPath("accepted.{$operation->operation_uuid}", 'synced');
    $again = $operation->replicate(['result', 'status']);
    $again->operation_uuid = (string) Str::uuid();
    uploadPurchase($again, $this->branch)->assertOk()->assertJsonPath("accepted.{$again->operation_uuid}", 'synced');

    $central = DB::table('purchases')->where('sync_uuid', $payload['purchase']['sync_uuid'])->sole();
    expect(DB::table('purchases')->count())->toBe(3)
        ->and(purchaseEffects((int) $central->id, $balance, $this->supplier))->toBe($onTheWebsite)->toBe($onTheDevice)
        ->and($central->reference_number)->toBe($payload['purchase']['reference_number'])
        ->and((int) $central->created_by)->toBe($this->owner->id)
        ->and(DB::table('purchase_items')->where('purchase_id', $central->id)->value('expiry_date'))->toStartWith('2027-06-30')
        ->and($operation->fresh()->result)->toBe(['purchase_id' => (int) $central->id]);
});

test('the central server refuses an uploaded purchase it cannot save, and changes nothing', function (string $problem): void {
    config(['app.desktop' => true, 'branch-sync.mode' => 'edge']);
    buyOnPurchasesPage($this->supplier, $this->product);
    $operation = BranchSyncOperation::query()->sole();
    setDeviceCopyAside();
    $payload = $operation->payload;
    match ($problem) {
        'supplier not uploaded' => $payload['purchase']['supplier_id'] = DeviceRecords::FIRST_LOCAL_ID + 9,
        'supplier inactive' => Party::query()->whereKey($this->supplier->id)->update(['is_active' => false]),
        'unknown product' => $payload['purchase']['items'][0]['product_id'] = 999999,
        'typed number taken' => [$payload['purchase']['reference_number'] = 'INV-77', DB::table('purchases')->insert([
            'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'supplier_id' => $this->supplier->id,
            'reference_number' => 'INV-77', 'total' => 1, 'created_at' => now(), 'updated_at' => now()])],
        'unknown employee' => $payload['purchase']['created_by'] = 999999,
    };
    $operation->forceFill(['payload' => $payload])->save();
    $purchases = DB::table('purchases')->count();
    [$payments, $stock, $balance] = [Payment::query()->count(), (float) $this->stock->fresh()->stock_quantity, (float) $this->supplier->fresh()->current_balance];

    $response = uploadPurchase($operation, $this->branch)->assertOk()->assertJsonPath("accepted.{$operation->operation_uuid}", 'conflict');

    expect(DB::table('purchases')->count())->toBe($purchases)
        ->and(Payment::query()->count())->toBe($payments)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe($stock)
        ->and((float) $this->supplier->fresh()->current_balance)->toBe($balance)
        ->and($response->json("messages.{$operation->operation_uuid}"))->not->toBe('');
})->with(['supplier not uploaded', 'supplier inactive', 'unknown product', 'typed number taken', 'unknown employee']);

test('a device does not change saved purchases, settle them or change selling prices', function (): void {
    config(['app.desktop' => true, 'branch-sync.mode' => 'edge']);
    buyOnPurchasesPage($this->supplier, $this->product);
    $purchaseId = (int) DB::table('purchases')->value('id');

    Livewire::test('pages::tenant.purchases.invoices')->call('loadPurchase', $purchaseId)->call('editLoadedInvoice')
        ->assertSet('invoiceEditMode', false)->assertSet('errorMessage', 'عدّل فاتورة المشتريات من النظام المركزي بعد ترحيلها، مثل فواتير البيع.');
    Livewire::test('pages::tenant.purchases.invoices')->call('loadPurchase', $purchaseId)->call('deleteInvoice')
        ->assertSet('errorMessage', 'احذف فاتورة المشتريات من النظام المركزي بعد ترحيلها، مثل فواتير البيع.');
    Livewire::test('pages::tenant.purchases.invoices')->call('openDeletedInvoice', $purchaseId, true)
        ->assertSet('errorMessage', 'استرجاع فواتير المشتريات المحذوفة ونسخها من النظام المركزي.');
    $page = Livewire::test('pages::tenant.purchases.invoices')->call('selectSupplier', $this->supplier->id)
        ->call('selectProduct', $this->product->id)->set('selectedQuantity', 1)->set('selectedPurchasePrice', 9)->call('commitRowToCart')
        ->assertSet('showPriceUpdateModal', false)
        ->call('saveInvoice', false, true)
        ->assertSet('errorMessage', 'على هذا الجهاز اكتب المبلغ المدفوع في الفاتورة نفسها، أو سجّل سند الصرف من صفحة سندات الصرف.');

    expect(DB::table('purchases')->count())->toBe(1)
        ->and(BranchSyncOperation::query()->count())->toBe(1)
        ->and((float) $this->stock->fresh()->retail_price)->toBe(6.0);
});

test('the purchases page opens on the device when it works offline', function (): void {
    config(['app.desktop' => true, 'branch-sync.mode' => 'edge']);

    $this->get('/dashboard/purchase-invoices')->assertOk()->assertSee('data-desktop-central-page', false)
        ->assertSee('data-central-local', false);
    $this->get('/dashboard/purchase-invoices?local=1')->assertOk()->assertDontSee('data-desktop-central-page', false)
        ->assertSee('data-device-local-notice', false);
});
