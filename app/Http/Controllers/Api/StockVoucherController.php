<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\StockVoucher;
use App\Services\DeviceRecords;
use App\Services\OfflineSale;
use App\Services\StockVoucherWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The stock in/out vouchers page («سندات المخزون») for the apps. Every request names the voucher's branch. */
class StockVoucherController extends Controller
{
    private const RELATIONS = ['items:id,stock_voucher_id,product_id,quantity,unit_cost', 'items.product:id,name,product_number'];

    public function __construct(private StockVoucherWriter $writer, private DeviceRecords $deviceRecords) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['branch_id' => ['required', 'integer'], 'type' => ['nullable', 'in:in,out'],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'search' => ['nullable', 'string', 'max:100'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $search = trim($data['search'] ?? '');
        $vouchers = StockVoucher::query()->where('tenant_id', $this->staffUser($request)->tenant_id)->where('branch_id', $data['branch_id'])
            ->when($data['type'] ?? null, fn ($query, $type) => $query->where('type', $type))
            ->when($data['from'] ?? null, fn ($query, $from) => $query->whereDate('created_at', '>=', $from))
            ->when($data['to'] ?? null, fn ($query, $to) => $query->whereDate('created_at', '<=', $to))
            ->when($search !== '', fn ($query) => $query->where(fn ($match) => $match->whereLike('voucher_number', "%{$search}%")
                ->orWhereHas('items.product', fn ($product) => $product->whereLike('name', "%{$search}%")
                    ->orWhereLike('product_number', "%{$search}%"))))
            ->with(self::RELATIONS)->latest('id')->paginate((int) ($data['per_page'] ?? 50));

        return response()->json(['vouchers' => $vouchers]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $voucher = DB::transaction(function () use ($request, $data): StockVoucher {
            $voucher = $this->writer->save($this->staffUser($request), (int) $data['branch_id'], $data['type'], $data['notes'] ?? null,
                $data['items'], createdAt: OfflineSale::soldAt($data));
            $this->deviceRecords->queueStockVoucher($voucher);

            return $voucher;
        });

        return response()->json(['message' => 'تم حفظ السند '.$voucher->voucher_number.' بنجاح.', 'voucher' => $voucher->load(self::RELATIONS)], 201);
    }

    public function update(Request $request, int $voucher): JsonResponse
    {
        $this->refuseOnDevice('عدّل سندات المخزون من النظام المركزي بعد ترحيلها.');
        $data = $this->validated($request);
        $saved = $this->writer->save($this->staffUser($request), (int) $data['branch_id'], $data['type'], $data['notes'] ?? null,
            $data['items'], $this->find($request, $voucher));

        return response()->json(['message' => 'تم تعديل السند '.$saved->voucher_number.' بنجاح.', 'voucher' => $saved->load(self::RELATIONS)]);
    }

    public function destroy(Request $request, int $voucher): JsonResponse
    {
        $this->refuseOnDevice('احذف سندات المخزون من النظام المركزي بعد ترحيلها.');
        $request->validate(['branch_id' => ['required', 'integer']]);
        $this->writer->delete($this->find($request, $voucher));

        return response()->json(['message' => 'تم حذف السند وعكس أثره من رصيد المخزون.']);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'branch_id' => ['required', 'integer'],
            'type' => ['required', 'in:in,out'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer', 'distinct'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999999.999'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0', 'max:999999999.99'],
            'offline_sold_at' => ['nullable', 'date'],
        ]);
        $known = Product::query()->where('tenant_id', $this->staffUser($request)->tenant_id)
            ->whereIn('id', array_column($data['items'], 'product_id'))->count();
        if ($known !== count($data['items'])) {
            throw ValidationException::withMessages(['items' => 'أحد أصناف السند غير موجود. حدّث الأصناف وأعد المحاولة.']);
        }

        return $data;
    }

    private function find(Request $request, int $voucher): StockVoucher
    {
        return StockVoucher::query()->where('tenant_id', $this->staffUser($request)->tenant_id)
            ->where('branch_id', $request->integer('branch_id'))->findOrFail($voucher);
    }

    private function refuseOnDevice(string $message): void
    {
        abort_if($this->deviceRecords->enabled(), 422, $message);
    }
}
