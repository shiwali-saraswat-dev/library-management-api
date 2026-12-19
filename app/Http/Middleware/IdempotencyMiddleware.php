<?php

namespace App\Http\Middleware;

use App\Exceptions\IdempotencyKeyRequiredException;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class IdempotencyMiddleware
{
    /** How long a finished response stays replayable. */
    private const TTL_MINUTES = 10;

    /** Max time one request may hold the key while it is being processed. */
    private const LOCK_SECONDS = 30;

    public function handle(Request $request, Closure $next): Response
    {
        // Apply only to mutating requests
        if (! in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $next($request);
        }

        $key = $request->header('Idempotency-Key');

        if (blank($key)) {
            throw new IdempotencyKeyRequiredException();
        }

        $cacheKey = $this->cacheKey($request, (string) $key);

        // Retry of a request that already finished: replay the stored response, do not run it again.
        if ($stored = Cache::get($cacheKey)) {
            return $this->replay($stored);
        }

        // Guard against two identical requests arriving at the same moment.
        $lock = Cache::lock($cacheKey.':lock', self::LOCK_SECONDS);

        if (! $lock->get()) {
            return response()->json([
                'message' => 'A request with this Idempotency-Key is still being processed.',
            ], 409);
        }

        try {
            // Re-check: the first request may have finished while we waited for the lock.
            if ($stored = Cache::get($cacheKey)) {
                return $this->replay($stored);
            }

            $response = $next($request);

            // Store everything except server errors, so a failed attempt can be retried with the same key.
            if ($response->getStatusCode() < 500) {
                Cache::put($cacheKey, [
                    'status' => $response->getStatusCode(),
                    'content' => $response->getContent(),
                    'content_type' => $response->headers->get('Content-Type', 'application/json'),
                ], now()->addMinutes(self::TTL_MINUTES));
            }

            return $response;
        } finally {
            $lock->release();
        }
    }

    /**
     * The key is scoped to the caller, method and path, so the same key sent by another user
     * or to another endpoint is never mistaken for a retry.
     */
    private function cacheKey(Request $request, string $key): string
    {
        $caller = $request->user('sanctum')?->id ?? $request->ip();

        return 'idempotency:'.sha1($caller.'|'.$request->method().'|'.$request->path().'|'.$key);
    }

    /** @param  array{status: int, content: string|false|null, content_type: string}  $stored */
    private function replay(array $stored): Response
    {
        return response((string) $stored['content'], $stored['status'])
            ->header('Content-Type', $stored['content_type'])
            ->header('Idempotent-Replayed', 'true');
    }
}