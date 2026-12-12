<?php

namespace Tests\Unit;

use App\Models\Client;
use App\Models\Contract;
use App\Models\Payment;
use App\Models\User;
use App\Services\ContractService;
use App\Services\Schedule\KaskoSchedule;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A4 (owner: option a, yearly kasko): the first year is paid at disbursement; each
 * following year is on the row due on or just before the anniversary — rows 12, 24, …
 * — never on the last row, and not moved or duplicated by working-day shifts (a due
 * date pushed from 12-31 into January used to get the kasko of the next year).
 */
class KaskoScheduleTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        DB::statement("SET SESSION sql_mode = ''");
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        Auth::setUser(User::first() ?? tap(new User(), fn ($u) => $u->forceFill(['id' => 1, 'pawnshop_id' => 1])));
    }

    protected function tearDown(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        parent::tearDown();
    }

    /** Row numbers (1-based, counting installments only) that carry kasko. */
    private function kaskoRows(int $months, string $date, ?int $paymentDay = null, string $type = 'amortized'): array
    {
        $client = new Client();
        $client->forceFill(['name' => 'Kasko', 'surname' => 'Car'])->saveQuietly();

        $contract = new Contract();
        $contract->forceFill([
            'client_id' => $client->id,
            'provided_amount' => 3000000, 'left' => 3000000, 'mother' => 3000000, 'estimated_amount' => 4000000,
            'interest_rate' => 0.05, 'fee_annual_rate' => 0, 'penalty' => 0.1, 'lump_rate' => 0, 'kasko_amount' => 150000,
            'payment_type' => $type, 'deadline_days' => $months, 'status' => 'initial', 'payment_day' => $paymentDay,
            'date' => $date, 'provided_at' => $date,
            'deadline' => Carbon::parse($date)->addMonthsNoOverflow($months)->toDateString(),
        ]);
        $contract->saveQuietly();

        $service = app(ContractService::class);
        if ($type === 'classic') {
            $service->createClassicPayment($contract, $date);
        } else {
            $build = new \ReflectionMethod($service, 'createAnnuityPayment');
            $build->setAccessible(true);
            $build->invoke($service, $contract, $date, 1, $months);
        }

        $rows = Payment::where('contract_id', $contract->id)->where('type', 'regular')
            ->where(fn ($q) => $q->whereNull('is_broken_period')->orWhere('is_broken_period', false))
            ->orderBy('id')->get()->values();

        $numbers = [];
        foreach ($rows as $i => $row) {
            if ((float) $row->kasko_amount > 0) {
                $this->assertEqualsWithDelta(150000, (float) $row->kasko_amount, 0.01);
                $numbers[] = $i + 1;
            }
        }

        return $numbers;
    }

    public function test_anniversary_rows_from_calendar_dates(): void
    {
        $dates = [];
        for ($i = 1; $i <= 36; $i++) {
            $dates[] = Carbon::parse('2026-01-31')->addMonthsNoOverflow($i)->toDateString();
        }

        $this->assertSame([11, 23], KaskoSchedule::anniversaryRows($dates, '2026-01-31'));          // keys: rows 12, 24
        $this->assertSame([11], KaskoSchedule::anniversaryRows(array_slice($dates, 0, 24), '2026-01-31'));
        $this->assertSame([], KaskoSchedule::anniversaryRows(array_slice($dates, 0, 12), '2026-01-31'));
    }

    public function test_default_schedule_bills_each_following_year(): void
    {
        $this->assertSame([], $this->kaskoRows(12, '2026-01-15'));
        $this->assertSame([12], $this->kaskoRows(24, '2026-01-15'));
        $this->assertSame([12, 24], $this->kaskoRows(36, '2026-01-15'));
    }

    public function test_working_day_shifts_do_not_move_or_duplicate_it(): void
    {
        // 12-31 falls on a holiday and moves into January; 2028-04-30 moves into May.
        $this->assertSame([], $this->kaskoRows(12, '2026-01-31'));
        $this->assertSame([12, 24], $this->kaskoRows(36, '2026-01-31'));
        $this->assertSame([12], $this->kaskoRows(24, '2026-05-30'));
    }

    public function test_payment_day_schedule_bills_it(): void
    {
        // Disbursed 06-18, paid on the 10th: installment 11 (due 2027-06-10) is the last before
        // the anniversary. After the short first period the 36 installments end 2029-07-10,
        // past the deadline (2029-06-18): that anniversary starts no year, so no third kasko
        // (C10-1; it used to be billed on installment 35).
        $this->assertSame([11, 23], $this->kaskoRows(36, '2026-06-18', 10));
        $this->assertSame([11], $this->kaskoRows(12 + 11, '2026-06-18', 10));
    }

    /** C10-1: QA's car loan, 24 months from 2026-08-10 paid on the 15th: last row 2028-08-15. */
    public function test_last_row_after_the_deadline_bills_no_extra_year(): void
    {
        // Installment 1 is 2026-09-15, so 11 is 2027-07-15; 23 (2028-07-17) is not billed.
        $this->assertSame([11], $this->kaskoRows(24, '2026-08-10', 15));
    }

    /** C10-1: renewals stop at contracts.deadline, whatever the last row's date. */
    public function test_anniversaries_count_to_the_deadline_not_the_last_row(): void
    {
        // A schedule rebuilt after a partial with is_recount, running to 2028-09-05.
        $dates = [];
        for ($i = 1; $i <= 24; $i++) {
            $dates[] = Carbon::parse('2026-09-05')->addMonthsNoOverflow($i)->toDateString();
        }

        $this->assertSame([10, 22], KaskoSchedule::anniversaryRows($dates, '2026-08-10'));                 // to the last row: 2 years
        $this->assertSame([10], KaskoSchedule::anniversaryRows($dates, '2026-08-10', '2028-08-10'));       // 24 months: 2027-08-05
        $this->assertSame([10, 22], KaskoSchedule::anniversaryRows($dates, '2026-08-10', '2029-08-10'));   // 36-month deadline: 2
        $this->assertSame([10], KaskoSchedule::anniversaryRows($dates, '2026-08-10', '2028-08-10 00:00:00'));
    }

    public function test_classic_schedule_bills_it(): void
    {
        $this->assertSame([12], $this->kaskoRows(24, '2026-01-15', null, 'classic'));
    }
}
