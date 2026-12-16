<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Order;
use App\Models\Party;
use App\Models\Product;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = Tenant::query()->create(['name' => 'متجر الجوال']);
    $this->branch = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'الرئيسي']);
    $user = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true]);
    $this->actingAs($user)->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->branch->id]);
    Shift::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'status' => 'open', 'opened_at' => now(), 'opened_by' => $user->id, 'opening_cash' => 0]);

    $this->products = collect(['سكر ناعم', 'ماء معدني'])->map(function (string $name): Product {
        $product = Product::query()->create(['tenant_id' => $this->tenant->id, 'name' => $name, 'cost_price' => 1]);
        BranchProduct::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'product_id' => $product->id, 'retail_price' => 2, 'stock_quantity' => 50]);

        return $product;
    });
});

/** @return list<string> */
function lastAddedLineNames(string $html): array
{
    $dom = new DOMDocument;
    $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

    $names = [];
    foreach ((new DOMXPath($dom))->query('//tr[@data-pos-cart-line][@data-pos-last-added]') as $row) {
        $names[] = trim(preg_replace('/\s+/u', ' ', $row->textContent));
    }

    return $names;
}

test('the item just added is marked so the phone shows it first under the search box', function (): void {
    [$sugar, $water] = $this->products->all();

    $component = Livewire::test('pages::tenant.pos.sales')
        ->call('addToCart', $sugar->id)
        ->call('addToCart', $water->id);

    $marked = lastAddedLineNames($component->html());
    expect($marked)->toHaveCount(1)
        ->and($marked[0])->toContain('ماء معدني')->toContain('آخر صنف');

    $component->call('clearCart')->call('confirmClearCart')->call('toggleMergeSimilarProducts')
        ->call('addToCart', $sugar->id)
        ->call('addToCart', $water->id)
        ->call('addToCart', $sugar->id);

    $marked = lastAddedLineNames($component->html());
    expect($component->get('cart'))->toHaveCount(2)
        ->and($marked)->toHaveCount(1)
        ->and($marked[0])->toContain('سكر ناعم');

    $component->call('clearCart')->call('confirmClearCart');
    expect($component->get('lastAddedLineKey'))->toBeNull()
        ->and(lastAddedLineNames($component->html()))->toBe([]);
});

test('the phone layout puts the newest item first and keeps the invoice header short', function (): void {
    $styles = file_get_contents(resource_path('css/pos.css'));
    preg_match('/\/\* ===== Phone invoice that fits one screen.*\z/s', $styles, $phoneBlock);

    expect($phoneBlock[0] ?? '')
        ->toContain('.pos-cart tbody { display: flex; flex-direction: column-reverse; }')
        ->toContain('.pos-cart tbody > [data-pos-last-added] { order: 1;')
        ->toContain('.pos-mobile-pills { display: none; }')
        ->and($styles)->toContain('grid-template-areas: "icon name name name name remove" "icon number qty price total remove" "icon stock qty price total remove";')
        ->and($phoneBlock[0] ?? '')
        ->toContain('.pos-page .pos-toolbar .pos-invoice-actions > button > :not(:first-child) { display: none; }')
        ->and($styles)->toContain('.pos-toolbar:not([data-expanded="true"]) > [data-pos-toolbar-content] > .pos-toolbar-actions { display: none; }')
        ->not->toContain('.pos-toolbar:not([data-expanded="true"]) > [data-pos-toolbar-content] { display: none; }');

    Livewire::test('pages::tenant.pos.sales')
        ->assertSeeHtml('data-pos-mobile-sections')
        ->assertSeeHtml('<span class="pos-mobile-sections-label" aria-hidden="true">الأقسام</span>');

    expect(file_get_contents(resource_path('js/pos-cart-keyboard.js')))
        ->toContain("document.querySelector('[data-pos-last-added]')?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });");
});

test('on a phone the customer and payment details fold into rows that summarise them', function (): void {
    $customer = Party::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'شركة توصيل هوك', 'type' => 'customer', 'is_active' => true]);

    $component = Livewire::test('pages::tenant.pos.sales')
        ->assertSeeHtml('data-pos-customer-toggle')
        ->assertSeeHtml('data-pos-payment-details-row');

    $summary = function (string $attribute) use ($component): string {
        $dom = new DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$component->html(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

        return trim(preg_replace('/\s+/u', ' ', (new DOMXPath($dom))->query("//*[@{$attribute}]")->item(0)->textContent));
    };

    expect($summary('data-pos-customer-summary'))->toBe('زبون نقدي')
        ->and($summary('data-pos-payment-summary'))->toBe('نقدي · المدفوع 0.00');

    $component->call('addToCart', $this->products->first()->id)
        ->call('selectCustomer', $customer->id)
        ->set('payment_method', 'card')
        ->set('paid_amount', 2);

    expect($summary('data-pos-customer-summary'))->toBe('شركة توصيل هوك')
        ->and($summary('data-pos-payment-summary'))->toBe('بطاقة · المدفوع 2.00');

    $styles = file_get_contents(resource_path('css/pos.css'));
    expect($styles)
        ->toContain('[data-pos-customer-notes]:not([data-open="true"]) > :not(.pos-customer-toggle),')
        ->toContain('.pos-customer-toggle, .pos-payment-details-row { display: none; }');
});

test('on a phone the previous and next buttons move between invoices under the shift badge', function (): void {
    $pos = Livewire::test('pages::tenant.pos.sales')
        ->assertSeeHtml('data-pos-mobile-invoice-nav')
        ->call('selectInlineProduct', $this->products[0]->id)->set('paid_amount', 2)->call('checkoutAndPrint')
        ->call('selectInlineProduct', $this->products[1]->id)->set('paid_amount', 2)->call('checkoutAndPrint');
    [$first, $second] = Order::query()->orderBy('id')->pluck('id')->all();

    $pos->call('previousInvoice')->assertSet('currentInvoiceId', $second)
        ->call('previousInvoice')->assertSet('currentInvoiceId', $first)
        ->call('nextInvoice')->assertSet('currentInvoiceId', $second);

    $html = $pos->html();
    expect(mb_strpos($html, 'data-pos-mobile-invoice-nav'))->toBeGreaterThan(mb_strpos($html, 'مفتوح'))
        ->and($html)->toMatch('/data-pos-mobile-invoice-nav class="[^"]*lg:hidden/');
});

test('previous and next show a spinner and a loading message over the cart until the invoice opens', function (): void {
    $html = Livewire::test('pages::tenant.pos.sales')->html();

    expect(substr_count($html, 'data-pos-nav-spinner'))->toBe(4)
        ->and($html)->toContain('wire:target="previousInvoice,nextInvoice"')
        ->toContain('data-pos-invoice-loading')->toContain('جارٍ فتح الفاتورة…')
        ->toContain('wire:loading.remove wire:target="previousInvoice"');
});
