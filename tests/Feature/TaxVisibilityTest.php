<?php

use App\Models\Branch;
use App\Models\Order;
use App\Models\Purchase;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'متجر الاختبار']);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'الفرع']);
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true, 'type' => 'tenant_user']);
    $this->actingAs($this->user)->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->branch->id]);
});

test('tax visibility can be saved and reloaded without affecting another store', function (bool $visible): void {
    $otherTenant = Tenant::create(['name' => 'متجر آخر']);
    TenantSetting::setBool($otherTenant->id, 'show_tax', ! $visible);

    Livewire::test('pages::settings.store')
        ->assertSet('showTax', true)
        ->set('showTax', $visible)
        ->call('save')
        ->assertHasNoErrors();

    Livewire::test('pages::settings.store')->assertSet('showTax', $visible);
    expect(TenantSetting::getBool($this->tenant->id, 'show_tax'))->toBe($visible)
        ->and(TenantSetting::getBool($otherTenant->id, 'show_tax'))->toBe(! $visible);
})->with([true, false]);

test('sales invoice tax fields follow the store preference and remain visible by default', function (?bool $visible): void {
    if ($visible !== null) {
        TenantSetting::setBool($this->tenant->id, 'show_tax', $visible);
    }

    $component = Livewire::test('pages::tenant.sales.invoices');

    if ($visible ?? true) {
        $component->assertSee('قيمة الضريبة المضمنة')->assertSee('data-invoice-tax-percent', false);
    } else {
        $component->assertDontSee('قيمة الضريبة المضمنة')->assertDontSee('data-invoice-tax-percent', false)
            ->assertDontSee('الأسعار شاملة الضريبة');
    }
})->with([true, false, null]);

test('purchase invoice tax follows the store preference', function (?bool $visible): void {
    if ($visible !== null) {
        TenantSetting::setBool($this->tenant->id, 'show_tax', $visible);
    }

    $component = Livewire::test('pages::tenant.purchases.invoices');

    if ($visible ?? true) {
        $component->assertSee('data-purchase-tax', false)->assertSee('قيمة الضريبة');
    } else {
        $component->assertDontSee('data-purchase-tax', false)->assertDontSee('قيمة الضريبة');
    }
})->with([true, false, null]);

test('purchase printing follows visibility and uses the saved tax', function (bool $visible): void {
    TenantSetting::setBool($this->tenant->id, 'show_tax', $visible);
    $purchase = Purchase::create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'reference_number' => 'TAX-PURCHASE',
        'total' => 116,
        'paid_amount' => 0,
        'tax_amount' => 16,
        'tax_percent' => 16,
        'payment_status' => 'unpaid',
    ]);

    Livewire::test('pages::tenant.purchases.invoices')
        ->set('currentPurchaseId', $purchase->id)
        ->assertViewHas('taxAmount', 16.0)
        ->call('printCurrentInvoice')
        ->assertDispatched('print-purchase-invoice', function (string $event, array $params) use ($visible): bool {
            return $params['invoice']['show_tax'] === $visible
                && (float) $params['invoice']['tax'] === 16.0
                && (float) $params['invoice']['total'] === 116.0;
        });

    expect((float) $purchase->fresh()->tax_amount)->toBe(16.0);
})->with([true, false]);

test('printing follows tax visibility without changing saved invoice amounts', function (bool $visible): void {
    TenantSetting::setBool($this->tenant->id, 'show_tax', $visible);
    $order = Order::create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'invoice_number' => 'TAX-TEST',
        'type' => 'pos',
        'status' => 'completed',
        'subtotal' => 116,
        'total' => 116,
        'tax_amount' => 16,
        'tax_percent' => 16,
    ]);

    Livewire::test('pages::tenant.sales.invoices')
        ->set('currentOrderId', $order->id)
        ->call('printCurrentInvoice')
        ->assertDispatched('print-sales-invoice', function (string $event, array $params) use ($visible): bool {
            return $params['invoice']['show_tax'] === $visible
                && (float) $params['invoice']['tax'] === 16.0
                && (float) $params['invoice']['total'] === 116.0;
        });

    expect((float) $order->fresh()->tax_amount)->toBe(16.0);
})->with([true, false]);

test('a tax-exempt store removes the tax from its past sales invoices and returns from the settings', function (): void {
    $order = fn (array $attributes): Order => Order::create($attributes + ['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'status' => 'completed', 'invoice_number' => 'T-'.fake()->unique()->numberBetween(1, 99999)]);
    // 116 sold with 16% tax (16) included, 5 delivery, 40 cost → 116 - 5 - 16 - 40 = 55 profit.
    $sale = $order(['type' => 'wholesale', 'subtotal' => 116, 'total' => 116, 'tax_amount' => 16, 'tax_percent' => 16, 'delivery_fee' => 5, 'total_cost' => 40, 'total_profit' => 55]);
    // Returned 58 with 8 tax, 20 cost → -(58 - 8) + 20 = -30 profit.
    $return = $order(['type' => 'return', 'subtotal' => -58, 'total' => -58, 'tax_amount' => -8, 'tax_percent' => 16, 'total_cost' => -20, 'total_profit' => -30]);
    $otherStore = Tenant::create(['name' => 'متجر آخر']);
    $otherBranch = Branch::create(['tenant_id' => $otherStore->id, 'name' => 'فرع آخر']);
    $other = Order::create(['tenant_id' => $otherStore->id, 'branch_id' => $otherBranch->id, 'status' => 'completed', 'type' => 'wholesale', 'invoice_number' => 'OTHER-1', 'subtotal' => 116, 'total' => 116, 'tax_amount' => 16, 'tax_percent' => 16, 'total_cost' => 40, 'total_profit' => 60]);

    Livewire::test('pages::settings.store')->assertDontSeeHtml('data-remove-past-tax')
        ->call('removePastTax')->assertForbidden();

    TenantSetting::setBool($this->tenant->id, 'show_tax', false);
    Livewire::test('pages::settings.store')->assertSeeHtml('data-remove-past-tax')->assertSee('يوجد 2 فاتورة')
        ->call('removePastTax')
        ->assertDontSeeHtml('data-remove-past-tax');

    expect((float) $sale->fresh()->tax_amount)->toBe(0.0)->and((float) $sale->fresh()->tax_percent)->toBe(0.0)
        ->and((float) $sale->fresh()->total)->toBe(116.0)->and((float) $sale->fresh()->total_profit)->toBe(71.0)
        ->and((float) $return->fresh()->tax_amount)->toBe(0.0)->and((float) $return->fresh()->total_profit)->toBe(-38.0)
        ->and((float) $other->fresh()->tax_amount)->toBe(16.0)->and((float) $other->fresh()->total_profit)->toBe(60.0);
});
