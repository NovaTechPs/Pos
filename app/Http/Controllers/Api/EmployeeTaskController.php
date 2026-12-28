<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeRecurringTask;
use App\Models\EmployeeTask;
use App\Models\EmployeeTaskStep;
use App\Services\EmployeeTaskBoard;
use App\Services\OfflineSale;
use App\Services\RecurringTaskGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The employee tasks page («مهام الموظفين») for the apps.
 *
 * @phpstan-import-type TaskAttributes from EmployeeTaskBoard
 * @phpstan-import-type RecurringAttributes from EmployeeTaskBoard
 */
class EmployeeTaskController extends Controller
{
    public function __construct(private EmployeeTaskBoard $board) {}

    public function index(Request $request, RecurringTaskGenerator $generator): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'overdue', 'all', ...array_keys(EmployeeTask::STATUSES)])],
            'employee_id' => ['nullable', 'integer'], 'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $user = $this->staffUser($request);
        $manages = $user->hasPermission('tasks.manage');
        $generator->generateOncePerDay((int) $user->tenant_id);
        $tasks = $this->board->filter($this->board->visibleTo($user), $data['status'] ?? 'open',
            $manages && isset($data['employee_id']) ? (int) $data['employee_id'] : null, $data['search'] ?? '')
            ->with(['employee:id,first_name,last_name', 'steps'])->paginate((int) ($data['per_page'] ?? 50))
            ->through(fn (EmployeeTask $task): array => $this->present($task));

        return response()->json([
            'tasks' => $tasks,
            'summary' => $this->board->summary($user),
            'can_manage' => $manages,
            'employees' => ! $manages ? [] : Employee::query()->where('is_active', true)->orderBy('first_name')->get(['id', 'first_name', 'last_name'])
                ->map(fn (Employee $employee): array => ['id' => $employee->id, 'name' => $this->name($employee)])->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(['message' => 'تمت إضافة المهمة.',
            'task' => $this->fresh($this->board->save($this->staffUser($request), ...$this->validated($request)))], 201);
    }

    public function update(Request $request, int $task): JsonResponse
    {
        [$attributes, $steps] = $this->validated($request);

        return response()->json(['message' => 'تم تعديل المهمة.', 'task' => $this->fresh($this->board->save($this->staffUser($request), $attributes, $steps, $task))]);
    }

    public function status(Request $request, int $task): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(array_keys(EmployeeTask::STATUSES))], 'offline_sold_at' => ['nullable', 'date']]);

        return response()->json(['task' => $this->fresh($this->board->setStatus($this->staffUser($request), $task, $data['status'], OfflineSale::soldAt($data)))]);
    }

    public function step(Request $request, int $task, int $step): JsonResponse
    {
        $data = $request->validate(['done' => ['required', 'boolean'], 'offline_sold_at' => ['nullable', 'date']]);
        EmployeeTaskStep::query()->where('employee_task_id', $task)->findOrFail($step);

        return response()->json(['task' => $this->fresh($this->board->setStep($this->staffUser($request), $step, (bool) $data['done'], OfflineSale::soldAt($data)))]);
    }

    public function destroy(int $task): JsonResponse
    {
        EmployeeTask::query()->findOrFail($task)->delete();

        return response()->json(['message' => 'تم حذف المهمة.']);
    }

    public function recurring(): JsonResponse
    {
        return response()->json(['recurring' => EmployeeRecurringTask::query()->with('employee:id,first_name,last_name')
            ->orderByDesc('is_active')->orderBy('title')->get()->map(fn (EmployeeRecurringTask $task): array => $this->presentRecurring($task))->all()]);
    }

    public function storeRecurring(Request $request): JsonResponse
    {
        $saved = $this->board->saveRecurring($this->staffUser($request), ...$this->validated($request, true));

        return response()->json(['message' => 'تمت إضافة المهمة المتكررة. ستظهر للموظف تلقائياً في أيامها.', 'recurring' => $this->presentRecurring($saved)], 201);
    }

    public function updateRecurring(Request $request, int $recurring): JsonResponse
    {
        [$attributes, $steps] = $this->validated($request, true);

        return response()->json(['message' => 'تم تعديل المهمة المتكررة. التعديل يسري على المهام القادمة.',
            'recurring' => $this->presentRecurring($this->board->saveRecurring($this->staffUser($request), $attributes, $steps, $recurring))]);
    }

    public function activateRecurring(Request $request, int $recurring): JsonResponse
    {
        $active = (bool) $request->validate(['active' => ['required', 'boolean']])['active'];

        return response()->json(['recurring' => $this->presentRecurring($this->board->activateRecurring($recurring, $active))]);
    }

    public function destroyRecurring(int $recurring): JsonResponse
    {
        EmployeeRecurringTask::query()->findOrFail($recurring)->delete();

        return response()->json(['message' => 'تم حذف المهمة المتكررة. المهام التي أُنشئت منها سابقاً بقيت كما هي.']);
    }

    /**
     * The task's columns and its steps.
     *
     * @return ($recurring is true ? array{0: RecurringAttributes, 1: array<int, string>} : array{0: TaskAttributes, 1: array<int, string>})
     */
    private function validated(Request $request, bool $recurring = false): array
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', Rule::exists('employees', 'id')->where('tenant_id', $this->staffUser($request)->tenant_id)],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'priority' => ['required', Rule::in(array_keys(EmployeeTask::PRIORITIES))],
            'steps' => ['nullable', 'array', 'max:'.EmployeeTaskBoard::MAX_STEPS],
            'steps.*' => ['nullable', 'string', 'max:255'],
        ] + ($recurring ? [
            'frequency' => ['required', Rule::in(array_keys(EmployeeRecurringTask::FREQUENCIES))],
            'weekdays' => ['required_if:frequency,weekly', 'nullable', 'array'],
            'weekdays.*' => [Rule::in(array_keys(EmployeeRecurringTask::WEEKDAYS))],
            'day_of_month' => ['required_if:frequency,monthly', 'nullable', 'integer', 'between:1,31'],
        ] : ['due_date' => ['nullable', 'date_format:Y-m-d']]),
            ['weekdays.required_if' => 'اختر يوماً واحداً على الأقل.'], ['employee_id' => 'الموظف', 'title' => 'عنوان المهمة', 'steps' => 'الخطوات']);
        /** @var array<int, ?string> $written */
        $written = $data['steps'] ?? [];
        $steps = collect($written)->map(fn (?string $step): string => trim((string) $step))->filter()->unique()->values()->all();
        $attributes = ['employee_id' => (int) $data['employee_id'], 'title' => trim($data['title']),
            'description' => trim((string) ($data['description'] ?? '')) ?: null, 'priority' => $data['priority']];

        return [$attributes + ($recurring
            ? ['frequency' => $data['frequency'], 'weekdays' => $data['weekdays'] ?? [], 'day_of_month' => $data['day_of_month'] ?? null]
            : ['due_date' => $data['due_date'] ?? null]), $steps];
    }

    /** @return array<string, mixed> */
    private function fresh(EmployeeTask $task): array
    {
        return $this->present($task->load(['employee:id,first_name,last_name', 'steps']));
    }

    /** @return array<string, mixed> */
    private function present(EmployeeTask $task): array
    {
        return ['id' => $task->id, 'employee_id' => (int) $task->employee_id, 'employee_name' => $this->name($task->employee),
            'title' => $task->title, 'description' => $task->description, 'priority' => $task->priority, 'status' => $task->status,
            'due_date' => $task->due_date?->toDateString(), 'recurring' => $task->recurring_task_id !== null,
            'steps' => $task->steps->map(fn (EmployeeTaskStep $step): array => ['id' => $step->id, 'title' => $step->title, 'done' => $step->isCompleted()])->all()];
    }

    /** @return array<string, mixed> */
    private function presentRecurring(EmployeeRecurringTask $task): array
    {
        return ['id' => $task->id, 'employee_id' => (int) $task->employee_id, 'employee_name' => $this->name($task->employee),
            'title' => $task->title, 'description' => $task->description, 'priority' => $task->priority, 'steps' => $task->steps ?? [],
            'frequency' => $task->frequency, 'weekdays' => $task->weekdays ?? [], 'day_of_month' => $task->day_of_month,
            'active' => (bool) $task->is_active, 'schedule' => $task->scheduleLabel()];
    }

    private function name(?Employee $employee): string
    {
        return trim($employee?->first_name.' '.$employee?->last_name);
    }
}
