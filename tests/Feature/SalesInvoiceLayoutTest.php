<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Order;
use App\Models\Party;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'متجر الاختبار']);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'الفرع']);
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true]);
    $this->actingAs($this->user)->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->branch->id]);
    $this->product = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'الصنف', 'cost_price' => 2]);
    BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'product_id' => $this->product->id, 'stock_quantity' => 50, 'retail_price' => 10, 'wholesale_price' => 10]);
});

test('existing wholesale sales are searchable and editable in sales invoices', function (): void {
    $customer = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'Wholesale customer', 'type' => 'customer']);
    $order = Order::create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'created_by' => $this->user->id,
        'customer_id' => $customer->id,
        'invoice_number' => 'WHOLESALE-EXISTING-1',
        'type' => 'wholesale',
        'sale_kind' => 'wholesale',
        'status' => 'completed',
        'subtotal' => 10,
        'total' => 10,
        'paid_amount' => 0,
        'payment_status' => 'unpaid',
    ]);

    Livewire::test('pages::tenant.sales.invoices')
        ->set('showInvoiceSearch', true)
        ->assertSee($order->invoice_number)
        ->set('searchInvoiceQuery', $order->invoice_number)
        ->call('searchInvoice')
        ->assertSet('currentOrderId', $order->id)
        ->assertSet('selectedCustomerId', $customer->id)
        ->call('editLoadedInvoice')
        ->assertSet('invoiceEditMode', true);
});

test('the entry row discount is applied to the added sales line and then reset', function (): void {
    $component = Livewire::test('pages::tenant.sales.invoices')
        ->call('selectProduct', $this->product->id)
        ->set('selectedQuantity', 3)
        ->set('selectedDiscount', 4.5)
        ->call('commitRowToCart')
        ->assertSet('selectedDiscount', 0.0);

    $key = array_key_first($component->get('cart'));

    $component->assertSet("cart.$key.discount", 4.5)
        ->assertSee('25.50')
        ->assertDontSee('السعر بعد الخصم');
});

test('the entry row discount cannot exceed the line value or be negative', function (): void {
    $component = Livewire::test('pages::tenant.sales.invoices')
        ->call('selectProduct', $this->product->id)
        ->set('selectedQuantity', 2)
        ->set('selectedDiscount', 50)
        ->call('commitRowToCart');

    $key = array_key_first($component->get('cart'));
    $component->assertSet("cart.$key.discount", 20.0);

    Livewire::test('pages::tenant.sales.invoices')
        ->call('selectProduct', $this->product->id)
        ->set('selectedDiscount', -1)
        ->call('commitRowToCart')
        ->assertSet('cart', [])
        ->assertSet('errorMessage', 'الخصم يجب ألا يكون سالباً.');
});

test('the sales invoice summary shows quantity, item count, discounts and balance after invoice', function (): void {
    $party = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'الزبون', 'type' => 'customer', 'current_balance' => 0]);

    $component = Livewire::test('pages::tenant.sales.invoices')
        ->call('selectCustomer', $party->id)
        ->call('selectProduct', $this->product->id)
        ->set('selectedQuantity', 4)
        ->set('selectedDiscount', 5)
        ->call('commitRowToCart')
        ->set('discount', 1);

    $summary = Str::after($component->html(), 'data-sales-invoice-summary');
    $positions = array_map(fn (string $label): int|false => mb_strpos($summary, $label), ['عدد الأصناف', 'إجمالي الكمية', 'إجمالي قبل الخصم', 'خصم إضافي', 'الخصم الإجمالي', 'الإجمالي النهائي']);
    expect($positions)->not->toContain(false)
        ->and($positions)->toBe(collect($positions)->sort()->values()->all());

    $component
        ->assertDontSee('إجمالي بعد الخصم')
        ->assertSee('إجمالي الكمية')
        ->assertSee('عدد الأصناف')
        ->assertSee('إجمالي قبل الخصم')
        ->assertSee('40.00')
        ->assertSee('الخصم الإجمالي')
        ->assertSee('6.00')
        ->assertSee('34.00')
        ->assertSee('الرصيد بعد الفاتورة')
        ->assertSee('اختصارات لوحة المفاتيح');
});

test('enter moves from quantity to price to total before adding the sales line', function (): void {
    Livewire::test('pages::tenant.sales.invoices')
        ->assertSeeInOrder([
            'x-ref="quantityInput"',
            'x-on:keydown.enter.prevent.stop="$refs.priceInput?.focus(); $refs.priceInput?.select()"',
            'x-ref="priceInput"',
            'x-on:keydown.enter.prevent.stop="$refs.entryTotalInput?.focus(); $refs.entryTotalInput?.select()"',
            'x-ref="entryTotalInput"',
            'wire:keydown.enter.prevent.stop="commitRowToCart"',
        ], false)
        ->assertDontSee('x-ref="discountPercentInput"', false);

    expect(file_get_contents(resource_path('views/pages/tenant/sales/⚡invoices.blade.php')))->toContain("this.entryRef('quantityInput')");
});

test('the sales invoice fits the screen and only the items table scrolls', function (): void {
    Livewire::test('pages::tenant.sales.invoices')
        ->assertSee('xl:h-[var(--invoice-fit-height,calc(100dvh-4rem))] xl:overflow-y-auto', false)
        ->assertSee('overflow-auto rounded-lg xl:max-h-none xl:min-h-0', false)
        ->assertDontSee('sticky bottom-0 z-20 mt-3', false)
        ->assertSee('focus-within:z-50', false);

    expect(file_get_contents(resource_path('views/pages/tenant/sales/⚡invoices.blade.php')))->toContain('fitToViewport()')->toContain("setProperty('--invoice-fit-height'")->not->toContain('main.style.height')->toContain('maxHeight: searchMaxHeight');
});

test('the sales invoice uses the WaslaPOS theme: navy table head, green save, blue actions and visible shortcuts', function (): void {
    $html = Livewire::test('pages::tenant.sales.invoices')
        ->call('selectProduct', $this->product->id)
        ->call('commitRowToCart')
        ->assertSeeHtml('bg-wp-bg p-2! sm:p-3!')
        ->assertSeeHtml('<tr data-wp-table-head class="bg-wp-navy text-xs font-bold text-white">')
        ->assertSeeHtml('aria-keyshortcuts="F3" class="wp-btn wp-btn-save px-5"')
        ->assertSeeHtml('aria-keyshortcuts="F6" class="wp-btn wp-btn-secondary"')
        ->assertSeeHtml('aria-keyshortcuts="F7" class="wp-btn wp-btn-secondary"')
        ->assertSeeHtml('<kbd class="wp-kbd">F3</kbd>')
        ->assertSeeHtml('class="wp-btn wp-btn-primary wp-btn-icon size-9"')
        ->assertSeeHtml('<span class="wp-badge wp-badge-success">فاتورة جديدة</span>')
        ->assertSeeHtml('class="wp-input pl-3 pr-9 font-bold"')
        ->assertSeeHtml('data-wp-grand-total class="flex shrink-0 flex-col justify-center border-s-[3px] border-(--ui-primary) bg-(--ui-primary-soft)')
        ->assertSeeHtml('data-wp-shortcuts class="mt-2 flex shrink-0 flex-wrap items-center gap-x-4 gap-y-1.5 rounded-lg border border-(--ui-border) bg-(--ui-surface)')
        ->html();

    expect($html)->not->toContain('bg-slate-800 text-xs font-bold text-white')
        ->not->toContain('text-[11px]')
        ->not->toContain('<span class="text-xs text-slate-400">(F7)</span>');
});

test('sales search results stay inside the items card', function (): void {
    Livewire::test('pages::tenant.sales.invoices')
        ->assertSee('xl:min-h-56 xl:flex-1" data-invoice-search-group', false);

    expect(file_get_contents(resource_path('views/pages/tenant/sales/⚡invoices.blade.php')))
        ->toContain('const bottomLimit = fitsInCard ? cardRect.bottom : window.innerHeight;')
        ->toContain("{ top: searchOffset + 'px' }");
});

test('the sales items table scrolls to the newest line after adding an item', function (): void {
    expect(file_get_contents(resource_path('views/pages/tenant/sales/⚡invoices.blade.php')))
        ->toContain('scrollItemsToNewest() {')
        ->toContain("area.scrollTo({ top: area.scrollHeight, behavior: 'smooth' });")
        ->toContain('this.scrollItemsToNewest();');
});

test('the sales items table shows the item number instead of the internal id', function (): void {
    $this->product->update(['product_number' => 'I00000001']);

    Livewire::test('pages::tenant.sales.invoices')
        ->call('selectProduct', $this->product->id)
        ->call('commitRowToCart')
        ->assertViewHas('cartProductNumbers', [$this->product->id => 'I00000001'])
        ->assertSeeHtml('text-(--ui-text-secondary)">'."\n".'                                    I00000001');
});

test('enter on an empty barcode field moves to the item name in sales and purchase invoices', function (string $page): void {
    $source = file_get_contents(resource_path("views/pages/tenant/{$page}/⚡invoices.blade.php"));
    $codeEnter = Str::after($source, "product-code-input')");
    $codeEnter = Str::after($codeEnter, 'Enter');

    expect(Str::before($codeEnter, 'selectProductByBarcode') !== $codeEnter || Str::before($codeEnter, 'scanBarcodeToCart') !== $codeEnter)->toBeTrue();

    $beforeLookup = $page === 'sales' ? Str::before($codeEnter, 'selectProductByBarcode') : Str::before($codeEnter, 'scanBarcodeToCart');
    expect($beforeLookup)
        ->toContain("target.value.trim() === ''")
        ->toContain("querySelector('#product-name-input')")
        ->toContain('nameInput?.focus()');
})->with(['sales', 'purchases']);

test('sales invoice rows move like the purchase invoice: right goes toward quantity, enter skips the total and a row click activates it', function (): void {
    $source = file_get_contents(resource_path('views/pages/tenant/sales/⚡invoices.blade.php'));
    $gridKeys = Str::after($source, "if (target?.matches('[data-grid-input]')) {");

    expect(Str::between($gridKeys, "key === 'ArrowRight'", 'return;'))->toContain("moveGridInput(target, -1, 'col')")
        ->and(Str::between($gridKeys, "key === 'ArrowLeft'", 'return;'))->toContain("moveGridInput(target, 1, 'col')")
        ->and($source)->toContain('return [0, 1, 2].filter((column) =>')
        ->and($source)->toContain("closest?.('tr[data-invoice-row]')")
        ->and($source)->toContain('tr[data-invoice-row]:focus-within { background: #bfdbfe !important; outline: 2px solid #2563eb;');

    $component = Livewire::test('pages::tenant.sales.invoices')
        ->call('selectProduct', $this->product->id)
        ->call('commitRowToCart');
    expect($component->html())->toContain('data-invoice-row="0"')
        ->and(substr_count($component->html(), 'data-grid-input'))->toBeGreaterThanOrEqual(4);
});

test('the extra discount accepts a decimal comma and Arabic digits and is applied once typed in full', function (): void {
    $component = Livewire::test('pages::tenant.sales.invoices')
        ->call('selectProduct', $this->product->id)
        ->set('selectedQuantity', 4)
        ->call('commitRowToCart')
        ->assertSeeHtml('data-invoice-discount')
        ->assertDontSeeHtml('wire:model.live="discount"')
        ->call('setSummaryNumber', 'discount', '5,5')
        ->assertSet('discount', 5.5)
        ->call('setSummaryNumber', 'discount', '٢٫٢٥')
        ->assertSet('discount', 2.25)
        ->call('setSummaryNumber', 'taxPercent', '7.5')
        ->assertSet('taxPercent', 7.5)
        ->call('setSummaryNumber', 'discount', '')
        ->assertSet('discount', 0.0)
        ->call('setSummaryNumber', 'discount', 'abc')
        ->assertSet('discount', 0.0)
        ->assertSet('errorMessage', 'أدخل قيمة خصم صحيحة.');

    $component->call('setSummaryNumber', 'paidAmount', '5')->assertStatus(400);
});

test('the sales invoice shows cost and profit only after the cost button is pressed', function (): void {
    Livewire::test('pages::tenant.sales.invoices')
        ->set('taxPercent', 0)
        ->call('selectProduct', $this->product->id)
        ->set('selectedQuantity', 3)
        ->set('selectedBonus', 1)
        ->call('commitRowToCart')
        ->assertSeeHtml('data-sales-cost-button')
        ->assertDontSeeHtml('data-invoice-cost-column')
        ->assertDontSeeHtml('data-invoice-line-cost')
        ->assertDontSeeHtml('data-invoice-total-cost')
        ->assertDontSeeHtml('data-invoice-profit')
        ->assertDontSee('تكلفة الوحدة')
        ->assertDontSee('إجمالي التكلفة')
        ->call('openCostModal')
        ->assertSee('تكلفة الوحدة')
        ->assertSee('إجمالي التكلفة')
        ->assertViewHas('totalCost', 8.0)
        ->assertViewHas('profit', 22.0);
});

test('the sales invoice cost popup shows the cost and profit of every line', function (): void {
    $second = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'صنف خاسر', 'cost_price' => 12]);
    BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'product_id' => $second->id, 'stock_quantity' => 50, 'retail_price' => 10, 'wholesale_price' => 10]);

    $component = Livewire::test('pages::tenant.sales.invoices')
        ->set('taxPercent', 0)
        ->call('openCostModal')
        ->assertSet('showCostModal', false)
        ->call('selectProduct', $this->product->id)
        ->set('selectedQuantity', 3)
        ->set('selectedBonus', 1)
        ->call('commitRowToCart')
        ->call('selectProduct', $second->id)
        ->set('selectedQuantity', 2)
        ->call('commitRowToCart')
        ->assertSeeHtml('data-sales-cost-button')
        ->call('openCostModal')
        ->assertSet('showCostModal', true)
        ->assertSeeHtml('data-sales-cost-modal')
        ->assertSee('تحليل التكلفة والربح')
        // Arrow keys move a row highlight inside the popup and stop there, so they never reach the invoice behind it.
        ->assertSeeHtml('lineCount: 2,')
        ->assertSeeHtml('x-on:keydown.arrow-down.prevent.stop="moveLine(activeLine + 1)"')
        ->assertSeeHtml('x-on:keydown.arrow-up.prevent.stop="moveLine(activeLine - 1)"')
        ->assertSeeHtml('x-on:keydown.end.prevent.stop="moveLine(lineCount - 1)"')
        ->assertSeeHtml('x-ref="costLines"')
        ->assertSeeHtml('data-cost-modal-keys')
        // Explicit light colours and a card layout keep the popup readable on a phone in dark mode.
        ->assertSeeHtml('pos-cost-table')
        ->assertSeeHtml('[color-scheme:light]')
        ->assertSeeHtml('data-label="نسبة الربح"');

    // 3 × 10 = 30 sold, 4 units (bonus included) × 2 = 8 cost → 22 profit; 2 × 10 = 20 sold, 2 × 12 = 24 cost → -4.
    expect(array_column($component->instance()->costBreakdownLines(), 'profit'))->toBe([22.0, -4.0]);
    $component->assertViewHas('profit', 18.0)
        ->call('$set', 'showCostModal', false)
        ->assertDontSeeHtml('data-sales-cost-modal');
});

test('the sales invoice cost popup takes the included tax out of every line profit', function (): void {
    $component = Livewire::test('pages::tenant.sales.invoices')
        ->set('taxPercent', 16)
        ->call('selectProduct', $this->product->id)
        ->set('selectedQuantity', 11.6)
        ->call('commitRowToCart')
        ->call('openCostModal')
        ->assertSeeHtml('data-cost-line-net')
        ->assertSeeHtml('data-cost-modal-tax')
        ->assertSee('الضريبة المضمنة (للعلم)');

    // 11.6 × 10 = 116 sold with 16% tax included → 100 net, 11.6 × 2 = 23.2 cost → 76.8 profit.
    $line = $component->instance()->costBreakdownLines()[0];
    expect($line['line_total'])->toBe(116.0)
        ->and($line['net_total'])->toBe(100.0)
        ->and($line['profit'])->toBe(76.8);
    $component->assertViewHas('profit', 76.8);
});

test('a tax-exempt store that hides the tax charges no tax on sales invoices', function (): void {
    TenantSetting::setBool($this->tenant->id, 'show_tax', false);
    $component = Livewire::test('pages::tenant.sales.invoices')
        ->set('taxPercent', 16)
        ->call('selectProduct', $this->product->id)
        ->set('selectedQuantity', 11.6)
        ->call('commitRowToCart')
        ->call('openCostModal')
        ->assertDontSeeHtml('data-cost-line-net')
        ->assertDontSeeHtml('data-cost-modal-tax');

    // 11.6 × 10 = 116 with no tax, 11.6 × 2 = 23.2 cost → 92.8 profit.
    expect($component->instance()->costBreakdownLines()[0]['profit'])->toBe(92.8)
        ->and($component->instance()->chargedTaxPercent())->toBe(0.0);
    $component->assertViewHas('taxAmount', 0.0)->assertViewHas('profit', 92.8);
});

test('the sales invoice hides cost and profit from users without the cost permission', function (): void {
    $role = Role::create(['tenant_id' => $this->tenant->id, 'name' => 'Cashier']);
    $role->permissions()->attach(Permission::create(['name' => 'sales_invoices.create', 'display_name' => 'sales', 'group' => 'sales'])->id);
    $staff = User::factory()->create(['tenant_id' => $this->tenant->id, 'role_id' => $role->id, 'branch_id' => $this->branch->id, 'is_owner' => false, 'type' => 'tenant_user']);

    Livewire::actingAs($staff)->test('pages::tenant.sales.invoices')
        ->call('selectProduct', $this->product->id)
        ->call('commitRowToCart')
        ->assertDontSeeHtml('data-invoice-cost-column')
        ->assertDontSeeHtml('data-invoice-line-cost')
        ->assertDontSeeHtml('data-invoice-total-cost')
        ->assertDontSeeHtml('data-invoice-profit')
        ->assertDontSeeHtml('data-sales-cost-button')
        ->assertDontSee('تكلفة الوحدة')
        ->call('openCostModal')
        ->assertForbidden();
});

test('the entry row total stays empty with no item and drops a typed total once the field is left', function (string $page): void {
    $html = Livewire::test('pages::tenant.'.$page)->html();
    preg_match('/<input[^>]*data-entry-total[^>]*>/s', $html, $field);

    expect($field)->not->toBeEmpty()
        ->and($field[0])->toContain('$wire.selectedProductId ? Math.max(0, Number($wire.selected')
        ->and($field[0])->toContain(".toFixed(2) : ''")
        ->and($field[0])->toContain('x-on:blur=');
})->with(['sales.invoices', 'purchases.invoices', 'returns.index']);
