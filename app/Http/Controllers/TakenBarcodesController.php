<?php

namespace App\Http\Controllers;

use App\Models\ProductBarcode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Which of the entered barcodes belong to another product, so the product form can warn before saving.
 * A plain request on purpose: as a Livewire call it would overlap with adding a field during fast
 * scans, and the older state it returns would erase what was scanned meanwhile.
 */
class TakenBarcodesController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $productId = $request->integer('product');
        Gate::authorize($productId > 0 ? 'products.edit' : 'products.create');
        $request->validate([
            'barcodes' => ['required', 'array', 'max:50'],
            'barcodes.*' => ['required', 'string', 'max:255'],
        ]);

        $taken = ProductBarcode::query()
            ->with('product:id,name')
            ->where('tenant_id', (int) session('active_tenant_id'))
            ->whereIn('barcode', $request->array('barcodes'))
            ->when($productId > 0, fn ($query) => $query->where('product_id', '!=', $productId))
            ->get()
            ->map(fn (ProductBarcode $barcode): array => [
                'barcode' => (string) $barcode->barcode,
                'product' => $barcode->product?->name ?: 'منتج بدون اسم',
            ])
            ->values();

        return response()->json($taken);
    }
}
