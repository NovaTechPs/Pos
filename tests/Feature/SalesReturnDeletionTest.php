<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\ApiShiftLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'متجر حذف المرتجعات']);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'الفرع']);
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true]);
    $this->actingAs($this->user)->withSession(['active_tenant_id' => $this->tenant->id]);
    $this->product = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'لعبة', 'cost_price' => 4]);
    $this->stock = BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'product_id' => $this->product->id, 'retail_price' => 10, 'stock_quantity' => 5]);
    $this->shift = Shift::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'opened_by' => $this->user->id, 'opened_at' => now(), 'status' => 'open', 'opening_cash' => 100]);
});

function posCashReturn(): Order
{
    Livewire::test('pages::tenant.pos.sales')->call('openCashReturnModal')
        ->call('selectCashReturnProduct', test()->product->id)
        ->set('cashReturnQuantity', 2)->set('cashReturnPrice', 9)
        ->set('cashReturnCondition', 'resellable')->set('cashReturnReason', 'لم يعد يريده')
        ->call('saveCashReturn')->assertHasNoErrors();

    return Order::query()->where('type', 'return')->sole();
}

test('the POS deletes a cash return, taking its goods back out of stock and cancelling its cash refund', function (): void {
    $return = posCashReturn();
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(7.0)
        ->and(ApiShiftLedger::summary($this->shift)['expected_cash'])->toBe(82.0);

    Livewire::test('pages::tenant.pos.sales')->call('loadInvoice', $return->id)
        ->assertSee('حذف المرتجع')
        ->call('deleteInvoice')->assertSet('errorMessage', null)->assertSet('currentInvoiceId', null);

    $this->assertSoftDeleted($return);
    $this->assertSoftDeleted(Payment::withTrashed()->where('order_id', $return->id)->sole());
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(5.0)
        ->and(ApiShiftLedger::summary($this->shift->fresh())['expected_cash'])->toBe(100.0)
        ->and(DB::table('stock_movements')->where('source_id', $return->id)->where('source_type', 'sales_return')->sum('quantity'))->toEqual(0);
});

test('deleting an invoice return gives the customer back the debt it credited and frees the invoice', function (): void {
    $customer = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'زبون آجل', 'type' => 'customer', 'current_balance' => 20]);
    $invoice = Order::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'shift_id' => $this->shift->id,
        'created_by' => $this->user->id, 'customer_id' => $customer->id, 'invoice_number' => 'INV-1', 'type' => 'pos',
        'status' => 'completed', 'subtotal' => 20, 'total' => 20, 'paid_amount' => 0, 'payment_status' => 'unpaid']);
    $invoice->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id,
        'quantity' => 2, 'unit_price' => 10, 'total_price' => 20, 'cost_price' => 4]);

    $this->postJson('/api/orders/returns', [
        'original_order_id' => $invoice->id, 'branch_id' => $this->branch->id, 'subtotal' => 10, 'total_amount' => 10,
        'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'price' => 10]],
    ])->assertCreated();
    $return = Order::query()->where('type', 'return')->sole();
    $balanceAfterReturn = (float) $customer->fresh()->current_balance;
    expect($balanceAfterReturn)->not->toBe(20.0)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(6.0);

    Livewire::test('pages::tenant.pos.sales')->set('currentInvoiceId', $return->id)
        ->call('deleteInvoice')->assertSet('errorMessage', null);

    $this->assertSoftDeleted($return);
    expect((float) $customer->fresh()->current_balance)->toBe(20.0)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(5.0)
        ->and($invoice->returns()->exists())->toBeFalse();
});

test('a return stays when its shift is closed', function (): void {
    $return = posCashReturn();
    $this->shift->update(['status' => 'closed']);

    Livewire::test('pages::tenant.pos.sales')->set('currentInvoiceId', $return->id)->call('deleteInvoice')
        ->assertSet('errorMessage', 'لا يمكن حذف مرتجع من شفت مغلق.');

    $this->assertDatabaseHas('orders', ['id' => $return->id, 'deleted_at' => null]);
    expect(Payment::query()->where('order_id', $return->id)->count())->toBe(1);
});

test('the POS asks before deleting a return whose goods are no longer in stock, then deletes it below zero', function (): void {
    $return = posCashReturn();
    $this->stock->update(['stock_quantity' => 1]);

    $pos = Livewire::test('pages::tenant.pos.sales')->call('loadInvoice', $return->id)
        ->assertDontSeeHtml('data-return-shortage-dialog')
        ->call('deleteInvoice')->assertSet('errorMessage', null)
        ->assertSeeHtml('data-return-shortage-dialog')
        ->assertSet('returnShortages', fn (array $shortages): bool => $shortages == [
            ['product_id' => $this->product->id, 'name' => 'لعبة', 'stock' => 1, 'returned' => 2, 'after' => -1],
        ]);
    $this->assertNotSoftDeleted($return);
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(1.0)
        ->and(Payment::query()->where('order_id', $return->id)->count())->toBe(1);

    $pos->call('cancelShortReturnDeletion')->assertDontSeeHtml('data-return-shortage-dialog')
        ->call('deleteShortReturn');
    $this->assertNotSoftDeleted($return);

    $pos->call('deleteInvoice')->call('deleteShortReturn')->assertSet('errorMessage', null)
        ->assertSet('currentInvoiceId', null)->assertDontSeeHtml('data-return-shortage-dialog');
    $this->assertSoftDeleted($return);
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(-1.0)
        ->and(Payment::query()->where('order_id', $return->id)->count())->toBe(0);
});

test('the POS asks again when more was sold while the shortage was being confirmed', function (): void {
    $return = posCashReturn();
    $this->stock->update(['stock_quantity' => 1]);
    $pos = Livewire::test('pages::tenant.pos.sales')->call('loadInvoice', $return->id)->call('deleteInvoice');
    $this->stock->update(['stock_quantity' => 0]);

    $pos->call('deleteShortReturn')->assertSet('returnShortages', fn (array $shortages): bool => $shortages[0]['after'] == -2);
    $this->assertNotSoftDeleted($return);

    $pos->call('deleteShortReturn');
    $this->assertSoftDeleted($return);
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(-2.0);
});

test('a store that allows negative stock deletes the return without the extra question', function (): void {
    TenantSetting::setBool($this->tenant->id, 'allow_negative_stock', true);
    $return = posCashReturn();
    $this->stock->update(['stock_quantity' => 1]);

    Livewire::test('pages::tenant.pos.sales')->call('loadInvoice', $return->id)->call('deleteInvoice')
        ->assertSet('returnShortages', []);
    $this->assertSoftDeleted($return);
});

test('the sales returns page shows a delete button for an opened return', function (): void {
    $customer = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'زبون', 'type' => 'customer']);
    $return = Order::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'created_by' => $this->user->id,
        'customer_id' => $customer->id, 'invoice_number' => 'RET-1', 'type' => 'return', 'source' => 'web', 'status' => 'completed',
        'subtotal' => -10, 'total' => -10, 'paid_amount' => 0]);

    Livewire::test('pages::tenant.returns.index')->assertDontSeeHtml('data-delete-return')
        ->call('loadReturn', $return->id)->assertSeeHtml('data-delete-return');
});

test('a deleted POS cash return is listed in the bin and restored there exactly as it was', function (): void {
    $return = posCashReturn();
    Livewire::test('pages::tenant.pos.sales')->set('currentInvoiceId', $return->id)->call('deleteInvoice');

    Livewire::test('pages::tenant.deleted-invoices.index')->set('kind', 'pos_return')
        ->assertSee($return->invoice_number)->assertSee('مرتجع نقطة بيع')->assertSeeHtml('data-restore-return')
        ->assertSeeHtml(e(route('tenant.pos', ['copy_return' => $return->id])))
        ->call('restoreReturn', $return->id)->assertSet('errorMessage', null)
        ->assertSee('تم استرجاع المرتجع '.$return->invoice_number)
        ->assertDontSeeHtml('data-restore-return');

    expect($return->fresh()->trashed())->toBeFalse()
        ->and($return->fresh()->invoice_number)->toBe($return->invoice_number)
        ->and(Payment::query()->where('order_id', $return->id)->count())->toBe(1)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(7.0)
        ->and(ApiShiftLedger::summary($this->shift->fresh())['expected_cash'])->toBe(82.0);
    Livewire::test('pages::tenant.deleted-invoices.index')->call('restoreReturn', $return->id)
        ->assertSet('errorMessage', 'المرتجع المحذوف غير موجود أو ليس ضمن نطاقك.');
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(7.0);
});

test('a restored invoice return credits the customer again, unless the invoice was returned again since', function (bool $returnedAgain): void {
    $customer = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'زبون آجل', 'type' => 'customer', 'current_balance' => 20]);
    $invoice = Order::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'shift_id' => $this->shift->id,
        'created_by' => $this->user->id, 'customer_id' => $customer->id, 'invoice_number' => 'INV-1', 'type' => 'pos',
        'status' => 'completed', 'subtotal' => 20, 'total' => 20, 'paid_amount' => 0, 'payment_status' => 'unpaid']);
    $invoice->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id,
        'quantity' => 2, 'unit_price' => 10, 'total_price' => 20, 'cost_price' => 4]);
    $returnTwo = fn () => $this->postJson('/api/orders/returns', [
        'original_order_id' => $invoice->id, 'branch_id' => $this->branch->id, 'subtotal' => 20, 'total_amount' => 20,
        'items' => [['product_id' => $this->product->id, 'quantity' => 2, 'price' => 10]],
    ])->assertCreated();
    $returnTwo();
    $return = Order::query()->where('type', 'return')->sole();
    $balanceAfterReturn = (float) $customer->fresh()->current_balance;
    Livewire::test('pages::tenant.pos.sales')->set('currentInvoiceId', $return->id)->call('deleteInvoice')->assertSet('errorMessage', null);
    if ($returnedAgain) {
        $returnTwo();
    }

    Livewire::test('pages::tenant.deleted-invoices.index')->call('restoreReturn', $return->id)
        ->assertSet('errorMessage', $returnedAgain ? 'أصناف هذا المرتجع أُرجعت من الفاتورة بمرتجع آخر بعد حذفه، لذا لا يمكن استرجاعه.' : null);

    expect($return->fresh()->trashed())->toBe($returnedAgain);
    if (! $returnedAgain) {
        expect((float) $customer->fresh()->current_balance)->toBe($balanceAfterReturn)
            ->and((float) $this->stock->fresh()->stock_quantity)->toBe(7.0);
    }
})->with(['restored' => false, 'returned again' => true]);

test('a deleted return of a closed shift stays in the bin', function (): void {
    $return = posCashReturn();
    Livewire::test('pages::tenant.pos.sales')->set('currentInvoiceId', $return->id)->call('deleteInvoice');
    $this->shift->update(['status' => 'closed']);

    Livewire::test('pages::tenant.deleted-invoices.index')->call('restoreReturn', $return->id)
        ->assertSet('errorMessage', 'لا يمكن استرجاع مرتجع من شفت مغلق، لأن ذلك يغيّر صندوق الشفت بعد إغلاقه.');
    expect($return->fresh()->trashed())->toBeTrue()
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(5.0);
});

test('a deleted POS return is copied into the POS cart as a new return and stays in the bin', function (bool $withCustomer): void {
    $customer = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'زبون المرتجع', 'type' => 'customer', 'current_balance' => 0]);
    $pos = Livewire::test('pages::tenant.pos.sales')->call('toggleReturnMode');
    if ($withCustomer) {
        $pos->call('selectCustomer', $customer->id);
    }
    $pos->call('selectInlineProduct', $this->product->id);
    $key = array_key_first($pos->get('cart'));
    $pos->call('updateCartField', $key, 'quantity', 2)->set('paid_amount', $withCustomer ? 5 : 20)
        ->call('checkout')->assertHasNoErrors();
    $deleted = Order::query()->where('type', 'return')->sole();
    Livewire::test('pages::tenant.pos.sales')->set('currentInvoiceId', $deleted->id)->call('deleteInvoice')->assertSet('errorMessage', null);

    $copy = Livewire::withQueryParams(['copy_return' => $deleted->id])->test('pages::tenant.pos.sales')
        ->assertSet('isReturnMode', true)->assertSet('currentInvoiceId', null)
        ->assertSet('selectedCustomerId', $withCustomer ? $customer->id : null)
        ->assertSet('successMessage', 'تم نسخ المرتجع المحذوف '.$deleted->invoice_number.' إلى مرتجع جديد. راجعه ثم احفظه.');
    expect(collect($copy->get('cart'))->map(fn (array $line): array => [$line['id'], (float) $line['quantity'], (float) $line['price']])->values()->all())
        ->toBe([[$this->product->id, -2.0, 10.0]])
        ->and((float) $copy->get('paid_amount'))->toBe(abs((float) $deleted->paid_amount));

    $copy->call('checkout')->assertHasNoErrors();
    $saved = Order::query()->where('type', 'return')->sole();
    expect($saved->id)->not->toBe($deleted->id)
        ->and($saved->invoice_number)->not->toBe($deleted->invoice_number)
        ->and((float) $saved->total)->toBe((float) $deleted->total)
        ->and((float) $saved->paid_amount)->toBe((float) $deleted->paid_amount)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(7.0)
        ->and(Order::onlyTrashed()->whereKey($deleted->id)->exists())->toBeTrue();
})->with(['cash' => false, 'customer' => true]);
