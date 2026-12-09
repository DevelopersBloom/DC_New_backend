<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Deal;
use App\Models\DocumentJournal;
use App\Models\Prepayment;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\LoanApplicationWorld;
use Tests\TestCase;

/**
 * B07: a payoff with an unapplied prepayment posts the loan principal once —
 * the cash part as pay_mother_amount, the bucket part as
 * prepayment_apply_principal — so together they equal the loan balance.
 */
class PayoffWithPrepaymentTest extends TestCase
{
    use DatabaseTransactions, LoanApplicationWorld;

    private array $h;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLoanApplicationWorld();
        $this->h = $this->authHeaders($this->userWith([
            'create_contract', 'pay_contract_amount', 'make_contract_payment', 'make_full_contract_payment', 'view_contracts',
        ]));
    }

    public function test_bucket_principal_is_posted_once_on_payoff(): void
    {
        $contract = $this->disbursedContract();

        // Early payment on the disbursement day: it stays in the prepayment bucket (B06).
        $this->postJson('/api/contracts/make-payment', [
            'contract_id' => $contract->id, 'amount' => 10000, 'cash' => false,
        ], $this->h + ['Idempotency-Key' => (string) \Illuminate\Support\Str::uuid()])->assertOk();
        $this->assertGreaterThan(0, Prepayment::where('contract_id', $contract->id)->where('status', 'unpaid')->count());

        $loan  = (float) Contract::findOrFail($contract->id)->provided_amount;
        $quote = $this->getJson("/api/contracts/{$contract->id}/full-payment-amount", $this->h)->assertOk();
        $bucketPrincipal = (float) $quote->json('prepayment_credit');
        $this->assertGreaterThan(0, $bucketPrincipal);

        $this->postJson('/api/contracts/make-full-payment', [
            'contract_id' => $contract->id, 'amount' => $quote->json('full_payment_amount'), 'cash' => false,
        ], $this->h + ['Idempotency-Key' => (string) Str::uuid()])->assertOk();

        $dealId = Deal::where('contract_id', $contract->id)->where('filter_type', 'full_payment')->value('id');
        $fromCash = (float) DocumentJournal::where('deal_id', $dealId)->where('document_type', 'pay_mother_amount')->sum('amount_amd');
        $fromBucket = (float) DocumentJournal::where('deal_id', $dealId)
            ->where('document_type', DocumentJournal::PREPAYMENT_APPLY_PRINCIPAL)->sum('amount_amd');

        $this->assertEqualsWithDelta($loan - $bucketPrincipal, $fromCash, 0.01, 'cash principal posting');
        $this->assertEqualsWithDelta($bucketPrincipal, $fromBucket, 0.01, 'bucket principal posting');
        $this->assertEqualsWithDelta($loan, $fromCash + $fromBucket, 0.01, 'principal posted more than the loan');
    }

    private function disbursedContract(): Contract
    {
        $res = $this->postJson('/api/contracts', [
            'type'              => 'individual',
            'name'              => 'Test',
            'surname'           => 'Bucket',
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
