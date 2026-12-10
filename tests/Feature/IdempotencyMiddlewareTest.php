<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\LoanApplicationWorld;
use Tests\TestCase;

/**
 * EnsureIdempotency on a test route that counts how often its action ran.
 *  G1: the same key with a different body is refused (422), not answered with the
 *      first request's stored response; the first request is not run again.
 *  G2: a refused request (4xx, here validation) frees its key, so the corrected
 *      retry with the same key is processed instead of getting 409.
 */
class IdempotencyMiddlewareTest extends TestCase
{
    use DatabaseTransactions, LoanApplicationWorld;

    private array $h;
    private int $runs = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLoanApplicationWorld();
        $this->h = $this->authHeaders($this->userWith([]));

        Route::middleware(['api', 'jwt.auth', 'idempotent:test.idempotent'])
            ->post('/api/test-idempotent', function (Request $request) {
                $request->validate(['amount' => 'required|numeric']);
                $this->runs++;
                $payload = ['success' => true, 'contract_id' => $request->contract_id, 'run' => $this->runs];
                \App\Models\IdempotencyKey::where('key', $request->header('Idempotency-Key'))
                    ->update(['status_code' => 200, 'response' => json_encode($payload), 'locked_at' => null]);
                return response()->json($payload);
            });
    }

    private function send(array $body, string $key)
    {
        return $this->postJson('/api/test-idempotent', $body, $this->h + ['Idempotency-Key' => $key]);
    }

    public function test_a_retry_gets_the_first_answer(): void
    {
        $key = (string) Str::uuid();
        $first = $this->send(['contract_id' => 1, 'amount' => 1000], $key)->assertOk();
        $retry = $this->send(['amount' => 1000, 'contract_id' => 1], $key)->assertOk();

        $this->assertEquals($first->json(), $retry->json());
        $this->assertSame(1, $this->runs);
    }

    public function test_the_same_key_for_another_request_is_refused(): void
    {
        $key = (string) Str::uuid();
        $this->send(['contract_id' => 1, 'amount' => 1000], $key)->assertOk();

        $this->send(['contract_id' => 2, 'amount' => 1000], $key)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'IDEMPOTENCY_KEY_REUSED');
        $this->assertSame(1, $this->runs);
    }

    public function test_a_validation_error_frees_the_key(): void
    {
        $key = (string) Str::uuid();
        $this->send(['contract_id' => 1], $key)->assertStatus(422);

        $this->send(['contract_id' => 1, 'amount' => 1000], $key)->assertOk();
        $this->assertSame(1, $this->runs);
    }
}
