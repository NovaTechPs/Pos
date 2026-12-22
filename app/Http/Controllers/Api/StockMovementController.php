<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StockMovement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The stock ledger page («حركات المخزون») for the apps: a branch's movements, newest first. */
class StockMovementController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['branch_id' => ['required', 'integer'], 'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'], 'source_type' => ['nullable', 'string', 'max:50'],
            'search' => ['nullable', 'string', 'max:100'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $tenantId = (int) $request->user()->tenant_id;
        $search = trim($data['search'] ?? '');
        $movements = StockMovement::query()->where('tenant_id', $tenantId)->where('branch_id', $data['branch_id'])
            ->when($data['from'] ?? null, fn ($query, $from) => $query->whereDate('created_at', '>=', $from))
            ->when($data['to'] ?? null, fn ($query, $to) => $query->whereDate('created_at', '<=', $to))
            ->when($data['source_type'] ?? null, fn ($query, $type) => $query->where('source_type', $type))
            ->when($search !== '', fn ($query) => $query->whereHas('product', fn ($product) => $product->where(fn ($match) => $match
                ->where('name', 'like', "%{$search}%")->orWhere('product_number', 'like', "%{$search}%")
                ->orWhereHas('barcodes', fn ($barcodes) => $barcodes->where('tenant_id', $tenantId)->where('barcode', 'like', "%{$search}%")))))
            ->with('product:id,name,product_number')->latest('id')->paginate((int) ($data['per_page'] ?? 50));

        return response()->json(['movements' => $movements->through(fn (StockMovement $movement): array => [
            'id' => $movement->id, 'product_id' => (int) $movement->product_id, 'name' => $movement->product?->name,
            'product_number' => $movement->product?->product_number, 'source_type' => $movement->source_type,
            'source_id' => $movement->source_id, 'source_reference' => $movement->source_reference,
            'quantity_before' => (float) $movement->quantity_before, 'quantity' => (float) $movement->quantity,
            'quantity_after' => (float) $movement->quantity_after,
            // As the web shows it: the time on the store's clock.
            'time' => $movement->created_at->format('Y-m-d H:i'),
        ])]);
    }
}
