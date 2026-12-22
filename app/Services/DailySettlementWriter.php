<?php

namespace App\Services;

use App\Models\DailySettlement;
use App\Models\Order;
use App\Models\Shift;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The daily settlement («التسوية اليومية») of one branch and day: what its closed shifts sold, returned and
 * handed over, and approving it. Used by the web page and the apps.
 */
class DailySettlementWriter
{
    /**
     * The day as it stands: saved figures once approved, figures of the closed shifts before that.
     *
     * @return array{settlement: ?DailySettlement, shifts: Collection<int, Shift>, open_shifts: int, closed_shifts: int,
     *     total_sales: float, total_returns: float, expected_cash: float, actual_cash: float, difference: float, notes: string}
     */
    public function day(int $tenantId, int $branchId, string $date): array
    {
        $shifts = Shift::query()->with('user:id,name')->where('tenant_id', $tenantId)->where('branch_id', $branchId)
            ->whereDate('opened_at', $date)->latest('opened_at')->get();
        $closed = $shifts->where('status', 'closed');
        $settlement = $this->find($tenantId, $branchId, $date);
        if (! $settlement) {
            $figures = $this->figures($closed);

            return ['settlement' => null, 'shifts' => $shifts, 'open_shifts' => $shifts->where('status', 'open')->count(),
                'closed_shifts' => $closed->count(), ...$figures, 'actual_cash' => $figures['expected_cash'], 'difference' => 0.0, 'notes' => ''];
        }

        $actual = (float) $settlement->total_cash;
        // The table keeps only the approved cash; what was expected is what the shifts it closed handed over.
        $linked = Shift::query()->where('tenant_id', $tenantId)->where('daily_settlement_id', $settlement->id);
        $expected = (clone $linked)->exists() ? round((float) $linked->sum('actual_cash'), 2) : $actual;

        return ['settlement' => $settlement, 'shifts' => $shifts, 'open_shifts' => 0, 'closed_shifts' => $closed->count(),
            'total_sales' => (float) $settlement->total_sales, 'total_returns' => (float) $settlement->total_returns,
            'expected_cash' => $expected, 'actual_cash' => $actual, 'difference' => round($actual - $expected, 2),
            'notes' => (string) $settlement->notes];
    }

    /** @throws DomainException when a shift is still open or the day was approved before. */
    public function approve(int $tenantId, int $branchId, int $userId, string $date, float $actualCash, ?string $notes): DailySettlement
    {
        if ($actualCash < 0) {
            throw new DomainException('المبلغ الفعلي لا يمكن أن يكون سالبًا.');
        }

        return DB::transaction(function () use ($tenantId, $branchId, $userId, $date, $actualCash, $notes): DailySettlement {
            // Two people approving the same day wait for each other here.
            DB::table('branches')->where('tenant_id', $tenantId)->where('id', $branchId)->lockForUpdate()->first();
            if ($this->find($tenantId, $branchId, $date)) {
                throw new DomainException('هذه اليومية تم اعتمادها مسبقًا.');
            }
            $shifts = Shift::query()->where('tenant_id', $tenantId)->where('branch_id', $branchId)
                ->whereDate('opened_at', $date)->lockForUpdate()->get();
            $open = $shifts->where('status', 'open')->count();
            if ($open > 0) {
                throw new DomainException("تعذر اعتماد اليومية! يوجد {$open} شيفت مفتوح، يرجى إغلاقه أولًا.");
            }
            $closed = $shifts->where('status', 'closed');
            $figures = $this->figures($closed);
            $settlement = DailySettlement::query()->create([
                'tenant_id' => $tenantId, 'branch_id' => $branchId, 'closed_by' => $userId, 'settlement_date' => $date,
                'total_sales' => $figures['total_sales'], 'total_returns' => $figures['total_returns'],
                'total_cash' => round($actualCash, 2), 'total_card' => 0, 'total_shifts_count' => $closed->count(),
                'closed_at' => now(), 'notes' => trim((string) $notes) ?: null,
            ]);
            Shift::query()->whereIn('id', $closed->pluck('id'))->whereNull('daily_settlement_id')
                ->update(['daily_settlement_id' => $settlement->id]);

            return $settlement;
        });
    }

    private function find(int $tenantId, int $branchId, string $date): ?DailySettlement
    {
        return DailySettlement::query()->where('tenant_id', $tenantId)->where('branch_id', $branchId)
            ->whereDate('settlement_date', $date)->first();
    }

    /**
     * @param  Collection<int, Shift>  $closed
     * @return array{total_sales: float, total_returns: float, expected_cash: float}
     */
    private function figures(Collection $closed): array
    {
        $orders = fn (string $type): float => abs((float) Order::query()->whereIn('shift_id', $closed->pluck('id'))
            ->where('type', $type)->where('status', 'completed')->sum('total'));

        return ['total_sales' => $orders('pos'), 'total_returns' => $orders('return'),
            'expected_cash' => round((float) $closed->sum('actual_cash'), 2)];
    }
}
