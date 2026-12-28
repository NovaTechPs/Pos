<?php

use App\Models\Product;
use App\Models\Branch;
use App\Services\ProductMovement;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    #[Locked]
    public ?int $productId = null;

    #[Locked]
    public string $productName = '';

    public bool $showHistory = false;

    #[On('show-product-history')]
    public function openHistory(int $productId): void
    {
        $product = Product::query()->where('tenant_id', $this->tenantId())->findOrFail($productId);
        abort_unless(ProductMovement::allowed(auth()->user()), 403);
        $this->productId = $product->id;
        $this->productName = $product->name;
        $this->showHistory = true;
        $this->resetPage('productHistoryPage');
    }

    private function tenantId(): int
    {
        $user = auth()->user();

        return (int) ($user->isSaaSAdmin() ? session('active_tenant_id') : $user->tenant_id);
    }

    public function render(): mixed
    {
        $rows = null;
        if ($this->showHistory && $this->productId) {
            $tenantId = $this->tenantId();
            $branchId = auth()->user()->activeBranchId();
            if ($branchId) {
                abort_unless(Branch::query()->where('tenant_id', $tenantId)->whereKey($branchId)->exists(), 404);
            }
            $rows = ProductMovement::query(auth()->user(), $tenantId, $branchId, $this->productId)
                ->paginate(20, ['*'], 'productHistoryPage');
        }

        return $this->view(compact('rows'));
    }
};
?>

<div>
    @if ($showHistory)
        <div class="fixed inset-0 z-[120] flex items-center justify-center bg-(--ui-overlay) p-4" dir="rtl" role="dialog" aria-modal="true" aria-label="حركة الصنف" x-data x-on:keydown.escape.window="$wire.set('showHistory', false)">
            <section class="max-h-[85dvh] w-full max-w-4xl overflow-auto rounded-lg bg-(--ui-surface) p-4 text-(--ui-text) shadow-xl">
                <div class="mb-4 flex items-center justify-between gap-3">
                    <h2 class="font-bold">حركة الصنف — {{ $productName }}</h2>
                    <button type="button" wire:click="$set('showHistory', false)" class="rounded-lg border px-3 py-2">إغلاق</button>
                </div>
                <table class="w-full text-right text-sm">
                    <thead data-wp-table-head class="bg-wp-navy text-xs font-bold text-white"><tr><th class="p-2">التاريخ</th><th class="p-2">النوع</th><th class="p-2">الزبون / المورد</th><th class="p-2">الكمية</th><th class="p-2">السعر</th><th class="p-2">الفاتورة</th></tr></thead>
                    <tbody>
                        @forelse ($rows as $row)
                            <tr wire:key="history-{{ $row->kind }}-{{ $loop->index }}" class="border-t border-(--ui-border)">
                                <td class="p-2">{{ $row->event_date }}</td>
                                <td class="p-2">{{ ['pos' => 'بيع', 'wholesale' => 'بيع', 'return' => $row->returned_to_stock ? 'مرتجع سليم' : 'مرتجع تالف', 'purchase' => 'شراء'][$row->kind] }}</td>
                                <td class="p-2">{{ $row->party_name ?: ($row->kind === 'purchase' ? 'بدون مورد' : 'زبون نقدي') }}</td>
                                <td class="p-2">{{ number_format($row->quantity, 2) }}</td><td class="p-2">{{ number_format($row->price, 2) }}</td>
                                <td class="p-2"><a class="font-bold text-(--ui-primary-text)" href="{{ route($row->kind === 'purchase' ? 'tenant.purchase-invoices' : ($row->kind === 'wholesale' ? 'tenant.sale-invoices' : 'tenant.pos'), [($row->kind === 'purchase' ? 'purchase' : 'invoice') => $row->invoice_id]) }}" target="_blank" rel="noopener">{{ $row->reference }} ↗</a></td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="p-6 text-center">لا توجد حركة مسجلة لهذا الصنف.</td></tr>
                        @endforelse
                    </tbody>
                </table>
                <div class="mt-4">{{ $rows->links() }}</div>
            </section>
        </div>
    @endif
</div>
