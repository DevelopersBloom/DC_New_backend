<?php

namespace Tests\Unit;

use App\Models\Client;
use App\Models\Contract;
use App\Models\Payment;
use App\Models\User;
use App\Services\ContractService;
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
 * 1,000,000 at 0.05 %/day, fee 12 %/year, 12 months from 2026-01-15.
 */
class ServiceFeeScheduleTest extends TestCase
{
    use DatabaseTransactions;

    private Contract $contract;

    protected function setUp(): void
    {
        parent::setUp();

        DB::statement("SET SESSION sql_mode = ''");
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');

        $user = User::first() ?? tap(new User(), fn ($u) => $u->forceFill(['id' => 1, 'pawnshop_id' => 1]));
        Auth::setUser($user);

        $client = new Client();
        $client->forceFill(['name' => 'Service', 'surname' => 'Fee'])->saveQuietly();

        $this->contract = new Contract();
        $this->contract->forceFill([
            'client_id' => $client->id,
            'provided_amount' => 1000000, 'left' => 1000000, 'mother' => 1000000, 'estimated_amount' => 1500000,
            'interest_rate' => 0.05, 'fee_annual_rate' => 12, 'penalty' => 0.1, 'lump_rate' => 0,
            'payment_type' => 'amortized', 'deadline_days' => 12, 'status' => 'initial',
            'date' => '2026-01-15', 'provided_at' => '2026-01-15', 'deadline' => '2027-01-15',
        ]);
        $this->contract->saveQuietly();

        $service = app(ContractService::class);
        $build = new \ReflectionMethod($service, 'createAnnuityPayment');
        $build->setAccessible(true);
        $build->invoke($service, $this->contract, '2026-01-15', 1, 12);
    }

    protected function tearDown(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        parent::tearDown();
    }

    public function test_every_row_adds_up_to_its_amount(): void
    {
        $rows = Payment::where('contract_id', $this->contract->id)->orderBy('id')->get();
        $this->assertCount(12, $rows);

        foreach ($rows as $i => $row) {
            $this->assertGreaterThan(0, (float) $row->service_fee_payment, 'row ' . ($i + 1) . ' has no fee');
            $this->assertEqualsWithDelta(
                (float) $row->amount,
                (float) $row->principal_payment + (float) $row->interest_payment + (float) $row->service_fee_payment,
                0.01,
                'row ' . ($i + 1) . ': principal + interest + fee ≠ amount'
            );
        }

        $this->assertEqualsWithDelta(1000000, (float) $rows->sum('principal_payment'), 0.05);
    }

    public function test_the_fee_is_daily_on_the_outstanding_balance(): void
    {
        [$first, $second] = Payment::where('contract_id', $this->contract->id)->orderBy('id')->take(2)->get();

        $this->assertEqualsWithDelta(1000000 * 0.12 / 365 * $first->days, (float) $first->service_fee_payment, 0.01);
        $this->assertEqualsWithDelta((float) $first->remaining * 0.12 / 365 * $second->days, (float) $second->service_fee_payment, 0.01);
    }

    public function test_the_schedule_total_is_the_amount(): void
    {
        $schedule = Contract::find($this->contract->id)->payment_schedule;
        $rows = Payment::where('contract_id', $this->contract->id)->orderBy('id')->get();

        foreach ($rows as $i => $row) {
            $this->assertEqualsWithDelta((float) $row->amount, (float) $schedule[$i]['total'], 0.01, 'fee counted twice in the total');
        }
    }
}
