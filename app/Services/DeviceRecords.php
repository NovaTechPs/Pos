<?php

namespace App\Services;

use App\Models\BranchSyncOperation;
use App\Models\CustomerOrder;
use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Product;
use App\Models\StockCount;
use App\Models\StockVoucher;
use App\Models\TenantSetting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Records made on a desktop device (edge mode) and the local table of operations that carries them to the
 * central server. A customer made here has a temporary number until the server gives it its own; everything
 * saved for it meanwhile is uploaded with the temporary number, which the server translates.
 */
class DeviceRecords
{
    /** Temporary numbers start here, far above any number the server gives, and stay exact in JavaScript. */
    public const FIRST_LOCAL_ID = 8_000_000_000_000_000;

    private const LAST_LOCAL_ID = 8_999_999_999_999_999;

    public const PURCHASE_SENT = 'هذه الفاتورة وصلت إلى السيرفر أو أُرسلت إليه؛ عدّلها أو احذفها من النظام المركزي.';

    public const UPLOAD_MODE = 'desktop_upload_mode';

    /** Only the Windows app: a local branch server keeps working as it did. */
    public function enabled(): bool
    {
        return config('app.desktop') && config('branch-sync.mode') === 'edge';
    }

    /**
     * Added to links between pages that run on the device, so they do not open the central copy.
     *
     * @return array<string, int>
     */
    public function localQuery(): array
    {
        return $this->enabled() ? ['local' => 1] : [];
    }

    /**
     * What an operation is, in the words of the upload page.
     *
     * @return array{type: string, title: string, amount: ?float}
     */
    public static function describe(BranchSyncOperation $operation): array
    {
        $payload = $operation->payload;
        $order = $payload['order'] ?? [];
        $voucher = $payload['voucher'] ?? [];

        return match ($operation->operation_type) {
            'sale.upsert' => [
                'type' => ($order['type'] ?? '') === 'return' ? 'مرتجع' : 'فاتورة بيع',
                'title' => trim(($order['invoice_number'] ?? '').' · '.($order['customer_name'] ?? ''), ' ·'),
                'amount' => isset($order['total']) ? abs((float) $order['total']) : null,
            ],
            'sale_return.created' => [
                'type' => 'مردود مبيعات',
                'title' => trim(($payload['return']['invoice_number'] ?? '').' · '.($payload['return']['party_name'] ?? ''), ' ·'),
                'amount' => isset($payload['return']['total']) ? (float) $payload['return']['total'] : null,
            ],
            'product.created' => [
                'type' => 'صنف جديد',
                'title' => (string) ($payload['product']['name'] ?? ''),
                'amount' => isset($payload['product']['retail_price']) ? (float) $payload['product']['retail_price'] : null,
            ],
            'product.prices_updated' => [
                'type' => 'تغيير سعر',
                'title' => (string) ($payload['prices']['product_name'] ?? ''),
                'amount' => isset($payload['prices']['retail_price']) ? (float) $payload['prices']['retail_price'] : null,
            ],
            'stock_voucher.created' => [
                'type' => ($payload['voucher']['type'] ?? '') === 'out' ? 'سند إخراج مخزون' : 'سند إدخال مخزون',
                'title' => (string) ($payload['voucher']['voucher_number'] ?? ''),
                'amount' => null,
            ],
            'stock_count.approved' => [
                'type' => 'جرد مخزون',
                'title' => trim(($payload['count']['count_number'] ?? '').' · '.count($payload['count']['items'] ?? []).' صنف', ' ·'),
                'amount' => null,
            ],
            'purchase_return.created' => [
                'type' => 'مردود مشتريات',
                'title' => trim(($payload['return']['reference_number'] ?? '').' · '.($payload['return']['party_name'] ?? ''), ' ·'),
                'amount' => isset($payload['return']['total']) ? (float) $payload['return']['total'] : null,
            ],
            'purchase.created' => [
                'type' => 'فاتورة مشتريات',
                'title' => trim(($payload['purchase']['reference_number'] ?? '').' · '.($payload['purchase']['supplier_name'] ?? ''), ' ·'),
                'amount' => isset($payload['purchase']['total']) ? (float) $payload['purchase']['total'] : null,
            ],
            'voucher.created' => [
                'type' => match (true) {
                    ($voucher['type'] ?? '') === 'receipt' => 'سند قبض',
                    empty($voucher['party_id']) => 'سند مصروف',
                    default => 'سند صرف',
                },
                'title' => (string) ($voucher['voucher_number'] ?? ''),
                'amount' => (float) ($voucher['amount'] ?? 0),
            ],
            'expense.created' => ['type' => 'مصروف من الصندوق', 'title' => (string) ($payload['payment']['notes'] ?? ''),
                'amount' => (float) ($payload['payment']['amount'] ?? 0)],
            'party.created' => ['type' => ($payload['party']['type'] ?? '') === 'supplier' ? 'مورد جديد' : 'زبون جديد',
                'title' => (string) ($payload['party']['name'] ?? ''), 'amount' => null],
            'customer_order.created' => ['type' => 'عرض سعر / طلبية', 'title' => (string) ($order['reference'] ?? ''),
                'amount' => round(array_sum(array_map(fn (array $item): float => $item['quantity'] * $item['price'], $order['items'] ?? [])), 2)],
            'customer.phone_updated' => ['type' => 'هاتف زبون', 'title' => (string) ($payload['customer']['phone'] ?? ''), 'amount' => null],
            'barcode.attached' => ['type' => 'ربط باركود', 'title' => (string) ($payload['barcode']['barcode'] ?? ''), 'amount' => null],
            'shift.opened' => ['type' => 'فتح وردية', 'title' => '', 'amount' => (float) ($payload['shift']['opening_cash'] ?? 0)],
            'shift.closed' => ['type' => 'إغلاق وردية', 'title' => '', 'amount' => (float) ($payload['shift']['actual_cash'] ?? 0)],
            default => ['type' => $operation->operation_type, 'title' => '', 'amount' => null],
        };
    }

    public static function isLocalId(int|string|null $id): bool
    {
        return (int) $id >= self::FIRST_LOCAL_ID;
    }

    /** Whether the store chose to upload only when asked («الترحيل يدوياً»), e.g. at the end of the day. */
    public function uploadsManually(int $tenantId): bool
    {
        return TenantSetting::get($tenantId, self::UPLOAD_MODE, 'auto') === 'manual';
    }

    /**
     * A short code of this device, part of the numbers it gives to invoices and vouchers, so they never
     * repeat a number given meanwhile by the website or another device. It starts with a letter.
     */
    public function code(int $tenantId): string
    {
        $code = (string) TenantSetting::get($tenantId, 'desktop_device_code', '');
        if ($code === '') {
            $letters = 'BCDEFGHJKLMNPQSTUVWXYZ';
            $code = $letters[random_int(0, strlen($letters) - 1)];
            for ($index = 0; $index < 3; $index++) {
                $characters = $letters.'23456789';
                $code .= $characters[random_int(0, strlen($characters) - 1)];
            }
            TenantSetting::set($tenantId, 'desktop_device_code', $code);
        }

        return $code;
    }

    /** The next number of this device under a prefix, such as «REC-K7QX-12». */
    public function nextVoucherNumber(int $tenantId, string $type): string
    {
        $prefix = ($type === 'receipt' ? 'REC-' : 'PAY-').$this->code($tenantId).'-';
        $numbers = Payment::withTrashed()->where('tenant_id', $tenantId)->where('voucher_number', 'like', $prefix.'%')->pluck('voucher_number');

        return $prefix.(1 + (int) $numbers->max(fn (string $number): int => (int) substr($number, strlen($prefix))));
    }

    /**
     * Creates a customer or supplier on the device and queues it.
     *
     * @param  array<string, mixed>  $details
     */
    public function createParty(int $tenantId, int $branchId, array $details): Party
    {
        return DB::transaction(function () use ($tenantId, $branchId, $details): Party {
            do {
                $id = random_int(self::FIRST_LOCAL_ID, self::LAST_LOCAL_ID);
            } while (Party::withTrashed()->whereKey($id)->exists());
            $party = new Party($details);
            $party->forceFill(['id' => $id, 'tenant_id' => $tenantId, 'code' => $this->code($tenantId).'-'.substr((string) $id, -5)])->save();
            $this->queue($tenantId, $branchId, 'party.created', $this->partyPayload($party));

            return $party;
        });
    }

    /**
     * Changes a customer made here that was not uploaded yet; others are changed on the central system.
     *
     * @param  array{name: string, phone?: ?string, email?: ?string, address?: ?string, tax_number?: ?string, type: string, opening_balance?: float|int|string|null}  $details
     */
    public function updateParty(int $tenantId, int $partyId, array $details): Party
    {
        return DB::transaction(function () use ($tenantId, $partyId, $details): Party {
            $operation = $this->unsent($tenantId, 'party.created', 'payload->party->id', $partyId);
            if (! $operation) {
                throw ValidationException::withMessages(['name' => 'عدّل بيانات هذا الطرف من النظام المركزي؛ على الجهاز يُعدَّل فقط ما لم يُرحّل بعد.']);
            }
            $party = app(PartyDetailsWriter::class)->update($tenantId, $partyId, $details);
            $this->rewrite($operation, $this->partyPayload($party));

            return $party;
        });
    }

    /**
     * Creates a product on the device under a temporary number, until the server gives it its own. Its
     * product number carries the device's code, so it never repeats one given meanwhile on the website.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function createProduct(array $attributes): Product
    {
        do {
            $id = random_int(self::FIRST_LOCAL_ID, self::LAST_LOCAL_ID);
        } while (Product::withTrashed()->whereKey($id)->exists());
        $product = new Product($attributes);
        $product->forceFill(['id' => $id, 'product_number' => $this->code((int) $attributes['tenant_id']).'-'.substr((string) $id, -6)])->save();

        return $product;
    }

    /** A product made here whose upload has not left the device yet: it may still change as a whole. */
    public function productIsUnsent(int $tenantId, int $productId): bool
    {
        return self::isLocalId($productId) && $this->unsent($tenantId, 'product.created', 'payload->product->id', $productId) !== null;
    }

    /**
     * Queues a product made here, or puts its corrected version in place of the one still waiting. Its
     * opening stock is the quantity it was created with; a later change keeps it.
     */
    public function queueProduct(int $tenantId, int $branchId, int $productId, ?float $openingStock = null): void
    {
        if (! $this->enabled()) {
            return;
        }
        $product = Product::query()->where('tenant_id', $tenantId)->findOrFail($productId);
        $prices = DB::table('branch_products')->where('tenant_id', $tenantId)->where('branch_id', $branchId)
            ->where('product_id', $productId)->first();
        $waiting = $this->unsent($tenantId, 'product.created', 'payload->product->id', $productId);
        $payload = ['product' => [
            'id' => $productId,
            'name' => $product->name,
            'category_id' => $product->category_id ? (int) $product->category_id : null,
            'web_category_id' => $product->web_category_id ? (int) $product->web_category_id : null,
            'cost_price' => (float) $product->cost_price,
            'is_price_unified' => (bool) $product->is_price_unified,
            'show_in_website' => (bool) $product->show_in_website,
            'barcodes' => DB::table('product_barcodes')->where('product_id', $productId)->orderBy('id')->pluck('barcode')->all(),
            'retail_price' => (float) ($prices->retail_price ?? 0),
            'wholesale_price' => (float) ($prices->wholesale_price ?? 0),
            'min_wholesale_quantity' => (int) ($prices->min_wholesale_quantity ?? 1),
            'alert_quantity' => (float) ($prices->alert_quantity ?? 0),
            'opening_stock' => $openingStock ?? (float) ($waiting?->payload['product']['opening_stock'] ?? 0),
            'created_by' => $waiting?->payload['product']['created_by'] ?? auth()->id(),
        ]];
        if ($waiting) {
            $this->rewrite($waiting, $payload);

            return;
        }
        $this->queue($tenantId, $branchId, 'product.created', $payload);
    }

    /**
     * Queues new prices of a product in this branch, with the prices they replaced: the server applies them
     * only while it still has those, so a price changed meanwhile on the central system wins.
     *
     * @param  array{retail_price: float, wholesale_price: float, min_wholesale_quantity: int}  $previous
     */
    public function queuePriceChange(int $tenantId, int $branchId, int $productId, array $previous): void
    {
        if (! $this->enabled()) {
            return;
        }
        if ($this->productIsUnsent($tenantId, $productId)) {
            $this->queueProduct($tenantId, $branchId, $productId);

            return;
        }
        $prices = DB::table('branch_products')->where('tenant_id', $tenantId)->where('branch_id', $branchId)
            ->where('product_id', $productId)->first();
        $this->queue($tenantId, $branchId, 'product.prices_updated', ['prices' => [
            'product_id' => $productId,
            'product_name' => (string) DB::table('products')->where('id', $productId)->value('name'),
            'retail_price' => (float) $prices->retail_price,
            'wholesale_price' => (float) $prices->wholesale_price,
            'min_wholesale_quantity' => (int) $prices->min_wholesale_quantity,
            'alert_quantity' => (float) $prices->alert_quantity,
            'previous' => [
                'retail_price' => (float) $previous['retail_price'],
                'wholesale_price' => (float) $previous['wholesale_price'],
                'min_wholesale_quantity' => (int) $previous['min_wholesale_quantity'],
            ],
            'changed_by' => auth()->id(),
        ]]);
    }

    /** @return list<int> products whose prices changed here and did not reach the server yet: a catalog download keeps them */
    public function productsWithWaitingPrices(int $tenantId): array
    {
        return array_values(BranchSyncOperation::query()->where('tenant_id', $tenantId)->where('operation_type', 'product.prices_updated')
            ->whereIn('status', ['pending', 'conflict'])->get()
            ->map(fn (BranchSyncOperation $operation): int => (int) ($operation->payload['prices']['product_id'] ?? 0))
            ->unique()->all());
    }

    /**
     * Gives a product made here the number the server gave it, in every record of the device. Stock movements
     * are kept unchangeable by triggers, which step aside only for this renumbering.
     *
     * @param  array<string, mixed>  $result
     */
    public function applyProductResult(BranchSyncOperation $operation, array $result): void
    {
        $localId = (int) ($operation->payload['product']['id'] ?? 0);
        $centralId = (int) ($result['product_id'] ?? 0);
        if (! self::isLocalId($localId) || $centralId < 1) {
            return;
        }
        $local = DB::table('products')->where('id', $localId)->where('tenant_id', $operation->tenant_id)->first();
        if (! $local) {
            return;
        }
        $existing = DB::table('products')->where('id', $centralId)->first();
        if ($existing && (int) $existing->tenant_id !== (int) $operation->tenant_id) {
            throw new \RuntimeException('Central product number conflicts with another local tenant.');
        }
        if ($existing) {
            // The catalog already brought it with its barcodes and prices; this device's stock stays.
            DB::table('product_barcodes')->where('product_id', $localId)->delete();
            $localStock = DB::table('branch_products')->where('product_id', $localId)->get();
            foreach ($localStock as $stock) {
                DB::table('branch_products')->where('product_id', $centralId)->where('branch_id', $stock->branch_id)->delete();
            }
        } else {
            $number = (string) ($result['product_number'] ?? $local->product_number);
            DB::table('products')->where('tenant_id', $operation->tenant_id)->where('product_number', $number)
                ->get(['id'])->each(fn (object $stale) => DB::table('products')->where('id', $stale->id)
                ->update(['product_number' => $number.'-'.$stale->id]));
            DB::table('products')->insert(['id' => $centralId, 'product_number' => $number] + (array) $local);
        }
        SchemaIntegrity::dropStockLedger();
        foreach ($this->productReferences() as [$table, $column]) {
            DB::table($table)->where($column, $localId)->update([$column => $centralId]);
        }
        SchemaIntegrity::stockLedger();
        DB::table('products')->where('id', $localId)->delete();
    }

    /** @return list<array{string, string}> every table column that points to a product, linked by a foreign key or by name only */
    private function productReferences(): array
    {
        $references = [];
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if ($table !== 'products' && Schema::hasColumn($table, 'product_id')) {
                $references[] = [$table, 'product_id'];
            }
            foreach (Schema::getForeignKeys($table) as $key) {
                if ($key['foreign_table'] === 'products' && count($key['columns']) === 1 && $key['columns'][0] !== 'product_id') {
                    $references[] = [$table, $key['columns'][0]];
                }
            }
        }

        return $references;
    }

    /** @return array{party: array<string, mixed>} */
    private function partyPayload(Party $party): array
    {
        return ['party' => [
            'id' => (int) $party->id,
            'name' => $party->name,
            'type' => $party->type,
            'phone' => $party->phone,
            'email' => $party->email,
            'address' => $party->address,
            'tax_number' => $party->tax_number,
            'opening_balance' => (float) $party->opening_balance,
            'show_balance_on_invoices' => $party->showsBalanceOnInvoices(),
            'created_by' => $party->created_by ? (int) $party->created_by : null,
        ]];
    }

    /** Queues a new receipt or payment voucher, or replaces the waiting one after an edit. */
    public function queueVoucher(Payment $voucher, int $branchId): void
    {
        if (! $this->enabled()) {
            return;
        }
        $payload = $this->voucherPayload($voucher);
        $waiting = $this->unsent((int) $voucher->tenant_id, 'voucher.created', 'payload->voucher->voucher_number', $voucher->voucher_number);
        if (! $waiting && ! $voucher->wasRecentlyCreated) {
            throw ValidationException::withMessages(['voucherNumber' => 'رُحّل هذا السند؛ عدّله من النظام المركزي.']);
        }
        $waiting ? $this->rewrite($waiting, $payload)
            : $this->queue((int) $voucher->tenant_id, $branchId, 'voucher.created', $payload);
    }

    /** @return array{voucher: array<string, mixed>} */
    private function voucherPayload(Payment $voucher): array
    {
        return ['voucher' => [
            'voucher_number' => $voucher->voucher_number,
            'type' => $voucher->type,
            'party_id' => $voucher->party_id ? (int) $voucher->party_id : null,
            'order_sync_uuid' => $voucher->order_id ? $voucher->order()->withTrashed()->value('sync_uuid') : null,
            'amount' => (float) $voucher->amount,
            'payment_method' => $voucher->payment_method,
            'payment_date' => $voucher->payment_date->toDateString(),
            'expense_category' => $voucher->expense_category,
            'notes' => $voucher->notes,
            'created_by' => $voucher->created_by ? (int) $voucher->created_by : null,
        ]];
    }

    /** Whether a saved voucher may still be changed on this device: it was made here and not sent yet. */
    public function mayChangeVoucher(Payment $voucher): bool
    {
        return ! $this->enabled()
            || $this->unsent((int) $voucher->tenant_id, 'voucher.created', 'payload->voucher->voucher_number', $voucher->voucher_number) !== null;
    }

    /** Takes a deleted voucher out of the waiting operations. Call it inside the deleting transaction. */
    public function forgetVoucher(Payment $voucher): void
    {
        if (! $this->enabled()) {
            return;
        }
        $waiting = $this->unsent((int) $voucher->tenant_id, 'voucher.created', 'payload->voucher->voucher_number', $voucher->voucher_number);
        if (! $waiting) {
            throw ValidationException::withMessages(['voucherNumber' => 'رُحّل هذا السند؛ احذفه من النظام المركزي.']);
        }
        $waiting->delete();
    }

    /**
     * Queues a sales return to a customer saved on this device. The server saves it again from these
     * details, with the same number; its sync identifier keeps it from being saved twice.
     *
     * @param  array<string, mixed>  $data  What SalesReturnWriter::create received.
     */
    public function queueSalesReturn(Order $return, array $data, ?int $createdBy): void
    {
        if (! $this->enabled()) {
            return;
        }
        $this->queue((int) $return->tenant_id, (int) $return->branch_id, 'sale_return.created', ['return' => [
            'sync_uuid' => (string) $return->sync_uuid,
            'invoice_number' => (string) $return->invoice_number,
            'date' => (string) $data['date'],
            'party_id' => (int) $data['party_id'],
            'party_name' => (string) $return->customer_name,
            'total' => abs((float) $return->total),
            'discount_type' => (string) $data['discount_type'],
            'discount_rate' => (float) $data['discount_rate'],
            'tax_percent' => (float) $data['tax_percent'],
            'paid' => (float) $data['paid'],
            'payment_method' => (string) $data['payment_method'],
            'notes' => $data['notes'],
            'created_by' => $createdBy,
            'lines' => $data['lines'],
        ]]);
    }

    /**
     * Queues a purchase return to a supplier saved on this device; the server saves it again with
     * PurchaseReturnWriter under the same number.
     *
     * @param  array<string, mixed>  $data
     */
    public function queuePurchaseReturn(int $returnId, array $data, ?int $createdBy): void
    {
        if (! $this->enabled()) {
            return;
        }
        $return = DB::table('purchase_returns')->where('id', $returnId)->first();
        $this->queue((int) $return->tenant_id, (int) $return->branch_id, 'purchase_return.created', ['return' => [
            'reference_number' => (string) $return->reference_number,
            'date' => (string) $data['date'],
            'party_id' => (int) $data['party_id'],
            'party_name' => (string) DB::table('parties')->where('id', $data['party_id'])->value('name'),
            'total' => (float) $return->total,
            'discount_type' => (string) $data['discount_type'],
            'discount_rate' => (float) $data['discount_rate'],
            'tax_percent' => (float) $data['tax_percent'],
            'paid' => (float) $data['paid'],
            'payment_method' => (string) $data['payment_method'],
            'notes' => $data['notes'],
            'created_by' => $createdBy,
            'lines' => $data['lines'],
        ]]);
    }

    /**
     * Queues a new purchase invoice saved on this device. The server saves it again with PurchaseWriter,
     * with the same number and lines; its sync identifier keeps it from being saved twice.
     */
    public function queuePurchase(int $purchaseId, float $payment, string $paymentMethod, float $discount, string $discountType): void
    {
        if (! $this->enabled()) {
            return;
        }
        $purchase = DB::table('purchases')->where('id', $purchaseId)->first();
        $this->queue((int) $purchase->tenant_id, (int) $purchase->branch_id, 'purchase.created',
            $this->purchasePayload($purchaseId, $payment, $paymentMethod, $discount, $discountType));
    }

    /** @return array{purchase: array<string, mixed>} */
    private function purchasePayload(int $purchaseId, float $payment, string $paymentMethod, float $discount, string $discountType): array
    {
        $purchase = DB::table('purchases')->where('id', $purchaseId)->first();

        return ['purchase' => [
            'sync_uuid' => (string) $purchase->sync_uuid,
            'reference_number' => (string) $purchase->reference_number,
            'invoice_date' => (string) $purchase->invoice_date,
            'created_at' => Carbon::parse($purchase->created_at)->toISOString(),
            'supplier_id' => (int) $purchase->supplier_id,
            'supplier_name' => (string) DB::table('parties')->where('id', $purchase->supplier_id)->value('name'),
            'total' => (float) $purchase->total,
            'discount' => $discount,
            'discount_type' => $discountType,
            'paid_amount' => $payment,
            'payment_method' => $paymentMethod,
            'notes' => $purchase->notes,
            'created_by' => $purchase->created_by ? (int) $purchase->created_by : null,
            'items' => DB::table('purchase_items')->where('purchase_id', $purchaseId)->orderBy('id')->get()
                ->map(fn (object $item): array => [
                    'product_id' => (int) $item->product_id,
                    'quantity' => (float) $item->quantity,
                    'bonus' => (float) $item->bonus_quantity,
                    'price' => (float) $item->unit_cost,
                    'total' => (float) $item->subtotal,
                    'expiry_date' => $item->expiry_date,
                ])->all(),
        ]];
    }

    /** Puts an edited purchase invoice in place of the one still waiting to be uploaded. */
    public function requeuePurchase(int $purchaseId, float $payment, string $paymentMethod, float $discount, string $discountType): void
    {
        $waiting = $this->waitingPurchase($purchaseId);
        if (! $waiting) {
            throw new \DomainException(self::PURCHASE_SENT);
        }
        $this->rewrite($waiting, $this->purchasePayload($purchaseId, $payment, $paymentMethod, $discount, $discountType));
        $this->uploadNewRecordsBefore($waiting);
    }

    /** The waiting upload of a purchase invoice saved here, while it may still change on the device. */
    public function waitingPurchase(int $purchaseId): ?BranchSyncOperation
    {
        $purchase = DB::table('purchases')->where('id', $purchaseId)->first(['tenant_id', 'sync_uuid']);

        return $this->enabled() && $purchase?->sync_uuid
            ? $this->unsent((int) $purchase->tenant_id, 'purchase.created', 'payload->purchase->sync_uuid', (string) $purchase->sync_uuid) : null;
    }

    /** Takes a deleted purchase invoice out of the waiting operations. Call it inside the deleting transaction. */
    public function forgetPurchase(int $purchaseId): void
    {
        if (! $this->enabled()) {
            return;
        }
        $waiting = $this->waitingPurchase($purchaseId);
        if (! $waiting) {
            throw new \DomainException(self::PURCHASE_SENT);
        }
        $waiting->delete();
    }

    /** Why a saved POS invoice or cash return cannot be changed or deleted on this device; null when it can. */
    public function saleRefusal(Order $sale): ?string
    {
        if (config('branch-sync.mode') !== 'edge') {
            return null;
        }
        if (! $this->enabled()) {
            return 'تعديل الفواتير المحفوظة وحذفها غير متاح أثناء وضع الفرع المحلي. استخدم النظام المركزي.';
        }
        if (! $this->waitingSale($sale)) {
            return 'هذه الفاتورة وصلت إلى السيرفر أو أُرسلت إليه؛ عدّلها أو احذفها من النظام المركزي.';
        }
        // The closing already waits with the drawer's totals, which counted this invoice.
        if ($sale->shift_id && DB::table('shifts')->where('id', $sale->shift_id)->value('status') !== 'open') {
            return 'لا يمكن على هذا الجهاز تعديل فاتورة من وردية مغلقة أو حذفها.';
        }
        // Its voucher is uploaded by itself and names this invoice and its customer.
        if (BranchSyncOperation::query()->where('tenant_id', $sale->tenant_id)->where('operation_type', 'voucher.created')
            ->where('payload->voucher->order_sync_uuid', (string) $sale->sync_uuid)->exists()) {
            return 'على هذه الفاتورة سند قبض مستقل. احذف السند من صفحة سندات القبض أولاً.';
        }

        return null;
    }

    private function waitingSale(Order $sale): ?BranchSyncOperation
    {
        return $this->unsent((int) $sale->tenant_id, 'sale.upsert', 'payload->order->sync_uuid', (string) $sale->sync_uuid);
    }

    /**
     * Before an invoice waiting to be uploaded is changed or deleted, gives back the shared stock it took.
     * Call it inside the transaction that changes it, then queueSale() or forgetSale().
     */
    public function reopenSale(Order $sale): void
    {
        $refusal = $this->saleRefusal($sale);
        if ($refusal !== null) {
            throw new \DomainException($refusal);
        }
        if ($this->enabled()) {
            $this->moveSharedStock($sale, $this->waitingSale($sale)->payload['items'] ?? [], 1);
        }
    }

    /** Takes a deleted invoice, already reopened, out of the waiting operations: the server never hears of it. */
    public function forgetSale(Order $sale): void
    {
        if ($this->enabled()) {
            $this->waitingSale($sale)?->delete();
        }
    }

    /**
     * Queues a POS invoice or cash return, or puts its edited version in place of the one still waiting.
     *
     * @param  array<string, mixed>  $payload
     */
    public function queueSale(Order $sale, array $payload): void
    {
        if ($this->enabled()) {
            $this->moveSharedStock($sale, $payload['items'], -1);
        }
        if ($sale->wasRecentlyCreated) {
            $this->queue((int) $sale->tenant_id, (int) $sale->branch_id, 'sale.upsert', $payload);

            return;
        }
        $waiting = $this->waitingSale($sale);
        if (! $waiting) {
            throw new \DomainException('هذه الفاتورة وصلت إلى السيرفر أو أُرسلت إليه؛ عدّلها أو احذفها من النظام المركزي.');
        }
        $this->rewrite($waiting, $payload);
        $this->uploadNewRecordsBefore($waiting);
    }

    /**
     * Queues the receipt a deleted invoice left behind as a voucher of its own: it was to be uploaded inside
     * the invoice, which no longer goes.
     */
    public function queueKeptReceipt(Payment $receipt): void
    {
        if ($this->enabled()) {
            $this->queue((int) $receipt->tenant_id, (int) $receipt->branch_id, 'voucher.created', $this->voucherPayload($receipt));
        }
    }

    /**
     * What the store can still sell from all its branches, as this device last knew it.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function moveSharedStock(Order $sale, array $items, int $direction): void
    {
        $key = 'desktop_shared_stock_'.$sale->branch_id;
        $shared = json_decode((string) TenantSetting::get((int) $sale->tenant_id, $key, '{}'), true) ?: [];
        foreach ($items as $item) {
            if (array_key_exists($item['product_id'], $shared) && ($item['quantity'] > 0 || ($item['restock'] ?? true))) {
                $shared[$item['product_id']] += $direction * $item['quantity'];
            }
        }
        TenantSetting::set((int) $sale->tenant_id, $key, json_encode($shared, JSON_THROW_ON_ERROR));
    }

    /**
     * An edited invoice keeps its place in the queue, but may now name a customer or product made here after
     * it. Those are moved just before it, because the server must know them first.
     */
    private function uploadNewRecordsBefore(BranchSyncOperation $operation): void
    {
        $payload = $operation->payload;
        $document = $payload['order'] ?? $payload['purchase'] ?? [];
        $parties = array_filter([$document['customer_id'] ?? null, $document['delivery_party_id'] ?? null, $document['supplier_id'] ?? null], self::isLocalId(...));
        $products = array_filter(array_column($payload['items'] ?? $document['items'] ?? [], 'product_id'), self::isLocalId(...));
        $neverSent = fn () => BranchSyncOperation::query()->where('tenant_id', $operation->tenant_id)
            ->where('status', 'pending')->whereNull('received_at');
        $needed = $parties === [] && $products === [] ? [] : $neverSent()->where('id', '>', $operation->id)
            ->whereIn('operation_type', ['party.created', 'product.created'])->orderBy('id')->get()
            ->filter(fn (BranchSyncOperation $later): bool => $later->operation_type === 'party.created'
                ? in_array((int) $later->payload['party']['id'], $parties, true)
                : in_array((int) $later->payload['product']['id'], $products, true))->modelKeys();
        if ($needed === []) {
            return;
        }
        $places = $neverSent()->whereBetween('id', [$operation->id, max($needed)])->orderBy('id')->pluck('id')->all();
        $newOrder = [...$needed, ...array_values(array_diff($places, $needed))];
        foreach ($newOrder as $id) {
            DB::table('branch_sync_operations')->where('id', $id)->update(['id' => -$id]);
        }
        foreach ($newOrder as $index => $id) {
            DB::table('branch_sync_operations')->where('id', -$id)->update(['id' => $places[$index]]);
        }
    }

    /** Queues a stock in/out voucher saved on this device; the server saves it once under its number. */
    public function queueStockVoucher(StockVoucher $voucher): void
    {
        if (! $this->enabled()) {
            return;
        }
        $this->queue((int) $voucher->tenant_id, (int) $voucher->branch_id, 'stock_voucher.created', ['voucher' => [
            'voucher_number' => $voucher->voucher_number,
            'type' => $voucher->type,
            'notes' => $voucher->notes,
            'created_by' => (int) $voucher->created_by,
            'created_at' => $voucher->created_at?->toISOString(),
            'lines' => $voucher->items()->orderBy('id')->get()->map(fn ($item): array => [
                'product_id' => (int) $item->product_id, 'quantity' => (float) $item->quantity, 'unit_cost' => (float) $item->unit_cost,
            ])->all(),
        ]]);
    }

    /**
     * Queues a stock count approved on this device. The server applies the difference the device found for
     * each product (counted less what the device held), so what reached the server meanwhile stays counted.
     */
    public function queueStockCount(StockCount $count): void
    {
        if (! $this->enabled()) {
            return;
        }
        $this->queue((int) $count->tenant_id, (int) $count->branch_id, 'stock_count.approved', ['count' => [
            'count_number' => $count->count_number,
            'notes' => $count->notes,
            'created_by' => $count->created_by ? (int) $count->created_by : null,
            'approved_by' => (int) $count->approved_by,
            'approved_at' => $count->approved_at?->toISOString(),
            'items' => $count->items()->orderBy('id')->get()->map(fn ($item): array => [
                'product_id' => (int) $item->product_id, 'counted_quantity' => (float) $item->counted_quantity,
                'system_quantity' => (float) $item->system_quantity, 'unit_cost' => (float) $item->unit_cost,
            ])->all(),
        ]]);
    }

    /** Queues a customer's order («عرض سعر / طلبية»), or replaces the waiting one after an edit. */
    public function queueCustomerOrder(CustomerOrder $order): void
    {
        if (! $this->enabled()) {
            return;
        }
        $payload = ['order' => [
            'reference' => $order->reference,
            'party_id' => (int) $order->party_id,
            'created_by' => $order->created_by ? (int) $order->created_by : null,
            'created_at' => $order->created_at->toISOString(),
            'visit_date' => $order->visit_date?->toDateString(),
            'notes' => $order->notes,
            'items' => $order->items()->get()->map(fn ($item): array => [
                'product_id' => (int) $item->product_id,
                'quantity' => (float) $item->quantity,
                'price' => (float) $item->unit_price,
            ])->all(),
        ]];
        $waiting = $this->waitingCustomerOrder($order);
        $waiting ? $this->rewrite($waiting, $payload)
            : $this->queue((int) $order->tenant_id, (int) $order->branch_id, 'customer_order.created', $payload);
    }

    /** Refuses changing an order on the device once it may have reached the server. */
    public function assertCustomerOrderWaits(CustomerOrder $order): void
    {
        if ($this->enabled() && ! $this->waitingCustomerOrder($order)) {
            throw ValidationException::withMessages(['order_id' => 'رُحّلت هذه الطلبية؛ عدّلها من النظام المركزي.']);
        }
    }

    /** Takes a cancelled order out of the waiting operations; false when it was already uploaded. */
    public function withdrawCustomerOrder(CustomerOrder $order): bool
    {
        return (bool) $this->waitingCustomerOrder($order)?->delete();
    }

    private function waitingCustomerOrder(CustomerOrder $order): ?BranchSyncOperation
    {
        return $this->unsent((int) $order->tenant_id, 'customer_order.created', 'payload->order->reference', $order->reference);
    }

    /** @param array<string, mixed> $payload */
    private function queue(int $tenantId, int $branchId, string $type, array $payload): void
    {
        BranchSyncOperation::query()->create([
            'tenant_id' => $tenantId, 'branch_id' => $branchId, 'operation_uuid' => (string) Str::uuid(),
            'operation_type' => $type, 'status' => 'pending', 'payload' => $payload,
        ]);
    }

    /**
     * The waiting operation of a record, only while it never reached the server: once sent, the server may
     * hold it even when no answer came back (the upload marks it with received_at). A refused one may change too, because the server saved nothing of it.
     */
    private function unsent(int $tenantId, string $type, string $path, int|string $value): ?BranchSyncOperation
    {
        return BranchSyncOperation::query()->where('tenant_id', $tenantId)->where('operation_type', $type)
            ->where($path, $value)
            ->where(fn ($query) => $query->where('status', 'conflict')
                ->orWhere(fn ($pending) => $pending->where('status', 'pending')->whereNull('received_at')))
            ->lockForUpdate()->first();
    }

    /**
     * Puts a changed record back in the queue at its place. The server remembers a refused operation with
     * its old content, so the corrected one goes under a new identifier.
     *
     * @param  array<string, mixed>  $payload
     */
    private function rewrite(BranchSyncOperation $operation, array $payload): void
    {
        $operation->update(['payload' => $payload] + ($operation->status === 'conflict'
            ? ['operation_uuid' => (string) Str::uuid(), 'status' => 'pending', 'last_error' => null, 'received_at' => null] : []));
    }

    /**
     * The number a customer has on this device now: a form opened before the upload may still hold the
     * temporary one.
     */
    public function currentPartyId(?int $partyId): ?int
    {
        if ($partyId === null || ! self::isLocalId($partyId) || ! $this->enabled()) {
            return $partyId;
        }
        $result = BranchSyncOperation::query()->where('operation_type', 'party.created')->where('status', 'synced')
            ->where('payload->party->id', $partyId)->first()?->result;

        return isset($result['party_id']) ? (int) $result['party_id'] : $partyId;
    }

    /**
     * Gives a customer made here the number and code the server gave it, in every record of the device.
     *
     * @param  array<string, mixed>  $result
     */
    public function applyPartyResult(BranchSyncOperation $operation, array $result): void
    {
        $localId = (int) ($operation->payload['party']['id'] ?? 0);
        $centralId = (int) ($result['party_id'] ?? 0);
        if (! self::isLocalId($localId) || $centralId < 1) {
            return;
        }
        $local = DB::table('parties')->where('id', $localId)->where('tenant_id', $operation->tenant_id)->first();
        if (! $local) {
            return;
        }
        $existing = DB::table('parties')->where('id', $centralId)->first();
        if ($existing && (int) $existing->tenant_id !== (int) $operation->tenant_id) {
            throw new \RuntimeException('Central customer number conflicts with another local tenant.');
        }
        if ($existing) {
            // The catalog already brought it; the local balance also counts what waits to be uploaded.
            DB::table('parties')->where('id', $centralId)->update(['current_balance' => $local->current_balance]);
        } else {
            $code = (string) ($result['code'] ?? $centralId);
            // A stale copy of another account may still hold that code; the next catalog download corrects it.
            DB::table('parties')->where('tenant_id', $operation->tenant_id)->where('code', $code)
                ->get(['id'])->each(fn (object $stale) => DB::table('parties')->where('id', $stale->id)
                ->update(['code' => $code.'-'.$stale->id]));
            DB::table('parties')->insert(['id' => $centralId, 'code' => $code] + (array) $local);
        }
        foreach ($this->partyReferences() as [$table, $column]) {
            DB::table($table)->where($column, $localId)->update([$column => $centralId]);
        }
        DB::table('parties')->where('id', $localId)->delete();
    }

    /** @return list<array{string, string}> every table column that points to a customer or supplier */
    private function partyReferences(): array
    {
        $references = [['orders', 'delivery_party_id']]; // linked without a foreign key
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            foreach (Schema::getForeignKeys($table) as $key) {
                if ($key['foreign_table'] === 'parties' && count($key['columns']) === 1) {
                    $references[] = [$table, $key['columns'][0]];
                }
            }
        }

        return $references;
    }
}
