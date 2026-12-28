<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CasualJob;
use App\Models\Employee;
use App\Models\EmployeeBonus;
use App\Models\EmployeeDeduction;
use App\Models\EmployeeDeparture;
use App\Models\EmployeeLeave;
use App\Models\EmployeePayment;
use App\Models\EmployeePayroll;
use App\Models\EmployeePayrollItem;
use App\Models\PayrollPeriod;
use App\Services\PayrollCalculatorService;
use App\Services\PayrollDesk;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The payroll pages («الموارد البشرية والرواتب») for the apps. */
class PayrollController extends Controller
{
    private const METHODS = 'in:cash,bank_transfer,cheque';

    public function __construct(private PayrollDesk $desk) {}

    public function employees(): JsonResponse
    {
        return response()->json(['employees' => Employee::query()->where('is_active', true)->orderBy('first_name')->get(['id', 'first_name', 'last_name', 'phone'])
            ->map(fn (Employee $employee): array => ['id' => $employee->id, 'name' => $this->name($employee), 'phone' => $employee->phone])->all()]);
    }

    public function ledger(Request $request): JsonResponse
    {
        $data = $request->validate(['employee_id' => ['required', 'integer'], 'month' => ['required', 'date_format:Y-m', 'before_or_equal:'.now()->format('Y-m')]],
            ['month.before_or_equal' => 'اختر الشهر الحالي أو شهرًا سابقًا.']);
        $ledger = $this->desk->ledger(Employee::query()->whereKey($data['employee_id'])->firstOrFail(), $data['month']);
        $shown = ['month', 'daily_rate', 'actual_worked_days', 'paid_leave_days', 'unpaid_absent_days', 'earned_salary', 'bonuses', 'deductions',
            'advances', 'net_due', 'payments', 'carryover_balance', 'remaining'];

        return response()->json(['ledger' => array_intersect_key($ledger, array_flip($shown)) + [
            'employee_name' => $this->name($ledger['employee']),
            'history' => $ledger['history']->map(fn (EmployeePayment $payment): array => ['id' => $payment->id, 'amount' => (float) $payment->amount,
                'date' => $payment->payment_date->toDateString(), 'method' => $payment->payment_method, 'notes' => $payment->notes])->all(),
        ]]);
    }

    public function periods(Request $request): JsonResponse
    {
        $user = $this->staffUser($request);

        return response()->json([
            'periods' => PayrollPeriod::query()->withCount('employeePayrolls')->withSum('employeePayrolls', 'net_salary')->withSum('employeePayrolls', 'paid_amount')
                ->latest('start_date')->latest('id')->get()->map(fn (PayrollPeriod $period): array => $this->presentPeriod($period))->all(),
            'can' => ['create' => $user->can('payroll.create'), 'edit' => $user->can('payroll.edit'), 'pay' => $user->can('payroll.pay')],
        ]);
    }

    public function period(int $period): JsonResponse
    {
        return response()->json($this->shownPeriod($period));
    }

    public function storePeriod(Request $request): JsonResponse
    {
        $data = $request->validate(['title' => ['required', 'string', 'max:255'], 'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date']]);
        $period = PayrollPeriod::query()->create($data + ['status' => 'draft']);

        return response()->json(['message' => 'تم إنشاء فترة الرواتب.', 'period' => $this->presentPeriod($period)], 201);
    }

    public function calculate(int $period, PayrollCalculatorService $calculator): JsonResponse
    {
        $calculator->calculateForPeriod(PayrollPeriod::query()->findOrFail($period));

        return response()->json(['message' => 'تم احتساب مسير الرواتب. راجعه ثم اعتمده لتثبيت الأقساط والترحيلات.'] + $this->shownPeriod($period));
    }

    public function approve(Request $request, int $period): JsonResponse
    {
        // What the manager reviewed; a payroll calculated again meanwhile is reviewed again first.
        $data = $request->validate(['net' => ['required', 'numeric']]);
        DB::transaction(function () use ($period, $data): void {
            PayrollPeriod::query()->lockForUpdate()->findOrFail($period);
            $net = (float) EmployeePayroll::query()->where('payroll_period_id', $period)->sum('net_salary');
            if (abs($net - (float) $data['net']) > 0.01) {
                throw ValidationException::withMessages(['net' => 'تغيّر مسير الرواتب بعد فتحه. حدّث الشاشة وراجعه قبل اعتماده.']);
            }
            $this->desk->approve($period);
        });

        return response()->json(['message' => 'تم اعتماد مسير الراتب وتثبيت أقساط السلف.'] + $this->shownPeriod($period));
    }

    public function pay(Request $request, int $period): JsonResponse
    {
        $data = $request->validate(['employee_id' => ['required', 'integer'], 'amount' => ['required', 'numeric', 'gt:0', 'max:999999999', 'decimal:0,2'],
            'payment_date' => ['required', 'date_format:Y-m-d'], 'payment_method' => ['required', self::METHODS], 'notes' => ['nullable', 'string', 'max:1000']]);
        $payroll = $this->desk->pay($period, (int) $data['employee_id'], $data);

        return response()->json(['message' => 'تم تسجيل الدفعة وتحديث رصيد مسير الراتب.', 'payroll' => $this->presentPayroll($payroll->load(['employee', 'items']))], 201);
    }

    public function adjustments(): JsonResponse
    {
        $rows = fn (string $model, string $kind) => $model::query()->with('employee')->latest('date')->latest('id')->limit(100)->get()
            ->map(fn ($entry): array => $this->presentAdjustment($entry, $kind));

        return response()->json(['categories' => PayrollDesk::DEDUCTIONS,
            'adjustments' => $rows(EmployeeBonus::class, 'bonus')->concat($rows(EmployeeDeduction::class, 'deduction'))->sortByDesc('date')->values()->all()]);
    }

    public function storeAdjustment(Request $request): JsonResponse
    {
        $data = $request->validate(['kind' => ['required', 'in:bonus,deduction'], 'employee_id' => ['required', 'integer'],
            'category' => ['nullable', Rule::in(array_keys(PayrollDesk::DEDUCTIONS))], 'amount' => ['required', 'numeric', 'gt:0', 'max:9999999'],
            'date' => ['required', 'date_format:Y-m-d'], 'reason' => ['required', 'string', 'max:255']]);
        $entry = $this->desk->addAdjustment($data['kind'], $data);

        return response()->json(['message' => $data['kind'] === 'bonus' ? 'تمت إضافة المكافأة.' : 'تم تسجيل الخصم.',
            'adjustment' => $this->presentAdjustment($entry, $data['kind'])], 201);
    }

    public function destroyAdjustment(string $kind, int $id): JsonResponse
    {
        $this->desk->deleteAdjustment($kind, $id);

        return response()->json(['message' => 'تم الحذف.']);
    }

    public function requests(Request $request, string $type): JsonResponse
    {
        $data = $request->validate(['per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $query = $type === 'leave' ? EmployeeLeave::query() : EmployeeDeparture::query();

        return response()->json(['requests' => $query->with('employee')->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")->latest('id')
            ->paginate((int) ($data['per_page'] ?? 50))->through(fn (EmployeeLeave|EmployeeDeparture $row): array => $this->presentRequest($row))]);
    }

    public function storeRequest(Request $request, string $type): JsonResponse
    {
        $employee = ['required', 'integer', Rule::exists('employees', 'id')->where('tenant_id', $this->staffUser($request)->tenant_id)];
        if ($type === 'leave') {
            $saved = $this->desk->recordLeave($request->validate(['employee_id' => $employee, 'type' => ['required', 'in:annual,sick,unpaid,emergency'],
                'start_date' => ['required', 'date_format:Y-m-d'], 'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
                'reason' => ['nullable', 'string', 'max:1000']]));
        } else {
            $data = $request->validate(['employee_id' => $employee, 'date' => ['required', 'date_format:Y-m-d'], 'start_time' => ['required', 'date_format:H:i'],
                'end_time' => ['required', 'date_format:H:i'], 'ends_next_day' => ['sometimes', 'boolean'], 'is_deductible' => ['required', 'boolean'],
                'reason' => ['nullable', 'string', 'max:1000']]);
            $saved = EmployeeDeparture::query()->create($data + ['status' => 'approved']);
        }

        return response()->json(['message' => $type === 'leave' ? 'تم تسجيل الإجازة.' : 'تم تسجيل المغادرة.', 'request' => $this->presentRequest($saved)], 201);
    }

    public function review(Request $request, string $type, int $id): JsonResponse
    {
        $approve = (bool) $request->validate(['approve' => ['required', 'boolean']])['approve'];
        try {
            $reviewed = $this->desk->review($type, $id, $approve);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['approve' => $exception->getMessage()]);
        }

        return response()->json(['message' => $approve ? 'تم اعتماد الطلب.' : 'تم رفض الطلب.', 'request' => $this->presentRequest($reviewed)]);
    }

    public function casualJobs(): JsonResponse
    {
        return response()->json([
            'jobs' => CasualJob::query()->latest('job_date')->latest('id')->limit(100)->get()->map(fn (CasualJob $job): array => $this->presentJob($job))->all(),
            'month_total' => (float) CasualJob::query()->whereYear('job_date', now()->year)->whereMonth('job_date', now()->month)->sum('amount'),
        ]);
    }

    public function storeCasualJob(Request $request): JsonResponse
    {
        $data = $request->validate(['branch_id' => ['nullable', 'integer'], 'worker_name' => ['required', 'string', 'max:150'], 'worker_phone' => ['nullable', 'string', 'max:30'],
            'employee_id' => ['nullable', 'integer'], 'title' => ['required', 'string', 'max:150'], 'job_date' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999', 'decimal:0,2'], 'payment_method' => ['required', self::METHODS], 'notes' => ['nullable', 'string', 'max:2000']]);
        $job = $this->desk->addCasualJob($this->staffUser($request), isset($data['branch_id']) ? (int) $data['branch_id'] : $this->staffUser($request)->activeBranchId(), $data);

        return response()->json(['message' => 'تم تسجيل أجرة '.$job->worker_name.' ودفعها بسند صرف.', 'job' => $this->presentJob($job)], 201);
    }

    public function destroyCasualJob(int $job): JsonResponse
    {
        $this->desk->deleteCasualJob($job);

        return response()->json(['message' => 'تم حذف العمل وسند صرفه.']);
    }

    /** @return array{period: array<string, mixed>, payrolls: array<int, array<string, mixed>>} */
    private function shownPeriod(int $id): array
    {
        $period = PayrollPeriod::query()->with(['employeePayrolls.employee', 'employeePayrolls.items'])->findOrFail($id);

        return ['period' => $this->presentPeriod($period), 'payrolls' => $period->employeePayrolls->map(fn (EmployeePayroll $payroll): array => $this->presentPayroll($payroll))->all()];
    }

    /** @return array<string, mixed> */
    private function presentPeriod(PayrollPeriod $period): array
    {
        $loaded = $period->relationLoaded('employeePayrolls');

        return ['id' => $period->id, 'title' => $period->title, 'start_date' => $this->day($period->start_date), 'end_date' => $this->day($period->end_date),
            'status' => $period->status, 'employees' => $loaded ? $period->employeePayrolls->count() : (int) $period->getAttribute('employee_payrolls_count'),
            'net' => round((float) ($loaded ? $period->employeePayrolls->sum('net_salary') : $period->getAttribute('employee_payrolls_sum_net_salary')), 2),
            'paid' => round((float) ($loaded ? $period->employeePayrolls->sum('paid_amount') : $period->getAttribute('employee_payrolls_sum_paid_amount')), 2)];
    }

    /** @return array<string, mixed> */
    private function presentPayroll(EmployeePayroll $payroll): array
    {
        return ['id' => $payroll->id, 'employee_id' => (int) $payroll->employee_id, 'employee_name' => $this->name($payroll->employee),
            'basic_salary' => (float) $payroll->basic_salary, 'allowances' => (float) $payroll->total_allowances, 'deductions' => (float) $payroll->total_deductions,
            'advance' => (float) $payroll->advance_deduction, 'net' => (float) $payroll->net_salary, 'paid' => (float) $payroll->paid_amount,
            'remaining' => $payroll->remaining_salary, 'payment_status' => $payroll->payment_status,
            'items' => $payroll->items->map(fn (EmployeePayrollItem $item): array => ['type' => $item->type, 'title' => $item->title, 'amount' => (float) $item->amount])->all()];
    }

    /** @return array<string, mixed> */
    private function presentAdjustment(EmployeeBonus|EmployeeDeduction $entry, string $kind): array
    {
        return ['id' => $entry->id, 'kind' => $kind, 'employee_id' => (int) $entry->employee_id, 'employee_name' => $this->name($entry->employee),
            'category' => $entry instanceof EmployeeDeduction ? $entry->category : null, 'amount' => (float) $entry->amount, 'date' => $this->day($entry->date), 'reason' => $entry->reason];
    }

    /** @return array<string, mixed> */
    private function presentRequest(EmployeeLeave|EmployeeDeparture $row): array
    {
        $shared = ['id' => $row->id, 'employee_id' => (int) $row->employee_id, 'employee_name' => $this->name($row->employee), 'status' => $row->status, 'reason' => $row->reason];

        return $shared + ($row instanceof EmployeeLeave
            ? ['type' => $row->type, 'start_date' => $this->day($row->start_date), 'end_date' => $this->day($row->end_date), 'days' => (float) $row->total_days]
            : ['date' => $this->day($row->date), 'start_time' => substr((string) $row->start_time, 0, 5), 'end_time' => substr((string) $row->end_time, 0, 5),
                'minutes' => (int) $row->minutes, 'is_deductible' => (bool) $row->is_deductible]);
    }

    /** @return array<string, mixed> */
    private function presentJob(CasualJob $job): array
    {
        return ['id' => $job->id, 'worker_name' => $job->worker_name, 'worker_phone' => $job->worker_phone, 'title' => $job->title,
            'job_date' => $job->job_date->toDateString(), 'amount' => (float) $job->amount, 'payment_method' => $job->payment_method, 'notes' => $job->notes];
    }

    private function name(?Employee $employee): string
    {
        return trim($employee?->first_name.' '.$employee?->last_name);
    }

    private function day(mixed $date): ?string
    {
        return $date ? Carbon::parse($date)->toDateString() : null;
    }
}
