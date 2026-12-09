<?php

namespace App\Services;

use App\Models\Discount;
use App\Models\History;
use App\Models\HistoryType;
use App\Models\Payment;
use App\Services\Payments\PaymentService;
use Illuminate\Support\Facades\DB;

class DiscountService
{
    private PaymentService $paymentService;
    public function __construct(PaymentService $paymentService)
    {
        $this->paymentService = $paymentService;
    }

    /**
     * B11 (owner: every discount waits for approval): the request only records the
     * discount; nothing is applied until processDiscountResponse() accepts it.
     */
    public function requestDiscount(array $data): Discount
    {
        return Discount::create([
            'amount' => $data['amount'],
            'user_id' => Auth()->user()->id,
            'contract_id' => $data['contract_id'],
            'pawnshop_id' => Auth()->user()->pawnshop_id,
            'status' => Discount::PENDING,
        ]);
    }

    /**
     * Answers a pending discount once. Accepting applies it and keeps what was changed
     * in history, which AdminControllerNew::deleteDiscount() uses to put it back.
     *
     * @return Discount|null null when the discount was already answered
     */
    public function processDiscountResponse(Discount $discount, string $answer): ?Discount
    {
        return DB::transaction(function () use ($discount, $answer) {
            // Locked and checked again: two approvals at once must not both apply it.
            $discount = Discount::whereKey($discount->id)->lockForUpdate()->first();
            if (!$discount || $discount->status !== Discount::PENDING) {
                return null;
            }

            if ($answer !== 'accept') {
                $discount->update(['status' => Discount::REJECTED]);
                return $discount;
            }

            $discount->history = $this->applyDiscount($discount->contract, $discount->amount);
            $discount->status = Discount::ACCEPTED;
            $discount->save();
            $this->createHistory($discount);

            return $discount;
        });
    }

    private function applyDiscount($contract, $discountAmount)
    {
        $penalty = $this->paymentService->countPenalty($contract->id);
        $penaltyAmount = $penalty['penalty_amount'];
        $history = [];

        if ($penaltyAmount > 0 && $discountAmount > 0) {
            // B11: no money comes in — not cash, no payer (it was the employee). The
            // penalty Payment row settles the penalty (countPenalty()); processPenalty()
            // writes no payment entry for a discount.
            $discount = $this->paymentService->processPenalty($contract->id, $discountAmount, $penaltyAmount, null, false, null, $penalty['parent_id'], true);
            $discountAmount = $discount['amount'];

            $history[] = [
                'type' => 'penalty',
                'payment_id' => $discount['payment_id'],
                'amount' => $penaltyAmount,
            ];
        }

        while ($discountAmount > 0) {
            $firstUnpayedPayment = Payment::where('contract_id', $contract->id)
                ->where('status', 'initial')
                ->orderBy('date')
                ->first();

            if (!$firstUnpayedPayment) break;

            if ($firstUnpayedPayment->amount <= 0 && $firstUnpayedPayment->mother > 0) {
                $appliedAmount = min($discountAmount, $firstUnpayedPayment->mother);

                $firstUnpayedPayment->mother -= $appliedAmount;
                $firstUnpayedPayment->discount_amount = ($firstUnpayedPayment->discount_amount ?? 0) + $appliedAmount;
                $firstUnpayedPayment->save();
                $contract->increment('collected', $appliedAmount);
                $contract->decrement('left', $appliedAmount);
                $discountAmount -= $appliedAmount;

                $history[] = [
                    'type' => 'mother',
                    'contract_id' => $contract->id,
                    'payment_id' => $firstUnpayedPayment->id,
                    'amount' => $appliedAmount,
                ];
            } else {
                $appliedAmount = min($discountAmount, $firstUnpayedPayment->amount);
                // Update the payment fields safely
                $firstUnpayedPayment->paid += $appliedAmount;
                $firstUnpayedPayment->amount -= $appliedAmount;
                $firstUnpayedPayment->discount_amount = ($firstUnpayedPayment->discount_amount ?? 0) + $appliedAmount;

                $firstUnpayedPayment->save();

                $discountAmount -= $appliedAmount;

                $history[] = [
                    'type' => 'regular_payment',
                    'payment_id' => $firstUnpayedPayment->id,
                    'amount' => $appliedAmount,
                ];
            }

            if ($firstUnpayedPayment->amount <= 0 && $firstUnpayedPayment->mother <= 0) {
                $history[] = [
                    'type' => 'status',
                    'payment_id' => $firstUnpayedPayment->id,
                    'previous_status' => $firstUnpayedPayment->status,
                ];
                $firstUnpayedPayment->update(['status' => 'completed']);
            }
        }

        return $history;
    }
    public function createHistory($discount)
    {
        $historyType = HistoryType::where('name','discount')->firstOrFail();

        History::create([
            'amount' => $discount->amount,
            'user_id' => Auth()->user()->id,
            'type_id' => $historyType->id,
            'contract_id' => $discount->contract_id,
            'date' =>  now()->setTimezone('Asia/Yerevan')->format('Y-m-d'),
        ]);
    }
}
