<?php

namespace Tests\Unit;

use App\Http\Resources\ContractDetailResource;
use App\Models\Client;
use App\Models\Contract;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A5: the contract API returns the stored kasko XIRR as effective_annual_rate_kasko,
 * not the daily rate × 365 (simple, not compound: 107.29 % instead of 191.94 %).
 */
class ContractDetailKaskoRateTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement("SET SESSION sql_mode = ''");
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
    }

    protected function tearDown(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        parent::tearDown();
    }

    private function detail(array $rates): array
    {
        $client = new Client();
        $client->forceFill(['name' => 'Kasko', 'surname' => 'Rate'])->saveQuietly();

        $contract = new Contract();
        $contract->forceFill([
            'client_id' => $client->id, 'provided_amount' => 3000000, 'estimated_amount' => 4000000,
            'interest_rate' => 0.05, 'payment_type' => 'amortized', 'status' => 'initial',
            'date' => '2026-01-15', 'deadline' => '2027-01-15',
        ] + $rates)->saveQuietly();

        return (new ContractDetailResource(Contract::find($contract->id)))->toArray(request())['contract'];
    }

    public function test_the_annual_kasko_rate_is_the_stored_xirr(): void
    {
        $daily  = (pow(1 + 1.9194, 1 / 365) - 1) * 100;
        $detail = $this->detail([
            'kasko_amount' => 150000, 'effective_rate_kasko' => $daily, 'effective_rate_annual_kasko' => 191.94,
        ]);

        $this->assertEqualsWithDelta(191.94, (float) $detail['effective_annual_rate_kasko'], 0.000001);
        $this->assertEqualsWithDelta($daily, (float) $detail['effective_rate_kasko'], 0.000001);
    }

    public function test_no_kasko_rate_without_kasko(): void
    {
        $this->assertNull($this->detail([])['effective_annual_rate_kasko']);
    }
}
