<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Deal;
use App\Models\DocumentJournal;
use App\Models\History;
use App\Models\Pawnshop;
use App\Models\Payment;
use App\Models\Transaction;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Concerns\LoanApplicationWorld;
use Tests\TestCase;

/**
 * D1: a contract is disbursed once. A second pay-amount is refused (422) and
 * posts nothing; additional money goes through re-provide.
 */
class PayContractAmountTwiceTest extends TestCase
{
    use DatabaseTransactions, LoanApplicationWorld;

    private array $h;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLoanApplicationWorld();
        $this->h = $this->authHeaders($this->userWith(['create_contract', 'pay_contract_amount']));
    }

    public function test_second_pay_amount_is_refused_and_posts_nothing(): void
    {
        $contract = $this->createdContract();
        $this->payAmount($contract)->assertOk();
        $before = $this->state($contract);

        $this->payAmount($contract)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'ALREADY_DISBURSED');

        $this->assertEquals($before, $this->state($contract));
    }

    public function test_allow_redisburse_no_longer_disburses_again(): void
    {
        $contract = $this->createdContract();
        $this->payAmount($contract)->assertOk();
        $before = $this->state($contract);

        $this->payAmount($contract, ['allow_redisburse' => true])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'ALREADY_DISBURSED');

        $this->assertEquals($before, $this->state($contract));
    }

    /** provided_at was never backfilled: older disbursed contracts have it null. */
    public function test_disbursed_contract_without_provided_at_is_refused(): void
    {
        $contract = $this->createdContract();
        $this->payAmount($contract)->assertOk();
        Contract::whereKey($contract->id)->update(['provided_at' => null]);
        $before = $this->state($contract);

        $this->payAmount($contract)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'ALREADY_DISBURSED');

        $this->assertEquals($before, $this->state($contract));
    }

    public function test_first_pay_amount_still_disburses(): void
    {
        $contract = $this->createdContract();

        $this->payAmount($contract)->assertOk();

        $this->assertNotNull($contract->fresh()->provided_at);
        $this->assertGreaterThan(0, Payment::where('contract_id', $contract->id)->count());
    }

    private function state(Contract $contract): array
    {
        $pawnshop = Pawnshop::find($this->pawnshop->id);

        return [
            'contract'     => Contract::findOrFail($contract->id)->only(['provided_at', 'date', 'deadline', 'provided_amount', 'left']),
            'payments'     => Payment::where('contract_id', $contract->id)->orderBy('id')->pluck('id')->all(),
            'deals'        => Deal::where('contract_id', $contract->id)->count(),
            'histories'    => History::where('contract_id', $contract->id)->count(),
            'journals'     => DocumentJournal::where('contract_id', $contract->id)->count(),
            'transactions' => Transaction::where('contract_id', $contract->id)->count(),
            'cashbox'      => round((float) $pawnshop->cashbox, 2),
            'bank_cashbox' => round((float) $pawnshop->bank_cashbox, 2),
        ];
    }

    private function payAmount(Contract $contract, array $extra = [])
    {
        return $this->postJson('/api/contracts/pay-amount', array_merge(['contract_id' => $contract->id], $extra), $this->h);
    }

    private function createdContract(): Contract
    {
        $res = $this->postJson('/api/contracts', [
            'type'              => 'individual',
            'name'              => 'Test',
            'surname'           => 'Disburse',
            'phone'             => '+37411000000',
            'gender'            => 'MALE',
            'document_type'     => 'ID_CARD',
            'passport_series'   => 'AN' . random_int(1000000, 9999999),
            'passport_validity' => '2030-01-01',
            'passport_issued'   => '2020-01-01 police',
            'date_of_birth'     => '1990-01-01',
            'residency_status'  => 'resident',
            'estimated_amount'  => 80000,
            'provided_amount'   => 60000,
            'deadline'          => 3,
            'interest_rate'     => 0.15,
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

        return Contract::findOrFail($res->json('contract_id'));
    }
}
