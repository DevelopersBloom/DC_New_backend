<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Deal;
use App\Models\DocumentJournal;
use App\Models\LoanNdm;
use App\Models\Order;
use App\Models\Pawnshop;
use App\Models\Transaction;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\LoanApplicationWorld;
use Tests\TestCase;

/**
 * NDM attraction and repayment cash movements get a numbered order (Մուտքի / Ելքի
 * օրդեր) dated on the operation day, so the cashier can download it. Earlier NDM
 * deals get theirs from ndm:backfill-orders. Runs in a rolled-back transaction.
 */
class LoanNdmOrderTest extends TestCase
{
    use DatabaseTransactions, LoanApplicationWorld;

    private array $h;
    private LoanNdm $loan;
    private DocumentJournal $baseJournal;
    private Client $lender;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLoanApplicationWorld();
        $this->h = $this->authHeaders($this->userWith(['attach_loan_ndm', 'repay_loan_interest', 'view_loan_attraction', 'update_loan_attraction', 'delete_document_journal', 'restore_document_journal']));

        DB::table('orders')->whereNotNull('num_series')->update(['num_series' => null, 'num_seq' => null]);
        foreach (['IN' => 121, 'OUT' => 28, 'T-IN' => 412, 'T-OUT' => 443] as $series => $last) {
            DB::table('document_sequences')->updateOrInsert(['series' => $series], ['last_value' => $last, 'pad_length' => 5]);
        }

        $this->lender = Client::create([
            'type' => 'legal', 'company_name' => 'Լենդեր ՍՊԸ', 'name' => 'Lender', 'surname' => 'Co',
            'phone' => '+37411000001', 'has_contract' => false,
        ]);
        $loanId = DB::table('loan_ndm')->insertGetId([
            'contract_number' => 'DM-TEST-0001', 'name' => 'NDM test', 'client_id' => $this->lender->id,
            'amount' => 1000000, 'income' => 0, 'contract_date' => '2026-11-01', 'disbursement_date' => '2026-11-01',
            'pawnshop_id' => 1, 'interest_rate' => 12, 'interest_amount' => 0, 'currency_id' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->loan = LoanNdm::findOrFail($loanId);
        $this->baseJournal = DocumentJournal::create([
            'date' => '2026-11-01', 'document_type' => 'Ներգրավված Դրամական Միջոցներ', 'currency_id' => 1,
            'amount_amd' => 1000000, 'journalable_type' => LoanNdm::class, 'journalable_id' => $loanId,
        ]);
    }

    private function snapshotOldNdmDeals(): array
    {
        return Deal::where('filter_type', Deal::NDM_DEAL)->orderBy('id')
            ->get(['id', 'order_id', 'amount', 'date', 'cashbox', 'bank_cashbox'])->toArray();
    }

    private function docText(int $orderId): string
    {
        $response = $this->get('/api/download-order/' . $orderId, $this->h);
        $response->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        return preg_replace('/\s+/u', ' ', strip_tags(str_replace('</w:p>', ' </w:p>', $xml)));
    }

    /** An attraction of $amount on $date (NDM attach/repay are bank only since 2026-12-15, NDM4). */
    private function attract(string $date, float $amount, array $over = []): void
    {
        $this->postJson('/api/admin/loan-ndm/attach', [
            'document_journal_id' => $this->baseJournal->id, 'date' => $date,
            'amount' => $amount, 'cash' => false, 'account_id' => 23,
        ] + $over, $this->h + ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    }

    public function test_attraction_gets_a_numbered_bank_in_order_even_when_cash_is_sent(): void
    {
        $before = $this->snapshotOldNdmDeals();

        // NDM4: a 'cash' choice is ignored; the posting rules book attractions to the bank.
        $this->attract('2026-11-20', 500000, ['cash' => true]);
        $this->attract('2026-11-21', 250000.5);

        $first = Order::where('num', 'T-IN-00413')->whereNotNull('num_series')->firstOrFail();
        $second = Order::where('num', 'T-IN-00414')->whereNotNull('num_series')->firstOrFail();
        $this->assertFalse(Order::where('num', 'IN-00122')->whereNotNull('num_series')->exists());

        foreach ([[$first, '2026-11-20', 500000], [$second, '2026-11-21', 250000.5]] as [$order, $date, $amount]) {
            $this->assertSame('in', $order->type);
            $this->assertSame($date, (string) $order->date);
            $this->assertEquals($amount, (float) $order->amount);
            $this->assertSame(DocumentJournal::LOAN_ATTRACTION, $order->purpose);
            $this->assertSame($this->lender->id, (int) $order->client_id);
            $this->assertSame('Լենդեր ՍՊԸ', $order->receiver);
            $this->assertFalse((bool) $order->cash);
            $deal = Deal::where('order_id', $order->id)->firstOrFail();
            $this->assertFalse((bool) $deal->cash);
            $this->assertEquals($amount, (float) $deal->amount);
            $this->assertSame($date, substr((string) $deal->date, 0, 10));
        }

        $text = $this->docText($first->id);
        $this->assertStringContainsString('T-IN-00413', $text);
        $this->assertStringContainsString('20 ', $text);
        $this->assertStringContainsString('2026', $text);
        $this->assertStringContainsString('500.000', $text);
        $this->assertStringContainsString('Լենդեր ՍՊԸ', $text);
        $this->assertStringContainsString('DM-TEST-0001', $text);
        $this->assertStringContainsString(DocumentJournal::LOAN_ATTRACTION, $text);
        $this->assertStringNotContainsString('${', $text);

        $this->assertStringContainsString('T-IN-00414', $this->docText($second->id));

        $this->assertSame($before, array_slice($this->snapshotOldNdmDeals(), 0, count($before)));
    }

    public function test_repayment_gets_one_bank_out_order_per_money_movement(): void
    {
        // NDM6: principal can only be repaid once it was received.
        $this->attract('2026-11-20', 500000);
        $before = $this->snapshotOldNdmDeals();
        $taxOrders = Order::where('purpose', 'Հարկի գանձում տոկոսի մարումից')->count();

        $this->postJson('/api/admin/loan-ndm/repay', [
            'document_journal_id' => $this->baseJournal->id, 'operation_date' => '2026-12-01',
            'interest_amount' => 10000, 'principal_amount' => 200000, 'tax_from_interest' => 1000,
            'cash' => true, 'account_id' => 23,
        ], $this->h + ['Idempotency-Key' => (string) Str::uuid()])->assertOk();

        $expected = [
            'T-OUT-00444' => ['out', 10000, 'Տոկոսի մարում'],
            'T-OUT-00445' => ['cost_out', 200000, 'Վարկի մարում'],
        ];
        foreach ($expected as $num => [$type, $amount, $purpose]) {
            $order = Order::where('num', $num)->whereNotNull('num_series')->firstOrFail();
            $this->assertSame($type, $order->type);
            $this->assertSame('2026-12-01', (string) $order->date);
            $this->assertEquals($amount, (float) $order->amount);
            $this->assertSame($purpose, $order->purpose);
            $this->assertSame($this->lender->id, (int) $order->client_id);
            $this->assertFalse((bool) $order->cash, 'NDM4: repayments are by bank');
            $this->assertSame($order->id, (int) Deal::where('order_id', $order->id)->value('order_id'));

            $text = $this->docText($order->id);
            $this->assertStringContainsString($num, $text);
            $this->assertStringContainsString('01 ', $text);
            $this->assertStringContainsString('Լենդեր ՍՊԸ', $text);
            $this->assertStringContainsString('DM-TEST-0001', $text);
            $this->assertStringContainsString($purpose, $text);
            $this->assertStringContainsString(number_format($amount, 0, '', '.'), $text);
            $this->assertStringNotContainsString('${', $text);
        }
        // NDM5: the withheld tax moves no money: no order (and no deal) for it.
        $this->assertSame($taxOrders, Order::where('purpose', 'Հարկի գանձում տոկոսի մարումից')->count());

        $this->postJson('/api/admin/loan-ndm/repay', [
            'document_journal_id' => $this->baseJournal->id, 'operation_date' => '2026-12-02',
            'principal_amount' => 5000, 'cash' => false, 'account_id' => 23,
        ], $this->h + ['Idempotency-Key' => (string) Str::uuid()])->assertOk();
        $this->assertSame('cost_out', Order::where('num', 'T-OUT-00446')->whereNotNull('num_series')->value('type'));

        $this->assertSame($before, array_slice($this->snapshotOldNdmDeals(), 0, count($before)));
    }

    public function test_editing_an_attraction_syncs_journal_posting_deal_bank_box_and_order(): void
    {
        $this->attract('2026-11-20', 500000, ['cash' => true, 'comment' => 'first']);

        $order = Order::where('num', 'T-IN-00413')->whereNotNull('num_series')->firstOrFail();
        $deal = Deal::where('order_id', $order->id)->firstOrFail();
        $row = DocumentJournal::where('deal_id', $deal->id)->firstOrFail();
        $accounts = $row->only(['debit_account_id', 'credit_account_id', 'debit_partner_id', 'credit_partner_id']);
        $txCount = fn () => Transaction::where('document_type', Transaction::LOAN_ATTRACTION)
            ->where('transactionable_type', DocumentJournal::class)
            ->where('transactionable_id', $this->baseJournal->id)->count();
        $this->assertSame(1, $txCount());

        // The edit form opens as bank: the 'cash' sent on attach was not kept (NDM4).
        $this->getJson('/api/admin/loan-ndm/attraction/' . $row->id, $this->h)
            ->assertOk()->assertJsonPath('data.cash', false);

        $before = Pawnshop::find(1)->only(['cashbox', 'bank_cashbox']);

        $this->putJson('/api/admin/loan-ndm/attraction', [
            'document_journal_id' => $row->id, 'date' => '2026-11-22',
            'amount' => 600000, 'cash' => true, 'account_id' => 999, 'comment' => 'edited',
        ], $this->h)->assertOk();

        $row->refresh(); $deal->refresh(); $order->refresh();
        $this->assertSame('2026-11-22', $row->date->toDateString());
        $this->assertEquals(600000, (float) $row->amount_amd);
        $this->assertSame($accounts, $row->only(array_keys($accounts)));
        $this->assertSame(1, $txCount());
        $tx = Transaction::where('document_type', Transaction::LOAN_ATTRACTION)
            ->where('transactionable_id', $this->baseJournal->id)->firstOrFail();
        $this->assertEquals(600000, (float) $tx->amount_amd);
        $this->assertSame('2026-11-22', substr((string) $tx->date, 0, 10));
        $this->assertSame('edited', $tx->comment);
        $this->assertEquals(600000, (float) $deal->amount);
        $this->assertSame('2026-11-22', substr((string) $deal->date, 0, 10));
        $this->assertFalse((bool) $deal->cash, 'an edit sent as cash stays bank (NDM4)');
        $this->assertSame('T-IN-00413', $order->num);
        $this->assertSame('T-IN', $order->num_series);
        $this->assertSame(413, (int) $order->num_seq, 'a date move onto the same slot keeps num_seq');
        $this->assertFalse((bool) $order->cash);
        $this->assertEquals(600000, (float) $order->amount);
        $this->assertSame('2026-11-22', (string) $order->date);
        $after = Pawnshop::find(1)->only(['cashbox', 'bank_cashbox']);
        $this->assertEquals((float) $before['bank_cashbox'] + 100000, (float) $after['bank_cashbox']);
        $this->assertEquals((float) $before['cashbox'], (float) $after['cashbox']);

        // The base journal itself is not an attraction and cannot be edited as one.
        $this->putJson('/api/admin/loan-ndm/attraction', [
            'document_journal_id' => $this->baseJournal->id, 'date' => '2026-11-22',
            'amount' => 1, 'cash' => true,
        ], $this->h)->assertStatus(500);
        $this->assertEquals(1000000, (float) $this->baseJournal->fresh()->amount_amd);
    }

    public function test_deleting_an_attraction_takes_the_money_back_and_drops_the_order_restore_undoes_it(): void
    {
        $start = Pawnshop::find(1)->only(['cashbox', 'bank_cashbox']);

        $this->attract('2026-11-20', 500000, ['cash' => true]);
        $this->attract('2026-11-21', 70000);

        $firstOrder = Order::where('num', 'T-IN-00413')->whereNotNull('num_series')->firstOrFail();
        $secondOrder = Order::where('num', 'T-IN-00414')->whereNotNull('num_series')->firstOrFail();
        $firstDeal = Deal::where('order_id', $firstOrder->id)->firstOrFail();
        $secondDeal = Deal::where('order_id', $secondOrder->id)->firstOrFail();
        $firstRow = DocumentJournal::where('deal_id', $firstDeal->id)->firstOrFail();
        $secondRow = DocumentJournal::where('deal_id', $secondDeal->id)->firstOrFail();

        $box = fn () => array_map('floatval', Pawnshop::find(1)->only(['cashbox', 'bank_cashbox']));
        $this->assertEquals([(float) $start['cashbox'], (float) $start['bank_cashbox'] + 570000], array_values($box()));

        $this->deleteJson('/api/admin/journal/' . $secondRow->id, [], $this->h)->assertOk();
        $this->assertSoftDeleted('orders', ['id' => $secondOrder->id]);
        $this->assertSoftDeleted('deals', ['id' => $secondDeal->id]);
        $this->assertNotSoftDeleted('orders', ['id' => $firstOrder->id]);
        $this->assertEquals([(float) $start['cashbox'], (float) $start['bank_cashbox'] + 500000], array_values($box()));

        $this->deleteJson('/api/admin/journal/' . $firstRow->id, [], $this->h)->assertOk();
        $this->assertSoftDeleted('orders', ['id' => $firstOrder->id]);
        $this->assertEquals([(float) $start['cashbox'], (float) $start['bank_cashbox']], array_values($box()));

        $this->postJson('/api/admin/documents-journal/' . $firstRow->id . '/restore', [], $this->h)->assertOk();
        $this->assertNotSoftDeleted('orders', ['id' => $firstOrder->id]);
        $this->assertNotSoftDeleted('deals', ['id' => $firstDeal->id]);
        $this->assertEquals([(float) $start['cashbox'], (float) $start['bank_cashbox'] + 500000], array_values($box()));
        $this->assertSame('T-IN-00413', $firstOrder->fresh()->num);

        // Restoring twice must not add the money twice.
        $this->postJson('/api/admin/documents-journal/' . $firstRow->id . '/restore', [], $this->h);
        $this->assertEquals([(float) $start['cashbox'], (float) $start['bank_cashbox'] + 500000], array_values($box()));
    }

    public function test_deleting_a_repayment_row_puts_its_money_back_and_restore_takes_it_again(): void
    {
        $box = fn () => array_values(array_map('floatval', Pawnshop::find(1)->only(['cashbox', 'bank_cashbox'])));
        $this->attract('2026-11-20', 500000);
        [$cash0, $bank0] = $box();

        $this->postJson('/api/admin/loan-ndm/repay', [
            'document_journal_id' => $this->baseJournal->id, 'operation_date' => '2026-12-01',
            'interest_amount' => 10000, 'principal_amount' => 200000, 'tax_from_interest' => 1000,
            'cash' => true, 'account_id' => 23,
        ], $this->h + ['Idempotency-Key' => (string) Str::uuid()])->assertOk();
        $this->postJson('/api/admin/loan-ndm/repay', [
            'document_journal_id' => $this->baseJournal->id, 'operation_date' => '2026-12-02',
            'principal_amount' => 5000, 'cash' => false, 'account_id' => 23,
        ], $this->h + ['Idempotency-Key' => (string) Str::uuid()])->assertOk();
        // Bank only (NDM4); the 1,000 tax is withheld, not paid out (NDM5).
        $this->assertEquals([$cash0, $bank0 - 215000], $box());

        $rowFor = function (string $num) {
            $order = Order::where('num', $num)->whereNotNull('num_series')->firstOrFail();
            $deal = Deal::where('order_id', $order->id)->firstOrFail();

            return [$order, $deal, DocumentJournal::where('deal_id', $deal->id)->firstOrFail()];
        };
        [$interestOrder, $interestDeal, $interestRow] = $rowFor('T-OUT-00444');
        [$principalOrder] = $rowFor('T-OUT-00445');
        [$lastOrder, $lastDeal, $lastRow] = $rowFor('T-OUT-00446');

        $this->deleteJson('/api/admin/journal/' . $interestRow->id, [], $this->h)->assertOk();
        $this->assertSoftDeleted('orders', ['id' => $interestOrder->id]);
        $this->assertSoftDeleted('deals', ['id' => $interestDeal->id]);
        $this->assertNotSoftDeleted('orders', ['id' => $principalOrder->id]);
        $this->assertEquals([$cash0, $bank0 - 205000], $box());

        $this->deleteJson('/api/admin/journal/' . $lastRow->id, [], $this->h)->assertOk();
        $this->assertSoftDeleted('orders', ['id' => $lastOrder->id]);
        $this->assertEquals([$cash0, $bank0 - 200000], $box());

        $this->postJson('/api/admin/documents-journal/' . $interestRow->id . '/restore', [], $this->h)->assertOk();
        $this->assertNotSoftDeleted('orders', ['id' => $interestOrder->id]);
        $this->assertNotSoftDeleted('deals', ['id' => $interestDeal->id]);
        $this->assertSame('T-OUT-00444', $interestOrder->fresh()->num);
        $this->assertEquals([$cash0, $bank0 - 210000], $box());

        $this->postJson('/api/admin/documents-journal/' . $interestRow->id . '/restore', [], $this->h);
        $this->assertEquals([$cash0, $bank0 - 210000], $box());
    }

    public function test_a_backdated_ndm_order_takes_its_place_in_date_order(): void
    {
        foreach (['2026-11-21' => 300000, '2026-11-20' => 200000] as $date => $amount) {
            $this->attract($date, $amount, ['cash' => true]);
        }

        $this->assertSame('2026-11-20', (string) Order::where('num', 'T-IN-00413')->whereNotNull('num_series')->value('date'));
        $this->assertSame('2026-11-21', (string) Order::where('num', 'T-IN-00414')->whereNotNull('num_series')->value('date'));
    }

    /** An NDM deal from before NDM orders: no order; its journal row linked or not. */
    private function oldNdmDeal(string $type, string $purpose, float $amount, bool $cash, string $date, bool $linked): array
    {
        $deal = Deal::create([
            'type' => $type, 'amount' => $amount, 'cash' => $cash, 'date' => $date, 'pawnshop_id' => 1,
            'purpose' => $purpose, 'filter_type' => Deal::NDM_DEAL, 'created_by' => 1,
        ]);
        $attraction = $purpose === DocumentJournal::LOAN_ATTRACTION;
        $row = DocumentJournal::create([
            'date' => $date, 'document_type' => $purpose, 'currency_id' => 1, 'amount_amd' => $amount,
            'cash' => $cash, 'deal_id' => $linked ? $deal->id : null,
            'journalable_type' => $attraction ? DocumentJournal::class : LoanNdm::class,
            'journalable_id' => $attraction ? $this->baseJournal->id : $this->loan->id,
        ]);

        return [$deal, $row];
    }

    public function test_backfill_dry_run_changes_nothing(): void
    {
        [$deal] = $this->oldNdmDeal('in', DocumentJournal::LOAN_ATTRACTION, 400000, false, '2026-07-24', true);
        $orders = Order::withTrashed()->count();

        $this->artisan('ndm:backfill-orders')->assertExitCode(0);

        $this->assertNull($deal->fresh()->order_id);
        $this->assertSame($orders, Order::withTrashed()->count());
    }

    public function test_backfill_gives_old_ndm_deals_a_printable_order_without_renumbering(): void
    {
        // An order already issued, dated after the old deals: it must keep its number.
        $issued = app(\App\Services\DocumentNumberService::class)->createOrder([
            'type' => 'in', 'title' => 't', 'pawnshop_id' => 1, 'amount' => 1, 'date' => '2026-12-01',
            'purpose' => 't', 'cash' => false,
        ]);
        $this->assertSame('T-IN-00413', $issued->num);

        [$attraction] = $this->oldNdmDeal('in', DocumentJournal::LOAN_ATTRACTION, 400000, false, '2026-07-24', true);
        [$repay, $unlinkedRow] = $this->oldNdmDeal('cost_out', 'Վարկի մարում', 300000.5, true, '2026-08-24', false);

        $this->artisan('ndm:backfill-orders', ['--execute' => true])->assertExitCode(0);

        $this->assertSame('T-IN-00413', $issued->fresh()->num);

        $in = Order::findOrFail($attraction->fresh()->order_id);
        $this->assertSame('in', $in->type);
        $this->assertFalse((bool) $in->cash);
        $this->assertSame('T-IN', $in->num_series);
        $this->assertSame('2026-07-24', (string) $in->date);
        $this->assertEquals(400000, (float) $in->amount);
        $this->assertSame($this->lender->id, (int) $in->client_id);
        $this->assertSame(Order::NDM_FILTER, $in->filter);

        $out = Order::findOrFail($repay->fresh()->order_id);
        $this->assertSame('cost_out', $out->type);
        $this->assertSame('OUT', $out->num_series);
        $this->assertSame($repay->id, (int) $unlinkedRow->fresh()->deal_id, 'the matched journal row is linked to its deal');

        foreach ([$in, $out] as $order) {
            $text = $this->docText($order->id);
            $this->assertStringContainsString($order->num, $text);
            $this->assertStringContainsString('Լենդեր ՍՊԸ', $text);
            $this->assertStringContainsString('DM-TEST-0001', $text);
            $this->assertStringNotContainsString('${', $text);
        }
        $this->assertStringContainsString('ՀՀ դրամ հիսուն լումա', $this->docText($out->id));

        // Run twice: nothing left to do.
        $orders = Order::withTrashed()->count();
        $this->artisan('ndm:backfill-orders', ['--execute' => true])->assertExitCode(0);
        $this->assertSame($orders, Order::withTrashed()->count());
    }

    public function test_backfill_at_date_puts_the_order_in_date_order(): void
    {
        $numbers = app(\App\Services\DocumentNumberService::class);
        $issued = $numbers->createOrder([
            'type' => 'in', 'title' => 't', 'pawnshop_id' => 1, 'amount' => 1, 'date' => '2026-12-01',
            'purpose' => 't', 'cash' => false,
        ]);
        [$attraction] = $this->oldNdmDeal('in', DocumentJournal::LOAN_ATTRACTION, 400000, false, '2026-11-30', true);

        $this->artisan('ndm:backfill-orders', ['--execute' => true, '--at-date' => true])->assertExitCode(0);

        $in = Order::findOrFail($attraction->fresh()->order_id);
        $this->assertLessThan((int) $issued->fresh()->num_seq, (int) $in->num_seq);
    }

    public function test_attach_returns_the_order_id(): void
    {
        $response = $this->postJson('/api/admin/loan-ndm/attach', [
            'document_journal_id' => $this->baseJournal->id, 'date' => '2026-11-20',
            'amount' => 1000, 'cash' => true, 'account_id' => 23,
        ], $this->h + ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

        $order = Order::findOrFail($response->json('order_id'));
        $this->assertSame(DocumentJournal::LOAN_ATTRACTION, $order->purpose);
    }
}
