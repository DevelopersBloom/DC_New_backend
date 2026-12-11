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
 * B05 (owner: option A): a late payment's penalty is charged on the row amounts
 * after the late-interest recalculation, and the penalty shown before the
 * payment (calculateCurrentPayment / payoff quote) is that same penalty. Paying
 * what was shown settles the overdue rows, interest first, then principal.
 *
 * 120,000 at 0.15 %/day, 3 months from 2026-09-01; rows 1 and 2 overdue on 11-03.
 * Bare contract/client rows (no reference data locally): strict mode and FK checks
 * are relaxed for this session; DatabaseTransactions rolls everything back.
 */
class LatePaymentPenaltyTest extends TestCase
{
    use DatabaseTransactions;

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
        $client->forceFill(['name' => 'Late', 'surname' => 'Penalty'])->saveQuietly();

        $this->contract = new Contract();
        $this->contract->forceFill([
            'client_id' => $client->id,
            'provided_amount' => 120000, 'left' => 120000, 'mother' => 120000, 'estimated_amount' => 160000,
            'interest_rate' => 0.15, 'penalty' => 0.1, 'lump_rate' => 2.5,
            'payment_type' => 'amortized', 'deadline_days' => 3, 'status' => 'initial',
            'date' => '2026-09-01', 'provided_at' => '2026-09-01', 'deadline' => '2026-12-01',
        ]);
        $this->contract->saveQuietly();

        $service = app(ContractService::class);
        $build = new \ReflectionMethod($service, 'createAnnuityPayment');
        $build->setAccessible(true);
        $build->invoke($service, $this->contract, '2026-09-01', 1, 3);
        Payment::where('contract_id', $this->contract->id)->orderByDesc('id')->first()->update(['last_payment' => 1]);

        // The contract's root journal, as disbursement leaves it: every payment
        // posting (the penalty one included) hangs off it, so with real posting
        // rules a missing one fails on documents_journal.journalable_id.
        $this->journalId = DocumentJournal::create([
            'date' => '2026-09-01', 'document_type' => DocumentJournal::PROVIDE_CONTRACT_AMOUNT, 'amount_amd' => 120000,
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

    private function deal(string $filterType, string $date): int
    {
        $deal = new Deal();
        $deal->forceFill([
            'contract_id' => $this->contract->id, 'client_id' => $this->contract->client_id,
            'type' => 'in', 'amount' => 0, 'filter_type' => $filterType, 'date' => $date,
        ])->saveQuietly();

        return $deal->id;
    }

    private function rows()
    {
        return Payment::where('contract_id', $this->contract->id)->where('type', 'regular')->orderBy('id')->get();
    }

    public function test_paying_the_shown_amount_settles_the_overdue_rows(): void
    {
        $date    = '2026-11-03';
        $current = $this->calc->calculateCurrentPayment(Contract::find($this->contract->id), $date);
        [$row1, $row2] = $this->rows();

        // Recalculated: row 2 carries row 1's unpaid principal until the payment date.
        // Row 2 is due on 11-02 (11-01 is a Sunday); its interest runs to 11-01 (B18).
        $this->assertEqualsWithDelta(5580.00, 120000 * 0.0015 * 31, 0.01);
        $amount = (float) $current['penalty_amount']
            + 5400.00 + (float) $row1->principal_payment
            + 5580.00 + (float) $row2->principal_payment;

        $result = app(PaymentService::class)->processPayments(
            Contract::find($this->contract->id), $amount, null, false,
            Payment::where('contract_id', $this->contract->id)->where('type', 'regular')->where('status', 'initial')
                ->orderBy('date')->orderBy('id')->get(),
            $this->deal('payment', $date), $this->journalId, false, (float) $current['interest_amount'], false, $date, 'prepayment'
        );

        $this->assertEqualsWithDelta((float) $current['penalty_amount'], $result['penalty'], 0.01, 'charged penalty differs from the shown one');
        $this->assertEqualsWithDelta(10980.00, $result['interest_amount'], 0.01);
        [$row1, $row2] = $this->rows();
        $this->assertSame('completed', $row1->status);
        $this->assertSame('completed', $row2->status, 'row 2 left overdue');
        $this->assertEqualsWithDelta(5580.00, (float) $row2->entries()->sum('interest_amount'), 0.01);
        $this->assertEqualsWithDelta(0.0, $result['partial_amount'], 0.01);
    }

    public function test_full_payoff_charges_the_quoted_penalty_and_interest(): void
    {
        $date  = '2026-11-15';
        $quote = $this->calc->calculateFullPaymentQuote(Contract::find($this->contract->id), $date);

        $result = app(PaymentService::class)->processFullPayment(
            Contract::find($this->contract->id), $quote['full_payment_amount'], null, false, $this->deal('full_payment', $date), $date
        );

        $this->assertEqualsWithDelta(13500.00, $quote['interest_amount'], 0.01);
        $this->assertEqualsWithDelta($quote['penalty_amount'], (float) $result['penalty_amount'], 0.01);
        $this->assertEqualsWithDelta($quote['interest_amount'], (float) $result['interest_amount'], 0.01);
    }

    /** B12: the payoff's entries are the money received, with the penalty in them once. */
    public function test_full_payoff_entries_count_the_penalty_once(): void
    {
        $date   = '2026-11-15';
        $quote  = $this->calc->calculateFullPaymentQuote(Contract::find($this->contract->id), $date);
        $dealId = $this->deal('full_payment', $date);
        $this->assertGreaterThan(0, $quote['penalty_amount']);

        app(PaymentService::class)->processFullPayment(
            Contract::find($this->contract->id), $quote['full_payment_amount'], null, false, $dealId, $date
        );

        $entries = PaymentEntry::where('deal_id', $dealId);
        $this->assertEqualsWithDelta($quote['full_payment_amount'], (float) (clone $entries)->sum('amount'), 0.01, 'entries differ from the money received');
        $this->assertEqualsWithDelta($quote['penalty_amount'], (float) (clone $entries)->sum('penalty_amount'), 0.01, 'penalty entered more than once');
    }
}
