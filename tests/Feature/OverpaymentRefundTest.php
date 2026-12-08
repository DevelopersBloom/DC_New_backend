<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Deal;
use App\Models\DocumentJournal;
use App\Models\Order;
use App\Models\Pawnshop;
use App\Models\Transaction;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Concerns\LoanApplicationWorld;
use Tests\TestCase;

/**
 * N5 (owner Q8, Q11(c)): paying more than the payoff closes the contract, the
 * excess is received and returned at once through 39920 (never income), and
 * deleting the payoff deal takes the refund with it.
 */
class OverpaymentRefundTest extends TestCase
{
    use DatabaseTransactions, LoanApplicationWorld;

    private array $h;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLoanApplicationWorld();
        $this->h = $this->authHeaders($this->userWith([
            'create_contract', 'pay_contract_amount', 'make_contract_payment', 'view_contracts', 'delete_deal',
        ]));
    }

    public function test_bank_overpayment_closes_the_contract_and_refunds_the_excess(): void
    {
        $this->assertOverpaymentRefunded(false);
    }

    public function test_cash_overpayment_closes_the_contract_and_refunds_the_excess(): void
    {
        $this->assertOverpaymentRefunded(true);
    }

    public function test_exact_payoff_books_no_refund(): void
    {
        $contract = $this->disbursedContract();
        $payoff   = $this->payoff($contract, false);

        $res = $this->pay($contract, $payoff, false)->assertOk();
        $this->assertEquals(0, (float) $res->json('overpayment_refund_amount'));

        $this->assertSame(0, $this->refundDeals($contract)->count());
    }

    /** T3 (owner Q13): the cash payoff rounded to 10 dram (also DOWN, 75,202 → 75,200) closes the contract. */
    public function test_cash_payoff_rounded_to_ten_dram_closes_the_contract(): void
    {
        $contract = $this->disbursedContract();
        $quote = $this->getJson("/api/contracts/{$contract->id}/full-payment-amount", $this->h)->assertOk();

        $res = $this->pay($contract, (float) $quote->json('cash_amount'), true)->assertOk();

        $this->assertSame(Contract::STATUS_COMPLETED, Contract::findOrFail($contract->id)->status);
        $this->assertEquals(0, (float) $res->json('overpayment_refund_amount'));
        $this->assertSame(0, $this->refundDeals($contract)->count());
    }

    public function test_deleting_the_payoff_deal_also_reverses_the_refund(): void
    {
        $contract = $this->disbursedContract();
        $before   = $this->balances();

        $this->pay($contract, $this->payoff($contract, false) + 500, false)->assertOk();

        $payoffDeal = Deal::where('contract_id', $contract->id)->where('filter_type', 'full_payment')->firstOrFail();
        $this->deleteJson("/api/admin/delete-deal/{$payoffDeal->id}", [], $this->h)->assertOk();

        $this->assertSame(0, $this->refundDeals($contract)->count());
        $this->assertSame(0, DocumentJournal::where('contract_id', $contract->id)
            ->whereIn('document_type', ['overpayment_received', 'overpayment_refund'])->count());
        $this->assertEquals($before, $this->balances());
        $this->assertSame('initial', Contract::findOrFail($contract->id)->status);
    }

    private function assertOverpaymentRefunded(bool $cash): void
    {
        $contract = $this->disbursedContract();
        $payoff   = $this->payoff($contract, $cash);
        $before   = $this->balances();

        $res = $this->pay($contract, $payoff + 500, $cash)
            ->assertOk()
            ->assertJsonPath('overpayment_refund_amount', 500);

        $this->assertSame(Contract::STATUS_COMPLETED, Contract::findOrFail($contract->id)->status);

        // Only the payoff stays in the till: the 500 came in and went straight out.
        // An early payoff also pays back part of the one-time fee (T7).
        $after = $this->balances();
        $key   = $cash ? 'cashbox' : 'bank_cashbox';
        $lumpRefund = (float) $res->json('refund_amount');
        $this->assertEqualsWithDelta($before[$key] + $payoff - $lumpRefund, $after[$key], 0.01);

        $refund = $this->refundDeals($contract)->sole();
        $this->assertSame('out', $refund->type);
        $this->assertEqualsWithDelta(500, (float) $refund->amount, 0.01);
        $this->assertSame(1, Order::where('contract_id', $contract->id)->where('filter', Order::REFUND_OVERPAYMENT_FILTER)->count());

        // The two legs mirror each other, so 39920 nets to zero.
        $received = Transaction::where('contract_id', $contract->id)->where('document_type', 'overpayment_received')->sole();
        $refunded = Transaction::where('contract_id', $contract->id)->where('document_type', 'overpayment_refund')->sole();
        $this->assertSame($received->debit_account_id, $refunded->credit_account_id);
        $this->assertSame($received->credit_account_id, $refunded->debit_account_id);
        $this->assertEqualsWithDelta(500, (float) $received->amount_amd, 0.01);
        $this->assertEqualsWithDelta(500, (float) $refunded->amount_amd, 0.01);
    }

    private function pay(Contract $contract, float $amount, bool $cash)
    {
        return $this->postJson('/api/contracts/make-payment', [
            'contract_id' => $contract->id, 'amount' => $amount, 'cash' => $cash,
        ], $this->h + ['Idempotency-Key' => (string) \Illuminate\Support\Str::uuid()]);
    }

    private function payoff(Contract $contract, bool $cash): float
    {
        $quote = $this->getJson("/api/contracts/{$contract->id}/full-payment-amount", $this->h)->assertOk();

        return (float) $quote->json($cash ? 'cash_amount' : 'full_payment_amount');
    }

    private function refundDeals(Contract $contract)
    {
        return Deal::where('contract_id', $contract->id)->where('filter_type', Order::REFUND_OVERPAYMENT_FILTER)->get();
    }

    private function balances(): array
    {
        $pawnshop = Pawnshop::find($this->pawnshop->id);

        return [
            'cashbox'      => round((float) $pawnshop->cashbox, 2),
            'bank_cashbox' => round((float) $pawnshop->bank_cashbox, 2),
        ];
    }

    private function disbursedContract(): Contract
    {
        $res = $this->postJson('/api/contracts', [
            'type'              => 'individual',
            'name'              => 'Test',
            'surname'           => 'Overpay',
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
