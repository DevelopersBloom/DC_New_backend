<?php

namespace App\Services\Payments;

use App\Models\DealAction;
use App\Models\Payment;
use App\Models\PaymentEntry;
use App\Traits\ResolvesPayerClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Centralises all PaymentEntry / DealAction writes.
 * Knows nothing about interest calculations or business rules —
 * it only records what the calling handler already computed.
 */
class PaymentEntryRecorder
{
    use ResolvesPayerClient;

    /**
     * Mark the payment row as completed, write a PaymentEntry, and log a DealAction.
     */
    public function completePayment(
        $payment, $payer, $cash, $contract_id,
        $deal_id = null, $principal_payment = null, $interest_payment = null,
        $date = null, float $balanceBefore = 0, float $balanceAfter = 0,
        float $amountPaid = 0
    ): void {
        // Both callers pass what this payment put on the row. It is 0 when an earlier
        // payment already covered the row but left it open (B05): the row is closed with
        // no money, so no entry is written — taking the row amount here entered it twice.
        $oldAmount = max(0.0, $amountPaid);
        $oldDate   = $payment['date'];
        $noMoney   = $oldAmount < 0.005 && abs((float) $principal_payment) < 0.005 && abs((float) $interest_payment) < 0.005;

        $payment->status = 'completed';
        $payment->save();

        $payerClientId = $this->resolvePayerClientId($payer);

        $meta = $payer ? [
            'another_payer'   => true,
            'name'            => $payer['name'] ?? null,
            'surname'         => $payer['surname'] ?? null,
            'phone'           => $payer['phone'] ?? null,
            'payer_client_id' => $payerClientId,
        ] : null;

        if (!$noMoney) $this->upsertEntry($payment->id, [
            'contract_id'      => $contract_id,
            'deal_id'          => $deal_id,
            'payer_client_id'  => $payerClientId,
            'pawnshop_id'      => auth()->user()->pawnshop_id ?? 1,
            'user_id'          => auth()->id() ?? 1,
            'amount'           => $oldAmount,
            'principal_amount' => $principal_payment ?? 0,
            'interest_amount'  => $interest_payment  ?? 0,
            'penalty_amount'   => 0,
            'balance_before'   => $balanceBefore,
            'balance_after'    => $balanceAfter,
            'document_type'    => 'regular_payment',
            'date'             => $date ?? Carbon::now()->format('Y-m-d'),
            'cash'             => $cash ?? false,
            'meta_data'        => $meta,
        ]);

        $history['payment_changes'][] = [
            'payment_id'    => $payment->id,
            'old_amount'    => $oldAmount,
            'old_date'      => $oldDate,
            'old_mother'    => $payment->mother,
            'old_principal' => $principal_payment,
            'old_interest'  => $interest_payment,
            'updated_at'    => now()->toDateTimeString(),
        ];

        DealAction::create([
            'deal_id'         => $deal_id,
            'actionable_id'   => $payment->id,
            'actionable_type' => Payment::class,
            'amount'          => $oldAmount,
            'type'            => 'regular',
            'description'     => 'Regular payment',
            'date'            => $date ?? Carbon::now()->format('Y-m-d'),
            'history'         => $history,
        ]);
    }

    /**
     * Write a PaymentEntry for a partial payment and log a DealAction.
     * The payment row status is NOT changed to completed.
     */
    public function partiallyCompletePayment(
        $payment, $paid, $deal_id = null, $history = [],
        float $principalPaid = 0, float $interestPaid = 0,
        $date = null, float $balanceBefore = 0, float $balanceAfter = 0,
        $payer = null
    ): void {
        $oldAmount = $payment->amount;
        $oldDate   = $payment->date;

        $this->upsertEntry($payment->id, [
            'contract_id'      => $payment->contract_id,
            'deal_id'          => $deal_id,
            'payer_client_id'  => $this->resolvePayerClientId($payer),
            'pawnshop_id'      => auth()->user()->pawnshop_id ?? 1,
            'user_id'          => auth()->id() ?? 1,
            'amount'           => $paid,
            'principal_amount' => $principalPaid,
            'interest_amount'  => $interestPaid,
            'penalty_amount'   => 0,
            'balance_before'   => $balanceBefore,
            'balance_after'    => $balanceAfter,
            'document_type'    => 'regular_payment',
            'date'             => $date ?? Carbon::now()->format('Y-m-d'),
            'cash'             => false,
        ]);

        $history['payment_changes'][] = [
            'payment_id'    => $payment->id,
            'old_amount'    => $oldAmount,
            'old_date'      => $oldDate,
            'old_principal' => $principalPaid,
            'old_interest'  => $interestPaid,
            'updated_at'    => now()->toDateTimeString(),
        ];

        DealAction::create([
            'deal_id'         => $deal_id,
            'actionable_id'   => $payment->id,
            'actionable_type' => Payment::class,
            'amount'          => $paid,
            'type'            => 'regular',
            'description'     => 'Regular payment',
            'date'            => $date ?? Carbon::now()->format('Y-m-d'),
            'history'         => $history,
        ]);
    }

    /**
     * Create a new PaymentEntry or, if one already exists for this payment_id,
     * accumulate the monetary amounts into it and refresh the terminal fields.
     */
    private function upsertEntry(int $paymentId, array $data): void
    {
        $existing = PaymentEntry::where('payment_id', $paymentId)
            ->where('document_type', $data['document_type'] ?? 'regular_payment')
            ->when(!empty($data['deal_id']), fn ($q) => $q->where('deal_id', $data['deal_id']))
            ->latest('id')
            ->first();

        if ($existing) {
            $existing->amount           += (float) ($data['amount']           ?? 0);
            $existing->interest_amount  += (float) ($data['interest_amount']  ?? 0);
            $existing->principal_amount += (float) ($data['principal_amount'] ?? 0);
            $existing->penalty_amount   += (float) ($data['penalty_amount']   ?? 0);
            $existing->balance_after     = $data['balance_after']  ?? $existing->balance_after;
            $existing->date              = $data['date']            ?? $existing->date;
            if (!empty($data['meta_data'])) {
                $existing->meta_data = $data['meta_data'];
            }
            if (!empty($data['payer_client_id'])) {
                $existing->payer_client_id = $data['payer_client_id'];
            }
            $existing->save();
        } else {
            PaymentEntry::create(array_merge($data, [
                'payment_id' => $paymentId,
                'reference'  => Str::uuid(),
            ]));
        }
    }

    /**
     * Choose between completePayment and partiallyCompletePayment based on whether
     * $originalAmount covers the full remaining due on this payment row.
     * Also fills any rounding gap when principal should close the row.
     */
    public function recordEntry(
        $contract, $payment, $payer, $cash, $deal_id,
        float $paidInterest, float $paidPrincipal, float $originalAmount,
        ?string $date, float $balanceBefore
    ): void {
        $alreadyPaid         = (float) $payment->entries()->sum('amount');
        $totalRemaining      = max(0, (float) $payment->amount - $alreadyPaid);
        $balanceAfter        = (float) $contract->provided_amount;

        // B05 (F3-S3): rows hold amounts to 10 decimals, cash and entries to 2, so a row
        // paid to the dram can fall short by a fraction (113,109.4486 vs 113,109.45) and
        // stay open. Same 0.01 tolerance as PrepaymentHandler::handle().
        $alreadyPaidInterest  = (float) $payment->entries()->sum('interest_amount');
        $interestFullyCovered = ($alreadyPaidInterest + $paidInterest) >= (float) $payment->interest_payment - 0.01;

        // $totalRemaining is already net of prior payments ($payment->amount - $alreadyPaid),
        // so the cash applied in THIS transaction only has to cover that remainder — not the
        // full original row amount. (Subtracting $alreadyPaid from $originalAmount here would
        // cancel it out on both sides and wrongly keep the row 'initial' after a partial.)
        if ($originalAmount >= $totalRemaining - 0.01 && $interestFullyCovered) {
            // Fill any rounding gap so entry totals match the due amount exactly
            if ($paidPrincipal == 0 && $totalRemaining > $paidInterest) {
                $gap           = $totalRemaining - $paidInterest;
                $paidPrincipal = $gap;
                $contract->left            = max(0, $contract->left - $gap);
                $contract->provided_amount = max(0, $contract->provided_amount - $gap);
                $balanceAfter              = (float) $contract->provided_amount;
            }
            $this->completePayment(
                $payment, $payer, $cash, $contract->id, $deal_id,
                $paidPrincipal, $paidInterest,
                $date, $balanceBefore, $balanceAfter, $totalRemaining
            );
        } else {
            $this->partiallyCompletePayment(
                $payment, $paidInterest + $paidPrincipal, $deal_id, [],
                $paidPrincipal, $paidInterest,
                $date, $balanceBefore, $balanceAfter, $payer
            );
        }
    }
//    public function recordEntry(
//        $contract, $payment, $payer, $cash, $deal_id,
//        float $paidInterest, float $paidPrincipal, float $originalAmount,
//        ?string $date, float $balanceBefore
//    ): void {
//        $alreadyPaid         = (float) $payment->entries()->sum('amount');
//        $totalRemaining      = max(0, (float) $payment->amount - $alreadyPaid);
//        $balanceAfter        = (float) $contract->provided_amount;
//
//        $alreadyPaidInterest  = (float) $payment->entries()->sum('interest_amount');
//        $interestFullyCovered = ($alreadyPaidInterest + $paidInterest) >= (float) $payment->interest_payment;
//        $netAmount            = $originalAmount - $alreadyPaid;
//        if ($netAmount >= $totalRemaining && $interestFullyCovered) {
//            // Fill any rounding gap so entry totals match the due amount exactly
//            if ($paidPrincipal == 0 && $totalRemaining > $paidInterest) {
//                $gap           = $totalRemaining - $paidInterest;
//                $paidPrincipal = $gap;
//                $contract->left            = max(0, $contract->left - $gap);
//                $contract->provided_amount = max(0, $contract->provided_amount - $gap);
//                $balanceAfter              = (float) $contract->provided_amount;
//            }
//            $this->completePayment(
//                $payment, $payer, $cash, $contract->id, $deal_id,
//                $paidPrincipal, $paidInterest,
//                $date, $balanceBefore, $balanceAfter, $totalRemaining
//            );
//        } else {
//            $this->partiallyCompletePayment(
//                $payment, $paidInterest + $paidPrincipal, $deal_id, [],
//                $paidPrincipal, $paidInterest,
//                $date, $balanceBefore, $balanceAfter
//            );
//        }
//    }
}
