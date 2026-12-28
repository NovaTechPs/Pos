<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BranchProduct;
use App\Models\StockCount;
use App\Models\StockCountItem;
use App\Services\OfflineSale;
use App\Services\StockCountWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The stocktake page («الجرد») for the apps. Every request names the branch the count belongs to. */
class StockCountController extends Controller
{
    public function __construct(private StockCountWriter $writer) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['branch_id' => ['required', 'integer'], 'status' => ['nullable', 'in:draft,approved'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $counts = StockCount::query()->where('tenant_id', $request->user()->tenant_id)->where('branch_id', $data['branch_id'])
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->withCount('items')->with('creator:id,name')->latest('id')->paginate((int) ($data['per_page'] ?? 20));

        return response()->json(['counts' => $counts]);
    }

    public function show(Request $request, int $count): JsonResponse
    {
        return response()->json(['count' => $this->details($this->find($request, $count))]);
    }

    /** Saves a new count; with «approve» it also changes the stock in the same request. */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $count = DB::transaction(function () use ($request, $data): StockCount {
            $user = $request->user();

            return $this->save($this->writer->start((int) $user->tenant_id, (int) $data['branch_id'], (int) $user->id), $data, (int) $user->id);
        });

        return response()->json(['message' => $this->savedMessage($count), 'count' => $this->details($count)], 201);
    }

    /** Replaces the lines and notes of an open count; with «approve» it also changes the stock. */
    public function update(Request $request, int $count): JsonResponse
    {
        $data = $this->validated($request);
        $model = $this->find($request, $count);
        $model = DB::transaction(fn (): StockCount => $this->save($model, $data, (int) $request->user()->id));

        return response()->json(['message' => $this->savedMessage($model), 'count' => $this->details($model)]);
    }

    public function approve(Request $request, int $count): JsonResponse
    {
        $model = $this->find($request, $count);
        $model = $this->writer->approve($model, (int) $request->user()->id, $model->notes);

        return response()->json(['message' => $this->savedMessage($model), 'count' => $this->details($model)]);
    }

    public function destroy(Request $request, int $count): JsonResponse
    {
        $model = $this->find($request, $count);
        abort_if($model->isApproved(), 422, 'هذا الجرد معتمد ولا يمكن حذفه.');
        $model->delete();

        return response()->json(['message' => 'تم حذف مسودة الجرد.']);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'branch_id' => ['required', 'integer'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'approve' => ['nullable', 'boolean'],
            'items' => ['present', 'array', 'max:5000'],
            'items.*.product_id' => ['required', 'integer', 'distinct'],
            'items.*.counted_quantity' => ['required', 'numeric', 'min:0', 'max:999999999'],
            // Sold (negative) or received on the device before the count and not sent yet.
            'items.*.pending_quantity' => ['nullable', 'numeric', 'min:-999999999', 'max:999999999'],
            'offline_sold_at' => ['nullable', 'date'],
        ]);
    }

    /** @param array<string, mixed> $data */
    private function save(StockCount $count, array $data, int $userId): StockCount
    {
        $count = $this->writer->replaceLines($count, $data['items'], $data['notes'] ?? null);
        if (! ($data['approve'] ?? false)) {
            return $count;
        }
        /** @var array<int, array<string, mixed>> $items */
        $items = $data['items'];
        $pending = collect($items)->mapWithKeys(fn (array $item): array => [(int) $item['product_id'] => (float) ($item['pending_quantity'] ?? 0)])->all();

        return $this->writer->approve($count, $userId, $data['notes'] ?? null, OfflineSale::soldAt($data), $pending);
    }

    private function savedMessage(StockCount $count): string
    {
        return $count->isApproved() ? 'تم اعتماد الجرد وتعديل أرصدة الأصناف المعدودة.' : 'تم حفظ مسودة الجرد.';
    }

    private function find(Request $request, int $count): StockCount
    {
        $data = $request->validate(['branch_id' => ['required', 'integer']]);

        return StockCount::query()->where('tenant_id', $request->user()->tenant_id)
            ->where('branch_id', $data['branch_id'])->findOrFail($count);
    }

    /** @return array<string, mixed> */
    private function details(StockCount $count): array
    {
        $approved = $count->isApproved();
        $items = $count->items()->with('product:id,name,product_number,cost_price')->orderBy('id')->get();
        $stock = $approved ? collect() : BranchProduct::query()->where('tenant_id', $count->tenant_id)->where('branch_id', $count->branch_id)
            ->whereIn('product_id', $items->pluck('product_id'))->pluck('stock_quantity', 'product_id');

        return ['id' => $count->id, 'branch_id' => (int) $count->branch_id, 'count_number' => $count->count_number, 'status' => $count->status,
            'notes' => $count->notes, 'created_by' => $count->creator?->name, 'created_at' => $count->created_at?->toISOString(),
            'approved_at' => $count->approved_at?->toISOString(),
            'items' => $items->map(function (StockCountItem $item) use ($approved, $stock): array {
                $system = $approved ? (float) $item->system_quantity : (float) ($stock[$item->product_id] ?? 0);
                $cost = $approved ? (float) $item->unit_cost : (float) ($item->product->cost_price ?? 0);
                $difference = round((float) $item->counted_quantity - $system, 3);

                return ['product_id' => (int) $item->product_id, 'name' => $item->product?->name, 'product_number' => $item->product?->product_number,
                    'counted_quantity' => (float) $item->counted_quantity, 'system_quantity' => $system,
                    'difference' => $difference, 'value' => round($difference * $cost, 2)];
            })->values()];
    }
}
