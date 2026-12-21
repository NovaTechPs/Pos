<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = Tenant::query()->create(['name' => 'Deletion store']);
    $this->branch = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'Main']);
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true]);
    $this->actingAs($this->user)->withSession(['active_tenant_id' => $this->tenant->id]);
    $this->shift = Shift::query()->create([
        'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'opening_cash' => 0, 'status' => 'open', 'opened_at' => now(), 'opened_by' => $this->user->id,
    ]);
    $this->product = Product::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'Deletion product', 'cost_price' => 4]);
    $this->stock = BranchProduct::query()->create([
        'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'product_id' => $this->product->id,
        'retail_price' => 10, 'stock_quantity' => 5,
    ]);
    $this->pos = Livewire::test('pages::tenant.pos.sales')
        ->call('selectInlineProduct', $this->product->id)->set('paid_amount', 10)->call('checkoutAndPrint');
    $this->order = Order::query()->sole();
});

/**
 * Walk-in cash sales no longer create a standalone receipt, so attach the receipt a
 * customer sale would have to exercise payment deletion and rollback.
 */
function posInvoiceReceipt(object $context): Payment
{
    return Payment::query()->create([
        'tenant_id' => $context->tenant->id, 'branch_id' => $context->branch->id, 'shift_id' => $context->shift->id,
        'created_by' => $context->user->id, 'type' => 'receipt', 'voucher_number' => 'PAY-'.$context->order->invoice_number,
        'amount' => 10, 'payment_method' => 'cash', 'order_id' => $context->order->id, 'payment_date' => now(),
    ]);
}

test('POS soft deletes saved invoice and payment while restoring stock and hiding it from navigation and search', function (): void {
    $payment = posInvoiceReceipt($this);
    $this->pos->call('loadInvoice', $this->order->id)->assertSee('حذف الفاتورة')
        ->call('deleteInvoice')->assertSet('showDeleteReceiptsModal', true)->assertSeeHtml('data-pos-delete-receipts-modal')
        ->call('deleteInvoice', true)->assertSet('errorMessage', null)->assertSet('currentInvoiceId', null)->assertSet('cart', []);
    $this->assertSoftDeleted($this->order);
    $this->assertSoftDeleted($payment);
    expect($this->order->items()->count())->toBe(1)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(5.0)
        ->and(Order::query()->count())->toBe(0);
    $this->pos->call('previousInvoice')->assertSet('currentInvoiceId', null)
        ->set('searchInvoiceQuery', $this->order->invoice_number)->call('searchInvoice')->assertSet('currentInvoiceId', null)
        ->set('currentInvoiceId', $this->order->id)->call('deleteInvoice');
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(5.0);
});

test('POS refuses invoice deletion without permission', function (): void {
    $this->user->update(['is_owner' => false]);
    Livewire::test('pages::tenant.pos.sales')->set('currentInvoiceId', $this->order->id)
        ->call('deleteInvoice')->assertForbidden();
    expect($this->order->fresh()->trashed())->toBeFalse()
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(4.0);
});

test('POS refuses deleting invoices outside the current branch or tenant', function (string $scope): void {
    if ($scope === 'branch') {
        $other = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'Other']);
        $this->order->update(['branch_id' => $other->id]);
    } else {
        $other = Tenant::query()->create(['name' => 'Other tenant']);
        $branch = Branch::query()->create(['tenant_id' => $other->id, 'name' => 'Other tenant branch']);
        $this->order = Order::query()->create([
            'tenant_id' => $other->id, 'branch_id' => $branch->id,
            'invoice_number' => 'OTHER-TENANT-1', 'subtotal' => 10, 'total' => 10,
        ]);
    }
    $this->pos->set('currentInvoiceId', $this->order->id)->call('deleteInvoice')
        ->assertSet('errorMessage', 'اختر فاتورة محفوظة وغير محذوفة أولاً.');
    $this->assertDatabaseHas('orders', ['id' => $this->order->id, 'deleted_at' => null]);
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(4.0);
})->with(['branch', 'tenant']);

test('POS protects closed shifts invoices with returns and local sync invoices from deletion', function (string $condition): void {
    if ($condition === 'closed shift') {
        $this->shift->update(['status' => 'closed']);
    } elseif ($condition === 'linked return') {
        $return = $this->order->replicate(['sync_uuid']);
        $return->fill(['invoice_number' => 'RETURN-1', 'type' => 'return', 'original_order_id' => $this->order->id])->save();
    } else {
        config(['branch-sync.mode' => 'edge']);
    }
    $this->pos->set('currentInvoiceId', $this->order->id)->call('deleteInvoice');
    expect($this->pos->get('errorMessage'))->not->toBeNull();
    $this->assertDatabaseHas('orders', ['id' => $this->order->id, 'deleted_at' => null]);
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(4.0);
})->with(['closed shift', 'linked return', 'edge']);

test('deleting held invoice does not increase stock', function (): void {
    $this->order->update(['status' => 'pending']);
    $this->stock->refresh()->update(['stock_quantity' => 5]);
    $this->pos->set('currentInvoiceId', $this->order->id)->call('deleteInvoice')->assertSet('errorMessage', null);
    $this->assertSoftDeleted($this->order);
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(5.0);
});

test('missing stock rolls back invoice and payment deletion', function (): void {
    posInvoiceReceipt($this);
    BranchProduct::addGlobalScope('missing-stock', fn ($query) => $query->whereKeyNot($this->stock->id));
    $this->beforeApplicationDestroyed(fn () => BranchProduct::clearBootedModels());
    $this->pos->set('currentInvoiceId', $this->order->id)->call('deleteInvoice', true);
    expect($this->pos->get('errorMessage'))->not->toBeNull();
    $this->assertDatabaseHas('orders', ['id' => $this->order->id, 'deleted_at' => null]);
    expect(Payment::query()->where('order_id', $this->order->id)->count())->toBe(1);
});

test('deleted POS invoices are excluded from report revenue and top products', function (): void {
    $this->pos->set('currentInvoiceId', $this->order->id)->call('deleteInvoice');
    $this->getJson('/api/reports/summary?branch_id='.$this->branch->id)
        ->assertSuccessful()->assertJsonPath('summary.total_sales_count', 0)
        ->assertJsonPath('summary.total_sales_revenue', 0)->assertJsonCount(0, 'top_products');
    Livewire::test('pages::tenant.reports.analytics')
        ->assertViewHas('topProducts', fn ($products): bool => $products->isEmpty())
        ->assertViewHas('stats', fn ($stats): bool => (float) $stats['total_units'] === 0.0);
});

test('delete button stays visible disabled on a new invoice and becomes available for a saved invoice', function (): void {
    $component = Livewire::test('pages::tenant.pos.sales')->assertSee('حذف الفاتورة')->assertSee('اختر فاتورة محفوظة');
    $readButton = function (string $html): DOMElement {
        $dom = new DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

        return (new DOMXPath($dom))->query('//*[@data-pos-delete-invoice]')->item(0);
    };
    expect($readButton($component->html())->hasAttribute('disabled'))->toBeTrue();
    $component->call('loadInvoice', $this->order->id);
    expect($readButton($component->html())->hasAttribute('disabled'))->toBeFalse();
    $this->user->update(['is_owner' => false]);
    $restricted = Livewire::test('pages::tenant.pos.sales')->assertSee('بدون صلاحية الحذف');
    expect($readButton($restricted->html())->hasAttribute('disabled'))->toBeTrue();
});

test('toolbar buttons keep one fixed width whether an invoice is open or the till is in return mode', function (): void {
    $classOf = function (string $html, string $xpath): string {
        $dom = new DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

        return (string) (new DOMXPath($dom))->query($xpath)->item(0)?->getAttribute('class');
    };
    $buttons = [
        '//*[@data-pos-delete-invoice]' => 'w-[8.5rem]',
        '//button[@*[name()="wire:click"]="toggleReturnMode"]' => 'w-[8.5rem]',
        '//button[@*[name()="wire:click"]="previousInvoice" and contains(@class, "h-[42px]")]' => 'w-[6.5rem]',
        '//button[@*[name()="wire:click"]="nextInvoice" and contains(@class, "h-[42px]")]' => 'w-[6.5rem]',
    ];
    $component = Livewire::test('pages::tenant.pos.sales');

    foreach ([fn () => null, fn () => $component->call('loadInvoice', $this->order->id), fn () => $component->call('toggleReturnMode')] as $step) {
        $step();
        foreach ($buttons as $xpath => $width) {
            expect($classOf($component->html(), $xpath))->toContain($width)->toContain('shrink-0');
        }
    }
});

test('a deleted POS invoice says it was deleted when opened or searched again', function (): void {
    $number = $this->order->invoice_number;
    $this->pos->call('loadInvoice', $this->order->id)->call('deleteInvoice')
        ->assertSet('errorMessage', null)
        ->assertDispatched('toast', type: 'success', message: 'تم حذف الفاتورة '.$number.'.');

    $this->pos->call('loadInvoice', $this->order->id)
        ->assertSet('currentInvoiceId', null)
        ->assertSet('errorMessage', 'الفاتورة '.$number.' محذوفة ولا يمكن فتحها.');

    $this->pos->set('searchInvoiceQuery', $number)->call('searchInvoice')
        ->assertSet('currentInvoiceId', null)
        ->assertSet('errorMessage', 'الفاتورة '.$number.' محذوفة.');

    $this->pos->call('previousInvoice')->assertSet('currentInvoiceId', null);
});
