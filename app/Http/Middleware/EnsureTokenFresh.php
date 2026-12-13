<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * CU7: rejects a token issued before the user's password last changed (an admin
 * reset or the user's own change), so old sessions stop working. Tokens without
 * the `pwd` claim (issued before this check existed) are rejected too. Must run
 * after jwt.auth / auth:api.
 */
class EnsureTokenFresh
{
    public function handle(Request $request, Closure $next)
    {
        $user = auth('api')->user();

        if ($user) {
            $claim = auth('api')->payload()->get('pwd');

            if (!is_string($claim) || !hash_equals($user->passwordFingerprint(), $claim)) {
                return response()->json([
                    'code'    => 'token_revoked',
                    'message' => 'Գաղտնաբառը փոխվել է։ Մուտք գործեք նորից։',
                ], 401);
            }
        }

        return $next($request);
    }
}
