<?php

namespace Tests\Unit;

use App\Models\Contract;
use App\Traits\ContractTrait;
use Tests\TestCase;

/**
 * N1 + T5: the early-payoff refund of the one-time fee is that fee × remaining
 * days / term days, and never more than the fee actually charged, which is
 * floored to 10 dram at disbursement.
 */
class EarlyRepaymentLumpRefundTest extends TestCase
{
    private function refund(float $mother, float $lumpRate, string $paymentDate): float
    {
        $contract = (new Contract())->forceFill([
            'mother'      => $mother,
            'lump_rate'   => $lumpRate,
            'date'        => '2026-10-28',
            'provided_at' => '2026-10-28',
            'deadline'    => '2027-01-28',
        ]);

        $calculator = new class {
            use ContractTrait;
        };

        return $calculator->calculateEarlyRepaymentLumpRefund($contract, $paymentDate);
    }

    public function test_refund_on_day_zero_equals_the_floored_fee_not_more(): void
    {
        // 123,456 × 2.5% = 3,086.4 → charged 3,080; refund was 3,090.
        $this->assertSame(3080.0, $this->refund(123456, 2.5, '2026-10-28'));
    }

    public function test_refund_is_proportional_to_the_remaining_days(): void
    {
        // 120,000 × 2.5% = 3,000 charged; 92-day term, 46 days left → 1,500.
        $this->assertSame(1500.0, $this->refund(120000, 2.5, '2026-12-13'));
    }

    public function test_no_refund_on_or_after_the_deadline(): void
    {
        $this->assertSame(0.0, $this->refund(120000, 2.5, '2027-01-28'));
    }
}
