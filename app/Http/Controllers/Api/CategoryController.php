<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Services\DeviceRecords;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CategoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $categories = Category::query()->where('tenant_id', $request->user()->tenant_id)
            ->withCount('products')->orderBy('sort_order')->orderBy('name')
            ->get(['id', 'name', 'code', 'description', 'sort_order', 'is_active'])->each->mergeCasts(['is_active' => 'boolean']);

        return response()->json(['categories' => $categories]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->refuseOnDevice();
        $category = Category::query()->create($this->validated($request) + ['tenant_id' => $request->user()->tenant_id]);

        return response()->json(['message' => 'تم إضافة التصنيف بنجاح.', 'category' => $category], 201);
    }

    public function update(Request $request, int $category): JsonResponse
    {
        $this->refuseOnDevice();
        $model = $this->find($request, $category);
        $model->update($this->validated($request, $model->id));

        return response()->json(['message' => 'تم تحديث التصنيف بنجاح.', 'category' => $model->fresh()]);
    }

    public function destroy(Request $request, int $category): JsonResponse
    {
        $this->refuseOnDevice();
        $model = $this->find($request, $category);
        abort_if($model->products()->exists(), 422, 'لا يمكن حذف التصنيف لأنه يحتوي على منتجات مرتبطة به.');
        $model->delete();

        return response()->json(['message' => 'تم حذف التصنيف.']);
    }

    private function find(Request $request, int $category): Category
    {
        return Category::query()->where('tenant_id', $request->user()->tenant_id)->findOrFail($category);
    }

    /** @return array{name: string, code: string|null, description: string|null, sort_order: int, is_active: bool} */
    private function validated(Request $request, ?int $ignoredId = null): array
    {
        $unique = fn (string $column) => Rule::unique('categories', $column)
            ->where('tenant_id', $request->user()->tenant_id)->ignore($ignoredId);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', $unique('name')],
            'code' => ['nullable', 'string', 'max:50', $unique('code')],
            'description' => ['nullable', 'string', 'max:500'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'is_active' => ['nullable', 'boolean'],
        ], ['name.unique' => 'يوجد تصنيف آخر بهذا الاسم.', 'code.unique' => 'كود التصنيف مستخدم لتصنيف آخر.']);

        return ['name' => trim($data['name']), 'code' => trim((string) ($data['code'] ?? '')) ?: null,
            'description' => trim((string) ($data['description'] ?? '')) ?: null,
            'sort_order' => (int) ($data['sort_order'] ?? 0), 'is_active' => (bool) ($data['is_active'] ?? true)];
    }

    /** A desktop device takes its categories from the central system. */
    private function refuseOnDevice(): void
    {
        abort_if(app(DeviceRecords::class)->enabled(), 422, 'التصنيفات تُدار من النظام المركزي.');
    }
}
