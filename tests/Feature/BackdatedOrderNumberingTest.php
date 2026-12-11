<?php

namespace Tests\Feature;

use App\Imports\ContractImportNew;
use App\Imports\PaymentImportNew;
use App\Models\Contract;
use App\Models\Order;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\LoanApplicationWorld;
use Tests\TestCase;

/**
 * Backdated payments and contract operations get an order number at their date's place
 * in the series (later numbers move up by one), so every series reads in date order.
 * Today's operations still take the next number; imports never renumber. Needs
 * reference data (runs on a copy of the app database). Rolled back.
 */
class BackdatedOrderNumberingTest extends TestCase
{
    use DatabaseTransactions, LoanApplicationWorld;

    private array $h;
    private int $firstOrderId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLoanApplicationWorld();
        $this->h = $this->authHeaders($this->userWith([
            'create_contract', 'pay_contract_amount', 'make_contract_payment', 'create_expense', 'add_funds',
        ]));

        DB::table('orders')->whereNotNull('num_series')->update(['num_series' => null, 'num_seq' => null]);
        foreach (['IN' => 121, 'OUT' => 28, 'T-IN' => 412, 'T-OUT' => 443] as $series => $last) {
            DB::table('document_sequences')->updateOrInsert(['series' => $series], ['last_value' => $last, 'pad_length' => 5]);
        }
        $this->firstOrderId = (int) Order::withTrashed()->max('id') + 1;
    }

    private function day(int $daysAgo): string
    {
        return Carbon::today()->subDays($daysAgo)->toDateString();
    }

    /** One order of today in every series, so a backdated order has something to go in front of. */
    private function todaysOrders(): array
    {
        $orders = [];
        foreach ([[true, 'Ֆլեշ ՍՊԸ'], [false, 'Արփինետ ՍՊԸ']] as [$cash, $receiver]) {
            $id = $this->postJson('/api/make-expense', [
                'name' => 't', 'amount' => 1000, 'receiver' => $receiver, 'cash' => $cash, 'purpose' => 'x',
            ], $this->h)->assertOk()->json('order_id');
            $orders[] = Order::findOrFail($id);
        }
        foreach ([[true, false], [false, true]] as [$cash, $unknown]) {
            $id = $this->postJson('/api/add-cash-box', [
                'name' => 't', 'amount' => 1000, 'receiver' => 'Արամ', 'cash' => $cash, 'from_unknown_user' => $unknown,
            ], $this->h)->assertOk()->json('order_id');
            $orders[] = Order::findOrFail($id);
        }

        return $orders; // OUT, T-OUT, IN, T-IN — all dated today
    }

    /** Every series: numbers run without gaps up to the counter and dates never go back. */
    private function assertSeriesInDateOrder(): void
    {
        foreach (['IN', 'OUT', 'T-IN', 'T-OUT'] as $series) {
            $rows = Order::withTrashed()->where('num_series', $series)->orderBy('num_seq')->get(['num', 'num_seq', 'date']);
            if ($rows->isEmpty()) {
                continue;
            }
            $last = (int) DB::table('document_sequences')->where('series', $series)->value('last_value');
            $this->assertSame(range($last - $rows->count() + 1, $last), $rows->pluck('num_seq')->map(fn ($v) => (int) $v)->all(), "$series has gaps");

            $dates = $rows->map(fn ($o) => substr((string) $o->date, 0, 10))->all();
            $sorted = $dates;
            sort($sorted);
            $this->assertSame($sorted, $dates, "$series is not in date order: " . $rows->map(fn ($o) => $o->num . '@' . substr((string) $o->date, 0, 10))->implode(', '));

            foreach ($rows as $row) {
                $this->assertSame($series . '-' . str_pad((string) $row->num_seq, 5, '0', STR_PAD_LEFT), $row->num);
            }
        }
    }

    private function openBackdatedContract(int $daysAgo): Contract
    {
        $res = $this->postJson('/api/contracts', [
            'type' => 'individual', 'name' => 'Test', 'surname' => 'Backdate', 'phone' => '+37411000000',
            'gender' => 'MALE', 'document_type' => 'ID_CARD', 'passport_series' => 'AN' . random_int(1000000, 9999999),
            'passport_validity' => '2030-01-01', 'passport_issued' => '2020-01-01 police', 'date_of_birth' => '1990-01-01',
            'residency_status' => 'resident', 'estimated_amount' => 160000, 'provided_amount' => 120000, 'deadline' => 3,
            'interest_rate' => 0.15, 'penalty' => 0.1, 'lump_rate' => 2.5, 'payment_type' => 'amortized',
            'category_id' => $this->category->id,
            'items' => [['category_id' => $this->category->id, 'subcategory' => 'Ring', 'weight' => 10, 'clear_weight' => 9, 'hallmark' => '585']],
        ], $this->h);
        $res->assertCreated();
        $contract = Contract::findOrFail($res->json('contract_id'));
        $this->postJson('/api/contracts/pay-amount', [
            'contract_id' => $contract->id, 'contract_created_date' => $this->day($daysAgo),
        ], $this->h)->assertOk();

        return $contract;
    }

    public function test_backdated_contract_and_payment_orders_go_in_before_todays_orders(): void
    {
        $today = $this->todaysOrders();
        $todayNums = array_map(fn (Order $o) => $o->num, $today);
        $this->assertSame(['OUT-00029', 'T-OUT-00444', 'IN-00122', 'T-IN-00413'], $todayNums);

        $contract = $this->openBackdatedContract(10);
        $contractOrders = Order::where('contract_id', $contract->id)->get();
        $this->assertNotEmpty($contractOrders);
        foreach ($contractOrders as $order) {
            $this->assertSame($this->day(10), substr((string) $order->date, 0, 10));
        }

        $this->postJson('/api/contracts/make-payment', [
            'contract_id' => $contract->id, 'amount' => 1000, 'cash' => false, 'posting_date' => $this->day(2),
        ], $this->h + ['Idempotency-Key' => (string) Str::uuid()])->assertOk();
        $paymentOrder = Order::where('contract_id', $contract->id)->whereDate('date', $this->day(2))->where('type', 'in')->firstOrFail();

        // Every backdated order sits before today's order of its series; today's moved up.
        foreach ($contractOrders->push($paymentOrder) as $order) {
            $order->refresh();
            $todays = collect($today)->first(fn (Order $t) => $t->fresh()->num_series === $order->num_series);
            if ($todays) {
                $this->assertLessThan($todays->fresh()->num_seq, $order->num_seq, "{$order->num} should come before today's {$todays->fresh()->num}");
            }
        }
        $this->assertNotSame($todayNums, array_map(fn (Order $o) => $o->fresh()->num, $today));
        $this->assertSeriesInDateOrder();
    }

    public function test_payment_dated_today_takes_the_next_number(): void
    {
        $contract = $this->openBackdatedContract(10);
        $this->todaysOrders();
        $tInBefore = (int) DB::table('document_sequences')->where('series', 'T-IN')->value('last_value');

        $this->postJson('/api/contracts/make-payment', [
            'contract_id' => $contract->id, 'amount' => 1000, 'cash' => false, 'posting_date' => $this->day(0),
        ], $this->h + ['Idempotency-Key' => (string) Str::uuid()])->assertOk();

        $order = Order::where('contract_id', $contract->id)->whereDate('date', $this->day(0))->where('type', 'in')->latest('id')->firstOrFail();
        $this->assertSame($tInBefore + 1, (int) $order->num_seq);
        $this->assertSeriesInDateOrder();
    }

    public function test_imports_never_renumber_issued_orders(): void
    {
        foreach ([ContractImportNew::class, PaymentImportNew::class] as $class) {
            $import = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
            $method = new \ReflectionMethod($import, 'ordersNumberedByDate');
            $method->setAccessible(true);
            $this->assertFalse($method->invoke($import), "$class must take the next number");
        }
    }
}
