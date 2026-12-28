<?php

namespace App\Services;

use App\Models\EmployeeRecurringTask;
use App\Models\EmployeeTask;
use App\Models\EmployeeTaskStep;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Employee tasks («مهام الموظفين») for the web page and the app: a manager sees and changes every task of the
 * store, an employee only sees and carries out their own.
 *
 * @phpstan-type TaskAttributes array{employee_id: int, title: string, description: ?string, priority: string, due_date: ?string}
 * @phpstan-type RecurringAttributes array{employee_id: int, title: string, description: ?string, priority: string, frequency: string, weekdays?: ?array<int, string>, day_of_month?: ?int}
 */
class EmployeeTaskBoard
{
    public const MAX_STEPS = 30;

    /** @return Builder<EmployeeTask> */
    public function visibleTo(User $user): Builder
    {
        $query = EmployeeTask::query();
        if ($user->hasPermission('tasks.manage')) {
            return $query;
        }
        $employeeId = $user->employee?->id;
        abort_unless($employeeId !== null, 403);

        return $query->where('employee_id', $employeeId);
    }

    /**
     * @param  Builder<EmployeeTask>  $query
     * @return Builder<EmployeeTask>
     */
    public function filter(Builder $query, string $status, ?int $employeeId, string $search): Builder
    {
        $search = trim($search);

        return $query->when($status === 'open', fn (Builder $query) => $query->open())
            ->when($status === 'overdue', fn (Builder $query) => $query->open()->whereDate('due_date', '<', today()))
            ->when(array_key_exists($status, EmployeeTask::STATUSES), fn (Builder $query) => $query->where('status', $status))
            ->when($employeeId, fn (Builder $query) => $query->where('employee_id', $employeeId))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                ->whereLike('title', '%'.$search.'%')->orWhereLike('description', '%'.$search.'%')))
            ->orderByRaw("CASE status WHEN 'in_progress' THEN 0 WHEN 'pending' THEN 1 WHEN 'completed' THEN 2 ELSE 3 END")
            ->orderByRaw('due_date IS NULL')
            ->orderBy('due_date')
            ->orderByRaw("CASE priority WHEN 'high' THEN 0 WHEN 'normal' THEN 1 ELSE 2 END")
            ->latest('id');
    }

    /** @return array{open: int, overdue: int, today: int, completed_week: int} */
    public function summary(User $user): array
    {
        return [
            'open' => $this->visibleTo($user)->open()->count(),
            'overdue' => $this->visibleTo($user)->open()->whereDate('due_date', '<', today())->count(),
            'today' => $this->visibleTo($user)->open()->whereDate('due_date', today())->count(),
            'completed_week' => $this->visibleTo($user)->where('status', 'completed')->where('completed_at', '>=', now()->subDays(7))->count(),
        ];
    }

    /**
     * Saves a task, or changes the one with $id; steps that stay keep whether they are done.
     *
     * @param  TaskAttributes  $attributes
     * @param  array<int, string>  $steps
     */
    public function save(User $user, array $attributes, array $steps, ?int $id = null): EmployeeTask
    {
        $this->checkSteps($steps);

        return DB::transaction(function () use ($user, $attributes, $steps, $id): EmployeeTask {
            $task = $id ? EmployeeTask::query()->findOrFail($id) : new EmployeeTask(['created_by' => $user->id]);
            $task->fill($attributes)->save();
            $task->syncSteps($steps);

            return $task;
        });
    }

    /**
     * Saves a repeated task, or changes the one with $id: a change applies to the tasks made from now on.
     *
     * @param  RecurringAttributes  $attributes
     * @param  array<int, string>  $steps
     */
    public function saveRecurring(User $user, array $attributes, array $steps, ?int $id = null): EmployeeRecurringTask
    {
        $this->checkSteps($steps);
        $attributes['weekdays'] = $attributes['frequency'] === 'weekly'
            ? array_values(array_intersect(array_keys(EmployeeRecurringTask::WEEKDAYS), $attributes['weekdays'] ?? [])) : null;
        $attributes['day_of_month'] = $attributes['frequency'] === 'monthly' ? (int) ($attributes['day_of_month'] ?? 1) : null;
        $attributes['steps'] = $steps;

        return DB::transaction(function () use ($user, $attributes, $id): EmployeeRecurringTask {
            if ($id) {
                $recurring = EmployeeRecurringTask::query()->findOrFail($id);
                $recurring->update($attributes);

                return $recurring;
            }
            $recurring = EmployeeRecurringTask::query()->create([...$attributes, 'starts_on' => today()->toDateString(), 'created_by' => $user->id]);
            app(RecurringTaskGenerator::class)->generate((int) $user->tenant_id);

            return $recurring;
        });
    }

    public function activateRecurring(int $id, bool $active): EmployeeRecurringTask
    {
        $recurring = EmployeeRecurringTask::query()->findOrFail($id);
        $recurring->update(['is_active' => $active]);
        if ($active) {
            app(RecurringTaskGenerator::class)->generate((int) $recurring->tenant_id);
        }

        return $recurring;
    }

    /** @param ?CarbonInterface $at when it was done; a change made without internet arrives later */
    public function setStatus(User $user, int $taskId, string $status, ?CarbonInterface $at = null): EmployeeTask
    {
        abort_unless(array_key_exists($status, EmployeeTask::STATUSES), 422);
        $task = $this->visibleTo($user)->findOrFail($taskId);
        if (! $user->hasPermission('tasks.manage')) {
            abort_unless(in_array($status, ['pending', 'in_progress', 'completed'], true) && $task->status !== 'cancelled', 403,
                'أُلغيت هذه المهمة أو لا تملك صلاحية هذا التغيير.');
        }
        if ($status === 'completed' && $task->hasUnfinishedSteps()) {
            throw ValidationException::withMessages(["task.{$task->id}" => 'أكمل كل خطوات المهمة قبل إنهائها.']);
        }
        if ($status === 'completed' && $task->status !== 'completed') {
            $task->completed_at = $at ?? now();
        }
        $task->update(['status' => $status]);

        return $task;
    }

    /** Ticks a step, or takes the tick back; ticking the first step starts the task. */
    public function setStep(User $user, int $stepId, bool $done, ?CarbonInterface $at = null): EmployeeTask
    {
        $step = EmployeeTaskStep::query()->findOrFail($stepId);
        $task = $this->visibleTo($user)->findOrFail($step->employee_task_id);
        if ($step->isCompleted() === $done) {
            return $task;
        }
        abort_if(in_array($task->status, ['completed', 'cancelled'], true), 403, 'أُنهيت هذه المهمة أو أُلغيت، فلا تتغير خطواتها.');

        DB::transaction(function () use ($user, $step, $task, $done, $at): void {
            $step->update($done ? ['completed_at' => $at ?? now(), 'completed_by' => $user->id] : ['completed_at' => null, 'completed_by' => null]);
            if ($done && $task->status === 'pending') {
                $task->update(['status' => 'in_progress']);
            }
        });

        return $task;
    }

    /** @param array<int, string> $steps */
    private function checkSteps(array $steps): void
    {
        if (count($steps) > self::MAX_STEPS) {
            throw ValidationException::withMessages(['stepsText' => 'الحد الأقصى 30 خطوة للمهمة.']);
        }
    }
}
