<?php

namespace Tests\Unit;

use App\Models\Client;
use App\Models\Contract;
use App\Models\Deal;
use App\Models\DocumentJournal;
use App\Models\Payment;
use App\Models\PaymentEntry;
use App\Models\User;
use App\Services\ContractService;
use App\Services\Payments\PaymentService;
use App\Traits\ContractTrait;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Bug B (QA 12-09): the payoff quote took the running row's interest as today's
 * provided_amount × the days into the period. Principal of an earlier row paid late
 * inside that period was owed until the day it was paid, and the payment flow charges
 * it (the row's recalculated interest_payment), but the quote left it out.
 *
 * 1,000,000 at 0.15 %/day, 12 months from 2026-08-10. Row 1 paid on 09-10; row 2
 * (due 10-12, its interest to the calendar date 10-10, B18) paid late on 10-20, inside
 * row 3's period. Bare contract/client rows (no reference data locally):
 * strict mode and FK checks are relaxed; DatabaseTransactions rolls everything back.
 */
class QuoteAfterLatePaymentTest extends TestCase
{
    use DatabaseTransactions;

    private const RATE = 0.0015;

    private Contract $contract;
    private int $journalId;
    private object $calc;

    protected function setUp(): void
    {
        parent::setUp();

        DB::statement("SET SESSION sql_mode = ''");
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');

        $user = User::first() ?? tap(new User(), fn ($u) => $u->forceFill(['id' => 1, 'pawnshop_id' => 1]));
        Auth::setUser($user);

        $client = new Client();
        $client->forceFill(['name' => 'Quote', 'surname' => 'Late'])->saveQuietly();

        $this->contract = new Contract();
        $this->contract->forceFill([
            'client_id' => $client->id,
            'provided_amount' => 1000000, 'left' => 1000000, 'mother' => 1000000, 'estimated_amount' => 1300000,
            'interest_rate' => 0.15, 'penalty' => 0.1, 'lump_rate' => 0,
            'payment_type' => 'amortized', 'deadline_days' => 12, 'status' => 'initial',
            'date' => '2026-08-10', 'provided_at' => '2026-08-10', 'deadline' => '2027-08-10',
        ]);
        $this->contract->saveQuietly();

        $service = app(ContractService::class);
        $build = new \ReflectionMethod($service, 'createAnnuityPayment');
        $build->setAccessible(true);
        $build->invoke($service, $this->contract, '2026-08-10', 1, 12);
        Payment::where('contract_id', $this->contract->id)->orderByDesc('id')->first()->update(['last_payment' => 1]);

        $this->journalId = DocumentJournal::create([
            'date' => '2026-08-10', 'document_type' => DocumentJournal::PROVIDE_CONTRACT_AMOUNT, 'amount_amd' => 1000000,
            'journalable_type' => Contract::class, 'journalable_id' => $this->contract->id, 'contract_id' => $this->contract->id,
        ])->id;

        $this->calc = new class {
            use ContractTrait;
        };
    }

    protected function tearDown(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        parent::tearDown();
    }

    private function row(int $n): Payment
    {
        return Payment::where('contract_id', $this->contract->id)->where('type', 'regular')->orderBy('id')->skip($n - 1)->first();
    }

    /** Penalty + the overdue rows' (recalculated) amounts less what is already paid. */
    private function everythingDue(string $date): float
    {
        $contract = Contract::find($this->contract->id);
        $open = Payment::where('contract_id', $contract->id)->where('type', 'regular')->where('status', 'initial')
            ->orderBy('to_date')->get();
        $late = $this->calc->lateRecalculatedRows($contract, $open, $date)['amount'];
        $due = (float) $this->calc->calculateCurrentPayment($contract, $date)['penalty_amount'];
        foreach ($open->where('to_date', '<=', $date) as $p) {
            $due += (float) ($late[$p->id] ?? $p->amount) - (float) PaymentEntry::where('payment_id', $p->id)->sum('amount');
        }

        return round($due, 2);
    }

    private function pay(float $amount, string $date): void
    {
        $deal = new Deal();
        $deal->forceFill([
            'contract_id' => $this->contract->id, 'client_id' => $this->contract->client_id,
            'type' => 'in', 'amount' => $amount, 'filter_type' => 'payment', 'date' => $date,
        ])->saveQuietly();

        $contract = Contract::find($this->contract->id);
        $cap = max(0.0, (float) $this->calc->calculateCurrentPayment($contract, $date)['interest_amount']);
        $open = Payment::where('contract_id', $contract->id)->where('type', 'regular')->where('status', 'initial')
            ->orderBy('date')->orderBy('id')->get();

        app(PaymentService::class)->processPayments(
            $contract, $amount, null, false, $open, $deal->id, $this->journalId, false, $cap, false, $date, 'prepayment'
        );
    }

    private function quoteInterest(string $date): float
    {
        return (float) $this->calc->calculateFullPaymentQuote(Contract::find($this->contract->id), $date)['interest_amount'];
    }

    public function test_on_time_client_is_charged_the_balance_for_the_days_so_far(): void
    {
        $this->pay(round((float) $this->row(1)->amount, 2), '2026-09-10');
        $this->pay(round((float) $this->row(2)->amount, 2), '2026-10-12');

        // B18 (Q12): row 2 is due on 10-12 (10-10 is a Saturday) but its interest ends on
        // 10-10, so row 3's runs from 10-10: the balance × 15 days (10-10 .. 10-25).
        $balance = round((float) $this->row(2)->remaining, 2);
        $this->assertEqualsWithDelta($balance * 15 * self::RATE, $this->quoteInterest('2026-10-25'), 0.02);
    }

    public function test_principal_paid_late_inside_the_period_accrues_until_it_was_paid(): void
    {
        $this->pay(round((float) $this->row(1)->amount, 2), '2026-09-10');
        $this->pay($this->everythingDue('2026-10-20'), '2026-10-20');
        $this->assertSame('completed', $this->row(2)->status);

        // The balance × 15 days (row 3's period starts on 10-10, B18) + row 2's principal
        // for the 10 days of row 3's period before it was paid late on 10-20.
        $row2 = $this->row(2);
        $expected = round((float) $row2->remaining, 2) * 15 * self::RATE
            + round((float) $row2->principal_payment, 2) * 10 * self::RATE;
        $this->assertEqualsWithDelta($expected, $this->quoteInterest('2026-10-25'), 0.02);
    }

    public function test_quote_on_the_due_date_equals_what_the_row_charges(): void
    {
        $this->pay(round((float) $this->row(1)->amount, 2), '2026-09-10');
        $this->pay($this->everythingDue('2026-10-20'), '2026-10-20');

        // The day before the due date the quote is one day short of the row's interest;
        // on the due date it is the row's recalculated interest — no jump in between.
        $row3 = $this->row(3);
        $oneDay = round((float) $this->row(2)->remaining, 2) * self::RATE;
        $this->assertEqualsWithDelta((float) $row3->interest_payment - $oneDay, $this->quoteInterest('2026-11-09'), 0.05);
        $this->assertEqualsWithDelta((float) $row3->interest_payment, $this->quoteInterest('2026-11-10'), 0.05);
    }
}
