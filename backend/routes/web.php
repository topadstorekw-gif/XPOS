<?php

use Illuminate\Support\Facades\Route;

// API-first backend: no web UI in this phase.
Route::get('/', fn () => response()->json(['name' => 'XPOS API', 'version' => config('app.version'), 'docs' => '/docs/API.md']));
