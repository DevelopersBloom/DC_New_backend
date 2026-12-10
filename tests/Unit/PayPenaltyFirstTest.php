<?php

namespace Tests\Unit;

use App\Models\Client;
use App\Models\Contract;
use App\Models\Payment;
use App\Models\PaymentEntry;
use App\Models\User;
use App\Services\Payments\PaymentService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * B16 (Q4b): money received pays the penalty due on the posting date first; what
 * is left goes on (to principal on make-partial-payment, to the schedule on
 * make-payment). Overdue row of 50 000 since 2026-11-30, penalty 0.1 %/day:
 * on 2026-12-10 the penalty is 10 × 0.1 % × 50 000 = 500.
 */
class PayPenaltyFirstTest extends TestCase
{
    use DatabaseTransactions;

    private Contract $contract;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement("SET SESSION sql_mode = ''");
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');

        $this->actingAs(User::factory()->create(), 'api');

        $client = new Client();
        $client->forceFill(['name' => 'Penalty', 'surname' => 'First'])->saveQuietly();

        $this->contract = new Contract();
        $this->contract->forceFill([
            'client_id' => $client->id, 'provided_amount' => 300000, 'estimated_amount' => 400000,
            'interest_rate' => 0.05, 'penalty' => 0.1, 'payment_type' => 'amortized', 'status' => 'initial',
            'date' => '2026-10-30', 'deadline' => '2027-10-30',
        ])->saveQuietly();

        $row = new Payment();
        $row->forceFill([
            'contract_id' => $this->contract->id, 'type' => 'regular', 'status' => 'initial',
            'date' => '2026-11-30', 'from_date' => '2026-10-30', 'to_date' => '2026-11-30',
            'amount' => 50000, 'principal_payment' => 40000, 'interest_payment' => 10000,
        ])->saveQuietly();
    }

    protected function tearDown(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        parent::tearDown();
    }

    private function pay(float $amount): array
    {
        return app(PaymentService::class)->payPenaltyFirst(
            Contract::find($this->contract->id), $amount, null, false, null, null, '2026-12-10'
        );
    }

    private function penaltyRows()
    {
        return Payment::where('contract_id', $this->contract->id)->where('type', 'penalty')->get();
    }

    public function test_the_penalty_is_paid_first_and_the_rest_is_returned(): void
    {
        $result = $this->pay(20000);

        $this->assertEquals(500, $result['penalty']);
        $this->assertEquals(19500, $result['amount']);
        $this->assertSame(10, $result['delay_days']);

        $rows = $this->penaltyRows();
        $this->assertCount(1, $rows);
        $this->assertEquals(500, $rows[0]->amount);
        $this->assertEquals(500, PaymentEntry::where('payment_id', $rows[0]->id)->sum('penalty_amount'));
    }

    public function test_less_than_the_penalty_all_goes_to_the_penalty(): void
    {
        $result = $this->pay(300);

        $this->assertEquals(300, $result['penalty']);
        $this->assertEquals(0, $result['amount']);
        $this->assertEquals(300, PaymentEntry::where('payment_id', $this->penaltyRows()[0]->id)->sum('penalty_amount'));
    }

    public function test_without_a_penalty_nothing_is_taken(): void
    {
        Payment::where('contract_id', $this->contract->id)->update(['date' => '2026-12-30', 'to_date' => '2026-12-30']);

        $result = $this->pay(20000);

        $this->assertEquals(0, $result['penalty']);
        $this->assertEquals(20000, $result['amount']);
        $this->assertCount(0, $this->penaltyRows());
    }
}
