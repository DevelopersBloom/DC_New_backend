<?php

namespace Tests\Unit;

use App\Models\Client;
use App\Models\Contract;
use App\Models\Deal;
use App\Models\DocumentJournal;
use App\Models\Payment;
use App\Models\PaymentEntry;
use App\Models\PostingRule;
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
    private DocumentJournal $journal;
    private Deal $deal;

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

        // C10-6: as through the API, the penalty is paid within a deal and posted under the
        // contract's journal. The rule makes the posting run whatever the database holds;
        // without it no posting was made and a null journal id went unnoticed.
        PostingRule::firstOrCreate(
            ['business_event_filter' => 'pay_penalty_amount'],
            ['debit_account_id' => null, 'credit_account_id' => null]
        );

        $this->journal = new DocumentJournal();
        $this->journal->forceFill([
            'date' => '2026-10-30', 'document_type' => DocumentJournal::PROVIDE_CONTRACT_AMOUNT, 'amount_amd' => 300000,
            'journalable_type' => Contract::class, 'journalable_id' => $this->contract->id, 'contract_id' => $this->contract->id,
        ])->saveQuietly();

        $this->deal = new Deal();
        $this->deal->forceFill([
            'contract_id' => $this->contract->id, 'amount' => 20000, 'type' => 'in',
            'filter_type' => 'partial_payment', 'date' => '2026-12-10', 'cash' => false,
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
            Contract::find($this->contract->id), $amount, null, false, $this->deal->id, $this->journal->id, '2026-12-10'
        );
    }

    /** The penalty posting of the deal, as DealUpdateService and deal deletion find it. */
    private function penaltyPostings()
    {
        return DocumentJournal::where('deal_id', $this->deal->id)
            ->where('document_type', DocumentJournal::PAY_PENALTY_AMOUNT)
            ->get();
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

        $postings = $this->penaltyPostings();
        $this->assertCount(1, $postings);
        $this->assertEquals(500, $postings[0]->amount_amd);
        $this->assertSame($this->journal->id, (int) $postings[0]->journalable_id);
    }

    public function test_less_than_the_penalty_all_goes_to_the_penalty(): void
    {
        $result = $this->pay(300);

        $this->assertEquals(300, $result['penalty']);
        $this->assertEquals(0, $result['amount']);
        $this->assertEquals(300, PaymentEntry::where('payment_id', $this->penaltyRows()[0]->id)->sum('penalty_amount'));
        $this->assertEquals(300, $this->penaltyPostings()->sum('amount_amd'));
    }

    public function test_without_a_penalty_nothing_is_taken(): void
    {
        Payment::where('contract_id', $this->contract->id)->update(['date' => '2026-12-30', 'to_date' => '2026-12-30']);

        $result = $this->pay(20000);

        $this->assertEquals(0, $result['penalty']);
        $this->assertEquals(20000, $result['amount']);
        $this->assertCount(0, $this->penaltyRows());
        $this->assertCount(0, $this->penaltyPostings());
    }
}
