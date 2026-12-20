<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Services\License\LicenseGuard;
use Illuminate\Http\Request;

class CategoryController extends Controller
{
    public function index(Request $request)
    {
        app(LicenseGuard::class)->require('inventory');
        return $this->ok(Category::query()
            ->when($request->boolean('active_only'), fn ($q) => $q->where('is_active', true))
            ->withCount('products')->orderBy('sort_order')->orderBy('name')->get());
    }

    public function store(Request $request)
    {
        app(LicenseGuard::class)->require('inventory');
        $data = $this->validated($request);

        return $this->created(Category::create($data));
    }

    public function update(Request $request, Category $category)
    {
        app(LicenseGuard::class)->require('inventory');
        $category->update($this->validated($request, $category));

        return $this->ok($category, __('تم التحديث'));
    }

    public function destroy(Category $category)
    {
        app(LicenseGuard::class)->require('inventory');
        if ($category->products()->exists()) {
            throw new BusinessException(__('لا يمكن حذف تصنيف يحتوي على منتجات'), 'category_not_empty');
        }
        $category->delete();

        return $this->ok(null, __('تم الحذف'));
    }

    protected function validated(Request $request, ?Category $category = null): array
    {
        $data = $request->validate([
            'name' => ($category ? 'sometimes' : 'required').'|string|max:255',
            'name_en' => 'nullable|string|max:255',
            'parent_id' => 'nullable|exists:categories,id',
            'sort_order' => 'integer|min:0',
            'is_active' => 'boolean',
            'image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
        ]);
        if ($request->hasFile('image')) {
            $data['image_path'] = $request->file('image')->store('categories', 'public');
        }
        unset($data['image']);

        return $data;
    }
}
