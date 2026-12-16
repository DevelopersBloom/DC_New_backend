<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class LoginController extends Controller
{
    /** CU6: failed logins for one email from one IP before a lockout. */
    private const MAX_FAILED_PER_ACCOUNT = 5;

    /** CU6: failed logins (any email) from one IP before a lockout. */
    private const MAX_ATTEMPTS_PER_IP = 20;

    /** CU6: lockout length, in seconds, for both limits. */
    private const DECAY_SECONDS = 60;

    public function login(Request $request)
    {
        // CU6: the only limit was throttle:api (60 a minute per IP), so passwords
        // could be guessed. Lock one email+IP after 5 failures, and one IP after
        // 20 failures with any email; a successful login clears the email+IP count.
        // C15-1: only failures count toward the IP limit. Counting every login locked a
        // branch (all cashiers behind one IP) out after 20 good logins at shift start.
        $email = $request->input('email');
        $accountKey = 'login:account:' . Str::lower(trim(is_string($email) ? $email : '')) . '|' . $request->ip();
        $ipKey = 'login:ip:' . $request->ip();

        foreach ([[$accountKey, self::MAX_FAILED_PER_ACCOUNT], [$ipKey, self::MAX_ATTEMPTS_PER_IP]] as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $seconds = RateLimiter::availableIn($key);

                return response()->json([
                    'error' => 'Too many login attempts',
                    'message' => "Չափազանց շատ փորձեր։ Փորձեք կրկին {$seconds} վայրկյանից։",
                    'retry_after' => $seconds,
                ], 429)->header('Retry-After', $seconds);
            }
        }
        $credentials = $request->only('email', 'password');
        $rememberMe = $request->input('remember_me', false);

        if ($rememberMe) {
            // Set token expiration time to 2 weeks
            $token = auth('api')->setTTL(20160)->attempt($credentials);
        } else {
            // Default token expiration time
            $token = auth('api')->attempt($credentials);
        }

        if (!$token) {
            RateLimiter::hit($accountKey, self::DECAY_SECONDS);
            RateLimiter::hit($ipKey, self::DECAY_SECONDS);

            return response()->json(['error' => 'Unauthorized'], 401);
        }

        RateLimiter::clear($accountKey);

        return $this->respondWithToken($token);
    }

    public function getUser()
    {
        return response()->json(['user' => $this->userPayload(auth()->user())]);
    }

    public function refresh()
    {
        return $this->respondWithToken(auth()->refresh());
    }

    public function logout()
    {
        auth()->logout();
        return response()->json(['message' => 'Successfully logged out']);
    }

    protected function respondWithToken($token)
    {
        $ttl = auth('api')->factory()->getTTL();

        return response()->json([
            'success' => 'success',
            'access_token' => $token,
            'token_type' => 'bearer',
            'expires_in' => $ttl * 60,
            'user' => $this->userPayload(auth('api')->user())
        ]);
    }

    /**
     * The user as before, with the role taken from Spatie and the flat list of
     * permission names so the frontend can show/hide actions.
     */
    private function userPayload(?User $user): ?array
    {
        if (!$user) {
            return null;
        }

        $role = $user->getRoleNames()->first() ?? $user->role;
        $permissions = $user->getAllPermissions()->pluck('name')->values()->all();

        return array_merge($user->withoutRelations()->toArray(), [
            'role' => $role,
            'permissions' => $permissions,
        ]);
    }
}
