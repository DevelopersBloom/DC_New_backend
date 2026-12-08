<?php

namespace App\Services;

use App\Exceptions\ReprovideReversalException;
use App\Models\Contract;
use App\Models\ContractAmountHistory;
use App\Models\Deal;
use App\Models\DealAction;
use App\Models\Order;
use App\Models\Pawnshop;
use App\Models\Payment;
use App\Services\Schedule\ScheduleRegenerator;
use Carbon\Carbon;

/**
 * Reverses a re-provide (ContractControllerNew::reprovideContractAmount()) so the
 * contract is exactly as it was before it (owner Q15): contract amounts, status
 * and deadline, the schedule, the one-time fee deal, the cashbox and the ledger.
 *
 * Like the other reversal services, reverse() both performs the reversal and
 * returns a table-by-table diff, so it backs the real delete and the preview.
 *
 * Re-provides made since the snapshot was added carry one in their 'reprovide'
 * DealAction (history.reversal_snapshot). Older ones are reversed from what they
 * did record (the delta, payment_changes, the deal order); when that is not
 * enough to be exact, the reversal is refused.
 */
class ReprovideDealReversalService
{
    private array $sections = [];
    private array $warnings = [];

    public static function isReprovideDeal(Deal $deal): bool
    {
        return DealAction::where('deal_id', $deal->id)->where('type', 'reprovide')->exists();
    }


    public static function reprovideDealOwningFeeDeal(Deal $deal): ?Deal
    {
        if ($deal->type !== 'in' || !$deal->contract_id) {
            return null;
        }

        $reprovideActions = DealAction::where('type', 'reprovide')
            ->whereIn('deal_id', Deal::where('contract_id', $deal->contract_id)->select('id'))
            ->get(['id', 'deal_id', 'history']);

        foreach ($reprovideActions as $action) {
            $snapshot = $action->history['reversal_snapshot'] ?? null;
            if ($snapshot && (int) ($snapshot['lump_deal_id'] ?? 0) === (int) $deal->id) {
                return Deal::find($action->deal_id);
            }
        }

        $next = Deal::where('contract_id', $deal->contract_id)
            ->where('id', '>', $deal->id)
            ->orderBy('id')
            ->first();
        $nextAction = $next ? $reprovideActions->firstWhere('deal_id', $next->id) : null;

        $isLegacyFeeDeal = $nextAction
            && empty($nextAction->history['reversal_snapshot'])
            && Carbon::parse($next->date)->isSameDay(Carbon::parse($deal->date))
            && Order::whereKey($deal->order_id)->value('filter') === Order::ONE_TIME_PAYMENT_FILTER;

        return $isLegacyFeeDeal ? $next : null;
    }

    /**
     * @throws ReprovideReversalException when the re-provide cannot be reversed exactly
     */
    public function reverse(Deal $deal): array
    {
        $this->sections = [];
        $this->warnings = [];

        $action   = DealAction::where('deal_id', $deal->id)->where('type', 'reprovide')->firstOrFail();
        $contract = Contract::findOrFail($deal->contract_id);
        $delta    = (float) $action->amount;

        $this->assertIsLastOperation($deal, $contract);

        $snapshot = $action->history['reversal_snapshot'] ?? null;
        $plan = $snapshot
            ? $this->planFromSnapshot($snapshot)
            : $this->planFromLegacyRecords($deal, $contract, $delta);

        $this->restoreSchedule($contract, $plan['payment_ids']);
        $this->restoreContract($contract, $plan['contract'] ?? null);

        if ($plan['lump_deal_id']) {
            $lumpDeal = Deal::find($plan['lump_deal_id']);
            if ($lumpDeal) {
                $this->reverseCashboxMovement($lumpDeal);
                $this->deleteDeal($lumpDeal);
            }
        }

        $this->reverseCashboxMovement($deal);
        $this->deleteContractAmountHistories($deal);
        $this->deleteModification($contract, $deal, $delta);
        $this->deleteDealActions($deal);
        $this->warnAboutAccrualsSince($contract, $deal);

        // Cascades (Deal::deleting / DocumentJournal::deleting): order, history, the
        // 16200 disbursement journal with its reserve / loss child journals and
        // their transactions, and the agreement.
        $this->deleteDeal($deal);

        return [
            'sections' => $this->sections,
            'warnings' => $this->warnings,
        ];
    }

    /**
     * Only the latest operation on the contract can be put back exactly: anything
     * after it was calculated on top of the re-provided balance and schedule.
     */
    private function assertIsLastOperation(Deal $deal, Contract $contract): void
    {
        $later = Deal::where('contract_id', $contract->id)->where('id', '>', $deal->id)->exists();
        if ($later) {
            throw new ReprovideReversalException(
                'LATER_OPERATIONS_EXIST',
                'Cannot reverse this re-provide — a later operation exists on this contract. Reverse it first.'
            );
        }

        if (ScheduleRegenerator::activeSince($contract->id, $deal->created_at)) {
            throw new ReprovideReversalException(
                'SCHEDULE_REGENERATED',
                'The schedule was regenerated after this re-provide. Revert the schedule regeneration first.'
            );
        }
    }

    private function planFromSnapshot(array $snapshot): array
    {
        return [
            'contract'     => $snapshot['contract'],
            'payment_ids'  => array_map('intval', $snapshot['deleted_payment_ids'] ?? []),
            'lump_deal_id' => $snapshot['lump_deal_id'] ?? null,
        ];
    }

    /**
     * Re-provides made before the snapshot existed. Everything is derived from what
     * they did record; whatever cannot be derived for certain refuses the reversal.
     */
    private function planFromLegacyRecords(Deal $deal, Contract $contract, float $delta): array
    {
        $this->warnings[] = 'This re-provide has no reversal snapshot (made before it was recorded); it was reversed from its delta and schedule history.';

        // Schedule rows rebuildScheduleFromDate() soft-deleted: those paired with a
        // new row are in payment_changes; unpaired ones only by their delete time.
        $changeIds = DealAction::where('deal_id', $deal->id)
            ->where('type', 'payment_change')
            ->get()
            ->flatMap(fn (DealAction $a) => collect($a->history['payment_changes'] ?? [])->pluck('payment_id'))
            ->map(fn ($id) => (int) $id);

        $from = Carbon::parse($deal->created_at)->subSecond();
        $trashedIds = Payment::onlyTrashed()
            ->where('contract_id', $contract->id)
            ->where('type', 'regular')
            ->where('status', 'initial')
            ->whereBetween('deleted_at', [$from, $from->copy()->addMinutes(2)])
            ->pluck('id')
            ->map(fn ($id) => (int) $id);

        $paymentIds = $changeIds->merge($trashedIds)->unique()->values()->all();

        // With no open rows before, the contract may have been completed: its
        // closed_at was not recorded, so it cannot be put back exactly.
        if (empty($paymentIds)) {
            throw new ReprovideReversalException(
                'REVERSAL_DATA_MISSING',
                'This re-provide was made before reversal data was recorded and the earlier schedule cannot be identified. Reverse it manually.'
            );
        }

        // A re-provide with "months" moved the deadline; the old one was not recorded.
        // Detect it by the old schedule ending somewhere else than the new one.
        $oldLast = Payment::withTrashed()->whereIn('id', $paymentIds)->max('date');
        $newLast = Payment::where('contract_id', $contract->id)
            ->where('type', 'regular')
            ->where('status', 'initial')
            ->max('date');
        if ($oldLast && $newLast && abs(Carbon::parse($oldLast)->diffInDays(Carbon::parse($newLast))) > 7) {
            throw new ReprovideReversalException(
                'REVERSAL_DATA_MISSING',
                'This re-provide changed the contract term and was made before reversal data was recorded. Reverse it manually.'
            );
        }

        return [
            'contract' => [
                'provided_amount' => round((float) $contract->provided_amount - $delta, 2),
                'mother'          => round((float) $contract->mother - $delta, 2),
                'left'            => round((float) $contract->left - $delta, 2),
                // Open rows existed before, so the contract was open.
                'status'          => Contract::STATUS_INITIAL,
                'closed_at'       => null,
            ],
            'payment_ids'  => $paymentIds,
            'lump_deal_id' => $this->findLegacyLumpDealId($deal, $contract, $delta),
        ];
    }

    /**
     * The fee deal is created right before the disbursement deal, on the same date,
     * for floor(delta × lump_rate / 10) × 10.
     */
    private function findLegacyLumpDealId(Deal $deal, Contract $contract, float $delta): ?int
    {
        $expectedFee = floor($delta * ((float) $contract->lump_rate / 100) / 10) * 10;
        if ($expectedFee <= 0) {
            return null;
        }

        $previous = Deal::where('contract_id', $contract->id)
            ->where('id', '<', $deal->id)
            ->orderByDesc('id')
            ->first();

        $isFeeDeal = $previous
            && $previous->type === 'in'
            && Carbon::parse($previous->date)->isSameDay(Carbon::parse($deal->date))
            && abs((float) $previous->amount - $expectedFee) < 0.01
            && Order::whereKey($previous->order_id)->value('filter') === Order::ONE_TIME_PAYMENT_FILTER;

        if (!$isFeeDeal) {
            throw new ReprovideReversalException(
                'REVERSAL_DATA_MISSING',
                'The one-time fee deal of this re-provide cannot be identified. Reverse it manually.'
            );
        }

        return (int) $previous->id;
    }

    /** Drop the rebuilt rows and bring the soft-deleted earlier rows back. */
    private function restoreSchedule(Contract $contract, array $paymentIds): void
    {
        $rebuilt = Payment::where('contract_id', $contract->id)
            ->where('type', 'regular')
            ->where('status', 'initial')
            ->whereNotIn('id', $paymentIds)
            ->get(['id', 'date', 'amount', 'PGI_ID']);

        if ($rebuilt->isNotEmpty()) {
            $this->recordSection('payments', 'delete', $rebuilt->map(fn ($p) => [
                'id' => $p->id, 'date' => (string) $p->date, 'amount' => (float) $p->amount,
            ])->all());
            Payment::whereIn('id', $rebuilt->pluck('id'))->forceDelete();
        }

        if (!empty($paymentIds)) {
            $restored = Payment::onlyTrashed()->whereIn('id', $paymentIds)->get(['id', 'date', 'amount']);
            if ($restored->isNotEmpty()) {
                $this->recordSection('payments', 'restore', $restored->map(fn ($p) => [
                    'id' => $p->id, 'date' => (string) $p->date, 'amount' => (float) $p->amount,
                ])->all());
                Payment::onlyTrashed()->whereIn('id', $paymentIds)->restore();
            }
        }
    }

    /**
     * Written with a query update so Contract::updated does not log the change as
     * a new ContractAmountHistory row; the re-provide's own row is deleted instead.
     */
    private function restoreContract(Contract $contract, ?array $values): void
    {
        if (!$values) {
            return;
        }

        // Legacy re-provides did not record the old payment_schedule: rebuild it.
        if (!array_key_exists('payment_schedule', $values)) {
            $values['payment_schedule'] = json_encode($this->scheduleJson($contract));
        }

        $before = [];
        foreach (array_keys($values) as $column) {
            $before[$column] = $contract->getRawOriginal($column);
        }

        Contract::whereKey($contract->id)->update($values);

        $shown = array_diff_key($values, ['payment_schedule' => true]);
        $this->recordUpdate('contracts', $contract->id, array_diff_key($before, ['payment_schedule' => true]), $shown);
    }

    /** Same shape rebuildScheduleFromDate() writes, from the rows now open. */
    private function scheduleJson(Contract $contract): array
    {
        return Payment::where('contract_id', $contract->id)
            ->where('type', 'regular')
            ->where('status', 'initial')
            ->orderBy('date')
            ->orderBy('id')
            ->get()
            ->map(fn (Payment $p) => [
                'date'      => Carbon::parse($p->date)->format('Y-m-d'),
                'payment'   => round((float) $p->amount, 3),
                'principal' => round((float) $p->principal_payment, 3),
                'interest'  => round((float) $p->interest_payment, 3),
                'balance'   => round((float) $p->remaining, 3),
            ])
            ->all();
    }

    private function reverseCashboxMovement(Deal $deal): void
    {
        if (!$deal->pawnshop_id || (float) $deal->amount <= 0) {
            return;
        }

        $pawnshop = Pawnshop::find($deal->pawnshop_id);
        if (!$pawnshop) {
            return;
        }

        $column = $deal->cash ? 'cashbox' : 'bank_cashbox';
        $before = (float) ($pawnshop->{$column} ?? 0);
        $pawnshop->{$column} = $before + (float) $deal->amount * ($deal->type === 'in' ? -1 : 1);
        $pawnshop->save();

        $this->recordUpdate('pawnshops', $pawnshop->id, [$column => $before], [$column => $pawnshop->{$column}]);
    }

    private function deleteContractAmountHistories(Deal $deal): void
    {
        $rows = ContractAmountHistory::where('deal_id', $deal->id)->get(['id', 'amount', 'amount_type', 'type']);
        if ($rows->isEmpty()) {
            return;
        }

        $this->recordSection('contract_amount_histories', 'delete', $rows->map(fn ($h) => [
            'id' => $h->id, 'amount' => (float) $h->amount, 'amount_type' => $h->amount_type, 'type' => $h->type,
        ])->all());

        ContractAmountHistory::where('deal_id', $deal->id)->delete();
    }

    /** The PrincipalAmount modification the re-provide recorded (old → old + delta). */
    private function deleteModification(Contract $contract, Deal $deal, float $delta): void
    {
        $date = Carbon::parse($deal->date)->toDateString();

        $matches = \App\Models\Modification::where('subject_type', Contract::class)
            ->where('subject_id', $contract->id)
            ->where('field_code', 'PrincipalAmount')
            ->whereDate('effective_date', $date)
            ->get()
            ->filter(fn ($m) => abs(((float) $m->new_value - (float) $m->old_value) - $delta) < 0.01);

        if ($matches->count() !== 1) {
            if ($matches->count() > 1) {
                $this->warnings[] = 'Modification (PrincipalAmount) not deleted: ambiguous same-day match.';
            }
            return;
        }

        $modification = $matches->first();
        if ($modification->is_sent) {
            $this->warnings[] = 'Modification (PrincipalAmount) not deleted: already sent to registry.';
            return;
        }

        $this->recordSection('modifications', 'delete', [[
            'id'        => $modification->id,
            'old_value' => $modification->old_value,
            'new_value' => $modification->new_value,
        ]]);
        $modification->delete();
    }

    private function deleteDealActions(Deal $deal): void
    {
        $rows = DealAction::where('deal_id', $deal->id)->get(['id', 'type', 'amount']);
        if ($rows->isEmpty()) {
            return;
        }

        $this->recordSection('deal_actions', 'delete', $rows->map(fn ($a) => [
            'id' => $a->id, 'type' => $a->type, 'amount' => (float) $a->amount,
        ])->all());

        DealAction::where('deal_id', $deal->id)->delete();
    }

    /**
     * Daily interest accruals are not deals, so they do not block the reversal,
     * but any posted since the re-provide were computed on the larger balance.
     */
    private function warnAboutAccrualsSince(Contract $contract, Deal $deal): void
    {
        $count = \App\Models\DocumentJournal::where('contract_id', $contract->id)
            ->where('document_type', \App\Models\DocumentJournal::EFFECTIVE_RATE_AMOUNT)
            ->where('created_at', '>', $deal->created_at)
            ->count();

        if ($count > 0) {
            $this->warnings[] = "{$count} daily effective-interest accrual(s) posted since this re-provide were computed on the re-provided balance and are not changed.";
        }
    }

    private function deleteDeal(Deal $deal): void
    {
        $this->recordSection('deals', 'delete', [[
            'id'          => $deal->id,
            'filter_type' => $deal->filter_type,
            'amount'      => (float) $deal->amount,
            'type'        => $deal->type,
        ]]);
        $deal->delete();
    }

    private function recordSection(string $table, string $action, array $rows): void
    {
        $this->sections[] = ['table' => $table, 'action' => $action, 'rows' => $rows];
    }

    private function recordUpdate(string $table, int $rowId, array $before, array $after): void
    {
        $changes = [];
        foreach ($after as $column => $newValue) {
            $oldValue = $before[$column] ?? null;
            if ($oldValue != $newValue) {
                $changes[] = ['column' => $column, 'before' => $oldValue, 'after' => $newValue];
            }
        }

        if (!empty($changes)) {
            $this->sections[] = ['table' => $table, 'action' => 'update', 'row_id' => $rowId, 'changes' => $changes];
        }
    }
}
