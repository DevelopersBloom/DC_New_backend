<?php

namespace Tests\Feature;

use App\Models\AccountingPeriod;
use App\Models\Deal;
use App\Models\Order;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\LoanApplicationWorld;
use Tests\TestCase;

/**
 * Expense / top-up dates and Deals page edits keep the deal and its order on the same
 * date, and order numbers in date order within their series (IN, OUT, T-IN, T-OUT):
 * an order dated earlier goes in after the last order of its date and later numbers
 * move up. A payment deal's own row is edited alone and its order follows it. Runs in a rolled-back
 * transaction.
 */
class DealDateOrderSyncTest extends TestCase
{
    use DatabaseTransactions, LoanApplicationWorld;

    private array $h;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLoanApplicationWorld();
        $this->h = $this->authHeaders($this->userWith(['create_expense', 'add_funds', 'update_deals']));

        // Start every series from a known counter with no numbered orders in it.
        DB::table('orders')->whereNotNull('num_series')->update(['num_series' => null, 'num_seq' => null]);
        foreach (['IN' => 121, 'OUT' => 28, 'T-IN' => 412, 'T-OUT' => 443] as $series => $last) {
            DB::table('document_sequences')->updateOrInsert(['series' => $series], ['last_value' => $last, 'pad_length' => 5]);
        }
    }

    private function day(int $daysAgo): string
    {
        return Carbon::today()->subDays($daysAgo)->toDateString();
    }

    private function expense(string $date, bool $cash = true, int $amount = 1000): Order
    {
        $response = $this->postJson('/api/make-expense', [
            'name' => 'test', 'amount' => $amount, 'receiver' => 'Ֆլեշ ՍՊԸ', 'cash' => $cash,
            'purpose' => 'Բենզինի վճար', 'date' => $date,
        ], $this->h);
        $response->assertOk();

        return Order::findOrFail($response->json('order_id'));
    }

    private function dealOf(Order $order): Deal
    {
        return Deal::where('order_id', $order->id)->firstOrFail();
    }

    private function editDeal(Deal $deal, array $changes)
    {
        return $this->putJson('/api/admin/update-deals', [
            'deals' => [array_merge([
                'id' => $deal->id, 'amount' => (float) $deal->amount, 'cash' => (bool) $deal->cash,
                'date' => substr((string) $deal->date, 0, 10),
            ], $changes)],
        ], $this->h);
    }

    private function nums(array $orders): array
    {
        return array_map(fn (Order $o) => $o->fresh()->num, $orders);
    }

    private function docText(int $orderId): string
    {
        $response = $this->get('/api/download-order/' . $orderId, $this->h);
        $response->assertOk();
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()) === true);
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        return preg_replace('/\s+/u', ' ', strip_tags(str_replace('</w:p>', ' </w:p>', $xml)));
    }

    public function test_backdated_expense_has_the_same_date_on_deal_and_order_and_slots_into_the_numbering(): void
    {
        $today = $this->expense($this->day(0));
        $this->assertSame('OUT-00029', $today->num);

        $earlier = $this->expense($this->day(3));

        $this->assertSame($this->day(3), substr((string) $earlier->date, 0, 10));
        $this->assertSame($this->day(3), substr((string) $this->dealOf($earlier)->date, 0, 10));
        // The earlier expense takes today's number; today's moves up one.
        $this->assertSame(['OUT-00029', 'OUT-00030'], $this->nums([$earlier, $today]));
        $this->assertSame(30, (int) DB::table('document_sequences')->where('series', 'OUT')->value('last_value'));
    }

    public function test_expense_without_date_is_dated_today(): void
    {
        $response = $this->postJson('/api/make-expense', [
            'name' => 'test', 'amount' => 500, 'receiver' => 'Ֆլեշ ՍՊԸ', 'cash' => true, 'purpose' => 'x',
        ], $this->h)->assertOk();

        $order = Order::findOrFail($response->json('order_id'));
        $this->assertSame($this->day(0), substr((string) $order->date, 0, 10));
        $this->assertSame($this->day(0), substr((string) $this->dealOf($order)->date, 0, 10));
    }

    public function test_future_or_closed_period_dates_are_refused_for_expense_and_top_up(): void
    {
        $tomorrow = Carbon::tomorrow()->toDateString();
        $ordersBefore = Order::count();

        $this->postJson('/api/make-expense', ['name' => 't', 'amount' => 1, 'receiver' => 'r', 'cash' => true, 'purpose' => 'x', 'date' => $tomorrow], $this->h)
            ->assertStatus(422)->assertJson(['error_code' => 'FUTURE_DATE']);
        $this->postJson('/api/add-cash-box', ['name' => 't', 'amount' => 1, 'receiver' => 'r', 'cash' => false, 'from_unknown_user' => false, 'date' => $tomorrow], $this->h)
            ->assertStatus(422)->assertJson(['error_code' => 'FUTURE_DATE']);

        $closed = Carbon::today()->subMonthsNoOverflow(2);
        AccountingPeriod::create(['year' => $closed->year, 'month' => $closed->month, 'closed_at' => now()]);
        $this->postJson('/api/make-expense', ['name' => 't', 'amount' => 1, 'receiver' => 'r', 'cash' => true, 'purpose' => 'x', 'date' => $closed->toDateString()], $this->h)
            ->assertStatus(422)->assertJson(['error_code' => 'PERIOD_CLOSED']);

        $this->assertSame($ordersBefore, Order::count());
    }

    public function test_backdated_cash_to_bank_top_up_dates_both_orders_and_deals(): void
    {
        $date = $this->day(2);
        $response = $this->postJson('/api/add-cash-box', [
            'name' => 't', 'amount' => '150,000', 'receiver' => 'Արամ Պետրոսյան', 'cash' => false,
            'from_unknown_user' => false, 'date' => $date,
        ], $this->h)->assertOk();

        foreach ([$response->json('order_id') => 'T-IN-00413', $response->json('order_id_out') => 'OUT-00029'] as $id => $num) {
            $order = Order::findOrFail($id);
            $this->assertSame($date, substr((string) $order->date, 0, 10));
            $this->assertSame($date, substr((string) $this->dealOf($order)->date, 0, 10));
            $this->assertSame($num, $order->num);
        }
    }

    public function test_editing_an_expense_date_moves_its_order_and_renumbers_the_series(): void
    {
        $a = $this->expense($this->day(5));
        $b = $this->expense($this->day(3));
        $c = $this->expense($this->day(0));
        $this->assertSame(['OUT-00029', 'OUT-00030', 'OUT-00031'], $this->nums([$a, $b, $c]));

        // Today's expense was really paid four days ago: between a (5) and b (3).
        $this->editDeal($this->dealOf($c), ['date' => $this->day(4)])->assertOk()
            ->assertJson(['synced_deal_ids' => [$this->dealOf($c)->id]]);

        $this->assertSame($this->day(4), substr((string) $c->fresh()->date, 0, 10));
        $this->assertSame($this->day(4), substr((string) $this->dealOf($c)->date, 0, 10));
        $this->assertSame(['OUT-00029', 'OUT-00030', 'OUT-00031'], $this->nums([$a, $c, $b]));
        $this->assertSame(31, (int) DB::table('document_sequences')->where('series', 'OUT')->value('last_value'));

        // The downloaded order shows the new date and number.
        $d = Carbon::parse($this->day(4));
        $text = $this->docText($c->id);
        $this->assertStringContainsString('OUT-00030', $text);
        $this->assertStringContainsString($d->format('d') . ' ', $text);
        $this->assertStringContainsString($d->format('Y'), $text);
    }

    public function test_editing_amount_only_keeps_number_and_date(): void
    {
        $a = $this->expense($this->day(2));
        $b = $this->expense($this->day(0));

        $this->editDeal($this->dealOf($a), ['amount' => 2500])->assertOk();

        $this->assertEquals(2500, (float) $a->fresh()->amount);
        $this->assertSame(['OUT-00029', 'OUT-00030'], $this->nums([$a, $b]));
        $this->assertNull($this->dealOf($a)->fresh()->principal_amount, 'an expense must not get a principal split');
    }

    public function test_switching_cash_to_bank_moves_the_order_into_the_bank_series_at_its_date(): void
    {
        $a = $this->expense($this->day(4));
        $b = $this->expense($this->day(1));
        $t1 = $this->expense($this->day(6), false);
        $t2 = $this->expense($this->day(0), false);
        $this->assertSame(['OUT-00029', 'OUT-00030', 'T-OUT-00444', 'T-OUT-00445'], $this->nums([$a, $b, $t1, $t2]));

        $this->editDeal($this->dealOf($a), ['cash' => false])->assertOk();

        $a->refresh();
        $this->assertFalse((bool) $a->cash);
        $this->assertSame(['T-OUT-00444', 'T-OUT-00445', 'T-OUT-00446'], $this->nums([$t1, $a, $t2]));
        $this->assertSame('OUT-00029', $b->fresh()->num, 'the cash series closes the gap');
        $this->assertSame(29, (int) DB::table('document_sequences')->where('series', 'OUT')->value('last_value'));
        $this->assertSame(446, (int) DB::table('document_sequences')->where('series', 'T-OUT')->value('last_value'));
    }

    public function test_deal_edit_to_a_future_date_is_refused_and_changes_nothing(): void
    {
        $a = $this->expense($this->day(1));

        $this->editDeal($this->dealOf($a), ['date' => Carbon::tomorrow()->toDateString()])
            ->assertStatus(422)->assertJson(['error_code' => 'FUTURE_DATE']);

        $this->assertSame($this->day(1), substr((string) $this->dealOf($a)->fresh()->date, 0, 10));
        $this->assertSame($this->day(1), substr((string) $a->fresh()->date, 0, 10));
    }

    private function paymentDeal(float $dealAmount, float $orderAmount, bool $cash = true, string $filter = 'payment'): array
    {
        $series = $cash ? 'IN' : 'T-IN';
        $seq = $cash ? 122 : 413;
        DB::table('document_sequences')->where('series', $series)->update(['last_value' => $seq]);
        $order = Order::create([
            'type' => 'in', 'title' => 't', 'pawnshop_id' => 1, 'amount' => $orderAmount, 'date' => $this->day(3),
            'purpose' => 'Հերթական վճարում', 'cash' => $cash, 'order' => $cash ? '900' : 'Ա900',
            'num' => $series . '-00' . $seq, 'num_series' => $series, 'num_seq' => $seq,
        ]);
        $deal = Deal::create([
            'type' => 'in', 'amount' => $dealAmount, 'interest_amount' => 1000, 'cash' => $cash, 'date' => $this->day(3),
            'order_id' => $order->id, 'pawnshop_id' => 1, 'filter_type' => $filter, 'purpose' => 'Հերթական վճարում',
        ]);

        return [$deal, $order];
    }

    public function test_payment_deal_edit_moves_its_order_with_it(): void
    {
        [$deal, $order] = $this->paymentDeal(5000, 5000);

        // The amount is sent unchanged, as the Deals page does; only the date moves.
        $this->editDeal($deal, ['date' => $this->day(5), 'amount' => 5000])->assertOk()
            ->assertJson(['synced_deal_ids' => [], 'order_not_synced_deal_ids' => []]);

        $deal->refresh();
        $order->refresh();
        $this->assertSame($this->day(5), substr((string) $deal->date, 0, 10));
        $this->assertSame($this->day(5), substr((string) $order->date, 0, 10));
        $this->assertEquals(5000, (float) $order->amount);
        $this->assertSame(1000.0, (float) $deal->interest_amount, 'the payment split is unchanged');
    }

    /** DE-3: the money of a payment deal is posted elsewhere too, so it is read-only here. */
    public function test_payment_deal_amount_edit_is_refused_and_changes_nothing(): void
    {
        [$deal, $order] = $this->paymentDeal(5000, 5000);

        $this->editDeal($deal, ['date' => $this->day(5), 'amount' => 6200])->assertStatus(422)
            ->assertJson(['error_code' => 'PAYMENT_DEAL_AMOUNT_LOCKED', 'field' => 'amount']);

        $this->assertEquals(5000, (float) $deal->fresh()->amount);
        $this->assertEquals(5000, (float) $order->fresh()->amount);
        $this->assertNotSame($this->day(5), substr((string) $deal->fresh()->date, 0, 10));
    }

    public function test_payment_deal_cash_to_bank_is_refused(): void
    {
        [$deal, $order] = $this->paymentDeal(5000, 5000);
        $numBefore = $order->num;

        $this->editDeal($deal, ['cash' => false])->assertStatus(422)
            ->assertJson(['error_code' => 'PAYMENT_DEAL_AMOUNT_LOCKED', 'field' => 'cash']);

        $order->refresh();
        $this->assertTrue((bool) $order->cash);
        $this->assertSame($numBefore, $order->num);
        $this->assertTrue((bool) $deal->fresh()->cash);
    }

    public function test_full_payment_amount_edit_is_refused(): void
    {
        // A full payment order printed 1 dram under its deal (rounding / one-time fee refund).
        [$deal, $order] = $this->paymentDeal(63253, 63252, true, 'full_payment');

        $this->editDeal($deal, ['amount' => 63300])->assertStatus(422);

        $this->assertEquals(63253, (float) $deal->fresh()->amount);
        $this->assertEquals(63252, (float) $order->fresh()->amount);
    }

    public function test_an_order_shared_by_two_deals_is_left_alone_and_reported(): void
    {
        $a = $this->expense($this->day(2));
        $deal = $this->dealOf($a);
        Deal::create(['type' => 'cost_out', 'amount' => 1, 'cash' => true, 'date' => $this->day(2), 'order_id' => $a->id, 'pawnshop_id' => 1, 'filter_type' => 'expense']);

        $this->editDeal($deal, ['date' => $this->day(1), 'amount' => 777])->assertOk()
            ->assertJson(['order_not_synced_deal_ids' => [$deal->id]]);

        $this->assertSame($this->day(1), substr((string) $deal->fresh()->date, 0, 10));
        $this->assertSame($this->day(2), substr((string) $a->fresh()->date, 0, 10));
        $this->assertEquals(1000, (float) $a->fresh()->amount);
    }

    public function test_shared_order_is_not_reported_when_the_edit_does_not_touch_it(): void
    {
        $a = $this->expense($this->day(2));
        $deal = $this->dealOf($a);
        Deal::create(['type' => 'cost_out', 'amount' => 1, 'cash' => true, 'date' => $this->day(2), 'order_id' => $a->id, 'pawnshop_id' => 1, 'filter_type' => 'expense']);

        $this->editDeal($deal, [])->assertOk()->assertJson(['order_not_synced_deal_ids' => []]);
    }
}
