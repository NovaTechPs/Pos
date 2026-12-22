<?php

use Livewire\Component;
use Livewire\WithPagination;
use App\Models\AuditLog;

new class extends Component
{
    use WithPagination;

    public string $search = '';
    public string $action = '';
    public string $modelType = '';
    public string $dateFrom = '';
    public string $dateTo = '';

    public ?int $selectedLogId = null;


    /*
    |--------------------------------------------------------------------------
    | Reset Pagination
    |--------------------------------------------------------------------------
    */

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingAction(): void
    {
        $this->resetPage();
    }

    public function updatingModelType(): void
    {
        $this->resetPage();
    }

    public function updatingDateFrom(): void
    {
        $this->resetPage();
    }

    public function updatingDateTo(): void
    {
        $this->resetPage();
    }


    /*
    |--------------------------------------------------------------------------
    | Reset Filters
    |--------------------------------------------------------------------------
    */

    public function resetFilters(): void
    {
        $this->search = '';
        $this->action = '';
        $this->modelType = '';
        $this->dateFrom = '';
        $this->dateTo = '';

        $this->resetPage();
    }


    /*
    |--------------------------------------------------------------------------
    | Show Details
    |--------------------------------------------------------------------------
    */

    public function showDetails(int $id): void
    {
        $this->selectedLogId = $id;
    }


    /*
    |--------------------------------------------------------------------------
    | Close Details
    |--------------------------------------------------------------------------
    */

    public function closeDetails(): void
    {
        $this->selectedLogId = null;
    }


    /*
    |--------------------------------------------------------------------------
    | Selected Log
    |--------------------------------------------------------------------------
    */

    public function getSelectedLogProperty()
    {
        if (!$this->selectedLogId) {
            return null;
        }

        $tenantId = session('active_tenant_id') ?: auth()->user()?->tenant_id;

        return AuditLog::query()
            ->with('user')
            ->where('tenant_id', $tenantId ?? 0)
            ->find($this->selectedLogId);
    }


    /*
    |--------------------------------------------------------------------------
    | Logs
    |--------------------------------------------------------------------------
    */

    public function getLogsProperty()
    {
        $tenantId = session('active_tenant_id') ?: auth()->user()?->tenant_id;

        return AuditLog::query()
            ->with('user')
            ->where('tenant_id', $tenantId ?? 0)

            ->when($this->search !== '', function ($query) {

                $search = trim($this->search);

                // A number matches a log or record id; any text is also looked for in what was saved
                // (an invoice number such as «A1-616» is inside the record's values).
                $query->where(function ($q) use ($search) {
                    $like = "%{$search}%";
                    $q->when(ctype_digit($search), fn ($numeric) => $numeric->where('id', (int) $search)->orWhere('subject_id', (int) $search))
                        ->orWhere('action', 'like', $like)
                        ->orWhere('subject_type', 'like', $like)
                        ->orWhereRaw('CAST(new_values AS TEXT) LIKE ?', [$like])
                        ->orWhereRaw('CAST(old_values AS TEXT) LIKE ?', [$like])
                        ->orWhereHas('user', fn ($userQuery) => $userQuery->where('name', 'like', $like)->orWhere('email', 'like', $like));
                });

            })

            ->when($this->action !== '', function ($query) {

                $query->where('action', $this->action);

            })

            ->when($this->modelType !== '', function ($query) {

                $query->where(
                    'subject_type',
                    'like',
                    "%{$this->modelType}%"
                );

            })

            ->when($this->dateFrom !== '', function ($query) {

                $query->whereDate(
                    'created_at',
                    '>=',
                    $this->dateFrom
                );

            })

            ->when($this->dateTo !== '', function ($query) {

                $query->whereDate(
                    'created_at',
                    '<=',
                    $this->dateTo
                );

            })

            ->latest('id')
            ->paginate(20);
    }


    /*
    |--------------------------------------------------------------------------
    | Action Label
    |--------------------------------------------------------------------------
    */

    public function getActionLabel(?string $action): string
    {
        return match ($action) {

            'created' => 'إنشاء',

            'updated' => 'تعديل',

            'deleted' => 'حذف',

            'restored' => 'استعادة',

            null,
            '' => 'غير محدد',

            default => $action,

        };
    }


    /*
    |--------------------------------------------------------------------------
    | Action Color
    |--------------------------------------------------------------------------
    */

    public function getActionClass(?string $action): string
    {
        return match ($action) {

            'created' =>
                'bg-(--ui-success-soft) text-(--ui-success-text)',

            'updated' =>
                'bg-(--ui-primary-soft) text-(--ui-primary-text)',

            'deleted' =>
                'bg-(--ui-danger-soft) text-(--ui-danger-text)',

            'restored' =>
                'bg-(--ui-warning-soft) text-(--ui-warning-text)',

            null,
            '' =>
                'bg-(--ui-surface-sunken) text-(--ui-text-muted)',

            default =>
                'bg-(--ui-surface-sunken) text-(--ui-text-secondary)',

        };
    }


    /*
    |--------------------------------------------------------------------------
    | Model Name
    |--------------------------------------------------------------------------
    */

    public function getModelName(?string $type): string
    {
        if (!$type) {
            return 'غير محدد';
        }

        return match (class_basename($type)) {

            'Product' =>
                'المنتج',

            'Order' =>
                'الفاتورة',

            'OrderItem' =>
                'تفاصيل الفاتورة',

            'Party' =>
                'الزبون / المورد',

            'Payment' =>
                'السند',

            'Branch' =>
                'الفرع',

            'Category' =>
                'التصنيف',

            'User' =>
                'المستخدم',

            default =>
                class_basename($type),

        };
    }
      public function render()
    {

        return $this->view()->layout('layouts::tenant');
    }
};
?>
<flux:main data-search-nav >

<div dir="rtl" class="p-4 sm:p-6">


    {{-- ========================================================= --}}
    {{-- العنوان --}}
    {{-- ========================================================= --}}

    <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">

        <div>

            <h1 class="text-2xl font-bold text-(--ui-text)">
                سجل العمليات
            </h1>

            <p class="mt-1 text-sm text-(--ui-text-muted)">
                متابعة جميع العمليات التي تمت داخل المتجر
            </p>

        </div>


        <div class="text-sm text-(--ui-text-muted)">

            إجمالي السجلات:

            <span class="font-bold text-(--ui-text)">
                {{ $this->logs->total() }}
            </span>

        </div>

    </div>



    {{-- ========================================================= --}}
    {{-- الفلاتر --}}
    {{-- ========================================================= --}}

    <div class="mb-5 rounded-lg border border-wp-border bg-(--ui-surface) p-4 shadow-sm">

        <div class="grid grid-cols-1 gap-3 md:grid-cols-2 lg:grid-cols-5">


            {{-- البحث --}}

            <div class="lg:col-span-2">

                <label class="mb-1 block text-sm font-medium text-(--ui-text-secondary)">
                    بحث
                </label>

                <input
                    type="text"
                    data-search-input wire:model.live.debounce.400ms="search"
                    placeholder="ابحث بالمستخدم أو رقم السجل..."
                    class="w-full rounded-lg border border-(--ui-border-strong) px-3 py-2 text-sm outline-none focus:border-wp-primary focus:ring-1 focus:ring-wp-primary"
                >

            </div>



            {{-- العملية --}}

            <div>

                <label class="mb-1 block text-sm font-medium text-(--ui-text-secondary)">
                    العملية
                </label>

                <select
                    wire:model.live="action"
                    class="w-full rounded-lg border border-(--ui-border-strong) px-3 py-2 text-sm"
                >

                    <option value="">
                        جميع العمليات
                    </option>

                    <option value="created">
                        إنشاء
                    </option>

                    <option value="updated">
                        تعديل
                    </option>

                    <option value="deleted">
                        حذف
                    </option>

                    <option value="restored">
                        استعادة
                    </option>

                </select>

            </div>



            {{-- النوع --}}

            <div>

                <label class="mb-1 block text-sm font-medium text-(--ui-text-secondary)">
                    نوع السجل
                </label>

                <select
                    wire:model.live="modelType"
                    class="w-full rounded-lg border border-(--ui-border-strong) px-3 py-2 text-sm"
                >

                    <option value="">
                        جميع الأنواع
                    </option>

                    <option value="Product">
                        المنتجات
                    </option>

                    <option value="Order">
                        الفواتير
                    </option>

                    <option value="Party">
                        الزباين والموردين
                    </option>

                    <option value="Payment">
                        السندات
                    </option>

                    <option value="Branch">
                        الفروع
                    </option>

                    <option value="Category">
                        التصنيفات
                    </option>

                    <option value="User">
                        المستخدمين
                    </option>

                </select>

            </div>



            {{-- من تاريخ --}}

            <div>

                <label class="mb-1 block text-sm font-medium text-(--ui-text-secondary)">
                    من تاريخ
                </label>

                <input
                    type="date"
                    wire:model.live="dateFrom"
                    class="w-full rounded-lg border border-(--ui-border-strong) px-3 py-2 text-sm"
                >

            </div>



            {{-- إلى تاريخ --}}

            <div>

                <label class="mb-1 block text-sm font-medium text-(--ui-text-secondary)">
                    إلى تاريخ
                </label>

                <input
                    type="date"
                    wire:model.live="dateTo"
                    class="w-full rounded-lg border border-(--ui-border-strong) px-3 py-2 text-sm"
                >

            </div>

        </div>



        {{-- زر مسح الفلاتر --}}

        @if(
            $search ||
            $action ||
            $modelType ||
            $dateFrom ||
            $dateTo
        )

            <div class="mt-3">

                <button
                    type="button"
                    wire:click="resetFilters"
                    class="rounded-lg bg-(--ui-surface-sunken) px-4 py-2 text-sm font-medium text-(--ui-text-secondary) hover:bg-(--ui-border)"
                >
                    مسح الفلاتر
                </button>

            </div>

        @endif

    </div>



    {{-- ========================================================= --}}
    {{-- الجدول --}}
    {{-- ========================================================= --}}

    <div class="overflow-hidden rounded-lg border border-wp-border bg-(--ui-surface) shadow-sm">

        <div class="overflow-x-auto">

            <div class="app-table-scroll" role="region" aria-label="جدول البيانات — اسحب لعرض بقية الأعمدة" tabindex="0">

            <table class="min-w-full text-right text-sm">

                <thead data-wp-table-head class="bg-wp-navy text-xs font-bold text-white">

                    <tr>

                        <th class="whitespace-nowrap px-4 py-3 font-semibold">
                            #
                        </th>

                        <th class="whitespace-nowrap px-4 py-3 font-semibold">
                            المستخدم
                        </th>

                        <th class="whitespace-nowrap px-4 py-3 font-semibold">
                            العملية
                        </th>

                        <th class="whitespace-nowrap px-4 py-3 font-semibold">
                            النوع
                        </th>

                        <th class="whitespace-nowrap px-4 py-3 font-semibold">
                            رقم السجل
                        </th>

                        <th class="whitespace-nowrap px-4 py-3 font-semibold">
                            التاريخ
                        </th>

                        <th class="whitespace-nowrap px-4 py-3 font-semibold">
                            التفاصيل
                        </th>

                    </tr>

                </thead>



                <tbody class="divide-y divide-(--ui-border)">

                    @forelse($this->logs as $log)

                        <tr data-search-option
                            wire:key="audit-log-{{ $log->id }}"
                            class="hover:bg-(--ui-surface-alt)"
                        >


                            {{-- ID --}}

                            <td class="px-4 py-3 text-(--ui-text-muted)">

                                {{ $log->id }}

                            </td>



                            {{-- المستخدم --}}

                            <td class="px-4 py-3">

                                <div class="font-medium text-(--ui-text)">

                                    {{ $log->user?->name ?? 'النظام' }}

                                </div>

                                @if($log->user?->email)

                                    <div class="text-xs text-(--ui-text-muted)">

                                        {{ $log->user->email }}

                                    </div>

                                @endif

                            </td>



                            {{-- العملية --}}

                            <td class="px-4 py-3">

                                <span
                                    class="inline-flex rounded-full px-3 py-1 text-xs font-semibold {{ $this->getActionClass($log->action) }}"
                                >

                                    {{ $this->getActionLabel($log->action) }}

                                </span>

                            </td>



                            {{-- النوع --}}

                            <td class="px-4 py-3 text-(--ui-text-secondary)">

                                {{ $this->getModelName($log->subject_type) }}

                            </td>



                            {{-- رقم السجل --}}

                            <td class="px-4 py-3 font-mono text-(--ui-text-secondary)">

                                #{{ $log->subject_id }}

                            </td>



                            {{-- التاريخ --}}

                            <td class="whitespace-nowrap px-4 py-3 text-(--ui-text-secondary)">

                                {{ $log->created_at?->format('Y-m-d') }}

                                <div class="text-xs text-(--ui-text-muted)">

                                    {{ $log->created_at?->format('H:i:s') }}

                                </div>

                            </td>



                            {{-- التفاصيل --}}

                            <td class="px-4 py-3">

                                <button
                                    type="button"
                                    data-search-open wire:click="showDetails({{ $log->id }})"
                                    class="rounded-lg bg-(--ui-surface-sunken) px-3 py-2 text-xs font-medium text-(--ui-text-secondary) hover:bg-(--ui-border)"
                                >

                                    عرض التفاصيل

                                </button>

                            </td>

                        </tr>


                    @empty

                        <tr>

                            <td
                                colspan="7"
                                class="px-4 py-12 text-center text-(--ui-text-muted)"
                            >

                                لا توجد عمليات مسجلة

                            </td>

                        </tr>

                    @endforelse

                </tbody>

            </table>
            </div>

        </div>



        {{-- Pagination --}}

        @if($this->logs->hasPages())

            <div class="border-t border-(--ui-border) px-4 py-3">

                {{ $this->logs->links() }}

            </div>

        @endif

    </div>



    {{-- ========================================================= --}}
    {{-- نافذة التفاصيل --}}
    {{-- ========================================================= --}}

    @if($this->selectedLog)

        <div
            class="app-modal-overlay fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
            wire:click.self="closeDetails"
        >

            <div
                class="max-h-[90vh] w-full max-w-3xl overflow-y-auto rounded-lg bg-(--ui-surface) shadow-2xl"
            >


                {{-- Header --}}

                <div class="flex items-center justify-between border-b px-5 py-4">

                    <div>

                        <h2 class="text-lg font-bold text-(--ui-text)">
                            تفاصيل العملية
                        </h2>

                        <p class="text-xs text-(--ui-text-muted)">
                            سجل رقم #{{ $this->selectedLog->id }}
                        </p>

                    </div>


                    <button
                        type="button"
                        wire:click="closeDetails"
                        class="rounded-lg px-3 py-2 text-xl text-(--ui-text-muted) hover:bg-(--ui-surface-sunken)"
                    >

                        ×

                    </button>

                </div>



                {{-- معلومات العملية --}}

                <div class="grid grid-cols-1 gap-4 p-5 md:grid-cols-2">


                    {{-- المستخدم --}}

                    <div class="rounded-lg bg-(--ui-surface-alt) p-4">

                        <div class="text-xs text-(--ui-text-muted)">
                            المستخدم
                        </div>

                        <div class="mt-1 font-semibold text-(--ui-text)">

                            {{ $this->selectedLog->user?->name ?? 'النظام' }}

                        </div>

                    </div>



                    {{-- العملية --}}

                    <div class="rounded-lg bg-(--ui-surface-alt) p-4">

                        <div class="text-xs text-(--ui-text-muted)">
                            العملية
                        </div>

                        <div class="mt-1">

                            <span
                                class="inline-flex rounded-full px-3 py-1 text-xs font-semibold {{ $this->getActionClass($this->selectedLog->action) }}"
                            >

                                {{ $this->getActionLabel($this->selectedLog->action) }}

                            </span>

                        </div>

                    </div>



                    {{-- النوع --}}

                    <div class="rounded-lg bg-(--ui-surface-alt) p-4">

                        <div class="text-xs text-(--ui-text-muted)">
                            نوع السجل
                        </div>

                        <div class="mt-1 font-semibold text-(--ui-text)">

                            {{ $this->getModelName($this->selectedLog->subject_type) }}

                        </div>

                    </div>



                    {{-- رقم السجل --}}

                    <div class="rounded-lg bg-(--ui-surface-alt) p-4">

                        <div class="text-xs text-(--ui-text-muted)">
                            رقم السجل
                        </div>

                        <div class="mt-1 font-mono font-semibold text-(--ui-text)">

                            #{{ $this->selectedLog->subject_id }}

                        </div>

                    </div>



                    {{-- التاريخ --}}

                    <div class="rounded-lg bg-(--ui-surface-alt) p-4 md:col-span-2">

                        <div class="text-xs text-(--ui-text-muted)">
                            التاريخ
                        </div>

                        <div class="mt-1 font-semibold text-(--ui-text)">

                            {{ $this->selectedLog->created_at?->format('Y-m-d H:i:s') }}

                        </div>

                    </div>

                </div>



                {{-- ================================================= --}}
                {{-- التغييرات --}}
                {{-- ================================================= --}}

                <div class="px-5 pb-5">

                    <h3 class="mb-3 text-base font-bold text-(--ui-text)">
                        التغييرات
                    </h3>


                    @php

                        $oldValues = $this->selectedLog->old_values ?? [];

                        $newValues = $this->selectedLog->new_values ?? [];


                        if (is_string($oldValues)) {

                            $oldValues =
                                json_decode(
                                    $oldValues,
                                    true
                                ) ?? [];

                        }


                        if (is_string($newValues)) {

                            $newValues =
                                json_decode(
                                    $newValues,
                                    true
                                ) ?? [];

                        }


                        $oldValues = is_array($oldValues)
                            ? $oldValues
                            : [];


                        $newValues = is_array($newValues)
                            ? $newValues
                            : [];


                        $keys = collect(
                            array_keys($oldValues)
                        )
                        ->merge(
                            array_keys($newValues)
                        )
                        ->unique()
                        ->values();

                    @endphp



                    @if($keys->count())

                        <div class="overflow-hidden rounded-lg border border-wp-border">

                            <div class="app-table-scroll" role="region" aria-label="جدول البيانات — اسحب لعرض بقية الأعمدة" tabindex="0">

                            <table class="min-w-full text-right text-sm">

                                <thead data-wp-table-head class="bg-wp-navy text-xs font-bold text-white">

                                    <tr>

                                        <th class="px-4 py-3 font-semibold text-white">
                                            الحقل
                                        </th>

                                        <th class="px-4 py-3 font-semibold text-white">
                                            القيمة القديمة
                                        </th>

                                        <th class="px-4 py-3 font-semibold text-white">
                                            القيمة الجديدة
                                        </th>

                                    </tr>

                                </thead>



                                <tbody class="divide-y divide-(--ui-border)">

                                    @foreach($keys as $key)

                                        @php

                                            $oldValue =
                                                $oldValues[$key] ?? null;

                                            $newValue =
                                                $newValues[$key] ?? null;


                                            if (is_array($oldValue)) {

                                                $oldValue =
                                                    json_encode(
                                                        $oldValue,
                                                        JSON_UNESCAPED_UNICODE |
                                                        JSON_PRETTY_PRINT
                                                    );

                                            }


                                            if (is_array($newValue)) {

                                                $newValue =
                                                    json_encode(
                                                        $newValue,
                                                        JSON_UNESCAPED_UNICODE |
                                                        JSON_PRETTY_PRINT
                                                    );

                                            }

                                        @endphp


                                        <tr>


                                            {{-- الحقل --}}

                                            <td class="px-4 py-3 font-medium text-(--ui-text-secondary)">

                                                {{ $key }}

                                            </td>



                                            {{-- القديم --}}

                                            <td class="break-all px-4 py-3 text-(--ui-danger-text)">

                                                {{ $oldValue ?? '—' }}

                                            </td>



                                            {{-- الجديد --}}

                                            <td class="break-all px-4 py-3 text-(--ui-success-text)">

                                                {{ $newValue ?? '—' }}

                                            </td>


                                        </tr>

                                    @endforeach

                                </tbody>

                            </table>
                            </div>

                        </div>


                    @else

                        <div class="rounded-lg bg-(--ui-surface-alt) p-5 text-center text-sm text-(--ui-text-muted)">

                            لا توجد تفاصيل تغييرات لهذا السجل.

                        </div>

                    @endif

                </div>



                {{-- Footer --}}

                <div class="flex justify-end border-t bg-(--ui-surface-alt) px-5 py-4">

                    <button
                        type="button"
                        wire:click="closeDetails"
                        class="rounded-lg bg-(--ui-primary) px-5 py-2 text-sm font-medium text-white hover:bg-(--ui-primary-hover)"
                    >

                        إغلاق

                    </button>

                </div>

            </div>

        </div>

    @endif

</div>
</flux:main>
