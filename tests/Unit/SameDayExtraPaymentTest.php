<?php

namespace Tests\Unit;

use App\Models\Client;
use App\Models\Contract;
use App\Models\Payment;
use App\Models\Prepayment;
use App\Models\User;
use App\Services\ContractService;
use App\Services\Payments\PaymentService;
use App\Traits\ContractTrait;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * B06: 10,000 more the same day the installment was settled was posted to 39920
 * with no Prepayment record. QA 12-09 (Bug A, owner rule Q8): it reduces principal
 * at once, exactly as the same money in one payment with the installment does.
 * Early money on a day no installment was settled (e.g. the disbursement day) is
 * still an early payment held as a Prepayment.
 *
 * 120,000 at 0.15 %/day, 3 months from 2026-09-01; row 1 due 2026-10-01.
 * Bare contract/client rows (no reference data locally): strict mode and FK checks
 * are relaxed for this session; DatabaseTransactions rolls everything back.
 */
class SameDayExtraPaymentTest extends TestCase
{
    use DatabaseTransactions;

    private Contract $contract;
    private object $calc;

    protected function setUp(): void
    {
        parent::setUp();

        DB::statement("SET SESSION sql_mode = ''");
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');

        $user = User::first() ?? tap(new User(), fn ($u) => $u->forceFill(['id' => 1, 'pawnshop_id' => 1]));
        Auth::setUser($user);

        $this->contract = $this->newContract();

        $this->calc = new class {
            use ContractTrait;
        };
    }

    private function newContract(): Contract
    {
        $client = new Client();
        $client->forceFill(['name' => 'Same', 'surname' => 'Day'])->saveQuietly();

        $contract = new Contract();
        $contract->forceFill([
            'client_id' => $client->id,
            'provided_amount' => 120000, 'left' => 120000, 'mother' => 120000, 'estimated_amount' => 160000,
            'interest_rate' => 0.15, 'penalty' => 0.1, 'lump_rate' => 2.5,
            'payment_type' => 'amortized', 'deadline_days' => 3, 'status' => 'initial',
            'date' => '2026-09-01', 'provided_at' => '2026-09-01', 'deadline' => '2026-12-01',
        ]);
        $contract->saveQuietly();

        $service = app(ContractService::class);
        $build = new \ReflectionMethod($service, 'createAnnuityPayment');
        $build->setAccessible(true);
        $build->invoke($service, $contract, '2026-09-01', 1, 3);
        Payment::where('contract_id', $contract->id)->orderByDesc('id')->first()->update(['last_payment' => 1]);

        return $contract;
    }

    protected function tearDown(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        parent::tearDown();
    }

    /** As PaymentControllerNew::makePayment() calls it (default mechanism: prepayment). */
    private function pay(float $amount, string $date): array
    {
        $contract = Contract::find($this->contract->id);
        $cap = max(0.0, (float) $this->calc->calculateCurrentPayment($contract, $date)['interest_amount']);
        $rows = Payment::where('contract_id', $contract->id)->where('type', 'regular')->where('status', 'initial')
            ->orderBy('date')->orderBy('id')->get();

        return app(PaymentService::class)->processPayments(
            $contract, $amount, null, false, $rows, random_int(100000, 999999), null, false, $cap, false, $date, 'prepayment'
        );
    }

    private function payRowOneOnItsDueDate(): void
    {
        $row1 = Payment::where('contract_id', $this->contract->id)->where('type', 'regular')->orderBy('id')->first();
        $this->pay(round((float) $row1->amount, 2), '2026-10-01');
        $this->assertSame('completed', $row1->fresh()->status);
    }

    /** Q8 (QA Bug A, 12-09): the same as one payment of installment + extra (the last test). */
    public function test_extra_money_the_same_day_reduces_principal_at_once(): void
    {
        $this->payRowOneOnItsDueDate();

        $result = $this->pay(10000, '2026-10-01');

        $this->assertEqualsWithDelta(10000.00, $result['partial_amount'], 0.01);
        $this->assertEqualsWithDelta(0.00, $result['interest_amount'], 0.01);
        $this->assertEqualsWithDelta(0.00, $result['prepayment_principal'], 0.01);
        $this->assertSame(0, Prepayment::where('contract_id', $this->contract->id)->count());
        $this->assertEqualsWithDelta(71695.74, (float) Contract::find($this->contract->id)->provided_amount, 0.01);

        $quote = $this->calc->calculateFullPaymentQuote(Contract::find($this->contract->id), '2026-10-01');
        $this->assertEqualsWithDelta(71695.74, $quote['principal_amount'], 0.01);
    }

    public function test_same_day_extra_gives_the_same_schedule_as_one_payment(): void
    {
        $this->payRowOneOnItsDueDate();
        $this->pay(10000, '2026-10-01');
        $twoPayments = $this->openRows();

        // Same money in one payment, on a second contract built the same way.
        $this->contract = $this->newContract();
        $row1 = Payment::where('contract_id', $this->contract->id)->where('type', 'regular')->orderBy('id')->first();
        $this->pay(round((float) $row1->amount, 2) + 10000, '2026-10-01');

        $this->assertEquals($this->openRows(), $twoPayments);
    }

    public function test_extra_money_beyond_the_next_row_also_reduces_principal(): void
    {
        $this->payRowOneOnItsDueDate();

        $result = $this->pay(60000, '2026-10-01');

        $this->assertEqualsWithDelta(60000.00, $result['partial_amount'], 0.01);
        $this->assertSame(0, Prepayment::where('contract_id', $this->contract->id)->count());
        $this->assertEqualsWithDelta(21695.74, (float) Contract::find($this->contract->id)->provided_amount, 0.01);
    }

    /** Early money with no installment settled that day still goes to the bucket (B06). */
    public function test_money_on_the_disbursement_day_is_still_a_prepayment(): void
    {
        $result = $this->pay(10000, '2026-09-01');

        $this->assertEqualsWithDelta(10000.00, $result['prepayment_principal'], 0.01);
        $this->assertEqualsWithDelta(10000.00, (float) Prepayment::where('contract_id', $this->contract->id)->sum('amount'), 0.01);
        $this->assertEqualsWithDelta(120000.00, (float) Contract::find($this->contract->id)->provided_amount, 0.01);
    }

    private function openRows(): array
    {
        return Payment::where('contract_id', $this->contract->id)->where('type', 'regular')->where('status', 'initial')
            ->orderBy('id')->get()
            ->map(fn (Payment $p) => [
                round((float) $p->amount, 2), round((float) $p->interest_payment, 2), round((float) $p->principal_payment, 2),
            ])->all();
    }

    public function test_one_payment_with_the_same_money_still_reduces_principal_at_once(): void
    {
        $row1 = Payment::where('contract_id', $this->contract->id)->where('type', 'regular')->orderBy('id')->first();

        $result = $this->pay(round((float) $row1->amount, 2) + 10000, '2026-10-01');

        $this->assertEqualsWithDelta(10000.00, $result['partial_amount'], 0.01);
        $this->assertSame(0, Prepayment::where('contract_id', $this->contract->id)->count());
        $this->assertEqualsWithDelta(71695.74, (float) Contract::find($this->contract->id)->provided_amount, 0.01);
    }
}
