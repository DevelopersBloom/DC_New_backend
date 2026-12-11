<?php

namespace Tests\Unit;

use App\Models\Contract;
use App\Services\ContractService;
use Carbon\Carbon;
use Tests\TestCase;

/**
 * B18 (Q12): when a due date falls on a weekend or holiday the payment moves to the
 * next working day, but interest is counted to the calendar date. 2026-10-10 is a
 * Saturday (due 10-12): that row has 30 days of interest, not 32, and the next row
 * starts on 10-10.
 */
class CalendarDateInterestTest extends TestCase
{
    private function invokeService(string $method, ...$args)
    {
        $service = app(ContractService::class);
        $m = new \ReflectionMethod($service, $method);
        $m->setAccessible(true);

        return $m->invoke($service, ...$args);
    }

    private function contract(string $type, string $date, string $deadline, int $months): Contract
    {
        $c = new Contract();
        $c->forceFill([
            'id' => 1, 'provided_amount' => 100000, 'interest_rate' => 0.1, 'fee_annual_rate' => 0,
            'kasko_amount' => 0, 'payment_type' => $type, 'deadline_days' => $months,
            'date' => $date, 'deadline' => $deadline,
        ]);

        return $c;
    }

    public function test_payment_day_schedule_counts_interest_to_the_calendar_date(): void
    {
        $rows = $this->invokeService('computeBrokenPeriodAnnuitySchedule', 100000.0, 0.1, 0.0, 3, Carbon::parse('2026-09-01'), 10);

        // [0] broken period 09-01 .. 09-10, then 10-10, 11-10, 12-10.
        $this->assertSame('2026-10-12', $rows[1]['business_due_date']);
        $this->assertSame('2026-10-10', $rows[1]['calendar_due_date']);
        $this->assertSame(30, $rows[1]['days']);
        $this->assertEqualsWithDelta(round(100000 * 0.001 * 30, 2), $rows[1]['interest'], 0.005);

        $this->assertSame('2026-10-10', $rows[2]['from_date']);
        $this->assertSame(31, $rows[2]['days']);
    }

    public function test_legacy_annuity_schedule_counts_interest_to_the_calendar_date(): void
    {
        $rows = $this->invokeService('buildAnnuitySchedule', $this->contract('amortized', '2026-09-10', '2026-12-10', 3), null, 1, 3);

        $this->assertSame('2026-10-12', $rows[0]['date']);
        $this->assertSame('2026-10-10', $rows[0]['calendar_due_date']);
        $this->assertSame(30, $rows[0]['days']);

        $this->assertSame('2026-10-10', $rows[1]['from_date']);
        $this->assertSame(31, $rows[1]['days']);
    }

    public function test_classic_schedule_charges_shifted_days_once(): void
    {
        $rows = $this->invokeService('buildClassicSchedule', $this->contract('classic', '2026-09-10', '2026-12-10', 3), null, 1);

        $this->assertSame('2026-10-12', $rows[0]['date']);
        $this->assertSame(30, $rows[0]['days']);   // was 32
        $this->assertSame(31, $rows[1]['days']);   // 10-10 .. 11-10
        $this->assertSame(30 + 1, $rows[2]['days']); // the last row counts its last day
    }

    public function test_classic_last_row_is_found_when_the_deadline_is_on_a_weekend(): void
    {
        $rows = $this->invokeService('buildClassicSchedule', $this->contract('classic', '2026-08-10', '2026-10-10', 2), null, 1);

        $this->assertCount(2, $rows);
        $last = $rows[1];
        $this->assertSame('2026-10-12', $last['date']);
        $this->assertTrue($last['last_payment']);
        $this->assertEquals(100000, $last['mother']);
        $this->assertSame(30 + 1, $last['days']);
    }
}
