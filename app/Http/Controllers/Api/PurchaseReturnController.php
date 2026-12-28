<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Party;
use App\Models\Product;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\DataScope;
use App\Services\DeviceRecords;
use App\Services\DocumentNumber;
use App\Services\PurchaseReturnWriter;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** «مردود المشتريات» for the apps, under the rules of the web returns page. Every request names the branch. */
class PurchaseReturnController extends Controller
{
    public function __construct(private PurchaseReturnWriter $writer, private DataScope $scope, private DeviceRecords $deviceRecords) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['branch_id' => ['required', 'integer'],
            'payment_method' => ['nullable', 'in:cash,card,bank_transfer,cheque'],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'search' => ['nullable', 'string', 'max:100'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $search = trim($data['search'] ?? '');
        $query = PurchaseReturn::query()->where('tenant_id', $this->staffUser($request)->tenant_id)->where('branch_id', $data['branch_id'])
            ->whereNull('purchase_id')
            ->when($data['payment_method'] ?? null, fn ($query, $method) => $query->where('payment_method', $method))
            ->when($data['from'] ?? null, fn ($query, $from) => $query->whereDate('created_at', '>=', $from))
            ->when($data['to'] ?? null, fn ($query, $to) => $query->whereDate('created_at', '<=', $to))
            ->when($search !== '', fn ($query) => $query->where(fn ($match) => $match->whereLike('reference_number', "%{$search}%")
                ->orWhereHas('supplier', fn ($party) => $party->whereLike('name', "%{$search}%")->orWhereLike('phone', "%{$search}%"))));
        $this->scope->apply($query, $this->staffUser($request), 'returns');
        $returns = $query->with(['supplier:id,name', 'items'])->latest('created_at')->latest('id')->paginate((int) ($data['per_page'] ?? 50));
        $names = $this->productNames((int) $this->staffUser($request)->tenant_id, $returns->getCollection()->flatMap->items->pluck('product_id')->all());

        return response()->json(['returns' => $returns->through(fn (PurchaseReturn $return): array => $this->present($this->staffUser($request), $return, $names))]);
    }

    /** What may still be returned to one party, and at which price. */
    public function returnable(Request $request): JsonResponse
    {
        $data = $request->validate(['branch_id' => ['required', 'integer'], 'party_id' => ['required', 'integer'], 'except' => ['nullable', 'integer']]);
        $tenantId = (int) $this->staffUser($request)->tenant_id;
        Party::query()->where('tenant_id', $tenantId)->findOrFail($data['party_id']);
        $remaining = $this->writer->returnable($tenantId, (int) $data['party_id'], null, isset($data['except']) ? (int) $data['except'] : null);

        return response()->json([
            'unlimited' => $remaining === null,
            'show_tax' => TenantSetting::getBool($tenantId, 'show_tax', true),
            'remaining' => (object) ($remaining?->all() ?? []),
            'costs' => (object) $this->writer->latestCosts($tenantId, (int) $data['party_id'])->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $user = $this->staffUser($request);
        abort_if(! DataScope::unrestricted($user) && ! in_array((int) $data['branch_id'], $this->scope->creatableBranchIds($user, 'returns'), true),
            403, DataScope::refusal('returns'));
        $id = $this->saving(fn (): int => DB::transaction(function () use ($user, $data): int {
            $this->ensureReturnable((int) $user->tenant_id, $data);
            $data['reference_number'] = DocumentNumber::purchaseReturn((int) $user->tenant_id);
            $id = $this->writer->create((int) $user->tenant_id, (int) $data['branch_id'], (int) $user->id, $data);
            $this->deviceRecords->queuePurchaseReturn($id, $data, (int) $user->id);

            return $id;
        }));
        $return = $this->shown($user, $id);

        return response()->json(['message' => 'تم تسجيل مردود المشتريات '.$return['reference_number'].' وحفظ المخزون والرصيد.', 'return' => $return], 201);
    }

    public function update(Request $request, int $return): JsonResponse
    {
        abort_if($this->deviceRecords->enabled(), 422, 'على هذا الجهاز يُسجَّل المردود الجديد فقط. تعديل المرتجعات المحفوظة من النظام المركزي.');
        $data = $this->validated($request);
        $user = $this->staffUser($request);
        $saved = $this->changeable($request, $return);
        $this->saving(fn () => DB::transaction(function () use ($user, $data, $saved): void {
            $this->ensureReturnable((int) $user->tenant_id, $data, (int) $saved->id);
            $this->writer->update((object) $saved->getAttributes(), (int) $saved->branch_id, (int) $user->id,
                ['reference_number' => $saved->reference_number] + $data);
        }));

        return response()->json(['message' => 'تم تعديل مردود المشتريات '.$saved->reference_number.'.', 'return' => $this->shown($user, $return)]);
    }

    public function destroy(Request $request, int $return): JsonResponse
    {
        abort_if($this->deviceRecords->enabled(), 422, 'احذف المردود من النظام المركزي بعد ترحيله، مثل الفواتير المحفوظة.');
        $request->validate(['branch_id' => ['required', 'integer']]);
        $saved = $this->changeable($request, $return);
        $this->saving(fn () => $this->writer->delete((object) $saved->getAttributes(), (int) $this->staffUser($request)->id));

        return response()->json(['message' => 'تم حذف المردود وعكس أثره على المخزون والرصيد.']);
    }

    /**
     * What PurchaseReturnWriter takes, without the number.
     *
     * @return array{branch_id: int, date: string, party_id: int, discount_type: string, discount_rate: float, tax_percent: float,
     *     paid: float, payment_method: string, notes: ?string, lines: list<array{product_id: int, quantity: float, bonus?: float, price: float}>}
     */
    private function validated(Request $request): array
    {
        $tenantId = (int) $this->staffUser($request)->tenant_id;
        /**
         * @var array{branch_id: int, date: string, party_id: int, discount_type: string, discount_rate: float, tax_percent: float,
         *     paid: float, payment_method: string, notes?: ?string, items: array<int, array{product_id: int, quantity: float, bonus?: float, price: float}>} $data
         */
        $data = $request->validate([
            'branch_id' => ['required', 'integer'],
            'party_id' => ['required', 'integer', Rule::exists('parties', 'id')->where('tenant_id', $tenantId)->where('is_active', true)->whereNull('deleted_at')],
            'date' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.product_id' => ['required', 'integer', 'distinct'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01', 'max:999999999'],
            'items.*.bonus' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'items.*.price' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'discount_type' => ['required', 'in:fixed,percentage'],
            'discount_rate' => ['required', 'numeric', 'min:0'],
            'tax_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'paid' => ['required', 'numeric', 'min:0'],
            'payment_method' => ['required', 'in:cash,card,bank_transfer,cheque'],
        ], [], ['party_id' => 'الزبون / المورد']);

        return ['notes' => trim((string) ($data['notes'] ?? '')) ?: null, 'lines' => array_values($data['items'])] + $data;
    }

    /** @param  array<string, mixed>  $data */
    private function ensureReturnable(int $tenantId, array $data, ?int $except = null): void
    {
        $ids = array_map('intval', array_column($data['lines'], 'product_id'));
        // Like the returns page, a desktop device holds only part of the history, so nothing is limited there.
        $remaining = $this->deviceRecords->enabled() ? null : $this->writer->returnable($tenantId, (int) $data['party_id'], $ids, $except);
        if ($remaining === null) {
            return;
        }
        foreach ($data['lines'] as $line) {
            $left = (float) ($remaining[(int) $line['product_id']] ?? 0);
            if ((float) $line['quantity'] + (float) ($line['bonus'] ?? 0) > $left + 0.00001) {
                $name = $this->productNames($tenantId, [(int) $line['product_id']])[(int) $line['product_id']] ?? '';
                throw new DomainException("كمية المرتجع من «{$name}» تتجاوز ما اشتُري من هذا الحساب ولم يُرجع بعد ({$left}).");
            }
        }
    }

    private function changeable(Request $request, int $id): PurchaseReturn
    {
        $query = PurchaseReturn::query()->where('tenant_id', $this->staffUser($request)->tenant_id)->where('branch_id', $request->integer('branch_id'))->whereNull('purchase_id');
        $this->scope->apply($query, $this->staffUser($request), 'returns');
        $return = $query->findOrFail($id);
        abort_unless($this->mayChange($this->staffUser($request), $return), 403, DataScope::refusal('returns'));

        return $return;
    }

    private function mayChange(User $user, PurchaseReturn $return): bool
    {
        return $user->can('returns.create') && $this->scope->canChange($user, 'returns', (int) $return->branch_id, $return->created_by ? (int) $return->created_by : null);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $save
     * @return T
     */
    private function saving(callable $save): mixed
    {
        try {
            return $save();
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['items' => $exception->getMessage()]);
        }
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return array<int, string>
     */
    private function productNames(int $tenantId, array $ids): array
    {
        return Product::withTrashed()->where('tenant_id', $tenantId)->whereIn('id', array_unique($ids))->pluck('name', 'id')->all();
    }

    /** @return array<string, mixed> */
    private function shown(User $user, int $id): array
    {
        $return = PurchaseReturn::query()->where('tenant_id', $user->tenant_id)->with(['supplier:id,name', 'items'])->findOrFail($id);

        return $this->present($user, $return, $this->productNames((int) $user->tenant_id, $return->items->pluck('product_id')->all()));
    }

    /**
     * @param  array<int, string>  $names
     * @return array<string, mixed>
     */
    private function present(User $user, PurchaseReturn $return, array $names): array
    {
        $tax = abs((float) $return->tax_amount);
        $net = abs((float) $return->total) - $tax;

        return [
            'id' => (int) $return->id, 'branch_id' => (int) $return->branch_id, 'reference_number' => $return->reference_number,
            'party_id' => (int) $return->supplier_id, 'party_name' => $return->supplier?->name,
            'date' => $return->created_at?->toDateString(), 'notes' => $return->notes,
            'discount_type' => $return->discount_type ?? 'fixed', 'discount_rate' => (float) $return->discount_rate,
            'tax_percent' => $net > 0 ? round($tax / $net * 100, 2) : 0.0,
            'subtotal' => (float) $return->subtotal, 'discount' => (float) $return->discount, 'tax_amount' => $tax,
            'total' => (float) $return->total, 'paid' => (float) $return->paid_amount, 'payment_method' => $return->payment_method ?? 'cash',
            'items' => $return->items->map(fn (PurchaseReturnItem $item): array => [
                'product_id' => (int) $item->product_id, 'name' => $names[$item->product_id] ?? null,
                'quantity' => (float) $item->quantity, 'bonus' => (float) $item->bonus_quantity, 'price' => (float) $item->unit_cost,
            ])->all(),
            'can_change' => $this->mayChange($user, $return),
        ];
    }
}
