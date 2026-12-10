<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Contract;
use App\Models\Discount;
use App\Models\Payment;
use App\Services\ContractService;
use App\Services\DiscountService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\LoanApplicationWorld;
use Tests\TestCase;

/**
 * F1: POST /admin/answer-discount is guarded by the respond_discount permission (the
 * route asked for "respond_discounts", which no one has, so every answer was 403).
 *
 * Bare contract/client rows (no reference data locally): strict mode and FK checks
 * are relaxed; DatabaseTransactions rolls everything back.
 */
class AnswerDiscountTest extends TestCase
{
    use DatabaseTransactions, LoanApplicationWorld;

    private Contract $contract;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLoanApplicationWorld();

        DB::statement("SET SESSION sql_mode = ''");
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');

        $client = new Client();
        $client->forceFill(['name' => 'Answer', 'surname' => 'Discount'])->saveQuietly();

        // Disbursed 4 months ago, nothing paid: penalty due.
        $start = now()->subMonths(4)->toDateString();
        $this->contract = new Contract();
        $this->contract->forceFill([
            'client_id' => $client->id,
            'provided_amount' => 120000, 'left' => 120000, 'mother' => 120000, 'estimated_amount' => 160000,
            'interest_rate' => 0.15, 'penalty' => 0.1, 'lump_rate' => 0,
            'payment_type' => 'amortized', 'deadline_days' => 6, 'status' => 'initial',
            'date' => $start, 'provided_at' => $start, 'deadline' => now()->addMonths(2)->toDateString(),
            'pawnshop_id' => $this->pawnshop->id,
        ]);
        $this->contract->saveQuietly();

        $service = app(ContractService::class);
        $build = new \ReflectionMethod($service, 'createAnnuityPayment');
        $build->setAccessible(true);
        Auth::setUser($this->userWith([]));
        $build->invoke($service, $this->contract, $start, 1, 6);
        Payment::where('contract_id', $this->contract->id)->orderByDesc('id')->first()->update(['last_payment' => 1]);
    }

    protected function tearDown(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        parent::tearDown();
    }

    private function pending(float $amount = 500): Discount
    {
        return app(DiscountService::class)->requestDiscount(['amount' => $amount, 'contract_id' => $this->contract->id]);
    }

    private function answer(Discount $discount, string $status, array $permissions)
    {
        return $this->postJson('/api/admin/answer-discount', ['id' => $discount->id, 'status' => $status],
            $this->authHeaders($this->userWith($permissions)));
    }

    public function test_a_user_with_respond_discount_can_accept_and_reject(): void
    {
        $accepted = $this->pending();
        $this->answer($accepted, 'accept', ['respond_discount'])->assertOk();
        $this->assertSame(Discount::ACCEPTED, $accepted->fresh()->status);

        $rejected = $this->pending();
        $this->answer($rejected, 'reject', ['respond_discount'])->assertOk();
        $this->assertSame(Discount::REJECTED, $rejected->fresh()->status);
    }

    public function test_a_discount_is_answered_once(): void
    {
        $discount = $this->pending();
        $this->answer($discount, 'accept', ['respond_discount'])->assertOk();

        $this->answer($discount, 'accept', ['respond_discount'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'DISCOUNT_ALREADY_ANSWERED');
    }

    public function test_a_user_without_the_permission_is_refused(): void
    {
        $discount = $this->pending();

        $this->answer($discount, 'accept', [])->assertForbidden();
        $this->assertSame(Discount::PENDING, $discount->fresh()->status);
    }
}
