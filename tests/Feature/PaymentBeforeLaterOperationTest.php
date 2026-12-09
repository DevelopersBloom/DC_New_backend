<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Deal;
use App\Models\DocumentJournal;
use App\Models\Order;
use App\Models\Pawnshop;
use App\Models\Payment;
use App\Models\PaymentEntry;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Concerns\LoanApplicationWorld;
use Tests\TestCase;

/**
 * B09 (Q14): a payment dated before an operation that already exists on the contract
 * is refused with 422 LATER_OPERATIONS_EXIST, as make-full-payment already did — the
 * later operation was split on the balance and schedule this payment would change.
 * A second payment on the same day is still accepted.
 */
class PaymentBeforeLaterOperationTest extends TestCase
{
    use DatabaseTransactions, LoanApplicationWorld;

    private array $h;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLoanApplicationWorld();
        $this->h = $this->authHeaders($this->userWith([
            'create_contract', 'pay_contract_amount', 'make_contract_payment', 'make_partial_contract_payment',
        ]));
    }

    /** A disbursed contract whose last payment is dated tomorrow, i.e. after any payment made today. */
    private function contractWithALaterPayment(): Contract
    {
        $contract = $this->disbursedContract();
        $this->postJson('/api/contracts/make-payment', [
            'contract_id' => $contract->id, 'amount' => 1000, 'cash' => false,
        ], $this->h + $this->key())->assertOk();

        Deal::where('contract_id', $contract->id)->where('filter_type', 'payment')
            ->update(['date' => now()->addDay()->toDateString()]);

        return $contract->fresh();
    }

    public function test_make_payment_before_a_later_payment_is_refused(): void
    {
        $contract = $this->contractWithALaterPayment();

        $this->assertRefused($contract, '/api/contracts/make-payment');
    }

    public function test_partial_payment_before_a_later_payment_is_refused(): void
    {
        $contract = $this->contractWithALaterPayment();

        $this->assertRefused($contract, '/api/contracts/make-partial-payment');
    }

    public function test_a_second_payment_the_same_day_is_accepted(): void
    {
        $contract = $this->disbursedContract();

        foreach ([1000, 2000] as $amount) {
            $this->postJson('/api/contracts/make-payment', [
                'contract_id' => $contract->id, 'amount' => $amount, 'cash' => false,
            ], $this->h + $this->key())->assertOk();
        }

        $this->assertSame(2, Deal::where('contract_id', $contract->id)->where('filter_type', 'payment')->count());
    }

    private function assertRefused(Contract $contract, string $url): void
    {
        $before = $this->state($contract);

        $this->postJson($url, ['contract_id' => $contract->id, 'amount' => 1000, 'cash' => false], $this->h + $this->key())
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'LATER_OPERATIONS_EXIST');

        $this->assertEquals($before, $this->state($contract), 'something was booked');
    }

    /** make-payment requires an Idempotency-Key (B13); a new one per request. */
    private function key(): array
    {
        return ['Idempotency-Key' => (string) \Illuminate\Support\Str::uuid()];
    }

    private function state(Contract $contract): array
    {
        $pawnshop = Pawnshop::find($this->pawnshop->id);

        return [
            'contract'     => Contract::findOrFail($contract->id)->only(['status', 'provided_amount', 'left', 'collected']),
            'deals'        => Deal::where('contract_id', $contract->id)->count(),
            'orders'       => Order::where('contract_id', $contract->id)->count(),
            'journals'     => DocumentJournal::where('contract_id', $contract->id)->count(),
            'entries'      => PaymentEntry::where('contract_id', $contract->id)->count(),
            'payments'     => Payment::where('contract_id', $contract->id)->count(),
            'cashbox'      => round((float) $pawnshop->cashbox, 2),
            'bank_cashbox' => round((float) $pawnshop->bank_cashbox, 2),
        ];
    }

    private function disbursedContract(): Contract
    {
        $res = $this->postJson('/api/contracts', [
            'type'              => 'individual',
            'name'              => 'Test',
            'surname'           => 'Later',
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

        $contract = Contract::findOrFail($res->json('contract_id'));
        $this->postJson('/api/contracts/pay-amount', ['contract_id' => $contract->id], $this->h)->assertOk();

        return $contract->fresh();
    }
}
