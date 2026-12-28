<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\CustomerOrder;
use App\Models\Party;
use App\Services\CustomerOrderBook;
use App\Services\DataScope;
use App\Services\OnlineShop;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * «طلبية جديدة»: what a customer asked for on a visit, saved without touching stock or the customer's
 * balance. Lines may be out of stock; the order then waits («بانتظار البضاعة») until the goods arrive.
 */
new class extends Component
{
    public ?int $orderId = null;

    public ?string $reference = null;

    public ?int $branchId = null;

    public ?int $customerId = null;

    public string $customerSearch = '';

    public ?string $visitDate = null;

    public string $notes = '';

    public string $productSearch = '';

    /** @var list<array{product_id: int, name: string, product_number: ?string, quantity: float|string, price: float|string}> */
    public array $lines = [];

    public ?string $errorMessage = null;

    public function mount(?int $order = null): void
    {
        $this->authorize('sales_invoices.create');
        $this->branchId = $this->defaultBranch();
        if ($order === null) {
            return;
        }
        $found = app(DataScope::class)->apply(CustomerOrder::query()->where('tenant_id', $this->tenantId()), auth()->user(), 'sales')
            ->where('source', 'staff')->whereNull('order_id')->whereIn('status', CustomerOrder::OPEN)->with('items.product:id,name,product_number')->find($order);
        abort_unless($found, 404, 'لا يمكن تعديل هذه الطلبية؛ ربما تمت فوترتها أو إلغاؤها.');
        $this->orderId = $found->id;
        $this->reference = $found->reference;
        $this->branchId = (int) $found->branch_id;
        $this->customerId = $found->party_id ? (int) $found->party_id : null;
        $this->visitDate = $found->visit_date?->toDateString();
        $this->notes = (string) $found->notes;
        $this->lines = $found->items->map(fn ($item): array => [
            'product_id' => (int) $item->product_id,
            'name' => (string) ($item->product?->name ?? $item->product_name),
            'product_number' => $item->product?->product_number,
            'quantity' => (float) $item->quantity,
            'price' => (float) $item->unit_price,
        ])->values()->all();
    }

    private function tenantId(): int
    {
        return (int) (session('active_tenant_id') ?: auth()->user()->tenant_id);
    }

    private function defaultBranch(): ?int
    {
        $branchId = auth()->user()->activeBranchId();
        if ($branchId && Branch::query()->where('tenant_id', $this->tenantId())->whereKey($branchId)->exists()) {
            return $branchId;
        }

        return Branch::query()->where('tenant_id', $this->tenantId())->orderBy('id')->value('id');
    }

    public function pickCustomer(int $id): void
    {
        $this->customerId = Party::query()->where('tenant_id', $this->tenantId())->whereIn('type', ['customer', 'both'])
            ->where('is_active', true)->whereKey($id)->value('id');
        $this->customerSearch = '';
    }

    public function clearCustomer(): void
    {
        $this->customerId = null;
    }

    /** Adds the product, or one more of it when it is already on the order. */
    public function addProduct(int $productId): void
    {
        $this->productSearch = '';
        foreach ($this->lines as $index => $line) {
            if ((int) $line['product_id'] === $productId) {
                $this->lines[$index]['quantity'] = (float) $line['quantity'] + 1;

                return;
            }
        }
        $stock = BranchProduct::withoutGlobalScopes()->where('tenant_id', $this->tenantId())->where('branch_id', $this->branchId)
            ->where('product_id', $productId)->with('product:id,name,product_number')->first();
        if (! $stock) {
            $this->errorMessage = 'الصنف غير موجود في هذا الفرع.';

            return;
        }
        $this->lines[] = [
            'product_id' => $productId,
            'name' => (string) $stock->product?->name,
            'product_number' => $stock->product?->product_number,
            'quantity' => 1,
            'price' => OnlineShop::price($stock, 'wholesale'),
        ];
    }

    /** Enter in the search box adds the first match. */
    public function addFirst(): void
    {
        $first = $this->productResults()->first();
        if ($first) {
            $this->addProduct((int) $first->product_id);
        }
    }

    public function removeLine(int $index): void
    {
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
    }

    public function save(CustomerOrderBook $book): void
    {
        $this->errorMessage = null;
        $user = auth()->user();
        if (! $this->orderId && ! DataScope::unrestricted($user)
            && ! in_array((int) $this->branchId, app(DataScope::class)->creatableBranchIds($user, 'sales'), true)) {
            $this->errorMessage = DataScope::refusal('sales');

            return;
        }
        $this->validate([
            'customerId' => ['required', 'integer'],
            'visitDate' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.quantity' => ['required', 'numeric', 'min:0.001', 'max:999999'],
            'lines.*.price' => ['required', 'numeric', 'min:0', 'max:999999999'],
        ], [
            'customerId.required' => 'اختر زبون الطلبية.',
            'lines.required' => 'أضف صنفاً واحداً على الأقل إلى الطلبية.',
            'lines.min' => 'أضف صنفاً واحداً على الأقل إلى الطلبية.',
            'lines.*.quantity.*' => 'كمية كل صنف يجب أن تكون أكبر من صفر.',
            'lines.*.price.*' => 'أدخل سعراً صحيحاً لكل صنف.',
        ]);
        try {
            $order = $book->save($user, [
                'branch_id' => (int) $this->branchId,
                'order_id' => $this->orderId,
                'customer_id' => (int) $this->customerId,
                'visit_date' => $this->visitDate ?: null,
                'notes' => $this->notes,
                'items' => array_map(fn (array $line): array => ['product_id' => (int) $line['product_id'],
                    'quantity' => (float) $line['quantity'], 'price' => (float) $line['price']], $this->lines),
            ]);
        } catch (ValidationException $exception) {
            $this->errorMessage = collect($exception->errors())->flatten()->first();

            return;
        }
        session()->flash('status', ($this->orderId ? 'تم تعديل الطلبية ' : 'تم حفظ الطلبية ').$order->reference
            .($order->status === 'ready' ? '، وكل أصنافها متوفرة.' : ' بانتظار البضاعة.'));
        $this->redirectRoute('tenant.sales-orders', ['selected' => $order->id] + app(\App\Services\DeviceRecords::class)->localQuery(), navigate: true);
    }

    /** @return \Illuminate\Support\Collection<int, BranchProduct> */
    private function productResults()
    {
        $search = trim($this->productSearch);
        if ($search === '' || ! $this->branchId) {
            return collect();
        }

        return BranchProduct::withoutGlobalScopes()->where('branch_products.tenant_id', $this->tenantId())
            ->where('branch_products.branch_id', $this->branchId)
            ->join('products', 'products.id', '=', 'branch_products.product_id')
            ->where(fn ($query) => $query->where('products.name', 'like', '%'.$search.'%')
                ->orWhere('products.product_number', $search)
                ->orWhereExists(fn ($barcodes) => $barcodes->selectRaw('1')->from('product_barcodes')
                    ->whereColumn('product_barcodes.product_id', 'products.id')->where('product_barcodes.barcode', $search)))
            ->orderBy('products.name')->limit(15)
            ->get(['branch_products.*', 'products.name', 'products.product_number']);
    }

    public function render(): mixed
    {
        $tenantId = $this->tenantId();
        $customer = $this->customerId ? Party::query()->where('tenant_id', $tenantId)->find($this->customerId, ['id', 'name', 'phone', 'current_balance']) : null;
        $customers = $customer === null && trim($this->customerSearch) !== ''
            ? Party::query()->where('tenant_id', $tenantId)->whereIn('type', ['customer', 'both'])->where('is_active', true)
                ->where(fn ($query) => $query->where('name', 'like', '%'.trim($this->customerSearch).'%')->orWhere('phone', 'like', '%'.trim($this->customerSearch).'%'))
                ->orderBy('name')->limit(15)->get(['id', 'name', 'phone', 'current_balance'])
            : collect();
        $productIds = array_map(fn (array $line): int => (int) $line['product_id'], $this->lines);
        $shared = \App\Models\TenantSetting::getBool($tenantId, 'unified_stock');
        $stock = $productIds === [] ? collect() : BranchProduct::withoutGlobalScopes()->where('tenant_id', $tenantId)
            ->whereIn('product_id', $productIds)->when(! $shared, fn ($query) => $query->where('branch_id', $this->branchId))
            ->get(['product_id', 'stock_quantity'])->groupBy('product_id')
            ->map(fn ($rows): float => (float) $rows->sum(fn ($row) => max(0, (float) $row->stock_quantity)));

        return $this->view([
            'customer' => $customer,
            'customers' => $customers,
            'products' => $this->productResults(),
            'stock' => $stock,
            'branchName' => Branch::query()->whereKey($this->branchId)->value('name'),
            'total' => array_sum(array_map(fn (array $line): float => (float) $line['quantity'] * (float) $line['price'], $this->lines)),
        ])->layout('layouts::tenant');
    }
};
?>

<flux:main class="bg-wp-bg p-2! sm:p-3!" dir="rtl" data-sales-order-editor>
    <div class="mx-auto max-w-[1400px] space-y-2" x-on:keydown.f3.window.prevent="$wire.save()">
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-wp-border bg-(--ui-surface) px-3 py-2 shadow-sm">
            <div class="flex items-center gap-3">
                <span class="flex size-9 items-center justify-center rounded-md bg-wp-primary-soft text-wp-primary"><flux:icon.clipboard-document-list class="size-5" /></span>
                <div>
                    <h1 class="text-base font-black text-wp-text">{{ $orderId ? 'تعديل الطلبية' : 'طلبية جديدة' }}
                        @if ($reference)<span class="font-mono text-sm text-wp-text-muted" dir="ltr">{{ $reference }}</span>@endif</h1>
                    <p class="text-xs font-bold text-wp-text-muted">لا تخصم من المخزون ولا تُضاف على حساب الزبون حتى تُحوَّل لفاتورة مبيعات. {{ $branchName }}</p>
                </div>
            </div>
            <div class="flex items-center gap-2">
                <a href="{{ route('tenant.sales-orders', app(\App\Services\DeviceRecords::class)->localQuery()) }}" wire:navigate class="wp-btn wp-btn-secondary"><flux:icon.queue-list class="size-4" /> الطلبيات</a>
                <button type="button" wire:click="save" wire:loading.attr="disabled" data-save-order class="wp-btn wp-btn-save px-5">
                    <flux:icon.check class="size-4" /> حفظ الطلبية <kbd class="wp-kbd">F3</kbd>
                </button>
            </div>
        </div>

        @if ($errorMessage)
            <div class="wp-alert rounded-lg border border-(--ui-danger)/30 bg-(--ui-danger-soft) px-3 py-2 text-sm font-bold text-(--ui-danger-text)" data-order-error>{{ $errorMessage }}</div>
        @endif
        @if ($errors->any())
            <div class="rounded-lg border border-(--ui-danger)/30 bg-(--ui-danger-soft) px-3 py-2 text-sm font-bold text-(--ui-danger-text)">{{ $errors->first() }}</div>
        @endif

        <div class="grid gap-3 rounded-lg border border-wp-border bg-(--ui-surface) p-3 shadow-sm md:grid-cols-12">
            <div class="relative md:col-span-6">
                <label class="wp-label mb-1 block">الزبون</label>
                @if ($customer)
                    <div class="flex h-[var(--wp-control-height)] items-center gap-2 rounded-md border border-(--ui-success)/30 bg-wp-success-soft px-3">
                        <div class="min-w-0 flex-1 truncate text-sm font-black" data-order-customer>{{ $customer->name }}
                            <span class="mr-1 text-xs font-semibold text-(--ui-success-text)">{{ $customer->phone ?: 'بدون هاتف' }}</span></div>
                        <span class="font-mono text-xs font-bold text-(--ui-text-secondary)">الرصيد: {{ number_format((float) $customer->current_balance, 2) }}</span>
                        <button type="button" wire:click="clearCustomer" class="rounded-md px-2 py-1 text-xs font-black text-(--ui-success-text) hover:bg-(--ui-success-soft)">تغيير</button>
                    </div>
                @else
                    <input type="search" wire:model.live.debounce.200ms="customerSearch" placeholder="ابحث باسم الزبون أو هاتفه..." class="wp-input" data-order-customer-search autofocus />
                    @if ($customers->isNotEmpty())
                        <div class="absolute right-0 top-full z-40 mt-1 max-h-64 w-full overflow-y-auto rounded-lg border border-(--ui-border) bg-(--ui-surface) p-1.5 shadow-xl">
                            @foreach ($customers as $result)
                                <button type="button" wire:key="order-customer-{{ $result->id }}" wire:click="pickCustomer({{ $result->id }})"
                                    class="flex w-full items-center justify-between gap-3 rounded-lg px-3 py-2 text-right hover:bg-(--ui-surface-alt)">
                                    <span class="truncate text-sm font-black text-(--ui-text)">{{ $result->name }} <span class="text-xs font-semibold text-wp-text-muted">{{ $result->phone }}</span></span>
                                    <span class="font-mono text-xs font-bold text-(--ui-text-secondary)">{{ number_format((float) $result->current_balance, 2) }}</span>
                                </button>
                            @endforeach
                        </div>
                    @endif
                @endif
            </div>
            <div class="md:col-span-2">
                <label class="wp-label mb-1 block">موعد الزيارة القادمة</label>
                <input type="date" wire:model="visitDate" class="wp-input" data-order-visit-date />
            </div>
            <div class="md:col-span-4">
                <label class="wp-label mb-1 block">ملاحظات</label>
                <input type="text" wire:model="notes" maxlength="2000" placeholder="اختياري..." class="wp-input" />
            </div>
        </div>

        <div class="relative rounded-lg border border-wp-border bg-(--ui-surface) shadow-sm">
            <div class="app-table-scroll overflow-x-auto rounded-lg">
                <table class="w-full min-w-[820px] border-collapse text-right">
                    <thead>
                        <tr class="bg-wp-navy text-xs font-bold text-white">
                            <th class="w-12 px-3 py-2.5 text-center">#</th>
                            <th class="w-28 px-3 py-2.5 text-center">رقم الصنف</th>
                            <th class="px-3 py-2.5">اسم الصنف</th>
                            <th class="w-28 px-3 py-2.5 text-center">المخزون</th>
                            <th class="w-32 px-3 py-2.5 text-center">الكمية</th>
                            <th class="w-32 px-3 py-2.5 text-center">السعر</th>
                            <th class="w-32 px-3 py-2.5 text-center">المجموع</th>
                            <th class="w-36 px-3 py-2.5 text-center">الحالة</th>
                            <th class="w-16 px-3 py-2.5 text-center">حذف</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-(--ui-border)">
                        @forelse ($lines as $index => $line)
                            @php
                                $held = (float) ($stock[$line['product_id']] ?? 0);
                                $short = max(0, (float) $line['quantity'] - $held);
                            @endphp
                            <tr wire:key="order-line-{{ $line['product_id'] }}" data-order-line>
                                <td class="px-3 py-2 text-center text-sm font-black">{{ $index + 1 }}</td>
                                <td class="px-3 py-2 text-center font-mono text-sm text-(--ui-text-secondary)">{{ $line['product_number'] ?: '—' }}</td>
                                <td class="px-3 py-2 text-sm font-black text-(--ui-text)">{{ $line['name'] }}</td>
                                <td class="px-3 py-2 text-center font-mono text-sm font-semibold {{ $short > 0 ? 'text-(--ui-danger-text)' : 'text-(--ui-text-secondary)' }}">{{ number_format($held, 2) }}</td>
                                <td class="px-3 py-2"><input type="number" min="0.001" step="any" wire:model.blur="lines.{{ $index }}.quantity" data-order-quantity
                                    class="mx-auto block h-9 w-28 rounded-md border border-(--ui-border-strong) bg-(--ui-surface) px-2 text-center text-sm font-black outline-none focus:border-(--ui-primary) focus:ring-2 focus:ring-(--ui-primary)/30" /></td>
                                <td class="px-3 py-2"><input type="number" min="0" step="0.01" wire:model.blur="lines.{{ $index }}.price"
                                    class="mx-auto block h-9 w-28 rounded-md border border-(--ui-border-strong) bg-(--ui-surface) px-2 text-center text-sm font-black outline-none focus:border-(--ui-primary) focus:ring-2 focus:ring-(--ui-primary)/30" /></td>
                                <td class="bg-(--ui-surface-alt) px-3 py-2 text-center font-mono text-sm font-black">{{ number_format((float) $line['quantity'] * (float) $line['price'], 2) }}</td>
                                <td class="px-3 py-2 text-center">
                                    @if ($short > 0)
                                        <span class="rounded-full bg-(--ui-warning-soft) px-2 py-1 text-xs font-black text-(--ui-warning-text)">ناقص {{ rtrim(rtrim(number_format($short, 3, '.', ''), '0'), '.') }}</span>
                                    @else
                                        <span class="rounded-full bg-(--ui-success-soft) px-2 py-1 text-xs font-black text-(--ui-success-text)">متوفر</span>
                                    @endif
                                </td>
                                <td class="px-3 py-2 text-center"><button type="button" wire:click="removeLine({{ $index }})" class="rounded-md px-2 py-1 text-(--ui-danger-text) hover:bg-(--ui-danger-soft)" aria-label="حذف">✕</button></td>
                            </tr>
                        @empty
                            <tr><td colspan="9" class="p-8 text-center text-sm font-bold text-(--ui-text-muted)">ابحث عن صنف بالأسفل لإضافته للطلبية؛ يمكن طلب أصناف ليس لها مخزون الآن.</td></tr>
                        @endforelse
                    </tbody>
                    <tfoot>
                        <tr class="bg-wp-primary-soft">
                            <td class="px-2 py-2 text-center text-wp-primary"><flux:icon.plus class="mx-auto size-5" /></td>
                            <td colspan="8" class="px-2 py-2">
                                <input type="search" wire:model.live.debounce.150ms="productSearch" wire:keydown.enter.prevent="addFirst" data-order-product-search
                                    placeholder="اسم الصنف أو رقمه أو الباركود ثم Enter..."
                                    class="h-9 w-full rounded-md border border-wp-border-strong bg-(--ui-surface) px-3 text-sm font-bold outline-none focus:border-(--ui-primary) focus:ring-2 focus:ring-(--ui-primary)/30" />
                            </td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            @if ($products->isNotEmpty())
                <div class="border-t border-(--ui-border) p-2">
                    <table class="w-full text-right text-sm">
                        <thead class="bg-wp-navy text-xs text-white"><tr><th class="p-2">رقم الصنف</th><th class="p-2">اسم الصنف</th><th class="p-2">السعر</th><th class="p-2">المخزون</th></tr></thead>
                        <tbody>
                            @foreach ($products as $product)
                                <tr wire:key="order-product-{{ $product->product_id }}" wire:click="addProduct({{ $product->product_id }})" data-order-product-result class="cursor-pointer border-b border-(--ui-border) hover:bg-(--ui-primary-soft)">
                                    <td class="p-2 font-mono">{{ $product->product_number ?: '—' }}</td>
                                    <td class="p-2 font-bold">{{ $product->name }}</td>
                                    <td class="p-2 font-mono">{{ number_format(OnlineShop::price($product, 'wholesale'), 2) }}</td>
                                    <td class="p-2 font-mono {{ (float) $product->stock_quantity > 0 ? 'text-(--ui-text-secondary)' : 'text-(--ui-danger-text)' }}">{{ number_format((float) $product->stock_quantity, 2) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @elseif (trim($productSearch) !== '')
                <div class="border-t border-(--ui-border) p-4 text-center text-sm font-bold text-(--ui-text-muted)">لا توجد أصناف مطابقة في هذا الفرع.</div>
            @endif
        </div>

        <div class="flex flex-wrap items-stretch overflow-hidden rounded-lg border border-wp-border bg-(--ui-surface) shadow-sm">
            <div class="flex flex-1 flex-wrap divide-x divide-x-reverse divide-(--ui-border)">
                <div class="flex flex-col justify-center px-4 py-1.5"><span class="text-xs font-bold text-wp-text-muted">عدد الأصناف</span><span class="font-mono text-base font-black">{{ count($lines) }}</span></div>
                <div class="flex flex-col justify-center px-4 py-1.5"><span class="text-xs font-bold text-wp-text-muted">أصناف ناقصة</span>
                    <span class="font-mono text-base font-black text-(--ui-warning-text)">{{ collect($lines)->filter(fn ($line) => (float) $line['quantity'] > (float) ($stock[$line['product_id']] ?? 0))->count() }}</span></div>
            </div>
            <div class="flex min-w-52 items-center justify-between gap-3 bg-wp-navy px-4 py-1.5 text-white">
                <span class="text-xs font-black text-[#dbe4f3]">إجمالي الطلبية</span>
                <span class="font-mono text-xl font-black" data-order-total>{{ number_format($total, 2) }}</span>
            </div>
        </div>
    </div>
</flux:main>
