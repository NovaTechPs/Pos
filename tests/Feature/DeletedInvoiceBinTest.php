<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Party;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'متجر السلة']);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'الفرع']);
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true]);
    $this->actingAs($this->user)->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->branch->id]);
    $this->product = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'صنف السلة', 'cost_price' => 4]);
    $this->stock = BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'product_id' => $this->product->id, 'stock_quantity' => 50, 'retail_price' => 10, 'wholesale_price' => 10]);
    $this->customer = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'زبون السلة', 'type' => 'customer', 'current_balance' => 0]);
    $this->supplier = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'مورد السلة', 'type' => 'supplier', 'current_balance' => 0]);
});

function deletedSalesInvoice(object $test): Order
{
    Livewire::test('pages::tenant.sales.invoices')
        ->call('selectCustomer', $test->customer->id)
        ->call('selectProduct', $test->product->id)
        ->set('selectedQuantity', 5)
        ->call('commitRowToCart')
        ->call('saveInvoice')
        ->assertSet('errorMessage', null);

    $order = Order::query()->sole();
    Livewire::test('pages::tenant.sales.invoices')->call('loadOrder', $order)->call('deleteInvoice')->assertSet('errorMessage', null);

    return Order::withTrashed()->findOrFail($order->id);
}

test('a deleted sales invoice is restored under its number with a new date', function (): void {
    $deleted = deletedSalesInvoice($this);
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(50.0)
        ->and((float) $this->customer->fresh()->current_balance)->toBe(0.0);

    Livewire::withQueryParams(['restore' => $deleted->id])
        ->test('pages::tenant.sales.invoices')
        ->assertSet('restoringOrderId', $deleted->id)
        ->assertSet('invoiceNumber', $deleted->invoice_number)
        ->assertSet('currentOrderId', null)
        ->set('invoiceDate', '2026-11-01')
        ->call('saveInvoice')
        ->assertSet('errorMessage', null);

    $restored = Order::query()->sole();
    expect($restored->invoice_number)->toBe($deleted->invoice_number)
        ->and($restored->invoice_date->format('Y-m-d'))->toBe('2026-11-01')
        ->and(Order::onlyTrashed()->count())->toBe(0)
        ->and((float) $restored->items()->sum('quantity'))->toBe(5.0)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(45.0)
        ->and((float) $this->customer->fresh()->current_balance)->toBe(50.0);
});

test('a deleted sales invoice is copied to a new invoice and stays in the bin', function (): void {
    $deleted = deletedSalesInvoice($this);

    Livewire::withQueryParams(['copy' => $deleted->id])
        ->test('pages::tenant.sales.invoices')
        ->assertSet('restoringOrderId', null)
        ->assertSet('invoiceDate', now()->format('Y-m-d'))
        ->call('saveInvoice')
        ->assertSet('errorMessage', null);

    $copy = Order::query()->sole();
    expect($copy->id)->not->toBe($deleted->id)
        ->and($copy->invoice_number)->not->toBe($deleted->invoice_number)
        ->and(Order::onlyTrashed()->whereKey($deleted->id)->exists())->toBeTrue()
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(45.0);
});

test('a deleted purchase invoice is restored under its number and can be copied again', function (): void {
    Livewire::test('pages::tenant.purchases.invoices')
        ->set('selectedSupplierId', $this->supplier->id)
        ->call('selectProduct', $this->product->id)
        ->call('commitRowWithValues', '10', '6', '0', '0')
        ->call('saveInvoice')
        ->assertSet('errorMessage', null);
    $purchase = Purchase::query()->sole();
    Livewire::test('pages::tenant.purchases.invoices')->call('loadPurchase', $purchase->id)->call('deleteInvoice')->assertSet('errorMessage', null);
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(50.0);

    Livewire::withQueryParams(['copy' => $purchase->id])
        ->test('pages::tenant.purchases.invoices')
        ->assertSet('restoringPurchaseId', null)
        ->assertCount('cart', 1);

    Livewire::withQueryParams(['restore' => $purchase->id])
        ->test('pages::tenant.purchases.invoices')
        ->assertSet('restoringPurchaseId', $purchase->id)
        ->assertSet('invoiceNumber', $purchase->reference_number)
        ->set('invoiceDate', '2026-10-05')
        ->call('saveInvoice')
        ->assertSet('errorMessage', null);

    $restored = Purchase::query()->sole();
    expect($restored->reference_number)->toBe($purchase->reference_number)
        ->and($restored->invoice_date->format('Y-m-d'))->toBe('2026-10-05')
        ->and(Purchase::onlyTrashed()->count())->toBe(0)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(60.0)
        ->and(abs((float) $this->supplier->fresh()->current_balance))->toBe(60.0);
});

test('a deleted return is restored under its number on both return pages', function (string $kind): void {
    $party = $kind === 'sale' ? $this->customer : $this->supplier;
    if ($kind === 'sale') {
        $invoice = Order::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'customer_id' => $party->id, 'invoice_number' => 'ORIGINAL', 'type' => 'wholesale', 'status' => 'completed', 'subtotal' => 200, 'total' => 200, 'paid_amount' => 0]);
        OrderItem::create(['tenant_id' => $this->tenant->id, 'order_id' => $invoice->id, 'product_id' => $this->product->id, 'quantity' => 20, 'unit_price' => 10, 'total_price' => 200, 'cost_price' => 4, 'total_cost' => 80, 'discount' => 0]);
    } else {
        $purchaseId = DB::table('purchases')->insertGetId(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'supplier_id' => $party->id, 'reference_number' => 'ORIGINAL', 'total' => 200, 'paid_amount' => 0, 'payment_status' => 'unpaid', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('purchase_items')->insert(['purchase_id' => $purchaseId, 'product_id' => $this->product->id, 'quantity' => 20, 'unit_cost' => 10, 'subtotal' => 200, 'created_at' => now(), 'updated_at' => now()]);
    }

    $page = Livewire::test('pages::tenant.returns.index')->set('kind', $kind)->call('selectParty', $party->id)
        ->call('addProduct', $this->product->id)->set('lines.0.quantity', 3)->call('saveReturn')->assertHasNoErrors();
    $id = $page->get('lastSavedReturnId');
    $number = $page->get('lastSavedNumber');
    $page->call('loadReturn', $id)->call('deleteReturn')->assertSet('errorMessage', null);
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(50.0);

    $deletedId = $kind === 'sale' ? $id : (int) DB::table('deleted_purchase_returns')->where('reference_number', $number)->value('id');
    expect($deletedId)->toBeGreaterThan(0);

    Livewire::test('pages::tenant.returns.index')->set('kind', $kind)
        ->call('openDeletedReturn', $deletedId, true)
        ->assertSet('restoringReturnId', $deletedId)
        ->assertSet('invoiceNumber', $number)
        ->assertSet('lines.0.quantity', 3.0)
        ->set('invoiceDate', '2026-11-20')
        ->call('saveReturn')
        ->assertHasNoErrors()
        ->assertSet('errorMessage', null);

    $table = $kind === 'sale' ? 'orders' : 'purchase_returns';
    $column = $kind === 'sale' ? 'invoice_number' : 'reference_number';
    expect(DB::table($table)->where($column, $number)->count())->toBe(1)
        ->and(substr((string) DB::table($table)->where($column, $number)->value('created_at'), 0, 10))->toBe('2026-11-20')
        ->and(Order::onlyTrashed()->count())->toBe(0)
        ->and(DB::table('deleted_purchase_returns')->count())->toBe(0)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe($kind === 'sale' ? 53.0 : 47.0);
})->with(['sale', 'purchase']);

test('a deleted POS invoice is sold again under its number in the open shift', function (): void {
    Shift::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'opening_cash' => 0, 'status' => 'open', 'opened_at' => now(), 'opened_by' => $this->user->id]);
    $pos = Livewire::test('pages::tenant.pos.sales')
        ->call('selectInlineProduct', $this->product->id)->set('paid_amount', 10)->call('checkoutAndPrint');
    $order = Order::query()->sole();
    $pos->call('loadInvoice', $order->id)->call('deleteInvoice', true)->assertSet('errorMessage', null);
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(50.0);

    Livewire::withQueryParams(['restore' => $order->id])
        ->test('pages::tenant.pos.sales')
        ->assertSet('restoringInvoiceId', $order->id)
        ->assertCount('cart', 1)
        ->set('paid_amount', 10)
        ->call('checkoutAndPrint')
        ->assertSet('errorMessage', null);

    $restored = Order::query()->sole();
    expect($restored->invoice_number)->toBe($order->invoice_number)
        ->and(Order::onlyTrashed()->count())->toBe(0)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(49.0);
});

test('the bin lists deleted invoices of every kind with restore and copy links', function (): void {
    $deleted = deletedSalesInvoice($this);
    Livewire::test('pages::tenant.sales.invoices')->assertSeeHtml('data-deleted-invoices-link');

    $this->get(route('tenant.deleted-invoices'))->assertOk()
        ->assertSee('سلة الفواتير المحذوفة')
        ->assertSee($deleted->invoice_number)
        ->assertSee(route('tenant.sale-invoices', ['restore' => $deleted->id]), false)
        ->assertSee(route('tenant.sale-invoices', ['copy' => $deleted->id]), false);

    Livewire::test('pages::tenant.deleted-invoices.index')
        ->set('kind', 'purchase')->assertDontSee($deleted->invoice_number)
        ->set('kind', 'sale')->assertSee($deleted->invoice_number)
        ->set('search', 'no-such-number')->assertSee('لا توجد فواتير محذوفة مطابقة.');
});

test('staff without invoice permissions cannot open the bin', function (): void {
    $staff = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => false, 'type' => 'tenant_user']);

    $this->actingAs($staff)->get(route('tenant.deleted-invoices'))->assertForbidden();
});
