<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Deal;
use App\Models\DocumentJournal;
use App\Models\History;
use App\Models\Order;
use App\Models\Pawnshop;
use App\Models\Transaction;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Concerns\LoanApplicationWorld;
use Tests\TestCase;

/**
 * B01 (owner Q16(c)): no payment on a completed or cancelled contract.
 * C9: no payment on a contract that was never disbursed (was HTTP 500).
 * Both refuse with 422 and book nothing.
 */
class PaymentOnClosedContractTest extends TestCase
{
    use DatabaseTransactions, LoanApplicationWorld;

    private array $h;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLoanApplicationWorld();
        $this->h = $this->authHeaders($this->userWith([
            'create_contract', 'pay_contract_amount', 'make_contract_payment', 'make_partial_contract_payment',
            'make_full_contract_payment',
        ]));
    }

    public function test_make_payment_on_a_completed_contract_is_refused(): void
    {
        $contract = $this->disbursedContract();
        Contract::whereKey($contract->id)->update(['status' => Contract::STATUS_COMPLETED]);

        $this->assertRefused($contract, '/api/contracts/make-payment', 'CONTRACT_NOT_OPEN');
    }

    public function test_make_payment_on_a_cancelled_contract_is_refused(): void
    {
        $contract = $this->createdContract();
        Contract::whereKey($contract->id)->update(['status' => Contract::STATUS_CANCELLED]);

        $this->assertRefused($contract, '/api/contracts/make-payment', 'CONTRACT_NOT_OPEN');
    }

    public function test_make_payment_on_an_undisbursed_contract_is_refused(): void
    {
        $contract = $this->createdContract();

        $this->assertRefused($contract, '/api/contracts/make-payment', 'CONTRACT_NOT_DISBURSED');
    }

    /** T1: make-full-payment reaches makeFullPayment() directly, not via make-payment. */
    public function test_full_payment_on_an_undisbursed_contract_is_refused(): void
    {
        $contract = $this->createdContract();

        $this->assertRefused($contract, '/api/contracts/make-full-payment', 'CONTRACT_NOT_DISBURSED');
    }

    public function test_full_payment_on_a_cancelled_contract_is_refused(): void
    {
        $contract = $this->createdContract();
        Contract::whereKey($contract->id)->update(['status' => Contract::STATUS_CANCELLED]);

        $this->assertRefused($contract, '/api/contracts/make-full-payment', 'CONTRACT_NOT_OPEN');
    }

    public function test_partial_payment_on_a_completed_contract_is_refused(): void
    {
        $contract = $this->disbursedContract();
        Contract::whereKey($contract->id)->update(['status' => Contract::STATUS_COMPLETED]);

        $this->assertRefused($contract, '/api/contracts/make-partial-payment', 'CONTRACT_NOT_OPEN');
    }

    public function test_partial_payment_on_an_undisbursed_contract_is_refused(): void
    {
        $contract = $this->createdContract();

        $this->assertRefused($contract, '/api/contracts/make-partial-payment', 'CONTRACT_NOT_DISBURSED');
    }

    public function test_make_payment_on_an_open_contract_is_still_accepted(): void
    {
        $contract = $this->disbursedContract();

        $this->postJson('/api/contracts/make-payment', [
            'contract_id' => $contract->id, 'amount' => 1000, 'cash' => false,
        ], $this->h + ['Idempotency-Key' => (string) \Illuminate\Support\Str::uuid()])->assertOk();
    }

    private function assertRefused(Contract $contract, string $url, string $errorCode): void
    {
        $before = $this->state($contract);

        // make-payment and make-full-payment require an Idempotency-Key.
        $headers = $this->h + ['Idempotency-Key' => (string) \Illuminate\Support\Str::uuid()];

        $this->postJson($url, ['contract_id' => $contract->id, 'amount' => 1000, 'cash' => false], $headers)
            ->assertStatus(422)
            ->assertJsonPath('error_code', $errorCode);

        $this->assertEquals($before, $this->state($contract));
    }

    private function state(Contract $contract): array
    {
        $pawnshop = Pawnshop::find($this->pawnshop->id);

        return [
            'contract'     => Contract::findOrFail($contract->id)->only(['status', 'provided_amount', 'left', 'penalty_amount']),
            'deals'        => Deal::where('contract_id', $contract->id)->count(),
            'orders'       => Order::where('contract_id', $contract->id)->count(),
            'histories'    => History::where('contract_id', $contract->id)->count(),
            'journals'     => DocumentJournal::where('contract_id', $contract->id)->count(),
            'transactions' => Transaction::where('contract_id', $contract->id)->count(),
            'cashbox'      => round((float) $pawnshop->cashbox, 2),
            'bank_cashbox' => round((float) $pawnshop->bank_cashbox, 2),
        ];
    }

    private function disbursedContract(): Contract
    {
        $contract = $this->createdContract();
        $this->postJson('/api/contracts/pay-amount', ['contract_id' => $contract->id], $this->h)->assertOk();

        return $contract->fresh();
    }

    private function createdContract(): Contract
    {
        $res = $this->postJson('/api/contracts', [
            'type'              => 'individual',
            'name'              => 'Test',
            'surname'           => 'Closed',
            'phone'             => '+37411000000',
            'gender'            => 'MALE',
            'document_type'     => 'ID_CARD',
            'passport_series'   => 'AN' . random_int(1000000, 9999999),
            'passport_validity' => '2030-01-01',
            'passport_issued'   => '2020-01-01 police',
            'date_of_birth'     => '1990-01-01',
            'residency_status'  => 'resident',
            'estimated_amount'  => 160000,
            'provided_amount'   => 120000,
            'deadline'          => 3,
            'interest_rate'     => 0.15,
            'penalty'           => 0.1,
            'lump_rate'         => 2.5,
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
