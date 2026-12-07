<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\ContractAgreement;
use App\Models\Deal;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Concerns\LoanApplicationWorld;
use Tests\TestCase;

/** Agreements (Համաձայնագիր): one per re-provide, with a downloadable docx. */
class ContractAgreementTest extends TestCase
{
    use DatabaseTransactions, LoanApplicationWorld;

    private array $h;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLoanApplicationWorld();
        $this->h = $this->authHeaders($this->userWith([
            'create_contract', 'pay_contract_amount', 'view_contracts', 'download_contract_file',
            'update_contract_number', 'reprovide_contract_amount',
        ]));
    }

    public function test_contract_documents_zip_includes_the_agreements(): void
    {
        $contract = $this->disbursedContract();
        $this->reprovide($contract, 40000)->assertOk();

        $response = $this->get("/api/contracts/download/{$contract->id}", $this->h);
        $response->assertOk();

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()) === true);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();

        $this->assertContains(str_replace('/', '-', $contract->num . '/1') . '_համաձայնագիր.docx', $names);
    }

    public function test_contract_detail_links_the_payout_history_row_to_its_agreement(): void
    {
        $contract = $this->disbursedContract();
        $agreementId = $this->reprovide($contract, 25000)->assertOk()->json('agreement_id');

        $body = $this->getJson("/api/contracts/{$contract->id}", $this->h)->assertOk()->json();
        $detail = $body['data'] ?? $body;

        $linked = collect($detail['history'])->filter(fn ($h) => ($h['agreement']['id'] ?? null) === $agreementId);
        $this->assertCount(1, $linked);
        $this->assertSame('ՄԳ տրամադրում', $linked->first()['type']);
        $this->assertSame($contract->num . '/1', $linked->first()['agreement']['num']);
        $this->assertSame($agreementId, $detail['agreements'][0]['id']);
    }

    public function test_renumbering_the_contract_renumbers_its_agreements(): void
    {
        $contract = $this->disbursedContract();
        $agreementId = $this->reprovide($contract, 30000)->assertOk()->json('agreement_id');

        $newNum = random_int(900000000, 999999999);
        $this->putJson("/api/contracts/update-number/{$contract->id}", ['contract_number' => $newNum], $this->h)->assertOk();

        $this->assertSame($newNum . '/1', ContractAgreement::find($agreementId)->num);
    }

    private function disbursedContract(): Contract
    {
        $res = $this->postJson('/api/contracts', [
            'type'              => 'individual',
            'name'              => 'Test',
            'surname'           => 'Agreement',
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
            'interest_rate'     => 0.0657, // daily %, ~24% a year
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
        // Leave headroom under the ceiling for a re-provide.
        $contract->contract_amount = (float) $contract->provided_amount + 100000;
        $contract->saveQuietly();

        return $contract->fresh();
    }

    private function reprovide(Contract $contract, float $amount)
    {
        return $this->postJson('/api/contracts/reprovide-amount', [
            'contract_id'    => $contract->id,
            'amount'         => $amount,
            'reprovide_date' => Carbon::now('Asia/Yerevan')->toDateString(),
        ], $this->h + ['Idempotency-Key' => (string) \Illuminate\Support\Str::uuid()]);
    }

    public function test_reprovide_creates_an_agreement_with_schedule_snapshot(): void
    {
        $contract = $this->disbursedContract();

        $res = $this->reprovide($contract, 60000);
        $res->assertOk();

        $agreement = ContractAgreement::findOrFail($res->json('agreement_id'));
        $contract->refresh();

        $this->assertSame($contract->num . '/1', $agreement->num);
        $this->assertSame(1, (int) $agreement->sequence);
        $this->assertEquals(60000.0, $agreement->amount);
        $this->assertEquals(1200.0, $agreement->lump_amount); // 2% of 60,000, floored to 10
        $this->assertEquals((float) $contract->left, $agreement->principal_after);
        // Known limitation: copied, not recalculated.
        $this->assertEqualsWithDelta((float) $contract->effective_annual_rate, $agreement->effective_annual_rate, 0.0001);
        $this->assertNotEmpty($agreement->schedule);
        $this->assertArrayHasKey('remaining', $agreement->schedule[0]);

        $second = $this->reprovide($contract->fresh(), 10000);
        $second->assertOk();
        $this->assertSame($contract->num . '/2', ContractAgreement::find($second->json('agreement_id'))->num);

        $this->getJson("/api/contracts/{$contract->id}/agreements", $this->h)
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_agreement_docx_has_no_unfilled_placeholders(): void
    {
        $contract = $this->disbursedContract();
        $agreementId = $this->reprovide($contract, 50000)->assertOk()->json('agreement_id');

        $response = $this->get("/api/contracts/agreements/{$agreementId}/download", $this->h);
        $response->assertOk();

        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        $text = strip_tags($xml);
        $this->assertStringNotContainsString('${', $text);
        $this->assertStringContainsString($contract->num . '/1', $text);
    }

    public function test_deleting_the_reprovide_deal_soft_deletes_the_agreement(): void
    {
        $contract = $this->disbursedContract();
        $agreement = ContractAgreement::findOrFail(
            $this->reprovide($contract, 30000)->assertOk()->json('agreement_id')
        );

        Deal::findOrFail($agreement->deal_id)->delete();

        $this->assertSoftDeleted('contract_agreements', ['id' => $agreement->id]);
    }
}
