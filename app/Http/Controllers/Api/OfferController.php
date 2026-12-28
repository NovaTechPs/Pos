<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BranchProduct;
use App\Models\ProductOffer;
use App\Services\ProductOfferWriter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The quantity offers page («العروض») for the apps. Every request names the branch the offer belongs to. */
class OfferController extends Controller
{
    public function __construct(private ProductOfferWriter $writer) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['branch_id' => ['required', 'integer'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:500']]);
        $offers = $this->offers($request)->with('product:id,name,product_number')->latest('created_at')->latest('id')
            ->paginate((int) ($data['per_page'] ?? 50));
        $prices = BranchProduct::query()->where('tenant_id', $this->staffUser($request)->tenant_id)->where('branch_id', $data['branch_id'])
            ->whereIn('product_id', $offers->pluck('product_id'))->pluck('retail_price', 'product_id');
        $offers->each(fn (ProductOffer $offer) => $offer->setAttribute('retail_price', (float) ($prices[$offer->product_id] ?? 0)));

        return response()->json(['offers' => $offers, 'can_edit' => $this->mayPrice($request)]);
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(['message' => 'تمت إضافة العرض بنجاح.', 'offer' => $this->save($request)], 201);
    }

    public function update(Request $request, int $offer): JsonResponse
    {
        return response()->json(['message' => 'تم تعديل العرض بنجاح.', 'offer' => $this->save($request, $offer)]);
    }

    public function destroy(Request $request, int $offer): JsonResponse
    {
        $request->validate(['branch_id' => ['required', 'integer']]);
        $this->ensureMayPrice($request);
        $this->offers($request)->findOrFail($offer)->delete();

        return response()->json(['message' => 'تم حذف العرض.']);
    }

    private function save(Request $request, ?int $offerId = null): ProductOffer
    {
        $tenantId = (int) $this->staffUser($request)->tenant_id;
        $data = $request->validate([
            'branch_id' => ['required', 'integer'],
            // An offer stays with its product; a new one names it.
            'product_id' => [$offerId ? 'prohibited' : 'required', 'integer',
                Rule::exists('products', 'id')->where('tenant_id', $tenantId)->whereNull('deleted_at')],
            'offer_quantity' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'offer_price' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'retail_price' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'start_at' => ['required', 'date'],
            'end_at' => ['nullable', 'date', 'after_or_equal:start_at'],
            'is_active' => ['required', 'boolean'],
        ]);
        $this->ensureMayPrice($request);
        $offer = $offerId ? $this->offers($request)->findOrFail($offerId) : null;
        $productId = (int) ($offer->product_id ?? $data['product_id']);
        $timezone = config('app.timezone');
        $startAt = Carbon::parse($data['start_at'])->setTimezone($timezone);
        $endAt = filled($data['end_at'] ?? null) ? Carbon::parse($data['end_at'])->setTimezone($timezone) : null;
        if ($data['is_active'] && $this->writer->overlaps($tenantId, (int) $data['branch_id'], $productId, $startAt, $endAt, $offerId)) {
            throw ValidationException::withMessages(['start_at' => 'يوجد عرض آخر متداخل لنفس الصنف والفرع في هذه الفترة.']);
        }

        return $this->writer->save($tenantId, (int) $this->staffUser($request)->id, [
            'branch_id' => (int) $data['branch_id'], 'product_id' => $productId,
            'offer_quantity' => $data['offer_quantity'], 'offer_price' => $data['offer_price'],
            'start_at' => $startAt, 'end_at' => $endAt, 'is_active' => (bool) $data['is_active'],
        ], $offer, $data['retail_price'] ?? null)->load('product:id,name,product_number');
    }

    /** @return Builder<ProductOffer> */
    private function offers(Request $request): Builder
    {
        return ProductOffer::query()->where('tenant_id', $this->staffUser($request)->tenant_id)->where('branch_id', $request->integer('branch_id'));
    }

    private function mayPrice(Request $request): bool
    {
        return in_array($request->integer('branch_id'), $this->staffUser($request)->priceEditableBranchIds((int) $this->staffUser($request)->tenant_id), true);
    }

    private function ensureMayPrice(Request $request): void
    {
        abort_unless($this->mayPrice($request), 403, 'لا تملك صلاحية تعديل أسعار هذا الفرع.');
    }
}
