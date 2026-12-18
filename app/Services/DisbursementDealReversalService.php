<?php

namespace App\Services;

use App\Models\ClassificationHistory;
use App\Models\Contract;
use App\Models\ContractAmountHistory;
use App\Models\Deal;
use App\Models\DocumentJournal;
use App\Models\History;
use App\Models\Order;
use App\Models\Pawnshop;
use App\Models\PaymentEntry;
use App\Models\Transaction;
use Illuminate\Support\Collection;

/**
 * DE-8 (owner decision 2026-12-18): deleting a contract's disbursement deal reverses
 * the payout (ContractControllerNew::payContractAmount) instead of only hiding the deal.
 *
 * The payout made: the disbursement deal (out, ՄԳ տրամադրում) and the one-time fee
 * deal (in, Միանվագ վճար), each with its order and history; the provide_contract_amount
 * journal line with its child lines (reserve, loss write-off steps) and their
 * transactions; a contract amount history row; contracts.provided_at; the cash box
 * movements. All of it is taken back.
 *
 * The rows are removed for good, not soft-deleted: Contract::scopeProvided() and
 * isProvided() count soft-deleted deals and journal lines too, so a soft delete would
 * leave the contract "disbursed" and pay-amount would refuse it (ALREADY_DISBURSED).
 * The reversal is written to the activity log instead.
 *
 * Refused while the contract has anything after the payout (payments, re-provide,
 * any other deal or entry): those must be deleted first, newest first.
 * The schedule, contract date and deadline the payout set are kept; a new payout
 * rebuilds them.
 */
class DisbursementDealReversalService
{
    /** @return array{refused: ?array, summary: array} */
    public function reverse(Deal $deal): array
    {
        $contract = $deal->contract_id ? Contract::find($deal->contract_id) : null;
        if (!$contract) {
            return $this->refuse('DISBURSEMENT_NOT_REVERSIBLE', 'The deal has no contract.');
        }

        if ($deal->type === 'in' && $deal->purpose === Contract::LUMP_PAYMENT) {
            return $this->refuse(
                'DISBURSEMENT_FEE_DEAL',
                'Միանվագ վճարը չեղարկվում է տրամադրման հետ միասին։ Ջնջեք տրամադրման (ՄԳ տրամադրում) գործարքը։'
            );
        }

        $provideJournal = DocumentJournal::where('deal_id', $deal->id)
            ->where('document_type', DocumentJournal::PROVIDE_CONTRACT_AMOUNT)
            ->first();
        if ($deal->type !== 'out' || !$provideJournal) {
            return $this->refuse(
                'DISBURSEMENT_NOT_REVERSIBLE',
                'This deal has no disbursement posting to reverse (imported or older data).'
            );
        }

        // The fee deal of the same payout: same contract and date, created with it.
        $feeDeals = Deal::where('contract_id', $contract->id)
            ->where('id', '!=', $deal->id)
            ->where('filter_type', 'contract')
            ->where('type', 'in')
            ->where('purpose', Contract::LUMP_PAYMENT)
            ->whereDate('date', substr((string) $deal->date, 0, 10))
            ->get();
        $payoutDeals = collect([$deal])->merge($feeDeals);
        $payoutDealIds = $payoutDeals->pluck('id');

        $journalIds = $this->journalTree($provideJournal, $payoutDealIds);

        $otherDeals = Deal::where('contract_id', $contract->id)->whereNotIn('id', $payoutDealIds)->exists();
        $otherJournals = DocumentJournal::where('contract_id', $contract->id)->whereNotIn('id', $journalIds)->exists();
        $entries = PaymentEntry::where('contract_id', $contract->id)->exists();
        if ($otherDeals || $otherJournals || $entries || $contract->status !== Contract::STATUS_INITIAL) {
            return $this->refuse(
                'CONTRACT_HAS_OPERATIONS',
                'Պայմանագիրն ունի տրամադրումից հետո գործարքներ։ Նախ ջնջեք դրանք (վերջինից սկսած), հետո տրամադրումը։'
            );
        }

        $summary = [
            'contract_id' => $contract->id,
            'deals'       => $payoutDeals->map(fn (Deal $d) => [
                'id' => $d->id, 'type' => $d->type, 'amount' => (float) $d->amount, 'cash' => (bool) $d->cash,
            ])->values()->all(),
            'documents_journal' => $journalIds->values()->all(),
        ];

        foreach ($payoutDeals as $d) {
            $this->reverseCashbox($d);
        }

        $transactionIds = Transaction::withTrashed()
            ->where('transactionable_type', DocumentJournal::class)
            ->whereIn('transactionable_id', $journalIds)
            ->pluck('id');
        $summary['transactions'] = $transactionIds->values()->all();

        // Query-builder deletes: the model hooks would cascade into each other
        // (DocumentJournal::deleting deletes the deal, Deal::deleting the documents)
        // and only soft-delete.
        ClassificationHistory::where('actionable_type', DocumentJournal::class)
            ->whereIn('actionable_id', $journalIds)
            ->delete();
        Transaction::withTrashed()->whereIn('id', $transactionIds)->forceDelete();
        DocumentJournal::withTrashed()->whereIn('id', $journalIds)->forceDelete();
        ContractAmountHistory::whereIn('deal_id', $payoutDealIds)->delete();

        $historyIds = $payoutDeals->pluck('history_id')->filter()->values();
        $orderIds = $payoutDeals->pluck('order_id')->filter()->values();
        Deal::withTrashed()->whereIn('id', $payoutDealIds)->forceDelete();
        History::withTrashed()->whereIn('id', $historyIds)->forceDelete();
        Order::withTrashed()->whereIn('id', $orderIds)->forceDelete();

        Contract::whereKey($contract->id)->update(['provided_at' => null]);

        app(ActivityService::class)->log(
            'disbursement_reversed',
            'Contract #' . $contract->id . ': disbursement reversed. ' . json_encode($summary),
            Contract::class,
            $contract->id
        );

        return ['refused' => null, 'summary' => $summary];
    }

    /** The provide line, every line hanging off it (reserve, loss steps), and lines of the payout deals. */
    private function journalTree(DocumentJournal $root, Collection $dealIds): Collection
    {
        $ids = collect([$root->id])->merge(
            DocumentJournal::withTrashed()->whereIn('deal_id', $dealIds)->pluck('id')
        )->unique();

        $frontier = $ids;
        while ($frontier->isNotEmpty()) {
            $children = DocumentJournal::withTrashed()
                ->where('journalable_type', DocumentJournal::class)
                ->whereIn('journalable_id', $frontier)
                ->whereNotIn('id', $ids)
                ->pluck('id');
            $ids = $ids->merge($children)->unique();
            $frontier = $children;
        }

        return $ids->values();
    }

    private function reverseCashbox(Deal $deal): void
    {
        if (!$deal->pawnshop_id || (float) $deal->amount <= 0) {
            return;
        }
        $pawnshop = Pawnshop::find($deal->pawnshop_id);
        if (!$pawnshop) {
            return;
        }
        $column = $deal->cash ? 'cashbox' : 'bank_cashbox';
        $pawnshop->{$column} = (float) ($pawnshop->{$column} ?? 0) + (float) $deal->amount * ($deal->type === 'in' ? -1 : 1);
        $pawnshop->save();
    }

    private function refuse(string $code, string $message): array
    {
        return ['refused' => ['success' => false, 'error_code' => $code, 'message' => $message], 'summary' => []];
    }
}
