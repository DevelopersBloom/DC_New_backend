<?php

namespace Tests\Unit;

use App\Models\Client;
use App\Models\Contract;
use App\Models\Deal;
use App\Models\DealAction;
use App\Models\DocumentJournal;
use App\Models\Payment;
use App\Models\User;
use App\Services\ContractService;
use App\Services\Payments\PaymentService;
use App\Services\RegularPaymentDealReversalService;
use App\Traits\ContractTrait;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * B08: a late payment rewrites the interest/amount of the rows after the one it
 * pays (LatePaymentInterestRecalculator), and deleting its deal left them so.
 * The payment now saves the open rows first and the reversal puts them back.
 *
 * 120,000 at 0.15 %/day, 3 months from 2026-09-01; rows 1+2 paid late on 2026-11-03.
 * Bare contract/client rows (no reference data locally): strict mode and FK checks
 * are relaxed for this session; DatabaseTransactions rolls everything back.
 */
class LatePaymentReversalTest extends TestCase
{
    use DatabaseTransactions;

    private const COLUMNS = ['amount', 'interest_payment', 'original_interest_payment', 'principal_payment', 'paid', 'status', 'remaining'];

    private Contract $contract;
    private int $journalId;

    protected function setUp(): void
    {
        parent::setUp();

        DB::statement("SET SESSION sql_mode = ''");
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');

        $user = User::first() ?? tap(new User(), fn ($u) => $u->forceFill(['id' => 1, 'pawnshop_id' => 1]));
        Auth::setUser($user);

        $client = new Client();
        $client->forceFill(['name' => 'Late', 'surname' => 'Reversal'])->saveQuietly();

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

        // The contract's root journal, as disbursement leaves it (payment postings hang off it).
        $this->journalId = DocumentJournal::create([
            'date' => '2026-09-01', 'document_type' => DocumentJournal::PROVIDE_CONTRACT_AMOUNT, 'amount_amd' => 120000,
            'journalable_type' => Contract::class, 'journalable_id' => $this->contract->id, 'contract_id' => $this->contract->id,
        ])->id;
    }

    protected function tearDown(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        parent::tearDown();
    }

    private function rows(): array
    {
        return Payment::where('contract_id', $this->contract->id)->where('type', 'regular')->orderBy('id')->get()
            ->map(fn (Payment $p) => array_map(
                fn ($v) => is_numeric($v) ? round((float) $v, 2) : $v,
                $p->only(self::COLUMNS)
            ))->all();
    }

    /** Rows 1+2 paid late on 2026-11-03, as PaymentControllerNew::makePayment() calls it. */
    private function payLate(): Deal
    {
        $deal = new Deal();
        $deal->forceFill([
            'contract_id' => $this->contract->id, 'client_id' => $this->contract->client_id, 'type' => 'in', 'amount' => 90734.13,
            'filter_type' => 'payment', 'date' => '2026-11-03',
        ])->saveQuietly();

        $contract = Contract::find($this->contract->id);
        $calc = new class { use ContractTrait; };
        $cap = max(0.0, (float) $calc->calculateCurrentPayment($contract, '2026-11-03')['interest_amount']);
        $open = Payment::where('contract_id', $contract->id)->where('type', 'regular')->where('status', 'initial')
            ->orderBy('date')->orderBy('id')->get();

        app(PaymentService::class)->processPayments(
            $contract, 90734.13, null, false, $open, $deal->id, $this->journalId, false, $cap, false, '2026-11-03', 'prepayment'
        );

        return $deal;
    }

    public function test_the_payment_saves_the_open_rows_before_changing_them(): void
    {
        $before = $this->rows();

        $deal = $this->payLate();

        $snapshot = DealAction::where('deal_id', $deal->id)->where('type', DealAction::SCHEDULE_SNAPSHOT)->first();
        $this->assertNotNull($snapshot);
        $this->assertSame(Deal::class, $snapshot->actionable_type, 'must not point at the contract (deal date edits write to it)');
        $saved = array_map(fn ($r) => array_map(
            fn ($v) => is_numeric($v) ? round((float) $v, 2) : $v,
            array_intersect_key($r, array_flip(self::COLUMNS))
        ), $snapshot->history['rows']);
        $this->assertEquals($before, $saved);

        // The late payment did rewrite the last row's interest (1,823.21 -> 1,940.34).
        $this->assertNotEquals($before[2]['interest_payment'], $this->rows()[2]['interest_payment']);
    }

    public function test_deleting_the_payment_puts_the_schedule_back(): void
    {
        if (PHP_VERSION_ID < 80100) {
            $this->markTestSkipped('RegularPaymentDealReversalService uses readonly properties (PHP 8.1+).');
        }

        $before = $this->rows();
        $deal = $this->payLate();

        app(RegularPaymentDealReversalService::class)->reverse(Deal::find($deal->id));

        $this->assertEquals($before, $this->rows());
        $this->assertSame(0, Payment::where('contract_id', $this->contract->id)->where('type', 'penalty')->count());
    }
}
