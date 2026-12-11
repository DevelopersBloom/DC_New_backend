<?php

namespace Tests\Unit;

use App\Models\Client;
use App\Models\Contract;
use App\Models\Payment;
use App\Models\User;
use App\Services\ContractService;
use App\Services\Payments\LatePaymentInterestRecalculator;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * B21: /recalculate-schedule persists the rows as of its own date. A payment dated
 * earlier recalculates as of its date, and must leave every open row as it would be
 * without that recalculation — the later rows (period not started yet) included.
 *
 * 120,000 at 0.15 %/day, 3 rows from 2026-08-25 (09-25, 10-26, 11-25); row 1 unpaid.
 */
class RecalculateThenEarlierPaymentTest extends TestCase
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
        $client->forceFill(['name' => 'Recalc', 'surname' => 'Earlier'])->saveQuietly();

        $this->contract = new Contract();
        $this->contract->forceFill([
            'client_id' => $client->id,
            'provided_amount' => 120000, 'left' => 120000, 'mother' => 120000, 'estimated_amount' => 160000,
            'interest_rate' => 0.15, 'penalty' => 0.1, 'lump_rate' => 0,
            'payment_type' => 'amortized', 'deadline_days' => 3, 'status' => 'initial',
            'date' => '2026-08-25', 'provided_at' => '2026-08-25', 'deadline' => '2026-11-25',
        ])->saveQuietly();

        $service = app(ContractService::class);
        $build = new \ReflectionMethod($service, 'createAnnuityPayment');
        $build->setAccessible(true);
        $build->invoke($service, $this->contract, '2026-08-25', 1, 3);
    }

    protected function tearDown(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        parent::tearDown();
    }

    private function recalculate(string $date): array
    {
        app(LatePaymentInterestRecalculator::class)->recalculate(Contract::find($this->contract->id), $date);

        return Payment::where('contract_id', $this->contract->id)->where('type', 'regular')->orderBy('date')
            ->get()->map(fn ($p) => [round((float) $p->interest_payment, 2), round((float) $p->amount, 2)])->all();
    }

    public function test_an_earlier_date_undoes_a_later_recalculation(): void
    {
        $asOfPayment = $this->recalculate('2026-10-05');

        $later = $this->recalculate('2026-12-11');
        $this->assertGreaterThan($asOfPayment[2][0], $later[2][0], 'row 3 carries the overdue principal to 12-11');

        $this->assertSame($asOfPayment, $this->recalculate('2026-10-05'));
    }

    public function test_an_on_time_date_undoes_a_later_recalculation(): void
    {
        $asOfPayment = $this->recalculate('2026-09-20'); // before row 1's due date: nothing late

        $this->recalculate('2026-12-11');

        $this->assertSame($asOfPayment, $this->recalculate('2026-09-20'));
    }
}
