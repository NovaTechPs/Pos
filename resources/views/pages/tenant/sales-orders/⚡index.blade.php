<?php

use App\Models\CustomerOrder;
use App\Services\CustomerOrderBook;
use App\Services\DataScope;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * «الطلبيات»: the orders staff took for customers. Each waits («بانتظار البضاعة») until the branch holds
 * all of it, is «جاهزة للتجهيز» once it does, and moves stock and balances only when it becomes an invoice.
 */
new class extends Component
{
    use WithPagination;

    #[Url]
    public string $status = 'open';

    #[Url]
    public string $search = '';

    #[Url]
    public ?int $selected = null;

    public function mount(CustomerOrderBook $book): void
    {
        $this->authorize('sales_invoices.view');
        $book->refreshOpen($this->tenantId());
    }

    private function tenantId(): int
    {
        return (int) (session('active_tenant_id') ?: auth()->user()->tenant_id);
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /** Checks the waiting orders against the stock as it is now. */
    public function refreshStock(CustomerOrderBook $book): void
    {
        $book->refreshOpen($this->tenantId());
    }

    public function show(int $id): void
    {
        $this->selected = $this->orders()->findOrFail($id)->id;
    }

    /** «قيد التجهيز», «إلغاء الطلبية», or back to waiting for its goods («إعادة فتح»). */
    public function setStatus(int $id, string $status, CustomerOrderBook $book): void
    {
        $this->authorize('sales_invoices.create');
        abort_unless(in_array($status, ['processing', 'cancelled', 'open'], true), 422);
        $order = $this->orders()->whereNull('order_id')->whereIn('status', CustomerOrder::OPEN)->findOrFail($id);
        abort_unless(app(DataScope::class)->canChange(auth()->user(), 'sales', (int) $order->branch_id, $order->created_by ? (int) $order->created_by : null), 403);
        $device = app(\App\Services\DeviceRecords::class);
        if ($device->enabled()) {
            // On a desktop device an order waiting for the upload can only be dropped; the rest is done on the server.
            if ($status !== 'cancelled' || ! $device->withdrawCustomerOrder($order)) {
                session()->now('status', 'جهّز هذه الطلبية أو ألغها من النظام المركزي بعد ترحيلها.');

                return;
            }
        }
        $order->forceFill(['status' => $status === 'open' ? 'waiting' : $status])->save();
        $book->refresh($order);
    }

    /** @return \Illuminate\Database\Eloquent\Builder<CustomerOrder> */
    private function orders()
    {
        return app(DataScope::class)->apply(CustomerOrder::query()->where('tenant_id', $this->tenantId())->where('source', 'staff'), auth()->user(), 'sales');
    }

    public function render(CustomerOrderBook $book): mixed
    {
        $search = trim($this->search);
        $orders = $this->orders()
            ->when($this->status === 'open', fn ($query) => $query->whereIn('status', CustomerOrder::OPEN))
            ->when(array_key_exists($this->status, CustomerOrder::STATUSES), fn ($query) => $query->where('status', $this->status))
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query->where('reference', 'like', '%'.$search.'%')
                ->orWhere('customer_name', 'like', '%'.$search.'%')))
            ->with(['order:id,invoice_number', 'creator:id,name'])->withCount('items')
            ->orderByRaw("CASE status WHEN 'ready' THEN 0 WHEN 'waiting' THEN 1 WHEN 'processing' THEN 2 ELSE 3 END")
            ->latest('id')->paginate(25);
        $selectedOrder = $this->selected ? $this->orders()->with(['items', 'order:id,invoice_number', 'creator:id,name', 'branch:id,name'])->find($this->selected) : null;

        return $this->view([
            'orders' => $orders,
            'selectedOrder' => $selectedOrder,
            'lines' => $selectedOrder ? $book->lines($selectedOrder) : collect(),
            'invoices' => $selectedOrder ? $book->invoices($selectedOrder) : [],
            'readyCount' => $book->readyCount($this->tenantId()),
            'canCreate' => auth()->user()->can('sales_invoices.create'),
        ])->layout('layouts::tenant');
    }
};
?>

@php
    $tones = ['waiting' => 'bg-(--ui-warning-soft) text-(--ui-warning-text)', 'ready' => 'bg-(--ui-success-soft) text-(--ui-success-text)', 'processing' => 'bg-(--ui-primary-soft) text-(--ui-primary-text)',
        'invoiced' => 'bg-(--ui-surface-sunken) text-(--ui-text-secondary)', 'cancelled' => 'bg-(--ui-danger-soft) text-(--ui-danger-text)', 'new' => 'bg-(--ui-primary-soft) text-(--ui-primary-text)'];
@endphp
<flux:main class="bg-wp-bg p-2! sm:p-3!" dir="rtl" data-sales-orders-page>
    <div class="mx-auto max-w-[1500px] space-y-2">
        <x-flash-notice :message="session('status')" />
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-wp-border bg-(--ui-surface) px-3 py-2 shadow-sm">
            <div class="flex items-center gap-3">
                <span class="flex size-9 items-center justify-center rounded-md bg-wp-primary-soft text-wp-primary"><flux:icon.clipboard-document-list class="size-5" /></span>
                <div>
                    <h1 class="text-base font-black text-wp-text">الطلبيات</h1>
                    <p class="text-xs font-bold text-wp-text-muted">طلبات الزبائن للزيارة القادمة. لا تغيّر المخزون ولا الأرصدة حتى «حوّل لفاتورة مبيعات».</p>
                </div>
                @if ($readyCount > 0)
                    <button type="button" wire:click="$set('status', 'ready')" class="rounded-full bg-(--ui-success-soft) px-3 py-1 text-sm font-black text-(--ui-success-text)" data-ready-count>{{ $readyCount }} جاهزة للتجهيز</button>
                @endif
            </div>
            <div class="flex items-center gap-2">
                <button type="button" wire:click="refreshStock" class="wp-btn wp-btn-secondary" title="فحص المخزون من جديد"><flux:icon.arrow-path class="size-4" /> فحص المخزون</button>
                @if ($canCreate)
                    <a href="{{ route('tenant.sales-orders.create', app(\App\Services\DeviceRecords::class)->localQuery()) }}" wire:navigate class="wp-btn wp-btn-save px-5" data-new-order><flux:icon.plus class="size-4" /> طلبية جديدة</a>
                @endif
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @foreach (['open' => 'المفتوحة', 'waiting' => 'بانتظار البضاعة', 'ready' => 'جاهزة للتجهيز', 'processing' => 'قيد التجهيز', 'invoiced' => 'تمت الفوترة', 'cancelled' => 'ملغاة', 'all' => 'الكل'] as $key => $label)
                <button type="button" wire:click="$set('status', '{{ $key }}')" @class(['wp-btn wp-btn-sm', 'wp-btn-primary' => $status === $key, 'wp-btn-secondary' => $status !== $key])>{{ $label }}</button>
            @endforeach
            <input type="search" wire:model.live.debounce.300ms="search" placeholder="رقم الطلبية أو اسم الزبون..." class="wp-input ms-auto max-w-72" />
        </div>

        <div class="grid gap-2 lg:grid-cols-[1fr_26rem]">
            <section class="overflow-x-auto rounded-lg border border-wp-border bg-(--ui-surface) shadow-sm">
                <table class="w-full min-w-[720px] text-right text-sm">
                    <thead><tr class="bg-wp-navy text-xs font-bold text-white"><th class="px-3 py-2.5">الطلبية</th><th class="px-3 py-2.5">الزبون</th><th class="px-3 py-2.5">الزيارة</th><th class="px-3 py-2.5">الأصناف</th><th class="px-3 py-2.5">المجموع</th><th class="px-3 py-2.5">الحالة</th></tr></thead>
                    <tbody class="divide-y divide-(--ui-border)">
                        @forelse ($orders as $order)
                            <tr wire:key="sales-order-{{ $order->id }}" wire:click="show({{ $order->id }})" data-sales-order
                                @class(['cursor-pointer hover:bg-(--ui-surface-alt)', 'bg-(--ui-primary-soft)' => $selected === $order->id])>
                                <td class="px-3 py-2"><div class="font-mono text-xs font-bold" dir="ltr">{{ $order->reference }}</div><div class="text-xs text-(--ui-text-muted)">{{ $order->created_at->format('Y-m-d H:i') }} · {{ $order->creator?->name }}</div></td>
                                <td class="px-3 py-2 font-bold">{{ $order->customer_name }}</td>
                                <td class="px-3 py-2 font-mono text-xs">{{ $order->visit_date?->format('Y-m-d') ?? '—' }}</td>
                                <td class="px-3 py-2">{{ $order->items_count }}</td>
                                <td class="px-3 py-2 font-mono font-bold">{{ number_format((float) $order->total, 2) }}</td>
                                <td class="px-3 py-2"><span class="rounded-full px-2 py-1 text-xs font-black {{ $tones[$order->status] ?? '' }}">{{ $order->statusLabel() }}</span>
                                    @if ($order->order)<div class="mt-1 font-mono text-xs text-(--ui-text-muted)">{{ $order->order->invoice_number }}</div>@endif</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="p-8 text-center font-bold text-(--ui-text-muted)">لا توجد طلبيات.</td></tr>
                        @endforelse
                    </tbody>
                </table>
                <div class="p-2">{{ $orders->links() }}</div>
            </section>

            <aside class="h-fit rounded-lg border border-wp-border bg-(--ui-surface) p-3 shadow-sm" data-sales-order-details>
                @if ($selectedOrder)
                    <div class="flex items-start justify-between gap-2">
                        <div>
                            <h2 class="font-black">طلبية <span class="font-mono" dir="ltr">{{ $selectedOrder->reference }}</span></h2>
                            <p class="text-xs font-bold text-wp-text-muted">{{ $selectedOrder->customer_name }} @if ($selectedOrder->customer_phone)· <span dir="ltr">{{ $selectedOrder->customer_phone }}</span>@endif</p>
                        </div>
                        <span class="rounded-full px-2 py-1 text-xs font-black {{ $tones[$selectedOrder->status] ?? '' }}">{{ $selectedOrder->statusLabel() }}</span>
                    </div>
                    <dl class="mt-2 space-y-1 text-xs">
                        @if ($selectedOrder->visit_date)<div><dt class="inline text-(--ui-text-muted)">موعد الزيارة:</dt> <dd class="inline font-bold">{{ $selectedOrder->visit_date->format('Y-m-d') }}</dd></div>@endif
                        <div><dt class="inline text-(--ui-text-muted)">الفرع:</dt> <dd class="inline font-bold">{{ $selectedOrder->branch?->name }}</dd></div>
                        @if ($selectedOrder->notes)<div class="rounded-md bg-(--ui-warning-soft) p-2 text-sm text-(--ui-warning-text)">{{ $selectedOrder->notes }}</div>@endif
                    </dl>
                    <div class="mt-2 divide-y divide-(--ui-border) rounded-md border border-(--ui-border) text-sm">
                        @foreach ($lines as $line)
                            <div class="flex items-center justify-between gap-2 p-2" data-order-detail-line>
                                <div class="min-w-0">
                                    <div class="truncate font-bold">{{ $line['name'] }} × {{ rtrim(rtrim(number_format($line['quantity'], 3, '.', ''), '0'), '.') }}</div>
                                    @if ($line['delivered'] > 0)
                                        <div class="text-xs font-bold text-(--ui-text-muted)">فُوتر {{ rtrim(rtrim(number_format($line['delivered'], 3, '.', ''), '0'), '.') }} — الباقي {{ rtrim(rtrim(number_format($line['remaining'], 3, '.', ''), '0'), '.') }}</div>
                                    @endif
                                    @if (in_array($selectedOrder->status, \App\Models\CustomerOrder::OPEN, true) && $line['remaining'] > 0)
                                        @if ($line['short'] > 0)
                                            <div class="text-xs font-bold text-(--ui-warning-text)">ناقص {{ rtrim(rtrim(number_format($line['short'], 3, '.', ''), '0'), '.') }} — المتوفر {{ rtrim(rtrim(number_format($line['available'], 3, '.', ''), '0'), '.') }}</div>
                                        @else
                                            <div class="text-xs font-bold text-(--ui-success-text)">متوفر</div>
                                        @endif
                                    @endif
                                </div>
                                <span class="font-mono">{{ number_format($line['total'], 2) }}</span>
                            </div>
                        @endforeach
                        <div class="flex justify-between bg-(--ui-surface-alt) p-2 font-black"><span>المجموع</span><span class="font-mono">{{ number_format((float) $selectedOrder->total, 2) }}</span></div>
                    </div>

                    @if ($invoices !== [])
                        <div class="mt-2 flex flex-wrap gap-1.5 text-xs" data-order-invoices>
                            <span class="font-bold text-(--ui-text-muted)">فواتيرها:</span>
                            @foreach ($invoices as $invoice)
                                <a href="{{ route('tenant.sale-invoices', ['invoice' => $invoice['id']]) }}" wire:navigate class="rounded-md bg-(--ui-success-soft) px-2 py-0.5 font-mono font-bold text-(--ui-success-text)">{{ $invoice['invoice_number'] }}</a>
                            @endforeach
                        </div>
                    @endif

                    @php
                        $remainingLines = $lines->filter(fn ($line) => $line['remaining'] > 0)->count();
                        $availableLines = $lines->filter(fn ($line) => min($line['remaining'], $line['available']) > 0)->count();
                        $shortLines = $lines->filter(fn ($line) => $line['short'] > 0)->count();
                    @endphp
                    @if (! $selectedOrder->order_id && in_array($selectedOrder->status, \App\Models\CustomerOrder::OPEN, true) && $canCreate && $remainingLines > 0)
                        <div class="mt-3 flex flex-col gap-2">
                            @if (app(\App\Services\DeviceRecords::class)->enabled())
                                <p class="text-xs font-bold text-wp-text-muted">حوّلها لفاتورة من النظام المركزي بعد الترحيل.</p>
                            @else
                            <a href="{{ route('tenant.sale-invoices', ['customer_order' => $selectedOrder->id]) }}" wire:navigate data-convert-order class="wp-btn wp-btn-save">
                                <flux:icon.document-text class="size-4" /> حوّل لفاتورة مبيعات</a>
                            @endif
                            @if (! app(\App\Services\DeviceRecords::class)->enabled() && $shortLines > 0 && $availableLines > 0)
                                {{-- Sends what is in stock now; the rest stays on the order, waiting for its goods. --}}
                                <a href="{{ route('tenant.sale-invoices', ['customer_order' => $selectedOrder->id, 'available_only' => 1]) }}" wire:navigate data-convert-available class="wp-btn wp-btn-success-soft">
                                    فوترة المتوفر فقط والباقي ينتظر</a>
                            @endif
                            <div class="grid grid-cols-2 gap-2">
                                <a href="{{ route('tenant.sales-orders.edit', $selectedOrder->id) }}" wire:navigate class="wp-btn wp-btn-warning-soft" data-edit-order>تعديل</a>
                                @if ($selectedOrder->status === 'processing')
                                    <button type="button" wire:click="setStatus({{ $selectedOrder->id }}, 'open')" class="wp-btn wp-btn-secondary">إعادة للانتظار</button>
                                @else
                                    <button type="button" wire:click="setStatus({{ $selectedOrder->id }}, 'processing')" class="wp-btn wp-btn-soft">قيد التجهيز</button>
                                @endif
                            </div>
                            <button type="button" wire:click="setStatus({{ $selectedOrder->id }}, 'cancelled')" wire:confirm="إلغاء هذه الطلبية؟" class="wp-btn wp-btn-danger-soft">إلغاء الطلبية</button>
                        </div>
                    @elseif ($selectedOrder->order)
                        <a href="{{ route('tenant.sale-invoices', ['invoice' => $selectedOrder->order_id]) }}" wire:navigate class="mt-3 block rounded-md bg-(--ui-success-soft) p-2 text-sm font-bold text-(--ui-success-text)">فاتورة رقم {{ $selectedOrder->order->invoice_number }} ↗</a>
                    @endif
                @else
                    <p class="py-10 text-center text-sm font-bold text-(--ui-text-muted)">اختر طلبية لعرض أصنافها وما ينقصها.</p>
                @endif
            </aside>
        </div>
    </div>
</flux:main>
