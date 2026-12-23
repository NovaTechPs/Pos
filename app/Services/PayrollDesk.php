<?php

namespace App\Services;

use App\Models\CasualJob;
use App\Models\Employee;
use App\Models\EmployeeAdvance;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeBonus;
use App\Models\EmployeeDeduction;
use App\Models\EmployeeDeparture;
use App\Models\EmployeeLeave;
use App\Models\EmployeePayment;
use App\Models\EmployeePayroll;
use App\Models\EmployeePayrollCarryover;
use App\Models\EmployeePayrollCarryoverApplication;
use App\Models\Payment;
use App\Models\PayrollPeriod;
use App\Models\User;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What the payroll pages («الموارد البشرية والرواتب») do, for the web pages and the app: salaries approved and
 * paid, bonuses and deductions, leave and departure requests, and one-off jobs. The tenant scope of the models
 * keeps everything inside the signed-in user's store.
 */
class PayrollDesk
{
    public const DEDUCTIONS = ['negligence' => 'عقوبة إهمال', 'damage' => 'كسر أو إتلاف', 'lateness' => 'تأخير', 'other' => 'خصم آخر'];

    public function __construct(private PayrollCalculatorService $calculator, private PayrollSettings $settings) {}

    /**
     * Records a salary payment of an approved payroll with its voucher. What is paid above the net salary is
     * carried over to a later payroll.
     *
     * @param  array{amount: float, payment_date: string, payment_method: string, notes?: ?string}  $data
     */
    public function pay(int $periodId, int $employeeId, array $data): EmployeePayroll
    {
        return DB::transaction(function () use ($periodId, $employeeId, $data): EmployeePayroll {
            $period = PayrollPeriod::query()->lockForUpdate()->findOrFail($periodId);
            if (! in_array($period->status, ['approved', 'paid'], true)) {
                throw ValidationException::withMessages([
                    'payment_period_id' => 'يجب اعتماد مسير الراتب قبل تسجيل دفعة مرتبطة به.',
                ]);
            }

            $payroll = EmployeePayroll::query()
                ->where('payroll_period_id', $period->id)
                ->where('employee_id', $employeeId)
                ->lockForUpdate()
                ->first();

            if (! $payroll) {
                throw ValidationException::withMessages([
                    'payment_employee_id' => 'لا يوجد مسير راتب لهذا الموظف في الفترة المحددة.',
                ]);
            }

            $employeePayment = EmployeePayment::create([
                'employee_id' => $employeeId,
                'employee_payroll_id' => $payroll->id,
                'amount' => round((float) $data['amount'], 2),
                'payment_date' => $data['payment_date'],
                'payment_type' => 'payroll',
                'payment_method' => $data['payment_method'],
                'notes' => $data['notes'] ?? null,
            ]);
            // The salary also leaves the cash box: record it as a payment voucher for the cash reports.
            app(EmployeePaymentVoucher::class)->record($employeePayment, $payroll->employee, $period->title);

            $actuallyPaid = (float) EmployeePayment::query()
                ->where('employee_payroll_id', $payroll->id)
                ->where('payment_type', 'payroll')
                ->sum('amount');

            $payroll->paid_amount = round($actuallyPaid, 2);
            $payroll->payment_status = $actuallyPaid >= (float) $payroll->net_salary
                ? 'paid'
                : ($actuallyPaid > 0 ? 'partial' : 'unpaid');
            $payroll->save();

            // Anything paid above the approved net salary becomes a carryover,
            // not a new loan/advance. Recompute the single source-payroll record.
            $overpayment = max(0, round($actuallyPaid - (float) $payroll->net_salary, 2));
            if ($overpayment > 0) {
                $carryover = EmployeePayrollCarryover::query()->firstOrNew([
                    'source_payroll_id' => $payroll->id,
                ]);
                $alreadyApplied = $carryover->exists
                    ? (float) $carryover->applications()->sum('amount')
                    : 0.0;
                $remainingCarryover = max(0, round($overpayment - $alreadyApplied, 2));

                $carryover->employee_id = $payroll->employee_id;
                $carryover->amount = $overpayment;
                $carryover->remaining_amount = $remainingCarryover;
                $carryover->type = EmployeePayrollCarryover::TYPE_DEDUCTION;
                $carryover->reason = 'دفعة راتب مقدمة - مكسور من الشهر السابق';
                $carryover->status = $remainingCarryover > 0 ? 'pending' : 'applied';
                if ($remainingCarryover > 0) {
                    $carryover->target_period_id = null;
                }
                $carryover->save();
            }

            $allPayrollsPaid = ! EmployeePayroll::query()
                ->where('payroll_period_id', $period->id)
                ->where('payment_status', '!=', 'paid')
                ->exists();
            if ($allPayrollsPaid) {
                $period->status = 'paid';
                $period->save();
            }

            return $payroll;
        });
    }

    /** Fixes the payroll of a period: its advance instalments and carried over amounts are taken now. */
    public function approve(int $periodId): void
    {
        DB::transaction(function () use ($periodId): void {
            $period = PayrollPeriod::query()->lockForUpdate()->findOrFail($periodId);
            if (in_array($period->status, ['approved', 'paid'], true)) {
                throw ValidationException::withMessages([
                    'selectedPeriodId' => 'مسير هذه الفترة معتمد بالفعل ولا يمكن اعتماده مرة أخرى.',
                ]);
            }

            $payrolls = EmployeePayroll::query()
                ->where('payroll_period_id', $period->id)
                ->with('items')
                ->lockForUpdate()
                ->get();

            if ($payrolls->isEmpty()) {
                throw ValidationException::withMessages([
                    'selectedPeriodId' => 'احتسب الرواتب أولاً قبل اعتماد المسير.',
                ]);
            }

            foreach ($payrolls as $payroll) {
                if ((float) $payroll->paid_amount > 0 || $payroll->payments()->exists()) {
                    throw ValidationException::withMessages([
                        'selectedPeriodId' => 'لا يمكن اعتماد المسير بعد تسجيل دفعات عليه.',
                    ]);
                }

                foreach ($payroll->items as $item) {
                    if ($item->employee_advance_id) {
                        $advance = EmployeeAdvance::query()->lockForUpdate()->find($item->employee_advance_id);
                        if (! $advance || $advance->status !== 'active') {
                            throw ValidationException::withMessages([
                                'selectedPeriodId' => 'تعذر اعتماد قسط سلفة؛ راجع السلف المرتبطة بالمسير.',
                            ]);
                        }
                        $remaining = max(0, round((float) $advance->amount - (float) $advance->paid_amount, 2));
                        if ((float) $item->amount > $remaining + 0.009) {
                            throw ValidationException::withMessages([
                                'selectedPeriodId' => 'تغير رصيد إحدى السلف بعد احتساب المسير. أعد احتساب الفترة قبل الاعتماد.',
                            ]);
                        }
                        $amount = min((float) $item->amount, $remaining);
                        if ($amount <= 0) {
                            continue;
                        }
                        $advance->paid_amount = round((float) $advance->paid_amount + $amount, 2);
                        if ($advance->paid_amount >= (float) $advance->amount) {
                            $advance->paid_amount = (float) $advance->amount;
                            $advance->status = 'completed';
                        }
                        $advance->save();
                    }

                    if ($item->employee_payroll_carryover_id) {
                        $carryover = EmployeePayrollCarryover::query()
                            ->lockForUpdate()->find($item->employee_payroll_carryover_id);
                        if (! $carryover || $carryover->status !== 'pending') {
                            continue;
                        }

                        $alreadyApplied = EmployeePayrollCarryoverApplication::query()
                            ->where('employee_payroll_carryover_id', $carryover->id)
                            ->where('employee_payroll_id', $payroll->id)
                            ->exists();
                        if ($alreadyApplied) {
                            continue;
                        }

                        $amount = min((float) $item->amount, (float) $carryover->remaining_amount);
                        if ($amount <= 0) {
                            continue;
                        }

                        EmployeePayrollCarryoverApplication::create([
                            'employee_payroll_carryover_id' => $carryover->id,
                            'employee_payroll_id' => $payroll->id,
                            'amount' => round($amount, 2),
                        ]);
                        $carryover->remaining_amount = round((float) $carryover->remaining_amount - $amount, 2);
                        $carryover->applied_amount = round((float) $carryover->applied_amount + $amount, 2);
                        if ($carryover->remaining_amount <= 0) {
                            $carryover->remaining_amount = 0;
                            $carryover->status = 'applied';
                            $carryover->target_period_id = $period->id;
                        } else {
                            // The remaining portion can be deducted from a later payroll.
                            $carryover->target_period_id = null;
                        }
                        $carryover->save();
                    }
                }
            }

            $period->status = 'approved';
            $period->save();
        });
    }

    /**
     * The employee's account for a month («YYYY-MM»): what was earned, deducted and paid.
     *
     * @return array<string, mixed>
     */
    public function ledger(Employee $employee, string $month): array
    {
        $monthStart = Carbon::createFromFormat('Y-m-d', $month.'-01')->startOfDay();
        $monthEnd = $monthStart->copy()->endOfMonth();
        $reportEnd = $monthEnd->greaterThan(today()) ? today() : $monthEnd;
        $startOfMonth = $monthStart->toDateString();
        $endOfMonth = $reportEnd->toDateString();
        $period = PayrollPeriod::where('tenant_id', $employee->tenant_id)->whereDate('start_date', $startOfMonth)->whereDate('end_date', $endOfMonth)->first()
            ?? new PayrollPeriod(['tenant_id' => $employee->tenant_id, 'start_date' => $startOfMonth, 'end_date' => $endOfMonth, 'status' => 'draft']);
        $preview = $this->calculator->preview($employee, $period);
        $history = EmployeePayment::where('employee_id', $employee->id)->where('payment_type', 'payroll')->whereBetween('payment_date', [$startOfMonth, $endOfMonth])->latest()->get();
        $payments = (float) $history->sum('amount');

        return $preview + [
            'employee' => $employee, 'month' => $month,
            'earned_salary' => $preview['basic_salary'], 'payments' => $payments,
            'remaining' => round($preview['net_due'] - $payments, 2),
            'carryover_balance' => (float) EmployeePayrollCarryover::where('employee_id', $employee->id)->whereIn('status', ['pending', 'partially_applied'])->sum('remaining_amount'),
            'history' => $history,
        ];
    }

    /** Approves or refuses a leave or departure request. @throws DomainException when the leave balance does not cover it. */
    public function review(string $type, int $id, bool $approved): EmployeeLeave|EmployeeDeparture
    {
        $request = $type === 'leave' ? EmployeeLeave::query()->findOrFail($id) : EmployeeDeparture::query()->findOrFail($id);
        abort_unless($request->status === 'pending', 422, 'تمت مراجعة الطلب سابقًا.');
        if ($approved && $request instanceof EmployeeLeave
            && ($message = $this->leaveBalanceError($request->employee, $request->type, (string) $request->start_date, (float) $request->total_days))) {
            throw new DomainException($message);
        }
        $request->update(['status' => $approved ? 'approved' : 'rejected', 'approved_by' => auth()->id()]);

        return $request;
    }

    /**
     * Records an approved leave of whole days.
     *
     * @param  array{employee_id: int, type: string, start_date: string, end_date: string, reason?: ?string}  $data
     */
    public function recordLeave(array $data): EmployeeLeave
    {
        $attended = EmployeeAttendance::query()->where('employee_id', $data['employee_id'])
            ->whereBetween('date', [$data['start_date'], $data['end_date']])->whereNotNull('check_in')->exists();
        if ($attended) {
            throw ValidationException::withMessages(['leave_start_date' => 'الموظف لديه تسجيل حضور في هذا اليوم! لا يمكن إدخال إجازة يوم كامل، يرجى تسجيلها كمغادرة ساعية من تبويب المغادرات.']);
        }
        $days = Carbon::parse($data['start_date'])->diffInDays(Carbon::parse($data['end_date'])) + 1;
        $employee = Employee::query()->findOrFail($data['employee_id']);
        if ($message = $this->leaveBalanceError($employee, $data['type'], $data['start_date'], (float) $days)) {
            throw ValidationException::withMessages(['leave_type' => $message]);
        }

        return EmployeeLeave::query()->create(['employee_id' => $employee->id, 'type' => $data['type'], 'start_date' => $data['start_date'],
            'end_date' => $data['end_date'], 'total_days' => $days, 'status' => 'approved', 'reason' => $data['reason'] ?? null]);
    }

    /**
     * Adds a bonus or a deduction to the salary of the period its date falls in.
     *
     * @param  array{employee_id: int, amount: float, date: string, reason: string, category?: ?string}  $data
     */
    public function addAdjustment(string $kind, array $data): EmployeeBonus|EmployeeDeduction
    {
        $employee = Employee::query()->findOrFail($data['employee_id']);
        if ($this->isLocked($employee->id, $data['date'])) {
            throw ValidationException::withMessages(['date' => 'راتب هذه الفترة معتمد؛ سجّلها في فترة لاحقة.']);
        }
        $attributes = ['employee_id' => $employee->id, 'amount' => round((float) $data['amount'], 2), 'date' => $data['date'], 'reason' => trim($data['reason'])];

        return $kind === 'bonus' ? EmployeeBonus::query()->create($attributes)
            : EmployeeDeduction::query()->create($attributes + ['category' => $data['category'] ?? 'other']);
    }

    public function deleteAdjustment(string $kind, int $id): void
    {
        $entry = $kind === 'bonus' ? EmployeeBonus::query()->findOrFail($id) : EmployeeDeduction::query()->findOrFail($id);
        if ($this->isLocked((int) $entry->employee_id, (string) $entry->date)) {
            throw ValidationException::withMessages(['date' => 'لا يمكن حذف بند داخل راتب معتمد.']);
        }
        $entry->delete();
    }

    /**
     * Saves a one-off job and pays it at once with a payment voucher.
     *
     * @param  array{worker_name: string, worker_phone?: ?string, employee_id?: ?int, title: string, job_date: string, amount: float|int|string, payment_method: string, notes?: ?string}  $data
     */
    public function addCasualJob(User $user, ?int $branchId, array $data): CasualJob
    {
        $tenantId = (int) $user->tenant_id;
        $employeeId = ! empty($data['employee_id']) && Employee::query()->whereKey($data['employee_id'])->exists() ? (int) $data['employee_id'] : null;

        return DB::transaction(function () use ($user, $tenantId, $branchId, $employeeId, $data): CasualJob {
            $job = CasualJob::query()->create([
                'tenant_id' => $tenantId, 'branch_id' => $branchId, 'employee_id' => $employeeId,
                'worker_name' => trim($data['worker_name']), 'worker_phone' => trim((string) ($data['worker_phone'] ?? '')) ?: null,
                'title' => trim($data['title']), 'job_date' => $data['job_date'], 'amount' => round((float) $data['amount'], 2),
                'payment_method' => $data['payment_method'], 'notes' => trim((string) ($data['notes'] ?? '')) ?: null, 'created_by' => $user->id,
            ]);
            $payment = Payment::query()->create([
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'shift_id' => app(EmployeePaymentVoucher::class)->cashShiftId($tenantId, $branchId, $data['payment_method']),
                'created_by' => $user->id,
                'type' => 'payment',
                'voucher_number' => 'JOB-'.str_pad((string) $job->id, 6, '0', STR_PAD_LEFT),
                'amount' => $job->amount,
                'payment_method' => $data['payment_method'],
                'payment_date' => $data['job_date'],
                'notes' => 'أجرة عمل مؤقت: '.$job->title.' — '.$job->worker_name.($job->notes ? ' — '.$job->notes : ''),
            ]);
            $job->update(['payment_id' => $payment->id]);

            return $job;
        });
    }

    /** Deletes a one-off job with its payment voucher. */
    public function deleteCasualJob(int $jobId): void
    {
        DB::transaction(function () use ($jobId): void {
            $job = CasualJob::query()->lockForUpdate()->findOrFail($jobId);
            $paymentId = $job->payment_id;
            $job->update(['payment_id' => null]);
            $job->delete();
            Payment::query()->whereKey($paymentId)->first()?->delete();
        });
    }

    /** An entry is locked once the employee's payroll for its date has been approved or paid. */
    private function isLocked(int $employeeId, string $date): bool
    {
        return PayrollPeriod::query()->whereIn('status', ['approved', 'paid'])
            ->whereDate('start_date', '<=', $date)->whereDate('end_date', '>=', $date)
            ->whereHas('employeePayrolls', fn ($query) => $query->where('employee_id', $employeeId))->exists();
    }

    /** Annual and sick leave cannot exceed the employee's yearly entitlement. */
    private function leaveBalanceError(Employee $employee, string $type, string $startDate, float $days): ?string
    {
        $remaining = $this->settings->remainingDays($employee, $type, $startDate);
        if ($remaining === null || $days <= $remaining + 0.0001) {
            return null;
        }
        $label = $type === 'annual' ? 'السنوية' : 'المرضية';

        return "رصيد الإجازة {$label} المتبقي هذه السنة {$remaining} يوم، والطلب {$days} يوم. سجّل الباقي كإجازة غير مدفوعة.";
    }
}
