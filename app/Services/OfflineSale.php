<?php

namespace App\Services;

use App\Models\Shift;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;

/**
 * A sale the app made without internet and sends later. It already happened at the counter,
 * so the server keeps the time it was sold, the shift it was sold in (even if that shift has
 * since closed) and does not refuse it for stock the server no longer sees.
 */
class OfflineSale
{
    /** How far back an offline sale may be dated. */
    public const MAX_AGE_DAYS = 365;

    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return [
            'offline_sold_at' => ['nullable', 'date', 'prohibits:invoice_id'],
        ];
    }

    /**
     * When the sale happened. A device clock set in the future or more than a year back would
     * misdate the invoice, so the sync time is used instead rather than refusing a real sale.
     *
     * @param  array<string, mixed>  $validated
     */
    public static function soldAt(array $validated): ?CarbonInterface
    {
        if (empty($validated['offline_sold_at'])) {
            return null;
        }
        $now = Date::now();
        $soldAt = Date::parse((string) $validated['offline_sold_at'])->setTimezone(config('app.timezone'));

        return $soldAt->greaterThan($now) || $soldAt->lessThan($now->copy()->subDays(self::MAX_AGE_DAYS)) ? $now : $soldAt;
    }

    /**
     * The shift a synced sale belongs to: the shift it was sold in when the app sent one, otherwise the
     * cashier's open shift. The original shift must be the same cashier's, in the same branch. A request
     * without a sale time (older app versions) naming a shift that is not open is still refused.
     *
     * @param  array<string, mixed>  $validated
     */
    public static function shift(array $validated, int $tenantId, int $branchId, int $userId, ?Shift $activeShift): ?Shift
    {
        if (! isset($validated['offline_shift_id']) || $activeShift?->id === (int) $validated['offline_shift_id']) {
            return $activeShift;
        }

        $originalShift = self::soldAt($validated) === null ? null : Shift::query()->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)->where('opened_by', $userId)
            ->whereKey((int) $validated['offline_shift_id'])->lockForUpdate()->first();

        return $originalShift ?? throw ValidationException::withMessages([
            'offline_shift_id' => 'الوردية الأصلية للفواتير المحلية مغلقة أو تغيرت. راجع المزامنة قبل الحفظ.',
        ]);
    }
}
