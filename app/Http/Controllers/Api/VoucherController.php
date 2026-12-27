<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Party;
use App\Models\Payment;
use App\Services\ApiShiftLedger;
use App\Services\DocumentNumber;
use App\Services\OfflineSale;
use App\Services\PartyBalance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class VoucherController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $this->staffUser($request);
        $requestedType = $request->string('type')->toString();
        $allowed = match ($requestedType) {
            'receipt' => $user->hasPermission('accounting.receipt.view'),
            'payment' => $user->hasPermission('accounting.voucher.view') || $user->hasPermission('accounting.payments.view'),
            default => $user->hasPermission('accounting.receipt.view') || $user->hasPermission('accounting.voucher.view') || $user->hasPermission('accounting.payments.view'),
        };
        abort_unless($allowed, 403);
        $vouchers = Payment::query()->with('party')->where('tenant_id', $user->tenant_id)
            ->when($request->filled('type'), fn ($query) => $query->where('type', $request->string('type')))
            ->when($request->filled('branch_id'), fn ($query) => $query->where('branch_id', $request->integer('branch_id')))
            ->visibleTo($user)
            ->when($request->filled('from'), fn ($query) => $query->whereDate('payment_date', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($query) => $query->whereDate('payment_date', '<=', $request->date('to')))
            ->latest('payment_date')->paginate(min(100, max(1, $request->integer('per_page', 20))));

        return response()->json(['vouchers' => $vouchers]);
    }

    public function storeReceipt(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer'], 'customer_id' => ['nullable', 'integer'],
            'amount' => ['required', 'numeric', 'min:0.01'], 'payment_method' => ['nullable', 'in:cash,card,bank_transfer,cheque'],
            'payment_date' => ['nullable', 'date'], 'notes' => ['nullable', 'string', 'max:5000'],
            'offline_sold_at' => ['nullable', 'date'],
        ]);
        $user = $request->user();
        $branchId = (int) $validated['branch_id'];
        $payment = DB::transaction(function () use ($validated, $user, $branchId): Payment {
            $activeShift = ApiShiftLedger::activeForWrite($user->tenant_id, $branchId, $user->id);
            $customer = ! empty($validated['customer_id'])
                ? Party::query()->where('tenant_id', $user->tenant_id)->whereIn('type', ['customer', 'supplier', 'both'])
                    ->where('is_active', true)->lockForUpdate()->findOrFail((int) $validated['customer_id'])
                : null;
            $previous = $customer ? (float) $customer->current_balance : null;
            $payment = Payment::create([
                'tenant_id' => $user->tenant_id, 'branch_id' => $branchId, 'created_by' => $user->id,
                'party_id' => $customer?->id, 'shift_id' => $activeShift?->id, 'type' => 'receipt',
                'voucher_number' => DocumentNumber::voucher((int) $user->tenant_id, 'receipt'),
                'amount' => $validated['amount'], 'payment_method' => $validated['payment_method'] ?? 'cash',
                // A receipt made without internet and sent later keeps the time it was made.
                'payment_date' => $validated['payment_date'] ?? OfflineSale::soldAt($validated) ?? now(),
                'notes' => $validated['notes'] ?? 'سند قبض نقدي',
            ]);
            if ($customer) {
                app(PartyBalance::class)->applySale($customer, -((float) $validated['amount']));
                // The customer's balance before and after, for the printed voucher.
                $payment->load('party:id,name,type,current_balance')
                    ->setAttribute('previous_balance', $previous)
                    ->setAttribute('current_balance', $customer->fresh()->current_balance);
            }

            return $payment;
        });

        return response()->json(['message' => 'تم إصدار سند القبض بنجاح', 'voucher' => $payment], 201);
    }

    public function storePayment(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer'], 'supplier_id' => ['nullable', 'integer'],
            'amount' => ['required', 'numeric', 'min:0.01'], 'payment_method' => ['required', 'in:cash,card,bank_transfer,cheque'],
            'payment_date' => ['nullable', 'date'], 'notes' => ['nullable', 'string', 'max:5000'],
            // A voucher to no supplier is an expense and needs its type, as on the web «سند مصروف».
            'expense_category' => ['nullable', 'required_without:supplier_id', 'string', 'in:'.implode(',', Payment::EXPENSE_CATEGORIES)],
        ]);
        $user = $request->user();
        $branchId = (int) $validated['branch_id'];
        $payment = DB::transaction(function () use ($validated, $user, $branchId): Payment {
            $activeShift = ApiShiftLedger::activeForWrite($user->tenant_id, $branchId, $user->id);
            $supplier = ! empty($validated['supplier_id'])
                ? Party::query()->where('tenant_id', $user->tenant_id)->whereIn('type', ['customer', 'supplier', 'both'])
                    ->where('is_active', true)->lockForUpdate()->findOrFail((int) $validated['supplier_id'])
                : null;
            $payment = Payment::create([
                'tenant_id' => $user->tenant_id, 'branch_id' => $branchId, 'created_by' => $user->id,
                'party_id' => $supplier?->id, 'type' => 'payment', 'shift_id' => $activeShift?->id,
                'voucher_number' => DocumentNumber::voucher((int) $user->tenant_id, 'payment'),
                'amount' => $validated['amount'], 'payment_method' => $validated['payment_method'],
                'payment_date' => $validated['payment_date'] ?? now(), 'notes' => $validated['notes'] ?? null,
                'expense_category' => $supplier ? null : $validated['expense_category'],
            ]);
            if ($supplier) {
                app(PartyBalance::class)->applyPurchase($supplier, -((float) $validated['amount']));
            }

            return $payment;
        });

        // The supplier with its balance after the payment, for the printed voucher.
        $payment->load('party:id,name,type,current_balance');

        return response()->json([
            'message' => $payment->party_id ? 'تم إصدار سند الدفع بنجاح' : 'تم تسجيل المصروف بنجاح',
            'voucher' => $payment,
        ], 201);
    }
}
