<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function returnsTestUser(Tenant $tenant): User
{
    $role = Role::query()->create(['tenant_id' => $tenant->id, 'name' => 'returns_manager']);
    $permissions = collect(['returns.create', 'returns.view'])->map(fn (string $name): Permission => Permission::query()->create([
        'name' => $name,
        'display_name' => 'Returns',
        'group' => 'Returns',
    ]));
    $role->permissions()->attach($permissions->pluck('id')->all());

    return User::factory()->create(['tenant_id' => $tenant->id, 'role_id' => $role->id, 'type' => 'tenant_user']);
}

test('sales and purchase returns have separate invoice pages', function (): void {
    $tenant = Tenant::query()->create(['name' => 'متجر صفحات المرتجعات']);
    $user = returnsTestUser($tenant);
    $this->actingAs($user)->withSession(['active_tenant_id' => $tenant->id]);

    $this->get(route('tenant.sales-returns'))
        ->assertOk()
        ->assertSee('فاتورة مردود مبيعات')
        ->assertDontSee('return-balance-summary', false)
        ->assertSee('الزبون')
        ->assertSee('الأسعار F2')
        ->assertSee('اختر الزبون أولاً')
        ->assertSee(route('tenant.sales-returns'))
        ->assertSee(route('tenant.purchase-returns'))
        ->assertSee(__('Sales Returns'))
        ->assertSee(__('Purchase Returns'))
        ->assertDontSee('Return type');

    $customer = Party::query()->create(['tenant_id' => $tenant->id, 'name' => 'زبون الملخص', 'type' => 'customer']);
    Livewire::actingAs($user)->test('pages::tenant.returns.index')
        ->call('selectParty', $customer->id)
        ->assertSee('return-balance-summary', false)
        ->assertSee('position: static !important;', false);

    $this->get(route('tenant.purchase-returns'))
        ->assertOk()
        ->assertSee('فاتورة مردود مشتريات')
        ->assertSee('المورد')
        ->assertSee('الأسعار F2')
        ->assertSee('اختر المورد أولاً')
        ->assertDontSee('Return type');
});

test('return pages use the WaslaPOS theme: navy table head, green save, blue actions and visible shortcuts', function (string $kind): void {
    $tenant = Tenant::query()->create(['name' => 'متجر هوية المرتجعات']);
    $user = returnsTestUser($tenant);

    $html = Livewire::actingAs($user)->test('pages::tenant.returns.index')
        ->set('kind', $kind)
        ->assertSeeHtml('bg-wp-bg p-2! sm:p-3!')
        ->assertSeeHtml('<tr data-wp-table-head class="bg-wp-navy text-xs font-bold text-white">')
        ->assertSeeHtml('aria-keyshortcuts="F3" class="wp-btn wp-btn-save px-5"')
        ->assertSeeHtml('aria-keyshortcuts="F6" class="wp-btn wp-btn-secondary"')
        ->assertSeeHtml('aria-keyshortcuts="F7" class="wp-btn wp-btn-secondary"')
        ->assertSeeHtml('<kbd class="wp-kbd">F3</kbd>')
        ->assertSeeHtml('class="wp-btn wp-btn-primary wp-btn-icon size-9"')
        ->assertSeeHtml('class="wp-input pl-3 pr-9 font-bold"')
        ->assertSeeHtml('data-wp-grand-total class="flex shrink-0 flex-col justify-center border-s-[3px] border-(--ui-primary) bg-(--ui-primary-soft)')
        ->assertSeeHtml('data-wp-shortcuts class="mt-2 flex shrink-0 flex-wrap items-center gap-x-4 gap-y-1.5 rounded-lg border border-(--ui-border) bg-(--ui-surface)')
        ->html();

    expect($html)->not->toContain('bg-slate-800')
        ->not->toContain('text-[11px]')
        ->not->toContain('text-[10px]')
        ->not->toContain('<span class="text-xs text-slate-400">(F7)</span>');
})->with(['sale', 'purchase']);

test('a delayed party search update keeps the selected customer enabled for item entry', function (): void {
    $tenant = Tenant::query()->create(['name' => 'متجر اختيار الزبون']);
    $user = returnsTestUser($tenant);
    $customer = Party::query()->create(['tenant_id' => $tenant->id, 'name' => 'زبون الاختبار', 'type' => 'customer']);
    $this->actingAs($user)->withSession(['active_tenant_id' => $tenant->id]);

    Livewire::test('pages::tenant.returns.index')
        ->set('partySearch', $customer->name)
        ->call('selectParty', $customer->id)
        ->set('partySearch', $customer->name)
        ->assertSet('selectedPartyId', $customer->id)
        ->assertSet('selectedPartyName', $customer->name)
        ->assertDontSee('اختر الزبون أولاً لتفعيل إضافة الأصناف.');
});

test('sales return is account-based, uses the customer last sale price, and tracks aggregate return limits', function (string $partyType, float $balance): void {
    $tenant = Tenant::query()->create(['name' => 'متجر مرتجعات المبيعات']);
    $branch = Branch::query()->create(['tenant_id' => $tenant->id, 'name' => 'الفرع']);
    $user = returnsTestUser($tenant);
    $customer = Party::query()->create(['tenant_id' => $tenant->id, 'name' => 'زبون المرتجع', 'type' => $partyType]);
    $product = Product::query()->create(['tenant_id' => $tenant->id, 'name' => 'منتج', 'cost_price' => 5]);
    ProductBarcode::query()->create(['tenant_id' => $tenant->id, 'product_id' => $product->id, 'barcode' => 'RET-SKU-1']);
    $stock = BranchProduct::query()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id,
        'product_id' => $product->id, 'stock_quantity' => 3, 'retail_price' => 15]);
    $olderSale = Order::query()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id,
        'customer_id' => $customer->id, 'customer_name' => $customer->name,
        'invoice_number' => 'SALE-RET-0', 'type' => 'pos', 'status' => 'completed', 'subtotal' => 8,
        'total' => 8, 'total_cost' => 5, 'total_profit' => 3, 'paid_amount' => 8,
        'created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
    OrderItem::query()->create(['tenant_id' => $tenant->id, 'order_id' => $olderSale->id, 'product_id' => $product->id,
        'quantity' => 1, 'unit_price' => 8, 'total_price' => 8, 'cost_price' => 5, 'total_cost' => 5, 'discount' => 0]);
    $sale = Order::query()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id,
        'customer_id' => $customer->id, 'customer_name' => $customer->name,
        'invoice_number' => 'SALE-RET-1', 'type' => 'pos', 'status' => 'completed', 'subtotal' => 20,
        'total' => 20, 'total_cost' => 10, 'total_profit' => 10, 'paid_amount' => 20]);
    OrderItem::query()->create(['tenant_id' => $tenant->id, 'order_id' => $sale->id, 'product_id' => $product->id,
        'quantity' => 2, 'unit_price' => 10, 'total_price' => 20, 'cost_price' => 5, 'total_cost' => 10, 'discount' => 0]);

    $this->withSession(['active_tenant_id' => $tenant->id, 'active_branch_id' => $branch->id]);
    $component = Livewire::actingAs($user)->test('pages::tenant.returns.index')
        ->set('kind', 'sale')->set('selectedPartyId', $customer->id)->set('selectedPartyName', $customer->name)
        ->set('productSearch', 'RET-SKU-1')->call('addFirstProduct')->assertSet('lines.0.price', 10.0)
        ->set('lines.0.quantity', 2)->call('saveReturn')->assertHasNoErrors();

    expect((float) $stock->fresh()->stock_quantity)->toBe(5.0)->and((float) $customer->fresh()->current_balance)->toBe($balance);
    $return = Order::query()->where('type', 'return')->firstOrFail();
    expect((int) $return->customer_id)->toBe($customer->id)
        ->and($return->original_order_id)->toBeNull()
        ->and((float) $return->total)->toBe(-20.0)
        ->and($return->items()->firstOrFail()->original_order_item_id)->toBeNull();

    $component->call('startNewReturn')->call('selectParty', $customer->id)
        ->call('addProduct', $product->id)->set('lines.0.quantity', 2)->call('saveReturn')
        ->assertSee('كمية المرتجع تتجاوز الكمية التي تعامل بها هذا الزبون');
})->with([['customer', -20.0], ['supplier', 20.0]]);

test('purchase return is supplier-based, uses last supplier cost, updates stock and statement', function (): void {
    $tenant = Tenant::query()->create(['name' => 'متجر مرتجعات المشتريات']);
    $branch = Branch::query()->create(['tenant_id' => $tenant->id, 'name' => 'الفرع']);
    $user = returnsTestUser($tenant);
    $user->role->permissions()->attach(Permission::query()->firstOrCreate(['name' => 'suppliers.statement'], ['display_name' => 'suppliers.statement', 'group' => 'suppliers'])->id);
    $supplier = Party::query()->create(['tenant_id' => $tenant->id, 'name' => 'مورد المرتجع', 'type' => 'supplier', 'current_balance' => 30]);
    $product = Product::query()->create(['tenant_id' => $tenant->id, 'name' => 'منتج مشتريات', 'cost_price' => 8]);
    $stock = BranchProduct::query()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id,
        'product_id' => $product->id, 'stock_quantity' => 5, 'retail_price' => 15]);
    $olderPurchaseId = DB::table('purchases')->insertGetId(['tenant_id' => $tenant->id, 'branch_id' => $branch->id,
        'supplier_id' => $supplier->id, 'reference_number' => 'PUR-RET-0', 'total' => 14, 'paid_amount' => 14,
        'payment_status' => 'paid', 'created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
    DB::table('purchase_items')->insert(['purchase_id' => $olderPurchaseId, 'product_id' => $product->id,
        'quantity' => 2, 'unit_cost' => 7, 'subtotal' => 14, 'created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
    $purchaseId = DB::table('purchases')->insertGetId(['tenant_id' => $tenant->id, 'branch_id' => $branch->id,
        'supplier_id' => $supplier->id, 'reference_number' => 'PUR-RET-1', 'total' => 50, 'paid_amount' => 20,
        'payment_status' => 'partial', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('purchase_items')->insert(['purchase_id' => $purchaseId, 'product_id' => $product->id,
        'quantity' => 5, 'unit_cost' => 10, 'subtotal' => 50, 'created_at' => now(), 'updated_at' => now()]);

    $this->withSession(['active_tenant_id' => $tenant->id, 'active_branch_id' => $branch->id]);
    Livewire::actingAs($user)->test('pages::tenant.returns.index')
        ->set('kind', 'purchase')->set('selectedPartyId', $supplier->id)->set('selectedPartyName', $supplier->name)
        ->call('addProduct', $product->id)->assertSet('lines.0.price', 10.0)
        ->set('lines.0.quantity', 2)->call('saveReturn')->assertHasNoErrors()->assertSee('تم تسجيل مردود المشتريات');

    expect((float) $stock->fresh()->stock_quantity)->toBe(3.0)
        ->and((float) $supplier->fresh()->current_balance)->toBe(10.0)
        ->and(DB::table('purchase_returns')->value('purchase_id'))->toBeNull()
        ->and(DB::table('purchase_returns')->value('supplier_id'))->toBe($supplier->id)
        ->and(DB::table('purchase_return_items')->value('purchase_item_id'))->toBeNull()
        ->and((float) DB::table('purchase_returns')->value('total'))->toBe(20.0);

    Livewire::actingAs($user)->test('pages::tenant.customers.index')
        ->call('openStatementModal', $supplier->id)
        ->assertSee('مردود مشتريات #PR1');
});

function editableReturnFixture(string $kind): array
{
    $tenant = Tenant::create(['name' => 'Return invoice store']);
    $branch = Branch::create(['tenant_id' => $tenant->id, 'name' => 'Return branch']);
    $user = returnsTestUser($tenant);
    $party = Party::create(['tenant_id' => $tenant->id, 'name' => 'Return account', 'type' => $kind === 'sale' ? 'customer' : 'supplier', 'current_balance' => 200]);
    $product = Product::create(['tenant_id' => $tenant->id, 'name' => 'Return product', 'product_number' => 'RET-PRODUCT', 'cost_price' => 5]);
    $stock = BranchProduct::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'stock_quantity' => 20, 'retail_price' => 10]);
    if ($kind === 'sale') {
        $invoice = Order::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'customer_id' => $party->id, 'invoice_number' => 'ORIGINAL', 'type' => 'wholesale', 'status' => 'completed', 'subtotal' => 200, 'total' => 200, 'paid_amount' => 0]);
        OrderItem::create(['tenant_id' => $tenant->id, 'order_id' => $invoice->id, 'product_id' => $product->id, 'quantity' => 20, 'unit_price' => 10, 'total_price' => 200, 'cost_price' => 5, 'total_cost' => 100, 'discount' => 0]);
    } else {
        $id = DB::table('purchases')->insertGetId(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'supplier_id' => $party->id, 'reference_number' => 'ORIGINAL', 'total' => 200, 'paid_amount' => 0, 'payment_status' => 'unpaid', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('purchase_items')->insert(['purchase_id' => $id, 'product_id' => $product->id, 'quantity' => 20, 'unit_cost' => 10, 'subtotal' => 200, 'created_at' => now(), 'updated_at' => now()]);
    }
    test()->actingAs($user)->withSession(['active_tenant_id' => $tenant->id, 'active_branch_id' => $branch->id]);
    $component = Livewire::test('pages::tenant.returns.index')->set('kind', $kind)->call('selectParty', $party->id)->call('addProduct', $product->id);

    return compact('tenant', 'branch', 'user', 'party', 'product', 'stock', 'component');
}

test('the return entry row searches like the sales invoice: a number or barcode box and a name box with prices', function (string $kind): void {
    extract(editableReturnFixture($kind));
    ProductBarcode::create(['tenant_id' => $tenant->id, 'product_id' => $product->id, 'barcode' => '6290001112223']);

    $component->call('removeLine', 0)
        ->assertSeeHtml('id="return-product-code"')->assertSeeHtml('id="return-product-search"')
        // The number box picks the product by its exact number, then by barcode (Arabic digits too).
        ->set('productLookup', 'RET-PRODUCT')->call('selectProductByCode')
        ->assertSet('selectedProductId', $product->id)->assertSet('productSearch', $product->name)
        ->call('addSelectedProduct')->call('removeLine', 0)
        ->assertSet('productLookup', '')
        ->set('productLookup', '٦٢٩٠٠٠١١١٢٢٢٣')->call('selectProductByCode')->assertSet('selectedProductId', $product->id)
        ->assertSet('productLookup', 'RET-PRODUCT');
    $component->call('startNewReturn')->call('selectParty', $party->id)
        ->set('productLookup', 'NO-SUCH')->call('selectProductByCode')
        ->assertSet('selectedProductId', null)->assertSet('errorMessage', 'لا يوجد صنف بهذا الرقم أو الباركود في هذا الفرع.');

    // The name results show the price the line would get, under a dark header like the invoice search.
    $component->set('productSearch', 'Return')
        ->assertViewHas('productResults', fn ($results): bool => count($results) === 1 && $results[0]['price'] === 10.0)
        ->assertSeeHtml('<thead data-wp-table-head class="sticky top-0 bg-wp-navy text-xs text-white">')->assertSee('المتاح للإرجاع')->assertSee('10.00');
})->with(['sale', 'purchase']);

test('return pages select products before adding chosen quantities and prices', function (string $kind): void {
    extract(editableReturnFixture($kind));

    $component->call('removeLine', 0)
        ->set('productSearch', 'Return product')
        ->assertViewHas('productResults', fn ($results): bool => count($results) === 1 && $results[0]['id'] === $product->id)
        ->call('selectProduct', $product->id)
        ->assertSet('selectedProductId', $product->id)
        ->assertSet('selectedQuantity', 1.0)
        ->assertSet('lines', [])
        ->set('selectedQuantity', 2.5)
        ->set('selectedPrice', 7.25)
        ->call('addSelectedProduct')
        ->assertSet('lines.0.quantity', 2.5)
        ->assertSet('lines.0.price', 7.25)
        ->assertSet('selectedProductId', null);
})->with(['sale', 'purchase']);

test('return lines stay reachable on desktop while product suggestions are open', function (string $kind): void {
    extract(editableReturnFixture($kind));

    $html = $component->set('productSearch', 'Return')->html();

    expect($html)
        ->toMatch('/data-return-lines-card[^>]*xl:min-h-96 xl:flex-1/')
        ->toMatch('/x-ref="returnLinesScroll" data-return-lines-scroll[^>]*min-h-0 flex-1 overflow-auto/')
        // Like the sales invoice, the suggestions float over the lines under (or above) the name box.
        ->toMatch('/data-return-results[^>]*class="absolute right-12 z-50/')
        ->toContain('x-on:return-product-added.window="$nextTick(() => { scrollLinesToNewest();');
})->with(['sale', 'purchase']);

test('return invoices support payment discount tax editing printing and deletion without duplicate effects', function (string $kind): void {
    extract(editableReturnFixture($kind));
    $component->set('lines.0.quantity', 4)->set('discountType', 'percentage')->set('discountRate', 10)
        ->set('taxPercent', 20)->set('paidAmount', 6)->call('saveReturn', true)->assertHasNoErrors()
        ->assertSet('showPrint', true)->assertSet('printData.total', 36.0)->assertSet('printData.tax', 6.0)
        ->assertSet('printData.paid', 6.0)->assertSet('printData.balance', 170.0);
    // Saving opens a new return; the saved one is reopened to work on it again.
    $id = $component->assertSet('currentReturnId', null)->assertSet('lines', [])->get('lastSavedReturnId');
    $number = $component->get('lastSavedNumber');
    expect((float) $stock->fresh()->stock_quantity)->toBe($kind === 'sale' ? 24.0 : 16.0)
        ->and((float) $party->fresh()->current_balance)->toBe(170.0)
        ->and((float) Payment::query()->sole()->amount)->toBe(6.0);
    $component->call('loadReturn', $id)->call('saveReturn')->assertSet('currentReturnId', $id);
    expect((float) $stock->fresh()->stock_quantity)->toBe($kind === 'sale' ? 24.0 : 16.0);
    $component->call('editLoadedInvoice')->set('lines.0.quantity', 2)->set('paidAmount', 3)->call('saveReturn')
        ->assertHasNoErrors()->assertSet('lastSavedReturnId', $id)->assertSet('lastSavedNumber', $number);
    expect((float) $stock->fresh()->stock_quantity)->toBe($kind === 'sale' ? 22.0 : 18.0)
        ->and((float) $party->fresh()->current_balance)->toBe(185.0)
        ->and((float) Payment::query()->sole()->amount)->toBe(3.0);
    $component->call('startNewReturn')->set('returnSearch', $number)->call('searchReturn')->assertSet('currentReturnId', $id)
        ->call('printCurrentInvoice')->assertSet('printData.total', 18.0)->assertSet('printData.balance', 185.0)
        ->call('deleteReturn')->assertSet('currentReturnId', null);
    expect((float) $stock->fresh()->stock_quantity)->toBe(20.0)
        ->and((float) $party->fresh()->current_balance)->toBe(200.0)
        ->and(Payment::query()->count())->toBe(0);
})->with(['sale', 'purchase']);

test('saving a return again after its reply was lost opens the saved return instead of failing or saving it twice', function (string $kind): void {
    extract(editableReturnFixture($kind));
    $component->set('lines.0.quantity', 2);
    $number = $component->get('invoiceNumber');
    $lines = $component->get('lines');
    $component->call('saveReturn')->assertHasNoErrors();
    $stockAfterSave = (float) $stock->fresh()->stock_quantity;
    $balanceAfterSave = (float) $party->fresh()->current_balance;

    // The browser never got the reply, so it sends the same return again.
    $component->set('invoiceNumber', $number)->set('selectedPartyId', $party->id)->set('lines', $lines)
        ->call('saveReturn')->assertHasNoErrors()
        ->assertSee('هذا المردود محفوظ مسبقاً برقم')->assertSet('lastSavedNumber', $number)->assertSet('lines', []);
    $returns = $kind === 'sale' ? Order::query()->where('type', 'return')->count() : DB::table('purchase_returns')->count();
    expect($returns)->toBe(1)
        ->and((float) $stock->fresh()->stock_quantity)->toBe($stockAfterSave)
        ->and((float) $party->fresh()->current_balance)->toBe($balanceAfterSave);

    if ($kind === 'purchase') {
        return;
    }
    // A number taken by another sales document gets a fresh number instead of an error.
    $component->set('invoiceNumber', 'ORIGINAL')->set('selectedPartyId', $party->id)->set('lines', $lines)
        ->call('saveReturn')->assertHasNoErrors();
    expect($component->get('lastSavedNumber'))->not->toBe('ORIGINAL')->toMatch('/^R\d+-\d+$/');
})->with(['sale', 'purchase']);

test('return validation and failed stock changes leave saved documents and balances intact', function (string $kind): void {
    extract(editableReturnFixture($kind));
    $component->set('lines.0.quantity', 2)->call('saveReturn');
    $component->call('loadReturn', $component->get('lastSavedReturnId'))->call('editLoadedInvoice');
    $component->set('lines.0.quantity', 21)->call('saveReturn')->assertSee('كمية المرتجع تتجاوز');
    expect((float) $party->fresh()->current_balance)->toBe(180.0);
    $component->set('lines.0.quantity', 2)->set('paidAmount', 100)->call('saveReturn')->assertSee('الدفعة أو الخصم أكبر');
    $stock->update(['stock_quantity' => 0]);
    if ($kind === 'sale') {
        $component->call('deleteReturn')->assertSeeHtml('data-return-shortage-dialog');
    } else {
        $component->set('lines.0.quantity', 3)->set('paidAmount', 0)->call('saveReturn')->assertSee('المخزون غير كافٍ');
    }
    expect((float) $party->fresh()->current_balance)->toBe(180.0)
        ->and((float) $stock->fresh()->stock_quantity)->toBe(0.0);
})->with(['sale', 'purchase']);

test('a sales return whose goods left the stock is deleted once the shortage is confirmed', function (): void {
    extract(editableReturnFixture('sale'));
    $component->set('lines.0.quantity', 2)->call('saveReturn');
    $id = $component->get('lastSavedReturnId');
    $stock->update(['stock_quantity' => 0]);

    $component->call('loadReturn', $id)->call('deleteReturn')->assertSet('currentReturnId', $id)
        ->assertSet('returnShortages', fn (array $shortages): bool => $shortages[0]['after'] == -2)
        ->call('deleteShortReturn')->assertSet('errorMessage', null)->assertSet('currentReturnId', null)
        ->assertDontSeeHtml('data-return-shortage-dialog');

    expect(Order::query()->whereKey($id)->exists())->toBeFalse()
        ->and((float) $stock->fresh()->stock_quantity)->toBe(-2.0)
        ->and((float) $party->fresh()->current_balance)->toBe(200.0);
});

test('return search navigation is scoped to tenant and saved values are used for printing', function (string $kind): void {
    extract(editableReturnFixture($kind));
    $component->call('saveReturn');
    $first = $component->get('lastSavedReturnId');
    $component->call('startNewReturn')->call('selectParty', $party->id)->call('addProduct', $product->id)->call('saveReturn');
    $second = $component->get('lastSavedReturnId');
    $component->call('loadReturn', $second)->call('previousInvoice')->assertSet('currentReturnId', $first)->call('nextInvoice')->assertSet('currentReturnId', $second)
        ->call('editLoadedInvoice')->set('lines.0.price', 999)->call('printCurrentInvoice')->assertSet('printData.total', 10.0);
    $other = Tenant::create(['name' => 'Other store']);
    test()->withSession(['active_tenant_id' => $other->id]);
    Livewire::test('pages::tenant.returns.index')->set('kind', $kind)->call('loadReturn', $first)->assertNotFound();
})->with(['sale', 'purchase']);

test('return tax follows the store visibility preference', function (string $kind): void {
    extract(editableReturnFixture($kind));
    TenantSetting::setBool($tenant->id, 'show_tax', false);
    $component->set('taxPercent', 20)->call('saveReturn', true)->assertSet('printData.tax', 0.0)
        ->assertSet('printData.total', 10.0)->assertDontSee('نسبة الضريبة المضمنة');
})->with(['sale', 'purchase']);

test('return PDFs are downloadable and tenant scoped', function (string $kind): void {
    extract(editableReturnFixture($kind));
    $component->set('paidAmount', 3)->call('saveReturn');
    $id = $component->get('lastSavedReturnId');
    $component->call('loadReturn', $id);
    $url = route('tenant.returns.pdf', ['kind' => $kind, 'returnId' => $id]);
    $filename = ($kind === 'sale' ? 'مردود مبيعات' : 'مردود مشتريات').' Return account - '.$component->get('invoiceNumber').'.pdf';
    $response = $this->get($url)->assertOk();
    expect($response->headers->get('content-disposition'))->toStartWith('attachment;')->toContain("filename*=utf-8''".rawurlencode($filename));
    expect($response->streamedContent())->toStartWith('%PDF');
    $component->call('shareInvoicePdf')->assertDispatched('share-return-pdf', filename: $filename);
    $return = DB::table($kind === 'sale' ? 'orders' : 'purchase_returns')->find($id);
    $items = DB::table($kind === 'sale' ? 'order_items as item' : 'purchase_return_items as item')
        ->join('products', 'products.id', '=', 'item.product_id')
        ->where($kind === 'sale' ? 'item.order_id' : 'item.purchase_return_id', $id)
        ->get(['item.*', 'products.name', 'products.product_number']);
    expect(view('pages.tenant.returns.partials.invoice-pdf', ['return' => $return, 'items' => $items, 'party' => $party, 'branchName' => $branch->name, 'kind' => $kind, 'showTax' => true])->render())
        ->toContain('RET-PRODUCT');
    $other = Tenant::create(['name' => 'Other PDF store']);
    $this->withSession(['active_tenant_id' => $other->id])->get($url)->assertNotFound();
})->with(['sale', 'purchase']);

test('damaged sales returns change account balances without adding saleable stock', function (): void {
    extract(editableReturnFixture('sale'));
    $component->set('lines.0.quantity', 3)->set('lines.0.returned_to_stock', false)->call('saveReturn');
    expect((float) $stock->fresh()->stock_quantity)->toBe(20.0)
        ->and((float) $party->fresh()->current_balance)->toBe(170.0);
    $component->call('loadReturn', $component->get('lastSavedReturnId'))->call('editLoadedInvoice')->set('lines.0.returned_to_stock', true)->call('saveReturn');
    expect((float) $stock->fresh()->stock_quantity)->toBe(23.0);
    $component->call('loadReturn', $component->get('lastSavedReturnId'))->call('deleteReturn');
    expect((float) $stock->fresh()->stock_quantity)->toBe(20.0)
        ->and((float) $party->fresh()->current_balance)->toBe(200.0);
});

test('linked return payments cannot be independently changed through vouchers', function (string $kind, string $page, string $save): void {
    extract(editableReturnFixture($kind));
    $component->set('paidAmount', 5)->call('saveReturn');
    $payment = Payment::query()->sole();
    $user->update(['is_owner' => true]);
    Livewire::test('pages::tenant.accounting.'.$page)->call('edit', $payment->id)->assertSet('paymentId', null)
        ->set('paymentId', $payment->id)->set('amount', 999)->call($save)
        ->set('deleteId', $payment->id)->call('delete');
    expect((float) $payment->fresh()->amount)->toBe(5.0)
        ->and((float) $party->fresh()->current_balance)->toBe(195.0);
})->with([['sale', 'payment', 'savePayment'], ['purchase', 'receipts', 'saveReceipt']]);

test('supplier return refunds appear as debit payments in the supplier statement', function (): void {
    extract(editableReturnFixture('purchase'));
    $component->set('paidAmount', 5)->call('saveReturn');
    $instance = Livewire::test('pages::tenant.customers.index')->instance();
    $transactions = (new ReflectionMethod($instance, 'buildStatementTransactions'))->invoke($instance, $party->fresh());
    $payment = $transactions->firstWhere('id', 'payment-'.Payment::query()->sole()->id);
    expect((float) $payment['debit'])->toBe(5.0)->and((float) $payment['credit'])->toBe(0.0);
});

test('return schema migration can be resumed without overwriting existing invoice values', function (): void {
    extract(editableReturnFixture('purchase'));
    $component->set('discountRate', 2)->set('paidAmount', 3)->call('saveReturn');
    $migration = require database_path('migrations/2026_11_06_165932_add_invoice_fields_to_purchase_returns.php');
    $migration->up();
    $return = DB::table('purchase_returns')->first();
    expect((float) $return->subtotal)->toBe(10.0)->and((float) $return->total)->toBe(8.0)
        ->and((float) $return->paid_amount)->toBe(3.0);
});

test('return invoices use the invoice layout with a search window, party balance and entry row', function (string $kind): void {
    ['party' => $party, 'component' => $component] = editableReturnFixture($kind);
    $component->assertSee('data-return-invoice-summary', false)
        ->assertSee('عدد الأصناف')->assertSee('إجمالي الكمية')->assertSee('الخصم الإجمالي')->assertSee('إجمالي المردود')
        ->assertSee('الرصيد الحالي')->assertSee('200.00')->assertSee('اختصارات لوحة المفاتيح')
        ->assertSee('id="return-notes" type="text"', false)->assertSee('xl:grid-cols-5', false)
        ->assertSee('الرقم أو الباركود')->assertSee('اسم الصنف ثم Enter...')
        ->call('saveReturn')->assertHasNoErrors();
    $number = $component->get('lastSavedNumber');

    $component->call('startNewReturn')->assertSet('currentReturnId', null)
        ->call('toggleReturnSearch')->assertSet('showReturnSearch', true)
        ->assertSee($number)->assertSee($party->name)
        ->set('returnSearch', $number)->call('searchReturn')
        ->assertSet('showReturnSearch', false)->assertSet('invoiceNumber', $number)
        ->assertSet('editing', false)->assertSee('محفوظ');
})->with(['sale', 'purchase']);

test('the return search works like the invoice search: by number, account name or phone, with branch and count', function (string $kind): void {
    ['party' => $party, 'component' => $component] = editableReturnFixture($kind);
    $party->update(['phone' => '0599123456']);
    $component->call('saveReturn')->assertHasNoErrors();
    $id = $component->get('lastSavedReturnId');
    $number = $component->get('lastSavedNumber');
    $branchName = DB::table($kind === 'sale' ? 'orders' : 'purchase_returns')->join('branches', 'branches.id', '=', 'branch_id')
        ->where($kind === 'sale' ? 'orders.id' : 'purchase_returns.id', $id)->value('branches.name');

    $component->call('startNewReturn')->call('toggleReturnSearch')
        ->assertSeeHtml('data-return-search')->assertSee('فتح المطابقة الأولى')->assertSee('أحدث 1 مردود (حتى 100 نتيجة)')
        ->assertSee($branchName)
        ->set('returnSearch', 'لا يوجد')->assertSee('لا توجد مردودات مطابقة للبحث.')
        ->set('returnSearch', mb_substr($party->name, 0, 4))->assertSee($number)
        // The phone typed in Arabic digits finds it too, and Enter opens the match.
        ->set('returnSearch', '٠٥٩٩١٢٣')->assertSee($number)
        ->call('searchReturn')->assertSet('currentReturnId', $id)->assertSet('showReturnSearch', false)->assertSet('returnSearch', '');

    $component->call('startNewReturn')->set('returnSearch', 'لا يوجد')->call('searchReturn')
        ->assertSet('currentReturnId', null)->assertSet('errorMessage', $kind === 'sale' ? 'لم يتم العثور على مردود مبيعات مطابق.' : 'لم يتم العثور على مردود مشتريات مطابق.');
})->with(['sale', 'purchase']);

test('returns accept products the party never bought here once the store allows returns without history', function (string $kind, string $partyType, float $price, float $stockAfter, float $wholesalePrice = 0): void {
    $tenant = Tenant::query()->create(['name' => 'متجر منتقل من برنامج قديم']);
    $branch = Branch::query()->create(['tenant_id' => $tenant->id, 'name' => 'الفرع']);
    $user = returnsTestUser($tenant);
    $party = Party::query()->create(['tenant_id' => $tenant->id, 'name' => 'طرف قديم', 'type' => $partyType]);
    $product = Product::query()->create(['tenant_id' => $tenant->id, 'name' => 'صنف قديم', 'cost_price' => 8]);
    $stock = BranchProduct::query()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id,
        'product_id' => $product->id, 'stock_quantity' => 5, 'retail_price' => 15, 'wholesale_price' => $wholesalePrice]);
    $this->withSession(['active_tenant_id' => $tenant->id, 'active_branch_id' => $branch->id]);

    Livewire::actingAs($user)->test('pages::tenant.returns.index')
        ->set('kind', $kind)->call('selectParty', $party->id)->call('addProduct', $product->id)
        ->assertSet('lines', [])->assertSee('لا توجد كمية متاحة للإرجاع لهذا الصنف مع هذا الطرف.');

    TenantSetting::setBool($tenant->id, 'returns_without_history', true);

    Livewire::actingAs($user)->test('pages::tenant.returns.index')
        ->set('kind', $kind)->call('selectParty', $party->id)
        ->set('productSearch', 'صنف قديم')->assertCount('productResults', 1)
        ->call('addProduct', $product->id)->assertSet('lines.0.price', $price)
        ->set('lines.0.quantity', 2)->call('saveReturn')->assertHasNoErrors()->assertSet('errorMessage', null);

    expect((float) $stock->fresh()->stock_quantity)->toBe($stockAfter)
        ->and($kind === 'sale' ? Order::query()->where('type', 'return')->count() : DB::table('purchase_returns')->count())->toBe(1);
})->with([
    'customer at wholesale price' => ['sale', 'customer', 12.0, 7.0, 12.0],
    'customer at retail price without a wholesale price' => ['sale', 'customer', 15.0, 7.0, 0.0],
    'supplier at cost' => ['purchase', 'supplier', 8.0, 3.0, 12.0],
]);

test('the store settings page turns returns without history on', function (): void {
    $tenant = Tenant::query()->create(['name' => 'متجر الإعدادات']);
    Branch::query()->create(['tenant_id' => $tenant->id, 'name' => 'الفرع']);
    $owner = User::factory()->create(['tenant_id' => $tenant->id, 'is_owner' => true]);
    $this->actingAs($owner)->withSession(['active_tenant_id' => $tenant->id]);

    Livewire::test('pages::settings.store')->assertSet('returnsWithoutHistory', false)
        ->set('returnsWithoutHistory', true)->call('save')->assertHasNoErrors();

    expect(TenantSetting::getBool($tenant->id, 'returns_without_history'))->toBeTrue();
});

test('the returns page keeps its product history and price history windows under fixed keys', function (): void {
    $source = (string) file_get_contents(resource_path('views/pages/tenant/returns/⚡index.blade.php'));

    expect($source)->toContain(
        '<livewire:product-history :key="\'returns-product-history-singleton\'" />',
        '<livewire:product-price-history-modal :key="\'returns-price-history-singleton\'" />',
    );

    extract(editableReturnFixture('sale'));
    $component->set('kind', 'purchase')->assertOk()->set('kind', 'sale')->assertOk();
});

test('return line validation errors are in Arabic and name the product and row', function (string $kind): void {
    extract(editableReturnFixture($kind));

    $component->set('lines.0.quantity', '')
        ->call('saveReturn')
        ->assertHasErrors(['lines.0.quantity' => 'required']);

    expect($component->errors()->first('lines.0.quantity'))->toBe('حقل كمية الصنف «Return product» (السطر 1) مطلوب.');
})->with(['sale', 'purchase']);

test('the PDF button saves the return first and then downloads its PDF', function (string $kind): void {
    extract(editableReturnFixture($kind));
    $component->assertSeeHtml('data-save-and-pdf')->assertSee('حفظ وتنزيل PDF')->call('saveAndDownloadPdf');
    $id = $component->get('lastSavedReturnId');
    expect($id)->not->toBeNull();
    $component->assertRedirect(route('tenant.returns.pdf', ['kind' => $kind, 'returnId' => $id]));

    $viewer = Livewire::test('pages::tenant.returns.index')->set('kind', $kind)->call('loadReturn', $id)->assertSee('تنزيل PDF')
        ->call('saveAndDownloadPdf')->assertRedirect(route('tenant.returns.pdf', ['kind' => $kind, 'returnId' => $id]));
    expect($viewer->get('lastSavedReturnId'))->toBeNull();
})->with(['sale', 'purchase']);
