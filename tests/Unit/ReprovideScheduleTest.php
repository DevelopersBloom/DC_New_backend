<?php

namespace Tests\Unit;

use App\Models\Contract;
use App\Services\ContractService;
use App\Services\Schedule\WorkingDays;
use Carbon\Carbon;
use Tests\TestCase;

/**
 * N3: a re-provide schedule ends on the contract deadline and continues PGI_ID
 * instead of building a new full term from the re-provide date.
 */
class ReprovideScheduleTest extends TestCase
{
    private function rows(Contract $contract, string $start, ?int $anchorDay, int $firstPgiId): array
    {
        $method = new \ReflectionMethod(ContractService::class, 'buildReprovideAnnuityRows');
        $method->setAccessible(true);

        return $method->invoke(
            new ContractService(),
            $contract,
            Carbon::parse($start, 'Asia/Yerevan')->startOfDay(),
            Carbon::parse($contract->deadline, 'Asia/Yerevan')->startOfDay(),
            $anchorDay,
            $firstPgiId
        );
    }

    private function contract(array $attributes = []): Contract
    {
        $contract = new Contract();
        $contract->forceFill(array_merge([
            'id'              => 1,
            'pawnshop_id'     => 1,
            'provided_amount' => 130000,   // 100,000 left + 30,000 re-provided
            'interest_rate'   => 0.15,
            'fee_annual_rate' => 0,
            'payment_day'     => null,
            'deadline_days'   => '6',
            'date'            => '2026-10-22',
            'deadline'        => '2027-04-22',
        ], $attributes));

        return $contract;
    }

    public function test_reprovide_without_months_ends_on_the_original_deadline(): void
    {
        $rows = $this->rows($this->contract(), '2026-12-04', null, 3);

        // Cadence kept on the 22nd: 12-22, 01-22, 02-22, 03-22, deadline 04-22.
        $this->assertCount(5, $rows);
        $this->assertSame('2026-12-04', $rows[0]['from_date']);
        $this->assertSame('2026-12-22', $rows[0]['date']);
        $this->assertSame(WorkingDays::next(Carbon::parse('2027-04-22'))->toDateString(), end($rows)['date']);
        $this->assertTrue(end($rows)['last_payment']);
        $this->assertEqualsWithDelta(0.0, end($rows)['remaining'], 0.01);
        $this->assertEqualsWithDelta(130000.0, array_sum(array_column($rows, 'principal_payment')), 0.05);
    }

    public function test_pgi_id_continues_from_the_given_number(): void
    {
        $rows = $this->rows($this->contract(), '2026-12-04', null, 7);

        $this->assertSame([7, 8, 9, 10, 11], array_column($rows, 'PGI_ID'));
    }

    public function test_reprovide_with_new_months_moves_installments_to_its_day(): void
    {
        // months = 6 at 2026-12-04 → deadline 2027-06-04, installments on the 4th.
        $rows = $this->rows($this->contract(['deadline' => '2027-06-04']), '2026-12-04', 4, 1);

        $this->assertCount(6, $rows);
        $this->assertSame(WorkingDays::next(Carbon::parse('2027-01-04'))->toDateString(), $rows[0]['date']);
        $this->assertSame(WorkingDays::next(Carbon::parse('2027-06-04'))->toDateString(), end($rows)['date']);
    }

    public function test_payment_day_contract_keeps_its_payment_day(): void
    {
        $rows = $this->rows($this->contract(['payment_day' => 10]), '2026-12-04', null, 1);

        // 12-10, 01-10, 02-10, 03-10, then the deadline 04-22.
        $this->assertCount(5, $rows);
        $this->assertSame(WorkingDays::next(Carbon::parse('2026-12-10'))->toDateString(), $rows[0]['date']);
        $this->assertSame(WorkingDays::next(Carbon::parse('2027-04-22'))->toDateString(), end($rows)['date']);
    }

    public function test_rows_add_up(): void
    {
        foreach ($this->rows($this->contract(['fee_annual_rate' => 12]), '2026-12-04', null, 1) as $row) {
            $this->assertEqualsWithDelta(
                $row['amount'],
                $row['principal_payment'] + $row['interest_payment'] + $row['service_fee_payment'],
                0.02
            );
        }
    }
}
