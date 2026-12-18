<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\ApiShiftLedger;
use App\Services\DocumentNumber;
use App\Services\OfflineSale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ExpenseController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user() ?? auth()->user();
        $tenantId = $user->tenant_id;
        $branchId = $request->get('branch_id') ?? $user->branch_id;
        abort_if(! $branchId, 422, 'حدد الفرع لعرض المصروفات.');

        $expenses = Payment::where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->where('type', 'payment')
            ->latest()
            ->get();

        return response()->json([
            'expenses' => $expenses,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'exists:branches,id'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'payment_method' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
            'offline_sold_at' => ['nullable', 'date'],
        ]);

        $user = $request->user() ?? auth()->user();
        $tenantId = $user->tenant_id;
        $branchId = $validated['branch_id'];

        $payment = DB::transaction(function () use ($validated, $user, $tenantId, $branchId): Payment {
            $activeShift = ApiShiftLedger::activeForWrite($tenantId, (int) $branchId, $user->id);

            return Payment::create([
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'created_by' => $user->id,
                'shift_id' => $activeShift?->id,
                'type' => 'payment',
                'voucher_number' => DocumentNumber::voucher((int) $tenantId, 'payment'),
                'amount' => $validated['amount'],
                'payment_method' => $validated['payment_method'] ?? 'cash',
                // Made without internet and sent later: it keeps the time it was paid.
                'payment_date' => OfflineSale::soldAt($validated) ?? now(),
                'notes' => $validated['notes'] ?? 'مصروفات نقدية من الصندوق',
            ]);
        });

        return response()->json([
            'message' => 'تم تسجيل المصروف بنجاح',
            'expense' => $payment,
        ], 201);
    }
}
