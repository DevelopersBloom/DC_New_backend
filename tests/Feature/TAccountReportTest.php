<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TAccountReportTest extends TestCase
{
    use DatabaseTransactions;

    protected function getUrl(array $params = []): string
    {
        $query = http_build_query($params);

        return '/api/admin/reports/t-account' . ($query ? '?' . $query : '');
    }

    public function test_missing_account_returns_400(): void
    {
        $this->withoutMiddleware();

        $response = $this->getJson($this->getUrl([
            'startDate' => '2025-01-01',
            'endDate'   => '2025-12-31',
        ]));

        $response->assertStatus(400);
        $response->assertJsonFragment(['error' => 'accountId or accountCode is required']);
    }

    public function test_unknown_account_returns_404(): void
    {
        $this->withoutMiddleware();

        $response = $this->getJson($this->getUrl([
            'startDate'     => '2025-01-01',
            'endDate'       => '2025-12-31',
            'accountCode'   => 'nonexistent-account-xyz',
        ]));

        $response->assertStatus(404);
    }

    public function test_valid_request_returns_expected_shape(): void
    {
        $this->withoutMiddleware();

        $response = $this->getJson($this->getUrl([
            'startDate'   => '2025-01-01',
            'endDate'     => '2025-12-31',
            'accountCode' => '1',
        ]));

        if ($response->status() === 404) {
            $this->markTestSkipped('No chart account with code 1 in test DB');
        }

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'account' => ['id', 'code', 'name'],
            'startDate',
            'endDate',
            'openingBalance' => ['debit', 'credit'],
            'rows',
            'turnover' => ['debit', 'credit'],
            'closingBalance' => ['debit', 'credit'],
        ]);
    }

    public function test_foreign_currency_account_is_reported_only_in_its_currency(): void
    {
        $this->withoutMiddleware();

        $usdId = DB::table('currencies')->where('code', 'USD')->value('id');
        if (!$usdId) {
            $this->markTestSkipped('No USD currency in test DB');
        }

        $now = now();
        $usdAccount = DB::table('chart_of_accounts')->insertGetId([
            'code' => 'T-USD-' . uniqid(), 'name' => 'Test USD', 'currency_id' => $usdId,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $amdAccount = DB::table('chart_of_accounts')->insertGetId([
            'code' => 'T-AMD-' . uniqid(), 'name' => 'Test AMD', 'currency_id' => null,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $journal = fn (string $date, int $dr, int $cr, float $amd, ?int $cur, ?float $fx) => DB::table('documents_journal')->insert([
            'date' => $date, 'document_number' => 'T-' . uniqid(), 'document_type' => 'Հիշարար օրդեր',
            'amount_amd' => $amd, 'currency_id' => $cur, 'amount_currency' => $fx,
            'debit_account_id' => $dr, 'credit_account_id' => $cr,
            'journalable_type' => 'Test', 'journalable_id' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $journal('2026-10-01', $usdAccount, $amdAccount, 40000, $usdId, 100);       // opening: +100 USD
        $journal('2026-11-23', $usdAccount, $amdAccount, 313773.50, $usdId, 866.06); // +866.06 USD
        $journal('2026-11-24', $amdAccount, $usdAccount, 72000, $usdId, 200);        // -200 USD
        $journal('2026-11-25', $usdAccount, $amdAccount, 1500, 1, 0);                // AMD-only revaluation: 0 USD

        $usd = $this->getJson($this->getUrl([
            'startDate' => '2026-11-01', 'endDate' => '2026-11-30', 'accountId' => $usdAccount,
        ]))->assertOk();

        $usd->assertJsonPath('currency_code', 'USD');
        $this->assertEquals(100, $usd->json('openingBalance.debit'));
        $this->assertEquals(866.06, $usd->json('turnover.debit'));
        $this->assertEquals(200, $usd->json('turnover.credit'));
        $this->assertEquals(766.06, $usd->json('closingBalance.debit'));
        $this->assertEquals([866.06, null, 0.0], array_column($usd->json('rows'), 'debit_amount'));

        $amd = $this->getJson($this->getUrl([
            'startDate' => '2026-11-01', 'endDate' => '2026-11-30', 'accountId' => $amdAccount,
        ]))->assertOk();

        $amd->assertJsonPath('currency_code', 'AMD');
        $this->assertEquals(40000, $amd->json('openingBalance.credit'));
        $this->assertEquals(72000, $amd->json('turnover.debit'));
        $this->assertEquals(315273.50, $amd->json('turnover.credit'));
    }
}
