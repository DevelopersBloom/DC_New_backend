<?php

namespace App\Services\Payments;

use App\Models\Contract;
use App\Models\Payment;
use App\Models\PaymentEntry;
use App\Traits\ContractTrait;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Handles all scheduled (non-prepayment) per-row payment logic:
 *  - Amortized rows: early-split calculation or standard interest→principal path
 *  - Classic rows: interest-only scheduled payment
 *  - Schedule recalculation after principal changes
 *  - Distribution of partial payments across the remaining schedule
 */
class ScheduledPaymentHandler
{
    use ContractTrait;

    public function __construct(
        protected PaymentEntryRecorder $recorder,
        protected PaymentDateClassifier $dateClassifier,
    ) {}

    // ── Per-row handlers ────────────────────────────────────────────────────

    /**
     * Amortized installment: SOONER payments go through the R10 "reduce principal"
     * split (C2); everything else falls back to the scheduled interest-first →
     * principal (past-due only) path.
     */
    public function handleAmortized(
        $contract, $payment, $payer, $cash, $deal_id,
        float $amount, float $interestAmount, ?string $date, float $balanceBefore,$timing
    ): array {
        $remainingAmount         = $amount;
        $remainingInterestAmount = $interestAmount;

        //$timing = $this->dateClassifier->classifyAgainstDueDate($payment->to_date ?? $payment->date, $date);
        if ($timing === PaymentDateClassifier::SOONER) {
            return $this->handleSoonerPrincipal(
                $contract, $payment, $payer, $cash, $deal_id, $remainingAmount, $date, $balanceBefore
            );
        }

        // Scheduled path: interest first
        $alreadyPaidInterest   = (float) $payment->entries()->sum('interest_amount');
        $remainingInterestPlan = max(0, (float) $payment->interest_payment - $alreadyPaidInterest);
        $paidInterest          = 0;
        if ($remainingInterestAmount > 0 && $remainingInterestPlan > 0) {
            $paidInterest            = min($remainingInterestAmount, $remainingInterestPlan, $amount);
            $remainingInterestAmount -= $paidInterest;
            $remainingAmount         -= $paidInterest;
        }

        // Then principal — only if the installment is past due
        $paidPrincipal = 0;
        if ($payment->to_date <= ($date ?? now()->format('Y-m-d'))) {
            $alreadyPaidPrincipal = (float) $payment->entries()->sum('principal_amount');
            $remainingPrincipal   = max(0, (float) $payment->principal_payment - $alreadyPaidPrincipal);
            $paidPrincipal        = min($remainingAmount, $remainingPrincipal);
            $remainingAmount     -= $paidPrincipal;

            $contract->left            = max(0, $contract->left - $paidPrincipal);
            $contract->provided_amount = max(0, $contract->provided_amount - $paidPrincipal);
        }
        $this->recorder->recordEntry(
            $contract, $payment, $payer, $cash, $deal_id,
            $paidInterest, $paidPrincipal, $amount, $date, $balanceBefore
        );

        return [
            'interest_amount'      => $paidInterest,
            'principal_amount'     => $paidPrincipal,
            'prepayment_principal' => 0,
            'amount'               => $remainingAmount,
            'remaining_interest'   => $remainingInterestAmount,
        ];
    }

    /**
     * Classic installment: pay up to the remaining scheduled amount (interest only).
     */
    public function handleClassic(
        $contract, $payment, $payer, $cash, $deal_id,
        float $amount, float $interestAmount, ?string $date, float $balanceBefore
    ): array {
        $alreadyPaid     = (float) $payment->entries()->sum('amount');
        $remainingDue    = max(0, (float) $payment->amount - $alreadyPaid);
        $paidInterest    = min($amount, $remainingDue);
        $remainingAmount = $amount - $paidInterest;

        $this->recorder->recordEntry(
            $contract, $payment, $payer, $cash, $deal_id,
            $paidInterest, 0, $amount, $date, $balanceBefore
        );

        return [
            'interest_amount'      => $paidInterest,
            'principal_amount'     => 0,
            'prepayment_principal' => 0,
            'amount'               => $remainingAmount,
            'remaining_interest'   => $interestAmount,
        ];
    }

    // ── Schedule recalculation ──────────────────────────────────────────────

    /**
     * Recompute interest and line amounts on all open regular installments
     * (e.g. after a partial payment or deal edit).
     */
    public function recalculateSchedule(Contract $contract, ?string $date = null): void
    {
        $payments = Payment::where('contract_id', $contract->id)
            ->where('type', 'regular')
            ->where('status', 'initial')
            ->orderBy('to_date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        if ($payments->isEmpty()) {
            return;
        }

        $this->recalculateInterest($contract, $payments, $date ? Carbon::parse($date)->startOfDay() : null);
    }


    public function recalculateInterest(Contract $contract, $payments, $date = null, array $pendingPrincipalReductions = [], ?string $timing = null): void
    {
        $payments = $payments->where('status', 'initial')
            ->sortBy(fn ($p) => [$p->date, $p->id ?? 0])
            ->values();

        $balance  = (float) $contract->provided_amount;
        $rate     = (float) $contract->interest_rate;
        $now      = $date ? Carbon::parse($date)->startOfDay() : now()->startOfDay();
        $state    = $this->scheduleState($contract, $pendingPrincipalReductions, $now);
        foreach ($payments as $payment) {
            $payment     = $this->normalizePaymentDates($payment, $contract);
            $rowState    = $state[$payment->id] ?? null;

            // amount stays gross (interest + full principal_payment) on every row, SOONER
            // included: collected principal is netted by recordEntry (amount - entries),
            // so netting it here too would count it twice and close the row too early.
            // A row with its principal paid early still owes its period interest, so it
            // is closed by recordEntry once that interest is paid, not here.
            $principal = (float) $payment->principal_payment;
            $interest = self::rowPeriodInterest($payment, $rowState, $balance, $rate);
            $interestEntries = $payment->entries()->get();

            // Real cash already collected (entries) is netted out downstream by every other
            // consumer of interest_payment (previewPaymentBreakdown, calculateCurrentPayment,
            // PaymentEntryRecorder) — subtracting it here too would double-count it. Only the
            // legacy non-cash paid credit (rows that have never received a real entry) needs
            // to be netted at write time.
            $alreadyPaidInterest = 0.0;
            if ($interestEntries->isEmpty()) {
                $alreadyPaidInterest = min(
                    (float) $payment->paid,
                    max(0, (float) $payment->original_interest_payment - (float) $payment->interest_payment)
                );
            }

            $payment->original_interest_payment = $interest;
            $payment->interest_payment          = $interest;//max(0, $interest - $alreadyPaidInterest);
            $payment->amount = $payment->interest_payment + $principal;

            if ((float) $payment->amount <= 0) {
                $payment->status = 'completed';
            }

            if ($balance < 0) {
                $balance = 0;
            }

            $payment->remaining = $rowState['ending'] ?? round($balance, 10);
            $payment->save();
        }
    }

    public function periodInterestByRow(Contract $contract, $payments, $date): array
    {
        $payments = collect($payments)->where('status', 'initial')
            ->sortBy(fn ($p) => [$p->date, $p->id ?? 0])
            ->values();

        $balance = (float) $contract->provided_amount;
        $rate    = (float) $contract->interest_rate;
        $now     = Carbon::parse($date)->startOfDay();
        $state   = $this->scheduleState($contract, [], $now);

        $result = [];
        foreach ($payments as $payment) {
            $payment = $this->normalizePaymentDates(clone $payment, $contract);
            $result[$payment->id] = self::rowPeriodInterest($payment, $state[$payment->id] ?? null, $balance, $rate);
        }

        return $result;
    }

    /**
     * Bug B (QA 12-09): interest of the running row from its from_date up to $date (not
     * included), on the balance actually owed each day — the same schedule state and
     * periodInterest() the payment flow uses for the whole period, cut at $date. So
     * principal of an earlier row that was paid late inside this period still accrues
     * until the day it was paid, as the row's recalculated interest_payment charges it.
     */
    public function accruedInterest(Contract $contract, $payment, $date): float
    {
        $from = Carbon::parse($payment->from_date)->startOfDay();
        $to   = Carbon::parse($date)->startOfDay();
        $days = (int) $from->diffInDays($to, false);
        if ($days <= 0) {
            return 0.0;
        }

        $rowState = $this->scheduleState($contract, [], $to)[$payment->id] ?? null;

        return self::periodInterest(
            $from,
            $to,
            $days,
            $rowState['opening'] ?? (float) $contract->provided_amount,
            $rowState['reductions'] ?? [],
            (float) $contract->interest_rate / 100
        );
    }

    private static function rowPeriodInterest($payment, ?array $rowState, float $balance, float $rate): float
    {
        return self::periodInterest(
            Carbon::parse($payment->from_date)->startOfDay(),
            Carbon::parse($payment->calendar_due_date ?: $payment->to_date)->startOfDay(),
            (int) ($payment->days ?? 0),
            $rowState['opening'] ?? $balance,
            $rowState['reductions'] ?? [],
            $rate / 100
        );
    }

    /**
     * Interest of one row's whole period, split at principal reductions:
     * Σ balance × days × rate over the segments [from_date, d1), [d1, d2), … [dn, due].
     *
     * @param float $openingBalance balance owed for this row once every reduction in
     *                              $reductions has happened (its schedule balance now)
     * @param array $reductions     [['date' => 'Y-m-d', 'amount' => float], …] principal paid
     *                              on this row or later rows; a reduction dated after a day
     *                              was still owed on that day
     * @param int   $scheduledDays  the row's days column; the period length when > 0
     *                              (it can differ from the calendar dates, e.g. the last row)
     */
    public static function periodInterest(
        CarbonInterface $fromDate,
        CarbonInterface $dueDate,
        int $scheduledDays,
        float $openingBalance,
        array $reductions,
        float $dailyRate
    ): float {
        $from = $fromDate->copy()->startOfDay();
        $due  = $dueDate->copy()->startOfDay();
        $totalDays = $scheduledDays > 0 ? $scheduledDays : max(1, (int) $from->diffInDays($due, false));

        $balanceAt = function (CarbonInterface $day) use ($openingBalance, $reductions): float {
            $stillOwed = 0.0;
            foreach ($reductions as $r) {
                if (Carbon::parse($r['date'])->startOfDay()->gt($day)) {
                    $stillOwed += (float) $r['amount'];
                }
            }
            return $openingBalance + $stillOwed;
        };

        // Split points strictly inside the period.
        $points = collect($reductions)
            ->map(fn ($r) => Carbon::parse($r['date'])->startOfDay())
            ->filter(fn ($d) => $d->gt($from) && $d->lt($due))
            ->unique(fn ($d) => $d->toDateString())
            ->sort()
            ->values();

        $interest = 0.0;
        $usedDays = 0;
        $start    = $from;
        foreach ($points as $point) {
            $days = min((int) $start->diffInDays($point, false), $totalDays - $usedDays);
            if ($days > 0) {
                $interest += $balanceAt($start) * $days * $dailyRate;
                $usedDays += $days;
            }
            $start = $point;
        }
        // The last segment takes whatever is left of the scheduled days.
        $interest += $balanceAt($start) * max(0, $totalDays - $usedDays) * $dailyRate;

        return $interest;
    }

    /**
     * Loads the contract's rows and principal entries for scheduleStateFor().
     *
     * @return array<int, array{opening: float, ending: float, reductions: array}>
     */
    private function scheduleState(Contract $contract, array $pendingPrincipalReductions, CarbonInterface $now): array
    {
        // Every regular row (completed ones too): their late collections still count.
        $allRows = Payment::where('contract_id', $contract->id)
            ->where('type', 'regular')
            ->get(['id', 'date', 'to_date']);

        $rows = Payment::where('contract_id', $contract->id)
            ->where('type', 'regular')
            ->where('status', 'initial')
            ->withSum('entries as collected_principal', 'principal_amount')
            ->orderBy('date')
            ->orderBy('id')
            ->get(['id', 'date', 'to_date', 'principal_payment']);

        $rowsById = $allRows->keyBy('id');
        $entries  = PaymentEntry::whereIn('payment_id', $allRows->pluck('id'))
            ->where('principal_amount', '>', 0)
            ->get(['payment_id', 'date', 'principal_amount'])
            ->map(fn ($e) => [
                'payment_id' => $e->payment_id,
                'row_date'   => (string) $rowsById[$e->payment_id]->date,
                'row_due'    => (string) ($rowsById[$e->payment_id]->to_date ?: $rowsById[$e->payment_id]->date),
                'date'       => (string) $e->date,
                'amount'     => (float) $e->principal_amount,
            ])
            ->all();

        return self::scheduleStateFor($rows, $entries, $pendingPrincipalReductions, $now->toDateString());
    }

    /**
     * Per open regular row r: opening balance (unpaid principal of r and every later row),
     * ending balance (payments.remaining, see endingBalancesFor) and the reductions for
     * periodInterest(): principal that was still owed during r's period and left later.
     *
     * Reductions of r are
     *  - every principal entry of r and later rows, and the reduction being applied now;
     *  - principal of an EARLIER row that is late (its due date is before $now) or was
     *    collected after its due date: overdue principal keeps accruing interest in the
     *    following periods until it is collected. What is still unpaid of a late row is
     *    taken as collected on $now (the payment date), as is what is being applied now.
     * On-time collections of earlier rows never count, so for a client paying on time
     * this is just the schedule balance; for a late client it is what the late-payment
     * recalculation charges (LatePaymentInterestRecalculator uses this same function).
     *
     * Pure (no DB I/O) so it can be unit tested.
     *
     * @param iterable $rows    open rows in schedule order: id, date, to_date,
     *                          principal_payment, collected_principal
     * @param array    $entries principal entries of all regular rows of the contract:
     *                          [['payment_id', 'row_date', 'row_due', 'date', 'amount'], …]
     * @param string   $now     Y-m-d
     * @return array<int, array{opening: float, ending: float, reductions: array}>
     */
    public static function scheduleStateFor(iterable $rows, array $entries, array $pendingPrincipalReductions, string $now): array
    {
        $rows    = collect($rows)->values();
        $endings = self::endingBalancesFor($rows, $pendingPrincipalReductions);
        $day     = fn ($d) => Carbon::parse($d)->toDateString();
        $key     = fn ($date, $id) => [$day($date), (int) $id];

        $state = [];
        foreach ($rows as $row) {
            $rowKey     = $key($row->date, $row->id);
            $reductions = [];

            foreach ($entries as $e) {
                $isLaterOrSame = $key($e['row_date'], $e['payment_id']) >= $rowKey;
                if ($isLaterOrSame || $day($e['date']) > $day($e['row_due'])) {
                    $reductions[] = ['date' => $day($e['date']), 'amount' => (float) $e['amount']];
                }
            }

            foreach ($rows as $other) {
                $pending = (float) ($pendingPrincipalReductions[$other->id] ?? 0);
                if ($key($other->date, $other->id) >= $rowKey) {
                    if ($pending > 0) {
                        $reductions[] = ['date' => $now, 'amount' => $pending];
                    }
                } elseif ($now > $day($other->to_date ?: $other->date)) {
                    // Earlier row, late: its pending part plus what is still unpaid on it.
                    $unpaidOther = max(0.0, (float) $other->principal_payment
                        - (float) ($other->collected_principal ?? 0) - $pending);
                    if ($pending + $unpaidOther > 0) {
                        $reductions[] = ['date' => $now, 'amount' => $pending + $unpaidOther];
                    }
                }
            }

            $unpaid = max(0.0, (float) $row->principal_payment
                - (float) ($row->collected_principal ?? 0)
                - (float) ($pendingPrincipalReductions[$row->id] ?? 0));

            $state[$row->id] = [
                'opening'    => $endings[$row->id] + $unpaid,
                'ending'     => $endings[$row->id],
                'reductions' => $reductions,
            ];
        }

        return $state;
    }

    /**
     * payments.remaining is the row's ending balance: the unpaid principal of the open
     * rows after it (same meaning as at creation in ContractService::buildAnnuitySchedule).
     *
     * @param iterable $rows open rows in schedule order, each with id, principal_payment
     *                       and collected_principal
     * @return array<int, float>
     */
    public static function endingBalancesFor(iterable $rows, array $pendingPrincipalReductions = []): array
    {
        $unpaid = [];
        foreach ($rows as $row) {
            $unpaid[$row->id] = max(0.0,
                (float) $row->principal_payment
                - (float) ($row->collected_principal ?? 0)
                - (float) ($pendingPrincipalReductions[$row->id] ?? 0)
            );
        }

        $balances = [];
        $after    = 0.0;
        foreach (array_reverse($unpaid, true) as $id => $principal) {
            $balances[$id] = round($after, 10);
            $after += $principal;
        }

        return $balances;
    }

    // ── Partial-payment schedule adjusters ─────────────────────────────────

    /**
     * Distribute a partial payment across amortized installments
     * (reduces principal per row, then recalculates interest on the new balances).
     */
    public function processAmortized(Contract $contract, $payments, $remainingPartial, $now,$timing): array
    {
        $payments = $payments->where('status', 'initial')
            ->sortBy(fn ($p) => [$p->date, $p->id ?? 0])
            ->values();

        $changes = [];

        foreach ($payments as $payment) {
            if ($remainingPartial <= 0) break;

            $alreadyPaidPrincipal = (float) PaymentEntry::where('payment_id', $payment->id)->sum('principal_amount');
            $effectiveRemaining   = max(0, (float) $payment->principal_payment - $alreadyPaidPrincipal);
            $reduction            = min($remainingPartial, $effectiveRemaining);
            if ($reduction <= 0) continue;

            $changes[] = [
                'payment_id'    => $payment->id,
                'old_amount'    => $payment->amount,
                'old_paid'      => $payment->paid,
                'old_principal' => $payment->principal_payment,
                'old_date'      => $payment->date,
                'old_interest'  => $payment->interest_payment,
                'reduction'     => $reduction,
            ];

            // Mutate in-memory only — recalculateInterest will set the correct
            // amount (new_principal + new_interest) and persist everything atomically.
            $remainingPartial -= $reduction;
            $payment->save();
        }
        if (!empty($changes)) {
            $affectedPaymentIds = array_column($changes, 'payment_id');

            $affectedPayments = Payment::where('contract_id', $contract->id)
                ->where('type', 'regular')
                ->where('status', 'initial')
                ->whereIn('id', $affectedPaymentIds)
                ->orderBy('to_date', 'asc')
                ->orderBy('id', 'asc')
                ->get();
            $pendingPrincipalReductions = array_column($changes, 'reduction', 'payment_id');
            $this->recalculateInterest($contract, $affectedPayments, $now, $pendingPrincipalReductions,$timing);
        }

        foreach ($changes as &$change) {
            $p = Payment::find($change['payment_id']);
            if ($p) {
                $change['new_principal'] = $p->principal_payment;
                $change['new_interest']  = $p->interest_payment;
                $change['new_amount']    = $p->amount;
            }
        }
        unset($change);

        return $changes;
    }

    /**
     * Distribute a partial payment across classic installments
     * (reduces each future row's amount proportionally / by elapsed-day delta).
     */
    public function processClassic($payments, $contract, $partialAmount, $now): array
    {
        $history = [
            'payments'     => [],
            'mother_amount'=> null,
        ];
        $startedToChange = false;

        foreach ($payments as $index => $payment) {
            if ($payment->amount <= 0) continue;

            $payment     = $this->normalizePaymentDates($payment, $contract);
            $dateToCheck = Carbon::parse($payment->date);

            if ($dateToCheck->gt($now)) {
                $oldPaid      = $payment->paid;
                $oldAmount    = $payment->amount;
                $oldDate      = $payment->date;
                $oldPrincipal = $payment->principal_payment;
                $oldInterest  = $payment->interest_payment;

                if ($startedToChange) {
                    $coeff     = ($contract->left - $partialAmount) / $contract->left;
                    $newAmount = intval(ceil($oldAmount * $coeff / 10) * 10);
                } else {
                    $startedToChange = true;
                    $prevDate  = $index === 0 ? $contract->date : $payments[$index - 1]->date;
                    $daysLeft  = $payment->days - $now->diffInDays(Carbon::parse($prevDate));

                    $newAmount = $oldAmount
                        - $this->calcAmount($contract->left, $daysLeft, $contract->interest_rate)
                        + $this->calcAmount($contract->left - $partialAmount, $daysLeft, $contract->interest_rate);
                }

                $payment->amount = max(0, $newAmount);
                $payment->save();

                $history['payments'][] = [
                    'payment_id'    => $payment->id,
                    'old_amount'    => $oldAmount,
                    'new_amount'    => $payment->amount,
                    'old_paid'      => $oldPaid,
                    'old_date'      => $oldDate,
                    'old_principal' => $oldPrincipal,
                    'old_interest'  => $oldInterest,
                    'updated_at'    => $now->toDateTimeString(),
                ];
            }

            if ($payment->last_payment) {
                $this->updateLastPayment($payment, $contract->left - $partialAmount, $history);
            }
        }

        return $history;
    }

    // ── Public preview helper ───────────────────────────────────────────────

    /**
     * Read-only R10 split calculation for payment preview (no DB writes).
     */
    public function calculateEarlySplitPreview(
        Contract $contract, Payment $payment, float $cashAfterPenalty, ?string $paymentDate = null
    ): ?array {
        return $this->calculateSoonerPrincipalSplit($contract, $payment, $cashAfterPenalty, $paymentDate);
    }

    // ── Sooner + "reduce principal" (C2 / R10) ──────────────────────────────

    /**
     * C2/R10: interest_due = balance × elapsed days (from_date → payment date) × rate,
     * collected first; whatever cash remains is returned as principal_part, to be
     * applied as an ordinary principal reduction (R9) by the caller — which also
     * naturally recalculates this row's remaining interest (payment date → due
     * date) on the reduced balance.
     *
     * Q3: if cash doesn't even cover the accrued interest, all of it is taken as
     * interest and principal_part is 0 (no rejection).
     *
     * Pure — no DB writes — so it can also back the read-only preview endpoint.
     */
    public function calculateSoonerPrincipalSplit(
        Contract $contract, Payment $payment, float $cashAfterPenalty, ?string $paymentDate = null
    ): ?array {
        if ($payment->type !== 'regular' || $payment->status !== 'initial') {
            return null;
        }

        $timing = $this->dateClassifier->classifyAgainstDueDate($payment->to_date ?? $payment->date, $paymentDate);
        if ($timing !== PaymentDateClassifier::SOONER) {
            return null;
        }

        $from = Carbon::parse($payment->from_date)->startOfDay();
        $now  = $paymentDate
            ? Carbon::parse($paymentDate)->setTimezone('Asia/Yerevan')->startOfDay()
            : Carbon::now('Asia/Yerevan')->startOfDay();
        $elapsedDays = max(0, $from->diffInDays($now));
        $balance = (float) $contract->provided_amount;
        $rate    = (float) $contract->interest_rate;

        $alreadyPaidInterest = (float) $payment->entries()->sum('interest_amount');
        $interestDue         = max(0, $balance * $elapsedDays * $rate / 100 - $alreadyPaidInterest);

        $paidInterest  = min(max(0, $cashAfterPenalty), $interestDue);
        $principalPart = max(0, $cashAfterPenalty - $interestDue);

        return [
            'paid_interest'  => (float) $paidInterest,
            'principal_part' => (float) $principalPart,
        ];
    }

    private function handleSoonerPrincipal(
        $contract, $payment, $payer, $cash, $deal_id,
        float $remainingAmount, ?string $date, float $balanceBefore
    ): array {
        $split = $this->calculateSoonerPrincipalSplit($contract, $payment, $remainingAmount, $date);
        $paidInterest  = $split['paid_interest']  ?? 0.0;
        $principalPart = $split['principal_part'] ?? $remainingAmount;

        // Only the interest is recorded against this row here; principalPart flows
        // back as leftover 'amount' so the normal partial-payment path (R9) applies
        // it — first to this row's own principal, then spills to future rows, and
        // recalculates affected rows' interest on the reduced balance.
        $this->recorder->partiallyCompletePayment(
            $payment, $paidInterest, $deal_id, [],
            0, $paidInterest, $date, $balanceBefore, $balanceBefore
        );

        return [
            'interest_amount'      => $paidInterest,
            'principal_amount'     => 0,
            'prepayment_principal' => 0,
            'amount'               => $principalPart,
            'remaining_interest'   => 0,
        ];
    }

    private function updateLastPayment($payment, $newMother, &$history): void
    {
        $history['mother_amount'] = [
            'payment_id' => $payment->id,
            'old_mother' => $payment->mother,
            'new_mother' => $newMother,
        ];

        $payment->mother = $newMother;
        if ($payment->mother <= 0) $payment->status = 'completed';
        $payment->save();
    }

    /**
     * @deprecated Dead code — not currently called. Kept for future use.
     */
    private function applyExtraToFutureInterest(
        Contract $contract, float $extra, ?int $excludePaymentId = null
    ): void {
        $futurePayments = Payment::where('contract_id', $contract->id)
            ->where('type', 'regular')
            ->where('status', 'initial')
            ->when($excludePaymentId, fn ($q) => $q->where('id', '!=', $excludePaymentId))
            ->orderBy('date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        foreach ($futurePayments as $payment) {
            if ($extra <= 0) break;

            $deduct = min($extra, (float) $payment->interest_payment);
            if ($deduct <= 0) continue;

           // $payment->interest_payment -= $deduct;
            $payment->amount            = max(0, $payment->amount - $deduct);
            $extra                     -= $deduct;

            if ((float) $payment->amount <= 0) {
                $payment->status = 'completed';
            }
            $payment->save();
        }
    }
}
