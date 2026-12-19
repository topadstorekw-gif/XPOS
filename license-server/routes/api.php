<?php

use App\Http\Controllers\Api\AdminAuthController;
use App\Http\Controllers\Api\LicenseAdminController;
use App\Http\Controllers\Api\VerifyController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // Called by customer installations
    Route::post('licenses/verify', VerifyController::class)->middleware('throttle:verify');

    // XPOS team admin API
    Route::post('admin/login', [AdminAuthController::class, 'login'])->middleware('throttle:10,1');

    Route::prefix('admin')->middleware('auth:sanctum')->group(function () {
        Route::post('logout', [AdminAuthController::class, 'logout']);
        Route::get('stats', [LicenseAdminController::class, 'stats']);
        Route::get('licenses', [LicenseAdminController::class, 'index']);
        Route::post('licenses', [LicenseAdminController::class, 'store']);
        Route::get('licenses/{license}', [LicenseAdminController::class, 'show']);
        Route::put('licenses/{license}', [LicenseAdminController::class, 'update']);
        Route::delete('licenses/{license}', [LicenseAdminController::class, 'destroy']);
        Route::post('licenses/{license}/renew', [LicenseAdminController::class, 'renew']);
        Route::post('licenses/{license}/suspend', [LicenseAdminController::class, 'suspend']);
        Route::post('licenses/{license}/activate', [LicenseAdminController::class, 'activate']);
        Route::delete('licenses/{license}/activations/{activation}', [LicenseAdminController::class, 'removeActivation']);
        Route::post('licenses/{license}/activations/{activation}/block', [LicenseAdminController::class, 'blockActivation']);
    });
});
