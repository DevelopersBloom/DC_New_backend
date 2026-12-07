<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\ContractAgreement;
use App\Models\Deal;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\LoanApplicationWorld;
use Tests\TestCase;

/**
 * N4: re-provide needs the reprovide_contract_amount permission and an
 * Idempotency-Key; a duplicate key pays out once.
 */
class ReprovideAccessTest extends TestCase
{
    use DatabaseTransactions, LoanApplicationWorld;

    private array $h;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLoanApplicationWorld();
        $this->h = $this->authHeaders($this->userWith([
            'create_contract', 'pay_contract_amount', 'reprovide_contract_amount',
        ]));
    }

    public function test_same_idempotency_key_pays_out_once(): void
    {
        $contract = $this->disbursedContract();
        $key = (string) Str::uuid();

        $first  = $this->reprovide($contract, 20000, $this->h + ['Idempotency-Key' => $key])->assertOk();
        $second = $this->reprovide($contract, 20000, $this->h + ['Idempotency-Key' => $key])->assertOk();

        $this->assertSame($first->json('agreement_id'), $second->json('agreement_id'));
        $this->assertEquals(100000 + 20000, (float) $contract->fresh()->provided_amount);
        $this->assertSame(1, ContractAgreement::where('contract_id', $contract->id)->count());
    }

    public function test_user_without_permission_gets_403(): void
    {
        $contract = $this->disbursedContract();
        $deals = Deal::where('contract_id', $contract->id)->count();

        $other = $this->authHeaders($this->userWith(['view_contracts']));
        $this->reprovide($contract, 20000, $other + ['Idempotency-Key' => (string) Str::uuid()])->assertForbidden();

        $this->assertEquals(100000, (float) $contract->fresh()->provided_amount);
        $this->assertSame($deals, Deal::where('contract_id', $contract->id)->count());
    }

    public function test_missing_idempotency_key_is_refused(): void
    {
        $contract = $this->disbursedContract();

        $this->reprovide($contract, 20000, $this->h)->assertStatus(400);
        $this->assertEquals(100000, (float) $contract->fresh()->provided_amount);
    }

    public function test_refused_request_releases_its_key_for_a_corrected_retry(): void
    {
        $contract = $this->disbursedContract();
        $key = (string) Str::uuid();

        // Above the 50,000 headroom → 422; the same key then works for a valid amount.
        $this->reprovide($contract, 60000, $this->h + ['Idempotency-Key' => $key])->assertStatus(422);
        $this->reprovide($contract, 20000, $this->h + ['Idempotency-Key' => $key])->assertOk();

        $this->assertEquals(120000, (float) $contract->fresh()->provided_amount);
    }

    private function reprovide(Contract $contract, float $amount, array $headers)
    {
        return $this->postJson('/api/contracts/reprovide-amount', [
            'contract_id'    => $contract->id,
            'amount'         => $amount,
            'reprovide_date' => Carbon::now('Asia/Yerevan')->toDateString(),
        ], $headers);
    }

    private function disbursedContract(): Contract
    {
        $res = $this->postJson('/api/contracts', [
            'type'              => 'individual',
            'name'              => 'Test',
            'surname'           => 'Access',
            'phone'             => '+37411000000',
            'gender'            => 'MALE',
            'document_type'     => 'ID_CARD',
            'passport_series'   => 'AN' . random_int(1000000, 9999999),
            'passport_validity' => '2030-01-01',
            'passport_issued'   => '2020-01-01 police',
            'date_of_birth'     => '1990-01-01',
            'residency_status'  => 'resident',
            'estimated_amount'  => 200000,
            'provided_amount'   => 100000,
            'deadline'          => 6,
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

        $contract = Contract::findOrFail($res->json('contract_id'));
        $this->postJson('/api/contracts/pay-amount', ['contract_id' => $contract->id], $this->h)->assertOk();

        $contract->refresh();
        $contract->contract_amount = 150000;
        $contract->saveQuietly();

        return $contract->fresh();
    }
}
