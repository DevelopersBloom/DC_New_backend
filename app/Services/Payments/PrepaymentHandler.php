<?php

namespace App\Services\Payments;

use App\Models\Payment;
use App\Models\PaymentEntry;
use App\Models\Prepayment;
use App\Services\PrepaymentService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;


class PrepaymentHandler
{
    public function __construct(
        protected PrepaymentService      $prepaymentService,
        protected PaymentEntryRecorder   $recorder,
        protected PaymentDateClassifier  $dateClassifier,
        protected ScheduledPaymentHandler $scheduledHandler,
    ) {}

    /**
     * Process one amortized installment under the prepayment mechanism.
     *
     * Interest is computed first (up to the scheduled interest_payment for this row),
     * then principal (up to the scheduled principal_payment). If paid before the due
     * date, only the interest actually accrued by the payment date (balance × elapsed
     * days × daily rate) is settled normally — the rest of the scheduled interest for
     * this row, plus the principal, go into the Prepayment record instead of posting
     * to the interest/loan accounts (→ liability account 39920). Any cash left over
     * beyond what this row needs is folded into the same record as partial_amount —
     * an undifferentiated amount not yet tied to a future installment — for the 39920
     * bookkeeping/registration side (unchanged). Unlike principal/deferred interest
     * above, though, that overpaid cash isn't tied to this row's due date: it reduces
     * the contract balance and upcoming installments' principal (with interest
     * recalculated) immediately, right here at payment time.
     */
    public function handle(
        $contract, $payment, $payer, $cash, $deal_id,
        float $amount, float $interestAmount, ?string $date, float $balanceBefore
    ): array {
        $remainingAmount         = $amount;
        $remainingInterestAmount = $interestAmount;
        // ── Pay scheduled interest first ────────────────────────────────────
        $alreadyPaidInterest   = (float) $payment->entries()->sum('interest_amount');
        $remainingInterestPlan = max(0, (float) $payment->interest_payment - $alreadyPaidInterest);
        $paidInterest          = min($remainingInterestPlan, $remainingAmount);
        $remainingInterestAmount -= $paidInterest;
        $remainingAmount         -= $paidInterest;
        // ── Pay scheduled principal ─────────────────────────────────────────
        $alreadyPaidPrincipal = (float) $payment->entries()->sum('principal_amount');
        $remainingPrincipal   = max(0, (float) ($payment->principal_payment ?? 0) - $alreadyPaidPrincipal);
        $paidPrincipal        = min($remainingAmount, $remainingPrincipal);
        $remainingAmount     -= $paidPrincipal;

        // Reduce loan balance immediately (prepayment commits the principal reduction)
//        if ($paidPrincipal > 0) {
//            $contract->left            = max(0, $contract->left - $paidPrincipal);
//            $contract->provided_amount = max(0, $contract->provided_amount - $paidPrincipal);
//        }
        // ── Record entry (complete or partial) ──────────────────────────────
        $totalPaid    = $paidInterest + $paidPrincipal;
        $alreadyPaid  = (float) $payment->entries()->sum('amount');
        $balanceAfter = (float) $contract->provided_amount;

        if ($alreadyPaid + $totalPaid >= (float) $payment->amount - 0.01) {
            $this->recorder->completePayment(
                $payment, $payer, $cash, $contract->id, $deal_id,
                $paidPrincipal, $paidInterest, $date, $balanceBefore, $balanceAfter, $totalPaid
            );
        } else {
            $this->recorder->partiallyCompletePayment(
                $payment, $totalPaid, $deal_id, [],
                $paidPrincipal, $paidInterest, $date, $balanceBefore, $balanceAfter
            );
        }

        // ── Before due date → only the accrued-to-date interest is recognized now;
        //    the not-yet-accrued remainder of this row's interest, plus principal,
        //    go into the Prepayment record instead (→ account 39920) ─────────────
        $timing = $this->dateClassifier->classifyAgainstDueDate($payment->to_date ?? $payment->date, $date);
        $now    = $date
            ? Carbon::parse($date, 'Asia/Yerevan')->startOfDay()
            : Carbon::now('Asia/Yerevan')->startOfDay();

        $prepaymentPrincipal = 0;
        $deferredInterest    = 0;
        if ($timing === PaymentDateClassifier::SOONER) {
            $from        = Carbon::parse($payment->from_date)->startOfDay();
            $elapsedDays = max(0, $from->diffInDays($now));
            $rate        = (float) $contract->interest_rate;

            // B20 (Q6): only what has accrued and is not yet taken as income.
            $accruedInterest  = min($paidInterest, self::accruedNotYetRecognized(
                $contract->id, $payment, $alreadyPaidInterest, $balanceBefore * $elapsedDays * $rate / 100
            ));
            $deferredInterest = $paidInterest - $accruedInterest;
            // Only the accrued-to-date portion is posted as a real interest payment;
            // the deferred remainder goes into the bucket below.
            $paidInterest    = $accruedInterest;
            // Cash beyond what this row needs also waits in the bucket, as a lump
            // partial_amount — not yet assigned to a specific future installment.
            $partialAmount   = $remainingAmount;
            if ($paidPrincipal > 0 || $deferredInterest > 0 || $partialAmount > 0) {
                $this->prepaymentService->createSingle(
                    $contract->id, $payment->id, $deal_id,
                    $paidPrincipal, $deferredInterest, $partialAmount, $payment->to_date, (bool) $cash
                );
                // Everything that went into the Prepayment record (principal + deferred
                // interest + partial — i.e. sum(prepayment.amount)) is posted to the
                // liability account (39920) via document_journal; only $paidInterest
                // (accrued) is posted separately as a normal interest payment.
                $prepaymentPrincipal = $paidPrincipal + $deferredInterest + $partialAmount;
                $paidPrincipal       = 0;
                // $partialAmount (== $remainingAmount) was just booked into the Prepayment
                // record above. It must not also be reported back as still-unspent cash —
                // otherwise the caller's post-loop leftover handling (applyRemaining) applies
                // this same cash a second time, double-counting it into prepayment_principal.
                $remainingAmount     = 0;


                if ($partialAmount > 0) {
//                    $contract->left            = max(0, $contract->left - $partialAmount);
//                    $contract->provided_amount = max(0, $contract->provided_amount - $partialAmount);


                    $this->applyRemaining(
                        $contract, $partialAmount, $payer, $cash, $deal_id, $date, [$payment->id]
                    );

                    $futurePayments = Payment::where('contract_id', $contract->id)
                        ->where('type', 'regular')
                        ->where('status', 'initial')
                        ->where('id', '!=', $payment->id)
                        ->orderBy('date', 'asc')
                        ->get();

                    if ($futurePayments->isNotEmpty()) {
                        $this->scheduledHandler->recalculateInterest($contract, $futurePayments, $date, [], $timing);
                    }
                }
            }
        }
        return [
            'interest_amount'      => $paidInterest,
            'principal_amount'     => $paidPrincipal,
            'prepayment_principal' => $prepaymentPrincipal,
            // Interest-only slice of prepayment_principal above (the rest is principal + partial),
            // kept separate so callers can record the deal's own principal/interest split without
            // touching prepayment_principal, which still carries the full bucket total posted to 39920.
            'prepayment_interest'  => $deferredInterest,
            'amount'               => $remainingAmount,
        ];
    }

    /**
     * B20 (Q6): interest accrued on $payment's period up to the payment date that has
     * not been taken as income yet. Interest already entered on the row was income,
     * except the part an earlier early payment deferred into this row's bucket (it
     * becomes income on the due date). Without this, a second early payment in the
     * same period took the accrued interest as income again.
     */
    public static function accruedNotYetRecognized(int $contractId, $payment, float $alreadyPaidInterest, float $accruedToDate): float
    {
        $deferred = (float) Prepayment::where('contract_id', $contractId)
            ->where('due_date', $payment->to_date ?? $payment->date)
            ->where('status', 'unpaid')
            ->sum('interest_amount');

        return max(0.0, $accruedToDate - max(0.0, $alreadyPaidInterest - $deferred));
    }

    /**
     * Prepayment mode: apply leftover cash to upcoming installments.
     *
     * Walks future payment rows in ascending date order and writes a PaymentEntry
     * covering interest + principal for each row, so subsequent calls see the covered
     * amounts — but the loan balance (contract->left / provided_amount) is NOT reduced
     * and no Prepayment ledger record is created; the row's principal/interest are only
     * marked as paid in payment_entries.
     *
     * @param  int[]  $alreadyProcessedIds  IDs of rows already handled in the main loop (skip them)
     * @return float  Total interest + principal covered this way
     */
    public function applyRemaining(
        $contract, float $remaining, $payer, $cash, ?int $dealId,
        ?string $date, array $alreadyProcessedIds
    ): float {
        $totalPrepaid = 0;

        $futurePayments = Payment::where('contract_id', $contract->id)
            ->where('type', 'regular')
            ->where('status', 'initial')
            ->whereNotIn('id', $alreadyProcessedIds)
            ->orderBy('date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        foreach ($futurePayments as $row) {
            if ($remaining <= 0) break;

            $timing = $this->dateClassifier->classifyAgainstDueDate($row->to_date ?? $row->date, $date);
            if ($timing !== PaymentDateClassifier::SOONER) continue; // only rows whose due date is still ahead

//            $alreadyPaidInterest = (float) $row->entries()->sum('interest_amount');
//            $remainingInterest   = max(0, (float) $row->interest_payment - $alreadyPaidInterest);
//            $paidInterestPart    = min($remaining, $remainingInterest);

            $alreadyPaidPrincipal = (float) $row->entries()->sum('principal_amount');
            $remainingPrincipal   = max(0, (float) ($row->principal_payment ?? 0) - $alreadyPaidPrincipal);
//            $paidPrincipalPart    = min($remaining - $paidInterestPart, $remainingPrincipal);
            $paidPrincipalPart    = min($remaining, $remainingPrincipal);

            $toPrepay =  $paidPrincipalPart;
            if ($toPrepay <= 0) continue;

            $remaining    -= $toPrepay;
            $totalPrepaid += $toPrepay;

            // Loan balance is NOT reduced here — only the entry is recorded.
            $balanceBefore = (float) $contract->provided_amount;
            $balanceAfter  = $balanceBefore;
            // Record an entry so future calls see the covered interest/principal
            PaymentEntry::create([
                'payment_id'       => $row->id,
                'contract_id'      => $contract->id,
                'deal_id'          => $dealId,
                'pawnshop_id'      => auth()->user()->pawnshop_id ?? 1,
                'user_id'          => auth()->id() ?? 1,
                'reference'        => Str::uuid(),
                'amount'           => $toPrepay,
                'principal_amount' => $paidPrincipalPart,
                'interest_amount'  => 0,
                'penalty_amount'   => 0,
                'balance_before'   => $balanceBefore,
                'balance_after'    => $balanceAfter,
                'document_type'    => 'prepayment_payment',
                'date'             => $date ?? Carbon::now()->format('Y-m-d'),
                'cash'             => $cash ?? false,
            ]);
        }

        return $totalPrepaid;
    }
}

//
//namespace App\Services\Payments;
//
//use App\Models\Payment;
//use App\Models\PaymentEntry;
//use App\Services\PrepaymentService;
//use Illuminate\Support\Carbon;
//use Illuminate\Support\Str;
//
//
//class PrepaymentHandler
//{
//    public function __construct(
//        protected PrepaymentService     $prepaymentService,
//        protected PaymentEntryRecorder  $recorder,
//        protected PaymentDateClassifier $dateClassifier,
//    )
//    {
//    }
//
//    /**
//     * Process one amortized installment under the prepayment mechanism.
//     *
//     * Interest is computed first (up to the scheduled interest_payment for this row),
//     * then principal (up to the scheduled principal_payment). If paid before the due
//     * date, only the interest actually accrued by the payment date (balance × elapsed
//     * days × daily rate) is settled normally — the rest of the scheduled interest for
//     * this row, plus the principal, go into the Prepayment record instead of posting
//     * to the interest/loan accounts (→ liability account 39920). Any cash left over
//     * beyond what this row needs is folded into the same record as partial_amount —
//     * an undifferentiated amount not yet tied to a future installment, to be applied
//     * (in full or in part) whenever that installment becomes due.
//     */
//    public function handle(
//        $contract, $payment, $payer, $cash, $deal_id,
//        float $amount, float $interestAmount, ?string $date, float $balanceBefore
//    ): array
//    {
//        $remainingAmount = $amount;
//        $remainingInterestAmount = $interestAmount;
//        // ── Pay scheduled interest first ────────────────────────────────────
//        $alreadyPaidInterest = (float)$payment->entries()->sum('interest_amount');
//        $remainingInterestPlan = max(0, (float)$payment->interest_payment - $alreadyPaidInterest);
//        $paidInterest = min($remainingInterestPlan, $remainingAmount);
//        $remainingInterestAmount -= $paidInterest;
//        $remainingAmount -= $paidInterest;
//        // ── Pay scheduled principal ─────────────────────────────────────────
//        $alreadyPaidPrincipal = (float)$payment->entries()->sum('principal_amount');
//        $remainingPrincipal = max(0, (float)($payment->principal_payment ?? 0) - $alreadyPaidPrincipal);
//        $paidPrincipal = min($remainingAmount, $remainingPrincipal);
//        $remainingAmount -= $paidPrincipal;
//
////        if ($paidPrincipal > 0) {
////            $contract->left            = max(0, $contract->left - $paidPrincipal);
////            $contract->provided_amount = max(0, $contract->provided_amount - $paidPrincipal);
////        }
//        $totalPaid = $paidInterest + $paidPrincipal;
//        $alreadyPaid = (float)$payment->entries()->sum('amount');
//        $balanceAfter = (float)$contract->provided_amount;
//        $isComplete = ($alreadyPaid + $totalPaid >= (float)$payment->amount - 0.01);
//
//        $timing = $this->dateClassifier->classifyAgainstDueDate($payment->to_date ?? $payment->date, $date);
//        $now = $date
//            ? Carbon::parse($date, 'Asia/Yerevan')->startOfDay()
//            : Carbon::now('Asia/Yerevan')->startOfDay();
//
//        $prepaymentPrincipal = 0;
//        $deferredInterest = 0;
//        if ($timing === PaymentDateClassifier::SOONER) {
//            $from = Carbon::parse($payment->from_date)->startOfDay();
//            $elapsedDays = max(0, $from->diffInDays($now));
//            $rate = (float)$contract->interest_rate;
//
//            $accruedInterest = min($paidInterest, $balanceBefore * $elapsedDays * $rate / 100);
//            $deferredInterest = $paidInterest - $accruedInterest;
//            $paidInterest = $accruedInterest;
//
//            $partialAmount = $remainingAmount;
//            if ($paidPrincipal > 0 || $deferredInterest > 0 || $partialAmount > 0) {
//                $bucketPrincipal = $paidPrincipal; // captured before it's zeroed below
//                $this->prepaymentService->createSingle(
//                    $contract->id, $payment->id, $deal_id,
//                    $bucketPrincipal, $deferredInterest, $partialAmount, $payment->to_date, (bool)$cash
//                );
//                $prepaymentPrincipal = $bucketPrincipal + $deferredInterest + $partialAmount;
//                $paidPrincipal = 0;
//                $remainingAmount = 0;
//
//                PaymentEntry::create([
//                    'payment_id' => $payment->id,
//                    'contract_id' => $contract->id,
//                    'deal_id' => $deal_id,
//                    'pawnshop_id' => auth()->user()->pawnshop_id ?? 1,
//                    'user_id' => auth()->id() ?? 1,
//                    'reference' => Str::uuid(),
//                    'amount' => $prepaymentPrincipal,
//                    'principal_amount' => $bucketPrincipal + $partialAmount,
//                    'interest_amount' => $deferredInterest,
//                    'penalty_amount' => 0,
//                    'balance_before' => $balanceBefore,
//                    'balance_after' => $balanceAfter,
//                    'document_type' => 'prepayment_payment',
//                    'date' => $date ?? Carbon::now()->format('Y-m-d'),
//                    'cash' => $cash ?? false,
//                ]);
//            }
//        }
//
//        $finalPaid = $paidInterest + $paidPrincipal;
//        if ($isComplete) {
//            $this->recorder->completePayment(
//                $payment, $payer, $cash, $contract->id, $deal_id,
//                $paidPrincipal, $paidInterest, $date, $balanceBefore, $balanceAfter, $finalPaid
//            );
//        } else {
//            $this->recorder->partiallyCompletePayment(
//                $payment, $finalPaid, $deal_id, [],
//                $paidPrincipal, $paidInterest, $date, $balanceBefore, $balanceAfter
//            );
//        }
//
//        return [
//            'interest_amount' => $paidInterest,
//            'principal_amount' => $paidPrincipal,
//            'prepayment_principal' => $prepaymentPrincipal,
//            'prepayment_interest' => $deferredInterest,
//            'amount' => $remainingAmount,
//        ];
//    }
//
//    /**
//     * Prepayment mode: apply leftover cash to upcoming installments.
//     *
//     * Walks future payment rows in ascending date order and writes a PaymentEntry
//     * covering interest + principal for each row, so subsequent calls see the covered
//     * amounts — but the loan balance (contract->left / provided_amount) is NOT reduced
//     * and no Prepayment ledger record is created; the row's principal/interest are only
//     * marked as paid in payment_entries.
//     *
//     * @param int[] $alreadyProcessedIds IDs of rows already handled in the main loop (skip them)
//     * @return float  Total interest + principal covered this way
//     */
//    public function applyRemaining(
//        $contract, float $remaining, $payer, $cash, ?int $dealId,
//        ?string $date, array $alreadyProcessedIds
//    ): float
//    {
//        $totalPrepaid = 0;
//
//        $futurePayments = Payment::where('contract_id', $contract->id)
//            ->where('type', 'regular')
//            ->where('status', 'initial')
//            ->whereNotIn('id', $alreadyProcessedIds)
//            ->orderBy('date', 'asc')
//            ->orderBy('id', 'asc')
//            ->get();
//
//        foreach ($futurePayments as $row) {
//            if ($remaining <= 0) break;
//
//            $timing = $this->dateClassifier->classifyAgainstDueDate($row->to_date ?? $row->date, $date);
//            if ($timing !== PaymentDateClassifier::SOONER) continue; // only rows whose due date is still ahead
//
////            $alreadyPaidInterest = (float) $row->entries()->sum('interest_amount');
////            $remainingInterest   = max(0, (float) $row->interest_payment - $alreadyPaidInterest);
////            $paidInterestPart    = min($remaining, $remainingInterest);
//
//            $alreadyPaidPrincipal = (float)$row->entries()->sum('principal_amount');
//            $remainingPrincipal = max(0, (float)($row->principal_payment ?? 0) - $alreadyPaidPrincipal);
////            $paidPrincipalPart    = min($remaining - $paidInterestPart, $remainingPrincipal);
//            $paidPrincipalPart = min($remaining, $remainingPrincipal);
//
//            $toPrepay = $paidPrincipalPart;
//            if ($toPrepay <= 0) continue;
//
//            $remaining -= $toPrepay;
//            $totalPrepaid += $toPrepay;
//
//            // Loan balance is NOT reduced here — only the entry is recorded.
//            $balanceBefore = (float)$contract->provided_amount;
//            $balanceAfter = $balanceBefore;
//            // Record an entry so future calls see the covered interest/principal
//            PaymentEntry::create([
//                'payment_id' => $row->id,
//                'contract_id' => $contract->id,
//                'deal_id' => $dealId,
//                'pawnshop_id' => auth()->user()->pawnshop_id ?? 1,
//                'user_id' => auth()->id() ?? 1,
//                'reference' => Str::uuid(),
//                'amount' => $toPrepay,
//                'principal_amount' => $paidPrincipalPart,
//                'interest_amount' => 0,
//                'penalty_amount' => 0,
//                'balance_before' => $balanceBefore,
//                'balance_after' => $balanceAfter,
//                'document_type' => 'prepayment_payment',
//                'date' => $date ?? Carbon::now()->format('Y-m-d'),
//                'cash' => $cash ?? false,
//            ]);
//        }
//
//        return $totalPrepaid;
//    }
//}
