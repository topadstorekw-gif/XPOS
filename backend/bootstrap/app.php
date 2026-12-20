<?php

// Integrity guard injected here by scripts/build-encrypted.sh (customer builds only)
/*__XPOS_INTEGRITY__*/

use App\Exceptions\BusinessException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Request language (ar / en) before anything can answer, errors included
        $middleware->prepend(\App\Http\Middleware\SetLocale::class);
        $middleware->encryptCookies(except: ['xpos_lang']);
        // Customer repair approval form (/r/{token}): no session; the unguessable token is the credential
        $middleware->validateCsrfTokens(except: ['r/*']);
        // Global license gate on EVERY api route (public paths are whitelisted inside the middleware)
        $middleware->api(prepend: [\App\Http\Middleware\ForceJsonResponse::class, \App\Http\Middleware\VerifyLicense::class]);
        $middleware->alias([
            'license' => \App\Http\Middleware\VerifyLicense::class,
            'permission' => \App\Http\Middleware\EnsurePermission::class,
            'active' => \App\Http\Middleware\EnsureUserIsActive::class,
            'idempotent' => \App\Http\Middleware\Idempotent::class,
        ]);
        $middleware->trustProxies(at: '*');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (\App\Services\License\LicenseException $e) {
            return response()->json($e->toArray(), \App\Services\License\LicenseException::STATUS);
        });

        $exceptions->render(function (BusinessException $e) {
            return response()->json([
                'success' => false,
                'error_code' => $e->errorCode,
                'message' => $e->getMessage(),
                'context' => $e->context ?: null,
            ], $e->status);
        });

        $exceptions->render(function (ValidationException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['success' => false, 'error_code' => 'validation_error', 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
            }
        });

        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['success' => false, 'error_code' => 'unauthenticated', 'message' => __('يرجى تسجيل الدخول')], 401);
            }
        });

        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                $model = $e->getPrevious() instanceof ModelNotFoundException ? class_basename($e->getPrevious()->getModel()) : null;

                return response()->json(['success' => false, 'error_code' => 'not_found', 'message' => $model ? __(':model غير موجود', ['model' => $model]) : __('غير موجود')], 404);
            }
        });
    })->create();
