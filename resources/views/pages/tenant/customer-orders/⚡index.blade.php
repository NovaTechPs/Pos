<?php

use App\Models\CustomerOrder;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    #[Url]
    public string $status = 'open';

    public ?int $selectedId = null;

    public function mount(): void
    {
        $this->authorize('store.orders.view');
    }

    private function tenantId(): int
    {
        return (int) auth()->user()->tenant_id;
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function show(int $id): void
    {
        $this->selectedId = CustomerOrder::query()->where('tenant_id', $this->tenantId())->findOrFail($id)->id;
    }

    public function setStatus(int $id, string $status): void
    {
        $this->authorize('store.orders.update');
        abort_unless(in_array($status, ['new', 'processing', 'cancelled'], true), 422);
        CustomerOrder::query()->where('tenant_id', $this->tenantId())->whereNull('order_id')->findOrFail($id)->update(['status' => $status]);
    }

    public function render(): mixed
    {
        $this->authorize('store.orders.view');
        $orders = CustomerOrder::query()->where('tenant_id', $this->tenantId())
            ->when($this->status === 'open', fn ($query) => $query->whereIn('status', ['new', 'processing']))
            ->when(in_array($this->status, array_keys(CustomerOrder::STATUSES), true), fn ($query) => $query->where('status', $this->status))
            ->with(['branch:id,name', 'order:id,invoice_number'])->withCount('items')
            ->latest()->paginate(25);
        $selected = $this->selectedId
            ? CustomerOrder::query()->where('tenant_id', $this->tenantId())->with(['items.product:id,name,product_number', 'party:id,name,current_balance', 'order:id,invoice_number'])->find($this->selectedId)
            : null;

        return $this->view([
            'orders' => $orders,
            'selected' => $selected,
            'newCount' => CustomerOrder::query()->where('tenant_id', $this->tenantId())->where('status', 'new')->count(),
        ])->layout('layouts::tenant');
    }
};
?>

<flux:main dir="rtl" class="space-y-4" data-customer-orders-page>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <flux:heading size="xl">طلبات المتجر الإلكتروني</flux:heading>
            <flux:text class="mt-1">طلبات الزبائن من المتجر. راجع الطلب ثم «حوّل لفاتورة» لتخصم البضاعة ويُسجَّل في حساب الزبون؛ الطلب وحده لا يغيّر المخزون ولا الأرصدة.</flux:text>
        </div>
        @if ($newCount > 0)
            <span class="rounded-full bg-(--ui-primary-soft) px-3 py-1 text-sm font-bold text-(--ui-primary-text)">{{ $newCount }} طلب جديد</span>
        @endif
    </div>

    <div class="flex flex-wrap gap-2" role="tablist">
        @foreach (['open' => 'المفتوحة'] + \App\Models\CustomerOrder::STATUSES + ['all' => 'الكل'] as $key => $label)
            <button type="button" wire:click="$set('status', '{{ $key }}')" @class(['rounded-lg px-3 py-1.5 text-sm font-bold', 'bg-(--ui-primary) text-white' => $status === $key, 'bg-(--ui-surface) text-(--ui-text-secondary) border border-(--ui-border)' => $status !== $key])>{{ $label }}</button>
        @endforeach
    </div>

    <div class="grid gap-4 lg:grid-cols-[1fr_24rem]">
        <section class="overflow-x-auto rounded-lg border border-(--ui-border) bg-(--ui-surface)">
            <table class="w-full min-w-[640px] text-right text-sm">
                <thead data-wp-table-head class="bg-wp-navy text-xs font-bold text-white"><tr><th class="p-3">الطلب</th><th class="p-3">الزبون</th><th class="p-3">الفرع</th><th class="p-3">الأصناف</th><th class="p-3">المجموع</th><th class="p-3">الحالة</th></tr></thead>
                <tbody class="divide-y divide-(--ui-border)">
                    @forelse ($orders as $order)
                        <tr wire:key="request-{{ $order->id }}" wire:click="show({{ $order->id }})" @class(['cursor-pointer hover:bg-(--ui-surface-alt)', 'bg-(--ui-primary-soft)' => $selectedId === $order->id]) data-customer-order>
                            <td class="p-3"><div class="font-mono text-xs" dir="ltr">{{ $order->reference }}</div><div class="text-xs text-(--ui-text-muted)">{{ $order->created_at->format('Y-m-d H:i') }}</div></td>
                            <td class="p-3"><div class="font-bold">{{ $order->customer_name }}</div><div class="font-mono text-xs text-(--ui-text-muted)" dir="ltr">{{ $order->customer_phone }}</div>@if ($order->price_list === 'wholesale')<span class="text-[11px] font-bold text-(--ui-accent-text)">جملة</span>@endif</td>
                            <td class="p-3">{{ $order->branch?->name }}</td>
                            <td class="p-3">{{ $order->items_count }}</td>
                            <td class="p-3 font-mono">{{ number_format((float) $order->total, 2) }}</td>
                            <td class="p-3">{{ $order->statusLabel() }}@if ($order->order)<div class="font-mono text-xs text-(--ui-text-muted)">{{ $order->order->invoice_number }}</div>@endif</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="p-8 text-center text-(--ui-text-muted)">لا توجد طلبات.</td></tr>
                    @endforelse
                </tbody>
            </table>
            <div class="p-3">{{ $orders->links() }}</div>
        </section>

        <aside class="h-fit rounded-lg border border-(--ui-border) bg-(--ui-surface) p-4">
            @if ($selected)
                <h2 class="font-black">طلب <span class="font-mono" dir="ltr">{{ $selected->reference }}</span></h2>
                <dl class="mt-2 space-y-1 text-sm">
                    <div><dt class="inline text-(--ui-text-muted)">الزبون:</dt> <dd class="inline font-bold">{{ $selected->customer_name }}</dd> @if ($selected->party)<span class="text-xs text-(--ui-accent-text)">(حساب: {{ $selected->party->name }})</span>@else<span class="text-xs text-(--ui-text-muted)">(بدون حساب)</span>@endif</div>
                    <div><dt class="inline text-(--ui-text-muted)">الهاتف:</dt> <dd class="inline font-mono" dir="ltr">{{ $selected->customer_phone }}</dd></div>
                    @if ($selected->customer_address)<div><dt class="inline text-(--ui-text-muted)">العنوان:</dt> <dd class="inline">{{ $selected->customer_address }}</dd></div>@endif
                    @if ($selected->notes)<div class="rounded-lg bg-(--ui-warning-soft) p-2 text-(--ui-warning-text)">{{ $selected->notes }}</div>@endif
                </dl>
                <div class="mt-3 divide-y divide-(--ui-border) rounded-lg border border-(--ui-border) text-sm">
                    @foreach ($selected->items as $item)
                        <div class="flex justify-between gap-2 p-2"><span>{{ $item->product?->name }} × {{ rtrim(rtrim(number_format((float) $item->quantity, 3, '.', ''), '0'), '.') }}</span><span class="font-mono">{{ number_format((float) $item->total, 2) }}</span></div>
                    @endforeach
                    <div class="flex justify-between p-2 font-black"><span>المجموع</span><span class="font-mono">{{ number_format((float) $selected->total, 2) }}</span></div>
                </div>

                @if (! $selected->order_id && $selected->status !== 'cancelled')
                    @can('store.orders.update')
                        <div class="mt-3 flex flex-col gap-2">
                            <a href="{{ route('tenant.sale-invoices', ['customer_order' => $selected->id]) }}" wire:navigate data-convert-to-invoice
                                class="rounded-lg bg-(--ui-success) py-2.5 text-center font-bold text-white hover:bg-(--ui-success)">حوّل لفاتورة مبيعات</a>
                            <div class="flex gap-2">
                                @if ($selected->status === 'new')
                                    <button type="button" wire:click="setStatus({{ $selected->id }}, 'processing')" class="flex-1 rounded-lg border border-(--ui-warning)/30 bg-(--ui-warning-soft) py-2 text-sm font-bold text-(--ui-warning-text)">قيد التجهيز</button>
                                @endif
                                <button type="button" wire:click="setStatus({{ $selected->id }}, 'cancelled')" wire:confirm="إلغاء هذا الطلب؟" class="flex-1 rounded-lg border border-(--ui-danger)/30 bg-(--ui-danger-soft) py-2 text-sm font-bold text-(--ui-danger-text)">إلغاء الطلب</button>
                            </div>
                        </div>
                    @endcan
                @elseif ($selected->order)
                    <p class="mt-3 rounded-lg bg-(--ui-success-soft) p-3 text-sm text-(--ui-success-text)">فاتورة رقم {{ $selected->order->invoice_number }}</p>
                @endif
            @else
                <p class="py-10 text-center text-sm text-(--ui-text-muted)">اختر طلباً لعرض تفاصيله.</p>
            @endif
        </aside>
    </div>
</flux:main>
