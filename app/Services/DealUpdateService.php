<?php

namespace App\Services;

use App\Models\Contract;
use App\Models\ContractAmountHistory;
use App\Models\Deal;
use App\Models\DealAction;
use App\Models\DocumentJournal;
use App\Models\History;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Pawnshop;
use App\Models\PostingRule;
use App\Models\Transaction;
use App\Traits\OrderTrait;
use Illuminate\Support\Facades\DB;

class DealUpdateService
{
  use OrderTrait;

  private const PAYMENT_PURPOSES = [
    'Ամբողջական վճարում',
    'Հերթական վճարում',
    'Մասնակի վճարում',
  ];

  private const PAYMENT_FILTER_TYPES = [
    'payment',
    'partial_payment',
    'full_payment',
    'regular',
    'partial',
    'full',
  ];

  /**
   * What a Deals page edit of a non-payment deal (expense, top-up, NDM, disbursement…)
   * carries along: its order (date, amount, cash, place in the numbering), history,
   * journal lines and their transactions. Contract totals, schedule rows and deal
   * actions are payment bookkeeping and stay out; so does the cashbox balance.
   */
  public const NON_PAYMENT_SCOPES = [
    'order' => true,
    'history' => true,
    'documents_journal' => true,
    'transactions' => true,
  ];

  /** Payments keep the deals-table-only edit (their dates drive schedules and interest). */
  public static function isPaymentDeal(Deal $deal): bool
  {
    return in_array($deal->filter_type, self::PAYMENT_FILTER_TYPES, true);
  }

  public function updateMany(array $dealsData, array $globalScopes = []): void
  {
    DB::transaction(function () use ($dealsData, $globalScopes) {
      foreach ($dealsData as $dealData) {
        $scopes = $dealData['scopes'] ?? $globalScopes;
        if (isset($dealData['scopes'])) {
          unset($dealData['scopes']);
        }
        $this->updateOne($dealData, is_array($scopes) ? $scopes : []);
      }
    });
  }

  public function hasAnyScope(array $scopes): bool
  {
    return count(array_filter($scopes)) > 0;
  }

  /**
   * Returns false when the deal's order is shared with another deal and was left
   * alone (the caller should tell the user); true otherwise.
   */
  public function updateOne(array $dealData, array $scopes = []): bool
  {
    $deal = Deal::findOrFail($dealData['id']);

    $oldAmount = (float) ($deal->amount ?? 0);
    $oldInterest = (float) ($deal->interest_amount ?? 0);
    $oldPenalty = (float) ($deal->penalty ?? 0);
    $oldCash = (bool) $deal->cash;
    $oldDate = (string) $deal->date;
    $oldPrepaymentPrincipal = $deal->prepayment_principal;
    $oldPrepaymentInterest = $deal->prepayment_interest;

    $newAmount = (float) ($dealData['amount'] ?? $oldAmount);
    $newInterest = (float) ($dealData['interest_amount'] ?? $oldInterest);
    $newPenalty = (float) ($dealData['penalty'] ?? $oldPenalty);
    $newCash = array_key_exists('cash', $dealData) ? (bool) $dealData['cash'] : $oldCash;
    $newDate = (string) ($dealData['date'] ?? $oldDate);
    $newPrepaymentPrincipal = array_key_exists('prepayment_principal', $dealData)
      ? $dealData['prepayment_principal']
      : $oldPrepaymentPrincipal;
    $newPrepaymentInterest = array_key_exists('prepayment_interest', $dealData)
      ? $dealData['prepayment_interest']
      : $oldPrepaymentInterest;

    $oldPrincipal = $this->resolvePrincipal($deal, $oldAmount, $oldInterest, $oldPenalty);
    $newPrincipal = array_key_exists('principal_amount', $dealData) && $dealData['principal_amount'] !== null
      ? (float) $dealData['principal_amount']
      : $this->resolvePrincipal($deal, $newAmount, $newInterest, $newPenalty);

    // Write only what was sent (or follows from it): a date-only edit must not turn a
    // NULL interest/penalty into 0 or give an expense a principal_amount.
    $dealUpdates = ['date' => $newDate, 'cash' => $newCash];
    foreach (['amount' => $newAmount, 'interest_amount' => $newInterest, 'penalty' => $newPenalty,
              'prepayment_principal' => $newPrepaymentPrincipal, 'prepayment_interest' => $newPrepaymentInterest] as $column => $value) {
      if (array_key_exists($column, $dealData)) {
        $dealUpdates[$column] = $value;
      }
    }
    $componentsChanged = $newAmount != $oldAmount || $newInterest != $oldInterest || $newPenalty != $oldPenalty;
    // principal_amount is a payment split; other deals only get it when it is sent.
    if (array_key_exists('principal_amount', $dealData) || ($componentsChanged && self::isPaymentDeal($deal))) {
      $dealUpdates['principal_amount'] = $newPrincipal;
    }

    Deal::query()->whereKey($deal->id)->update($dealUpdates);

    $deal->refresh();

    if (!$this->hasAnyScope($scopes)) {
      return true;
    }

    $orderSynced = true;

    if (!empty($scopes['pawnshop'])) {
      $this->adjustPawnshopCashbox($deal, $oldAmount, $oldCash, $newAmount, $newCash);
    }

    if (!empty($scopes['order']) || !empty($scopes['history']) || !empty($scopes['order_history'])) {
      $orderSynced = $this->syncOrder($deal, $newAmount, $newCash, $newDate);
      $this->syncHistory($deal, $newAmount, $newInterest, $newPenalty, $newDate);
    }

    if (!empty($scopes['deal_actions'])) {
      $this->syncDealActions($deal, $newAmount, $newInterest, $newPrincipal, $newPenalty, $newDate);
    }

    if (!empty($scopes['payments'])) {
      $this->syncPayment($deal, $newAmount, $newInterest, $newPrincipal, $newPenalty, $newDate, $newCash);
    }

    if (!empty($scopes['contract'])) {
      $this->syncContract($deal, $oldInterest, $oldPenalty, $oldPrincipal, $newInterest, $newPenalty, $newPrincipal);
    }

    if (!empty($scopes['documents_journal']) || !empty($scopes['transactions']) || !empty($scopes['accounting'])) {
      $this->syncAccounting($deal, $newInterest, $newPrincipal, $newPenalty, $newCash);
    }

    if ($oldDate !== $newDate) {
      $this->syncRelatedDates($deal, $newDate);
    }

    return $orderSynced;
  }

  private function resolvePrincipal(Deal $deal, float $amount, float $interest, float $penalty): float
  {
    if ($deal->purpose && in_array($deal->purpose, self::PAYMENT_PURPOSES, true)) {
      return max(0, $amount - $interest - $penalty);
    }

    return max(0, $amount - $interest - $penalty);
  }

  private function adjustPawnshopCashbox(Deal $deal, float $oldAmount, bool $oldCash, float $newAmount, bool $newCash): void
  {
    if (!$deal->pawnshop_id) {
      return;
    }

    $pawnshop = Pawnshop::find($deal->pawnshop_id);
    if (!$pawnshop) {
      return;
    }

    $this->applyCashboxMovement($pawnshop, $deal->type, $oldAmount, $oldCash, false);
    $this->applyCashboxMovement($pawnshop, $deal->type, $newAmount, $newCash, true);
    $pawnshop->save();

    $deal->setRelation('pawnshop', $pawnshop);
  }

  private function applyCashboxMovement(Pawnshop $pawnshop, ?string $type, float $amount, bool $cash, bool $apply): void
  {
    if ($amount <= 0 || !$type) {
      return;
    }

    $sign = $apply ? 1 : -1;
    $delta = $amount * $sign;

    if ($type === Deal::IN_DEAL) {
      if ($cash) {
        $pawnshop->cashbox = ($pawnshop->cashbox ?? 0) + $delta;
      } else {
        $pawnshop->bank_cashbox = ($pawnshop->bank_cashbox ?? 0) + $delta;
      }
      return;
    }

    if (in_array($type, [Deal::OUT_DEAL, Deal::COST_OUT_DEAL, Deal::EXPENSE_DEAL], true)) {
      if ($cash) {
        $pawnshop->cashbox = ($pawnshop->cashbox ?? 0) - $delta;
      } else {
        $pawnshop->bank_cashbox = ($pawnshop->bank_cashbox ?? 0) - $delta;
      }
    }
  }

  /**
   * The order of a non-payment deal takes the deal's amount, date and cash/bank side.
   * Returns false when the order is shared with another deal and was left alone.
   */
  private function syncOrder(Deal $deal, float $amount, bool $cash, string $date): bool
  {
    return $this->moveOrder($deal, $cash, $date, fn (Order $order) => $amount);
  }

  /**
   * Deals page edit of a payment deal: the deal row is edited on its own (its date
   * drives schedules and interest), and its order follows here so the printed order
   * matches the deal. The order amount moves by the deal's change, so an order that
   * differs from its deal on purpose (a full payment net of the one-time fee refund,
   * rounding) keeps that difference. $deal must already hold the new values.
   * Returns false when the order is shared with another deal and was left alone.
   */
  public function syncPaymentDealOrder(Deal $deal, float $oldAmount): bool
  {
    $newAmount = (float) ($deal->amount ?? 0);

    return $this->moveOrder(
      $deal,
      (bool) $deal->cash,
      substr((string) $deal->date, 0, 10),
      fn (Order $order) => round((float) $order->amount + $newAmount - $oldAmount, 2)
    );
  }

  /**
   * DE-4 (owner decision 2026-12-18): a payment deal's new date carries over to what
   * the payment posted: its journal lines and their transactions, payment entries,
   * history, contract amount history, deal actions and the payments rows the payment
   * itself created (penalty / partial / full). Schedule rows (type regular) keep their
   * due dates, and amounts (interest, penalty) are not recalculated for the new date.
   */
  public function movePaymentDealDate(Deal $deal, string $date): void
  {
    $journalIds = DocumentJournal::where('deal_id', $deal->id)->pluck('id');
    DocumentJournal::whereIn('id', $journalIds)->update(['date' => $date]);
    Transaction::where('transactionable_type', DocumentJournal::class)
      ->whereIn('transactionable_id', $journalIds)
      ->update(['date' => $date]);

    \App\Models\PaymentEntry::where('deal_id', $deal->id)->update(['date' => $date]);
    ContractAmountHistory::where('deal_id', $deal->id)->update(['date' => $date]);
    if ($deal->history_id) {
      History::whereKey($deal->history_id)->update(['date' => $date]);
    }

    DealAction::where('deal_id', $deal->id)->update(['date' => $date]);
    $ownRowIds = DealAction::where('deal_id', $deal->id)
      ->where('actionable_type', Payment::class)
      ->pluck('actionable_id');
    Payment::withTrashed()->whereIn('id', $ownRowIds)
      ->whereIn('type', ['penalty', 'partial', 'full'])
      ->update(['date' => $date]);
    if ($deal->payment_id) {
      Payment::withTrashed()->whereKey($deal->payment_id)
        ->whereIn('type', ['penalty', 'partial', 'full'])
        ->update(['date' => $date]);
    }
  }

  private function moveOrder(Deal $deal, bool $cash, string $date, callable $amountFor): bool
  {
    if (!$deal->order_id) {
      return true;
    }

    $order = Order::find($deal->order_id);
    if (!$order) {
      return true;
    }

    // An order that more than one live deal points at is not this deal's alone:
    // writing one deal's amount/date onto it would corrupt the other.
    $sharedWith = Deal::where('order_id', $deal->order_id)->whereKeyNot($deal->id)->exists();
    if ($sharedWith) {
      $amount = round((float) $amountFor($order), 2);
      $unchanged = abs($amount - (float) $order->amount) < 0.005
        && (bool) $order->cash === $cash
        && substr((string) $order->date, 0, 10) === $date;

      return $unchanged;
    }

    $amount = $amountFor($order);
    $cashChanged = (bool) $order->cash !== $cash;

    // Date or cash/bank side changed: the order moves to its new date's place in its
    // series and later numbers shift (DocumentNumberService::placeOrder).
    app(DocumentNumberService::class)->placeOrder($order, $date, $cash);

    $updates = ['amount' => $amount];
    if ($cashChanged) {
      // The old-style number (12 / Ա12) has a cash and a bank counter too.
      $updates['order'] = $this->getOrder($cash, $order->type);
    }
    $order->update($updates);

    return true;
  }

  private function syncHistory(Deal $deal, float $amount, float $interest, float $penalty, string $date): void
  {
    if (!$deal->history_id) {
      return;
    }

    History::where('id', $deal->history_id)->update([
      'amount' => $amount,
      'interest_amount' => $interest,
      'penalty' => $penalty,
      'date' => $date,
    ]);
  }

  private function syncRelatedDates(Deal $deal, string $date): void
  {
    if (in_array($deal->filter_type, self::PAYMENT_FILTER_TYPES, true)) {
      DealAction::where('deal_id', $deal->id)->update(['date' => $date]);

      DealAction::where('deal_id', $deal->id)->each(function (DealAction $dealAction) use ($date) {
        if ($dealAction->actionable) {
          $dealAction->actionable->update(['date' => $date]);
        }
      });

      ContractAmountHistory::where('deal_id', $deal->id)->update(['date' => $date]);
    }
  }

  private function syncAccounting(Deal $deal, float $interest, float $principal, float $penalty, bool $cash): void
  {
    $journals = DocumentJournal::where('deal_id', $deal->id)->get();
    $totalAmount = (float) $deal->fresh()->amount;
    $classification = $this->resolveContractClassificationName($deal->contract_id);

    $splitTargets = [
      DocumentJournal::PAY_INTEREST_AMOUNT => $interest,
      DocumentJournal::PAY_MOTHER_AMOUNT => $principal,
      DocumentJournal::PAY_MOTHER_AMOUNT_CASH => $principal,
      DocumentJournal::PAY_PENALTY_AMOUNT => $penalty,
      DocumentJournal::RECOVERY_INTEREST => $interest,
      DocumentJournal::RECOVERY_PRINCIPAL => $principal,
    ];

    $handledTypes = array_keys($splitTargets);

    foreach ($splitTargets as $documentType => $targetTotal) {
      $group = $journals->where('document_type', $documentType)->sortBy('id')->values();
      if ($group->isEmpty()) {
        continue;
      }

      $amounts = $this->sequentialJournalAmounts($group, (float) $targetTotal);
      foreach ($group as $index => $journal) {
        $newAmount = $amounts[$index] ?? 0.0;
        $this->applyJournalAmountUpdate($deal, $journal, $newAmount, $cash, $deal->date, $classification);
      }
    }

    foreach ($journals as $journal) {
      if (in_array($journal->document_type, $handledTypes, true)) {
        continue;
      }

      // For unsupported document types, keep amount as-is and only sync date/cash/accounts.
      $this->applyJournalMetadataUpdate($deal, $journal, $cash, $deal->date, $classification);
    }
  }

  /**
   * When several journal lines share one economic total (e.g. makePayment + partial mother posting),
   * reallocate the new total in row order:
   * - Decrease: take from the smallest amount line first until it hits zero, then the next smallest, etc.
   * - Increase: add the full increase to the smallest amount line first (lower id breaks ties),
   *   matching the reverse of decreases (same sort order as reductions).
   *
   * Returned amounts are in the same order as $journals.
   *
   * @param  \Illuminate\Support\Collection<int, DocumentJournal>  $journals
   * @return list<float>
   */
  private function sequentialJournalAmounts($journals, float $targetTotal): array
  {
    $count = $journals->count();
    if ($count === 0) {
      return [];
    }

    if ($count === 1) {
      return [$targetTotal];
    }

    $rowKey = static function (DocumentJournal $j): string {
      return $j->id !== null ? 'id:' . (string) (int) $j->id : 'obj:' . spl_object_id($j);
    };

    $newByKey = [];
    foreach ($journals as $j) {
      $newByKey[$rowKey($j)] = max(0.0, (float) ($j->amount_amd ?? 0));
    }

    $sumOld = array_sum($newByKey);

    if ($targetTotal <= $sumOld + 1e-9) {
      $toRemove = $sumOld - $targetTotal;
      $sorted = $journals->sort(function (DocumentJournal $a, DocumentJournal $b) {
        $av = (float) ($a->amount_amd ?? 0);
        $bv = (float) ($b->amount_amd ?? 0);
        if (abs($av - $bv) > 1e-9) {
          return $av <=> $bv;
        }

        return ((int) ($a->id ?? 0)) <=> ((int) ($b->id ?? 0));
      })->values();

      foreach ($sorted as $journal) {
        if ($toRemove <= 1e-9) {
          break;
        }
        $k = $rowKey($journal);
        $current = $newByKey[$k];
        $removable = min($current, $toRemove);
        $newByKey[$k] = $current - $removable;
        $toRemove -= $removable;
      }
    } else {
      $toAdd = $targetTotal - $sumOld;
      $sortedAsc = $journals->sort(function (DocumentJournal $a, DocumentJournal $b) {
        $av = (float) ($a->amount_amd ?? 0);
        $bv = (float) ($b->amount_amd ?? 0);
        if (abs($av - $bv) > 1e-9) {
          return $av <=> $bv;
        }

        return ((int) ($a->id ?? 0)) <=> ((int) ($b->id ?? 0));
      })->values();

      $smallest = $sortedAsc->first();
      $newByKey[$rowKey($smallest)] += $toAdd;
    }

    return $journals->map(fn (DocumentJournal $j) => $newByKey[$rowKey($j)])->values()->all();
  }

  private function applyJournalAmountUpdate(
    Deal $deal,
    DocumentJournal $journal,
    float $amountAmd,
    bool $cash,
    string $date,
    ?string $classification = null
  ): void
  {
    $journalUpdates = [
      'amount_amd' => $amountAmd,
      'cash' => $cash,
      'date' => $date,
    ];

    $rule = $this->resolvePostingRuleForJournal($deal, $journal->document_type, $cash, $classification);
    if ($rule) {
      $journalUpdates['debit_account_id'] = $rule->debit_account_id;
      $journalUpdates['credit_account_id'] = $rule->credit_account_id;
    }

    $journal->update($journalUpdates);

    $transactionUpdates = [
      'amount_amd' => $amountAmd,
      'date' => $date,
    ];

    if ($rule) {
      $transactionUpdates['debit_account_id'] = $rule->debit_account_id;
      $transactionUpdates['credit_account_id'] = $rule->credit_account_id;
    }

    Transaction::where('transactionable_type', DocumentJournal::class)
      ->where('transactionable_id', $journal->id)
      ->update($transactionUpdates);
  }

  private function applyJournalMetadataUpdate(
    Deal $deal,
    DocumentJournal $journal,
    bool $cash,
    string $date,
    ?string $classification = null
  ): void
  {
    $journalUpdates = [
      'cash' => $cash,
      'date' => $date,
    ];

    $transactionUpdates = [
      'date' => $date,
    ];

    $rule = $this->resolvePostingRuleForJournal($deal, $journal->document_type, $cash, $classification);
    if ($rule) {
      $journalUpdates['debit_account_id'] = $rule->debit_account_id;
      $journalUpdates['credit_account_id'] = $rule->credit_account_id;
      $transactionUpdates['debit_account_id'] = $rule->debit_account_id;
      $transactionUpdates['credit_account_id'] = $rule->credit_account_id;
    }

    $journal->update($journalUpdates);
    Transaction::where('transactionable_type', DocumentJournal::class)
      ->where('transactionable_id', $journal->id)
      ->update($transactionUpdates);
  }

  private function resolvePostingRuleForJournal(
    Deal $deal,
    ?string $documentType,
    bool $cash,
    ?string $classification = null
  ): ?PostingRule
  {
    if (!$deal->contract_id) {
      return null;
    }
    $classification = $classification ?? $this->resolveContractClassificationName($deal->contract_id);

    $eventFilter = match ($documentType) {
      // LP-7: the loss interest has a bank and a cash rule.
      DocumentJournal::PAY_INTEREST_AMOUNT => $classification === 'loss'
        ? ($cash ? 'pay_interest_amount_loss_cash' : 'pay_interest_amount_loss')
        : ($cash ? 'pay_interest_amount_cash' : 'pay_interest_amount'),
      // LP-6: a loss client's principal is income (Cr 63015), as in makePayment().
      DocumentJournal::PAY_MOTHER_AMOUNT,
      DocumentJournal::PAY_MOTHER_AMOUNT_CASH => $classification === 'loss'
        ? ($cash ? 'pay_principal_loss_cash' : 'pay_principal_loss')
        : ($cash ? 'pay_mother_amount_cash' : 'pay_mother_amount'),
      // LP-2: the loss penalty has a bank and a cash rule, like interest.
      DocumentJournal::PAY_PENALTY_AMOUNT => $classification === 'loss'
        ? ($cash ? 'pay_penalty_amount_loss_cash' : 'pay_penalty_amount_loss')
        : ($cash ? 'pay_penalty_amount_cash' : 'pay_penalty_amount'),
      DocumentJournal::RECOVERY_PRINCIPAL => 'recovery_principal',
      DocumentJournal::RECOVERY_INTEREST => 'recovery_interest',
      default => null,
    };

    if (!$eventFilter) {
      return null;
    }

    return PostingRule::where('business_event_filter', $eventFilter)->first();
  }

  private function resolveContractClassificationName(?int $contractId): ?string
  {
    if (!$contractId) {
      return null;
    }

    // LP-9: a written-off loan keeps the loss rules after the client leaves loss.
    return Contract::query()
      ->where('id', $contractId)
      ->with('client.classification:id,name')
      ->first()
      ?->postingClass();
  }

  private function journalAmountForType(?string $documentType, float $interest, float $principal, float $penalty, float $totalAmount): ?float
  {
    return match ($documentType) {
      DocumentJournal::PAY_INTEREST_AMOUNT => $interest,
      DocumentJournal::PAY_MOTHER_AMOUNT => $principal,
      DocumentJournal::PAY_PENALTY_AMOUNT => $penalty,
      default => $totalAmount,
    };
  }

  private function syncContract(
    Deal $deal,
    float $oldInterest,
    float $oldPenalty,
    float $oldPrincipal,
    float $newInterest,
    float $newPenalty,
    float $newPrincipal
  ): void {
    if (!$deal->contract_id) {
      return;
    }

    $contract = Contract::find($deal->contract_id);
    if (!$contract) {
      return;
    }

    $deltaInterest = $newInterest - $oldInterest;
    $deltaPenalty = $newPenalty - $oldPenalty;
    $deltaPrincipal = $newPrincipal - $oldPrincipal;

    if ($deltaInterest != 0) {
      $contract->collected = max(0, (float) ($contract->collected ?? 0) + $deltaInterest);
    }

    if ($deltaPrincipal != 0) {
      $contract->left = max(0, (float) ($contract->left ?? 0) - $deltaPrincipal);
      if ($contract->payment_type === 'amortized') {
        $contract->provided_amount = max(0, (float) ($contract->provided_amount ?? 0) - $deltaPrincipal);
      }
    }

    if ($deltaPenalty != 0) {
      $contract->penalty_amount = max(0, (float) ($contract->penalty_amount ?? 0) - $deltaPenalty);
    }

    $contract->save();
  }

  private function syncDealActions(
    Deal $deal,
    float $amount,
    float $interest,
    float $principal,
    float $penalty,
    string $date
  ): void {
    $regularActions = DealAction::where('deal_id', $deal->id)
      ->where('type', 'regular')
      ->get();
    $oldRegularTotal = (float) $regularActions->sum('amount');

    DealAction::where('deal_id', $deal->id)->each(function (DealAction $action) use (
      $amount,
      $interest,
      $principal,
      $penalty,
      $date,
      $regularActions,
      $oldRegularTotal
    ) {
      $updates = ['date' => $date];

      if ($action->type === 'penalty') {
        $updates['amount'] = $penalty;
      } elseif ($action->type === 'regular') {
        if ($oldRegularTotal > 0) {
          $updates['amount'] = $principal * ((float) $action->amount / $oldRegularTotal);
        } elseif ($regularActions->count() > 0) {
          $updates['amount'] = $principal / $regularActions->count();
        } else {
          $updates['amount'] = max(0, $amount - $interest - $penalty);
        }
      } elseif ($action->type === 'partial') {
        $updates['amount'] = $principal;
      }

      $action->update($updates);
    });
  }


  private function syncPayment(
    Deal $deal,
    float $amount,
    float $interest,
    float $principal,
    float $penalty,
    string $date,
    bool $cash
  ): void {
    if ($deal->payment_id) {
      Payment::whereKey($deal->payment_id)->update([
        'interest_payment' => $interest,
        'principal_payment' => $principal,
        'paid' => $amount,
        'amount' => $amount,
        'date' => $date,
        'cash' => $cash,
      ]);
    }

    $regularActions = DealAction::where('deal_id', $deal->id)->where('type', 'regular')->get();
    $oldRegularTotal = (float) $regularActions->sum('amount');

    DealAction::where('deal_id', $deal->id)->with('actionable')->each(function (DealAction $action) use (
      $amount,
      $interest,
      $principal,
      $penalty,
      $date,
      $cash,
      $regularActions,
      $oldRegularTotal
    ) {
      if (!($action->actionable instanceof Payment)) {
        return;
      }

      $updates = ['date' => $date, 'cash' => $cash];

      if ($action->type === 'penalty') {
        $updates['paid'] = $penalty;
        $updates['penalty'] = $penalty;
      } elseif ($action->type === 'regular') {
        $share = $oldRegularTotal > 0
          ? $principal * ((float) $action->amount / $oldRegularTotal)
          : ($regularActions->count() > 0 ? $principal / $regularActions->count() : $principal);
        $updates['principal_payment'] = $share;
        $updates['paid'] = $share;
        $interestShare = $regularActions->count() > 0 ? $interest / $regularActions->count() : $interest;
        $updates['interest_payment'] = $interestShare;
      } elseif ($action->type === 'partial') {
        $updates['principal_payment'] = $principal;
        $updates['interest_payment'] = $interest;
        $updates['paid'] = $amount;
      }

      $action->actionable->update($updates);
    });
  }

  public function previewUpdate(int $dealId, array $proposed): array
  {
    $deal = Deal::with(['contract.client.classification'])->findOrFail($dealId);

    $oldAmount = (float) ($deal->amount ?? 0);
    $oldInterest = (float) ($deal->interest_amount ?? 0);
    $oldPenalty = (float) ($deal->penalty ?? 0);
    $oldCash = (bool) $deal->cash;
    $oldDate = (string) $deal->date;

    $newAmount = (float) ($proposed['amount'] ?? $oldAmount);
    $newInterest = (float) ($proposed['interest_amount'] ?? $oldInterest);
    $newPenalty = (float) ($proposed['penalty'] ?? $oldPenalty);
    $newCash = array_key_exists('cash', $proposed) ? (bool) $proposed['cash'] : $oldCash;
    $newDate = (string) ($proposed['date'] ?? $oldDate);

    $oldPrincipal = $this->resolvePrincipal($deal, $oldAmount, $oldInterest, $oldPenalty);
    $newPrincipal = array_key_exists('principal_amount', $proposed) && $proposed['principal_amount'] !== null
      ? (float) $proposed['principal_amount']
      : $this->resolvePrincipal($deal, $newAmount, $newInterest, $newPenalty);

    $availableScopes = [];
    $diffs = [
      'deal' => $this->diffRow([
        'amount' => $oldAmount,
        'interest_amount' => $oldInterest,
        'penalty' => $oldPenalty,
        'principal_amount' => $oldPrincipal,
        'cash' => $oldCash,
        'date' => $oldDate,
      ], [
        'amount' => $newAmount,
        'interest_amount' => $newInterest,
        'penalty' => $newPenalty,
        'principal_amount' => $newPrincipal,
        'cash' => $newCash,
        'date' => $newDate,
      ]),
    ];

    if ($deal->pawnshop_id && ($oldAmount != $newAmount || $oldCash !== $newCash)) {
      $availableScopes[] = 'pawnshop';
      $pawnshop = Pawnshop::find($deal->pawnshop_id);
      if ($pawnshop) {
        $diffs['pawnshop'] = $this->diffRow(
          ['cashbox' => $pawnshop->cashbox, 'bank_cashbox' => $pawnshop->bank_cashbox],
          ['cashbox' => $pawnshop->cashbox, 'bank_cashbox' => $pawnshop->bank_cashbox, 'note' => 'Cashbox adjusted on save']
        );
      }
    }

    if ($deal->order_id || $deal->history_id) {
      $availableScopes[] = 'order_history';
      if ($deal->order_id) {
        $order = Order::find($deal->order_id);
        if ($order) {
          $diffs['order'] = $this->diffRow(
            ['amount' => $order->amount, 'cash' => $order->cash, 'date' => $order->date],
            ['amount' => $newAmount, 'cash' => $newCash, 'date' => $newDate]
          );
        }
      }
      if ($deal->history_id) {
        $history = History::find($deal->history_id);
        if ($history) {
          $diffs['history'] = $this->diffRow(
            ['amount' => $history->amount, 'interest_amount' => $history->interest_amount, 'penalty' => $history->penalty, 'date' => $history->date],
            ['amount' => $newAmount, 'interest_amount' => $newInterest, 'penalty' => $newPenalty, 'date' => $newDate]
          );
        }
      }
    }

    if ($deal->contract_id && in_array($deal->filter_type, self::PAYMENT_FILTER_TYPES, true)) {
      $availableScopes[] = 'contract';
      $contract = Contract::find($deal->contract_id);
      if ($contract) {
        $after = [
          'left' => max(0, (float) ($contract->left ?? 0) - ($newPrincipal - $oldPrincipal)),
          'collected' => max(0, (float) ($contract->collected ?? 0) + ($newInterest - $oldInterest)),
          'penalty_amount' => max(0, (float) ($contract->penalty_amount ?? 0) - ($newPenalty - $oldPenalty)),
        ];
        if ($contract->payment_type === 'amortized') {
          $after['provided_amount'] = max(0, (float) ($contract->provided_amount ?? 0) - ($newPrincipal - $oldPrincipal));
        }
        $diffs['contract'] = $this->diffRow([
          'left' => $contract->left,
          'collected' => $contract->collected,
          'penalty_amount' => $contract->penalty_amount,
          'provided_amount' => $contract->provided_amount,
        ], $after);
      }
    }

    $journals = DocumentJournal::where('deal_id', $deal->id)->get();
    if ($journals->isNotEmpty()) {
      $availableScopes[] = 'documents_journal';
      $availableScopes[] = 'transactions';
      $classification = $this->resolveContractClassificationName($deal->contract_id);
      $journalDiffs = [];
      $transactionDiffs = [];
      $splitTargets = [
        DocumentJournal::PAY_INTEREST_AMOUNT => $newInterest,
        DocumentJournal::PAY_MOTHER_AMOUNT => $newPrincipal,
        DocumentJournal::PAY_MOTHER_AMOUNT_CASH => $newPrincipal,
        DocumentJournal::PAY_PENALTY_AMOUNT => $newPenalty,
        DocumentJournal::RECOVERY_INTEREST => $newInterest,
        DocumentJournal::RECOVERY_PRINCIPAL => $newPrincipal,
      ];
      $handledTypes = array_keys($splitTargets);

      foreach ($splitTargets as $documentType => $targetTotal) {
        $group = $journals->where('document_type', $documentType)->sortBy('id')->values();
        if ($group->isEmpty()) {
          continue;
        }
        $amounts = $this->sequentialJournalAmounts($group, (float) $targetTotal);
        foreach ($group as $index => $journal) {
          $newJournalAmount = $amounts[$index] ?? 0.0;
          $rule = $this->resolvePostingRuleForJournal($deal, $journal->document_type, $newCash, $classification);
          $journalDiffs[] = [
            'id' => $journal->id,
            'document_type' => $journal->document_type,
            'changes' => $this->diffRow(
              ['amount_amd' => $journal->amount_amd, 'cash' => $journal->cash, 'date' => $journal->date],
              [
                'amount_amd' => $newJournalAmount,
                'cash' => $newCash,
                'date' => $newDate,
                'debit_account_id' => $rule?->debit_account_id ?? $journal->debit_account_id,
                'credit_account_id' => $rule?->credit_account_id ?? $journal->credit_account_id,
              ]
            ),
          ];
          $txn = Transaction::where('transactionable_type', DocumentJournal::class)
            ->where('transactionable_id', $journal->id)->first();
          if ($txn) {
            $transactionDiffs[] = [
              'id' => $txn->id,
              'journal_id' => $journal->id,
              'changes' => $this->diffRow(
                ['amount_amd' => $txn->amount_amd, 'date' => $txn->date, 'debit_account_id' => $txn->debit_account_id, 'credit_account_id' => $txn->credit_account_id],
                [
                  'amount_amd' => $newJournalAmount,
                  'date' => $newDate,
                  'debit_account_id' => $rule?->debit_account_id ?? $txn->debit_account_id,
                  'credit_account_id' => $rule?->credit_account_id ?? $txn->credit_account_id,
                ]
              ),
            ];
          }
        }
      }

      foreach ($journals as $journal) {
        if (in_array($journal->document_type, $handledTypes, true)) {
          continue;
        }
        $rule = $this->resolvePostingRuleForJournal($deal, $journal->document_type, $newCash, $classification);
        $journalDiffs[] = [
          'id' => $journal->id,
          'document_type' => $journal->document_type,
          'changes' => $this->diffRow(
            ['cash' => $journal->cash, 'date' => $journal->date],
            [
              'cash' => $newCash,
              'date' => $newDate,
              'debit_account_id' => $rule?->debit_account_id ?? $journal->debit_account_id,
              'credit_account_id' => $rule?->credit_account_id ?? $journal->credit_account_id,
            ]
          ),
        ];
      }

      $diffs['documents_journal'] = $journalDiffs;
      $diffs['transactions'] = $transactionDiffs;
    }

    if (DealAction::where('deal_id', $deal->id)->exists()) {
      $availableScopes[] = 'deal_actions';
    }

    if ($deal->payment_id || DealAction::where('deal_id', $deal->id)->where('actionable_type', Payment::class)->exists()) {
      $availableScopes[] = 'payments';
      $paymentDiffs = [];
      if ($deal->payment_id) {
        $p = Payment::find($deal->payment_id);
        if ($p) {
          $paymentDiffs[] = [
            'id' => $p->id,
            'changes' => $this->diffRow(
              ['interest_payment' => $p->interest_payment, 'principal_payment' => $p->principal_payment, 'paid' => $p->paid, 'date' => $p->date],
              ['interest_payment' => $newInterest, 'principal_payment' => $newPrincipal, 'paid' => $newAmount, 'date' => $newDate]
            ),
          ];
        }
      }
      $diffs['payments'] = $paymentDiffs;
    }

    return [
      'deal_id' => $deal->id,
      'available_scopes' => array_values(array_unique($availableScopes)),
      'default_scopes' => $this->defaultScopesForDeal($deal, $availableScopes),
      'diffs' => $diffs,
    ];
  }

  private function defaultScopesForDeal(Deal $deal, array $availableScopes): array
  {
    $defaults = [];
    foreach ($availableScopes as $scope) {
      if ($scope === 'pawnshop') {
        continue;
      }
      $defaults[$scope] = true;
    }
    if (in_array('documents_journal', $availableScopes, true)) {
      $defaults['documents_journal'] = true;
      $defaults['transactions'] = true;
    }
    if (in_array($deal->filter_type, self::PAYMENT_FILTER_TYPES, true)) {
      if (in_array('payments', $availableScopes, true)) {
        $defaults['payments'] = true;
      }
      if (in_array('contract', $availableScopes, true)) {
        $defaults['contract'] = true;
      }
      if (in_array('deal_actions', $availableScopes, true)) {
        $defaults['deal_actions'] = true;
      }
    }
    return $defaults;
  }

  private function diffRow(array $before, array $after): array
  {
    $fields = [];
    foreach ($after as $key => $newVal) {
      $oldVal = $before[$key] ?? null;
      if ($oldVal != $newVal) {
        $fields[] = ['field' => $key, 'before' => $oldVal, 'after' => $newVal];
      }
    }
    return ['before' => $before, 'after' => $after, 'fields' => $fields];
  }


}
