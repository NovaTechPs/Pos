<?php

use App\Models\Branch;
use App\Models\Order;
use App\Models\Party;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->tenant = Tenant::query()->create(['name' => 'متجر الملاحظات', 'is_active' => true]);
    $this->branch = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'الفرع']);
    $user = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true, 'is_active' => true]);
    $this->actingAs($user)->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->branch->id]);
    $this->customer = Party::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'زبون الملاحظات', 'type' => 'customer', 'is_active' => true]);
    $this->makeOrder = fn (array $attributes): Order => Order::query()->create($attributes + ['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'customer_id' => $this->customer->id, 'invoice_number' => 'N-'.str()->random(6), 'type' => 'pos', 'source' => 'pos', 'status' => 'completed',
        'subtotal' => 100, 'total' => 100, 'tax_amount' => 0, 'discount' => 0, 'delivery_fee' => 0, 'paid_amount' => 0, 'payment_status' => 'unpaid']);
});

test('notes are typed in the invoice summary like the purchase invoice', function (): void {
    $component = Livewire::test('pages::tenant.sales.invoices')
        ->assertSeeHtml('id="sales-invoice-notes"')->assertDontSeeHtml('data-sales-delivery-button')
        ->call('$set', 'showNotesModal', true)->assertDontSeeHtml('data-sales-notes-modal')
        ->set('notes', 'تسليم بعد العصر');

    $dom = new DOMDocument;
    $dom->loadHTML('<?xml encoding="UTF-8">'.$component->html(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $field = (new DOMXPath($dom))->query('//*[@data-sales-invoice-summary]//input[@id="sales-invoice-notes"]');
    expect($field->length)->toBe(1)
        ->and($field->item(0)->getAttribute('wire:model'))->toBe('notes')
        ->and($field->item(0)->hasAttribute('readonly'))->toBeFalse();
});

test('a saved invoice shows its note read-only until it is edited', function (): void {
    $order = ($this->makeOrder)(['notes' => 'ملاحظة محفوظة']);

    $html = Livewire::test('pages::tenant.sales.invoices')->call('openInvoiceFromSearch', $order->id)
        ->assertSet('notes', 'ملاحظة محفوظة')->html();
    $dom = new DOMDocument;
    $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    expect((new DOMXPath($dom))->query('//input[@id="sales-invoice-notes"]')->item(0)->hasAttribute('readonly'))->toBeTrue();
});

test('a delivery invoice opens its delivery details from the delivery button', function (): void {
    $company = Party::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'شركة السهم', 'type' => 'supplier', 'is_active' => true]);
    $delivery = ($this->makeOrder)(['total' => 110, 'delivery_fee' => 10, 'delivery_party_id' => $company->id, 'customer_name' => 'نعمة البدوي',
        'customer_phone' => '0505210395', 'customer_address' => 'الداخل جسر الزرقاء', 'notes' => 'ملاحظة التوصيل: الباب الخلفي']);
    $plain = ($this->makeOrder)(['notes' => 'ملاحظة عادية']);

    Livewire::test('pages::tenant.sales.invoices')->call('openInvoiceFromSearch', $delivery->id)
        ->assertSeeHtml('data-sales-delivery-button')
        ->call('$set', 'showNotesModal', true)
        ->assertSee(['بيانات التوصيل', 'نعمة البدوي', '0505210395', 'الداخل جسر الزرقاء', 'شركة السهم', '10.00', 'ملاحظة التوصيل: الباب الخلفي'])
        ->assertSet('notes', 'ملاحظة التوصيل: الباب الخلفي')
        ->call('openInvoiceFromSearch', $plain->id)
        ->assertSet('showNotesModal', false)
        ->assertDontSeeHtml('data-sales-delivery-button')
        ->assertSet('notes', 'ملاحظة عادية');
});
