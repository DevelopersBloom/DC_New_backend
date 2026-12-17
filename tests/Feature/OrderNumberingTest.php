<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Order;
use App\Models\User;
use App\Services\DocumentNumberService;
use App\Traits\ContractTrait;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Separate order numbering per prefix (document_sequences). Runs inside a
 * rolled-back transaction on the dev database; the counters are set to the
 * agreed start points (next: IN-00122, OUT-00029, T-IN-00413, T-OUT-00444).
 */
class OrderNumberingTest extends TestCase
{
    use DatabaseTransactions;

    private DocumentNumberService $numbers;

    protected function setUp(): void
    {
        parent::setUp();

        // Start from a clean slate inside the rolled-back transaction: orders already
        // numbered from a counter on this database would hold the numbers asserted below.
        DB::table('orders')->whereNotNull('num_series')->update(['num_series' => null, 'num_seq' => null]);

        foreach (['IN' => 121, 'OUT' => 28, 'T-IN' => 412, 'T-OUT' => 443] as $series => $last) {
            DB::table('document_sequences')->updateOrInsert(
                ['series' => $series],
                ['last_value' => $last, 'pad_length' => 5]
            );
        }

        $this->numbers = app(DocumentNumberService::class);
        $this->actingAs(User::where('pawnshop_id', 1)->firstOrFail());
    }

    private function order(string $type, bool $cash): Order
    {
        return $this->numbers->createOrder([
            'type'        => $type,
            'title'       => 'Օրդեր',
            'pawnshop_id' => 1,
            'amount'      => 100,
            'date'        => now()->format('Y-m-d'),
            'cash'        => $cash,
        ]);
    }

    public function test_each_prefix_starts_at_its_own_point_and_counts_separately(): void
    {
        $this->assertSame('T-OUT-00444', $this->order('cost_out', false)->num);
        $this->assertSame('T-IN-00413', $this->order('in', false)->num);
        $this->assertSame('IN-00122', $this->order('in', true)->num);
        $this->assertSame('OUT-00029', $this->order('out', true)->num);

        $this->assertSame('T-OUT-00445', $this->order('out', false)->num);
        $this->assertSame('IN-00123', $this->order('in', true)->num);
        $this->assertSame('OUT-00030', $this->order('cost_out', true)->num);
        $this->assertSame('T-IN-00414', $this->order('in', false)->num);

        $order = Order::where('num', 'T-OUT-00445')->whereNotNull('num_series')->firstOrFail();
        $this->assertSame('T-OUT', $order->num_series);
        $this->assertSame(445, (int) $order->num_seq);
    }

    public function test_a_failed_save_does_not_use_up_a_number(): void
    {
        try {
            DB::transaction(function () {
                $this->order('in', true);
                throw new RuntimeException('caller fails after creating the order');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame('IN-00122', $this->order('in', true)->num);
    }

    public function test_database_refuses_a_duplicate_number(): void
    {
        $this->order('in', false);

        $this->expectException(QueryException::class);
        Order::create([
            'type' => 'in', 'cash' => false, 'pawnshop_id' => 1, 'amount' => 1,
            'num' => 'T-IN-00413', 'num_series' => 'T-IN', 'num_seq' => 413,
        ]);
    }

    public function test_missing_series_is_an_error_not_a_restart(): void
    {
        DB::table('document_sequences')->where('series', 'OUT')->delete();

        $this->expectException(RuntimeException::class);
        $this->order('out', true);
    }

    public function test_contract_opening_numbers_only_the_orders_it_creates(): void
    {
        // C16-3: its own contract, so the test passes on an empty, freshly migrated database.
        $client = \App\Models\Client::create(['type' => 'individual', 'name' => 'Order', 'surname' => 'Numbering']);
        $contract = Contract::create([
            'client_id'        => $client->id,
            'estimated_amount' => 150000,
            'provided_amount'  => 100000,
            'interest_rate'    => 0.15,
            'penalty'          => 0.1,
            'lump_rate'        => 0,
            'payment_type'     => 'amortized',
            'deadline'         => now()->addMonths(3)->toDateString(),
            'date'             => now()->toDateString(),
            'pawnshop_id'      => 1,
            'status'           => 'initial',
        ]);
        $opener = new class {
            use ContractTrait;

            public function open($contract, bool $cash): int
            {
                return (int) $this->createOrderAndHistory($contract, $contract->client_id, 'Test Client', $cash, null, null, 1, now()->format('Y-m-d'), true);
            }
        };

        // No one-time fee: only the disbursement order, nothing for opening or the fee.
        $contract->lump_rate = 0;
        $contract->provided_amount = 100000;
        $opener->open($contract, false);
        $this->assertSame(['T-OUT-00444'], $this->newNums());

        // With a fee: T-IN for the fee, then T-OUT for the disbursement.
        $contract->lump_rate = 2;
        $opener->open($contract, false);
        $this->assertSame(['T-OUT-00444', 'T-IN-00413', 'T-OUT-00445'], $this->newNums());

        // Cash contract uses the cash sequences.
        $opener->open($contract, true);
        $this->assertSame(['T-OUT-00444', 'T-IN-00413', 'T-OUT-00445', 'IN-00122', 'OUT-00029'], $this->newNums());
    }

    /** @return string[] numbers issued from a counter in this test, oldest first */
    private function newNums(): array
    {
        return Order::whereNotNull('num_series')->orderBy('id')->pluck('num')->all();
    }
}
