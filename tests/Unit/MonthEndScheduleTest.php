<?php

namespace Tests\Unit;

use App\Models\Contract;
use App\Services\ContractService;
use Tests\TestCase;

/**
 * A9: a contract started on the 29th–31st falls due on the same day, or on the last
 * day of a shorter month — never overflowing into the next month (01-31 + 1 month
 * was 03-03, and a classic schedule then stayed on the 3rd).
 */
class MonthEndScheduleTest extends TestCase
{
    private function rows(string $type, string $date, string $deadline, int $months): array
    {
        $c = new Contract();
        $c->forceFill([
            'id' => 1, 'provided_amount' => 100000, 'interest_rate' => 0.1, 'fee_annual_rate' => 0,
            'kasko_amount' => 0, 'payment_type' => $type, 'deadline_days' => $months,
            'date' => $date, 'deadline' => $deadline,
        ]);

        $service = app(ContractService::class);
        $method = $type === 'amortized' ? 'buildAnnuitySchedule' : 'buildClassicSchedule';
        $m = new \ReflectionMethod($service, $method);
        $m->setAccessible(true);

        return $type === 'amortized' ? $m->invoke($service, $c, null, 1, $months) : $m->invoke($service, $c, null, 1);
    }

    /** @dataProvider types */
    public function test_a_contract_of_the_31st_falls_due_on_month_ends(string $type): void
    {
        $rows = $this->rows($type, '2026-01-31', '2026-06-30', 5);

        $this->assertSame(
            ['2026-02-28', '2026-03-31', '2026-04-30', '2026-05-31', '2026-06-30'],
            array_column($rows, 'calendar_due_date')
        );
    }

    /** @dataProvider types */
    public function test_a_contract_of_the_29th_comes_back_to_the_29th(string $type): void
    {
        $rows = $this->rows($type, '2026-01-29', '2026-06-29', 5);

        $this->assertSame(
            ['2026-02-28', '2026-03-29', '2026-04-29', '2026-05-29', '2026-06-29'],
            array_column($rows, 'calendar_due_date')
        );
    }

    public static function types(): array
    {
        return ['annuity' => ['amortized'], 'classic' => ['classic']];
    }
}
