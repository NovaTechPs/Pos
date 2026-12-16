<?php

use App\Models\Branch;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Tenant;
use App\Models\User;
use App\Services\InvoiceBalanceSummary;
use App\Services\PdfFilename;
use ArPHP\I18N\Arabic;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'متجر الاختبار']);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'الفرع الأول']);
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true]);
    $this->actingAs($this->user)->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->branch->id]);
});

test('pdf file names use the party name then the document number', function (): void {
    expect(PdfFilename::forDocument('محمد للتجارة', 'SAL-1', 'زبون نقدي'))->toBe('محمد للتجارة - SAL-1.pdf')
        ->and(PdfFilename::forDocument(null, 'SAL-2', 'زبون نقدي'))->toBe('زبون نقدي - SAL-2.pdf')
        ->and(PdfFilename::forDocument('  شركة/النور: "فرع"  ', 'PUR?3', 'مورد عام'))->toBe('شركة-النور- -فرع - PUR-3.pdf')
        ->and(PdfFilename::forDocument('عيسى', 'A1-7', 'زبون نقدي', 'فاتورة مبيعات'))->toBe('فاتورة مبيعات عيسى - A1-7.pdf')
        ->and(PdfFilename::forDocument(null, 'RV-1', 'سند قبض', 'سند قبض'))->toBe('سند قبض - RV-1.pdf')
        ->and(PdfFilename::forReport('كشف حساب', 'عيسى', '2026-11-01', '2026-11-17'))->toBe('كشف حساب عيسى 2026-11-01 - 2026-11-17.pdf');
});

test('sales invoice pdf shows item numbers in right-to-left column order with latin digits', function (): void {
    $product = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'تيرموس قهوة 20 شيكل', 'product_number' => 'I00000022']);
    $order = new Order(['invoice_number' => 'SAL-77', 'type' => 'wholesale', 'customer_name' => 'محمد', 'subtotal' => 40, 'total' => 40, 'discount' => 0, 'paid_amount' => 40]);
    $item = new OrderItem(['product_id' => $product->id, 'quantity' => 2, 'unit_price' => 20, 'total_price' => 40]);
    $item->setRelation('product', $product);
    $order->setRelation('items', collect([$item]));
    $order->setRelation('user', null);

    $html = view('pages.tenant.pos.partials.invoice-pdf', ['order' => $order, 'storeName' => 'متجر'])->render();
    $arabic = new Arabic;

    expect($html)->toContain('I00000022')
        ->toContain(e($arabic->utf8Glyphs('تيرموس قهوة 20 شيكل', 45, false, true)))
        ->not->toContain('٢٠')
        ->and(strpos($html, $arabic->utf8Glyphs('اسم الصنف', 150, false, true)))
        ->toBeLessThan(strpos($html, $arabic->utf8Glyphs('رقم الصنف', 150, false, true)));
});

test('purchase invoice pdf shows the product number, falling back to the product id', function (): void {
    $purchase = (object) ['reference_number' => 'PUR-9', 'invoice_date' => now()->toDateString(), 'created_at' => now(), 'total' => 30, 'paid_amount' => 0];
    $items = collect([
        (object) ['product_id' => 5, 'quantity' => 1, 'unit_cost' => 10, 'subtotal' => 10, 'product_name' => 'صنف أ', 'product_number' => 'P-0005'],
        (object) ['product_id' => 6, 'quantity' => 2, 'unit_cost' => 10, 'subtotal' => 20, 'product_name' => 'صنف ب', 'product_number' => null],
    ]);

    $html = view('pages.tenant.purchases.partials.invoice-pdf', ['purchase' => $purchase, 'items' => $items, 'supplierName' => 'المورد', 'storeName' => 'متجر'])->render();

    expect($html)->toContain('P-0005')->toContain('<td class="num">6</td>');
});

test('invoice and voucher pdf downloads are named after the party and the document number', function (): void {
    $party = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'أبو أحمد للتجارة', 'type' => 'both', 'current_balance' => 0]);
    $order = Order::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'customer_id' => $party->id, 'customer_name' => 'أبو أحمد للتجارة', 'invoice_number' => 'SAL-500', 'type' => 'wholesale', 'status' => 'completed', 'subtotal' => 10, 'total' => 10, 'paid_amount' => 10]);
    $purchase = Purchase::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'supplier_id' => $party->id, 'reference_number' => 'PUR-500', 'total' => 10, 'paid_amount' => 10]);
    $receipt = Payment::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'party_id' => $party->id, 'created_by' => $this->user->id, 'type' => 'receipt', 'amount' => 5, 'payment_method' => 'cash', 'payment_date' => now(), 'voucher_number' => 'RV-500']);
    $payment = Payment::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'party_id' => $party->id, 'created_by' => $this->user->id, 'type' => 'payment', 'amount' => 5, 'payment_method' => 'cash', 'payment_date' => now(), 'voucher_number' => 'PV-500']);

    $downloads = [
        route('tenant.sale-invoices.pdf', ['orderId' => $order->id]) => 'فاتورة مبيعات أبو أحمد للتجارة - SAL-500.pdf',
        route('tenant.purchase-invoices.pdf', ['purchaseId' => $purchase->id]) => 'فاتورة مشتريات أبو أحمد للتجارة - PUR-500.pdf',
        route('tenant.vouchers.pdf', ['type' => 'receipt', 'paymentId' => $receipt->id]) => 'سند قبض أبو أحمد للتجارة - RV-500.pdf',
        route('tenant.vouchers.pdf', ['type' => 'payment', 'paymentId' => $payment->id]) => 'سند صرف أبو أحمد للتجارة - PV-500.pdf',
    ];

    foreach ($downloads as $url => $filename) {
        // Browsers use the UTF-8 file name; the plain "filename=" part is only an ASCII fallback.
        expect($this->get($url)->assertOk()->headers->get('content-disposition'))
            ->toContain("filename*=utf-8''".rawurlencode($filename));
    }
});

test('invoice prints show only total, discount, payment, previous and new balance', function (): void {
    $party = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'أبو أحمد', 'type' => 'customer', 'current_balance' => 150]);
    $order = Order::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'customer_id' => $party->id, 'customer_name' => 'أبو أحمد',
        'invoice_number' => 'SAL-900', 'type' => 'wholesale', 'status' => 'completed', 'subtotal' => 110, 'discount' => 10, 'total' => 100, 'paid_amount' => 40]);

    expect(InvoiceBalanceSummary::forOrder($order))->toBe([
        'total' => 110.0, 'discount' => 10.0, 'payment' => 40.0, 'previous_balance' => 90.0, 'new_balance' => 150.0,
    ]);

    $arabic = new Arabic;
    $html = view('pages.tenant.pos.partials.invoice-pdf', ['order' => $order->load('items.product'), 'storeName' => 'متجر'])->render();
    $summary = substr($html, strpos($html, 'data-invoice-balance-summary'));
    foreach (['الزبون', 'المجموع', 'الخصم', 'دفعة', 'رصيد سابق', 'رصيد جديد'] as $label) {
        expect($html)->toContain($arabic->utf8Glyphs($label, 150, false, true));
    }
    expect($summary)->toContain('110.00', '10.00', '40.00', '90.00', '150.00');
    foreach (['العميل', 'الإجمالي النهائي', 'المتبقي من الفاتورة', 'عدد الأصناف', 'إجمالي الكمية', 'شكراً لتعاملكم معنا'] as $removed) {
        expect($html)->not->toContain($arabic->utf8Glyphs($removed, 150, false, true));
    }

    Livewire::test('pages::tenant.sales.invoices')
        ->set('currentOrderId', $order->id)
        ->call('printCurrentInvoice')
        ->assertDispatched('print-sales-invoice', fn (string $event, array $params): bool => (float) $params['invoice']['summary']['previous_balance'] === 90.0
            && (float) $params['invoice']['summary']['new_balance'] === 150.0);
});

test('sales invoice pdf prints the customer without the cashier or the Telegram code, with light table headings', function (): void {
    $order = new Order(['invoice_number' => 'A1-509', 'type' => 'wholesale', 'customer_name' => 'الصوالحي', 'subtotal' => 10, 'total' => 10, 'discount' => 0, 'paid_amount' => 0]);
    $order->setRelation('items', collect());
    $order->setRelation('user', $this->user);

    $html = view('pages.tenant.pos.partials.invoice-pdf', ['order' => $order, 'storeName' => 'فانوس', 'telegramStartUrl' => 'https://t.me/bot?start=x', 'accountBalance' => 50])->render();
    $arabic = new Arabic;

    expect($html)->toContain($arabic->utf8Glyphs('الزبون', 150, false, true))
        ->not->toContain($arabic->utf8Glyphs('الكاشير', 150, false, true))
        ->not->toContain('data-invoice-telegram-qr')
        ->toContain('.items th { background: #e5e7eb; color: #111827;')
        ->toContain('.totals tr.final td.num { background: #e5e7eb;');
});

test('purchase invoice pdf is the same A4 grid with expiry date, category, bonus and quantity total', function (): void {
    $purchase = (object) ['reference_number' => 'PUR-10', 'invoice_date' => now()->toDateString(), 'created_at' => now(), 'total' => 45, 'paid_amount' => 0];
    $items = collect([(object) ['product_id' => 5, 'quantity' => 2, 'bonus_quantity' => 1, 'unit_cost' => 25, 'subtotal' => 50, 'expiry_date' => '2027-03-01',
        'product_name' => 'Tevaderm Cream', 'product_number' => '904', 'category_name' => 'ادوية']]);

    $html = view('pages.tenant.purchases.partials.invoice-pdf', ['purchase' => $purchase, 'items' => $items, 'supplierName' => 'المورد', 'storeName' => 'متجر', 'accountBalance' => 120])->render();
    $arabic = new Arabic;

    expect($html)->toContain('.items th, .items td { border: 1px solid')
        ->toContain('<td class="num">2027-03-01</td>')
        ->toContain($arabic->utf8Glyphs('ادوية', 18, false, true))
        ->toContain('data-pdf-bonus')
        ->toContain($arabic->utf8Glyphs('الخصم', 150, false, true))
        ->toContain('<td class="num">5.00</td>')
        ->toContain($arabic->utf8Glyphs('الرصيد الحالي', 150, false, true))
        ->and(substr($html, strpos($html, 'data-invoice-quantity-total')))->toContain('3.00');
});

test('returns pdf is the same A4 grid with category and quantity total', function (): void {
    $return = (object) ['invoice_number' => 'RET-1', 'reference_number' => null, 'created_at' => now(), 'subtotal' => 10, 'discount' => 0, 'tax_amount' => 0, 'total' => 10, 'paid_amount' => 0, 'notes' => null];
    $items = collect([(object) ['product_id' => 7, 'quantity' => -2, 'bonus_quantity' => 0, 'unit_price' => 5, 'total_price' => -10, 'name' => 'ALA 300 caps', 'product_number' => '5731', 'category_name' => 'ادوية']]);

    $html = view('pages.tenant.returns.partials.invoice-pdf', ['return' => $return, 'items' => $items, 'party' => null, 'branchName' => 'الفرع', 'kind' => 'sale', 'showTax' => false])->render();
    $arabic = new Arabic;

    expect($html)->toContain('.items th, .items td { border: 1px solid')
        ->toContain('ALA 300 caps')
        ->toContain($arabic->utf8Glyphs('ادوية', 18, false, true))
        ->toContain($arabic->utf8Glyphs('مردود مبيعات', 150, false, true))
        ->not->toContain($arabic->utf8Glyphs('الضريبة المضمنة', 150, false, true))
        ->and(substr($html, strpos($html, 'data-invoice-quantity-total')))->toContain('2.00');
});

test('sales invoice pdf is an A4 grid with category, bonus, line discount, tax and quantity total', function (): void {
    $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'ادوية']);
    $product = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'Hyperoil 30 ml gel tube', 'product_number' => '5935', 'category_id' => $category->id]);
    $order = new Order(['invoice_number' => 'SAL-A4', 'type' => 'wholesale', 'customer_name' => 'مستودع الوحدة', 'subtotal' => 100, 'tax_amount' => 16, 'total' => 116, 'discount' => 0, 'paid_amount' => 0]);
    $item = new OrderItem(['product_id' => $product->id, 'quantity' => 2, 'bonus_quantity' => 1, 'unit_price' => 50, 'discount' => 10, 'total_price' => 90]);
    $item->setRelation('product', $product->load('category'));
    $order->setRelation('items', collect([$item]));

    $html = view('pages.tenant.pos.partials.invoice-pdf', ['order' => $order, 'storeName' => 'MS'])->render();
    $arabic = new Arabic;

    expect($html)->toContain('size: A4')
        ->toContain('Hyperoil 30 ml gel tube')
        ->toContain($arabic->utf8Glyphs('ادوية', 18, false, true))
        ->toContain($arabic->utf8Glyphs('العملة', 150, false, true))
        ->toContain($arabic->utf8Glyphs('شيكل', 150, false, true))
        ->toContain('<td class="num">10.00</td>')
        ->toContain('data-invoice-tax')
        ->toContain($arabic->utf8Glyphs('المجموع شامل الضريبة', 150, false, true))
        ->toContain('<td class="num">100.00</td>')
        ->toContain('<td class="num">116.00</td>')
        ->toContain($arabic->utf8Glyphs('مجموع الكميات', 150, false, true))
        ->and(substr($html, strpos($html, 'data-invoice-quantity-total')))->toContain('3.00');
});
