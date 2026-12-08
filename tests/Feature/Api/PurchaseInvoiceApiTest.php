<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'Purchase tenant', 'is_active' => true]);
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'is_owner' => true, 'is_active' => true]);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Main']);
    $this->product = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'Teapot', 'cost_price' => 4]);
    $this->stock = BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'product_id' => $this->product->id, 'stock_quantity' => 20, 'retail_price' => 10]);
    $this->supplier = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'Supplier', 'type' => 'supplier',
        'is_active' => true, 'opening_balance' => 0, 'current_balance' => 0]);
    $this->payload = ['branch_id' => $this->branch->id, 'supplier_id' => $this->supplier->id,
        'items' => [['product_id' => $this->product->id, 'quantity' => 10, 'bonus' => 2, 'price' => 7]],
        'paid_amount' => 30, 'payment_method' => 'cash', 'notes' => 'App purchase',
        'operation_uuid' => (string) Str::uuid()];
    $this->actingAs($this->user);
});

test('a purchase from the app adds stock, averages cost, pays the supplier and owes the rest', function (): void {
    $response = $this->postJson('/api/pos/purchases', $this->payload)->assertCreated()
        ->assertJsonPath('purchase.reference_number', 'P1')
        ->assertJsonPath('purchase.total', 70)
        ->assertJsonPath('purchase.items.0.bonus', 2)
        ->assertJsonPath('purchase.editable', true);
    $purchaseId = $response->json('purchase.id');
    // 10 bought + 2 bonus come in; 70 spread over 12 received units averages with the 20 at 4.
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(32.0)
        ->and((float) $this->product->fresh()->cost_price)->toBe(round((20 * 4 + 70) / 32, 2))
        ->and((float) Payment::where('purchase_id', $purchaseId)->where('type', 'payment')->sum('amount'))->toBe(30.0)
        ->and((float) $this->supplier->fresh()->current_balance)->toBe(40.0);
    // The offline queue may send it again: the same purchase comes back, nothing is added twice.
    $this->postJson('/api/pos/purchases', $this->payload)->assertCreated()
        ->assertHeader('Idempotency-Replayed', 'true')->assertJsonPath('purchase.id', $purchaseId);
    expect(DB::table('purchases')->count())->toBe(1)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(32.0);
});

test('editing a purchase moves stock and the supplier balance by the difference only', function (): void {
    $purchaseId = $this->postJson('/api/pos/purchases', $this->payload)->assertCreated()->json('purchase.id');
    $edit = array_replace($this->payload, ['purchase_id' => $purchaseId, 'operation_uuid' => (string) Str::uuid(),
        'items' => [['product_id' => $this->product->id, 'quantity' => 4, 'price' => 7]]]);
    $this->postJson('/api/pos/purchases', $edit)->assertOk()->assertJsonPath('purchase.total', 28);
    // 12 received became 4; the 30 already paid stays, so 28 is fully paid and nothing is owed.
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(24.0)
        ->and(DB::table('purchases')->count())->toBe(1)
        ->and((float) $this->supplier->fresh()->current_balance)->toBe(0.0)
        ->and((float) Payment::where('purchase_id', $purchaseId)->sum('amount'))->toBe(30.0);
});

test('purchases are browsed newest first, back and forward and by number', function (): void {
    $first = $this->postJson('/api/pos/purchases', $this->payload)->json('purchase.id');
    $second = $this->postJson('/api/pos/purchases', array_replace($this->payload,
        ['operation_uuid' => (string) Str::uuid(), 'reference_number' => 'SUP-77']))->json('purchase.id');
    $query = '/api/pos/purchases?branch_id='.$this->branch->id;
    $this->getJson($query)->assertOk()->assertJsonPath('purchase.id', $second)
        ->assertJsonPath('purchase.supplier_name', 'Supplier');
    $this->getJson($query.'&before='.$second)->assertOk()->assertJsonPath('purchase.id', $first);
    $this->getJson($query.'&after='.$first)->assertOk()->assertJsonPath('purchase.id', $second);
    $this->getJson($query.'&search=SUP-77')->assertOk()->assertJsonPath('purchase.id', $second);
    $this->getJson($query.'&before='.$first)->assertNotFound();
});

test('a purchase saved offline keeps the time it was made when the device syncs it', function (): void {
    $madeAt = now()->subHours(5)->startOfMinute();
    $purchaseId = $this->postJson('/api/pos/purchases', $this->payload + ['offline_sold_at' => $madeAt->toIso8601String()])
        ->assertCreated()->json('purchase.id');
    expect(DB::table('purchases')->where('id', $purchaseId)->value('created_at'))->toStartWith($madeAt->format('Y-m-d H:i'));
    // An offline copy can never edit a saved invoice.
    $this->postJson('/api/pos/purchases', array_replace($this->payload, ['purchase_id' => $purchaseId,
        'operation_uuid' => (string) Str::uuid(), 'offline_sold_at' => $madeAt->toIso8601String()]))
        ->assertUnprocessable()->assertJsonValidationErrors('purchase_id');
});

test('a supplier number already used is refused instead of being replaced', function (): void {
    $this->postJson('/api/pos/purchases', array_replace($this->payload, ['reference_number' => 'INV-5']))->assertCreated();
    $this->postJson('/api/pos/purchases', array_replace($this->payload,
        ['operation_uuid' => (string) Str::uuid(), 'reference_number' => 'INV-5']))
        ->assertUnprocessable()->assertJsonValidationErrors('reference_number');
    expect(DB::table('purchases')->count())->toBe(1)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(32.0);
});

test('the app lists purchases like the web «استعلام» and deletes one as the web does', function (): void {
    $first = $this->postJson('/api/pos/purchases', $this->payload)->assertCreated()->json('purchase.id');
    $second = $this->postJson('/api/pos/purchases', array_replace($this->payload,
        ['operation_uuid' => (string) Str::uuid(), 'reference_number' => 'SUP-77']))->json('purchase.id');
    $search = '/api/pos/purchases/search?branch_id='.$this->branch->id;
    $this->getJson($search)->assertOk()->assertJsonCount(2, 'purchases')
        ->assertJsonPath('purchases.0.id', $second)->assertJsonPath('purchases.0.supplier_name', 'Supplier')
        ->assertJsonPath('purchases.0.branch_name', 'Main')->assertJsonPath('purchases.0.total', 70);
    $this->getJson($search.'&search=SUP-7')->assertOk()->assertJsonCount(1, 'purchases')
        ->assertJsonPath('purchases.0.id', $second);
    $this->getJson($search.'&search=Suppl')->assertOk()->assertJsonCount(2, 'purchases');
    // Each line carries the branch's stock, as the web table's «المخزون» column.
    $this->getJson('/api/pos/purchases?branch_id='.$this->branch->id)->assertOk()
        ->assertJsonPath('purchase.items.0.stock', 44);

    // 12 units each came in; 40 is owed for each (70 - 30 paid).
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(44.0)
        ->and((float) $this->supplier->fresh()->current_balance)->toBe(80.0);
    $this->deleteJson('/api/pos/purchases/'.$second)->assertOk()
        ->assertJsonPath('message', 'تم حذف فاتورة المشتريات SUP-77 وسحب مخزونها وتعديل رصيد المورد.');
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(32.0)
        ->and((float) $this->supplier->fresh()->current_balance)->toBe(40.0)
        ->and(Payment::where('purchase_id', $second)->count())->toBe(0)
        ->and(DB::table('purchases')->whereNull('deleted_at')->pluck('id')->all())->toBe([$first]);
    $this->deleteJson('/api/pos/purchases/'.$second)->assertUnprocessable();
});

test('deleting a purchase needs the delete permission', function (): void {
    $purchaseId = $this->postJson('/api/pos/purchases', $this->payload)->assertCreated()->json('purchase.id');
    $clerk = User::factory()->create(['tenant_id' => $this->tenant->id, 'is_owner' => false, 'is_active' => true,
        'branch_id' => $this->branch->id]);
    $this->actingAs($clerk)->deleteJson('/api/pos/purchases/'.$purchaseId)->assertForbidden();
    expect(DB::table('purchases')->whereNull('deleted_at')->count())->toBe(1);
});

test('the app prints the same purchase invoice PDF as the web, on A4 or the thermal roll', function (): void {
    $purchaseId = $this->postJson('/api/pos/purchases', $this->payload)->assertCreated()->json('purchase.id');
    $a4 = $this->get('/api/pos/purchases/'.$purchaseId.'/pdf')->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Print-Paper', 'a4');
    expect($a4->streamedContent())->toStartWith('%PDF');
    $thermal = $this->get('/api/pos/purchases/'.$purchaseId.'/pdf?paper=80mm')->assertOk()
        ->assertHeader('X-Print-Paper', '80mm');
    expect($thermal->streamedContent())->toStartWith('%PDF');
});
