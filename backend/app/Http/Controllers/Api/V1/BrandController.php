<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Services\License\LicenseGuard;
use Illuminate\Http\Request;

class BrandController extends Controller
{
    /** GET /brands */
    public function index()
    {
        app(LicenseGuard::class)->require('inventory');

        return $this->ok(Brand::query()->where('is_active', true)->withCount('products')->orderBy('name')->get());
    }

    /** POST /brands { name } — quick add from the product form */
    public function store(Request $request)
    {
        app(LicenseGuard::class)->require('inventory');
        $data = $request->validate(['name' => 'required|string|max:100|unique:brands,name'], [], ['name' => __('اسم الماركة')]);

        return $this->created(Brand::create($data));
    }
}
