<?php

use App\Models\Branch;
use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Product;
use App\Models\PurchaseReturn;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\PrintPaper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\View\View as PrintedView;
use Livewire\Livewire;

/**
 * @return array{0: float, 1: float} The first page's width and height in points.
 */
function thermalPageSize(string $pdf): array
{
    preg_match_all('/\/Type \/Page\b[^>]*?\/MediaBox\s*\[\s*([\d.]+)\s+([\d.]+)\s+([\d.]+)\s+([\d.]+)\s*\]/s', $pdf, $match, PREG_SET_ORDER);
    [, $left, $bottom, $right, $top] = array_map('floatval', $match[0] ?? [0, 0, 0, 0, 0]);

    return [round($right - $left, 2), round($top - $bottom, 2)];
}

/**
 * @return array<string, mixed> What the thermal layout was given to print for this PDF.
 */
function thermalDocument(string $url): array
{
    $printed = [];
    View::composer('pages.tenant.pos.partials.thermal-document-pdf', function (PrintedView $view) use (&$printed): void {
        $printed = $view->getData();
    });
    test()->get($url)->assertOk()->streamedContent();

    return $printed;
}

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'متجر الحرارية']);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'الفرع الرئيسي']);
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'type' => 'tenant_user', 'is_owner' => true]);
    $this->actingAs($this->user)->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->branch->id]);
    $this->product = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'مكنسة ارض جامبو تركي', 'product_number' => 'I00000832']);
    $this->customer = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'زبون الحرارية', 'type' => 'customer']);
    $this->supplier = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'مورد الحرارية', 'type' => 'supplier']);
    $this->saleUrl = function (int $lines = 1): string {
        $order = Order::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'customer_id' => $this->customer->id, 'customer_name' => $this->customer->name,
            'invoice_number' => 'SAL-THERMAL-'.$lines, 'type' => 'wholesale', 'status' => 'completed', 'subtotal' => 8 * $lines, 'discount' => 0, 'total' => 8 * $lines, 'paid_amount' => 0]);
        foreach (range(1, $lines) as $line) {
            $order->items()->create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 8, 'total_price' => 8, 'cost_price' => 0, 'total_cost' => 0]);
        }

        return route('tenant.sale-invoices.pdf', ['orderId' => $order->id]);
    };
    $this->returnUrl = function (string $kind, ?Party $account): string {
        $values = ['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'subtotal' => 30, 'total' => 30, 'paid_amount' => 10];
        $return = $kind === 'sale'
            ? Order::create($values + ['customer_id' => $account?->id, 'customer_name' => $account->name ?? 'زبون عابر', 'invoice_number' => 'RET-1',
                'type' => 'return', 'status' => 'completed', 'source' => 'web'])
            : PurchaseReturn::create($values + ['supplier_id' => $account?->id, 'reference_number' => 'RET-1']);

        return route('tenant.returns.pdf', ['kind' => $kind, 'returnId' => $return->id, 'paper' => '80mm']);
    };
});

test('the store chooses A4 or a thermal roll for printed documents', function (): void {
    expect(PrintPaper::forTenant($this->tenant->id))->toBe('a4');

    Livewire::test('pages::settings.store')
        ->assertSee('data-print-paper', false)
        ->assertSet('printPaper', 'a4')
        ->set('printPaper', '80mm')
        ->call('save')
        ->assertHasNoErrors();
    expect(PrintPaper::forTenant($this->tenant->id))->toBe('80mm');

    Livewire::test('pages::settings.store')
        ->assertSet('printPaper', '80mm')
        ->set('printPaper', 'letter')
        ->call('save')
        ->assertHasErrors(['printPaper' => 'in']);
});

test('sales invoices stay A4 by default and print receipt-width on an 80mm or 58mm roll', function (): void {
    $url = ($this->saleUrl)();

    [$width, $height] = thermalPageSize($this->get($url.'?inline=1')->assertOk()->streamedContent());
    expect($width)->toBe(595.28)->and($height)->toBe(841.89);

    TenantSetting::set($this->tenant->id, PrintPaper::SETTING, '80mm');
    $response = $this->get($url.'?inline=1')->assertOk()->assertHeader('Content-Type', 'application/pdf');
    [$width, $height] = thermalPageSize($response->streamedContent());
    expect($response->headers->get('Content-Disposition'))->toStartWith('inline;')
        ->and($width)->toBe(226.77)
        ->and($height)->toBeGreaterThan(150.0)->toBeLessThan(841.89);

    TenantSetting::set($this->tenant->id, PrintPaper::SETTING, '58mm');
    expect(thermalPageSize($this->get($url)->streamedContent())[0])->toBe(164.41);
});

test('long thermal invoices grow with their content instead of using a fixed page', function (): void {
    TenantSetting::set($this->tenant->id, PrintPaper::SETTING, '80mm');

    $short = thermalPageSize($this->get(($this->saleUrl)(1))->streamedContent())[1];
    $long = thermalPageSize($this->get(($this->saleUrl)(30))->streamedContent())[1];

    expect($long)->toBeGreaterThan($short + 500);
});

test('the thermal layout lists the document details, items and totals', function (): void {
    $html = view('pages.tenant.pos.partials.thermal-document-pdf', [
        'paper' => '80mm', 'lineCharacters' => PrintPaper::lineCharacters('80mm'),
        'title' => 'فاتورة مبيعات', 'storeName' => 'الفرع الرئيسي', 'meta' => [['رقم الفاتورة', 'SAL-THERMAL']],
        'lineHeaders' => ['الكمية', 'السعر', 'المجموع'], 'lines' => [['name' => 'صنف', 'values' => ['3', '8.00', '24.00']]],
        'totals' => [['label' => 'المجموع', 'value' => '24.00', 'final' => true]], 'notes' => null,
    ])->render();

    expect($html)->toContain('SAL-THERMAL')->toContain('24.00')->toContain('data-thermal-lines')->toContain('data-thermal-totals');
});

test('purchase invoices and returns print on the thermal roll', function (): void {
    TenantSetting::set($this->tenant->id, PrintPaper::SETTING, '80mm');
    $purchaseId = DB::table('purchases')->insertGetId(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'supplier_id' => $this->supplier->id,
        'reference_number' => 'PUR-THERMAL', 'total' => 20, 'paid_amount' => 5, 'payment_status' => 'partial', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('purchase_items')->insert(['purchase_id' => $purchaseId, 'product_id' => $this->product->id, 'quantity' => 2, 'bonus_quantity' => 1, 'unit_cost' => 10, 'subtotal' => 20, 'created_at' => now(), 'updated_at' => now()]);
    $returnId = DB::table('purchase_returns')->insertGetId(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'supplier_id' => $this->supplier->id,
        'reference_number' => 'PR-THERMAL', 'subtotal' => 10, 'total' => 10, 'paid_amount' => 0, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('purchase_return_items')->insert(['tenant_id' => $this->tenant->id, 'purchase_return_id' => $returnId, 'product_id' => $this->product->id, 'quantity' => 1, 'unit_cost' => 10, 'subtotal' => 10, 'created_at' => now(), 'updated_at' => now()]);

    expect(thermalPageSize($this->get(route('tenant.purchase-invoices.pdf', ['purchaseId' => $purchaseId]))->assertOk()->streamedContent())[0])->toBe(226.77)
        ->and(thermalPageSize($this->get(route('tenant.returns.pdf', ['kind' => 'purchase', 'returnId' => $returnId]))->assertOk()->streamedContent())[0])->toBe(226.77);
});

test('a printed return names the account and shows its balance before and after', function (string $kind, string $accountType, string $previousBalance): void {
    $account = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'حساب المردود', 'type' => $accountType, 'current_balance' => 200]);
    $url = ($this->returnUrl)($kind, $account);

    $printed = thermalDocument($url);
    expect($printed['meta'][2])->toBe([$kind === 'sale' ? 'الزبون' : 'المورد', 'حساب المردود'])
        ->and(array_column($printed['totals'], 'value', 'label'))->toBe(['المجموع' => '30.00', 'الخصم' => '0.00', 'دفعة' => '10.00',
            'رصيد سابق' => $previousBalance, 'رصيد جديد' => '200.00']);

    $account->update(['show_balance_on_invoices' => false]);
    expect(array_column(thermalDocument($url)['totals'], 'label'))->toBe(['المجموع', 'الخصم', 'دفعة']);
})->with([
    'a customer returns goods' => ['sale', 'customer', '220.00'],
    'a supplier returns goods we sold them' => ['sale', 'supplier', '180.00'],
    'goods returned to a supplier' => ['purchase', 'supplier', '220.00'],
    'goods returned to a customer we bought from' => ['purchase', 'customer', '180.00'],
]);

test('a printed return without an account shows the saved customer name, or a dash', function (string $kind, string $name, string $title): void {
    $printed = thermalDocument(($this->returnUrl)($kind, null));

    expect($printed['meta'][2][1])->toBe($name)
        ->and($printed['documentTitle'])->toBe($title)
        ->and(array_column($printed['totals'], 'label'))->toBe(['المجموع', 'الخصم', 'دفعة']);
})->with([
    'sale' => ['sale', 'زبون عابر', 'مردود مبيعات زبون عابر - RET-1'],
    'purchase' => ['purchase', '—', 'مردود مشتريات مورد - RET-1'],
]);

test('a printed sale names its products, and a deleted one as unspecified', function (): void {
    $url = ($this->saleUrl)().'?paper=80mm';
    expect(thermalDocument($url)['lines'][0]['name'])->toBe('مكنسة ارض جامبو تركي');

    $this->product->delete();
    expect(thermalDocument($url)['lines'][0]['name'])->toBe('منتج غير محدد');
});

test('the account statement prints and exports on the thermal roll while other reports stay A4', function (): void {
    Payment::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'party_id' => $this->customer->id,
        'type' => 'receipt', 'voucher_number' => 'V-THERMAL', 'amount' => 50, 'payment_method' => 'cash', 'payment_date' => now()]);
    $filters = ['report' => 'statement', 'party_id' => $this->customer->id, 'from' => now()->subDay()->toDateString(), 'to' => now()->addDay()->toDateString(),
        'search' => '', 'party_type' => 'all', 'balance_side' => 'all', 'stock_filter' => 'all'];

    $this->get(route('tenant.reports.print', $filters))->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8');

    TenantSetting::set($this->tenant->id, PrintPaper::SETTING, '80mm');
    $print = $this->get(route('tenant.reports.print', $filters))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($print->headers->get('Content-Disposition'))->toStartWith('inline;')
        ->and(thermalPageSize($print->streamedContent())[0])->toBe(226.77);

    $export = $this->get(route('tenant.reports.print', $filters + ['format' => 'pdf']))->assertOk();
    expect($export->headers->get('Content-Disposition'))->toStartWith('attachment;')
        ->and(thermalPageSize($export->streamedContent())[0])->toBe(226.77);

    $this->get(route('tenant.reports.print', ['report' => 'product-sales', 'party_id' => null] + $filters))
        ->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8');
});

test('an A4 store can print one invoice on the point-of-sale thermal roll', function (): void {
    $url = ($this->saleUrl)();

    expect(thermalPageSize($this->get($url.'?inline=1&paper=80mm')->assertOk()->streamedContent())[0])->toBe(226.77)
        ->and(thermalPageSize($this->get($url.'?paper=letter')->assertOk()->streamedContent())[0])->toBe(595.28)
        ->and(thermalPageSize($this->get($url)->assertOk()->streamedContent())[0])->toBe(595.28)
        ->and(PrintPaper::thermalFor($this->tenant->id))->toBe('80mm');

    TenantSetting::set($this->tenant->id, PrintPaper::SETTING, '58mm');
    expect(PrintPaper::thermalFor($this->tenant->id))->toBe('58mm');
});

test('sales, purchase and return pages offer a thermal print of the saved invoice', function (): void {
    $order = Order::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'customer_id' => $this->customer->id, 'customer_name' => $this->customer->name,
        'invoice_number' => 'SAL-MENU', 'type' => 'wholesale', 'source' => 'web', 'status' => 'completed', 'subtotal' => 8, 'discount' => 0, 'total' => 8, 'paid_amount' => 0]);

    Livewire::test('pages::tenant.sales.invoices')->set('currentOrderId', $order->id)
        ->assertSeeHtml('data-print-thermal')->assertSee('طباعة حرارية')
        ->call('printCurrentInvoice', true)
        ->assertDispatched('print-sales-invoice', fn (string $event, array $params): bool => str_contains($params['invoice']['pdf_url'], 'paper=80mm'));

    $purchaseId = DB::table('purchases')->insertGetId(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'supplier_id' => $this->supplier->id,
        'reference_number' => 'PUR-MENU', 'total' => 20, 'paid_amount' => 0, 'payment_status' => 'unpaid', 'created_at' => now(), 'updated_at' => now()]);
    Livewire::test('pages::tenant.purchases.invoices')->set('currentPurchaseId', $purchaseId)
        ->assertSeeHtml('data-print-thermal')
        ->call('printCurrentInvoice', true)
        ->assertDispatched('print-purchase-invoice', fn (string $event, array $params): bool => str_contains($params['invoice']['pdf_url'], 'paper=80mm'))
        ->call('printCurrentInvoice')
        ->assertDispatched('print-purchase-invoice', fn (string $event, array $params): bool => ! str_contains($params['invoice']['pdf_url'], 'paper='));

    $returnId = DB::table('purchase_returns')->insertGetId(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'supplier_id' => $this->supplier->id,
        'reference_number' => 'PR-MENU', 'subtotal' => 10, 'total' => 10, 'paid_amount' => 0, 'created_at' => now(), 'updated_at' => now()]);
    Livewire::test('pages::tenant.returns.index')->set('kind', 'purchase')->call('loadReturn', $returnId)
        ->assertSeeHtml('data-print-thermal')
        ->call('printCurrentInvoice', true)
        ->assertDispatched('print-pdf', fn (string $event, array $params): bool => str_contains($params['url'], 'paper=80mm'));
});
