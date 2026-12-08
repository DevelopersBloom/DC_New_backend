<?php

namespace Tests\Unit;

use App\Models\Payment;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * T2: PGI_ID is a varchar column, so max('PGI_ID') compared text and returned
 * '9' for rows 1…12; a re-provide then numbered its rows from 10 and reused
 * 10, 11, 12. Payments has no FK on contract_id, so an unused id is enough.
 */
class PaymentMaxPgiIdTest extends TestCase
{
    use DatabaseTransactions;

    private int $contractId = 987654321;

    public function test_max_pgi_id_is_numeric_with_more_than_ten_rows(): void
    {
        foreach (range(1, 12) as $pgi) {
            $this->row($pgi);
        }

        $this->assertSame(12, Payment::maxPgiId($this->contractId));
    }

    public function test_soft_deleted_rows_still_count(): void
    {
        foreach (range(1, 11) as $pgi) {
            $this->row($pgi);
        }
        $this->row(13)->delete();

        $this->assertSame(13, Payment::maxPgiId($this->contractId));
    }

    public function test_contract_without_rows_starts_at_zero(): void
    {
        $this->assertSame(0, Payment::maxPgiId($this->contractId));
    }

    private function row(int $pgi): Payment
    {
        return Payment::create([
            'contract_id' => $this->contractId,
            'PGI_ID'      => (string) $pgi,
            'type'        => 'regular',
            'status'      => 'initial',
            'date'        => '2026-01-01',
        ]);
    }
}
