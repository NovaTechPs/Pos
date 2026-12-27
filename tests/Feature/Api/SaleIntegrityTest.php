<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'Integrity tenant', 'is_active' => true]);
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'is_owner' => true, 'is_active' => true]);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Main']);
    $this->product = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'Coffee', 'cost_price' => 4]);
    $this->stock = BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'product_id' => $this->product->id, 'stock_quantity' => 20, 'retail_price' => 10, 'wholesale_price' => 8]);
    $this->payload = ['branch_id' => $this->branch->id, 'subtotal' => 20, 'total_amount' => 20,
        'items' => [['product_id' => $this->product->id, 'quantity' => 2, 'price' => 10]],
        'operation_uuid' => (string) Str::uuid()];
    $this->actingAs($this->user);
});

test('replayed checkout returns the original invoice without duplicating stock or payment', function (): void {
    $first = $this->postJson('/api/pos/orders', $this->payload)->assertCreated();
    $this->postJson('/api/pos/orders', $this->payload)->assertCreated()
        ->assertHeader('Idempotency-Replayed', 'true')->assertJsonPath('order.id', $first->json('order.id'));
    expect(Order::count())->toBe(1)->and(Payment::count())->toBe(0)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(18.0);
    $this->getJson('/api/sale-operations/'.$this->payload['operation_uuid'])->assertOk()
        ->assertJsonPath('result.order.id', $first->json('order.id'));
});

test('retail customer payments and balances stay consistent through checkout replay edit and deletion', function (?float $paid, string $status, string $partyType): void {
    $customer = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'Ledger customer',
        'type' => $partyType, 'is_active' => true, 'opening_balance' => 1470, 'current_balance' => 1470]);
    $payload = array_replace($this->payload, ['customer_id' => $customer->id]);
    if ($paid !== null) {
        $payload['paid_amount'] = $paid;
    }
    $actualPaid = $paid ?? 20.0;
    $balance = 1470 + $customer->saleBalanceDirection() * (20 - $actualPaid);
    $sale = $this->postJson('/api/pos/orders', $payload)->assertCreated()
        ->assertJsonPath('order.paid_amount', fn ($amount): bool => (float) $amount === $actualPaid)
        ->assertJsonPath('order.payment_status', $status);
    $this->postJson('/api/pos/orders', $payload)->assertCreated()->assertHeader('Idempotency-Replayed', 'true');
    expect((float) $customer->fresh()->current_balance)->toBe((float) $balance)
        ->and((float) $customer->payments()->sum('amount'))->toBe($actualPaid)
        ->and(Payment::count())->toBe($actualPaid > 0 ? 1 : 0);
    $this->getJson('/api/parties/'.$customer->id.'/statement?branch_id='.$this->branch->id.'&from='.now()->toDateString().'&to='.now()->toDateString())
        ->assertOk()->assertJsonCount($actualPaid > 0 ? 2 : 1, 'transactions');

    $payload['operation_uuid'] = (string) Str::uuid();
    $payload['invoice_id'] = $sale->json('order.id');
    $payload['paid_amount'] = 5;
    $this->postJson('/api/pos/orders', $payload)->assertCreated();
    expect((float) $customer->fresh()->current_balance)->toBe(1470.0 + $customer->saleBalanceDirection() * 15)
        ->and((float) $customer->payments()->sum('amount'))->toBe(5.0);
    $this->deleteJson('/api/pos/invoices/'.$sale->json('order.id'))->assertSuccessful();
    expect((float) $customer->fresh()->current_balance)->toBe(1470.0)
        ->and($customer->payments()->count())->toBe(0);
})->with([
    'legacy full payment' => [null, 'paid', 'customer'],
    'full payment' => [20.0, 'paid', 'customer'],
    'partial payment' => [7.0, 'partial', 'customer'],
    'credit sale' => [0.0, 'unpaid', 'customer'],
    'supplier sale' => [7.0, 'partial', 'supplier'],
]);

test('retail checkout keeps a customer overpayment as credit and reverses it on edit', function (): void {
    $customer = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'Overpay customer',
        'type' => 'customer', 'is_active' => true, 'current_balance' => 100]);
    $payload = array_replace($this->payload, ['customer_id' => $customer->id, 'paid_amount' => 130]);
    $sale = $this->postJson('/api/pos/orders', $payload)->assertCreated()
        ->assertJsonPath('order.paid_amount', 20)
        ->assertJsonPath('order.collected_amount', 130)
        // The receipt prints «دفعة / رصيد سابق / رصيد جديد» from the reply.
        ->assertJsonPath('order.previous_balance', 100)
        ->assertJsonPath('order.current_balance', '-10.00');
    $id = $sale->json('order.id');
    expect((float) $customer->fresh()->current_balance)->toBe(-10.0)
        ->and(Payment::count())->toBe(1)
        ->and((float) Payment::sum('amount'))->toBe(130.0);
    $invoice = $this->getJson('/api/pos/invoices?branch_id='.$this->branch->id.'&search='.$sale->json('order.invoice_number'))->assertOk();
    expect((float) $invoice->json('order.collected_amount'))->toBe(130.0);

    $edit = array_replace($payload, ['invoice_id' => $id, 'paid_amount' => 5, 'operation_uuid' => (string) Str::uuid()]);
    $this->postJson('/api/pos/orders', $edit)->assertCreated();
    expect((float) $customer->fresh()->current_balance)->toBe(115.0)
        ->and(Payment::count())->toBe(1)
        ->and((float) Payment::sum('amount'))->toBe(5.0);
});

test('POS invoice receipt can be updated without replacing its invoice lines', function (): void {
    $customer = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'Receipt customer',
        'type' => 'customer', 'is_active' => true, 'current_balance' => 100]);
    $order = $this->postJson('/api/pos/orders', array_replace($this->payload, [
        'customer_id' => $customer->id,
        'paid_amount' => 5,
    ]))->assertCreated()->json('order');

    $this->patchJson('/api/pos/invoices/'.$order['id'].'/receipt', [
        'branch_id' => $this->branch->id,
        'customer_id' => $customer->id,
        'amount' => 30,
        'payment_method' => 'card',
        'payment_date' => '2026-11-09',
        'notes' => 'تم التعديل من الفاتورة',
    ])->assertOk()
        ->assertJsonPath('order.id', $order['id'])
        ->assertJsonPath('order.collected_amount', 30)
        ->assertJsonPath('voucher.amount', '30.00')
        ->assertJsonPath('voucher.notes', 'تم التعديل من الفاتورة');

    expect((float) Order::find($order['id'])->paid_amount)->toBe(20.0)
        ->and((float) $customer->fresh()->current_balance)->toBe(90.0)
        ->and(Payment::query()->where('order_id', $order['id'])->count())->toBe(1);
    $this->postJson('/api/pos/orders', array_replace($this->payload, [
        'customer_id' => $customer->id,
        'invoice_id' => $order['id'],
        'paid_amount' => 30,
        'payment_method' => 'card',
        'operation_uuid' => (string) Str::uuid(),
    ]))->assertCreated();
    $receipt = Payment::query()->where('order_id', $order['id'])->sole();
    expect($receipt->notes)->toBe('تم التعديل من الفاتورة')->and($receipt->payment_date->toDateString())->toBe('2026-11-09');
    $this->getJson('/api/pos/invoices?branch_id='.$this->branch->id.'&search='.$order['invoice_number'])
        ->assertOk()->assertJsonPath('order.linked_receipt.amount', '30.00');
});

test('retail checkout rejects invalid payments without changing the ledger', function (mixed $paid, bool $withCustomer, string $field): void {
    $payload = array_replace($this->payload, ['paid_amount' => $paid]);
    if ($withCustomer) {
        $customer = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'Customer', 'type' => 'customer', 'is_active' => true]);
        $payload['customer_id'] = $customer->id;
    }
    $this->postJson('/api/pos/orders', $payload)->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(Order::count())->toBe(0)->and(Payment::count())->toBe(0)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(20.0);
})->with([
    [-1, true, 'paid_amount'],
    [1000000000, true, 'paid_amount'],
    ['invalid', true, 'paid_amount'],
    [5, false, 'customer_id'],
]);

test('retail checkout batches product and stock reads without changing the ledger', function (bool $customerPricing): void {
    $pricingBranch = $customerPricing ? Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Customer prices']) : $this->branch;
    $payload = $this->payload;
    $payload['items'] = [];
    if ($customerPricing) {
        $customer = Party::create(['tenant_id' => $this->tenant->id, 'branch_id' => $pricingBranch->id,
            'name' => 'Pricing customer', 'type' => 'customer', 'is_active' => true]);
        $payload['customer_id'] = $customer->id;
    }
    $stocks = [];
    for ($i = 0; $i < 12; $i++) {
        $product = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'Batch '.$i, 'cost_price' => 4]);
        $stocks[] = BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
            'product_id' => $product->id, 'stock_quantity' => 20, 'retail_price' => 10]);
        if ($customerPricing) {
            BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $pricingBranch->id,
                'product_id' => $product->id, 'stock_quantity' => 5, 'retail_price' => 12]);
        }
        // A customer from another branch still pays the selling branch price.
        $payload['items'][] = ['product_id' => $product->id, 'quantity' => 2, 'price' => 10];
    }
    $payload['subtotal'] = $payload['total_amount'] = 240;
    $reads = ['products' => 0, 'branch_products' => 0];
    DB::listen(function (QueryExecuted $query) use (&$reads): void {
        foreach (array_keys($reads) as $table) {
            if (preg_match('/^select .*from ["`]'.$table.'["`]/i', $query->sql)) {
                $reads[$table]++;
            }
        }
    });
    $sale = $this->postJson('/api/pos/orders', $payload)->assertCreated()
        ->assertJsonCount(12, 'order.items')->assertJsonPath('order.total', $payload['total_amount']);
    expect($reads['products'])->toBeLessThanOrEqual(2)
        ->and($reads['branch_products'])->toBeLessThanOrEqual(1);
    foreach ($stocks as $stock) {
        expect((float) $stock->fresh()->stock_quantity)->toBe(18.0);
    }
    expect((float) Payment::where('order_id', $sale->json('order.id'))->sum('amount'))
        ->toBe($customerPricing ? (float) $payload['total_amount'] : 0.0);
})->with([false, true]);

test('zero total checkout completes without inserting a zero value payment', function (bool $freeProduct): void {
    // Only SQLite needs the trigger: its payments table lost the check when a later migration rebuilt it.
    if (DB::getDriverName() === 'sqlite') {
        DB::statement("CREATE TRIGGER reject_zero_payment BEFORE INSERT ON payments WHEN NEW.amount <= 0 BEGIN SELECT RAISE(ABORT, 'payments_amount_check'); END");
    }
    expect(fn () => Payment::create(['tenant_id' => $this->tenant->id, 'type' => 'receipt', 'voucher_number' => 'ZERO', 'amount' => 0,
        'payment_date' => now(), 'payment_method' => 'cash']))->toBeRefusedByDatabase('payments_amount_check');
    $payload = $this->payload;
    if ($freeProduct) {
        $this->stock->update(['retail_price' => 0]);
        $payload['items'][0]['price'] = 0;
        $payload['subtotal'] = 0;
    } else {
        $payload['discount'] = 20;
    }
    $payload['total_amount'] = 0;
    $first = $this->postJson('/api/pos/orders', $payload)->assertCreated();
    $this->postJson('/api/pos/orders', $payload)->assertCreated()
        ->assertJsonPath('order.id', $first->json('order.id'));
    expect(Order::count())->toBe(1)->and(Payment::count())->toBe(0)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(18.0);
})->with([true, false]);

test('an operation key cannot be reused with another payload or by another user', function (): void {
    $this->postJson('/api/pos/orders', $this->payload)->assertCreated();
    $this->postJson('/api/pos/orders', array_replace($this->payload, ['discount' => 1]))->assertConflict();
    $other = User::factory()->create(['tenant_id' => $this->tenant->id, 'is_owner' => true]);
    $this->actingAs($other)->postJson('/api/pos/orders', $this->payload)->assertConflict();
    $this->getJson('/api/sale-operations/'.$this->payload['operation_uuid'])->assertNotFound();
});

test('a rejected checkout does not reserve an operation key or mutate stock', function (): void {
    $this->postJson('/api/pos/orders', array_replace($this->payload, ['total_amount' => 1]))->assertUnprocessable();
    expect(Order::count())->toBe(0)->and((float) $this->stock->fresh()->stock_quantity)->toBe(20.0);
    $this->postJson('/api/pos/orders', $this->payload)->assertCreated();
});

test('a held invoice is updated and converted atomically without a second invoice', function (): void {
    $held = $this->postJson('/api/pos/held', $this->payload)->assertCreated()->json('order.id');
    $updated = array_replace($this->payload, ['held_order_id' => $held, 'operation_uuid' => (string) Str::uuid()]);
    $this->postJson('/api/pos/held', $updated)->assertCreated()->assertJsonPath('order.id', $held);
    expect(Order::count())->toBe(1)->and((float) $this->stock->fresh()->stock_quantity)->toBe(20.0);
    $sale = array_replace($updated, ['operation_uuid' => (string) Str::uuid()]);
    $this->postJson('/api/pos/orders', $sale)->assertCreated()->assertJsonPath('order.id', $held)
        ->assertJsonPath('order.status', 'completed');
    $this->postJson('/api/pos/orders', array_replace($sale, ['operation_uuid' => (string) Str::uuid()]))->assertNotFound();
    expect(Order::count())->toBe(1)->and((float) $this->stock->fresh()->stock_quantity)->toBe(18.0);
});

test('a held invoice completed days later is dated the day it was sold', function (): void {
    $this->travelTo(now()->setDate(2026, 12, 3)->setTime(10, 29));
    $held = $this->postJson('/api/pos/held', $this->payload)->assertCreated()->json('order.id');
    // Held on Thursday, sold on Saturday.
    $this->travelTo(now()->setDate(2026, 12, 5)->setTime(13, 10));
    $sale = array_replace($this->payload, ['held_order_id' => $held, 'operation_uuid' => (string) Str::uuid()]);
    $this->postJson('/api/pos/orders', $sale)->assertCreated()->assertJsonPath('order.id', $held);
    expect(Order::query()->sole()->created_at->format('Y-m-d H:i'))->toBe('2026-12-05 13:10');
});

test('catalog prices a customer from another branch at the selling branch', function (): void {
    $otherBranch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Other']);
    $customer = Party::create(['tenant_id' => $this->tenant->id, 'branch_id' => $otherBranch->id,
        'name' => 'Customer', 'type' => 'customer', 'is_active' => true]);
    BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $otherBranch->id,
        'product_id' => $this->product->id, 'retail_price' => 12]);
    $this->getJson('/api/pos/products?branch_id='.$this->branch->id.'&customer_id='.$customer->id)
        ->assertOk()->assertJsonPath('categories.0.products.0.pricing_branch_id', $this->branch->id)
        ->assertJsonPath('categories.0.products.0.branches.0.id', $this->branch->id)
        ->assertJsonCount(1, 'categories.0.products.0.branches');
});

test('return uses the original line and refunds the discounted amount only once', function (): void {
    $sale = $this->postJson('/api/pos/orders', array_replace($this->payload, ['discount' => 4, 'total_amount' => 16]))
        ->assertCreated()->json('order');
    $this->getJson('/api/orders/invoice/'.$sale['invoice_number'])->assertOk()
        ->assertJsonPath('order.items.0.remaining_quantity', 2)->assertJsonPath('order.items.0.refund_unit_price', 8);
    $payload = ['branch_id' => $this->branch->id, 'original_order_id' => $sale['id'], 'subtotal' => 10, 'total_amount' => 8,
        'operation_uuid' => (string) Str::uuid(),
        'items' => [['product_id' => $this->product->id, 'original_order_item_id' => $sale['items'][0]['id'], 'quantity' => 1, 'price' => 10]]];
    $this->postJson('/api/orders/returns', $payload)->assertCreated()->assertJsonPath('return_order.total', -8);
    $this->postJson('/api/orders/returns', $payload)->assertCreated();
    $this->getJson('/api/orders/invoice/'.$sale['invoice_number'])->assertOk()->assertJsonPath('order.items.0.remaining_quantity', 1);
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(19.0);
});

test('wholesale credit requires a customer and keyed retries do not repeat the sale', function (): void {
    $payload = ['branch_id' => $this->branch->id, 'items' => [['product_id' => $this->product->id, 'quantity' => 2]],
        'paid_amount' => 0, 'payment_method' => 'cash', 'operation_uuid' => (string) Str::uuid()];
    $this->postJson('/api/wholesale/orders', $payload)->assertUnprocessable()->assertJsonValidationErrors('customer_id');
    $payload['paid_amount'] = 16;
    $first = $this->postJson('/api/wholesale/orders', $payload)->assertCreated();
    $this->postJson('/api/wholesale/orders', $payload)->assertCreated()->assertJsonPath('order.id', $first->json('order.id'));
    expect(Order::count())->toBe(1)->and((float) $this->stock->fresh()->stock_quantity)->toBe(18.0);
});

test('summary includes wholesale and returns costs without counting refunds as expenses', function (): void {
    $sale = $this->postJson('/api/pos/orders', $this->payload)->assertCreated()->json('order');
    $this->postJson('/api/orders/returns', ['branch_id' => $this->branch->id, 'original_order_id' => $sale['id'],
        'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'price' => 10]]])->assertCreated();
    $this->postJson('/api/wholesale/orders', ['branch_id' => $this->branch->id, 'paid_amount' => 8, 'payment_method' => 'cash',
        'items' => [['product_id' => $this->product->id, 'quantity' => 1]]])->assertCreated();
    Payment::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'type' => 'payment',
        'voucher_number' => 'EXP-test', 'amount' => 2, 'payment_method' => 'cash', 'payment_date' => now()]);
    $this->getJson('/api/reports/summary?branch_id='.$this->branch->id)->assertOk()
        ->assertJsonPath('summary.total_sales_count', 2)->assertJsonPath('summary.net_revenue', 18)
        ->assertJsonPath('summary.total_expenses', 2)->assertJsonPath('summary.gross_profit', 10)
        ->assertJsonPath('summary.net_profit_estimate', 8);
});

test('a credit return reduces outstanding customer debt before refunding cash', function (): void {
    $customer = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'Credit customer', 'type' => 'customer', 'is_active' => true]);
    $sale = $this->postJson('/api/wholesale/orders', ['branch_id' => $this->branch->id, 'customer_id' => $customer->id,
        'paid_amount' => 4, 'payment_method' => 'cash', 'items' => [['product_id' => $this->product->id, 'quantity' => 2]]])
        ->assertCreated()->json('order');
    expect((float) $customer->fresh()->current_balance)->toBe(12.0);
    $payload = ['branch_id' => $this->branch->id, 'original_order_id' => $sale['id'],
        'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'price' => 8]]];
    $this->postJson('/api/orders/returns', $payload)->assertCreated()->assertJsonPath('return_order.paid_amount', 0);
    expect((float) $customer->fresh()->current_balance)->toBe(4.0);
    $this->postJson('/api/orders/returns', $payload)->assertCreated()->assertJsonPath('return_order.paid_amount', -4);
    expect((float) $customer->fresh()->current_balance)->toBe(0.0);
    $this->postJson('/api/orders/returns', $payload)->assertUnprocessable();
});

test('report dates are validated and filter sales consistently', function (): void {
    $this->postJson('/api/pos/orders', $this->payload)->assertCreated();
    $prefix = '/api/reports/summary?branch_id='.$this->branch->id;
    $this->getJson($prefix.'&from=2020-01-01&to=2020-01-02')->assertOk()->assertJsonPath('summary.total_sales_count', 0);
    $this->getJson($prefix.'&from=2026-02-01&to=2026-01-01')->assertUnprocessable();
    $this->getJson($prefix.'&from=not-a-date')->assertUnprocessable();
});

test('paid and gift lines of one product keep separate prices stock and gift identity', function (): void {
    $payload = array_replace($this->payload, [
        'notes' => 'هدية للزبون',
        'items' => [
            ['product_id' => $this->product->id, 'quantity' => 2, 'price' => 10],
            ['product_id' => $this->product->id, 'quantity' => 1, 'price' => 99, 'is_gift' => true],
        ],
    ]);
    $sale = $this->postJson('/api/pos/orders', $payload)->assertCreated()
        ->assertJsonPath('order.notes', 'هدية للزبون')
        ->assertJsonPath('order.items.1.is_gift', true)->json('order');
    expect((float) $sale['items'][1]['unit_price'])->toBe(0.0)
        ->and((float) $sale['total'])->toBe(20.0)
        ->and((float) $sale['total_cost'])->toBe(12.0)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(17.0);
    $this->postJson('/api/pos/orders', $payload)->assertCreated()->assertJsonPath('order.id', $sale['id']);
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(17.0);
});

test('combined paid and gift quantity cannot oversell a product', function (): void {
    $payload = array_replace($this->payload, [
        'items' => [
            ['product_id' => $this->product->id, 'quantity' => 2, 'price' => 10],
            ['product_id' => $this->product->id, 'quantity' => 19, 'price' => 0, 'is_gift' => true],
        ],
    ]);
    $this->postJson('/api/pos/orders', $payload)->assertUnprocessable();
    expect(Order::count())->toBe(0)->and((float) $this->stock->fresh()->stock_quantity)->toBe(20.0);
});

test('held invoice preserves paid and gift lines when converted into a sale', function (): void {
    $payload = array_replace($this->payload, [
        'items' => [
            ['product_id' => $this->product->id, 'quantity' => 2, 'price' => 10],
            ['product_id' => $this->product->id, 'quantity' => .5, 'price' => 0, 'is_gift' => true],
        ],
    ]);
    $held = $this->postJson('/api/pos/held', $payload)->assertCreated()
        ->assertJsonPath('order.items.1.is_gift', true)->json('order.id');
    $payload['held_order_id'] = $held;
    $payload['operation_uuid'] = (string) Str::uuid();
    $this->postJson('/api/pos/orders', $payload)->assertCreated()->assertJsonPath('order.id', $held)
        ->assertJsonPath('order.items.1.is_gift', true);
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(17.5)->and(Order::count())->toBe(1);
});

test('invoice editing replaces items and payment without changing its identity or doubling stock', function (): void {
    $original = $this->postJson('/api/pos/orders', $this->payload)->assertCreated()->json('order');
    $payload = array_replace($this->payload, ['invoice_id' => $original['id'], 'operation_uuid' => (string) Str::uuid(),
        'items' => [['product_id' => $this->product->id, 'quantity' => 3, 'price' => 10]], 'subtotal' => 30, 'total_amount' => 35,
        'delivery_fee' => 5, 'notes' => 'edited']);
    $this->postJson('/api/pos/orders', $payload)->assertCreated()->assertJsonPath('order.id', $original['id'])
        ->assertJsonPath('order.invoice_number', $original['invoice_number'])->assertJsonPath('order.notes', 'edited');
    $this->postJson('/api/pos/orders', $payload)->assertCreated();
    expect(Order::count())->toBe(1)->and(Payment::count())->toBe(0)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(17.0);
});

test('invalid invoice edit rolls back its stock reversal and payment removal', function (): void {
    $original = $this->postJson('/api/pos/orders', $this->payload)->assertCreated()->json('order');
    $this->postJson('/api/pos/orders', array_replace($this->payload, [
        'invoice_id' => $original['id'], 'operation_uuid' => (string) Str::uuid(), 'total_amount' => 999,
    ]))->assertUnprocessable();
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(18.0)->and(Payment::count())->toBe(0)
        ->and((float) Order::first()->total)->toBe(20.0);
});

test('invoice navigation searches and moves in both directions within the branch', function (): void {
    $one = $this->postJson('/api/pos/orders', $this->payload)->assertCreated()->json('order');
    $two = $this->postJson('/api/pos/orders', array_replace($this->payload, ['operation_uuid' => (string) Str::uuid()]))->assertCreated()->json('order');
    $base = '/api/pos/invoices?branch_id='.$this->branch->id;
    $this->getJson($base)->assertOk()->assertJsonPath('order.id', $two['id']);
    $this->getJson($base.'&before='.$two['id'])->assertOk()->assertJsonPath('order.id', $one['id']);
    $this->getJson($base.'&after='.$one['id'])->assertOk()->assertJsonPath('order.id', $two['id']);
    $this->getJson($base.'&search='.$one['invoice_number'])->assertOk()->assertJsonPath('order.id', $one['id']);
});

test('invoice navigation also walks web and wholesale sales invoices, marking which ones the POS can edit', function (): void {
    $pos = $this->postJson('/api/pos/orders', $this->payload)->assertCreated()->json('order');
    $web = Order::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'invoice_number' => 'WEB-SALE-1',
        'type' => 'wholesale', 'status' => 'completed', 'subtotal' => 15, 'total' => 15, 'paid_amount' => 0]);
    $base = '/api/pos/invoices?branch_id='.$this->branch->id;
    $this->getJson($base)->assertOk()->assertJsonPath('order.id', $web->id)->assertJsonPath('order.editable_in_pos', false);
    $this->getJson($base.'&before='.$web->id)->assertOk()->assertJsonPath('order.id', $pos['id'])->assertJsonPath('order.editable_in_pos', true);
});

test('deleting an invoice restores stock and removes its payment only once', function (): void {
    $order = $this->postJson('/api/pos/orders', $this->payload)->assertCreated()->json('order');
    $this->deleteJson('/api/pos/invoices/'.$order['id'])->assertOk();
    $this->deleteJson('/api/pos/invoices/'.$order['id'])->assertNotFound();
    expect(Order::count())->toBe(0)->and(Payment::count())->toBe(0)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(20.0);
});

test('catalog and checkout apply branch bundle offers while gifts stay free', function (): void {
    $this->stock->update(['offer_quantity' => 3, 'offer_price' => 25]);
    $this->getJson('/api/pos/products?branch_id='.$this->branch->id)->assertOk()
        ->assertJsonPath('pos_line_contract_version', 2);
    $payload = array_replace($this->payload, ['subtotal' => 25, 'total_amount' => 25,
        'items' => [
            ['product_id' => $this->product->id, 'quantity' => 3, 'price' => 10, 'use_offer' => true],
            ['product_id' => $this->product->id, 'quantity' => 1, 'price' => 0, 'is_gift' => true],
        ],
    ]);
    $sale = $this->postJson('/api/pos/orders', $payload)->assertCreated()->json('order');
    expect((float) $sale['items'][0]['total_price'])->toBe(25.0)
        ->and((float) $sale['items'][0]['unit_price'])->toBe(10.0)
        ->and((float) $sale['total'])->toBe(25.0)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(16.0);
    $found = $this->getJson('/api/orders/invoice/'.$sale['invoice_number'])->assertOk()->json('order');
    expect((float) $found['items'][0]['refund_unit_price'])->toBe(25 / 3)
        ->and((float) $found['items'][1]['refund_unit_price'])->toBe(0.0);
    $this->postJson('/api/orders/returns', ['branch_id' => $this->branch->id, 'original_order_id' => $sale['id'],
        'items' => [['product_id' => $this->product->id, 'original_order_item_id' => $sale['items'][0]['id'],
            'quantity' => 3, 'price' => 25 / 3]]])->assertCreated()->assertJsonPath('return_order.total', -25);
});

test('held offers retain their exact total on restoration and checkout', function (): void {
    $this->stock->update(['offer_quantity' => 3, 'offer_price' => 25]);
    $payload = array_replace($this->payload, ['subtotal' => 25, 'total_amount' => 25,
        'items' => [['product_id' => $this->product->id, 'quantity' => 3, 'price' => 10, 'use_offer' => true]],
    ]);
    $held = $this->postJson('/api/pos/held', $payload)->assertCreated()->json('order');
    expect((float) $held['items'][0]['total_price'])->toBe(25.0)
        ->and((float) $held['items'][0]['offer_price'])->toBe(25.0);
    $payload['held_order_id'] = $held['id'];
    $payload['operation_uuid'] = (string) Str::uuid();
    $this->postJson('/api/pos/orders', $payload)->assertCreated()->assertJsonPath('order.id', $held['id']);
});

test('unified stock invoice edits and deletion reverse quantities into their original branches', function (): void {
    TenantSetting::setBool($this->tenant->id, 'unified_stock', true);
    $other = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Warehouse']);
    $otherStock = BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $other->id, 'product_id' => $this->product->id, 'stock_quantity' => 10, 'retail_price' => 10]);
    $this->stock->update(['stock_quantity' => 1]);
    $original = $this->postJson('/api/pos/orders', $this->payload)->assertCreated()->json('order');
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(0.0)->and((float) $otherStock->fresh()->stock_quantity)->toBe(9.0);
    $edit = array_replace($this->payload, ['invoice_id' => $original['id'], 'operation_uuid' => (string) Str::uuid(), 'items' => [['product_id' => $this->product->id, 'quantity' => 3, 'price' => 10]], 'subtotal' => 30, 'total_amount' => 30]);
    $this->postJson('/api/pos/orders', $edit)->assertCreated();
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(0.0)->and((float) $otherStock->fresh()->stock_quantity)->toBe(8.0);
    $this->deleteJson('/api/pos/invoices/'.$original['id'])->assertOk();
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(1.0)->and((float) $otherStock->fresh()->stock_quantity)->toBe(10.0);
});

test('catalog exposes separate local and shared stock only when sharing is enabled', function (bool $enabled): void {
    TenantSetting::setBool($this->tenant->id, 'unified_stock', $enabled);
    $other = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Shared warehouse']);
    BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $other->id,
        'product_id' => $this->product->id, 'stock_quantity' => 5, 'retail_price' => 10]);
    $data = $this->getJson('/api/pos/products?branch_id='.$this->branch->id)->assertOk()->json('categories');
    $product = collect($data)->pluck('products')->flatten(1)->firstWhere('id', $this->product->id);
    expect((float) $product['stock_quantity'])->toBe(20.0)
        ->and($product['shared_stock_quantity'])->toBe($enabled ? 25 : null);
})->with([true, false]);

test('catalog sends recent sales and stock across every branch for search ranking', function (): void {
    $other = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Second store']);
    BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $other->id,
        'product_id' => $this->product->id, 'stock_quantity' => 5, 'retail_price' => 10]);
    $this->postJson('/api/pos/orders', $this->payload)->assertCreated();
    $data = $this->getJson('/api/pos/products?branch_id='.$this->branch->id)->assertOk()->json('categories');
    $product = collect($data)->pluck('products')->flatten(1)->firstWhere('id', $this->product->id);
    expect((float) $product['sold_quantity'])->toBe(2.0)
        ->and((float) $product['total_stock_quantity'])->toBe(23.0);
    $wholesale = $this->getJson('/api/wholesale/products?branch_id='.$this->branch->id)->assertOk()->json('products');
    expect((float) $wholesale[0]['sold_quantity'])->toBe(2.0)
        ->and((float) $wholesale[0]['total_stock_quantity'])->toBe(23.0);
});

test('retail can sell to a supplier without changing its classification or balance for a paid sale', function (): void {
    $party = Party::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'name' => 'Supplier buyer', 'type' => 'supplier', 'is_active' => true, 'current_balance' => 100]);
    $payload = array_replace($this->payload, ['customer_id' => $party->id]);
    $this->postJson('/api/pos/orders', $payload)->assertCreated()->assertJsonPath('order.customer_id', $party->id);
    expect($party->fresh()->type)->toBe('supplier')->and((float) $party->fresh()->current_balance)->toBe(100.0);
});

test('the newest invoices come in one call, as the single invoice, for browsing without internet', function (): void {
    $ids = [];
    foreach ([1, 2, 3] as $quantity) {
        $payload = array_replace($this->payload, ['operation_uuid' => (string) Str::uuid(),
            'subtotal' => 10 * $quantity, 'total_amount' => 10 * $quantity,
            'items' => [['product_id' => $this->product->id, 'quantity' => $quantity, 'price' => 10]]]);
        $ids[] = $this->postJson('/api/pos/orders', $payload)->assertCreated()->json('order.id');
    }

    $recent = $this->getJson('/api/pos/invoices/recent?branch_id='.$this->branch->id.'&limit=2')->assertOk();
    expect($recent->json('orders.*.id'))->toBe([$ids[2], $ids[1]]);
    $single = $this->getJson('/api/pos/invoices?branch_id='.$this->branch->id.'&search='.$ids[2])->assertOk()->json('order');
    expect(array_keys($recent->json('orders.0')))->toEqualCanonicalizing(array_keys($single))
        ->and($recent->json('orders.0.items.0.product.name'))->toBe('Coffee')
        ->and($recent->json('orders.0.editable_in_pos'))->toBeTrue();

    $this->getJson('/api/pos/invoices/recent?branch_id='.$this->branch->id.'&limit=301')->assertUnprocessable();
});
