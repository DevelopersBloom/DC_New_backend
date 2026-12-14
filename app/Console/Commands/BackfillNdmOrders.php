<?php

namespace App\Console\Commands;

use App\Models\Deal;
use App\Models\DocumentJournal;
use App\Models\LoanNdm;
use App\Models\Order;
use App\Services\DocumentNumberService;
use App\Traits\OrderTrait;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Gives NDM deals created before NDM operations had orders (Վարկի ներգրավում,
 * Վարկի մարում, …) the cash/bank order they lack, so the cashier can print it.
 *
 * Each order takes its deal's type, amount, date, cash/bank side and purpose; the
 * lender is found through the deal's journal row. Deals from before journal rows
 * carried deal_id are matched to the one unlinked row of the same type, date and
 * amount, and that row is linked to the deal.
 *
 * Dry run unless --execute. Numbers: by default each order takes the next number of
 * its series, so no order already issued changes number (dates are then out of
 * number order). With --at-date each order goes in at its date's place and every
 * later order of its series moves up by one, as backdated orders do.
 */
class BackfillNdmOrders extends Command
{
    use OrderTrait;

    protected $signature = 'ndm:backfill-orders
                            {--execute : Write the orders; without it nothing is changed}
                            {--at-date : Number each order at its date (renumbers later orders) instead of taking the next number}';

    protected $description = 'Create the missing cash/bank orders of old NDM (loan attraction / repayment) deals';

    public function handle(DocumentNumberService $numbers): int
    {
        $execute = (bool) $this->option('execute');
        $atDate = (bool) $this->option('at-date');

        $deals = Deal::where('filter_type', Deal::NDM_DEAL)
            ->whereNull('order_id')
            ->orderBy('date')->orderBy('id')
            ->get();

        if ($deals->isEmpty()) {
            $this->info('Every NDM deal already has an order.');

            return self::SUCCESS;
        }

        $rows = [];
        $plan = [];
        foreach ($deals as $deal) {
            [$journal, $matched] = $this->journalFor($deal);
            $loan = $this->loanOf($journal);
            $type = (string) $deal->type;
            $cash = (bool) $deal->cash;
            $date = substr((string) $deal->date, 0, 10);
            $series = DocumentNumberService::seriesFor($type, $cash);

            $plan[] = compact('deal', 'journal', 'matched', 'loan', 'type', 'cash', 'date');
            $rows[] = [
                $deal->id, $date, $deal->purpose, number_format((float) $deal->amount, 2, '.', ''), $series,
                $loan?->contract_number ?? '—',
                $journal ? $journal->id . ($matched ? ' (link)' : '') : 'not found',
                $atDate ? $this->laterInSeries($series, $date) : 0,
            ];
        }

        $this->table(['deal', 'date', 'purpose', 'amount', 'series', 'loan', 'journal row', 'later orders renumbered'], $rows);
        $this->line($atDate
            ? 'Numbering: at each date; later orders of the series move up (counts are before this run).'
            : 'Numbering: next number of each series; no issued order changes number.');

        if (!$execute) {
            $this->warn('Dry run: nothing was changed. Run again with --execute to create the orders.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($plan, $numbers, $atDate) {
            foreach ($plan as $p) {
                /** @var Deal $deal */
                $deal = $p['deal'];
                $loan = $p['loan'];
                $client = $loan?->client;
                $receiver = $client
                    ? ($client->type === 'legal'
                        ? $client->company_name
                        : trim($client->name . ' ' . $client->surname . ' ' . ($client->middle_name ?? '')))
                    : null;

                $attributes = [
                    'type'        => $p['type'],
                    'title'       => $deal->purpose,
                    'pawnshop_id' => $deal->pawnshop_id ?? $loan?->pawnshop_id,
                    'order'       => $this->getOrder($p['cash'], $p['type']),
                    'amount'      => $deal->amount,
                    'date'        => $p['date'],
                    'purpose'     => $deal->purpose,
                    'receiver'    => $receiver,
                    'client_id'   => $loan?->client_id,
                    'cash'        => $p['cash'],
                    'filter'      => Order::NDM_FILTER,
                    'user_id'     => $deal->created_by,
                ];
                $order = $atDate ? $numbers->createOrderAtDate($attributes) : $numbers->createOrder($attributes);

                Deal::query()->whereKey($deal->id)->update(['order_id' => $order->id]);
                if ($p['matched']) {
                    DocumentJournal::query()->whereKey($p['journal']->id)->update(['deal_id' => $deal->id]);
                }
            }
        });

        $this->info(count($plan) . ' orders created.');

        return self::SUCCESS;
    }

    /**
     * The deal's journal row, and whether it was found by type/date/amount (then it
     * is not linked yet). Null when no row, or more than one candidate, fits.
     *
     * @return array{0: ?DocumentJournal, 1: bool}
     */
    private function journalFor(Deal $deal): array
    {
        $linked = DocumentJournal::where('deal_id', $deal->id)->first();
        if ($linked) {
            return [$linked, false];
        }

        $candidates = DocumentJournal::whereNull('deal_id')
            ->where('document_type', $deal->purpose)
            ->whereDate('date', substr((string) $deal->date, 0, 10))
            ->where('amount_amd', $deal->amount)
            ->limit(2)
            ->get();

        return $candidates->count() === 1 ? [$candidates->first(), true] : [null, false];
    }

    /** Attraction rows hang off the loan's base journal row, repayment rows off the loan. */
    private function loanOf(?DocumentJournal $journal): ?LoanNdm
    {
        $owner = $journal?->journalable;
        if ($owner instanceof DocumentJournal) {
            $owner = $owner->journalable;
        }

        return $owner instanceof LoanNdm ? $owner : null;
    }

    private function laterInSeries(string $series, string $date): int
    {
        return Order::withTrashed()
            ->where('num_series', $series)
            ->whereNotNull('num_seq')
            ->whereDate('date', '>', $date)
            ->count();
    }
}
