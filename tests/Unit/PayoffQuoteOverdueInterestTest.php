<?php

namespace Tests\Unit;

use App\Models\Contract;
use App\Models\Payment;
use App\Services\ContractService;
use App\Traits\ContractTrait;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * B04 (owner Q2, Q11(a)): the payoff quote charges interest on overdue principal.
 * 120,000 at 0.15 %/day, 3 months from 2026-09-01, nothing paid, payoff on day 75
 * (2026-11-15): interest is 120,000 × 0.15 % × 75 = 13,500, not the 11,661.40 of
 * the on-time schedule (row 2 there assumes row 1's principal was paid).
 *
 * The contract row is bare (no client/category): the local DB has no reference
 * data, so this session relaxes strict mode and FK checks; DatabaseTransactions
 * rolls everything back.
 */
class PayoffQuoteOverdueInterestTest extends TestCase
{
    use DatabaseTransactions;

    private Contract $contract;
    private object $calc;

    protected function setUp(): void
    {
        parent::setUp();

        DB::statement("SET SESSION sql_mode = ''");
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');

        $this->contract = new Contract();
        $this->contract->forceFill([
            'provided_amount' => 120000, 'mother' => 120000, 'estimated_amount' => 160000,
            'interest_rate' => 0.15, 'penalty' => 0.1, 'lump_rate' => 2.5,
            'payment_type' => 'amortized', 'deadline_days' => 3, 'status' => 'initial',
            'date' => '2026-09-01', 'provided_at' => '2026-09-01', 'deadline' => '2026-12-01',
        ]);
        $this->contract->saveQuietly();

        $service = app(ContractService::class);
        $build = new \ReflectionMethod($service, 'createAnnuityPayment');
        $build->setAccessible(true);
        $build->invoke($service, $this->contract, '2026-09-01', 1, 3);
        Payment::where('contract_id', $this->contract->id)->orderByDesc('id')->first()->update(['last_payment' => 1]);

        $this->calc = new class {
            use ContractTrait;
        };
    }

    protected function tearDown(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        parent::tearDown();
    }

    private function interestOn(string $date): float
    {
        return $this->calc->calculateFullPaymentQuote($this->contract->fresh(), $date)['interest_amount'];
    }

    public function test_overdue_principal_keeps_accruing_interest_in_the_quote(): void
    {
        $this->assertEqualsWithDelta(13500.00, $this->interestOn('2026-11-15'), 0.01);
    }

    public function test_on_time_quotes_are_unchanged(): void
    {
        $this->assertEqualsWithDelta(120000 * 0.0015 * 19, $this->interestOn('2026-09-20'), 0.01);
        $this->assertEqualsWithDelta(5400.00, $this->interestOn('2026-10-01'), 0.01);
    }

    public function test_the_quote_writes_nothing_to_the_schedule(): void
    {
        $before = Payment::where('contract_id', $this->contract->id)->orderBy('id')->pluck('interest_payment')->all();

        $this->interestOn('2026-11-15');

        $this->assertEquals($before, Payment::where('contract_id', $this->contract->id)->orderBy('id')->pluck('interest_payment')->all());
    }

    /** The quote equals what the late-payment recalculation charges for the same date. */
    public function test_quote_matches_the_late_payment_recalculation(): void
    {
        $quoted = $this->interestOn('2026-11-15');

        app(\App\Services\Payments\LatePaymentInterestRecalculator::class)->recalculate($this->contract->fresh(), '2026-11-15');

        $this->assertEqualsWithDelta($quoted, $this->interestOn('2026-11-15'), 0.01);
    }
}
