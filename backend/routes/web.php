<?php

use Illuminate\Support\Facades\Route;

// API-first backend: no web UI in this phase.
Route::get('/', fn () => response()->json(['name' => 'XPOS API', 'version' => config('app.version'), 'docs' => '/docs/API.md']));

// Public invoice page (link sent by WhatsApp): /i/{token}?f=80mm|a4
Route::get('/i/{token}', [\App\Http\Controllers\Api\V1\PublicInvoiceController::class, 'page'])
    ->where('token', '[A-Za-z0-9-]+')->middleware('throttle:60,1');
