<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductOffer;
use App\Models\Shift;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\ApiShiftLedger;
use App\Services\DataScope;
use App\Services\DeletedInvoiceBin;
use App\Services\DocumentNumber;
use App\Services\OfflineSale;
use App\Services\PartyBalance;
use App\Services\SalesInvoiceNumber;
use App\Services\StockMovementContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PosController extends Controller
{
    public function invoice(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer'],
            'before' => ['nullable', 'integer'],
            'after' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $user = $this->staffUser($request);
        $query = Order::query()->where('tenant_id', $user->tenant_id)
            ->where('branch_id', $validated['branch_id'])
            // Every sale shares one number sequence, so the archive walks POS, web and wholesale invoices alike.
            ->whereIn('type', ['pos', 'wholesale', 'online'])->where('status', 'completed')
            ->tap(fn ($query) => $this->visibleOrders($query, $user));
        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(fn ($query) => $query->whereInvoiceNumber($search)->orWhere('id', ctype_digit($search) ? (int) $search : 0));
        }
        if (! empty($validated['before'])) {
            $query->where('id', '<', $validated['before']);
        }
        if (! empty($validated['after'])) {
            $query->where('id', '>', $validated['after'])->orderBy('id');
        } else {
            $query->orderByDesc('id');
        }

        $order = $this->withInvoiceDetails($query)->firstOrFail();

        return response()->json(['order' => $this->presentInvoice($order, $user)]);
    }

    /**
     * The newest invoices of a branch in the shape of [invoice], so the app can keep them on the
     * device and browse them without internet.
     */
    public function recentInvoices(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:300'],
        ]);
        $user = $this->staffUser($request);
        $query = Order::query()->where('tenant_id', $user->tenant_id)
            ->where('branch_id', $validated['branch_id'])
            ->whereIn('type', ['pos', 'wholesale', 'online'])->where('status', 'completed')
            ->tap(fn ($query) => $this->visibleOrders($query, $user))
            ->orderByDesc('id')->limit($validated['limit'] ?? 200);
        $orders = $this->withInvoiceDetails($query)->get()
            ->map(fn (Order $order): Order => $this->presentInvoice($order, $user));

        return response()->json(['orders' => $orders->values()]);
    }

    /**
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    private function withInvoiceDetails(Builder $query): Builder
    {
        return $query->with([
            'items.product',
            'party',
            'branch',
            'payments' => fn ($payments) => $payments->where('type', 'receipt')->with('party')->orderBy('id'),
        ])->withSum('payments as collected_amount', 'amount');
    }

    private function presentInvoice(Order $order, User $user): Order
    {
        $receipt = $order->payments->first();
        $order->unsetRelation('payments');
        $order->setAttribute('linked_receipt', $receipt);
        $order->setAttribute('payment_method', $receipt->payment_method ?? 'cash');
        // Only point-of-sale invoices are edited or deleted from the POS app; the rest from the sales invoice page.
        $order->setAttribute('editable_in_pos', $order->type === 'pos' && $this->mayChangeOrder($order, $user));

        return $order;
    }

    private function reverseInvoice(Order $order): void
    {
        if ($order->shift_id) {
            $shift = Shift::query()->where('tenant_id', $order->tenant_id)->where('branch_id', $order->branch_id)
                ->lockForUpdate()->find($order->shift_id);
            if (! $shift || $shift->status !== 'open') {
                throw ValidationException::withMessages(['invoice' => 'لا يمكن تعديل أو حذف فاتورة من وردية مغلقة.']);
            }
        }
        if ($order->returns()->withTrashed()->exists()) {
            throw ValidationException::withMessages(['invoice' => 'الفاتورة مرتبطة بمرتجعات؛ لا يمكن تعديلها أو حذفها.']);
        }
        $expected = $order->items()->get()->groupBy('product_id')->map(fn ($items) => (float) $items->sum('quantity'));
        $movements = DB::table('stock_movements')->where('tenant_id', $order->tenant_id)->where('source_id', $order->id)
            ->whereIn('source_type', ['order', 'sale_reversal'])->selectRaw('product_id, branch_id, SUM(quantity) as effect')
            ->groupBy('product_id', 'branch_id')->orderBy('product_id')->orderBy('branch_id')->get();
        $effects = $movements->groupBy('product_id')->map(fn ($rows) => -(float) $rows->sum('effect'));
        foreach ($expected as $productId => $quantity) {
            if (abs($quantity - $effects->get($productId, 0)) > 0.0001) {
                throw ValidationException::withMessages(['invoice' => 'سجل مخزون الفاتورة غير مكتمل؛ لا يمكن عكسها تلقائياً.']);
            }
        }
        foreach ($movements as $movement) {
            if (abs((float) $movement->effect) < 0.0001) {
                continue;
            }
            if ((float) $movement->effect > 0 || ! $expected->has($movement->product_id)) {
                throw ValidationException::withMessages(['invoice' => 'تعذر مطابقة حركات مخزون الفاتورة.']);
            }
            $stock = BranchProduct::query()->where('tenant_id', $order->tenant_id)->where('branch_id', $movement->branch_id)
                ->where('product_id', $movement->product_id)->lockForUpdate()->firstOrFail();
            StockMovementContext::forDocument($order, fn () => $stock->increment('stock_quantity', -(float) $movement->effect), 'sale_reversal');
        }
        $payments = Payment::query()->where('tenant_id', $order->tenant_id)->where('branch_id', $order->branch_id)
            ->where('order_id', $order->id)->lockForUpdate()->get();
        $collected = (float) $payments->sum('amount');
        if ($order->customer_id) {
            $customer = Party::query()->where('tenant_id', $order->tenant_id)->whereKey($order->customer_id)->lockForUpdate()->firstOrFail();
            app(PartyBalance::class)->applySale($customer, -(round(max(0, (float) $order->total - (float) $order->delivery_fee) - $collected, 2)));
        }
        foreach ($payments as $payment) {
            $payment->delete();
        }
    }

    public function deleteInvoice(Request $request, Order $order): JsonResponse
    {
        $user = $this->staffUser($request);
        abort_unless($order->tenant_id === $user->tenant_id && $order->type === 'pos' && $order->status === 'completed', 404);
        abort_unless($this->mayChangeOrder($order, $user), 403, DataScope::refusal('pos'));
        abort_if(config('branch-sync.mode') === 'edge', 422, 'الحذف متاح من النظام المركزي فقط.');
        DB::transaction(function () use ($order, $user): void {
            ApiShiftLedger::activeForWrite($user->tenant_id, $order->branch_id, $user->id);
            $locked = Order::query()->where('tenant_id', $user->tenant_id)->lockForUpdate()->findOrFail($order->id);
            $this->reverseInvoice($locked);
            $locked->delete();
        });

        return response()->json(['message' => 'تم حذف الفاتورة وإعادة مخزونها.']);
    }

    /**
     * The delivery details of a sale with a delivery fee and a delivery company, as the web POS saves
     * them; null for a sale without them (older app versions send the fee alone and keep working).
     *
     * @param  array<string, mixed>  $validated
     * @return array{name: string, phone: string, address: string, notes: string, party_id: int}|null
     */
    private function deliveryDetails(array $validated, int $tenantId, float $deliveryFee): ?array
    {
        if ($deliveryFee <= 0 || empty($validated['delivery_party_id'])) {
            return null;
        }
        $details = [
            'name' => trim((string) ($validated['delivery_customer_name'] ?? '')),
            'phone' => trim((string) ($validated['delivery_customer_phone'] ?? '')),
            'address' => trim((string) ($validated['delivery_customer_address'] ?? '')),
            'notes' => trim((string) ($validated['delivery_notes'] ?? '')),
            'party_id' => (int) $validated['delivery_party_id'],
        ];
        $missing = array_filter(['delivery_customer_name' => 'name', 'delivery_customer_phone' => 'phone', 'delivery_customer_address' => 'address'],
            fn (string $key): bool => $details[$key] === '');
        if ($missing !== []) {
            throw ValidationException::withMessages(array_map(fn (): string => 'أكمل بيانات التوصيل: الاسم والهاتف والعنوان.', $missing));
        }
        $companyExists = Party::query()->where('tenant_id', $tenantId)->where('is_active', true)
            ->whereIn('type', ['customer', 'supplier', 'both'])->whereKey($details['party_id'])->exists();
        if (! $companyExists) {
            throw ValidationException::withMessages(['delivery_party_id' => 'اختر شركة توصيل من قائمة الموردين أو الزبائن.']);
        }

        return $details;
    }

    /**
     * @param  \DateTimeInterface|null  $at  when the sale happened; an offline sale keeps the offer of that moment
     * @return array{total: float, quantity: float|null, price: float|null}
     */
    private function offerLineTotal(int $tenantId, int $branchId, int $productId, float $quantity, float $price, ?\DateTimeInterface $at = null): array
    {
        $moment = $at ?? now();
        $offer = ProductOffer::query()->where('tenant_id', $tenantId)->where('branch_id', $branchId)
            ->where('product_id', $productId)->where('is_active', true)->where('start_at', '<=', $moment)
            ->where(fn ($query) => $query->whereNull('end_at')->orWhere('end_at', '>=', $moment))->latest('start_at')->first();
        $settings = $offer ?? BranchProduct::query()->where('tenant_id', $tenantId)->where('branch_id', $branchId)
            ->where('product_id', $productId)->first();
        $offerQuantity = (float) ($settings->offer_quantity ?? 0);
        $offerPrice = $settings?->offer_price;
        if ($offerQuantity <= 0 || $offerPrice === null || (float) $offerPrice < 0 || (float) $offerPrice >= $offerQuantity * $price) {
            return ['total' => round($quantity * $price, 2), 'quantity' => null, 'price' => null];
        }
        $bundles = (int) floor($quantity / $offerQuantity);
        $remainder = round($quantity - $bundles * $offerQuantity, 6);

        return ['total' => round($bundles * (float) $offerPrice + $remainder * $price, 2), 'quantity' => $offerQuantity, 'price' => (float) $offerPrice];
    }

    /**
     * Limits invoices to the user's data scope: point-of-sale invoices follow «فواتير نقطة البيع», the
     * other sales (wholesale, online) follow «فواتير المبيعات».
     *
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    private function visibleOrders(Builder $query, User $user): Builder
    {
        if (DataScope::unrestricted($user)) {
            return $query;
        }
        $scope = app(DataScope::class);

        return $query->where(fn ($any) => $any
            ->where(fn ($pos) => $scope->apply($pos->where('orders.type', 'pos'), $user, 'pos', 'orders.branch_id', 'orders.created_by'))
            ->orWhere(fn ($sales) => $scope->apply($sales->where('orders.type', '!=', 'pos'), $user, 'sales', 'orders.branch_id', 'orders.created_by')));
    }

    private function mayChangeOrder(Order $order, User $user): bool
    {
        return app(DataScope::class)->canChange($user, $order->type === 'pos' ? 'pos' : 'sales',
            $order->branch_id ? (int) $order->branch_id : null, $order->created_by ? (int) $order->created_by : null);
    }

    public function held(Request $request): JsonResponse
    {
        $user = $this->staffUser($request);
        $tenantId = $user->tenant_id;
        $query = Order::with('items.product')->where('tenant_id', $tenantId)
            ->where('status', 'pending')->where('type', 'pos');
        if ($user->branch_id && ! $user->isTenantOwner()) {
            $query->where('branch_id', $user->branch_id);
        }
        if ($request->filled('branch_id')) {
            $query->where('branch_id', $request->integer('branch_id'));
        }

        return response()->json(['orders' => $query->latest()->get()]);
    }

    public function salesOrders(Request $request): JsonResponse
    {
        return $this->orderList($request, 'pos');
    }

    public function wholesaleOrders(Request $request): JsonResponse
    {
        return $this->orderList($request, 'wholesale');
    }

    private function orderList(Request $request, string $type): JsonResponse
    {
        $user = $this->staffUser($request);
        $orders = Order::query()->with(['items.product', 'party', 'branch'])
            ->where('tenant_id', $user->tenant_id)
            ->where('type', $type)
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')))
            ->when($request->filled('branch_id'), fn ($query) => $query->where('branch_id', $request->integer('branch_id')))
            ->tap(fn ($query) => $this->visibleOrders($query, $user))
            ->when($request->filled('from'), fn ($query) => $query->whereDate('created_at', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($query) => $query->whereDate('created_at', '<=', $request->date('to')))
            ->when($request->filled('search'), fn ($query) => $query->where(function ($inner) use ($request): void {
                $search = '%'.$request->string('search').'%';
                $inner->whereInvoiceNumber($request->string('search')->toString(), partial: true)->orWhere('customer_name', 'like', $search);
            }))
            ->latest('created_at')->paginate(min(100, max(1, $request->integer('per_page', 20))));

        return response()->json(['orders' => $orders]);
    }

    public function hold(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'held_order_id' => ['nullable', 'integer'],
            'branch_id' => ['required', 'integer'], 'customer_id' => ['nullable', 'integer'],
            'items' => ['required', 'array', 'min:1'], 'items.*.product_id' => ['required', 'integer'],
            'items.*.is_gift' => ['sometimes', 'boolean'],
            'items.*.use_offer' => ['sometimes', 'boolean'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'], 'items.*.price' => ['required', 'numeric', 'min:0'],
            'subtotal' => ['required', 'numeric', 'min:0'], 'tax_amount' => ['nullable', 'numeric', 'in:0'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'delivery_fee' => ['nullable', 'numeric', 'min:0'], 'total_amount' => ['required', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $user = $this->staffUser($request);
        $tenantId = $user->tenant_id;
        $branchId = (int) $validated['branch_id'];
        $order = DB::transaction(function () use ($validated, $user, $tenantId, $branchId) {
            $held = ! empty($validated['held_order_id'])
                ? Order::query()->where('tenant_id', $tenantId)->where('branch_id', $branchId)
                    ->where('status', 'pending')->where('type', 'pos')->lockForUpdate()
                    ->whereKey((int) $validated['held_order_id'])->firstOrFail() : null;
            $customer = null;
            if (! empty($validated['customer_id'])) {
                $customer = Party::query()->where('tenant_id', $tenantId)
                    ->whereIn('type', ['customer', 'supplier', 'both'])->where('is_active', true)
                    ->lockForUpdate()->whereKey((int) $validated['customer_id'])->firstOrFail();
            }
            $previousBalance = (float) ($customer->current_balance ?? 0);

            $subtotal = 0.0;
            $items = [];
            foreach ($validated['items'] as $item) {
                $product = Product::query()->where('tenant_id', $tenantId)->whereKey((int) $item['product_id'])->firstOrFail();
                $branchProduct = BranchProduct::query()->where('tenant_id', $tenantId)
                    ->where('branch_id', $branchId)->where('product_id', $product->id)->lockForUpdate()->firstOrFail();
                $isGift = (bool) ($item['is_gift'] ?? false);
                abort_if($isGift && ! $user->hasPermission('pos.sale.checkout'), 403);
                $price = $isGift ? 0.0 : (float) $item['price'];
                // Prices always come from the selling branch, whatever branch the customer belongs to.
                if (! $isGift && abs($price - (float) $branchProduct->retail_price) > 0.005 && ! $user->hasPermission('pos.price.edit')) {
                    throw ValidationException::withMessages(['items' => "ليس لديك صلاحية تغيير سعر {$product->name}."]);
                }
                $offer = ! $isGift && ! empty($item['use_offer'])
                    ? $this->offerLineTotal($tenantId, $branchId, $product->id, (float) $item['quantity'], $price)
                    : null;
                $lineTotal = $offer['total'] ?? round((float) $item['quantity'] * $price, 2);
                $subtotal += $lineTotal;
                $items[] = [$item, $product, $price, $isGift, $lineTotal, $offer];
            }
            $subtotal = round($subtotal, 2);
            if (abs($subtotal - (float) $validated['subtotal']) > 0.02) {
                throw ValidationException::withMessages(['subtotal' => 'مجموع الفاتورة لا يطابق تفاصيل الأصناف.']);
            }
            $tax = 0.0;
            $discount = min($subtotal, round((float) ($validated['discount'] ?? 0), 2));
            if ($discount > 0 && ! $user->hasPermission('pos.discount.use')) {
                throw ValidationException::withMessages(['discount' => 'ليس لديك صلاحية تطبيق خصم.']);
            }
            $deliveryFee = round((float) ($validated['delivery_fee'] ?? 0), 2);
            $total = round($subtotal + $tax - $discount + $deliveryFee, 2);
            if (abs($total - (float) $validated['total_amount']) > 0.02) {
                throw ValidationException::withMessages(['total_amount' => 'إجمالي الفاتورة لا يطابق تفاصيل الأصناف.']);
            }

            $order = $held ?? new Order;
            $order->fill([
                'tenant_id' => $tenantId, 'branch_id' => $branchId, 'created_by' => $user->id,
                'customer_id' => $customer?->id, 'invoice_number' => $held->invoice_number ?? 'HOLD-'.str()->uuid(),
                'type' => 'pos', 'source' => 'api', 'sale_kind' => 'retail', 'status' => 'pending', 'subtotal' => $subtotal,
                'tax_amount' => $tax, 'discount' => $discount,
                'delivery_fee' => $deliveryFee, 'total' => $total, 'paid_amount' => 0, 'payment_status' => 'unpaid', 'notes' => $validated['notes'] ?? null,
            ]);
            $order->save();
            if ($held) {
                $order->items()->delete();
            }
            foreach ($items as [$item, $product, $price, $isGift, $lineTotal, $offer]) {
                $cost = (float) $product->cost_price;
                OrderItem::create(['tenant_id' => $tenantId, 'order_id' => $order->id, 'product_id' => $product->id,
                    'is_gift' => $isGift, 'quantity' => $item['quantity'], 'unit_price' => $price, 'total_price' => $lineTotal,
                    'offer_quantity' => $offer['quantity'] ?? null, 'offer_price' => $offer['price'] ?? null,
                    'cost_price' => $cost, 'total_cost' => $cost * $item['quantity']]);
            }

            return $order->load('items.product');
        });

        return response()->json(['message' => 'تم حفظ الفاتورة المعلقة', 'order' => $order], 201);
    }

    public function deleteHeld(Request $request, Order $order): JsonResponse
    {
        $user = $this->staffUser($request);
        abort_unless($order->status === 'pending' && $order->type === 'pos' && $order->tenant_id === $user->tenant_id, 404);
        abort_unless(! $user->branch_id || $user->isTenantOwner() || $order->branch_id === $user->branch_id, 404);
        $order->delete();

        return response()->json(['message' => 'تم حذف الفاتورة المعلقة']);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->staffUser($request);
        $tenantId = $user->tenant_id;

        $branchId = $request->integer('branch_id') ?: $user->branch_id;
        $sellingBranchId = $branchId;
        if ($request->filled('customer_id')) {
            // The customer must exist, but prices stay those of the selling branch.
            Party::query()->where('tenant_id', $tenantId)
                ->whereIn('type', ['customer', 'supplier', 'both'])->findOrFail($request->integer('customer_id'));
        }
        abort_unless(! $branchId || Branch::query()->where('tenant_id', $tenantId)->whereKey($branchId)->exists(), 404);
        $categories = Category::where('tenant_id', $tenantId)
            ->with(['products' => function ($query) use ($tenantId, $branchId) {
                $query->where('tenant_id', $tenantId)
                    ->when($branchId, fn ($productQuery) => $productQuery->whereHas('branches', fn ($branchQuery) => $branchQuery->whereKey($branchId)))
                    ->with(['barcodes', 'branches' => fn ($branchQuery) => $branchId ? $branchQuery->whereKey($branchId) : $branchQuery]);
            }])->get()
            ->toArray();

        $uncategorizedProducts = Product::where('tenant_id', $tenantId)
            ->whereNull('category_id')
            ->when($branchId, fn ($query) => $query->whereHas('branches', fn ($branchQuery) => $branchQuery->whereKey($branchId)))
            ->with(['barcodes', 'branches' => fn ($branchQuery) => $branchId ? $branchQuery->whereKey($branchId) : $branchQuery])
            ->get();

        if ($uncategorizedProducts->isNotEmpty()) {
            $categories[] = [
                'id' => 0,
                'name' => 'بدون تصنيف',
                'products' => $uncategorizedProducts->toArray(),
            ];
        }

        $productIds = collect($categories)->pluck('products')->flatten(1)->pluck('id');
        $stock = BranchProduct::query()->where('tenant_id', $tenantId)->where('branch_id', $sellingBranchId)
            ->whereIn('product_id', $productIds)->get()->keyBy('product_id');
        $sharedStock = TenantSetting::getBool($tenantId, 'unified_stock', false)
            ? BranchProduct::query()->where('tenant_id', $tenantId)->whereIn('product_id', $productIds)
                ->selectRaw('product_id, SUM(stock_quantity) AS quantity')->groupBy('product_id')->pluck('quantity', 'product_id')
            : collect();
        $offers = ProductOffer::query()->where('tenant_id', $tenantId)->where('branch_id', $sellingBranchId)
            ->whereIn('product_id', $productIds)->where('is_active', true)->where('start_at', '<=', now())
            ->where(fn ($query) => $query->whereNull('end_at')->orWhere('end_at', '>=', now()))->latest('start_at')->get()->unique('product_id')->keyBy('product_id');
        foreach ($categories as &$category) {
            foreach ($category['products'] as &$product) {
                $product['pricing_branch_id'] = $branchId;
                $settings = $offers->get($product['id']) ?? $stock->get($product['id']);
                $product['offer_quantity'] = $settings?->offer_quantity;
                $product['offer_price'] = $settings?->offer_price;
                $product['stock_quantity'] = $stock->get($product['id'])?->stock_quantity;
                $product['shared_stock_quantity'] = $sharedStock->has($product['id']) ? (float) $sharedStock->get($product['id']) : null;
            }
            unset($product);
        }
        unset($category);

        return response()->json([
            'categories' => $categories,
            'offline_contract_version' => 1,
            'pos_line_contract_version' => 2,
            'can_sell_below_cost' => $user->hasPermission('pos.sell_below_cost'),
        ]);
    }

    public function wholesaleProducts(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
        ]);
        $user = $this->staffUser($request);
        $tenantId = $user->tenant_id;
        $branchId = (int) $validated['branch_id'];
        abort_unless(Branch::query()->where('tenant_id', $tenantId)->whereKey($branchId)->exists(), 404);
        $products = Product::query()
            ->where('tenant_id', $tenantId)
            ->with([
                'category',
                'barcodes',
                'branchProducts' => fn ($query) => $query->where('branch_id', $branchId),
            ])
            ->whereHas('branchProducts', fn ($query) => $query->where('branch_id', $branchId))
            ->get()
            ->map(function (Product $product) use ($branchId): array {
                $branchProduct = $product->branchProducts->firstWhere('branch_id', $branchId);

                return [
                    'id' => $product->id,
                    'name' => $product->name,
                    'barcode' => $product->barcodes->first()?->barcode,
                    'barcodes' => $product->barcodes->pluck('barcode')->all(),
                    'category_id' => $product->category_id,
                    'category_name' => $product->category->name ?? 'بدون تصنيف',
                    'price' => (float) (($branchProduct->wholesale_price ?? 0) > 0 ? $branchProduct->wholesale_price : ($branchProduct->retail_price ?? 0)),
                    'wholesale_price' => (float) ($branchProduct->wholesale_price ?? 0),
                    'retail_price' => (float) ($branchProduct->retail_price ?? 0),
                    'min_wholesale_quantity' => (float) ($branchProduct->min_wholesale_quantity ?? 1),
                    'stock_quantity' => (float) ($branchProduct->stock_quantity ?? 0),
                ];
            })->values();

        return response()->json(['products' => $products]);
    }

    public function storeWholesaleOrder(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'customer_id' => ['nullable', 'integer', 'exists:parties,id'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'discount_type' => ['nullable', 'in:fixed,percentage'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'discount_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'paid_amount' => ['required', 'numeric', 'min:0', 'max:999999999', 'decimal:0,2'],
            'payment_method' => ['required', 'in:cash,card,bank_transfer,cheque'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $user = $this->staffUser($request);
        $tenantId = (int) ($user->tenant_id);
        $branchId = (int) $validated['branch_id'];
        abort_unless(Branch::query()->where('tenant_id', $tenantId)->whereKey($branchId)->exists(), 404);
        $allowNegativeStock = TenantSetting::getBool($tenantId, 'allow_negative_stock', false);
        $unifiedStock = TenantSetting::getBool($tenantId, 'unified_stock', false);

        $order = DB::transaction(function () use ($validated, $user, $tenantId, $branchId, $allowNegativeStock, $unifiedStock): Order {
            $shift = ApiShiftLedger::activeForWrite($tenantId, $branchId, $user->id);
            $customer = null;
            if (! empty($validated['customer_id'])) {
                $customer = Party::query()->where('tenant_id', $tenantId)
                    ->whereIn('type', ['customer', 'supplier', 'both'])->where('is_active', true)
                    ->lockForUpdate()->whereKey((int) $validated['customer_id'])->firstOrFail();
            }

            $items = [];
            $subtotal = 0.0;
            $totalCost = 0.0;
            foreach ($validated['items'] as $item) {
                $product = Product::query()->where('tenant_id', $tenantId)->whereKey((int) $item['product_id'])->firstOrFail();
                $stockRows = BranchProduct::query()->where('tenant_id', $tenantId)
                    ->where('product_id', $product->id)
                    ->when(! $unifiedStock, fn ($query) => $query->where('branch_id', $branchId))
                    ->lockForUpdate()->get();
                $branchProduct = $stockRows->firstWhere('branch_id', $branchId);
                if (! $branchProduct) {
                    throw ValidationException::withMessages(['items' => "المنتج {$product->name} غير مرتبط بالفرع."]);
                }
                $quantity = (float) $item['quantity'];
                $minimum = (float) ($branchProduct->min_wholesale_quantity ?: 1);
                if ($quantity < $minimum) {
                    throw ValidationException::withMessages(['items' => "الحد الأدنى للبيع بالجملة من {$product->name} هو {$minimum}."]);
                }
                $available = (float) $stockRows->sum('stock_quantity');
                if (! $allowNegativeStock && $quantity > $available) {
                    throw ValidationException::withMessages(['items' => "الكمية المتوفرة من {$product->name} هي {$available}."]);
                }
                $price = (float) ($branchProduct->wholesale_price > 0 ? $branchProduct->wholesale_price : $branchProduct->retail_price);
                $cost = (float) $product->cost_price;
                $lineTotal = round($price * $quantity, 2);
                $subtotal += $lineTotal;
                $totalCost += $cost * $quantity;
                $items[] = compact('product', 'quantity', 'price', 'cost', 'lineTotal', 'stockRows');
            }

            $discountType = $validated['discount_type'] ?? 'fixed';
            $discountRate = $discountType === 'percentage' ? (float) ($validated['discount_rate'] ?? 0) : 0.0;
            $discount = $discountType === 'percentage'
                ? round($subtotal * $discountRate / 100, 2)
                : min($subtotal, (float) ($validated['discount_amount'] ?? 0));
            $total = max(0, round($subtotal - $discount, 2));
            $received = round((float) $validated['paid_amount'], 2);
            $paid = min($total, $received);
            if ($received > $total + 0.005 && ! $customer) {
                throw ValidationException::withMessages(['customer_id' => 'اختر زبوناً لحفظ الدفعة الزائدة كرَصيد له.']);
            }
            if ($paid < $total && ! $customer) {
                throw ValidationException::withMessages(['customer_id' => 'اختر زبوناً لتسجيل المبلغ المتبقي على الحساب.']);
            }
            $previousBalance = (float) ($customer->current_balance ?? 0);
            $order = Order::create([
                'tenant_id' => $tenantId, 'branch_id' => $branchId, 'created_by' => $user->id, 'shift_id' => $shift?->id,
                'customer_id' => $customer?->id, 'customer_name' => $customer->name ?? 'زبون نقدي',
                'customer_phone' => $customer?->phone,
                'invoice_number' => SalesInvoiceNumber::next((int) $tenantId, (int) $branchId),
                'type' => 'wholesale', 'source' => 'api', 'sale_kind' => 'wholesale', 'status' => 'completed', 'subtotal' => round($subtotal, 2),
                'discount_type' => $discountType, 'discount_rate' => $discountRate, 'discount' => $discount,
                'total' => $total, 'total_cost' => round($totalCost, 2),
                'total_profit' => round($total - $totalCost, 2), 'paid_amount' => $paid,
                'payment_status' => $paid >= $total ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid'),
                'notes' => $validated['notes'] ?? null,
            ]);

            foreach ($items as $item) {
                OrderItem::create([
                    'tenant_id' => $tenantId, 'order_id' => $order->id, 'product_id' => $item['product']->id,
                    'quantity' => $item['quantity'], 'unit_price' => $item['price'],
                    'total_price' => $item['lineTotal'], 'cost_price' => $item['cost'],
                    'total_cost' => $item['cost'] * $item['quantity'], 'discount' => 0,
                ]);
                $remaining = $item['quantity'];
                $stockRows = $item['stockRows']->sortByDesc(fn ($row) => (int) $row->branch_id === $branchId)->values();
                foreach ($stockRows as $stockRow) {
                    if ($remaining <= 0) {
                        break;
                    }
                    $take = min(max(0, (float) $stockRow->stock_quantity), $remaining);
                    if ($take > 0) {
                        StockMovementContext::forDocument($order, fn () => $stockRow->decrement('stock_quantity', $take));
                        $remaining -= $take;
                    }
                }
                if ($remaining > 0 && $allowNegativeStock) {
                    StockMovementContext::forDocument($order, fn () => ($stockRows->firstWhere('branch_id', $branchId) ?? $stockRows->first())->decrement('stock_quantity', $remaining));
                }
            }

            if ($received > 0) {
                Payment::create([
                    'tenant_id' => $tenantId, 'branch_id' => $branchId, 'created_by' => $user->id, 'shift_id' => $shift?->id,
                    'type' => 'receipt', 'voucher_number' => DocumentNumber::voucher((int) $tenantId, 'receipt'),
                    'party_id' => $customer?->id, 'amount' => $received, 'payment_method' => $validated['payment_method'],
                    'order_id' => $order->id, 'notes' => 'دفعة على فاتورة الجملة '.$order->invoice_number,
                    'payment_date' => now(),
                ]);
            }
            if ($customer) {
                app(PartyBalance::class)->applySale($customer, round($total - $received, 2));
            }

            return $order->load('items.product', 'party')
                ->setAttribute('payment_method', $validated['payment_method'])
                ->setAttribute('collected_amount', $received)
                ->setAttribute('previous_balance', $previousBalance)
                ->setAttribute('current_balance', $customer?->fresh()->current_balance ?? 0);
        });

        return response()->json(['message' => 'تم حفظ فاتورة الجملة', 'order' => $order], 201);
    }

    public function storeOrder(Request $request): JsonResponse
    {
        // The cashier app sends a return-mode invoice here with negative quantities, as the web POS cart does.
        if ($request->boolean('is_return')) {
            return $this->storeCashReturn($request);
        }
        $validated = $request->validate([
            'offline_shift_id' => ['nullable', 'integer', 'min:1'],
            'held_order_id' => ['nullable', 'integer'],
            'invoice_id' => ['nullable', 'integer', 'prohibits:held_order_id,offline_shift_id'],
            // A deleted POS invoice sold again under its own number.
            'restore_order_id' => ['nullable', 'integer', 'prohibits:invoice_id,held_order_id,offline_sold_at'],
            'branch_id' => ['required', 'integer'],
            'customer_id' => ['nullable', 'integer'],
            // The name printed on the invoice («اسم المستلم على الفاتورة»); empty uses the customer's name.
            'customer_name' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.is_gift' => ['sometimes', 'boolean'],
            'items.*.use_offer' => ['sometimes', 'boolean'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'items.*.price' => ['nullable', 'numeric', 'min:0'],
            'subtotal' => ['nullable', 'numeric', 'min:0'],
            'tax_amount' => ['nullable', 'numeric', 'in:0'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'delivery_fee' => ['nullable', 'numeric', 'min:0'],
            'total_amount' => ['nullable', 'numeric', 'min:0'],
            'paid_amount' => ['sometimes', 'numeric', 'min:0', 'max:999999999', 'decimal:0,2'],
            'payment_method' => ['nullable', 'in:cash,card,bank_transfer,cheque'],
            'notes' => ['nullable', 'string', 'max:500'],
            // A delivery sale, as on the web POS: the recipient printed on the invoice and the
            // delivery company (a customer or supplier account) that collects the delivery fee.
            'delivery_customer_name' => ['nullable', 'string', 'max:255'],
            'delivery_customer_phone' => ['nullable', 'string', 'max:40'],
            'delivery_customer_address' => ['nullable', 'string', 'max:2000'],
            'delivery_notes' => ['nullable', 'string', 'max:2000'],
            'delivery_party_id' => ['nullable', 'integer'],
        ] + OfflineSale::rules());

        $user = $this->staffUser($request);
        $tenantId = $user->tenant_id;
        $branchId = (int) $validated['branch_id'];
        $soldAt = OfflineSale::soldAt($validated);
        // A sale made offline already left the shelf, so it is never refused for stock.
        $allowNegativeStock = $soldAt !== null || TenantSetting::getBool($tenantId, 'allow_negative_stock', false);
        $unifiedStock = TenantSetting::getBool($tenantId, 'unified_stock', false);

        $order = DB::transaction(function () use ($validated, $user, $tenantId, $branchId, $allowNegativeStock, $unifiedStock, $soldAt): Order {
            $shift = OfflineSale::shift($validated, (int) $tenantId, $branchId, (int) $user->id, ApiShiftLedger::activeForWrite($tenantId, $branchId, $user->id));
            $editing = null;
            $previousReceipt = null;
            if (! empty($validated['invoice_id'])) {
                abort_unless($user->hasPermission('sales_invoices.edit'), 403);
                abort_if(config('branch-sync.mode') === 'edge', 422, 'التعديل متاح من النظام المركزي فقط.');
                $editing = Order::query()->where('tenant_id', $tenantId)->where('branch_id', $branchId)
                    ->where('type', 'pos')->where('status', 'completed')->whereKey($validated['invoice_id'])->lockForUpdate()->firstOrFail();
                abort_unless($this->mayChangeOrder($editing, $user), 403, DataScope::refusal('pos'));
                $previousReceipt = Payment::query()->where('tenant_id', $tenantId)->where('order_id', $editing->id)
                    ->where('type', 'receipt')->lockForUpdate()->first(['payment_date', 'notes']);
                $this->reverseInvoice($editing);
            }
            $held = ! empty($validated['held_order_id'])
                ? Order::query()->where('tenant_id', $tenantId)->where('branch_id', $branchId)
                    ->where('status', 'pending')->where('type', 'pos')->lockForUpdate()
                    ->whereKey((int) $validated['held_order_id'])->firstOrFail() : null;
            $customer = null;
            if (! empty($validated['customer_id'])) {
                $customer = Party::query()->where('tenant_id', $tenantId)
                    ->whereIn('type', ['customer', 'supplier', 'both'])->where('is_active', true)
                    ->lockForUpdate()->whereKey((int) $validated['customer_id'])->firstOrFail();
            }
            $previousBalance = (float) ($customer->current_balance ?? 0);

            $lines = [];
            $subtotal = 0.0;
            $totalCost = 0.0;
            $reservedQuantities = [];
            $productIds = array_values(array_unique(array_column($validated['items'], 'product_id')));
            $products = Product::query()->where('tenant_id', $tenantId)->whereIn('id', $productIds)->get()->keyBy('id');
            $stockByProduct = BranchProduct::query()->where('tenant_id', $tenantId)
                ->whereIn('product_id', $productIds)
                ->when(! $unifiedStock, fn ($query) => $query->where('branch_id', $branchId))
                ->orderBy('product_id')->orderBy('branch_id')->lockForUpdate()->get()->groupBy('product_id');
            foreach ($validated['items'] as $item) {
                $product = $products->get((int) $item['product_id']);
                if (! $product) {
                    throw (new ModelNotFoundException)->setModel(Product::class, [$item['product_id']]);
                }
                $stockRows = $stockByProduct->get($product->id, collect());
                $branchProduct = $stockRows->firstWhere('branch_id', $branchId);
                if (! $branchProduct) {
                    throw ValidationException::withMessages(['items' => "المنتج {$product->name} غير مرتبط بالفرع."]);
                }

                $quantity = (float) $item['quantity'];
                $reservedQuantities[$product->id] = ($reservedQuantities[$product->id] ?? 0) + $quantity;
                $available = (float) $stockRows->sum('stock_quantity') - ($reservedQuantities[$product->id] - $quantity);
                if (! $allowNegativeStock && $quantity > $available) {
                    throw ValidationException::withMessages(['items' => "الكمية المتوفرة من {$product->name} هي {$available}."]);
                }

                // Prices always come from the selling branch, whatever branch the customer belongs to.
                $standardPrice = (float) $branchProduct->retail_price;
                $isGift = (bool) ($item['is_gift'] ?? false);
                $price = $isGift ? 0.0 : (float) ($item['price'] ?? $standardPrice);
                // A sale made offline already happened at the price, cost and offer of that moment;
                // the ones in place when it syncs can differ, so they never refuse it (as with stock).
                if ($soldAt === null && ! $isGift && abs($price - $standardPrice) > 0.005 && ! $user->hasPermission('pos.price.edit')) {
                    throw ValidationException::withMessages(['items' => "ليس لديك صلاحية تغيير سعر {$product->name}."]);
                }

                $offer = ! $isGift && ! empty($item['use_offer'])
                    ? $this->offerLineTotal($tenantId, $branchId, $product->id, $quantity, $price, $soldAt)
                    : null;
                $lineTotal = $offer['total'] ?? round($quantity * $price, 2);
                $subtotal += $lineTotal;
                $cost = (float) $product->cost_price;
                if ($soldAt === null && ! $isGift && $price < $cost && ! $user->hasPermission('pos.sell_below_cost')) {
                    throw ValidationException::withMessages(['items' => 'لا تملك صلاحية البيع بأقل من التكلفة.']);
                }
                $totalCost += $cost * $quantity;
                $lines[] = compact('product', 'quantity', 'price', 'lineTotal', 'cost', 'stockRows', 'isGift', 'offer');
            }

            $subtotal = round($subtotal, 2);
            $tax = round((float) ($validated['tax_amount'] ?? 0), 2);
            $discount = round((float) ($validated['discount'] ?? 0), 2);
            if ($soldAt === null && $discount > 0 && ! $user->hasPermission('pos.discount.use')) {
                throw ValidationException::withMessages(['discount' => 'ليس لديك صلاحية تطبيق خصم.']);
            }
            if ($discount > $subtotal) {
                throw ValidationException::withMessages(['discount' => 'قيمة الخصم تتجاوز قيمة الأصناف.']);
            }
            $deliveryFee = round((float) ($validated['delivery_fee'] ?? 0), 2);
            $total = round($subtotal + $tax - $discount + $deliveryFee, 2);

            foreach (['subtotal' => $subtotal, 'total_amount' => $total] as $field => $computed) {
                if (isset($validated[$field]) && abs((float) $validated[$field] - $computed) > 0.02) {
                    throw ValidationException::withMessages([$field => 'إجمالي الفاتورة لا يطابق تفاصيل الأصناف.']);
                }
            }

            $paymentMethod = $validated['payment_method'] ?? 'cash';
            $received = round((float) ($validated['paid_amount'] ?? $total), 2);
            $paid = min($total, $received);
            if ($received > $total + 0.005 && ! $customer) {
                throw ValidationException::withMessages(['customer_id' => 'اختر زبوناً لحفظ الدفعة الزائدة كرَصيد له.']);
            }
            if ($paid < $total && ! $customer) {
                throw ValidationException::withMessages(['customer_id' => 'اختر زبوناً لتسجيل المبلغ المتبقي على الحساب.']);
            }

            $delivery = $this->deliveryDetails($validated, (int) $tenantId, $deliveryFee);
            $notes = trim((string) ($validated['notes'] ?? ''));
            if ($delivery && $delivery['notes'] !== '') {
                $notes = trim($notes.($notes !== '' ? "\n\n" : '').'ملاحظة التوصيل: '.$delivery['notes']);
            }

            $restoredNumber = null;
            if (! empty($validated['restore_order_id'])) {
                $bin = app(DeletedInvoiceBin::class);
                $deleted = $bin->trashedOrder($user, (int) $tenantId, (int) $validated['restore_order_id'], 'pos')
                    ?? throw ValidationException::withMessages(['restore_order_id' => 'الفاتورة المحذوفة استُرجعت من قبل أو لم تعد في سلة المحذوفات.']);
                $restoredNumber = (string) $deleted->invoice_number;
                $bin->forgetRestored('pos', (int) $tenantId, (int) $deleted->id);
            }

            $order = $editing ?? $held ?? new Order;
            $order->fill([
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'shift_id' => $shift?->id,
                'created_by' => $user->id,
                'customer_id' => $customer?->id,
                'customer_name' => $delivery['name'] ?? (trim((string) ($validated['customer_name'] ?? '')) ?: $customer?->name),
                'customer_phone' => $delivery['phone'] ?? $customer?->phone,
                'customer_address' => $delivery['address'] ?? $customer?->address,
                'delivery_party_id' => $delivery['party_id'] ?? null,
                'invoice_number' => $editing->invoice_number ?? $restoredNumber ?? SalesInvoiceNumber::next((int) $tenantId, (int) $branchId),
                'type' => 'pos', 'source' => 'api', 'sale_kind' => 'retail',
                'status' => 'completed',
                'subtotal' => $subtotal,
                'tax_amount' => $tax,
                'discount' => $discount,
                'delivery_fee' => $deliveryFee, 'total' => $total,
                'paid_amount' => $paid,
                'payment_method' => in_array($paymentMethod, ['cash', 'card', 'bank_transfer', 'cheque'], true) ? $paymentMethod : 'cash',
                'payment_status' => $paid >= $total ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid'),
                'total_cost' => round($totalCost, 2),
                'total_profit' => round($total - $deliveryFee - $totalCost, 2),
                'notes' => $notes !== '' ? $notes : null,
            ]);
            if ($soldAt) {
                $order->created_at = $soldAt;
            } elseif ($held && ! $editing) {
                // A held invoice becomes a sale now: it is dated the day it was sold, not the day it was held.
                $order->created_at = now();
            }
            $order->save();
            if ($held || $editing) {
                $order->items()->delete();
            }

            foreach ($lines as $line) {
                OrderItem::create([
                    'tenant_id' => $tenantId,
                    'order_id' => $order->id,
                    'product_id' => $line['product']->id,
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['price'],
                    'is_gift' => $line['isGift'],
                    'offer_quantity' => $line['offer']['quantity'] ?? null, 'offer_price' => $line['offer']['price'] ?? null,
                    'total_price' => $line['lineTotal'],
                    'cost_price' => $line['cost'],
                    'total_cost' => $line['cost'] * $line['quantity'],
                ]);

                $remaining = $line['quantity'];
                $stockRows = $line['stockRows']->sortByDesc(fn ($row) => (int) $row->branch_id === $branchId)->values();
                foreach ($stockRows as $stockRow) {
                    if ($remaining <= 0) {
                        break;
                    }
                    $take = min(max(0, (float) $stockRow->stock_quantity), $remaining);
                    if ($take > 0) {
                        StockMovementContext::forDocument($order, fn () => $stockRow->decrement('stock_quantity', $take));
                        $remaining -= $take;
                    }
                }
                if ($remaining > 0 && $allowNegativeStock) {
                    StockMovementContext::forDocument($order, fn () => ($stockRows->firstWhere('branch_id', $branchId) ?? $stockRows->first())->decrement('stock_quantity', $remaining));
                }
            }

            // As on the web POS, the delivery company collects the delivery fee, so it never
            // enters the cashier's shift as part of the customer's receipt.
            $receiptAmount = $delivery ? round(max(0, $received - $deliveryFee), 2) : $received;
            if ($receiptAmount > 0 && $customer) {
                Payment::create([
                    'tenant_id' => $tenantId,
                    'branch_id' => $branchId,
                    'shift_id' => $shift?->id,
                    'created_by' => $user->id,
                    'type' => 'receipt',
                    'voucher_number' => DocumentNumber::voucher((int) $tenantId, 'receipt'),
                    'party_id' => $customer->id,
                    'amount' => $receiptAmount,
                    'payment_method' => in_array($paymentMethod, ['cash', 'card', 'bank_transfer', 'cheque']) ? $paymentMethod : 'cash',
                    'payment_date' => $previousReceipt->payment_date ?? $soldAt ?? now(),
                    'order_id' => $order->id,
                    'notes' => $previousReceipt?->notes,
                ]);
            }

            if ($customer) {
                // The customer owes the goods only; the delivery fee is a note on the invoice.
                app(PartyBalance::class)->applySale($customer, round(max(0, $total - $deliveryFee) - $receiptAmount, 2));
            }

            return $order->load(['items.product', 'branch', 'party'])
                ->setAttribute('collected_amount', $received)
                ->setAttribute('previous_balance', $previousBalance)
                ->setAttribute('current_balance', $customer?->fresh()->current_balance);
        });

        return response()->json([
            'message' => 'Order created successfully',
            'order' => $order,
        ], 201);
    }

    /**
     * A cash return from the POS cart, saved like the web POS «مرتجع» (saveCashReturn): a `return`
     * invoice with negative lines, resellable items back in stock, the cash paid out as a refund
     * voucher, and for a chosen customer the part not paid out credited to their account.
     */
    private function storeCashReturn(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'offline_shift_id' => ['nullable', 'integer', 'min:1'],
            'branch_id' => ['required', 'integer'],
            'customer_id' => ['nullable', 'integer'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'min:-999999', 'max:-0.01'],
            'items.*.price' => ['required', 'numeric', 'min:0.01', 'max:999999'],
            'items.*.condition' => ['sometimes', 'in:resellable,damaged'],
            'paid_amount' => ['sometimes', 'numeric', 'min:0', 'max:999999999', 'decimal:0,2'],
            'payment_method' => ['nullable', 'in:cash,card,bank_transfer,cheque'],
            'reason' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:500'],
        ] + OfflineSale::rules());

        $user = $this->staffUser($request);
        abort_unless($user->hasPermission('returns.create'), 403, 'لا تملك صلاحية تسجيل المرتجعات.');
        $tenantId = (int) $user->tenant_id;
        $branchId = (int) $validated['branch_id'];
        abort_unless(Branch::query()->where('tenant_id', $tenantId)->whereKey($branchId)->exists(), 404);
        $soldAt = OfflineSale::soldAt($validated);
        $reason = trim((string) ($validated['reason'] ?? '')) ?: trim((string) ($validated['notes'] ?? '')) ?: 'مرتجع نقدي من تطبيق نقطة البيع';
        $method = $validated['payment_method'] ?? 'cash';

        $order = DB::transaction(function () use ($validated, $user, $tenantId, $branchId, $soldAt, $reason, $method): Order {
            $shift = OfflineSale::shift($validated, $tenantId, $branchId, (int) $user->id, ApiShiftLedger::activeForWrite($tenantId, $branchId, $user->id));
            if (! $shift) {
                throw ValidationException::withMessages(['shift' => 'افتح شيفت قبل تسجيل المرتجع النقدي.']);
            }
            $customer = empty($validated['customer_id']) ? null : Party::query()->where('tenant_id', $tenantId)
                ->whereIn('type', ['customer', 'supplier', 'both'])->lockForUpdate()->find((int) $validated['customer_id']);
            if (! empty($validated['customer_id']) && ! $customer) {
                throw ValidationException::withMessages(['customer_id' => 'الزبون المحدد للمرتجع غير صالح.']);
            }

            $lines = [];
            $stockChanges = [];
            $total = 0.0;
            $totalCost = 0.0;
            foreach ($validated['items'] as $item) {
                $product = Product::query()->where('tenant_id', $tenantId)->findOrFail((int) $item['product_id']);
                $linked = BranchProduct::query()->where('tenant_id', $tenantId)->where('branch_id', $branchId)
                    ->where('product_id', $product->id)->exists();
                if (! $linked) {
                    throw ValidationException::withMessages(['items' => "المنتج {$product->name} غير مرتبط بالفرع."]);
                }
                $quantity = round(abs((float) $item['quantity']), 2);
                $price = round((float) $item['price'], 2);
                $lineTotal = round($quantity * $price, 2);
                $restock = ($item['condition'] ?? 'resellable') !== 'damaged';
                $cost = (float) $product->cost_price;
                $lineCost = $restock ? round($cost * $quantity, 2) : 0.0;
                $total += $lineTotal;
                $totalCost += $lineCost;
                $lines[] = ['tenant_id' => $tenantId, 'product_id' => $product->id, 'quantity' => -$quantity,
                    'unit_price' => $price, 'total_price' => -$lineTotal, 'cost_price' => $cost, 'total_cost' => -$lineCost,
                    'discount' => 0, 'returned_to_stock' => $restock];
                if ($restock) {
                    $stockChanges[$product->id] = ($stockChanges[$product->id] ?? 0) + $quantity;
                }
            }
            $total = round($total, 2);
            // Without a customer the whole amount is handed back; with one, the rest goes to their account.
            $refund = $customer ? round(min($total, (float) ($validated['paid_amount'] ?? $total)), 2) : $total;
            $credit = round($total - $refund, 2);

            $order = new Order;
            $order->fill([
                'tenant_id' => $tenantId, 'branch_id' => $branchId, 'shift_id' => $shift->id,
                'created_by' => $user->id, 'customer_id' => $customer?->id, 'customer_name' => $customer->name ?? 'زبون نقدي',
                'customer_phone' => $customer?->phone,
                'invoice_number' => SalesInvoiceNumber::nextCashReturn((int) $tenantId, (int) $branchId), 'invoice_date' => ($soldAt ?? now())->toDateString(),
                // «pos» like the web cash return, so the point-of-sale reports count it.
                'type' => 'return', 'source' => 'pos', 'sale_kind' => 'retail', 'status' => 'completed',
                'subtotal' => -$total, 'total' => -$total, 'tax_amount' => 0,
                'discount' => 0, 'discount_type' => 'fixed', 'discount_rate' => 0, 'delivery_fee' => 0,
                'total_cost' => -$totalCost, 'total_profit' => round(-$total + $totalCost, 2),
                'paid_amount' => -$refund, 'payment_method' => $method,
                'payment_status' => $refund >= $total - 0.004 ? 'paid' : ($refund > 0 ? 'partial' : 'unpaid'),
                'notes' => $reason,
            ]);
            if ($soldAt) {
                $order->created_at = $soldAt;
            }
            $order->save();
            $order->items()->createMany($lines);
            foreach ($stockChanges as $productId => $change) {
                $stock = BranchProduct::query()->where('tenant_id', $tenantId)->where('branch_id', $branchId)
                    ->where('product_id', $productId)->lockForUpdate()->firstOrFail();
                StockMovementContext::forDocument($order, fn () => $stock->increment('stock_quantity', $change));
            }
            if ($refund > 0.004) {
                Payment::create([
                    'tenant_id' => $tenantId, 'branch_id' => $branchId, 'shift_id' => $shift->id,
                    'created_by' => $user->id, 'type' => 'payment', 'voucher_number' => DocumentNumber::voucher((int) $tenantId, 'payment'),
                    'party_id' => $customer?->id, 'amount' => $refund, 'payment_method' => $method,
                    'payment_date' => $soldAt ?? now(), 'order_id' => $order->id, 'notes' => $reason,
                ]);
            }
            if ($customer && $credit > 0.004) {
                app(PartyBalance::class)->applySale($customer, -$credit);
            }

            return $order->load(['items.product', 'branch', 'party'])
                ->setAttribute('collected_amount', $refund)
                ->setAttribute('current_balance', $customer?->fresh()->current_balance);
        });

        return response()->json(['message' => 'تم حفظ المرتجع', 'order' => $order], 201);
    }
}
