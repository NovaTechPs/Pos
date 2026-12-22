<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductOffer;
use App\Models\Role;
use App\Models\StockMovement;
use App\Models\StockVoucher;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Str;

function voucherStock(): float
{
    return (float) BranchProduct::where('branch_id', test()->main->id)->where('product_id', test()->sugar->id)->value('stock_quantity');
}

function offerBody(array $changes = []): array
{
    return $changes + ['branch_id' => test()->main->id, 'product_id' => test()->sugar->id, 'offer_quantity' => 3, 'offer_price' => 25,
        'start_at' => '2026-12-01 00:00', 'end_at' => '2026-12-31 23:59', 'is_active' => true];
}

function voucherBody(string $type, float $quantity, array $changes = []): array
{
    return $changes + ['branch_id' => test()->main->id, 'type' => $type, 'notes' => 'تلف',
        'items' => [['product_id' => test()->sugar->id, 'quantity' => $quantity, 'unit_cost' => 4]]];
}

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'Offers tenant', 'is_active' => true]);
    $this->main = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Main']);
    $this->second = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Second']);
    $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'is_owner' => true, 'is_active' => true]);
    $this->sugar = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'سكر', 'cost_price' => 4]);
    BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->main->id, 'product_id' => $this->sugar->id,
        'stock_quantity' => 10, 'retail_price' => 10]);
    $this->actingAs($this->owner);
});

function limitedStaff(array $permissions): User
{
    $role = Role::create(['tenant_id' => test()->tenant->id, 'name' => 'Staff '.uniqid()]);
    foreach ($permissions as $name) {
        $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['display_name' => $name, 'group' => 'Stock']));
    }

    return User::factory()->create(['tenant_id' => test()->tenant->id, 'branch_id' => test()->main->id,
        'role_id' => $role->id, 'is_owner' => false, 'is_active' => true]);
}

test('an offer is added once, listed with its price, edited without its product and deleted', function (): void {
    $payload = offerBody(['operation_uuid' => (string) Str::uuid()]);
    $id = $this->postJson('/api/offers', $payload)->assertCreated()->assertJsonPath('offer.product.name', 'سكر')->json('offer.id');
    $this->postJson('/api/offers', $payload)->assertCreated()->assertJsonPath('offer.id', $id);
    expect(ProductOffer::count())->toBe(1)->and((float) BranchProduct::sole()->retail_price)->toBe(10.0)
        ->and(ProductOffer::sole()->start_at->format('Y-m-d H:i'))->toBe('2026-12-01 00:00');

    $listed = $this->getJson('/api/offers?branch_id='.$this->main->id)->assertOk()->assertJsonPath('can_edit', true)
        ->assertJsonPath('offers.data.0.retail_price', 10)->json('offers.data.0');
    // The dates come back from the app exactly as the list gave them.
    $this->postJson("/api/offers/{$id}", ['_method' => 'PUT', 'operation_uuid' => (string) Str::uuid(), 'branch_id' => $this->main->id,
        'offer_quantity' => 4, 'offer_price' => 30, 'retail_price' => 12, 'start_at' => $listed['start_at'], 'end_at' => null,
        'is_active' => true])->assertOk()->assertJsonPath('offer.id', $id);
    $offer = ProductOffer::sole();
    expect((float) $offer->offer_quantity)->toBe(4.0)->and($offer->start_at->format('Y-m-d H:i'))->toBe('2026-12-01 00:00')
        ->and($offer->end_at)->toBeNull()->and((float) BranchProduct::sole()->retail_price)->toBe(12.0);

    $this->getJson('/api/offers?branch_id='.$this->second->id)->assertOk()->assertJsonCount(0, 'offers.data');
    $this->deleteJson("/api/offers/{$id}?branch_id=".$this->second->id)->assertNotFound();
    $this->deleteJson("/api/offers/{$id}?branch_id=".$this->main->id)->assertOk();
    expect(ProductOffer::count())->toBe(0);
});

test('overlapping active offers and users who may not set prices are refused', function (): void {
    $this->postJson('/api/offers', offerBody())->assertCreated();
    $this->postJson('/api/offers', offerBody(['start_at' => '2026-12-20', 'end_at' => null]))->assertUnprocessable()->assertJsonValidationErrors('start_at');
    $this->postJson('/api/offers', offerBody(['is_active' => false]))->assertCreated();
    $this->postJson('/api/offers', offerBody(['start_at' => '2027-01-01', 'end_at' => null]))->assertCreated();

    $this->actingAs(limitedStaff(['products.view']));
    $this->getJson('/api/offers?branch_id='.$this->main->id)->assertOk()->assertJsonPath('can_edit', false);
    $this->postJson('/api/offers', offerBody(['start_at' => '2028-01-01', 'end_at' => null]))->assertForbidden();
    $this->deleteJson('/api/offers/'.ProductOffer::first()->id.'?branch_id='.$this->main->id)->assertForbidden();
});

test('a voucher kept offline moves the stock once and keeps its own time', function (): void {
    $madeAt = now()->subHours(5)->startOfSecond();
    $payload = voucherBody('out', 3, ['operation_uuid' => (string) Str::uuid(), 'offline_sold_at' => $madeAt->copy()->utc()->toISOString()]);
    $first = $this->postJson('/api/stock/vouchers', $payload)->assertCreated()->assertJsonPath('voucher.items.0.product.name', 'سكر');
    $this->postJson('/api/stock/vouchers', $payload)->assertCreated()->assertJsonPath('voucher.id', $first->json('voucher.id'));
    expect(voucherStock())->toBe(7.0)->and(StockVoucher::sole()->created_at->equalTo($madeAt))->toBeTrue();

    $this->postJson('/api/stock/vouchers', voucherBody('out', 8))->assertUnprocessable();
    expect(voucherStock())->toBe(7.0)->and(StockVoucher::count())->toBe(1);
});

test('vouchers are listed, edited and deleted with their effect on the stock', function (): void {
    $id = $this->postJson('/api/stock/vouchers', voucherBody('in', 5))->assertCreated()->json('voucher.id');
    $branch = 'branch_id='.$this->main->id;
    $this->getJson("/api/stock/vouchers?{$branch}&type=in&search=سكر")->assertOk()->assertJsonPath('vouchers.data.0.id', $id);
    $this->getJson("/api/stock/vouchers?{$branch}&type=out")->assertOk()->assertJsonCount(0, 'vouchers.data');

    $this->putJson("/api/stock/vouchers/{$id}", voucherBody('in', 2))->assertOk()->assertJsonPath('voucher.id', $id)
        ->assertJsonPath('voucher.items.0.quantity', '2.000')->assertJsonCount(1, 'voucher.items');
    expect(voucherStock())->toBe(12.0);
    $this->deleteJson("/api/stock/vouchers/{$id}?branch_id=".$this->second->id)->assertNotFound();
    $this->deleteJson("/api/stock/vouchers/{$id}?{$branch}")->assertOk();
    expect(voucherStock())->toBe(10.0);

    $this->postJson('/api/stock/vouchers', voucherBody('in', 1, ['items' => [['product_id' => 99999, 'quantity' => 1, 'unit_cost' => 0]]]))->assertUnprocessable();
    $this->actingAs(limitedStaff(['products.view']));
    $this->getJson("/api/stock/vouchers?{$branch}")->assertForbidden();
    $this->postJson('/api/stock/vouchers', voucherBody('in', 1))->assertForbidden();
});

test('movements show each change with its balance, filtered by product, source and day', function (): void {
    $this->postJson('/api/stock/vouchers', voucherBody('out', 3))->assertCreated();
    $url = '/api/stock/movements?branch_id='.$this->main->id;
    $this->getJson($url)->assertOk()->assertJsonCount(2, 'movements.data')
        ->assertJsonPath('movements.data.0.source_type', 'stock_out')->assertJsonPath('movements.data.0.name', 'سكر')
        ->assertJsonPath('movements.data.0.source_reference', StockVoucher::sole()->voucher_number)
        ->assertJsonPath('movements.data.0.quantity_before', 10)->assertJsonPath('movements.data.0.quantity', -3)
        ->assertJsonPath('movements.data.0.quantity_after', 7)
        ->assertJsonPath('movements.data.0.time', StockMovement::latest('id')->first()->created_at->format('Y-m-d H:i'));
    $this->getJson($url.'&source_type=stock_out')->assertJsonCount(1, 'movements.data');
    $this->getJson($url.'&search=رز')->assertJsonCount(0, 'movements.data');
    $this->getJson($url.'&to=2020-01-01')->assertJsonCount(0, 'movements.data');
    $this->getJson('/api/stock/movements?branch_id='.$this->second->id)->assertJsonCount(0, 'movements.data');
    $this->actingAs(limitedStaff(['pos.view']));
    $this->getJson($url)->assertForbidden();
});
