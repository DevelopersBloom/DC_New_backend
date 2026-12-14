<?php

namespace Tests\Unit;

use App\Http\Controllers\ContractControllerNew;
use App\Http\Requests\ContractRequest;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * A6: no negative or zero amount or term, no negative rate.
 * A7: a rate too high for the database is refused (422), not a 500.
 */
class ContractRequestBoundsTest extends TestCase
{
    private function errors(array $override): array
    {
        $data = array_merge([
            'estimated_amount' => 160000, 'provided_amount' => 120000, 'deadline' => 12,
            'interest_rate' => 0.15, 'penalty' => 0.1, 'lump_rate' => 2.5, 'payment_type' => 'amortized',
        ], $override);

        // Only the fields under test: category_id and the rest need reference data.
        $rules = array_intersect_key((new ContractRequest())->rules(), $data);

        return Validator::make($data, $rules, (new ContractRequest())->messages())->errors()->toArray();
    }

    public function test_a_valid_contract_passes(): void
    {
        $this->assertSame([], $this->errors([]));
        $this->assertSame([], $this->errors(['interest_rate' => 0, 'lump_rate' => 0, 'penalty' => 0]));
    }

    /** @dataProvider invalidValues */
    public function test_invalid_values_are_refused(string $field, $value): void
    {
        $this->assertArrayHasKey($field, $this->errors([$field => $value]));
    }

    public static function invalidValues(): array
    {
        return [
            'amount -1'          => ['provided_amount', -1],
            'amount 0'           => ['provided_amount', 0],
            'estimated 0'        => ['estimated_amount', 0],
            'term 0'             => ['deadline', 0],
            'term -1'            => ['deadline', -1],
            'rate -1'            => ['interest_rate', -1],
            'rate 100'           => ['interest_rate', 100],
            'penalty -1'         => ['penalty', -1],
            'lump -1'            => ['lump_rate', -1],
            'fee -1'             => ['fee_annual_rate', -1],
            'kasko -1'           => ['kasko_amount', -1],
            'contract amount -1' => ['contract_amount', -1],
        ];
    }

    /** N8: the ceiling cannot be below the first disbursement; equal or absent is fine. */
    public function test_contract_amount_cannot_be_below_provided_amount(): void
    {
        $this->assertArrayHasKey('contract_amount', $this->errors(['contract_amount' => 50000, 'provided_amount' => 100000]));
        $this->assertSame([], $this->errors(['contract_amount' => 100000, 'provided_amount' => 100000]));
        $this->assertSame([], $this->errors(['contract_amount' => 150000, 'provided_amount' => 100000]));
        $this->assertSame([], $this->errors(['contract_amount' => null, 'provided_amount' => 100000]));
    }

    public function test_effective_rates_must_fit_their_columns(): void
    {
        // 0.15 %/day and 2.5 %/day (77,622 % a year) fit; 3 %/day (200,496 %) does not.
        $this->assertTrue(ContractControllerNew::effectiveRatesFit(['annual' => 70.52, 'daily' => 0.146, 'kasko_annual' => null, 'kasko_daily' => null]));
        $this->assertTrue(ContractControllerNew::effectiveRatesFit(['annual' => 77622.5, 'daily' => 1.84]));
        $this->assertFalse(ContractControllerNew::effectiveRatesFit(['annual' => 200496.2, 'daily' => 2.1]));
        $this->assertFalse(ContractControllerNew::effectiveRatesFit(['annual' => INF, 'daily' => 2.1]));
        $this->assertFalse(ContractControllerNew::effectiveRatesFit(['annual' => 50, 'daily' => 0.1, 'kasko_annual' => 1e6]));
        $this->assertTrue(ContractControllerNew::effectiveRatesFit(['annual' => null, 'daily' => null]));
    }

    public function test_missing_effective_rate_is_refused_when_there_is_interest(): void
    {
        // A7 / C11-3: for 15-99.9 %/day the XIRR finds no solution and returns null.
        $this->assertFalse(ContractControllerNew::effectiveRatesFit(['annual' => null, 'daily' => null], 15.0));
        $this->assertFalse(ContractControllerNew::effectiveRatesFit(['annual' => 70.52, 'daily' => null], 0.15));
        // No interest: nothing to calculate.
        $this->assertTrue(ContractControllerNew::effectiveRatesFit(['annual' => null, 'daily' => null], 0.0));
        // Kasko rates are not required.
        $this->assertTrue(ContractControllerNew::effectiveRatesFit(['annual' => 70.52, 'daily' => 0.146, 'kasko_annual' => null, 'kasko_daily' => null], 0.15));
    }
}
