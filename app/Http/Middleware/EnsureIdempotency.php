<?php

namespace App\Http\Middleware;

use App\Models\IdempotencyKey;
use Closure;
use Illuminate\Http\Request;

class EnsureIdempotency
{
    public function handle(Request $request, Closure $next, string $route): mixed
    {
        $key = $request->header('Idempotency-Key');

        if (!$key) {
            return response()->json(['message' => 'Idempotency-Key header is required'], 400);
        }

        $userId = auth()->id();
        $hash   = $this->requestHash($request);
        $record = IdempotencyKey::where('key', $key)->first();

        if ($record) {
            if ($record->route !== $route || $record->user_id !== $userId) {
                return response()->json(['message' => 'Idempotency key does not match the request context'], 422);
            }

            if ($record->response !== null) {
                // G1: the same key with another request (e.g. another contract) is not a
                // retry: replaying the first answer would report a payment never made.
                if ($record->request_hash !== null && !hash_equals($record->request_hash, $hash)) {
                    return response()->json([
                        'error_code' => 'IDEMPOTENCY_KEY_REUSED',
                        'message'    => 'This Idempotency-Key was already used for a different request.',
                    ], 422);
                }

                return response()->json($record->response, $record->status_code);
            }

            if ($record->locked_at !== null && $record->locked_at->gt(now()->subSeconds(60))) {
                return response()->json(['message' => 'A request with this key is already being processed'], 409);
            }

            // No answer stored (refused, failed or crashed): this request is processed
            // and the key now belongs to it — a corrected retry may differ from the first.
            $record->update(['locked_at' => now(), 'request_hash' => $hash]);
        } else {
            IdempotencyKey::create([
                'key'          => $key,
                'route'        => $route,
                'user_id'      => $userId,
                'request_hash' => $hash,
                'locked_at'    => now(),
            ]);
        }

        $response = $next($request);

        // G2: a refused request (4xx, e.g. validation) or a server error (5xx) stored no
        // answer: clear the lock so the corrected retry with the same key is processed.
        if ($response->getStatusCode() >= 400) {
            IdempotencyKey::where('key', $key)->whereNull('response')->update(['locked_at' => null]);
        }

        return $response;
    }

    /** SHA-256 of the request input (body and query), keys sorted at every level. */
    private function requestHash(Request $request): string
    {
        $input = $request->all();
        $sort = function (&$value) use (&$sort) {
            if (is_array($value)) {
                ksort($value);
                array_walk($value, $sort);
            }
        };
        $sort($input);

        return hash('sha256', json_encode($input));
    }
}
