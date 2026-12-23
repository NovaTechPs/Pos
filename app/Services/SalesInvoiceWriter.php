<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Party;
use App\Models\Payment;
use App\Models\TenantSetting;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saves, settles and deletes a sales invoice for the cashier app exactly as the web «فواتير المبيعات»
 * page does (saveInvoice, saveSettlementVoucher, deleteInvoice): a wholesale-type invoice with bonus
 * units and the tax included in its prices, its quantities taken from the branch stock, a payment
 * made with it kept as a receipt voucher, and the customer's balance moved by what stays unpaid.
 */
class SalesInvoiceWriter
{
    /**
     * @param  array{branch_id: int, customer_id: int, order_id?: int|null, customer_order_id?: int|null, restore_order_id?: int|null, invoice_date?: string|null,
     *     discount?: float|null, tax_percent?: float|null, paid_amount?: float|null, payment_method?: string|null,
     *     notes?: string|null, items: list<array{product_id: int, quantity: float, price: float, cost?: float|null,
     *     bonus?: float|null, discount?: float|null, total?: float|null}>}  $data
     */
    public function save(User $user, array $data, ?CarbonInterface $soldAt = null): Order
    {
        $tenantId = (int) $user->tenant_id;
        $branchId = (int) $data['branch_id'];
        $editingId = ! empty($data['order_id']) ? (int) $data['order_id'] : null;
        $cart = array_values(array_filter($data['items'], fn (array $item): bool => (float) $item['quantity'] > 0));
        if ($cart === []) {
            throw ValidationException::withMessages(['items' => 'أضف مادة واحدة على الأقل إلى الفاتورة.']);
        }
        $customer = Party::query()->where('tenant_id', $tenantId)
            ->whereIn('type', ['customer', 'supplier', 'both'])->where('is_active', true)->find((int) $data['customer_id']);
        if (! $customer) {
            throw ValidationException::withMessages(['customer_id' => 'لا يمكن حفظ فاتورة المبيعات بدون اسم الزبون.']);
        }
        // A line sent without its cost (the cashier may not see costs) costs what the product costs now.
        $costs = DB::table('products')->where('tenant_id', $tenantId)
            ->whereIn('id', array_map(fn (array $item): int => (int) $item['product_id'], $cart))->pluck('cost_price', 'id');
        // An edited line sent without its cost keeps the cost it was sold at.
        $savedCosts = $editingId ? DB::table('order_items')->where('order_id', $editingId)->pluck('cost_price', 'product_id') : collect();
        foreach ($cart as &$item) {
            if (! $costs->has((int) $item['product_id'])) {
                throw ValidationException::withMessages(['items' => 'إحدى مواد الفاتورة غير موجودة.']);
            }
            $item['cost'] = (float) ($item['cost'] ?? $savedCosts[(int) $item['product_id']] ?? $costs[(int) $item['product_id']]);
        }
        unset($item);
        $invoiceDate = Date::parse($data['invoice_date'] ?? ($soldAt ?? now()))->toDateString();
        $taxPercent = TenantSetting::getBool($tenantId, 'show_tax', true) ? max(0, (float) ($data['tax_percent'] ?? 16)) : 0.0;
        $totals = $this->totals($cart, (float) ($data['discount'] ?? 0), $taxPercent);
        $paidAmount = round(max(0, (float) ($data['paid_amount'] ?? 0)), 2);
        $notes = trim((string) ($data['notes'] ?? ''));

        return DB::transaction(function () use ($user, $tenantId, $branchId, $editingId, $cart, $customer, $invoiceDate,
            $taxPercent, $totals, $paidAmount, $notes, $data, $soldAt): Order {
            $oldCustomerId = null;
            $oldOutstanding = 0.0;
            $columns = [
                'customer_id' => $customer->id,
                'customer_name' => $customer->name,
                'customer_phone' => $customer->phone,
                'customer_address' => $customer->address,
                'invoice_date' => $invoiceDate,
                'type' => 'wholesale',
                'sale_kind' => 'retail',
                'status' => 'completed',
                'subtotal' => $totals['subtotal'],
                'tax_amount' => $totals['tax'],
                'tax_percent' => $taxPercent,
                'discount_type' => 'fixed',
                'discount_rate' => 0,
                'discount' => $totals['discount'],
                'total' => $totals['total'],
                'total_cost' => $totals['total_cost'],
                'total_profit' => $totals['profit'],
                'notes' => $notes !== '' ? $notes : null,
            ];

            if ($editingId) {
                $order = Order::query()->where('tenant_id', $tenantId)->whereKey($editingId)->lockForUpdate()->first();
                if (! $order) {
                    throw ValidationException::withMessages(['order_id' => 'الفاتورة المطلوب تعديلها غير موجودة.']);
                }
                abort_unless($this->mayChange($user, $order), 403, DataScope::refusal('sales'));
                if ($order->type !== 'wholesale') {
                    throw ValidationException::withMessages(['order_id' => 'عدّل فاتورة نقطة البيع من جهاز نقطة البيع المرتبط بها.']);
                }
                // The edited invoice gives back what it took before taking its new quantities.
                app(BranchStockAllocator::class)->reverseRecorded($order);

                $oldCustomerId = $order->customer_id ? (int) $order->customer_id : null;
                $oldReceipts = $this->receipts($tenantId, $order->id);
                $oldOutstanding = max(0, abs((float) $order->total) - (float) $order->delivery_fee) - $oldReceipts;
                $paid = $oldReceipts > 0
                    ? min((float) $totals['total'], $oldReceipts)
                    : min((float) $order->total, (float) $order->paid_amount);
                $order->update($columns + [
                    'branch_id' => $branchId,
                    'paid_amount' => $paid,
                    'payment_status' => $paid >= $totals['total'] ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid'),
                    'delivery_fee' => 0,
                    'delivery_party_id' => null,
                ]);
                $order->items()->delete();
            } else {
                // A deleted invoice brought back from the bin takes its own number once its original is gone.
                $restoredNumber = null;
                if (! empty($data['restore_order_id'])) {
                    $bin = app(DeletedInvoiceBin::class);
                    $deleted = $bin->trashedOrder($user, $tenantId, (int) $data['restore_order_id'], 'sale')
                        ?? throw ValidationException::withMessages(['restore_order_id' => 'الفاتورة المحذوفة استُرجعت من قبل أو لم تعد في سلة المحذوفات.']);
                    $restoredNumber = (string) $deleted->invoice_number;
                    $bin->forgetRestored('sale', $tenantId, (int) $deleted->id);
                }
                $order = Order::query()->create($columns + [
                    'tenant_id' => $tenantId,
                    'branch_id' => $branchId,
                    'shift_id' => null,
                    'created_by' => $user->id,
                    'invoice_number' => $restoredNumber ?? SalesInvoiceNumber::next($tenantId, $branchId),
                    'source' => 'api',
                    'paid_amount' => min($paidAmount, (float) $totals['total']),
                    'payment_status' => $paidAmount >= $totals['total'] && $totals['total'] > 0 ? 'paid' : ($paidAmount > 0 ? 'partial' : 'unpaid'),
                ] + ($soldAt ? ['created_at' => $soldAt, 'updated_at' => $soldAt] : []));
            }

            $quantities = [];
            foreach ($cart as $item) {
                $quantity = (float) $item['quantity'];
                $bonus = round(max(0, (float) ($item['bonus'] ?? 0)), 2);
                $cost = $item['cost'];
                $lineTotal = $this->lineTotal($item);
                OrderItem::query()->create([
                    'tenant_id' => $tenantId,
                    'order_id' => $order->id,
                    'product_id' => (int) $item['product_id'],
                    'quantity' => $quantity,
                    'bonus_quantity' => $bonus,
                    'unit_price' => (float) $item['price'],
                    'total_price' => $lineTotal,
                    'cost_price' => $cost,
                    'discount' => (float) ($item['discount'] ?? 0),
                    'total_cost' => $cost * ($quantity + $bonus),
                    'is_gift' => false,
                    'normal_subtotal' => $lineTotal,
                    'promotion_savings' => 0,
                ]);
                $quantities[(int) $item['product_id']] = ($quantities[(int) $item['product_id']] ?? 0) + $quantity + $bonus;
            }

            // Every sales invoice takes its quantities from the branch stock. A sale made offline already
            // happened at the counter, so it is never refused for stock the server no longer sees.
            app(BranchStockAllocator::class)->deductMany($order, $quantities,
                TenantSetting::getBool($tenantId, 'unified_stock'),
                $soldAt !== null || TenantSetting::getBool($tenantId, 'allow_negative_stock'));

            if (! $editingId && $paidAmount > 0) {
                Payment::query()->create([
                    'tenant_id' => $tenantId,
                    'branch_id' => $branchId,
                    'shift_id' => null,
                    'created_by' => $user->id,
                    'party_id' => $customer->id,
                    'type' => 'receipt',
                    'voucher_number' => $this->voucherNumber($tenantId),
                    'amount' => $paidAmount,
                    'payment_method' => $data['payment_method'] ?? 'cash',
                    'order_id' => $order->id,
                    'notes' => 'دفعة على الفاتورة رقم: '.$order->invoice_number,
                    'payment_date' => $soldAt ?? $this->paymentDate($invoiceDate),
                ]);
            }

            // A new invoice made from a customer's order («طلبية» or online shop) takes its lines from it,
            // closing the order once nothing is left of it.
            if (! $editingId && ! empty($data['customer_order_id'])) {
                app(CustomerOrderBook::class)->recordInvoice($tenantId, (int) $data['customer_order_id'], $order);
            }

            // Payments on an invoice belong to its customer, also after the customer is changed.
            Payment::query()->where('tenant_id', $tenantId)->where('order_id', $order->id)
                ->where(fn ($query) => $query->whereNull('party_id')->orWhere('party_id', '!=', $customer->id))
                ->update(['party_id' => $customer->id]);

            $newOutstanding = max(0, abs((float) $order->total) - (float) $order->delivery_fee) - $this->receipts($tenantId, $order->id);
            $balances = app(PartyBalance::class);
            if ($editingId && $oldCustomerId !== (int) $customer->id) {
                $oldCustomer = $oldCustomerId ? Party::query()->where('tenant_id', $tenantId)->lockForUpdate()->find($oldCustomerId) : null;
                if ($oldCustomer) {
                    $balances->applySale($oldCustomer, -$oldOutstanding);
                }
                $balances->applySale(Party::query()->lockForUpdate()->findOrFail($customer->id), $newOutstanding);
            } else {
                $balances->applySale(Party::query()->lockForUpdate()->findOrFail($customer->id),
                    $editingId ? $newOutstanding - $oldOutstanding : $newOutstanding);
            }

            return $order->fresh();
        });
    }

    /**
     * A receipt voucher on a saved invoice (web «سند قبض»): a new one, or one of its receipts changed
     * when $paymentId is given. The customer's balance moves by the difference only.
     */
    public function settle(User $user, int $orderId, float $amount, string $method, ?string $date = null,
        ?string $notes = null, ?int $paymentId = null): Order
    {
        $tenantId = (int) $user->tenant_id;

        return DB::transaction(function () use ($user, $tenantId, $orderId, $amount, $method, $date, $notes, $paymentId): Order {
            $order = Order::query()->where('tenant_id', $tenantId)->lockForUpdate()->find($orderId);
            if (! $order || ! $order->customer_id || $order->type === 'return') {
                throw ValidationException::withMessages(['order_id' => 'افتح فاتورة محفوظة مرتبطة بزبون لإضافة سند قبض لها.']);
            }
            abort_unless($this->mayChange($user, $order), 403, DataScope::refusal('sales'));
            $customer = Party::query()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($order->customer_id);
            $amount = round($amount, 2);
            $notes = trim((string) $notes) !== '' ? trim((string) $notes) : 'سند قبض مرتبط بفاتورة المبيعات '.$order->invoice_number;
            $date ??= ($order->invoice_date ?? now())->format('Y-m-d');

            if ($paymentId) {
                $payment = Payment::query()->where('tenant_id', $tenantId)->where('order_id', $order->id)
                    ->where('type', 'receipt')->lockForUpdate()->find($paymentId);
                if (! $payment) {
                    throw ValidationException::withMessages(['payment_id' => 'سند القبض غير موجود.']);
                }
                $change = $amount - (float) $payment->amount;
                $payment->update(['amount' => $amount, 'payment_method' => $method, 'notes' => $notes,
                    'payment_date' => $this->paymentDate($date, $payment->payment_date)]);
            } else {
                Payment::query()->create([
                    'tenant_id' => $tenantId,
                    'branch_id' => $order->branch_id,
                    'shift_id' => $order->shift_id,
                    'created_by' => $user->id,
                    'party_id' => $customer->id,
                    'type' => 'receipt',
                    'voucher_number' => $this->voucherNumber($tenantId),
                    'amount' => $amount,
                    'payment_method' => $method,
                    'order_id' => $order->id,
                    'notes' => $notes,
                    'payment_date' => $this->paymentDate($date),
                ]);
                $change = $amount;
            }

            $paid = min((float) $order->total, $this->receipts($tenantId, $order->id) + (float) $order->delivery_fee);
            $order->update([
                'paid_amount' => $paid,
                'payment_status' => $paid >= (float) $order->total ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid'),
            ]);
            if (abs($change) >= 0.005) {
                app(PartyBalance::class)->applySale($customer, -$change);
            }

            return $order->fresh();
        });
    }

    /**
     * Deletes a sales invoice and gives its stock back. With $deleteReceipts its receipt vouchers go
     * too; without it they stay as the customer's standalone vouchers. The customer's balance follows.
     */
    public function delete(User $user, int $orderId, bool $deleteReceipts): string
    {
        $tenantId = (int) $user->tenant_id;

        return DB::transaction(function () use ($user, $tenantId, $orderId, $deleteReceipts): string {
            $order = Order::query()->where('tenant_id', $tenantId)->whereKey($orderId)->lockForUpdate()->first();
            if (! $order) {
                throw ValidationException::withMessages(['order_id' => 'الفاتورة غير موجودة أو حُذفت من قبل.']);
            }
            abort_unless($this->mayChange($user, $order), 403, DataScope::refusal('sales'));
            if (! in_array($order->type, ['wholesale', 'pos'], true)) {
                throw ValidationException::withMessages(['order_id' => 'لا يمكن حذف هذا النوع من الفواتير من شاشة المبيعات.']);
            }
            if ($order->returns()->withTrashed()->exists()) {
                throw ValidationException::withMessages(['order_id' => 'لا يمكن حذف فاتورة مرتبطة بمرتجعات.']);
            }

            $vouchers = Payment::query()->where('tenant_id', $tenantId)->where('order_id', $order->id)->lockForUpdate()->get();
            $received = (float) $vouchers->where('type', 'receipt')->sum(fn (Payment $payment): float => (float) $payment->amount)
                - (float) $vouchers->where('type', 'payment')->sum(fn (Payment $payment): float => (float) $payment->amount);

            if ($order->type === 'pos') {
                if (config('branch-sync.mode') === 'edge') {
                    throw ValidationException::withMessages(['order_id' => 'حذف الفواتير المحفوظة غير متاح أثناء وضع الفرع المحلي. استخدم النظام المركزي.']);
                }
                if (! in_array($order->status, ['completed', 'pending'], true)) {
                    throw ValidationException::withMessages(['order_id' => 'حالة الفاتورة لا تسمح بالحذف.']);
                }
                if ($order->status === 'completed') {
                    app(BranchStockAllocator::class)->restore($order);
                }
                $outstanding = app(PartyBalance::class)->saleOutstanding($order);
            } else {
                app(BranchStockAllocator::class)->reverseRecorded($order);
                $outstanding = max(0, abs((float) $order->total) - (float) $order->delivery_fee) - $received;
            }

            if ($deleteReceipts) {
                $vouchers->each(fn (Payment $payment) => $payment->delete());
                if ($order->type === 'pos') {
                    Payment::query()->where('tenant_id', $tenantId)->where('branch_id', $order->branch_id)
                        ->whereNull('order_id')->where('voucher_number', 'PAY-'.$order->invoice_number)
                        ->lockForUpdate()->get()->each(fn (Payment $payment) => $payment->delete());
                }
            } else {
                // The kept vouchers still settle the customer's account, so the balance also drops by what they paid.
                $outstanding += $received;
                $vouchers->each(fn (Payment $payment) => $payment->update([
                    'order_id' => null,
                    'party_id' => $payment->party_id ?? $order->customer_id,
                    'branch_id' => $payment->branch_id ?? $order->branch_id,
                    'notes' => trim(($payment->notes ? $payment->notes.' — ' : '').'كان مرتبطاً بالفاتورة المحذوفة '.$order->invoice_number),
                ]));
            }

            if ($order->customer_id && abs($outstanding) >= 0.005) {
                $customer = Party::query()->where('tenant_id', $tenantId)->lockForUpdate()->find($order->customer_id);
                if ($customer) {
                    app(PartyBalance::class)->applySale($customer, -$outstanding);
                }
            }
            // The order the invoice filled is open again: an online order to prepare, a «طلبية» checked against the stock.
            app(CustomerOrderBook::class)->reopen($tenantId, (int) $order->id);
            $order->delete();

            return (string) $order->invoice_number;
        });
    }

    /** Editing, deleting and adding receipts to a saved invoice, under the user's data scope. */
    public function mayChange(User $user, Order $order): bool
    {
        return app(DataScope::class)->canChange($user, 'sales', $order->branch_id ? (int) $order->branch_id : null,
            $order->created_by ? (int) $order->created_by : null);
    }

    /**
     * The web page's calculateTotals: prices include the tax, the extra discount comes off the lines'
     * sum, and the tax is the part of what is left that the rate includes.
     *
     * @param  list<array<string, mixed>>  $cart
     * @return array{subtotal: float, discount: float, tax: float, total: float, total_cost: float, profit: float}
     */
    private function totals(array $cart, float $discount, float $taxPercent): array
    {
        $subtotal = 0.0;
        $totalCost = 0.0;
        foreach ($cart as $item) {
            $subtotal += $this->lineTotal($item);
            // Bonus units are given free but still cost the store their purchase price.
            $totalCost += (float) ($item['cost'] ?? 0) * ((float) $item['quantity'] + max(0, (float) ($item['bonus'] ?? 0)));
        }
        $discount = max(0, $discount);
        $total = max(0, $subtotal - $discount);
        $tax = $taxPercent > 0 ? $total * ($taxPercent / (100 + $taxPercent)) : 0.0;

        return [
            'subtotal' => round($subtotal, 2),
            'discount' => round($discount, 2),
            'tax' => round($tax, 2),
            'total' => round($total, 2),
            'total_cost' => round($totalCost, 2),
            'profit' => round($total - $tax - $totalCost, 2),
        ];
    }

    /** @param  array<string, mixed>  $item */
    private function lineTotal(array $item): float
    {
        return isset($item['total'])
            ? max(0, (float) $item['total'])
            : max(0, (float) $item['price'] * (float) $item['quantity'] - (float) ($item['discount'] ?? 0));
    }

    private function receipts(int $tenantId, int $orderId): float
    {
        return (float) Payment::query()->where('tenant_id', $tenantId)->where('order_id', $orderId)->where('type', 'receipt')->sum('amount');
    }

    private function voucherNumber(int $tenantId): string
    {
        return DocumentNumber::voucher($tenantId, 'receipt');
    }

    /** A receipt keeps its time when its day is not changed; one dated today gets the current time. */
    private function paymentDate(string $date, ?CarbonInterface $current = null): CarbonInterface
    {
        $chosen = Date::parse($date);

        return match (true) {
            $current !== null && $current->isSameDay($chosen) => $current,
            $chosen->isToday() => now(),
            default => $chosen->startOfDay(),
        };
    }
}
