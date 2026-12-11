<?php

namespace Tests\Unit;

use App\Models\Payment;
use App\Models\Prepayment;
use App\Services\Payments\PrepaymentHandler;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * B20 (Q6): an early payment takes as income only the interest accrued to its date
 * that was not taken before. Row from 08-25, 120,000 at 0.15 %/day: on 09-15 the
 * accrued interest is 21 days = 3,780.
 */
class AccruedNotYetRecognizedTest extends TestCase
{
    use DatabaseTransactions;

    private Payment $row;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement("SET SESSION sql_mode = ''");
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');

        $this->row = new Payment();
        $this->row->forceFill([
            'contract_id' => 999999, 'type' => 'regular', 'status' => 'initial',
            'date' => '2026-09-25', 'from_date' => '2026-08-25', 'to_date' => '2026-09-25',
            'amount' => 43704.26, 'interest_payment' => 5580,
        ])->saveQuietly();
    }

    protected function tearDown(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        parent::tearDown();
    }

    public function test_nothing_paid_before_takes_all_accrued(): void
    {
        $this->assertEqualsWithDelta(3780, PrepaymentHandler::accruedNotYetRecognized(999999, $this->row, 0, 3780), 0.001);
    }

    public function test_interest_already_paid_is_not_taken_again(): void
    {
        // 2,880 (16 days) paid on 09-10 as income.
        $this->assertEqualsWithDelta(900, PrepaymentHandler::accruedNotYetRecognized(999999, $this->row, 2880, 3780), 0.001);
    }

    public function test_interest_deferred_to_the_bucket_was_not_income(): void
    {
        // 4,000 paid on 09-10: 2,880 income, 1,120 deferred into the row's bucket.
        $bucket = new Prepayment();
        $bucket->forceFill([
            'contract_id' => 999999, 'payment_id' => $this->row->id, 'due_date' => '2026-09-25',
            'amount' => 1120, 'principal_amount' => 0, 'interest_amount' => 1120, 'partial_amount' => 0, 'status' => 'unpaid',
        ])->saveQuietly();

        $this->assertEqualsWithDelta(900, PrepaymentHandler::accruedNotYetRecognized(999999, $this->row, 4000, 3780), 0.001);
    }

    public function test_never_negative(): void
    {
        $this->assertSame(0.0, PrepaymentHandler::accruedNotYetRecognized(999999, $this->row, 5580, 3780));
    }
}
