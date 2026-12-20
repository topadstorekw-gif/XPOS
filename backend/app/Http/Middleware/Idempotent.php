<?php

namespace App\Http\Middleware;

use App\Models\IdempotencyKey;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Idempotency-Key for create calls (invoices, transfers, vouchers, returns...).
 * - same key + same body, finished  → the stored answer is replayed (header Idempotent-Replayed: true), nothing runs twice
 * - same key while the first is running → 409 request_in_progress
 * - same key + different body         → 422 idempotency_key_reused
 * Only successful answers are stored; a failed call frees its key so the client can retry.
 */
class Idempotent
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = trim((string) $request->header('Idempotency-Key', ''));
        $user = $request->user();
        if ($key === '' || ! $user) {
            return $next($request);
        }
        if (strlen($key) > 100) {
            return $this->error('idempotency_key_invalid', __('مفتاح Idempotency-Key طويل جداً'), 422);
        }

        $route = $request->method().' '.($request->route()?->uri() ?? $request->path());
        $hash = hash('sha256', $route.'|'.json_encode($request->except(['attachment', 'photos', 'file', 'image'])));

        try {
            $row = IdempotencyKey::create(['key' => $key, 'user_id' => $user->id, 'route' => $route, 'request_hash' => $hash]);
        } catch (QueryException) {
            $row = IdempotencyKey::query()->where('user_id', $user->id)->where('key', $key)->first();
            if (! $row) {
                return $this->error('request_in_progress', __('الطلب قيد التنفيذ'), 409);
            }
            if ($row->request_hash !== $hash) {
                return $this->error('idempotency_key_reused', __('مفتاح Idempotency-Key مستخدم لطلب مختلف'), 422);
            }
            if ($row->status_code === null) {
                return $this->error('request_in_progress', __('نفس الطلب ما زال قيد التنفيذ — انتظر النتيجة'), 409);
            }

            return response($row->response, $row->status_code)
                ->header('Content-Type', 'application/json')->header('Idempotent-Replayed', 'true');
        }

        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            $row->delete();
            throw $e;
        }

        if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
            $row->update(['status_code' => $response->getStatusCode(), 'response' => $response->getContent()]);
        } else {
            $row->delete();
        }

        return $response;
    }

    protected function error(string $code, string $message, int $status): Response
    {
        return response()->json(['success' => false, 'error_code' => $code, 'message' => $message], $status);
    }
}
