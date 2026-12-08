<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\ContractAgreement;
use App\Models\ContractAmountHistory;
use App\Models\Deal;
use App\Models\DealAction;
use App\Models\DocumentJournal;
use App\Models\Pawnshop;
use App\Models\Payment;
use App\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Concerns\LoanApplicationWorld;
use Tests\TestCase;

/**
 * N2 (owner Q15): DELETE /admin/delete-deal on a re-provide deal puts the contract,
 * schedule, deals, ledger and cashbox back exactly as they were before it.
 */
class ReprovideReversalTest extends TestCase
{
    use DatabaseTransactions, LoanApplicationWorld;

    private array $h;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLoanApplicationWorld();
        $this->h = $this->authHeaders($this->userWith([
            'create_contract', 'pay_contract_amount', 'view_contracts', 'delete_deal', 'reprovide_contract_amount',
        ]));
    }

    public function test_reversing_a_reprovide_restores_everything(): void
    {
        $contract = $this->disbursedContract();
        $before = $this->state($contract);

        $dealId = $this->reprovide($contract, 30000);
        $this->assertNotEquals($before, $this->state($contract), 'the re-provide changed nothing');

        $this->deleteJson("/api/admin/delete-deal/{$dealId}", [], $this->h)
            ->assertOk()
            ->assertJsonPath('message', 'Re-provide deal reverted successfully');

        $this->assertEquals($before, $this->state($contract));
        $this->assertSame(0, ContractAgreement::where('contract_id', $contract->id)->count());
        $this->assertSame(0, ContractAmountHistory::where('deal_id', $dealId)->count());
        $this->assertSame(0, DealAction::where('deal_id', $dealId)->count());
    }

    public function test_reprovide_without_snapshot_is_reversed_from_its_records(): void
    {
        $contract = $this->disbursedContract();
        $before = $this->state($contract);

        $dealId = $this->reprovide($contract, 30000);

        // As recorded before the snapshot existed.
        $action = DealAction::where('deal_id', $dealId)->where('type', 'reprovide')->firstOrFail();
        $action->history = null;
        $action->save();

        $this->deleteJson("/api/admin/delete-deal/{$dealId}", [], $this->h)->assertOk();

        // payment_schedule is rebuilt from the restored rows, not restored byte for byte.
        unset($before['contract']['payment_schedule']);
        $after = $this->state($contract);
        unset($after['contract']['payment_schedule']);

        $this->assertEquals($before, $after);
    }

    public function test_a_reprovide_with_a_later_operation_is_refused(): void
    {
        $contract = $this->disbursedContract();
        $first = $this->reprovide($contract, 30000);
        $this->reprovide($contract->fresh(), 10000);

        $stateBefore = $this->state($contract);

        $this->deleteJson("/api/admin/delete-deal/{$first}", [], $this->h)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'LATER_OPERATIONS_EXIST');

        $this->assertEquals($stateBefore, $this->state($contract));
    }

    /** N3: the rebuilt schedule ends on the unchanged deadline and PGI_ID continues. */
    public function test_reprovide_schedule_ends_on_the_deadline_and_continues_pgi_id(): void
    {
        $contract = $this->disbursedContract();
        $deadline = $contract->getRawOriginal('deadline');
        $maxPgiBefore = Payment::maxPgiId($contract->id);

        $this->reprovide($contract, 30000);

        $open = Payment::where('contract_id', $contract->id)->where('type', 'regular')
            ->where('status', 'initial')->orderBy('date')->get();

        $this->assertSame($deadline, Contract::findOrFail($contract->id)->getRawOriginal('deadline'));
        $this->assertSame(
            \App\Services\Schedule\WorkingDays::next(Carbon::parse($deadline))->toDateString(),
            Carbon::parse($open->last()->date)->toDateString()
        );
        $this->assertSame($maxPgiBefore + 1, (int) $open->min('PGI_ID'));
    }

    /** T4: the fee deal goes only with its re-provide; alone it left the fee in the cashbox. */
    public function test_deleting_the_reprovide_fee_deal_alone_is_refused(): void
    {
        $contract = $this->disbursedContract();
        $dealId = $this->reprovide($contract, 30000);
        $feeDealId = DealAction::where('deal_id', $dealId)->where('type', 'reprovide')->firstOrFail()
            ->history['reversal_snapshot']['lump_deal_id'];
        $this->assertNotNull($feeDealId, 'the re-provide booked no fee deal');
        $stateBefore = $this->state($contract);

        $responses = [
            $this->getJson("/api/admin/delete-deal/{$feeDealId}/preview", $this->h),
            $this->deleteJson("/api/admin/delete-deal/{$feeDealId}", [], $this->h),
        ];
        foreach ($responses as $response) {
            $response->assertStatus(422)
                ->assertJsonPath('error_code', 'REPROVIDE_FEE_DEAL')
                ->assertJsonPath('reprovide_deal_id', $dealId);
        }
        $this->assertEquals($stateBefore, $this->state($contract));

        // The re-provide itself still takes the fee deal along.
        $this->deleteJson("/api/admin/delete-deal/{$dealId}", [], $this->h)->assertOk();
        $this->assertNull(Deal::find($feeDealId));
    }

    public function test_deleting_a_legacy_reprovide_fee_deal_alone_is_refused(): void
    {
        $contract = $this->disbursedContract();
        $dealId = $this->reprovide($contract, 30000);
        $action = DealAction::where('deal_id', $dealId)->where('type', 'reprovide')->firstOrFail();
        $feeDealId = $action->history['reversal_snapshot']['lump_deal_id'];
        $action->history = null;
        $action->save();

        $this->deleteJson("/api/admin/delete-deal/{$feeDealId}", [], $this->h)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'REPROVIDE_FEE_DEAL');
    }

    public function test_preview_shows_the_reversal_without_changing_anything(): void
    {
        $contract = $this->disbursedContract();
        $dealId = $this->reprovide($contract, 30000);
        $stateBefore = $this->state($contract);

        $tables = collect($this->getJson("/api/admin/delete-deal/{$dealId}/preview", $this->h)
            ->assertOk()
            ->json('sections'))->pluck('table')->unique()->values()->all();

        $this->assertContains('contracts', $tables);
        $this->assertContains('payments', $tables);
        $this->assertContains('pawnshops', $tables);
        $this->assertEquals($stateBefore, $this->state($contract));
    }

    /** Everything a re-provide touches, in comparable form. */
    private function state(Contract $contract): array
    {
        $c = Contract::findOrFail($contract->id);

        $journals = DocumentJournal::where('contract_id', $contract->id)
            ->orderBy('id')
            ->get(['id', 'document_type', 'debit_account_id', 'credit_account_id', 'amount_amd'])
            ->map(fn ($j) => [$j->id, $j->document_type, $j->debit_account_id, $j->credit_account_id, round((float) $j->amount_amd, 2)])
            ->all();

        return [
            'contract' => [
                'provided_amount'  => (float) $c->provided_amount,
                'mother'           => (float) $c->mother,
                'left'             => (float) $c->left,
                'status'           => $c->status,
                'closed_at'        => $c->getRawOriginal('closed_at'),
                'deadline'         => $c->getRawOriginal('deadline'),
                'deadline_days'    => (string) $c->deadline_days,
                'payment_schedule' => json_decode((string) $c->getRawOriginal('payment_schedule'), true),
            ],
            'schedule' => Payment::where('contract_id', $contract->id)
                ->orderBy('id')
                ->get(['id', 'date', 'amount', 'principal_payment', 'interest_payment', 'remaining', 'status', 'PGI_ID'])
                ->map(fn ($p) => [$p->id, (string) $p->date, (float) $p->amount, (float) $p->principal_payment,
                    (float) $p->interest_payment, (float) $p->remaining, $p->status, $p->PGI_ID])
                ->all(),
            'deals' => Deal::where('contract_id', $contract->id)->orderBy('id')->pluck('id')->all(),
            'journals' => $journals,
            'transactions' => Transaction::where('contract_id', $contract->id)->count(),
            'bank_cashbox' => round((float) Pawnshop::find($this->pawnshop->id)->bank_cashbox, 2),
            'cashbox' => round((float) Pawnshop::find($this->pawnshop->id)->cashbox, 2),
        ];
    }

    private function disbursedContract(): Contract
    {
        $res = $this->postJson('/api/contracts', [
            'type'              => 'individual',
            'name'              => 'Test',
            'surname'           => 'Reversal',
            'phone'             => '+37411000000',
            'gender'            => 'MALE',
            'document_type'     => 'ID_CARD',
            'passport_series'   => 'AN' . random_int(1000000, 9999999),
            'passport_validity' => '2030-01-01',
            'passport_issued'   => '2020-01-01 police',
            'date_of_birth'     => '1990-01-01',
            'residency_status'  => 'resident',
            'estimated_amount'  => 520000,
            'provided_amount'   => 400000,
            'deadline'          => 12,
            'interest_rate'     => 0.0657,
            'penalty'           => 0.1,
            'lump_rate'         => 2,
            'payment_type'      => 'amortized',
            'category_id'       => $this->category->id,
            'items'             => [[
                'category_id' => $this->category->id, 'subcategory' => 'Ring',
                'weight' => 10, 'clear_weight' => 9, 'hallmark' => '585',
            ]],
        ], $this->h);
        $res->assertCreated();

        $contract = Contract::findOrFail($res->json('contract_id'));
        $this->postJson('/api/contracts/pay-amount', ['contract_id' => $contract->id], $this->h)->assertOk();

        $contract->refresh();
        $contract->contract_amount = (float) $contract->provided_amount + 100000;
        $contract->saveQuietly();

        return $contract->fresh();
    }

    /** @return int the re-provide deal id */
    private function reprovide(Contract $contract, float $amount): int
    {
        $agreementId = $this->postJson('/api/contracts/reprovide-amount', [
            'contract_id'    => $contract->id,
            'amount'         => $amount,
            'reprovide_date' => Carbon::now('Asia/Yerevan')->toDateString(),
        ], $this->h + ['Idempotency-Key' => (string) \Illuminate\Support\Str::uuid()])->assertOk()->json('agreement_id');

        return (int) ContractAgreement::findOrFail($agreementId)->deal_id;
    }
}
