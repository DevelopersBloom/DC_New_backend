<?php

namespace Tests\Unit;

use App\Models\Client;
use App\Models\Contract;
use App\Models\Payment;
use App\Models\User;
use App\Services\ContractService;
use App\Services\Schedule\ScheduleRegenerator;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A1 (owner: option a): the service fee is daily on the outstanding balance, like
 * interest, and the fee column holds the fee taken out of the installment, so on every
 * row principal + interest + fee = amount. The schedule's total is the amount (the fee
 * is inside it), as on the payment_day path.
 *
 * A3: the payment_day schedule and schedule regeneration read the fee from
 * fee_annual_rate (they read a service_fee field that does not exist, so no fee).
 *
 * 1,000,000 at 0.05 %/day, fee 12 %/year, 12 months.
 */
class ServiceFeeScheduleTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        DB::statement("SET SESSION sql_mode = ''");
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');

        $user = User::first() ?? tap(new User(), fn ($u) => $u->forceFill(['id' => 1, 'pawnshop_id' => 1]));
        Auth::setUser($user);
    }

    protected function tearDown(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        parent::tearDown();
    }

    private function contract(string $date, ?int $paymentDay = null): Contract
    {
        $client = new Client();
        $client->forceFill(['name' => 'Service', 'surname' => 'Fee'])->saveQuietly();

        $contract = new Contract();
        $contract->forceFill([
            'client_id' => $client->id,
            'provided_amount' => 1000000, 'left' => 1000000, 'mother' => 1000000, 'estimated_amount' => 1500000,
            'interest_rate' => 0.05, 'fee_annual_rate' => 12, 'penalty' => 0.1, 'lump_rate' => 0,
            'payment_type' => 'amortized', 'deadline_days' => 12, 'status' => 'initial', 'payment_day' => $paymentDay,
            'date' => $date, 'provided_at' => $date,
            'deadline' => \Carbon\Carbon::parse($date)->addMonths($paymentDay ? 13 : 12)->toDateString(),
        ]);
        $contract->saveQuietly();

        $service = app(ContractService::class);
        $build = new \ReflectionMethod($service, 'createAnnuityPayment');
        $build->setAccessible(true);
        $build->invoke($service, $contract, $date, 1, 12);
        if (!$paymentDay) {
            Payment::where('contract_id', $contract->id)->orderByDesc('id')->first()->update(['last_payment' => 1]);
        }

        return $contract->fresh();
    }

    private function rows(Contract $contract)
    {
        return Payment::where('contract_id', $contract->id)->where('type', 'regular')->orderBy('id')->get();
    }

    private function assertRowsAddUp($rows, bool $feeOnEveryRow = true): void
    {
        foreach ($rows as $i => $row) {
            if ($feeOnEveryRow) {
                $this->assertGreaterThan(0, (float) $row->service_fee_payment, 'row ' . ($i + 1) . ' has no fee');
            }
            $this->assertEqualsWithDelta(
                (float) $row->amount,
                (float) $row->principal_payment + (float) $row->interest_payment + (float) $row->service_fee_payment,
                0.01,
                'row ' . ($i + 1) . ': principal + interest + fee ≠ amount'
            );
        }
        $this->assertEqualsWithDelta(1000000, (float) $rows->sum('principal_payment'), 0.05);
    }

    public function test_every_row_adds_up_to_its_amount(): void
    {
        $rows = $this->rows($this->contract('2026-01-15'));

        $this->assertCount(12, $rows);
        $this->assertRowsAddUp($rows);
    }

    public function test_the_fee_is_daily_on_the_outstanding_balance(): void
    {
        [$first, $second] = $this->rows($this->contract('2026-01-15'));

        $this->assertEqualsWithDelta(1000000 * 0.12 / 365 * $first->days, (float) $first->service_fee_payment, 0.01);
        $this->assertEqualsWithDelta((float) $first->remaining * 0.12 / 365 * $second->days, (float) $second->service_fee_payment, 0.01);
    }

    public function test_the_schedule_total_is_the_amount(): void
    {
        $contract = $this->contract('2026-01-15');
        $schedule = $contract->payment_schedule;

        foreach ($this->rows($contract) as $i => $row) {
            $this->assertEqualsWithDelta((float) $row->amount, (float) $schedule[$i]['total'], 0.01, 'fee counted twice in the total');
        }
    }

    /** A3: the broken period stays interest only; every installment after it carries the fee. */
    public function test_a_payment_day_schedule_charges_the_fee(): void
    {
        $rows = $this->rows($this->contract('2026-01-05', 20));
        $broken = $rows->first();
        $installments = $rows->slice(1)->values();

        $this->assertTrue((bool) $broken->is_broken_period);
        $this->assertEqualsWithDelta(0.0, (float) $broken->service_fee_payment, 0.001);
        $this->assertCount(12, $installments);
        $this->assertRowsAddUp($installments);
        $this->assertEqualsWithDelta(1000000 * 0.12 / 365 * $installments[0]->days, (float) $installments[0]->service_fee_payment, 0.01);
    }

    /** A3: a regenerated schedule keeps charging the fee. */
    public function test_regenerated_rows_charge_the_fee(): void
    {
        $start    = now()->subDays(5)->toDateString();
        $contract = $this->contract($start);

        $preview = app(ScheduleRegenerator::class)->preview($contract, now()->toDateString());
        $new = $preview['new']['rows'];

        $this->assertNotEmpty($new);
        $first = $new[0];
        $fee   = $first['total'] - $first['principal'] - $first['interest'];
        $this->assertEqualsWithDelta($preview['balance'] * 0.12 / 365 * $first['days'], $fee, 0.02, 'regenerated row has no fee');
    }
}
