<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Shift;
use App\Services\DailySettlementWriter;
use App\Services\DeviceRecords;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** «التسوية اليومية» for the apps: one branch's day, and approving it. */
class DailySettlementController extends Controller
{
    public function __construct(private DailySettlementWriter $settlements) {}

    public function show(Request $request): JsonResponse
    {
        $data = $request->validate(['branch_id' => ['required', 'integer'], 'date' => ['required', 'date_format:Y-m-d']]);

        return response()->json(['day' => $this->day($request, $data)]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_if(app(DeviceRecords::class)->enabled(), 422, 'اعتمد اليومية من النظام المركزي.');
        $data = $request->validate([
            'branch_id' => ['required', 'integer'],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'actual_cash' => ['required', 'numeric', 'min:0', 'max:9999999999'],
            // What the screen showed: shifts closed since then change it, and the difference with it.
            'expected_cash' => ['required', 'numeric'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $user = $request->user();
        try {
            $day = $this->settlements->day((int) $user->tenant_id, (int) $data['branch_id'], $data['date']);
            if (! $day['settlement'] && abs($day['expected_cash'] - (float) $data['expected_cash']) >= 0.01) {
                throw new DomainException('تغيّر النقد المتوقع لهذا اليوم. حدّث الصفحة وراجع المبلغ ثم اعتمد.');
            }
            $this->settlements->approve((int) $user->tenant_id, (int) $data['branch_id'], (int) $user->id, $data['date'],
                (float) $data['actual_cash'], $data['notes'] ?? null);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['date' => $exception->getMessage()]);
        }

        return response()->json(['message' => 'تم اعتماد اليومية وحفظ التسوية المالية وربط الشيفتات بنجاح.', 'day' => $this->day($request, $data)], 201);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function day(Request $request, array $data): array
    {
        $day = $this->settlements->day((int) $request->user()->tenant_id, (int) $data['branch_id'], $data['date']);
        $settlement = $day['settlement'];

        return ['date' => $data['date'], 'id' => $settlement?->id, 'settled' => $settlement !== null,
            'closed_by' => $settlement?->user?->name,
            'shifts' => $day['shifts']->map(fn (Shift $shift): array => [
                'id' => (int) $shift->id, 'user' => $shift->user?->name, 'status' => $shift->status,
                'opened_at' => $shift->opened_at?->format('H:i'), 'closed_at' => $shift->closed_at?->format('H:i'),
                'opening_cash' => (float) $shift->opening_cash, 'total_sales' => (float) $shift->total_sales,
                'total_returns' => (float) $shift->total_returns, 'actual_cash' => (float) $shift->actual_cash,
                'difference' => (float) $shift->difference,
            ])->values()->all(),
        ] + collect($day)->except('settlement')->all();
    }
}
