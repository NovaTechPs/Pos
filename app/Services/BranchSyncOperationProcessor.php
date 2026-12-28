<?php

namespace App\Services;

use App\Models\BranchProduct;
use App\Models\BranchSyncOperation;
use App\Models\CustomerOrder;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\Shift;
use App\Models\StockCount;
use App\Models\StockVoucher;
use App\Models\TenantSetting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

class BranchSyncOperationProcessor
{
    /**
     * Applies an operation. Products made on the device are named by their temporary numbers; they are read
     * here under the numbers the server gave them, while the stored operation keeps what the device sent.
     */
    public function process(BranchSyncOperation $operation): void
    {
        $sent = $operation->payload;
        if ($operation->operation_type !== 'product.created') {
            $operation->payload = $this->withCentralProductIds($operation, $sent);
        }
        try {
            $this->apply($operation);
        } finally {
            $operation->payload = $sent;
        }
    }

    private function apply(BranchSyncOperation $operation): void
    {
        if ($operation->operation_type === 'product.created') {
            $this->processProduct($operation);

            return;
        }

        if ($operation->operation_type === 'purchase_return.created') {
            $this->processPurchaseReturn($operation);

            return;
        }

        if ($operation->operation_type === 'stock_voucher.created') {
            $this->processStockVoucher($operation);

            return;
        }

        if ($operation->operation_type === 'stock_count.approved') {
            $this->processStockCount($operation);

            return;
        }

        if ($operation->operation_type === 'product.prices_updated') {
            $this->processProductPrices($operation);

            return;
        }

        if ($operation->operation_type === 'sale.upsert') {
            $this->processSale($operation);

            return;
        }

        if ($operation->operation_type === 'shift.closed') {
            $this->processShiftClose($operation);

            return;
        }

        if ($operation->operation_type === 'shift.opened') {
            $this->processShiftOpen($operation);

            return;
        }

        if ($operation->operation_type === 'expense.created') {
            $this->processExpense($operation);

            return;
        }

        if ($operation->operation_type === 'barcode.attached') {
            $this->processBarcodeAttachment($operation);

            return;
        }

        if ($operation->operation_type === 'customer.phone_updated') {
            $this->processCustomerPhone($operation);

            return;
        }

        if ($operation->operation_type === 'party.created') {
            $this->processParty($operation);

            return;
        }

        if ($operation->operation_type === 'voucher.created') {
            $this->processVoucher($operation);

            return;
        }

        if ($operation->operation_type === 'purchase.created') {
            $this->processPurchase($operation);

            return;
        }

        if ($operation->operation_type === 'sale_return.created') {
            $this->processSalesReturn($operation);

            return;
        }

        if ($operation->operation_type === 'customer_order.created') {
            $this->processCustomerOrder($operation);

            return;
        }

        throw new RuntimeException('نوع عملية المزامنة غير مدعوم.');
    }

    /**
     * The payload with each temporary product number of the device replaced by the one the server gave it.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $payload
     * @return array<TKey, mixed>
     */
    private function withCentralProductIds(BranchSyncOperation $operation, array $payload): array
    {
        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                $payload[$key] = $this->withCentralProductIds($operation, $value);
            } elseif ($key === 'product_id' && is_numeric($value) && DeviceRecords::isLocalId((int) $value)) {
                $payload[$key] = $this->centralProductId($operation, (int) $value);
            }
        }

        return $payload;
    }

    private function centralProductId(BranchSyncOperation $operation, int $productId): int
    {
        $made = BranchSyncOperation::query()->where('tenant_id', $operation->tenant_id)->where('branch_id', $operation->branch_id)
            ->where('operation_type', 'product.created')->where('status', 'synced')->where('payload->product->id', $productId)->first()?->result;
        if (! isset($made['product_id'])) {
            throw new RuntimeException('لم يُرحّل الصنف الجديد بعد. رحّله أولاً ثم أعد محاولة هذه العملية.');
        }

        return (int) $made['product_id'];
    }

    /**
     * Saves a product made on a device without internet, as the products page saves a new one: in every
     * branch, with this branch's prices in the others too when its price is unified, and its opening stock here.
     */
    private function processProduct(BranchSyncOperation $operation): void
    {
        $data = Validator::make($operation->payload['product'] ?? [], [
            'id' => ['required', 'integer', 'min:'.DeviceRecords::FIRST_LOCAL_ID],
            'name' => ['required', 'string', 'max:255'],
            'category_id' => ['nullable', 'integer'],
            'web_category_id' => ['nullable', 'integer'],
            'cost_price' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'is_price_unified' => ['required', 'boolean'],
            'show_in_website' => ['required', 'boolean'],
            'barcodes' => ['present', 'array', 'max:50'],
            'barcodes.*' => ['required', 'string', 'max:255', 'distinct'],
            'retail_price' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'wholesale_price' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'min_wholesale_quantity' => ['required', 'integer', 'min:1'],
            'alert_quantity' => ['required', 'numeric', 'min:0'],
            'opening_stock' => ['required', 'numeric'],
            'created_by' => ['nullable', 'integer'],
        ])->validate();
        $this->assertTenantUser($operation->tenant_id, $data['created_by'] ?? null);
        foreach (['category_id' => 'categories', 'web_category_id' => 'web_categories'] as $column => $table) {
            if (($data[$column] ?? null) !== null && ! DB::table($table)->where('tenant_id', $operation->tenant_id)->where('id', $data[$column])->exists()) {
                throw new RuntimeException('تصنيف الصنف «'.$data['name'].'» غير موجود في النظام المركزي.');
            }
        }
        $taken = ProductBarcode::query()->where('tenant_id', $operation->tenant_id)->whereIn('barcode', $data['barcodes'])->pluck('barcode');
        if ($taken->isNotEmpty()) {
            throw new RuntimeException('الباركود مستخدم مسبقاً في صنف آخر على النظام المركزي: '.$taken->implode('، '));
        }

        $product = Product::query()->create([
            'tenant_id' => $operation->tenant_id, 'category_id' => $data['category_id'] ?? null,
            'web_category_id' => $data['web_category_id'] ?? null, 'name' => trim($data['name']),
            'cost_price' => $data['cost_price'], 'is_price_unified' => $data['is_price_unified'],
            'show_in_website' => $data['show_in_website'], 'images' => [],
        ]);
        $prices = ['retail_price' => $data['retail_price'], 'wholesale_price' => $data['wholesale_price'],
            'min_wholesale_quantity' => $data['min_wholesale_quantity']];
        $branchIds = DB::table('branches')->where('tenant_id', $operation->tenant_id)->orderBy('id')->pluck('id');
        foreach ($branchIds as $branchId) {
            $here = (int) $branchId === (int) $operation->branch_id;
            $openingStock = $here ? (float) $data['opening_stock'] : 0.0;
            DB::table('branch_products')->insert([
                'tenant_id' => $operation->tenant_id, 'branch_id' => $branchId, 'product_id' => $product->id,
                'stock_quantity' => $openingStock, 'created_at' => now(), 'updated_at' => now(),
            ] + ($here || $data['is_price_unified'] ? $prices : ['retail_price' => 0, 'wholesale_price' => 0, 'min_wholesale_quantity' => 1])
              + ($here ? ['alert_quantity' => $data['alert_quantity']] : [])
              + (abs($openingStock) > 0.000001 ? ['stock_source_type' => 'opening', 'stock_actor_id' => $data['created_by'] ?? null]
                + StockMovementContext::attributes() : []));
        }
        foreach ($data['barcodes'] as $barcode) {
            ProductBarcode::query()->create(['tenant_id' => $operation->tenant_id, 'product_id' => $product->id, 'barcode' => $barcode]);
        }
        $operation->result = ['product_id' => (int) $product->id, 'product_number' => $product->product_number];
    }

    /**
     * Applies prices changed on a device to its branch, as the products page does, unless the central system
     * changed them meanwhile: the central price then stays, and the device is told so.
     */
    private function processProductPrices(BranchSyncOperation $operation): void
    {
        $data = Validator::make($operation->payload['prices'] ?? [], [
            'product_id' => ['required', 'integer', 'min:1'],
            'retail_price' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'wholesale_price' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'min_wholesale_quantity' => ['required', 'integer', 'min:1'],
            'alert_quantity' => ['required', 'numeric', 'min:0'],
            'previous.retail_price' => ['required', 'numeric'],
            'previous.wholesale_price' => ['required', 'numeric'],
            'previous.min_wholesale_quantity' => ['required', 'integer'],
            'changed_by' => ['nullable', 'integer'],
        ])->validate();
        $this->assertTenantUser($operation->tenant_id, $data['changed_by'] ?? null);
        $product = Product::query()->where('tenant_id', $operation->tenant_id)->find((int) $data['product_id']);
        if (! $product) {
            throw new RuntimeException('الصنف غير موجود في النظام المركزي.');
        }
        $current = DB::table('branch_products')->where('tenant_id', $operation->tenant_id)->where('branch_id', $operation->branch_id)
            ->where('product_id', $product->id)->lockForUpdate()->first();
        $prices = ['retail_price' => $data['retail_price'], 'wholesale_price' => $data['wholesale_price'],
            'min_wholesale_quantity' => $data['min_wholesale_quantity'], 'alert_quantity' => $data['alert_quantity'], 'updated_at' => now()];
        if (! $current) {
            DB::table('branch_products')->insert($prices + ['tenant_id' => $operation->tenant_id, 'branch_id' => $operation->branch_id,
                'product_id' => $product->id, 'stock_quantity' => 0, 'created_at' => now()]);
        } else {
            $changedCentrally = abs((float) $current->retail_price - (float) $data['previous']['retail_price']) >= 0.005
                || abs((float) $current->wholesale_price - (float) $data['previous']['wholesale_price']) >= 0.005
                || (int) $current->min_wholesale_quantity !== (int) $data['previous']['min_wholesale_quantity'];
            if ($changedCentrally) {
                throw new RuntimeException('تغيّر سعر «'.$product->name.'» على النظام المركزي بعد تعديله على الجهاز، فبقي سعر النظام المركزي ('
                    .rtrim(rtrim(number_format((float) $current->retail_price, 2, '.', ''), '0'), '.').'). عدّله من هناك إن لزم.');
            }
            DB::table('branch_products')->where('id', $current->id)->update($prices);
        }
        $product->update(['is_price_unified' => false]);
        $operation->result = ['product_id' => (int) $product->id];
    }

    /**
     * The central number of a customer named by a device. A customer made on the device has a temporary
     * number there, and keeps it in operations saved before the device learned the central one.
     */
    /**
     * Saves a purchase return to a supplier recorded on a device without internet, under the device's number.
     * The same return arriving again is recognized by its number, supplier and total.
     */
    private function processPurchaseReturn(BranchSyncOperation $operation): void
    {
        $data = Validator::make($operation->payload['return'] ?? [], [
            'reference_number' => ['required', 'string', 'max:100'],
            'date' => ['required', 'date'],
            'party_id' => ['required', 'integer'],
            'total' => ['required', 'numeric', 'min:0'],
            'discount_type' => ['required', 'in:fixed,percentage'],
            'discount_rate' => ['required', 'numeric', 'min:0'],
            'tax_percent' => ['required', 'numeric', 'min:0'],
            'paid' => ['required', 'numeric', 'min:0'],
            'payment_method' => ['required', 'in:cash,card,bank_transfer,cheque'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'created_by' => ['required', 'integer'],
            'lines' => ['required', 'array', 'min:1', 'max:1000'],
            'lines.*.product_id' => ['required', 'integer', 'distinct'],
            'lines.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'lines.*.bonus' => ['nullable', 'numeric', 'min:0'],
            'lines.*.price' => ['required', 'numeric', 'min:0'],
        ])->validate();
        $data['party_id'] = $this->centralPartyId($operation, (int) $data['party_id']);
        $saved = DB::table('purchase_returns')->where('tenant_id', $operation->tenant_id)->where('reference_number', $data['reference_number'])->first();
        if ($saved) {
            if ((int) $saved->supplier_id !== (int) $data['party_id'] || abs((float) $saved->total - (float) $data['total']) >= 0.01) {
                throw new RuntimeException('رقم مردود المشتريات '.$data['reference_number'].' مستخدم في النظام المركزي لمردود آخر.');
            }
            $operation->result = ['purchase_return_id' => (int) $saved->id];

            return;
        }
        $this->assertTenantUser($operation->tenant_id, $data['created_by']);
        if (! Party::query()->where('tenant_id', $operation->tenant_id)->where('is_active', true)->whereKey($data['party_id'])->exists()) {
            throw new RuntimeException('المورد غير موجود أو موقوف في النظام المركزي.');
        }
        try {
            $id = app(PurchaseReturnWriter::class)->create($operation->tenant_id, $operation->branch_id, $data['created_by'], [
                'reference_number' => $data['reference_number'], 'date' => $data['date'], 'party_id' => $data['party_id'],
                'discount_type' => $data['discount_type'], 'discount_rate' => (float) $data['discount_rate'],
                'tax_percent' => (float) $data['tax_percent'], 'paid' => (float) $data['paid'], 'payment_method' => $data['payment_method'],
                'notes' => $data['notes'], 'lines' => $data['lines'],
            ]);
        } catch (\DomainException $exception) {
            throw new RuntimeException($exception->getMessage(), 0, $exception);
        }
        $operation->result = ['purchase_return_id' => $id];
    }

    /** Saves a stock in/out voucher made on a device, once under its number, as the stock vouchers page does. */
    private function processStockVoucher(BranchSyncOperation $operation): void
    {
        $data = Validator::make($operation->payload['voucher'] ?? [], [
            'voucher_number' => ['required', 'string', 'max:60'],
            'type' => ['required', 'in:in,out'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'created_by' => ['required', 'integer'],
            'created_at' => ['nullable', 'date'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.product_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999999.999'],
            'lines.*.unit_cost' => ['required', 'numeric', 'gte:0', 'max:999999999.99'],
        ])->validate();
        $saved = StockVoucher::query()->where('tenant_id', $operation->tenant_id)->where('voucher_number', $data['voucher_number'])->first();
        if ($saved) {
            $operation->result = ['stock_voucher_id' => (int) $saved->id];

            return;
        }
        $this->assertTenantUser($operation->tenant_id, $data['created_by']);
        $productIds = array_unique(array_map(fn (array $line): int => (int) $line['product_id'], $data['lines']));
        if (Product::query()->where('tenant_id', $operation->tenant_id)->whereIn('id', $productIds)->count() !== count($productIds)) {
            throw new RuntimeException('أحد أصناف سند المخزون غير موجود في النظام المركزي.');
        }
        $voucher = app(StockVoucherWriter::class)->save(User::query()->findOrFail((int) $data['created_by']), (int) $operation->branch_id,
            $data['type'], $data['notes'] ?? null, $data['lines'], null, $data['voucher_number'],
            isset($data['created_at']) ? Carbon::parse($data['created_at']) : null);
        $operation->result = ['stock_voucher_id' => (int) $voucher->id];
    }

    /**
     * Records a stock count approved on a device. Each counted product moves by the difference the device
     * found, so sales and purchases that reached the server meanwhile are not undone.
     */
    private function processStockCount(BranchSyncOperation $operation): void
    {
        $data = Validator::make($operation->payload['count'] ?? [], [
            'count_number' => ['required', 'string', 'max:60'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'created_by' => ['nullable', 'integer'],
            'approved_by' => ['required', 'integer'],
            'approved_at' => ['required', 'date'],
            'items' => ['required', 'array', 'min:1', 'max:5000'],
            'items.*.product_id' => ['required', 'integer', 'distinct'],
            'items.*.counted_quantity' => ['required', 'numeric', 'min:0'],
            'items.*.system_quantity' => ['required', 'numeric'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0'],
        ])->validate();
        $saved = StockCount::query()->where('tenant_id', $operation->tenant_id)->where('count_number', $data['count_number'])->first();
        if ($saved) {
            $operation->result = ['stock_count_id' => (int) $saved->id];

            return;
        }
        $this->assertTenantUser($operation->tenant_id, $data['approved_by']);
        $this->assertTenantUser($operation->tenant_id, $data['created_by'] ?? null);
        $productIds = array_map(fn (array $item): int => (int) $item['product_id'], $data['items']);
        if (Product::query()->where('tenant_id', $operation->tenant_id)->whereIn('id', $productIds)->count() !== count($productIds)) {
            throw new RuntimeException('أحد أصناف الجرد غير موجود في النظام المركزي.');
        }

        $count = StockCount::query()->create([
            'tenant_id' => $operation->tenant_id, 'branch_id' => $operation->branch_id, 'count_number' => $data['count_number'],
            'status' => 'approved', 'notes' => $data['notes'] ?? null, 'created_by' => $data['created_by'] ?? null,
            'approved_by' => $data['approved_by'], 'approved_at' => Carbon::parse($data['approved_at']),
        ]);
        $stocks = BranchProduct::query()->where('tenant_id', $operation->tenant_id)->where('branch_id', $operation->branch_id)
            ->whereIn('product_id', $productIds)->lockForUpdate()->get()->keyBy('product_id');
        foreach ($data['items'] as $item) {
            $count->items()->create(['tenant_id' => $operation->tenant_id, 'product_id' => $item['product_id'],
                'counted_quantity' => $item['counted_quantity'], 'system_quantity' => $item['system_quantity'], 'unit_cost' => $item['unit_cost']]);
            $difference = round((float) $item['counted_quantity'] - (float) $item['system_quantity'], 3);
            if (abs($difference) < 0.0005) {
                continue;
            }
            $stock = $stocks->get($item['product_id']) ?? BranchProduct::query()->create([
                'tenant_id' => $operation->tenant_id, 'branch_id' => $operation->branch_id, 'product_id' => $item['product_id'], 'stock_quantity' => 0,
            ]);
            StockMovementContext::reference('stock_count', $count->id, fn () => $stock->increment('stock_quantity', $difference), $count->count_number);
        }
        $operation->result = ['stock_count_id' => (int) $count->id];
    }

    private function centralPartyId(BranchSyncOperation $operation, ?int $partyId): ?int
    {
        if ($partyId === null || ! DeviceRecords::isLocalId($partyId)) {
            return $partyId;
        }
        $made = BranchSyncOperation::query()->where('tenant_id', $operation->tenant_id)->where('branch_id', $operation->branch_id)
            ->where('operation_type', 'party.created')->where('status', 'synced')->where('payload->party->id', $partyId)->first()?->result;
        if (! isset($made['party_id'])) {
            throw new RuntimeException('لم يُرحّل الزبون الجديد بعد. رحّله أولاً ثم أعد محاولة هذه العملية.');
        }

        return (int) $made['party_id'];
    }

    /**
     * Saves a purchase invoice recorded on a device without internet, as the purchases page would, with the
     * device's number and lines. Its sync identifier makes a repeated upload return the invoice already saved.
     */
    private function processPurchase(BranchSyncOperation $operation): void
    {
        $data = Validator::make($operation->payload['purchase'] ?? [], [
            'sync_uuid' => ['required', 'uuid'],
            'reference_number' => ['required', 'string', 'max:255'],
            'invoice_date' => ['required', 'date'],
            'created_at' => ['required', 'date'],
            'supplier_id' => ['required', 'integer'],
            'discount' => ['required', 'numeric', 'min:0'],
            'discount_type' => ['required', 'in:fixed,percentage'],
            'paid_amount' => ['required', 'numeric', 'min:0'],
            'payment_method' => ['required', 'in:cash,card,bank_transfer,cheque'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'created_by' => ['required', 'integer'],
            'items' => ['required', 'array', 'min:1', 'max:1000'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.bonus' => ['nullable', 'numeric', 'min:0'],
            'items.*.price' => ['required', 'numeric', 'min:0'],
            'items.*.total' => ['required', 'numeric', 'min:0'],
            'items.*.expiry_date' => ['nullable', 'date'],
        ])->validate();

        $saved = DB::table('purchases')->where('tenant_id', $operation->tenant_id)->where('sync_uuid', $data['sync_uuid'])->value('id');
        if ($saved) {
            $operation->result = ['purchase_id' => (int) $saved];

            return;
        }
        $this->assertTenantUser($operation->tenant_id, $data['created_by']);
        $user = User::query()->findOrFail((int) $data['created_by']);
        $data['supplier_id'] = $this->centralPartyId($operation, (int) $data['supplier_id']);
        $productIds = array_unique(array_map(fn (array $item): int => (int) $item['product_id'], $data['items']));
        if (Product::query()->where('tenant_id', $operation->tenant_id)->whereIn('id', $productIds)->count() !== count($productIds)) {
            throw new RuntimeException('أحد أصناف فاتورة المشتريات غير موجود في قاعدة البيانات المركزية.');
        }

        $purchaseId = app(PurchaseWriter::class)->save($user, [
            'branch_id' => $operation->branch_id, 'supplier_id' => $data['supplier_id'],
            'reference_number' => $data['reference_number'], 'invoice_date' => $data['invoice_date'],
            'discount' => (float) $data['discount'], 'discount_type' => $data['discount_type'],
            'paid_amount' => (float) $data['paid_amount'], 'payment_method' => $data['payment_method'],
            'notes' => $data['notes'] ?? null, 'sync_uuid' => $data['sync_uuid'], 'items' => $data['items'],
        ], Carbon::parse($data['created_at']));
        $operation->result = ['purchase_id' => $purchaseId];
    }

    /**
     * Saves a sales return to a customer recorded on a device without internet, with the device's number.
     * Its sync identifier makes a repeated upload return the return already saved.
     */
    private function processSalesReturn(BranchSyncOperation $operation): void
    {
        $data = Validator::make($operation->payload['return'] ?? [], [
            'sync_uuid' => ['required', 'uuid'],
            'invoice_number' => ['required', 'string', 'max:100'],
            'date' => ['required', 'date'],
            'party_id' => ['required', 'integer'],
            'discount_type' => ['required', 'in:fixed,percentage'],
            'discount_rate' => ['required', 'numeric', 'min:0'],
            'tax_percent' => ['required', 'numeric', 'min:0'],
            'paid' => ['required', 'numeric', 'min:0'],
            'payment_method' => ['required', 'in:cash,card,bank_transfer,cheque'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'created_by' => ['nullable', 'integer'],
            'lines' => ['required', 'array', 'min:1', 'max:500'],
            'lines.*.product_id' => ['required', 'integer', 'distinct'],
            'lines.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'lines.*.bonus' => ['nullable', 'numeric', 'min:0'],
            'lines.*.price' => ['required', 'numeric', 'min:0'],
            'lines.*.returned_to_stock' => ['sometimes', 'boolean'],
        ])->validate();

        $saved = Order::withTrashed()->where('tenant_id', $operation->tenant_id)->where('sync_uuid', $data['sync_uuid'])->first();
        if ($saved) {
            $operation->result = ['order_id' => (int) $saved->id];

            return;
        }
        $this->assertTenantUser($operation->tenant_id, $data['created_by'] ?? null);
        if (Order::withTrashed()->where('tenant_id', $operation->tenant_id)->where('invoice_number', $data['invoice_number'])->exists()) {
            throw new RuntimeException('رقم المردود مستخدم بالفعل في المركز.');
        }
        $data['party_id'] = $this->centralPartyId($operation, (int) $data['party_id']);
        if (! Party::query()->where('tenant_id', $operation->tenant_id)->where('is_active', true)->whereKey($data['party_id'])->exists()) {
            throw new RuntimeException('الزبون غير موجود أو غير نشط في قاعدة البيانات المركزية.');
        }
        $productIds = array_map(fn (array $line): int => (int) $line['product_id'], $data['lines']);
        if (Product::query()->where('tenant_id', $operation->tenant_id)->whereIn('id', $productIds)->count() !== count($productIds)) {
            throw new RuntimeException('أحد أصناف المردود غير موجود في قاعدة البيانات المركزية.');
        }
        $restocked = array_map(fn (array $line): int => (int) $line['product_id'],
            array_filter($data['lines'], fn (array $line): bool => (bool) ($line['returned_to_stock'] ?? true)));
        if (BranchProduct::query()->where('tenant_id', $operation->tenant_id)->where('branch_id', $operation->branch_id)
            ->whereIn('product_id', $restocked)->count() !== count($restocked)) {
            throw new RuntimeException('أحد أصناف المردود غير معرّف في مخزون هذا الفرع في المركز.');
        }

        try {
            $return = app(SalesReturnWriter::class)->create($operation->tenant_id, $operation->branch_id, $data['created_by'] ?? null, [
                'invoice_number' => $data['invoice_number'], 'sync_uuid' => $data['sync_uuid'], 'date' => $data['date'], 'party_id' => $data['party_id'],
                'discount_type' => $data['discount_type'], 'discount_rate' => (float) $data['discount_rate'],
                'tax_percent' => (float) $data['tax_percent'], 'paid' => (float) $data['paid'], 'payment_method' => $data['payment_method'],
                'notes' => $data['notes'], 'lines' => $data['lines'],
            ]);
        } catch (\DomainException $exception) {
            throw new RuntimeException($exception->getMessage(), previous: $exception);
        }
        $operation->result = ['order_id' => (int) $return->id];
    }

    /** Creates a customer or supplier added on a device, under the next central code. */
    private function processParty(BranchSyncOperation $operation): void
    {
        $data = Validator::make($operation->payload['party'] ?? [], [
            'id' => ['required', 'integer', 'min:'.DeviceRecords::FIRST_LOCAL_ID],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'in:customer,supplier,both'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'tax_number' => ['nullable', 'string', 'max:50'],
            'opening_balance' => ['nullable', 'numeric'],
            'show_balance_on_invoices' => ['sometimes', 'boolean'],
            'created_by' => ['nullable', 'integer'],
        ])->validate();
        $this->assertTenantUser($operation->tenant_id, $data['created_by'] ?? null);
        $openingBalance = round((float) ($data['opening_balance'] ?? 0), 2);

        $party = Party::query()->create([
            'tenant_id' => $operation->tenant_id,
            'name' => $data['name'],
            'type' => $data['type'],
            'phone' => $data['phone'] ?? null,
            'email' => $data['email'] ?? null,
            'address' => $data['address'] ?? null,
            'tax_number' => $data['tax_number'] ?? null,
            'opening_balance' => $openingBalance,
            'current_balance' => $openingBalance,
            'show_balance_on_invoices' => $data['show_balance_on_invoices'] ?? true,
            'is_active' => true,
            'created_by' => $data['created_by'] ?? null,
        ]);
        $operation->result = ['party_id' => (int) $party->id, 'code' => $party->code];
    }

    /** Records a receipt or payment voucher saved on a device, with the effect it has when saved on the website. */
    private function processVoucher(BranchSyncOperation $operation): void
    {
        $data = Validator::make($operation->payload['voucher'] ?? [], [
            'voucher_number' => ['required', 'string', 'max:255'],
            'type' => ['required', 'in:receipt,payment'],
            'party_id' => ['required_if:type,receipt', 'required_without:expense_category', 'nullable', 'integer'],
            'order_sync_uuid' => ['nullable', 'uuid'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_method' => ['required', 'in:cash,card,bank_transfer,cheque'],
            'payment_date' => ['required', 'date'],
            'expense_category' => ['nullable', 'string', 'in:'.implode(',', Payment::EXPENSE_CATEGORIES)],
            'notes' => ['nullable', 'string', 'max:5000'],
            'created_by' => ['nullable', 'integer'],
        ])->validate();
        $this->assertTenantUser($operation->tenant_id, $data['created_by'] ?? null);
        if (Payment::withTrashed()->where('tenant_id', $operation->tenant_id)->where('voucher_number', $data['voucher_number'])->exists()) {
            throw new RuntimeException('رقم السند مستخدم بالفعل في المركز.');
        }

        $partyId = $this->centralPartyId($operation, isset($data['party_id']) ? (int) $data['party_id'] : null);
        $party = $partyId === null ? null
            : Party::query()->where('tenant_id', $operation->tenant_id)->whereKey($partyId)->lockForUpdate()->first();
        if ($partyId !== null && ! $party) {
            throw new RuntimeException('الزبون أو المورد غير موجود في قاعدة البيانات المركزية.');
        }

        $order = null;
        if (! empty($data['order_sync_uuid'])) {
            $order = Order::query()->where('tenant_id', $operation->tenant_id)->where('sync_uuid', $data['order_sync_uuid'])->lockForUpdate()->first();
            if (! $order || $order->type === 'return' || (int) $order->customer_id !== (int) $partyId) {
                throw new RuntimeException('الفاتورة المرتبطة بالسند غير موجودة في المركز أو ليست لهذا الزبون.');
            }
        }

        Payment::query()->create([
            'tenant_id' => $operation->tenant_id,
            'branch_id' => $operation->branch_id,
            'created_by' => $data['created_by'] ?? null,
            'party_id' => $party?->id,
            'order_id' => $order?->id,
            'type' => $data['type'],
            'voucher_number' => $data['voucher_number'],
            'amount' => $data['amount'],
            'payment_method' => $data['payment_method'],
            'payment_date' => $data['payment_date'],
            'expense_category' => $party ? null : ($data['expense_category'] ?? null),
            'notes' => $data['notes'] ?? null,
        ]);

        if ($party && $data['type'] === 'receipt') {
            app(PartyBalance::class)->applySale($party, -(float) $data['amount']);
        } elseif ($party) {
            app(PartyBalance::class)->applyPurchase($party, -(float) $data['amount']);
        }
        if ($order && $data['type'] === 'receipt') {
            $received = (float) Payment::query()->where('tenant_id', $operation->tenant_id)->where('order_id', $order->id)
                ->where('type', 'receipt')->sum('amount');
            $paid = min((float) $order->total, $received + (float) $order->delivery_fee);
            $order->update(['paid_amount' => $paid, 'payment_status' => $paid >= (float) $order->total ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid')]);
        }
    }

    /** Saves a customer's order («عرض سعر / طلبية») taken on a device, under the reference printed there. */
    private function processCustomerOrder(BranchSyncOperation $operation): void
    {
        $data = Validator::make($operation->payload['order'] ?? [], [
            'reference' => ['required', 'string', 'max:40'],
            'party_id' => ['required', 'integer'],
            'created_by' => ['required', 'integer'],
            'created_at' => ['required', 'date'],
            'visit_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'items' => ['required', 'array', 'min:1', 'max:300'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.price' => ['required', 'numeric', 'min:0'],
        ])->validate();
        $this->assertTenantUser($operation->tenant_id, (int) $data['created_by']);
        if (CustomerOrder::query()->where('tenant_id', $operation->tenant_id)->where('reference', $data['reference'])->exists()) {
            throw new RuntimeException('رقم الطلبية مستخدم بالفعل في المركز.');
        }
        $order = app(CustomerOrderBook::class)->save(User::query()->findOrFail((int) $data['created_by']), [
            'branch_id' => (int) $operation->branch_id,
            'customer_id' => (int) $this->centralPartyId($operation, (int) $data['party_id']),
            'visit_date' => $data['visit_date'] ?? null,
            'notes' => $data['notes'] ?? null,
            'items' => $data['items'],
        ]);
        $order->forceFill(['reference' => $data['reference'],
            'created_at' => Carbon::parse($data['created_at'])->setTimezone(config('app.timezone'))])->save();
    }

    /** Saves a customer phone number entered at a branch point of sale on the central customer. */
    private function processCustomerPhone(BranchSyncOperation $operation): void
    {
        $data = Validator::make($operation->payload['customer'] ?? [], [
            'id' => ['required', 'integer', 'min:1'],
            'phone' => ['required', 'string', 'max:40'],
        ])->validate();
        $customer = Party::query()->where('tenant_id', $operation->tenant_id)
            ->whereIn('type', ['customer', 'supplier', 'both'])->whereKey($this->centralPartyId($operation, (int) $data['id']))->first();
        if (! $customer) {
            throw new RuntimeException('الزبون غير موجود في المركز.');
        }
        $customer->forceFill(['phone' => trim($data['phone'])])->save();
    }

    /** Adds a barcode scanned at a branch to a product of that branch, unless another product already uses it. */
    private function processBarcodeAttachment(BranchSyncOperation $operation): void
    {
        $data = Validator::make($operation->payload['barcode'] ?? [], [
            'product_id' => ['required', 'integer', 'min:1'],
            'barcode' => ['required', 'string', 'max:100'],
        ])->validate();
        $productExists = Product::query()->where('tenant_id', $operation->tenant_id)->whereKey($data['product_id'])
            ->whereHas('branchProducts', fn ($query) => $query->where('branch_id', $operation->branch_id))->exists();
        if (! $productExists) {
            throw new RuntimeException('الصنف غير مرتبط بفرع المزامنة في المركز.');
        }
        $barcode = ProductBarcode::query()->where('tenant_id', $operation->tenant_id)->where('barcode', $data['barcode'])
            ->lockForUpdate()->first();
        if ($barcode && (int) $barcode->product_id !== (int) $data['product_id']) {
            throw new RuntimeException('الباركود مسجل لصنف آخر في المركز.');
        }
        if (! $barcode) {
            ProductBarcode::query()->create(['tenant_id' => $operation->tenant_id,
                'product_id' => $data['product_id'], 'barcode' => $data['barcode']]);
        }
    }

    /** Records a cash expense paid from a desktop shift drawer; the voucher number makes a resend harmless. */
    private function processExpense(BranchSyncOperation $operation): void
    {
        $data = Validator::make($operation->payload, [
            'payment' => ['required', 'array'],
            'payment.voucher_number' => ['required', 'string', 'max:255'],
            'payment.amount' => ['required', 'numeric', 'gt:0'],
            'payment.payment_method' => ['required', 'in:cash,card,bank_transfer,cheque'],
            'payment.payment_date' => ['required', 'date'],
            'payment.created_by' => ['nullable', 'integer'],
            'payment.notes' => ['nullable', 'string', 'max:5000'],
            'payment.expense_category' => ['nullable', 'string', 'max:80'],
            'shift' => ['required', 'array'],
            'shift.sync_uuid' => ['required', 'uuid'],
            'shift.opening_cash' => ['required', 'numeric', 'min:0'],
            'shift.opened_at' => ['required', 'date'],
            'shift.opened_by' => ['nullable', 'integer'],
            'shift.notes' => ['nullable', 'string'],
        ])->validate();
        $this->assertTenantUser($operation->tenant_id, $data['payment']['created_by'] ?? null);
        $this->assertTenantUser($operation->tenant_id, $data['shift']['opened_by'] ?? null);

        $shift = Shift::query()->where('tenant_id', $operation->tenant_id)->where('branch_id', $operation->branch_id)
            ->where('sync_uuid', $data['shift']['sync_uuid'])->lockForUpdate()->first()
            ?? Shift::query()->create([
                'tenant_id' => $operation->tenant_id,
                'branch_id' => $operation->branch_id,
                'sync_uuid' => $data['shift']['sync_uuid'],
                'opening_cash' => $data['shift']['opening_cash'],
                'status' => 'open',
                'opened_at' => $data['shift']['opened_at'],
                'opened_by' => $data['shift']['opened_by'] ?? null,
                'notes' => $data['shift']['notes'] ?? null,
            ]);

        if (Payment::withTrashed()->where('tenant_id', $operation->tenant_id)
            ->where('voucher_number', $data['payment']['voucher_number'])->exists()) {
            return;
        }

        Payment::query()->create([
            'tenant_id' => $operation->tenant_id,
            'branch_id' => $operation->branch_id,
            'shift_id' => $shift->id,
            'created_by' => $data['payment']['created_by'] ?? null,
            'type' => 'payment',
            'voucher_number' => $data['payment']['voucher_number'],
            'amount' => $data['payment']['amount'],
            'payment_method' => $data['payment']['payment_method'],
            'expense_category' => $data['payment']['expense_category'] ?? null,
            'notes' => $data['payment']['notes'] ?? null,
            'payment_date' => $data['payment']['payment_date'],
        ]);
    }

    private function processShiftOpen(BranchSyncOperation $operation): void
    {
        $shiftData = Validator::make($operation->payload['shift'] ?? [], [
            'sync_uuid' => ['required', 'uuid'],
            'opening_cash' => ['required', 'numeric', 'min:0'],
            'opened_at' => ['required', 'date'],
            'opened_by' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string'],
        ])->validate();
        $this->assertTenantUser($operation->tenant_id, $shiftData['opened_by'] ?? null);

        $shift = Shift::query()
            ->where('tenant_id', $operation->tenant_id)
            ->where('branch_id', $operation->branch_id)
            ->where('sync_uuid', $shiftData['sync_uuid'])
            ->lockForUpdate()
            ->first();

        if ($shift) {
            return;
        }

        Shift::query()->create([
            'tenant_id' => $operation->tenant_id,
            'branch_id' => $operation->branch_id,
            'sync_uuid' => $shiftData['sync_uuid'],
            'opening_cash' => $shiftData['opening_cash'],
            'status' => 'open',
            'opened_at' => $shiftData['opened_at'],
            'opened_by' => $shiftData['opened_by'] ?? null,
            'notes' => $shiftData['notes'] ?? null,
        ]);
    }

    private function processShiftClose(BranchSyncOperation $operation): void
    {
        $shiftData = $this->validateShift($operation->payload['shift'] ?? []);
        $this->assertTenantUser($operation->tenant_id, $shiftData['opened_by'] ?? null);
        $this->assertTenantUser($operation->tenant_id, $shiftData['closed_by'] ?? null);

        $shift = Shift::query()
            ->where('tenant_id', $operation->tenant_id)
            ->where('branch_id', $operation->branch_id)
            ->where('sync_uuid', $shiftData['sync_uuid'])
            ->lockForUpdate()
            ->first();

        $attributes = [
            'tenant_id' => $operation->tenant_id,
            'branch_id' => $operation->branch_id,
            'sync_uuid' => $shiftData['sync_uuid'],
            'opening_cash' => $shiftData['opening_cash'],
            'expected_cash' => $shiftData['expected_cash'],
            'actual_cash' => $shiftData['actual_cash'],
            'difference' => $shiftData['difference'],
            'total_sales' => $shiftData['total_sales'],
            'total_returns' => $shiftData['total_returns'],
            'status' => 'closed',
            'opened_at' => $shiftData['opened_at'],
            'opened_by' => $shiftData['opened_by'] ?? null,
            'closed_at' => $shiftData['closed_at'],
            'closed_by' => $shiftData['closed_by'] ?? null,
            'notes' => $shiftData['notes'] ?? null,
        ];

        if ($shift) {
            $shift->update($attributes);

            return;
        }

        Shift::query()->create($attributes);
    }

    private function processSale(BranchSyncOperation $operation): void
    {
        $payload = $this->validateSale($operation->payload);
        $orderData = $payload['order'];
        $shiftData = $payload['shift'];
        foreach (['customer_id', 'delivery_party_id'] as $column) {
            $orderData[$column] = $this->centralPartyId($operation, isset($orderData[$column]) ? (int) $orderData[$column] : null);
        }
        $this->assertTenantUser($operation->tenant_id, $orderData['created_by'] ?? null);
        $this->assertTenantUser($operation->tenant_id, $shiftData['opened_by'] ?? null);
        if (! empty($orderData['delivery_party_id']) && ! Party::query()
            ->where('tenant_id', $operation->tenant_id)
            ->where('is_active', true)
            ->whereIn('type', ['supplier', 'both'])
            ->whereKey($orderData['delivery_party_id'])
            ->exists()) {
            throw new RuntimeException('شركة التوصيل غير متاحة لهذا المتجر.');
        }

        $party = null;
        if (($orderData['customer_id'] ?? null) !== null) {
            $party = Party::query()
                ->where('tenant_id', $operation->tenant_id)
                ->whereKey($orderData['customer_id'])
                ->lockForUpdate()
                ->first();

            if (! $party) {
                throw new RuntimeException('الزبون غير موجود في قاعدة البيانات المركزية.');
            }
        }

        $shift = Shift::query()
            ->where('tenant_id', $operation->tenant_id)
            ->where('branch_id', $operation->branch_id)
            ->where('sync_uuid', $shiftData['sync_uuid'])
            ->lockForUpdate()
            ->first();

        if (! $shift) {
            $shift = Shift::query()->create([
                'tenant_id' => $operation->tenant_id,
                'branch_id' => $operation->branch_id,
                'sync_uuid' => $shiftData['sync_uuid'],
                'opening_cash' => $shiftData['opening_cash'],
                'status' => 'open',
                'opened_at' => $shiftData['opened_at'],
                'opened_by' => $shiftData['opened_by'] ?? null,
                'notes' => $shiftData['notes'] ?? null,
            ]);
        }

        $order = Order::query()
            ->where('tenant_id', $operation->tenant_id)
            ->where('sync_uuid', $orderData['sync_uuid'])
            ->lockForUpdate()
            ->first();

        if (Order::query()
            ->where('tenant_id', $operation->tenant_id)
            ->where('invoice_number', $orderData['invoice_number'])
            ->when($order, fn ($query) => $query->where('sync_uuid', '!=', $orderData['sync_uuid']))
            ->exists()) {
            throw new RuntimeException('رقم الفاتورة مستخدم بالفعل في المركز.');
        }

        if ($order) {
            throw new RuntimeException('الفاتورة موجودة مسبقًا في المركز؛ أرسل مرتجعًا بدل تعديل فاتورة متزامنة.');
        }

        $items = [];
        $quantitiesByProduct = [];
        foreach ($payload['items'] as $item) {
            $product = Product::query()
                ->where('tenant_id', $operation->tenant_id)
                ->whereKey($item['product_id'])
                ->first();
            $branchProduct = BranchProduct::query()
                ->where('tenant_id', $operation->tenant_id)
                ->where('branch_id', $operation->branch_id)
                ->where('product_id', $item['product_id'])
                ->lockForUpdate()
                ->first();

            if (! $product || ! $branchProduct) {
                throw new RuntimeException('أحد المنتجات غير مرتبط بفرع المزامنة في المركز.');
            }

            $quantity = (float) $item['quantity'];
            // A device whose local catalog had no cost for the product sends 0; the sale is then
            // recorded at the product's cost here, so reports do not show it as pure profit.
            // Returns keep what they sent: a return not put back in stock has no cost on purpose.
            if ($quantity > 0 && (float) $item['cost_price'] <= 0 && (float) $product->cost_price > 0) {
                $item['cost_price'] = (float) $product->cost_price;
                $item['total_cost'] = round((float) $product->cost_price * $quantity, 2);
                $orderData['total_cost'] = round((float) $orderData['total_cost'] + $item['total_cost'], 2);
                $orderData['total_profit'] = round((float) $orderData['total_profit'] - $item['total_cost'], 2);
            }
            $quantitiesByProduct[$product->id] = ($quantitiesByProduct[$product->id] ?? 0) + $quantity;
            $items[] = [$item, $branchProduct, $quantity];
        }

        if (! TenantSetting::getBool($operation->tenant_id, 'allow_negative_stock', false)) {
            foreach ($quantitiesByProduct as $productId => $quantity) {
                if ($quantity <= 0) {
                    continue;
                }

                $available = (float) BranchProduct::query()
                    ->where('tenant_id', $operation->tenant_id)
                    ->where('branch_id', $operation->branch_id)
                    ->where('product_id', $productId)
                    ->value('stock_quantity');

                if (TenantSetting::getBool($operation->tenant_id, 'unified_stock', false)) {
                    $available = (float) BranchProduct::query()
                        ->where('tenant_id', $operation->tenant_id)
                        ->where('product_id', $productId)
                        ->where('stock_quantity', '>', 0)
                        ->sum('stock_quantity');
                }

                if ($available < $quantity) {
                    $productName = Product::query()->whereKey($productId)->value('name') ?? $productId;
                    throw new RuntimeException("المخزون غير كافٍ لمزامنة المنتج: {$productName}.");
                }
            }
        }

        $orderAttributes = [
            'tenant_id' => $operation->tenant_id,
            'branch_id' => $operation->branch_id,
            'shift_id' => $orderData['type'] === 'wholesale' ? null : $shift->id,
            'created_by' => $orderData['created_by'] ?? null,
            'customer_id' => $orderData['customer_id'] ?? null,
            'delivery_party_id' => $orderData['delivery_party_id'] ?? null,
            'customer_name' => $orderData['customer_name'],
            'customer_phone' => $orderData['customer_phone'] ?? null,
            'customer_address' => $orderData['customer_address'] ?? null,
            'invoice_number' => $orderData['invoice_number'],
            'type' => $orderData['type'],
            'source' => $orderData['source'] ?? 'pos',
            'sale_kind' => $orderData['sale_kind'] ?? 'retail',
            'status' => 'completed',
            'subtotal' => $orderData['subtotal'],
            'tax_amount' => $orderData['tax_amount'],
            'discount_type' => $orderData['discount_type'],
            'discount_rate' => $orderData['discount_rate'],
            'discount' => $orderData['discount'],
            'delivery_fee' => $orderData['delivery_fee'],
            'total' => $orderData['total'],
            'total_cost' => $orderData['total_cost'],
            'total_profit' => $orderData['total_profit'],
            'paid_amount' => $orderData['paid_amount'],
            'payment_method' => $orderData['payment_method'] ?? null,
            'payment_status' => $orderData['payment_status'],
            'notes' => $orderData['notes'] ?? null,
            'sync_uuid' => $orderData['sync_uuid'],
        ];

        $order = Order::query()->create($orderAttributes + ['created_at' => $orderData['created_at']]);

        foreach ($items as [$item, $branchProduct, $quantity]) {
            OrderItem::query()->create([
                'tenant_id' => $operation->tenant_id,
                'order_id' => $order->id,
                'product_id' => $item['product_id'],
                'quantity' => $quantity,
                'is_gift' => (bool) ($item['is_gift'] ?? false),
                'returned_to_stock' => (bool) ($item['restock'] ?? true),
                'unit_price' => ! empty($item['is_gift']) ? 0 : $item['unit_price'],
                'total_price' => ! empty($item['is_gift']) ? 0 : $item['total_price'],
                'cost_price' => $item['cost_price'],
                'total_cost' => $item['total_cost'],
                'discount' => $item['discount'],
            ]);

            if ($quantity > 0) {
                app(BranchStockAllocator::class)->deduct($order, (int) $item['product_id'], $quantity, TenantSetting::getBool($operation->tenant_id, 'unified_stock', false), TenantSetting::getBool($operation->tenant_id, 'allow_negative_stock', false));
            } elseif ($quantity < 0 && ($item['restock'] ?? true)) {
                StockMovementContext::forDocument($order, fn () => $branchProduct->increment('stock_quantity', abs($quantity)));
            }
        }

        $this->syncPayment($operation, $order, $shift, $payload['payment'] ?? null);

        if ($party && $order->type !== 'return') {
            $outstanding = app(PartyBalance::class)->saleOutstanding($order);

            if ($outstanding > 0) {
                app(PartyBalance::class)->applySale($party, $outstanding);
            }
        }
    }

    /** @param array<string, mixed>|null $payment */
    private function syncPayment(BranchSyncOperation $operation, Order $order, Shift $shift, ?array $payment): void
    {
        $existing = Payment::withTrashed()
            ->where('tenant_id', $operation->tenant_id)
            ->where('order_id', $order->id)
            ->first();

        if ($order->type === 'pos' && ! $order->customer_id) {
            $existing?->delete();

            return;
        }

        if (! $payment || (float) $payment['amount'] <= 0) {
            $existing?->delete();

            return;
        }

        $attributes = [
            'tenant_id' => $operation->tenant_id,
            'branch_id' => $operation->branch_id,
            'shift_id' => $shift->id,
            'created_by' => $order->created_by,
            'party_id' => $order->customer_id,
            'type' => $payment['type'],
            'voucher_number' => $payment['voucher_number'],
            'amount' => $payment['amount'],
            'payment_method' => $payment['payment_method'],
            'order_id' => $order->id,
            'notes' => $payment['notes'] ?? null,
            'payment_date' => $payment['payment_date'],
        ];

        if ($existing) {
            if ($existing->trashed()) {
                $existing->restore();
            }

            $existing->update($attributes);
        } else {
            Payment::query()->create($attributes);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function validateSale(array $payload): array
    {
        return Validator::make($payload, [
            'order' => ['required', 'array'],
            'order.sync_uuid' => ['required', 'uuid'],
            'order.invoice_number' => ['required', 'string', 'max:255'],
            'order.created_at' => ['required', 'date'],
            'order.created_by' => ['nullable', 'integer'],
            'order.customer_id' => ['required_if:order.type,wholesale', 'nullable', 'integer'],
            'order.delivery_party_id' => ['nullable', 'integer'],
            'order.customer_name' => ['required', 'string', 'max:255'],
            'order.customer_phone' => ['nullable', 'string', 'max:255'],
            'order.customer_address' => ['nullable', 'string'],
            'order.type' => ['required', 'in:pos,return,wholesale'],
            'order.source' => ['sometimes', 'in:pos,web,api,online,sync'],
            'order.sale_kind' => ['sometimes', 'in:retail,wholesale'],
            'order.subtotal' => ['required', 'numeric'],
            'order.tax_amount' => ['required', 'numeric'],
            'order.discount_type' => ['required', 'in:fixed,percentage'],
            'order.discount_rate' => ['required', 'numeric'],
            'order.discount' => ['required', 'numeric'],
            'order.delivery_fee' => ['required', 'numeric'],
            'order.total' => ['required', 'numeric'],
            'order.total_cost' => ['required', 'numeric'],
            'order.total_profit' => ['required', 'numeric'],
            'order.paid_amount' => ['required', 'numeric'],
            'order.payment_method' => ['sometimes', 'nullable', 'in:cash,card,bank_transfer,cheque'],
            'order.payment_status' => ['required', 'in:paid,partial,unpaid'],
            'order.notes' => ['nullable', 'string'],
            'shift' => ['required', 'array'],
            'shift.sync_uuid' => ['required', 'uuid'],
            'shift.opening_cash' => ['required', 'numeric', 'min:0'],
            'shift.opened_at' => ['required', 'date'],
            'shift.opened_by' => ['nullable', 'integer'],
            'shift.notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1', 'max:300'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'not_in:0'],
            'items.*.is_gift' => ['sometimes', 'boolean'],
            'items.*.restock' => ['sometimes', 'boolean'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.total_price' => ['required', 'numeric'],
            'items.*.cost_price' => ['required', 'numeric', 'min:0'],
            'items.*.total_cost' => ['required', 'numeric'],
            'items.*.discount' => ['required', 'numeric', 'min:0'],
            'payment' => ['nullable', 'array'],
            'payment.amount' => ['required_with:payment', 'numeric', 'min:0'],
            'payment.type' => ['required_with:payment', 'in:receipt,payment'],
            'payment.voucher_number' => ['required_with:payment', 'string', 'max:255'],
            'payment.payment_method' => ['required_with:payment', 'in:cash,card,bank_transfer,cheque'],
            'payment.payment_date' => ['required_with:payment', 'date'],
            'payment.notes' => ['nullable', 'string'],
        ])->validate();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function validateShift(array $payload): array
    {
        return Validator::make($payload, [
            'sync_uuid' => ['required', 'uuid'],
            'opening_cash' => ['required', 'numeric', 'min:0'],
            'expected_cash' => ['required', 'numeric'],
            'actual_cash' => ['required', 'numeric', 'min:0'],
            'difference' => ['required', 'numeric'],
            'total_sales' => ['required', 'numeric'],
            'total_returns' => ['required', 'numeric'],
            'opened_at' => ['required', 'date'],
            'opened_by' => ['nullable', 'integer'],
            'closed_at' => ['required', 'date'],
            'closed_by' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string'],
        ])->validate();
    }

    private function assertTenantUser(int $tenantId, ?int $userId): void
    {
        if ($userId !== null && ! User::query()->where('tenant_id', $tenantId)->whereKey($userId)->exists()) {
            throw new RuntimeException('الموظف غير موجود في قاعدة البيانات المركزية.');
        }
    }
}
