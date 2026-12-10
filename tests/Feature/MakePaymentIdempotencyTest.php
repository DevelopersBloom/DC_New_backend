<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Deal;
use App\Models\Payment;
use App\Models\PaymentEntry;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\LoanApplicationWorld;
use Tests\TestCase;

/**
 * B13: make-payment honours the Idempotency-Key, as make-full-payment does. The same
 * request sent twice with one key is booked once and the retry gets the first response;
 * a request without the key is refused; a refused request releases its key, so the
 * corrected retry with the same key is processed instead of getting 409.
 */
class MakePaymentIdempotencyTest extends TestCase
{
    use DatabaseTransactions, LoanApplicationWorld;

    private array $h;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLoanApplicationWorld();
        $this->h = $this->authHeaders($this->userWith([
            'create_contract', 'pay_contract_amount', 'make_contract_payment',
        ]));
    }

    public function test_the_same_key_twice_books_one_payment(): void
    {
        $contract = $this->disbursedContract();
        $headers  = $this->h + ['Idempotency-Key' => (string) Str::uuid()];
        $body     = ['contract_id' => $contract->id, 'amount' => 1000, 'cash' => false];

        $first  = $this->postJson('/api/contracts/make-payment', $body, $headers)->assertOk();
        $before = $this->state($contract);
        $second = $this->postJson('/api/contracts/make-payment', $body, $headers)->assertOk();

        // Same content; the stored JSON column may return the keys in another order.
        $this->assertEquals($first->json(), $second->json());
        $this->assertEquals($before, $this->state($contract), 'booked a second time');
        $this->assertSame(1, Deal::where('contract_id', $contract->id)->where('filter_type', 'payment')->count());
    }

    public function test_a_request_without_a_key_is_refused(): void
    {
        $contract = $this->disbursedContract();
        $before   = $this->state($contract);

        $this->postJson('/api/contracts/make-payment', [
            'contract_id' => $contract->id, 'amount' => 1000, 'cash' => false,
        ], $this->h)->assertStatus(400);

        $this->assertEquals($before, $this->state($contract));
    }

    public function test_a_refused_request_releases_its_key(): void
    {
        $contract = $this->disbursedContract();
        $this->postJson('/api/contracts/make-payment', [
            'contract_id' => $contract->id, 'amount' => 1000, 'cash' => false,
        ], $this->h + ['Idempotency-Key' => (string) Str::uuid()])->assertOk();

        // A later operation exists: the payment is refused (B09).
        $deals = Deal::where('contract_id', $contract->id)->where('filter_type', 'payment');
        (clone $deals)->update(['date' => now()->addDay()->toDateString()]);

        $headers = $this->h + ['Idempotency-Key' => (string) Str::uuid()];
        $body    = ['contract_id' => $contract->id, 'amount' => 2000, 'cash' => false];
        $this->postJson('/api/contracts/make-payment', $body, $headers)->assertStatus(422);

        (clone $deals)->update(['date' => now()->toDateString()]);
        $this->postJson('/api/contracts/make-payment', $body, $headers)->assertOk();

        $this->assertSame(2, (clone $deals)->count());
    }

    private function state(Contract $contract): array
    {
        return [
            'contract' => Contract::findOrFail($contract->id)->only(['status', 'left', 'collected']),
            'deals'    => Deal::where('contract_id', $contract->id)->count(),
            'entries'  => PaymentEntry::where('contract_id', $contract->id)->count(),
            'payments' => Payment::where('contract_id', $contract->id)->get(['id', 'status', 'paid'])->toArray(),
        ];
    }

    private function disbursedContract(): Contract
    {
        $res = $this->postJson('/api/contracts', [
            'type'              => 'individual',
            'name'              => 'Test',
            'surname'           => 'Idempotent',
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
