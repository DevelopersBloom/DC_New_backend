<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Transactions journal and documents journal for a USD memorial order
 * Dr 102104-like USD account / Cr AMD account.
 */
class JournalForeignCurrencyTest extends TestCase
{
    use DatabaseTransactions;

    private function seedRows(): array
    {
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

        $usdDoc = 'T-USD-' . uniqid();
        $amdDoc = 'T-AMD-' . uniqid();
        foreach ([[$usdDoc, $usdId, 866.06, 313773.50], [$amdDoc, 1, 0, 50000]] as [$doc, $cur, $fx, $amd]) {
            DB::table('documents_journal')->insert([
                'date' => '2026-11-23', 'document_number' => $doc, 'document_type' => 'Հիշարար օրդեր',
                'amount_amd' => $amd, 'currency_id' => $cur, 'amount_currency' => $fx,
                'debit_account_id' => $usdAccount, 'credit_account_id' => $amdAccount,
                'journalable_type' => 'Test', 'journalable_id' => 0,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        return [$usdDoc, $amdDoc];
    }

    private function rowFor(array $rows, string $doc): array
    {
        return collect($rows)->firstWhere('document_number', $doc);
    }

    public function test_transactions_journal_shows_each_sides_currency_and_foreign_amount(): void
    {
        $this->withoutMiddleware();
        [$usdDoc, $amdDoc] = $this->seedRows();

        $rows = $this->getJson('/api/admin/transactions?' . http_build_query([
            'from_date' => '2026-11-23', 'to_date' => '2026-11-23', 'per_page' => 500,
        ]))->assertOk()->json('data');

        $usd = $this->rowFor($rows, $usdDoc);
        $this->assertSame('USD', $usd['debit_currency_code']);
        $this->assertSame('AMD', $usd['credit_currency_code']);
        $this->assertEquals(866.06, $usd['amount_foreign']);
        $this->assertSame('USD', $usd['amount_foreign_currency_code']);

        $amd = $this->rowFor($rows, $amdDoc);
        $this->assertNull($amd['amount_foreign']);
        $this->assertNull($amd['amount_foreign_currency_code']);
    }

    public function test_documents_journal_returns_foreign_amount(): void
    {
        $this->withoutMiddleware();
        [$usdDoc] = $this->seedRows();

        $rows = $this->getJson('/api/admin/transactions/loan-ndms?' . http_build_query([
            'document_number' => $usdDoc, 'per_page' => 50,
        ]))->assertOk()->json('data');

        $usd = $this->rowFor($rows, $usdDoc);
        $this->assertSame('USD', $usd['amount_currency']);
        $this->assertEquals(866.06, $usd['amount_foreign']);
        $this->assertEquals(313773.50, $usd['amount_amd']);
    }
}
