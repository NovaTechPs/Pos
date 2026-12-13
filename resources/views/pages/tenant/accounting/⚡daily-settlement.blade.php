<?php

namespace App\Livewire;

use Livewire\Component;
use App\Models\Shift;
use App\Models\Order;
use App\Models\DailySettlement;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

new class extends Component
{
    /*
    |--------------------------------------------------------------------------
    | State
    |--------------------------------------------------------------------------
    */

    public string $date = '';

    public float $total_sales = 0.0;
    public float $total_returns = 0.0;

    public float $expected_cash = 0.0;
    public float $actual_cash = 0.0;
    public float $difference = 0.0;

    public string $notes = '';

    public int $open_shifts_count = 0;
    public int $closed_shifts_count = 0;

    public bool $is_settled = false;

    public ?DailySettlement $existingSettlement = null;

    /**
     * شيفتات اليوم للمراجعة.
     */
    public $dayShifts = [];

    /**
     * رسائل الواجهة.
     */
    public ?string $errorMessage = null;
    public ?string $successMessage = null;


    /*
    |--------------------------------------------------------------------------
    | Lifecycle
    |--------------------------------------------------------------------------
    */

    public function mount(): void
    {
        $this->date = now()->toDateString();

        $this->loadData();
    }


    /*
    |--------------------------------------------------------------------------
    | Tenant / Branch
    |--------------------------------------------------------------------------
    */

    protected function getTenantId(): ?int
    {
        $user = Auth::user();

        return session('active_tenant_id')
            ?? $user?->tenant_id;
    }

    protected function getBranchId(): ?int
    {
        $user = Auth::user();

        return session('active_branch_id')
            ?? $user?->branch_id;
    }


    /*
    |--------------------------------------------------------------------------
    | Date
    |--------------------------------------------------------------------------
    */

    public function updatedDate(): void
    {
        $this->clearMessages();

        $this->loadData();
    }


    /*
    |--------------------------------------------------------------------------
    | Load Daily Data
    |--------------------------------------------------------------------------
    */

    public function loadData(): void
    {
        $tenantId = $this->getTenantId();
        $branchId = $this->getBranchId();

        /*
        |--------------------------------------------------------------------------
        | Validate Tenant
        |--------------------------------------------------------------------------
        */

        if (!$tenantId) {
            $this->resetDailyState();

            $this->errorMessage = 'تعذر تحديد المؤسسة الحالية.';

            return;
        }

        /*
        |--------------------------------------------------------------------------
        | Validate Branch
        |--------------------------------------------------------------------------
        */

        if (!$branchId) {
            $this->resetDailyState();

            $this->errorMessage = 'تعذر تحديد الفرع الحالي.';

            return;
        }

        /*
        |--------------------------------------------------------------------------
        | Load Today's Shifts
        |--------------------------------------------------------------------------
        */

        $this->dayShifts = Shift::query()
            ->with('user')
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->whereDate('opened_at', $this->date)
            ->latest('opened_at')
            ->get();

        /*
        |--------------------------------------------------------------------------
        | Existing Settlement
        |--------------------------------------------------------------------------
        */

        $this->existingSettlement = DailySettlement::query()
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->whereDate('settlement_date', $this->date)
            ->first();

        /*
        |--------------------------------------------------------------------------
        | Already Settled
        |--------------------------------------------------------------------------
        */

        if ($this->existingSettlement) {
            $this->loadExistingSettlement();

            return;
        }

        /*
        |--------------------------------------------------------------------------
        | Fresh Day
        |--------------------------------------------------------------------------
        */

        $this->is_settled = false;

        /*
        |--------------------------------------------------------------------------
        | Open / Closed Shifts
        |--------------------------------------------------------------------------
        */

        $openShifts = $this->dayShifts
            ->where('status', 'open');

        $closedShifts = $this->dayShifts
            ->where('status', 'closed');

        $this->open_shifts_count = $openShifts->count();
        $this->closed_shifts_count = $closedShifts->count();

        /*
        |--------------------------------------------------------------------------
        | Closed Shift IDs
        |--------------------------------------------------------------------------
        */

        $closedShiftIds = $closedShifts
            ->pluck('id')
            ->values()
            ->all();

        /*
        |--------------------------------------------------------------------------
        | Sales / Returns
        |--------------------------------------------------------------------------
        |
        | نعتمد Orders كمصدر أساسي للمبيعات والمرتجعات.
        |
        */

        $this->total_sales = 0.0;
        $this->total_returns = 0.0;

        if (!empty($closedShiftIds)) {

            $this->total_sales = (float) Order::query()
                ->whereIn('shift_id', $closedShiftIds)
                ->where('type', 'pos')
                ->where('status', 'completed')
                ->sum('total');

            $this->total_returns = abs((float) Order::query()
                ->whereIn('shift_id', $closedShiftIds)
                ->where('type', 'return')
                ->where('status', 'completed')
                ->sum('total'));
        }

        /*
        |--------------------------------------------------------------------------
        | Expected Cash
        |--------------------------------------------------------------------------
        |
        | حسب الهيكل الحالي:
        | expected_cash = مجموع actual_cash للشيفتات المغلقة.
        |
        */

        $this->expected_cash = (float) $closedShifts
            ->sum('actual_cash');

        /*
        |--------------------------------------------------------------------------
        | Default Actual Cash
        |--------------------------------------------------------------------------
        |
        | عند فتح يوم غير معتمد:
        | نبدأ من المتوقع، والمستخدم يستطيع تعديله.
        |
        */

        $this->actual_cash = $this->expected_cash;

        /*
        |--------------------------------------------------------------------------
        | Difference
        |--------------------------------------------------------------------------
        */

        $this->calculateDifference();
    }


    /*
    |--------------------------------------------------------------------------
    | Load Existing Settlement
    |--------------------------------------------------------------------------
    */

    protected function loadExistingSettlement(): void
    {
        if (!$this->existingSettlement) {
            return;
        }

        $this->is_settled = true;

        /*
        |--------------------------------------------------------------------------
        | Saved Sales
        |--------------------------------------------------------------------------
        */

        $this->total_sales = (float) (
            $this->existingSettlement->total_sales ?? 0
        );

        /*
        |--------------------------------------------------------------------------
        | Saved Returns
        |--------------------------------------------------------------------------
        */

        $this->total_returns = (float) (
            $this->existingSettlement->total_returns ?? 0
        );

        /*
        |--------------------------------------------------------------------------
        | Expected Cash
        |--------------------------------------------------------------------------
        |
        | ندعم expected_cash الجديد،
        | ونرجع إلى total_cash للتوافق مع الهيكل القديم.
        |
        */

        $this->expected_cash = (float) (
            $this->existingSettlement->expected_cash
            ?? $this->existingSettlement->total_cash
            ?? 0
        );

        /*
        |--------------------------------------------------------------------------
        | Actual Cash
        |--------------------------------------------------------------------------
        */

        $this->actual_cash = (float) (
            $this->existingSettlement->actual_cash
            ?? $this->existingSettlement->total_cash
            ?? 0
        );

        /*
        |--------------------------------------------------------------------------
        | Difference
        |--------------------------------------------------------------------------
        */

        $this->difference = (float) (
            $this->existingSettlement->cash_difference
            ?? (
                $this->actual_cash - $this->expected_cash
            )
        );

        /*
        |--------------------------------------------------------------------------
        | Notes
        |--------------------------------------------------------------------------
        */

        $this->notes = (string) (
            $this->existingSettlement->notes ?? ''
        );

        /*
        |--------------------------------------------------------------------------
        | Counts
        |--------------------------------------------------------------------------
        */

        $this->open_shifts_count = 0;

        $this->closed_shifts_count = $this->dayShifts
            ->where('status', 'closed')
            ->count();
    }


    /*
    |--------------------------------------------------------------------------
    | Actual Cash
    |--------------------------------------------------------------------------
    */

    public function updatedActualCash(): void
    {
        if ($this->is_settled) {
            return;
        }

        $this->calculateDifference();
    }


    /*
    |--------------------------------------------------------------------------
    | Difference Calculation
    |--------------------------------------------------------------------------
    */

    public function calculateDifference(): void
    {
        $this->difference =
            round(
                (float) $this->actual_cash
                - (float) $this->expected_cash,
                2
            );
    }


    /*
    |--------------------------------------------------------------------------
    | Save Settlement
    |--------------------------------------------------------------------------
    */

    public function saveSettlement(): void
    {
        $this->clearMessages();

        /*
        |--------------------------------------------------------------------------
        | Already Settled
        |--------------------------------------------------------------------------
        */

        if ($this->is_settled) {
            $this->errorMessage =
                'هذه اليومية معتمدة مسبقًا ولا يمكن اعتمادها مرة أخرى.';

            return;
        }

        /*
        |--------------------------------------------------------------------------
        | User
        |--------------------------------------------------------------------------
        */

        $user = Auth::user();

        if (!$user) {
            $this->errorMessage =
                'تعذر تحديد المستخدم الحالي.';

            return;
        }

        /*
        |--------------------------------------------------------------------------
        | Tenant / Branch
        |--------------------------------------------------------------------------
        */

        $tenantId = $this->getTenantId();
        $branchId = $this->getBranchId();
        $userId = $user->id;

        if (!$tenantId) {
            $this->errorMessage =
                'تعذر تحديد المؤسسة الحالية.';

            return;
        }

        if (!$branchId) {
            $this->errorMessage =
                'تعذر تحديد الفرع الحالي.';

            return;
        }

        /*
        |--------------------------------------------------------------------------
        | Validate Actual Cash
        |--------------------------------------------------------------------------
        */

        if ($this->actual_cash < 0) {
            $this->errorMessage =
                'المبلغ الفعلي لا يمكن أن يكون سالبًا.';

            return;
        }

        /*
        |--------------------------------------------------------------------------
        | Recheck Open Shifts
        |--------------------------------------------------------------------------
        |
        | مهم جدًا: لا نعتمد على الرقم المحمل في الواجهة فقط.
        |
        */

        $this->open_shifts_count = Shift::query()
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->whereDate('opened_at', $this->date)
            ->where('status', 'open')
            ->count();

        if ($this->open_shifts_count > 0) {
            $this->errorMessage =
                "تعذر اعتماد اليومية! يوجد {$this->open_shifts_count} شيفت مفتوح، يرجى إغلاقه أولًا.";

            return;
        }

        /*
        |--------------------------------------------------------------------------
        | Transaction
        |--------------------------------------------------------------------------
        */

        try {

            DB::transaction(function () use (
                $tenantId,
                $branchId,
                $userId
            ) {

                /*
                |--------------------------------------------------------------------------
                | Prevent Duplicate Settlement
                |--------------------------------------------------------------------------
                */

                $existing = DailySettlement::query()
                    ->where('tenant_id', $tenantId)
                    ->where('branch_id', $branchId)
                    ->whereDate('settlement_date', $this->date)
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    throw new \RuntimeException(
                        'هذه اليومية تم اعتمادها مسبقًا.'
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Lock Closed Shifts
                |--------------------------------------------------------------------------
                */

                $closedShifts = Shift::query()
                    ->where('tenant_id', $tenantId)
                    ->where('branch_id', $branchId)
                    ->whereDate('opened_at', $this->date)
                    ->where('status', 'closed')
                    ->lockForUpdate()
                    ->get();

                /*
                |--------------------------------------------------------------------------
                | Recalculate Inside Transaction
                |--------------------------------------------------------------------------
                */

                $closedShiftIds = $closedShifts
                    ->pluck('id')
                    ->values()
                    ->all();

                $totalSales = 0.0;
                $totalReturns = 0.0;

                if (!empty($closedShiftIds)) {

                    $totalSales = (float) Order::query()
                        ->whereIn('shift_id', $closedShiftIds)
                        ->where('type', 'pos')
                        ->where('status', 'completed')
                        ->sum('total');

                    $totalReturns = abs((float) Order::query()
                        ->whereIn('shift_id', $closedShiftIds)
                        ->where('type', 'return')
                        ->where('status', 'completed')
                        ->sum('total'));
                }

                $expectedCash = (float) $closedShifts
                    ->sum('actual_cash');

                $actualCash = round(
                    (float) $this->actual_cash,
                    2
                );

                $difference = round(
                    $actualCash - $expectedCash,
                    2
                );

                /*
                |--------------------------------------------------------------------------
                | Create Settlement
                |--------------------------------------------------------------------------
                */

                $settlement = DailySettlement::create([
                    'tenant_id'          => $tenantId,
                    'branch_id'          => $branchId,
                    'closed_by'          => $userId,
                    'settlement_date'    => $this->date,

                    'total_sales'        => $totalSales,
                    'total_returns'      => $totalReturns,

                    /*
                    |--------------------------------------------------------------------------
                    | Financial Values
                    |--------------------------------------------------------------------------
                    */

                    'expected_cash'      => $expectedCash,
                    'actual_cash'        => $actualCash,
                    'cash_difference'    => $difference,

                    /*
                    | التوافق مع العمود القديم إن كان موجودًا.
                    */
                    'total_cash'         => $actualCash,

                    'total_card'         => 0.00,

                    'total_shifts_count' => $closedShifts->count(),

                    'closed_at'          => now(),

                    'notes'              => trim($this->notes) ?: null,
                ]);

                /*
                |--------------------------------------------------------------------------
                | Link Closed Shifts
                |--------------------------------------------------------------------------
                */

                if ($closedShifts->isNotEmpty()) {

                    Shift::query()
                        ->whereIn(
                            'id',
                            $closedShifts->pluck('id')
                        )
                        ->whereNull('daily_settlement_id')
                        ->update([
                            'daily_settlement_id' => $settlement->id,
                        ]);
                }

                /*
                |--------------------------------------------------------------------------
                | Update Component State
                |--------------------------------------------------------------------------
                */

                $this->existingSettlement = $settlement;

                $this->total_sales = $totalSales;
                $this->total_returns = $totalReturns;

                $this->expected_cash = $expectedCash;
                $this->actual_cash = $actualCash;
                $this->difference = $difference;

                $this->closed_shifts_count =
                    $closedShifts->count();

                $this->open_shifts_count = 0;

                $this->is_settled = true;
            });

            /*
            |--------------------------------------------------------------------------
            | Success
            |--------------------------------------------------------------------------
            */

            $this->successMessage =
                'تم اعتماد اليومية وحفظ التسوية المالية وربط الشيفتات بنجاح.';

        } catch (\RuntimeException $e) {

            $this->errorMessage = $e->getMessage();

        } catch (\Throwable $e) {

            report($e);

            $this->errorMessage =
                'حدث خطأ أثناء اعتماد اليومية. يرجى المحاولة مرة أخرى.';
        }
    }


    /*
    |--------------------------------------------------------------------------
    | Reset
    |--------------------------------------------------------------------------
    */

    protected function resetDailyState(): void
    {
        $this->dayShifts = [];

        $this->existingSettlement = null;

        $this->total_sales = 0.0;
        $this->total_returns = 0.0;

        $this->expected_cash = 0.0;
        $this->actual_cash = 0.0;
        $this->difference = 0.0;

        $this->open_shifts_count = 0;
        $this->closed_shifts_count = 0;

        $this->is_settled = false;

        $this->notes = '';
    }


    /*
    |--------------------------------------------------------------------------
    | Messages
    |--------------------------------------------------------------------------
    */

    protected function clearMessages(): void
    {
        $this->errorMessage = null;
        $this->successMessage = null;
    }


    /*
    |--------------------------------------------------------------------------
    | Render
    |--------------------------------------------------------------------------
    */

    public function render()
    {
        return $this->view()->layout('layouts::tenant');
    }
};
?>

<flux:main class="space-y-6">

    <div
        class="min-h-screen bg-(--ui-surface-sunken) p-3 font-sans select-none sm:p-4 md:p-6"
    >

        <div class="mx-auto max-w-6xl space-y-4">


            {{-- ========================================================= --}}
            {{-- Header --}}
            {{-- ========================================================= --}}

            <div
                class="overflow-hidden rounded-lg border border-(--ui-border) bg-(--ui-surface) shadow-sm"
            >

                <div
                    class="flex flex-col gap-4 p-4 sm:flex-row sm:items-center sm:justify-between md:p-5"
                >

                    <div class="min-w-0">

                        <div class="flex items-center gap-2">

                            <div
                                class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-(--ui-primary-soft) text-xl"
                            >
                                📑
                            </div>

                            <div class="min-w-0">

                                <h1
                                    class="truncate text-base font-black text-(--ui-text) sm:text-lg"
                                >
                                    التسوية وإغلاق اليومية المالية
                                </h1>

                                <p class="mt-0.5 text-[11px] leading-5 text-(--ui-text-muted) sm:text-xs">
                                    مراجعة الشيفتات ومطابقة النقد واعتماد اليومية المالية.
                                </p>

                            </div>

                        </div>

                    </div>


                    {{-- Date --}}

                    <div
                        class="flex w-full items-center gap-2 rounded-xl border border-(--ui-border) bg-(--ui-surface-alt) p-2 sm:w-auto"
                    >

                        <div
                            class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-(--ui-surface) text-sm shadow-sm"
                        >
                            📅
                        </div>

                        <div class="min-w-0 flex-1 sm:flex-none">

                            <label
                                class="mb-0.5 block text-[10px] font-bold text-(--ui-text-muted)"
                            >
                                تاريخ اليومية
                            </label>

                            <input
                                type="date"
                                wire:model.live="date"
                                @disabled($is_settled)
                                class="w-full border-0 bg-transparent p-0 text-xs font-black font-mono text-(--ui-text) outline-none focus:ring-0 disabled:cursor-not-allowed disabled:opacity-60 sm:w-32"
                            >

                        </div>

                    </div>

                </div>

            </div>


            {{-- ========================================================= --}}
            {{-- Alerts --}}
            {{-- ========================================================= --}}

            @if ($errorMessage)

                <div
                    class="flex items-start gap-3 rounded-lg border border-(--ui-danger)/30 bg-(--ui-danger-soft) p-3.5 text-xs text-(--ui-danger-text) shadow-sm"
                    role="alert"
                >

                    <div
                        class="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-(--ui-danger-soft)"
                    >
                        ⚠️
                    </div>

                    <div class="min-w-0 flex-1">

                        <div class="font-black">
                            تعذر تنفيذ العملية
                        </div>

                        <div class="mt-0.5 leading-5">
                            {{ $errorMessage }}
                        </div>

                    </div>

                    <button
                        type="button"
                        wire:click="$set('errorMessage', null)"
                        class="shrink-0 rounded-lg p-1 text-(--ui-danger-text) transition hover:bg-(--ui-danger-soft)"
                        aria-label="إغلاق"
                    >
                        ✕
                    </button>

                </div>

            @endif


            @if ($successMessage)

                <div
                    class="flex items-start gap-3 rounded-lg border border-(--ui-success)/30 bg-(--ui-success-soft) p-3.5 text-xs text-(--ui-success-text) shadow-sm"
                    role="alert"
                >

                    <div
                        class="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-(--ui-success-soft)"
                    >
                        ✓
                    </div>

                    <div class="min-w-0 flex-1">

                        <div class="font-black">
                            تمت العملية بنجاح
                        </div>

                        <div class="mt-0.5 leading-5">
                            {{ $successMessage }}
                        </div>

                    </div>

                    <button
                        type="button"
                        wire:click="$set('successMessage', null)"
                        class="shrink-0 rounded-lg p-1 text-(--ui-success-text) transition hover:bg-(--ui-success-soft)"
                        aria-label="إغلاق"
                    >
                        ✕
                    </button>

                </div>

            @endif


            {{-- ========================================================= --}}
            {{-- Settled Banner --}}
            {{-- ========================================================= --}}

            @if ($is_settled)

                <div
                    class="overflow-hidden rounded-lg bg-(--ui-success) text-white shadow-sm"
                >

                    <div
                        class="flex flex-col gap-3 p-4 sm:flex-row sm:items-center sm:justify-between"
                    >

                        <div class="flex items-start gap-3">

                            <div
                                class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-white/15 text-lg"
                            >
                                ✓
                            </div>

                            <div>

                                <div class="text-xs font-black sm:text-sm">
                                    اليومية معتمدة ومغلقة
                                </div>

                                <div class="mt-0.5 text-[10px] text-white/85 sm:text-xs">
                                    تم اعتماد اليومية بتاريخ {{ $date }} ولا يمكن تعديلها.
                                </div>

                            </div>

                        </div>

                        <span
                            class="w-fit rounded-lg bg-(--ui-success-hover) px-3 py-1.5 text-[10px] font-black"
                        >
                            مقفلة
                        </span>

                    </div>

                </div>

            @endif


            {{-- ========================================================= --}}
            {{-- Summary Cards --}}
            {{-- ========================================================= --}}

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">

                {{-- Sales --}}

                <div
                    class="group rounded-lg border border-(--ui-success)/30 bg-(--ui-surface) p-4 shadow-sm transition hover:shadow-md"
                >

                    <div class="flex items-start justify-between">

                        <div>

                            <div class="text-[10px] font-bold text-(--ui-text-muted)">
                                إجمالي المبيعات
                            </div>

                            <div class="mt-2 text-xl font-black font-mono text-(--ui-success-text)">
                                {{ number_format($total_sales, 2) }}
                            </div>

                        </div>

                        <div
                            class="flex h-9 w-9 items-center justify-center rounded-xl bg-(--ui-success-soft) text-sm"
                        >
                            ↗
                        </div>

                    </div>

                    <div class="mt-3 h-1 overflow-hidden rounded-full bg-(--ui-success-soft)">
                        <div class="h-full w-full rounded-full bg-(--ui-success)"></div>
                    </div>

                </div>


                {{-- Returns --}}

                <div
                    class="group rounded-lg border border-(--ui-danger)/30 bg-(--ui-surface) p-4 shadow-sm transition hover:shadow-md"
                >

                    <div class="flex items-start justify-between">

                        <div>

                            <div class="text-[10px] font-bold text-(--ui-text-muted)">
                                إجمالي المرتجعات
                            </div>

                            <div class="mt-2 text-xl font-black font-mono text-(--ui-danger-text)">
                                {{ number_format($total_returns, 2) }}
                            </div>

                        </div>

                        <div
                            class="flex h-9 w-9 items-center justify-center rounded-xl bg-(--ui-danger-soft) text-sm"
                        >
                            ↙
                        </div>

                    </div>

                    <div class="mt-3 h-1 overflow-hidden rounded-full bg-(--ui-danger-soft)">
                        <div class="h-full w-full rounded-full bg-(--ui-danger)"></div>
                    </div>

                </div>


                {{-- Expected Cash --}}

                <div
                    class="group rounded-lg border border-(--ui-primary)/30 bg-(--ui-primary-soft)/50 p-4 shadow-sm transition hover:shadow-md"
                >

                    <div class="flex items-start justify-between">

                        <div>

                            <div class="text-[10px] font-bold text-(--ui-primary-text)">
                                النقد المتوقع بالخزينة
                            </div>

                            <div class="mt-2 text-xl font-black font-mono text-(--ui-primary-text)">
                                {{ number_format($expected_cash, 2) }}
                            </div>

                        </div>

                        <div
                            class="flex h-9 w-9 items-center justify-center rounded-xl bg-(--ui-surface) text-sm shadow-sm"
                        >
                            💰
                        </div>

                    </div>

                    <div class="mt-3 h-1 overflow-hidden rounded-full bg-(--ui-primary-soft)">
                        <div class="h-full w-full rounded-full bg-(--ui-primary)"></div>
                    </div>

                </div>

            </div>


            {{-- ========================================================= --}}
            {{-- Settlement Card --}}
            {{-- ========================================================= --}}

            <div
                class="overflow-hidden rounded-lg border border-(--ui-border) bg-(--ui-surface) shadow-sm"
            >

                {{-- Card Header --}}

                <div
                    class="border-b border-(--ui-border) bg-(--ui-surface-alt)/70 px-4 py-3 md:px-5"
                >

                    <div class="flex items-center justify-between gap-3">

                        <div>

                            <h2 class="text-sm font-black text-(--ui-text)">
                                مطابقة الخزينة
                            </h2>

                            <p class="mt-0.5 text-[10px] text-(--ui-text-muted)">
                                أدخل النقد الفعلي ليتم احتساب العجز أو الزيادة.
                            </p>

                        </div>

                        @if ($closed_shifts_count > 0)

                            <span
                                class="shrink-0 rounded-lg bg-(--ui-surface) px-2.5 py-1.5 text-[10px] font-bold text-(--ui-text-secondary) shadow-sm ring-1 ring-(--ui-border)"
                            >
                                {{ $closed_shifts_count }} شيفت مغلق
                            </span>

                        @endif

                    </div>

                </div>


                {{-- Card Body --}}

                <div class="space-y-5 p-4 md:p-5">

                    {{-- Open Shifts Warning --}}

                    @if ($open_shifts_count > 0)

                        <div
                            class="flex items-start gap-3 rounded-xl border border-(--ui-warning)/30 bg-(--ui-warning-soft) p-3"
                        >

                            <div
                                class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-(--ui-warning-soft)"
                            >
                                ⚠️
                            </div>

                            <div>

                                <div class="text-xs font-black text-(--ui-warning-text)">
                                    لا يمكن اعتماد اليومية الآن
                                </div>

                                <div class="mt-0.5 text-[10px] leading-5 text-(--ui-warning-text)">
                                    يوجد {{ $open_shifts_count }} شيفت مفتوح.
                                    يجب إغلاق جميع الشيفتات أولًا.
                                </div>

                            </div>

                        </div>

                    @endif


                    <div class="grid grid-cols-1 gap-5 lg:grid-cols-2">

                        {{-- Actual Cash --}}

                        <div>

                            <div class="mb-2 flex items-center justify-between">

                                <label
                                    class="text-xs font-black text-(--ui-text-secondary)"
                                >
                                    النقد الفعلي المستلم
                                </label>

                                <span
                                    class="text-[10px] font-medium text-(--ui-text-muted)"
                                >
                                    المبلغ الموجود فعليًا بالخزينة
                                </span>

                            </div>

                            <div class="relative">

                                <input
                                    type="number"
                                    min="0"
                                    step="0.01"
                                    wire:model.live.debounce.300ms="actual_cash"
                                    @disabled($is_settled)
                                    class="w-full rounded-lg border border-(--ui-border-strong) bg-(--ui-surface-alt) px-4 py-4 pl-16 text-center text-2xl font-black font-mono text-(--ui-text) outline-none transition focus:border-(--ui-primary) focus:bg-(--ui-surface) focus:ring-4 focus:ring-(--ui-primary)/30 disabled:cursor-not-allowed disabled:bg-(--ui-surface-sunken) disabled:opacity-70"
                                    inputmode="decimal"
                                >

                                <span
                                    class="absolute left-4 top-1/2 -translate-y-1/2 rounded-lg bg-(--ui-surface) px-2 py-1 text-[10px] font-bold text-(--ui-text-muted) shadow-sm"
                                >
                                    CASH
                                </span>

                            </div>

                            <div class="mt-2 flex items-center justify-between text-[10px]">

                                <span class="text-(--ui-text-muted)">
                                    المتوقع:
                                </span>

                                <span class="font-bold font-mono text-(--ui-primary-text)">
                                    {{ number_format($expected_cash, 2) }}
                                </span>

                            </div>

                        </div>


                        {{-- Difference --}}

                        <div>

                            <div class="mb-2 flex items-center justify-between">

                                <label
                                    class="text-xs font-black text-(--ui-text-secondary)"
                                >
                                    نتيجة المطابقة
                                </label>

                                <span class="text-[10px] text-(--ui-text-muted)">
                                    فعلي − متوقع
                                </span>

                            </div>


                            @if ($difference == 0)

                                <div
                                    class="flex h-[74px] items-center justify-between rounded-lg border border-(--ui-success)/30 bg-(--ui-success-soft) px-4"
                                >

                                    <div class="flex items-center gap-3">

                                        <div
                                            class="flex h-9 w-9 items-center justify-center rounded-xl bg-(--ui-success-soft) text-(--ui-success-text)"
                                        >
                                            ✓
                                        </div>

                                        <div>

                                            <div class="text-xs font-black text-(--ui-success-text)">
                                                النقد مطابق
                                            </div>

                                            <div class="text-[10px] text-(--ui-success-text)">
                                                لا يوجد عجز أو زيادة.
                                            </div>

                                        </div>

                                    </div>

                                    <span class="font-black font-mono text-(--ui-success-text)">
                                        0.00
                                    </span>

                                </div>

                            @elseif ($difference < 0)

                                <div
                                    class="flex h-[74px] items-center justify-between rounded-lg border border-(--ui-danger)/30 bg-(--ui-danger-soft) px-4"
                                >

                                    <div class="flex items-center gap-3">

                                        <div
                                            class="flex h-9 w-9 items-center justify-center rounded-xl bg-(--ui-danger-soft)"
                                        >
                                            ⚠️
                                        </div>

                                        <div>

                                            <div class="text-xs font-black text-(--ui-danger-text)">
                                                عجز بالخزينة
                                            </div>

                                            <div class="text-[10px] text-(--ui-danger-text)">
                                                النقد الفعلي أقل من المتوقع.
                                            </div>

                                        </div>

                                    </div>

                                    <div class="text-left">

                                        <div class="text-[9px] text-(--ui-danger-text)">
                                            قيمة العجز
                                        </div>

                                        <div class="font-black font-mono text-(--ui-danger-text)">
                                            {{ number_format(abs($difference), 2) }}
                                        </div>

                                    </div>

                                </div>

                            @else

                                <div
                                    class="flex h-[74px] items-center justify-between rounded-lg border border-(--ui-warning)/30 bg-(--ui-warning-soft) px-4"
                                >

                                    <div class="flex items-center gap-3">

                                        <div
                                            class="flex h-9 w-9 items-center justify-center rounded-xl bg-(--ui-warning-soft)"
                                        >
                                            ↑
                                        </div>

                                        <div>

                                            <div class="text-xs font-black text-(--ui-warning-text)">
                                                زيادة بالخزينة
                                            </div>

                                            <div class="text-[10px] text-(--ui-warning-text)">
                                                النقد الفعلي أكبر من المتوقع.
                                            </div>

                                        </div>

                                    </div>

                                    <div class="text-left">

                                        <div class="text-[9px] text-(--ui-warning-text)">
                                            قيمة الزيادة
                                        </div>

                                        <div class="font-black font-mono text-(--ui-warning-text)">
                                            {{ number_format($difference, 2) }}
                                        </div>

                                    </div>

                                </div>

                            @endif

                        </div>

                    </div>


                    {{-- Notes --}}

                    <div>

                        <div class="mb-2 flex items-center justify-between">

                            <label
                                class="text-xs font-black text-(--ui-text-secondary)"
                            >
                                ملاحظات اليومية
                            </label>

                            <span class="text-[10px] text-(--ui-text-muted)">
                                اختياري
                            </span>

                        </div>

                        <textarea
                            wire:model="notes"
                            rows="3"
                            @disabled($is_settled)
                            maxlength="2000"
                            placeholder="مثال: تم العثور على فرق بسيط وتمت مراجعته مع الكاشير..."
                            class="w-full resize-none rounded-xl border border-(--ui-border) bg-(--ui-surface-alt) p-3 text-xs leading-6 text-(--ui-text-secondary) outline-none transition placeholder:text-(--ui-text-muted) focus:border-(--ui-primary) focus:bg-(--ui-surface) focus:ring-4 focus:ring-(--ui-primary)/30 disabled:cursor-not-allowed disabled:opacity-60"
                        ></textarea>

                    </div>

                </div>


                {{-- Footer --}}

                <div
                    class="flex flex-col gap-3 border-t border-(--ui-border) bg-(--ui-surface-alt) p-4 sm:flex-row sm:items-center sm:justify-between"
                >

                    <div class="text-[10px] leading-5 text-(--ui-text-muted)">

                        @if ($is_settled)

                            <span class="font-bold text-(--ui-success-text)">
                                ✓ تم اعتماد هذه اليومية ولا يمكن تعديلها.
                            </span>

                        @elseif ($open_shifts_count > 0)

                            <span class="font-bold text-(--ui-warning-text)">
                                أغلق الشيفتات المفتوحة أولًا.
                            </span>

                        @else

                            <span>
                                بعد الاعتماد سيتم ربط الشيفتات المغلقة بهذه اليومية.
                            </span>

                        @endif

                    </div>


                    <button
                        type="button"
                        wire:click="saveSettlement"
                        wire:loading.attr="disabled"
                        wire:target="saveSettlement"
                        @disabled($is_settled || $open_shifts_count > 0)
                        class="flex w-full items-center justify-center gap-2 rounded-xl bg-(--ui-primary) px-6 py-3 text-xs font-black text-white shadow-sm transition hover:bg-(--ui-primary-hover) active:scale-[.98] disabled:cursor-not-allowed disabled:bg-slate-300 disabled:text-(--ui-text-muted) sm:w-auto"
                    >

                        <span
                            wire:loading.remove
                            wire:target="saveSettlement"
                        >
                            @if ($is_settled)
                                اليومية معتمدة ومغلقة
                            @else
                                اعتماد وتصفية اليومية
                            @endif
                        </span>

                        <span
                            wire:loading
                            wire:target="saveSettlement"
                            class="flex items-center gap-2"
                        >
                            <svg
                                class="h-4 w-4 animate-spin"
                                viewBox="0 0 24 24"
                                fill="none"
                            >
                                <circle
                                    cx="12"
                                    cy="12"
                                    r="9"
                                    stroke="currentColor"
                                    stroke-width="3"
                                    class="opacity-30"
                                />

                                <path
                                    d="M21 12a9 9 0 0 0-9-9"
                                    stroke="currentColor"
                                    stroke-width="3"
                                    stroke-linecap="round"
                                />
                            </svg>

                            جاري الاعتماد...
                        </span>

                    </button>

                </div>

            </div>


            {{-- ========================================================= --}}
            {{-- Shifts Review --}}
            {{-- ========================================================= --}}

            <div
                class="overflow-hidden rounded-lg border border-(--ui-border) bg-(--ui-surface) shadow-sm"
            >

                {{-- Header --}}

                <div
                    class="flex flex-col gap-2 border-b border-(--ui-border) bg-(--ui-surface) p-4 sm:flex-row sm:items-center sm:justify-between"
                >

                    <div>

                        <div class="flex items-center gap-2">

                            <div
                                class="flex h-8 w-8 items-center justify-center rounded-lg bg-(--ui-surface-sunken)"
                            >
                                🔄
                            </div>

                            <h2 class="text-sm font-black text-(--ui-text)">
                                تفاصيل شيفتات اليوم
                            </h2>

                            <span
                                class="rounded-md bg-(--ui-surface-sunken) px-2 py-1 text-[10px] font-black text-(--ui-text-secondary)"
                            >
                                {{ count($dayShifts) }}
                            </span>

                        </div>

                        <p class="mt-1 text-[10px] text-(--ui-text-muted)">
                            مراجعة حالة كل شيفت قبل اعتماد اليومية.
                        </p>

                    </div>


                    {{-- Status summary --}}

                    <div class="flex items-center gap-2">

                        @if ($open_shifts_count > 0)

                            <span
                                class="rounded-lg bg-(--ui-warning-soft) px-2.5 py-1.5 text-[10px] font-black text-(--ui-warning-text) ring-1 ring-(--ui-warning)/30"
                            >
                                {{ $open_shifts_count }} مفتوح
                            </span>

                        @endif

                        <span
                            class="rounded-lg bg-(--ui-success-soft) px-2.5 py-1.5 text-[10px] font-black text-(--ui-success-text) ring-1 ring-(--ui-success)/30"
                        >
                            {{ $closed_shifts_count }} مغلق
                        </span>

                    </div>

                </div>


                {{-- Table --}}

                <div class="overflow-x-auto">

                    <div class="app-table-scroll" role="region" aria-label="جدول البيانات — اسحب لعرض بقية الأعمدة" tabindex="0">

                    <table class="w-full min-w-[1000px] text-right text-xs">

                        <thead>

                            <tr
                                class="sticky top-0 z-10 border-b border-(--ui-border) bg-(--ui-surface-alt) font-black text-(--ui-text-muted)"
                            >

                                <th class="rounded-r-lg p-3">
                                    الشيفت
                                </th>

                                <th class="p-3">
                                    الموظف / الكاشير
                                </th>

                                <th class="p-3">
                                    الفتح
                                </th>

                                <th class="p-3">
                                    الإغلاق
                                </th>

                                <th class="p-3 text-center">
                                    الحالة
                                </th>

                                <th class="p-3">
                                    الافتتاحي
                                </th>

                                <th class="p-3">
                                    المبيعات
                                </th>

                                <th class="p-3">
                                    المرتجعات
                                </th>

                                <th class="p-3">
                                    الفرق
                                </th>

                                <th class="rounded-l-lg p-3">
                                    النقد الفعلي
                                </th>

                            </tr>

                        </thead>


                        <tbody class="divide-y divide-(--ui-border)">

                            @forelse ($dayShifts as $shift)

                                @php
                                    $shiftDifference = round(
                                        (float) ($shift->difference ?? 0),
                                        2
                                    );
                                @endphp

                                <tr
                                    wire:key="daily-settlement-shift-{{ $shift->id }}"
                                    class="group transition-colors hover:bg-(--ui-surface-alt)"
                                >

                                    {{-- Shift --}}

                                    <td class="p-3">

                                        <span
                                            class="rounded-lg bg-(--ui-surface-sunken) px-2 py-1 font-bold font-mono text-(--ui-text-secondary) group-hover:bg-(--ui-surface)"
                                        >
                                            #{{ $shift->id }}
                                        </span>

                                    </td>


                                    {{-- User --}}

                                    <td class="p-3">

                                        <div class="font-bold text-(--ui-text)">
                                            {{ $shift->user?->name ?? 'غير محدد' }}
                                        </div>

                                    </td>


                                    {{-- Open --}}

                                    <td class="p-3 font-mono text-(--ui-text-muted)">

                                        @if ($shift->opened_at)
                                            {{ \Carbon\Carbon::parse($shift->opened_at)->format('H:i') }}
                                        @else
                                            —
                                        @endif

                                    </td>


                                    {{-- Close --}}

                                    <td class="p-3 font-mono text-(--ui-text-muted)">

                                        @if ($shift->closed_at)
                                            {{ \Carbon\Carbon::parse($shift->closed_at)->format('H:i') }}
                                        @else
                                            —
                                        @endif

                                    </td>


                                    {{-- Status --}}

                                    <td class="p-3 text-center">

                                        @if ($shift->status === 'open')

                                            <span
                                                class="inline-flex items-center gap-1 rounded-lg bg-(--ui-warning-soft) px-2.5 py-1 text-[10px] font-black text-(--ui-warning-text)"
                                            >
                                                <span class="h-1.5 w-1.5 rounded-full bg-(--ui-warning)"></span>
                                                مفتوح
                                            </span>

                                        @elseif ($shift->status === 'closed')

                                            <span
                                                class="inline-flex items-center gap-1 rounded-lg bg-(--ui-success-soft) px-2.5 py-1 text-[10px] font-black text-(--ui-success-text)"
                                            >
                                                <span class="h-1.5 w-1.5 rounded-full bg-(--ui-success)"></span>
                                                مغلق
                                            </span>

                                        @else

                                            <span
                                                class="rounded-lg bg-(--ui-surface-sunken) px-2.5 py-1 text-[10px] font-bold text-(--ui-text-secondary)"
                                            >
                                                {{ $shift->status ?? 'غير معروف' }}
                                            </span>

                                        @endif

                                    </td>


                                    {{-- Opening Cash --}}

                                    <td class="p-3 font-mono text-(--ui-text-secondary)">
                                        {{ number_format((float) ($shift->opening_cash ?? 0), 2) }}
                                    </td>


                                    {{-- Sales --}}

                                    <td class="p-3 font-bold font-mono text-(--ui-success-text)">
                                        {{ number_format((float) ($shift->total_sales ?? 0), 2) }}
                                    </td>


                                    {{-- Returns --}}

                                    <td class="p-3 font-bold font-mono text-(--ui-danger-text)">
                                        {{ number_format((float) ($shift->total_returns ?? 0), 2) }}
                                    </td>


                                    {{-- Difference --}}

                                    <td class="p-3">

                                        @if ($shiftDifference < 0)

                                            <span
                                                class="font-bold font-mono text-(--ui-danger-text)"
                                            >
                                                {{ number_format($shiftDifference, 2) }}
                                            </span>

                                        @elseif ($shiftDifference > 0)

                                            <span
                                                class="font-bold font-mono text-(--ui-warning-text)"
                                            >
                                                +{{ number_format($shiftDifference, 2) }}
                                            </span>

                                        @else

                                            <span
                                                class="font-bold font-mono text-(--ui-text-muted)"
                                            >
                                                0.00
                                            </span>

                                        @endif

                                    </td>


                                    {{-- Actual Cash --}}

                                    <td class="p-3">

                                        <span
                                            class="font-black font-mono text-(--ui-primary-text)"
                                        >
                                            {{ number_format((float) ($shift->actual_cash ?? 0), 2) }}
                                        </span>

                                    </td>

                                </tr>

                            @empty

                                <tr>

                                    <td
                                        colspan="10"
                                        class="p-12 text-center"
                                    >

                                        <div
                                            class="mx-auto flex max-w-xs flex-col items-center"
                                        >

                                            <div
                                                class="flex h-14 w-14 items-center justify-center rounded-lg bg-(--ui-surface-sunken) text-2xl"
                                            >
                                                📭
                                            </div>

                                            <div
                                                class="mt-3 text-xs font-black text-(--ui-text-secondary)"
                                            >
                                                لا توجد شيفتات لهذا التاريخ
                                            </div>

                                            <div
                                                class="mt-1 text-[10px] leading-5 text-(--ui-text-muted)"
                                            >
                                                لم يتم تسجيل أي شيفت بتاريخ
                                                {{ $date }}.
                                            </div>

                                        </div>

                                    </td>

                                </tr>

                            @endforelse

                        </tbody>

                    </table>
                    </div>

                </div>

            </div>


            {{-- ========================================================= --}}
            {{-- Final Financial Snapshot --}}
            {{-- ========================================================= --}}

            @if ($is_settled)

                <div>

                    <div class="mb-3 px-1">

                        <h3 class="text-xs font-black text-(--ui-text-secondary)">
                            ملخص التسوية المعتمدة
                        </h3>

                    </div>

                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">

                        {{-- Expected --}}

                        <div
                            class="rounded-lg border border-(--ui-primary)/30 bg-(--ui-primary-soft) p-4"
                        >

                            <div class="text-[10px] font-bold text-(--ui-primary-text)">
                                النقد المتوقع
                            </div>

                            <div class="mt-1 text-lg font-black font-mono text-(--ui-primary-text)">
                                {{ number_format($expected_cash, 2) }}
                            </div>

                        </div>


                        {{-- Actual --}}

                        <div
                            class="rounded-lg border border-(--ui-success)/30 bg-(--ui-success-soft) p-4"
                        >

                            <div class="text-[10px] font-bold text-(--ui-success-text)">
                                النقد الفعلي
                            </div>

                            <div class="mt-1 text-lg font-black font-mono text-(--ui-success-text)">
                                {{ number_format($actual_cash, 2) }}
                            </div>

                        </div>


                        {{-- Difference --}}

                        <div
                            class="
                                rounded-lg border p-4
                                @if ($difference < 0)
                                    border-(--ui-danger)/30 bg-(--ui-danger-soft)
                                @elseif ($difference > 0)
                                    border-(--ui-warning)/30 bg-(--ui-warning-soft)
                                @else
                                    border-(--ui-border) bg-(--ui-surface-alt)
                                @endif
                            "
                        >

                            <div
                                class="
                                    text-[10px] font-bold
                                    @if ($difference < 0)
                                        text-(--ui-danger-text)
                                    @elseif ($difference > 0)
                                        text-(--ui-warning-text)
                                    @else
                                        text-(--ui-text-secondary)
                                    @endif
                                "
                            >
                                الفرق النهائي
                            </div>

                            <div
                                class="
                                    mt-1 text-lg font-black font-mono
                                    @if ($difference < 0)
                                        text-(--ui-danger-text)
                                    @elseif ($difference > 0)
                                        text-(--ui-warning-text)
                                    @else
                                        text-(--ui-text)
                                    @endif
                                "
                            >
                                @if ($difference > 0)
                                    +{{ number_format($difference, 2) }}
                                @else
                                    {{ number_format($difference, 2) }}
                                @endif
                            </div>

                        </div>

                    </div>

                </div>

            @endif

        </div>

    </div>

</flux:main>
