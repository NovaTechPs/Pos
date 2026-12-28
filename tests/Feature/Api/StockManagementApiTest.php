<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Category;
use App\Models\Employee;
use App\Models\EmployeeAdvance;
use App\Models\EmployeePayment;
use App\Models\Party;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\Role;
use App\Models\StockCount;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

function stockProduct(string $name, array $stockByBranch, string $barcode, ?Category $category = null): Product
{
    $product = Product::create(['tenant_id' => test()->tenant->id, 'name' => $name, 'cost_price' => 4, 'category_id' => $category?->id]);
    ProductBarcode::create(['tenant_id' => test()->tenant->id, 'product_id' => $product->id, 'barcode' => $barcode]);
    foreach ($stockByBranch as $branchId => $stock) {
        BranchProduct::create(['tenant_id' => test()->tenant->id, 'branch_id' => $branchId, 'product_id' => $product->id,
            'stock_quantity' => $stock, 'retail_price' => 10, 'alert_quantity' => 3]);
    }

    return $product;
}

function stockIn(Branch $branch, Product $product): float
{
    return (float) BranchProduct::where('branch_id', $branch->id)->where('product_id', $product->id)->value('stock_quantity');
}

function stockStaff(array $permissions): User
{
    $role = Role::create(['tenant_id' => test()->tenant->id, 'name' => 'Staff '.uniqid()]);
    foreach ($permissions as $name) {
        $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['display_name' => $name, 'group' => 'Stock']));
    }

    return User::factory()->create(['tenant_id' => test()->tenant->id, 'branch_id' => test()->main->id,
        'role_id' => $role->id, 'is_owner' => false, 'is_active' => true]);
}

function waitingTransfer(Branch $from, Branch $to, Product $product, float $quantity): StockTransfer
{
    $transfer = StockTransfer::create(['tenant_id' => test()->tenant->id, 'from_branch_id' => $from->id, 'to_branch_id' => $to->id,
        'transfer_number' => 'TR-'.uniqid(), 'status' => 'pending', 'created_by' => test()->owner->id, 'transfer_date' => now()]);
    $transfer->items()->create(['tenant_id' => test()->tenant->id, 'product_id' => $product->id, 'quantity' => $quantity]);

    return $transfer;
}

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'Stock tenant', 'is_active' => true]);
    $this->main = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Main']);
    $this->second = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Second']);
    $this->third = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Third']);
    $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'is_owner' => true, 'is_active' => true]);
    $this->actingAs($this->owner);
});

test('approving a transfer moves the stock once, even when the app sends it again', function (): void {
    $product = stockProduct('سكر', [$this->main->id => 10, $this->second->id => 1], '111');
    $transfer = waitingTransfer($this->main, $this->second, $product, 4);
    $payload = ['branch_id' => $this->main->id, 'operation_uuid' => (string) Str::uuid()];

    $this->postJson("/api/stock/transfers/{$transfer->id}/approve", $payload)->assertOk()->assertJsonPath('transfer.status', 'completed');
    $this->postJson("/api/stock/transfers/{$transfer->id}/approve", $payload)->assertOk()->assertHeader('Idempotency-Replayed', 'true');
    expect(stockIn($this->main, $product))->toBe(6.0)->and(stockIn($this->second, $product))->toBe(5.0)
        ->and($transfer->fresh()->approved_by)->toBe($this->owner->id)
        ->and(StockMovement::where('source_type', 'stock_transfer')->count())->toBe(2);

    // Another approval of the same transfer is refused, with or without a new key.
    $this->postJson("/api/stock/transfers/{$transfer->id}/approve", ['branch_id' => $this->main->id])->assertStatus(422);

    $this->postJson("/api/stock/transfers/{$transfer->id}/cancel", ['branch_id' => $this->second->id])
        ->assertOk()->assertJsonPath('transfer.status', 'cancelled');
    expect(stockIn($this->main, $product))->toBe(10.0)->and(stockIn($this->second, $product))->toBe(1.0);
    $this->postJson("/api/stock/transfers/{$transfer->id}/cancel", ['branch_id' => $this->second->id])->assertStatus(422);
});

test('a transfer that cannot be covered leaves every stock as it was', function (): void {
    $enough = stockProduct('سكر', [$this->main->id => 10, $this->second->id => 0], '111');
    $short = stockProduct('أرز', [$this->main->id => 1, $this->second->id => 0], '222');
    $transfer = waitingTransfer($this->main, $this->second, $enough, 4);
    $transfer->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $short->id, 'quantity' => 2]);

    $this->postJson("/api/stock/transfers/{$transfer->id}/approve", ['branch_id' => $this->main->id, 'operation_uuid' => (string) Str::uuid()])
        ->assertStatus(422)->assertJsonPath('message', 'المخزون غير كافٍ للمنتج أرز. المتوفر في الفرع المصدر: 1، المطلوب: 2.');
    expect(stockIn($this->main, $enough))->toBe(10.0)->and(stockIn($this->second, $enough))->toBe(0.0)
        ->and($transfer->fresh()->status)->toBe('pending');
});

test('a user approves only transfers of the branch they work in, with the permission for it', function (): void {
    $product = stockProduct('سكر', [$this->main->id => 10, $this->second->id => 5, $this->third->id => 5], '111');
    $own = waitingTransfer($this->second, $this->main, $product, 1);
    $foreign = waitingTransfer($this->second, $this->third, $product, 1);

    $this->actingAs(stockStaff(['stock_transfers.view']))
        ->postJson("/api/stock/transfers/{$own->id}/approve", ['branch_id' => $this->main->id])->assertForbidden();
    $keeper = stockStaff(['stock_transfers.view', 'stock_transfers.edit']);
    $this->actingAs($keeper)->postJson("/api/stock/transfers/{$foreign->id}/approve", ['branch_id' => $this->main->id])->assertNotFound();
    $this->actingAs($keeper)->postJson("/api/stock/transfers/{$foreign->id}/approve", ['branch_id' => $this->second->id])->assertNotFound();
    $this->actingAs($keeper)->postJson("/api/stock/transfers/{$own->id}/cancel", ['branch_id' => $this->main->id])->assertForbidden();
    $this->actingAs($keeper)->postJson("/api/stock/transfers/{$own->id}/approve", ['branch_id' => $this->main->id])->assertOk();
});

test('the web page approves and cancels transfers with the same rules', function (): void {
    $product = stockProduct('سكر', [$this->main->id => 10, $this->second->id => 0], '111');
    $transfer = waitingTransfer($this->main, $this->second, $product, 4);
    $this->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->main->id]);

    $page = Livewire::test('pages::tenant.stock-transfers.index')->call('approve', $transfer->id)
        ->assertSet('errorMessage', null)->assertSet('successMessage', 'تم اعتماد التحويل ونقل المخزون بين الفرعين بنجاح.');
    expect(stockIn($this->second, $product))->toBe(4.0);
    $page->call('approve', $transfer->id)
        ->assertSet('errorMessage', 'لا يمكن اعتماد هذا التحويل لأن حالته الحالية ليست بانتظار الاعتماد.');
    $page->call('cancel', $transfer->id);
    expect($transfer->fresh()->status)->toBe('cancelled')->and(stockIn($this->main, $product))->toBe(10.0);
});

test('a count is saved as a draft, edited, then approved', function (): void {
    $sugar = stockProduct('سكر', [$this->main->id => 10], '111');
    $rice = stockProduct('أرز', [$this->main->id => 2], '222');

    $id = $this->postJson('/api/stock/counts', ['branch_id' => $this->main->id, 'notes' => 'رف أول',
        'items' => [['product_id' => $sugar->id, 'counted_quantity' => 7]]])
        ->assertCreated()->assertJsonPath('count.status', 'draft')->assertJsonPath('count.items.0.difference', -3)->json('count.id');
    expect(stockIn($this->main, $sugar))->toBe(10.0);

    $this->putJson("/api/stock/counts/{$id}", ['branch_id' => $this->main->id, 'items' => [
        ['product_id' => $sugar->id, 'counted_quantity' => 8], ['product_id' => $rice->id, 'counted_quantity' => 2.5]]])->assertOk();
    $this->getJson("/api/stock/counts?branch_id={$this->main->id}")->assertOk()->assertJsonPath('counts.data.0.items_count', 2);
    $this->postJson("/api/stock/counts/{$id}/approve", ['branch_id' => $this->main->id])
        ->assertOk()->assertJsonPath('count.status', 'approved')->assertJsonPath('count.items.0.system_quantity', 10)
        ->assertJsonPath('count.items.0.value', -8);
    expect(stockIn($this->main, $sugar))->toBe(8.0)->and(stockIn($this->main, $rice))->toBe(2.5);

    $this->putJson("/api/stock/counts/{$id}", ['branch_id' => $this->main->id, 'items' => []])->assertStatus(422);
    $this->postJson("/api/stock/counts/{$id}/approve", ['branch_id' => $this->main->id])->assertStatus(422);
    $this->deleteJson("/api/stock/counts/{$id}", ['branch_id' => $this->main->id])->assertStatus(422);
    expect(stockIn($this->main, $sugar))->toBe(8.0);
});

test('a count made offline is compared with the stock at counting time and applied once', function (): void {
    $sugar = stockProduct('سكر', [$this->main->id => 10], '111');
    $sell = fn (float $quantity) => BranchProduct::where('product_id', $sugar->id)->sole()->decrement('stock_quantity', $quantity);
    // The ledger keeps the database's own clock, so real seconds must pass around the count.
    sleep(2);
    // On the shelf: 10, less 1 the app sold and had not sent, less 2 missing.
    $payload = ['branch_id' => $this->main->id, 'approve' => true, 'operation_uuid' => (string) Str::uuid(),
        'offline_sold_at' => now()->utc()->toISOString(),
        'items' => [['product_id' => $sugar->id, 'counted_quantity' => 7, 'pending_quantity' => -1]]];
    sleep(2);
    $sell(1); // The app's own sale arrives before the count…
    $sell(3); // …and another till sold 3 after it.

    $first = $this->postJson('/api/stock/counts', $payload)->assertCreated()
        ->assertJsonPath('count.items.0.system_quantity', 9)->assertJsonPath('count.items.0.difference', -2);
    $this->postJson('/api/stock/counts', $payload)->assertCreated()->assertJsonPath('count.id', $first->json('count.id'));
    // 7 were counted and 3 sold since.
    expect(stockIn($this->main, $sugar))->toBe(4.0)->and(StockCount::count())->toBe(1);
});

test('counts refuse unknown products, empty approvals, other branches and users without the permission', function (): void {
    $sugar = stockProduct('سكر', [$this->main->id => 10], '111');
    $otherTenant = Tenant::create(['name' => 'Other', 'is_active' => true]);
    $foreign = Product::withoutGlobalScopes()->create(['tenant_id' => $otherTenant->id, 'name' => 'Foreign']);
    $send = fn (array $items, bool $approve = false) => $this->postJson('/api/stock/counts',
        ['branch_id' => $this->main->id, 'approve' => $approve, 'items' => $items]);

    $send([['product_id' => $foreign->id, 'counted_quantity' => 1]])->assertStatus(422);
    $send([], true)->assertStatus(422);
    expect(StockCount::count())->toBe(0);

    $id = $send([['product_id' => $sugar->id, 'counted_quantity' => 1]])->assertCreated()->json('count.id');
    $this->getJson("/api/stock/counts/{$id}?branch_id={$this->second->id}")->assertNotFound();
    $this->actingAs(stockStaff(['products.view']))->getJson("/api/stock/counts/{$id}?branch_id={$this->main->id}")->assertForbidden();
    $this->actingAs($this->owner)->deleteJson("/api/stock/counts/{$id}", ['branch_id' => $this->main->id])->assertOk();
    expect(StockCount::count())->toBe(0);
});

test('the products list shows the branch stock, filters it and hides the cost without the permission', function (): void {
    $food = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'غذاء']);
    stockProduct('سكر أبيض', [$this->main->id => 10, $this->second->id => 0], '111', $food);
    stockProduct('أرز', [$this->main->id => 2], '222');
    $names = fn (string $query) => collect($this->getJson('/api/products?sort=name&'.$query)->assertOk()->json('products.data'))->pluck('name')->all();
    $main = 'branch_id='.$this->main->id;

    expect($names($main))->toBe(['أرز', 'سكر أبيض'])
        ->and($names($main.'&search=222'))->toBe(['أرز'])
        ->and($names($main.'&search='.urlencode('أبيض')))->toBe(['سكر أبيض'])
        ->and($names($main.'&category_id='.$food->id))->toBe(['سكر أبيض'])
        ->and($names($main.'&stock=low'))->toBe(['أرز'])
        ->and($names('branch_id='.$this->second->id.'&stock=empty'))->toBe(['سكر أبيض']);
    $this->getJson('/api/products?search=111&'.$main)->assertJsonPath('products.data.0.stock_quantity', 10)
        ->assertJsonPath('products.data.0.cost_price', 4)->assertJsonPath('products.data.0.category_name', 'غذاء');

    $this->actingAs(stockStaff(['products.view']))->getJson('/api/products?'.$main)
        ->assertOk()->assertJsonPath('can_view_cost', false)->assertJsonPath('products.data.0.cost_price', null);
});

test('deleting a product needs the permission and removes its barcodes and stock', function (): void {
    $moved = stockProduct('أرز', [$this->main->id => 10], '222');
    $this->deleteJson("/api/products/{$moved->id}")->assertStatus(422)->assertJsonPath('message', 'لا يمكن حذف المنتج لأن له حركات مخزون مسجلة.');
    expect(stockIn($this->main, $moved))->toBe(10.0)->and($moved->barcodes()->count())->toBe(1);

    Storage::fake('public');
    Storage::disk('public')->put('products/sugar.png', 'image');
    $product = stockProduct('سكر', [$this->main->id => 0], '111');
    $product->update(['image' => 'products/sugar.png']);
    $this->actingAs(stockStaff(['products.view', 'products.edit']))->deleteJson("/api/products/{$product->id}")->assertForbidden();
    $this->actingAs($this->owner)->deleteJson("/api/products/{$product->id}")->assertOk();
    $this->assertSoftDeleted('products', ['id' => $product->id]);
    expect(ProductBarcode::where('product_id', $product->id)->count())->toBe(0)->and(BranchProduct::where('product_id', $product->id)->count())->toBe(0);
    Storage::disk('public')->assertMissing('products/sugar.png');
    $this->deleteJson("/api/products/{$product->id}")->assertNotFound();
});

test('a product added twice with one key is saved once, and an edit without a quantity keeps the stock', function (): void {
    $payload = ['branch_id' => $this->main->id, 'operation_uuid' => (string) Str::uuid(), 'barcode' => '555', 'name' => 'زيت',
        'cost_price' => 3, 'retail_price' => 5, 'wholesale_price' => 4, 'stock_quantity' => 6];
    $id = $this->postJson('/api/pos/products', $payload)->assertCreated()->json('product.id');
    $this->postJson('/api/pos/products', $payload)->assertCreated()->assertJsonPath('product.id', $id);
    expect(Product::count())->toBe(1);

    BranchProduct::where('branch_id', $this->main->id)->first()->decrement('stock_quantity', 2);
    $this->putJson("/api/pos/products/{$id}", ['branch_id' => $this->main->id, 'operation_uuid' => (string) Str::uuid(), 'name' => 'زيت زيتون',
        'cost_price' => 3, 'show_in_website' => true, 'barcodes' => ['555'], 'alert_quantity' => 1,
        'branch_prices' => [$this->main->id => ['retail_price' => 7, 'wholesale_price' => 4]]])->assertOk();
    expect(stockIn($this->main, Product::find($id)))->toBe(4.0)->and(Product::find($id)->name)->toBe('زيت زيتون');
});

test('an edit made offline changes only what it names, sent as the app sends it', function (): void {
    $food = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'غذاء']);
    $product = stockProduct('سكر', [$this->main->id => 10, $this->second->id => 5], '111', $food);
    BranchProduct::where('branch_id', $this->main->id)->update(['wholesale_price' => 8, 'min_wholesale_quantity' => 6]);
    $payload = ['_method' => 'PUT', 'changes_only' => true, 'branch_id' => $this->main->id, 'operation_uuid' => (string) Str::uuid(),
        'offline_sold_at' => now()->toISOString(), 'branch_prices' => [$this->main->id => ['retail_price' => 12]]];

    $this->postJson("/api/pos/products/{$product->id}", $payload)->assertOk()->assertJsonPath('product.id', $product->id);
    $this->postJson("/api/pos/products/{$product->id}", $payload)->assertOk()->assertHeader('Idempotency-Replayed', 'true');
    $row = BranchProduct::where('branch_id', $this->main->id)->sole();
    $product->refresh();
    expect((float) $row->retail_price)->toBe(12.0)->and((float) $row->wholesale_price)->toBe(8.0)
        ->and((int) $row->min_wholesale_quantity)->toBe(6)->and((float) $row->stock_quantity)->toBe(10.0)
        ->and((float) $row->alert_quantity)->toBe(3.0)
        ->and($product->name)->toBe('سكر')->and($product->category_id)->toBe($food->id)->and((float) $product->cost_price)->toBe(4.0)
        ->and($product->barcodes()->pluck('barcode')->all())->toBe(['111']);

    $this->postJson("/api/pos/products/{$product->id}", ['_method' => 'PUT', 'changes_only' => true, 'branch_id' => $this->main->id,
        'name' => 'سكر ناعم', 'category_id' => null, 'barcodes' => ['111', '112']])->assertOk();
    $product->refresh();
    expect($product->name)->toBe('سكر ناعم')->and($product->category_id)->toBeNull()->and($product->barcodes()->count())->toBe(2)
        ->and((float) $row->fresh()->retail_price)->toBe(12.0);

    $this->postJson("/api/categories/{$food->id}", ['_method' => 'PUT', 'name' => 'أغذية', 'branch_id' => $this->main->id,
        'operation_uuid' => (string) Str::uuid()])->assertOk()->assertJsonPath('category.name', 'أغذية');
});

test('categories are added, edited and deleted, each name once per store', function (): void {
    $payload = ['branch_id' => $this->main->id, 'operation_uuid' => (string) Str::uuid(), 'name' => ' غذاء ', 'code' => 'F1'];
    $id = $this->postJson('/api/categories', $payload)->assertCreated()->assertJsonPath('category.name', 'غذاء')->json('category.id');
    $this->postJson('/api/categories', $payload)->assertCreated()->assertJsonPath('category.id', $id);
    $this->postJson('/api/categories', ['name' => 'غذاء'])->assertStatus(422)->assertJsonPath('message', 'يوجد تصنيف آخر بهذا الاسم.');
    $this->putJson("/api/categories/{$id}", ['name' => 'غذاء', 'code' => 'F2', 'is_active' => false, 'sort_order' => 2])->assertOk();
    $this->getJson('/api/categories')->assertOk()->assertJsonCount(1, 'categories')
        ->assertJsonPath('categories.0.code', 'F2')->assertJsonPath('categories.0.is_active', false);

    $product = stockProduct('سكر', [$this->main->id => 1], '111', Category::find($id));
    $this->deleteJson("/api/categories/{$id}")->assertStatus(422);
    $product->delete();
    $this->deleteJson("/api/categories/{$id}")->assertOk();

    $foreign = Category::create(['tenant_id' => Tenant::create(['name' => 'Other', 'is_active' => true])->id, 'name' => 'Foreign']);
    $this->putJson("/api/categories/{$foreign->id}", ['name' => 'Mine'])->assertNotFound();
    $this->deleteJson("/api/categories/{$foreign->id}")->assertNotFound();
    $this->actingAs(stockStaff(['categories.view']))->postJson('/api/categories', ['name' => 'جديد'])->assertForbidden();
});

test('suppliers, transfers, employees and paid advances sent twice are saved once', function (): void {
    $product = stockProduct('سكر', [$this->main->id => 10, $this->second->id => 0], '111');
    $twice = function (string $url, array $payload): void {
        $payload += ['branch_id' => $this->main->id, 'operation_uuid' => (string) Str::uuid()];
        $this->postJson($url, $payload)->assertCreated();
        $this->postJson($url, $payload)->assertCreated()->assertHeader('Idempotency-Replayed', 'true');
    };

    $twice('/api/suppliers', ['name' => 'مورد']);
    $twice('/api/stock/transfers', ['from_branch_id' => $this->main->id, 'to_branch_id' => $this->second->id,
        'items' => [['product_id' => $product->id, 'quantity' => 1]]]);
    $twice('/api/employees', ['employee_code' => 'E1', 'first_name' => 'A', 'last_name' => 'B', 'employment_type' => 'full_time',
        'salary_type' => 'monthly', 'basic_salary' => 100, 'hourly_rate' => 0, 'hire_date' => '2026-01-01']);
    $employee = Employee::sole();
    $advance = EmployeeAdvance::create(['employee_id' => $employee->id, 'amount' => 100, 'installment_amount' => 50,
        'start_installment_date' => today(), 'status' => 'active', 'paid_amount' => 0]);
    $twice("/api/employee/advances/{$advance->id}/pay", ['amount' => 40, 'payment_method' => 'cash']);

    expect(Party::where('type', 'supplier')->count())->toBe(1)->and(StockTransfer::count())->toBe(1)
        ->and((int) $employee->branch_id)->toBe($this->main->id)
        ->and(EmployeePayment::count())->toBe(1)->and((float) $advance->fresh()->paid_amount)->toBe(40.0);
});
