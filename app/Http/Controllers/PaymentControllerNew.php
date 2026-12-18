<?php

namespace App\Http\Controllers;

use App\Http\Requests\ExecuteItemRequest;
use App\Http\Requests\PaymentRequest;
use App\Jobs\RecalculateContractRangeJob;
use App\Models\Contract;
use App\Models\ContractAmountHistory;
use App\Models\DealAction;
use App\Models\DocumentJournal;
use App\Models\History;
use App\Models\HistoryType;
use App\Models\IdempotencyKey;
use App\Models\Modification;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentEntry;
use App\Models\PostingRule;
use App\Models\Transaction;
use App\Services\ActivityService;
use App\Services\Payments\PaymentService;
use App\Services\PostingDatePolicy;
use App\Traits\CalculatesAccountBalancesTrait;
use App\Traits\ContractTrait;
use App\Traits\CorrectReserveTrait;
use App\Traits\FileTrait;
use App\Traits\HistoryTrait;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PaymentControllerNew extends Controller
{
    use CorrectReserveTrait;
    use ContractTrait, HistoryTrait;
    use FileTrait;
    use CalculatesAccountBalancesTrait;

    protected PaymentService $paymentService;
    protected ActivityService $activityService;
    protected PostingDatePolicy $postingDatePolicy;

    public function __construct(
        PaymentService $paymentService,
        ActivityService $activityService,
        PostingDatePolicy $postingDatePolicy
    ) {
        $this->paymentService     = $paymentService;
        $this->activityService    = $activityService;
        $this->postingDatePolicy  = $postingDatePolicy;
    }

    /**
     * B14: the date a payment is booked on — posting_date (the documented field), else
     * contract_created_date (what the frontend has been sending), else today. Both are
     * validated as Y-m-d; make-payment forwards to makeFullPayment() with the same request.
     */
    private static function postingDate(Request $request): string
    {
        return $request->input('posting_date')
            ?: $request->input('contract_created_date')
            ?: now()->toDateString();
    }

    public function makePayment(PaymentRequest $request): JsonResponse
    {
        $contract = Contract::findOrFail($request->contract_id);
        $date = self::postingDate($request);
        $idempotencyKey = $request->header('Idempotency-Key');
        // Nothing has been written when a request is rejected: release the key so
        // a corrected retry with the same key is processed instead of getting 409.
        $reject = function (JsonResponse $response) use ($idempotencyKey): JsonResponse {
            if ($idempotencyKey) {
                IdempotencyKey::where('key', $idempotencyKey)->update(['locked_at' => null]);
            }
            return $response;
        };

        // Before anything is calculated or forwarded to makeFullPayment().
        if ($error = $this->ensureContractOpenForPayment($contract)) {
            return $reject($error);
        }

        if ($error = $this->postingDatePolicy->validatePaymentDate($date)) {
            return $reject($error);
        }

        if ($error = $this->laterOperationsError($contract, $date)) {
            return $reject($error);
        }
        $current = $this->calculateCurrentPayment($contract, $date);
        $interestAmount = max(0.0, (float) ($current['interest_amount'] ?? 0));
        // Principal side of the threshold must be net of whatever the prepayment bucket
        // already covers — otherwise a client who has prepaid part of the loan would have
        // to pay more than actually needed to trigger the full-payoff path (calculateMotherAmountToPay
        // is the same helper the payoff-quote endpoint and processFullPayment() itself use).
        $motherAmountToPay = $this->calculateMotherAmountToPay($contract);
        $fullThreshold = $interestAmount + $current['penalty_amount'] + (float) $motherAmountToPay['mother_amount_to_pay'];

        if (filter_var($request->cash, FILTER_VALIDATE_BOOLEAN)) {
            $fullThreshold = min($fullThreshold, self::roundCashAmount(round($fullThreshold, 2)));
        }

        if ((float) $request->amount >= $fullThreshold) {
            // N5 (owner Q8, Q11(c)): paying more than the payoff closes the contract and
            // the excess goes back to the client. The payoff runs on the exact quoted
            // amount (processFullPayment() would otherwise book the excess as interest);
            // makeFullPayment() books the excess as received and refunded.
            $quote    = $this->calculateFullPaymentQuote($contract, $date);
            $isCash   = filter_var($request->cash, FILTER_VALIDATE_BOOLEAN);
            $expected = (float) ($isCash ? $quote['cash_amount'] : $quote['full_payment_amount']);
            $excess   = round((float) $request->amount - $expected, 2);
            // In cash both the exact payoff and its 10-dram rounding are a full payoff.
            $isExactPayoff = abs((float) $request->amount - (float) $quote['full_payment_amount']) <= 0.01;

            if ($excess > 0.01 && !$isExactPayoff) {
                $request->merge(['amount' => $expected]);
                $request->attributes->set('overpayment', $excess);
            }

            return $this->makeFullPayment($request);
        }

        $earlyMode = $request->input('payment_mechanism', 'prepayment');

        DB::beginTransaction();

        try {
            // Row lock, then check again: a payoff that closed the contract while this
            // request was being prepared must not be followed by this payment.
            $contract = Contract::whereKey($contract->id)->lockForUpdate()->firstOrFail();
            if ($error = $this->ensureContractOpenForPayment($contract)
                ?? $this->laterOperationsError($contract, $date)) {
                DB::rollBack();
                return $reject($error);
            }

            $amount = $request->amount;
            $payer  = $request->payer;
            $payerClientId = $this->resolvePayerClientId($payer);
            $cash   = $request->cash;

            // ===== Payments =====
            $paymentIds = collect($request->input('payment_ids', $request->input('payments', [])))
                ->map(fn($v) => is_array($v) ? ($v['id'] ?? null) : $v)
                ->filter()
                ->map(fn($id) => (int)$id)
                ->unique()
                ->values();

            $payments = Payment::query()
                ->where('contract_id', $contract->id)
                ->where('status', 'initial')
                ->when($paymentIds->isNotEmpty(),
                    fn($q) => $q->whereIn('id', $paymentIds),
                    fn($q) => $q->where('type', 'regular')
                )
                ->orderBy('date')
                ->orderBy('id')
                ->get();
            // B25: a wrong id is the caller's error, not a server error. Every selected id
            // must be an open row of this contract; paying only the valid ones would let
            // the operator believe all selected rows were paid.
            $notPayable = $paymentIds->diff($payments->pluck('id'))->values();
            if ($paymentIds->isNotEmpty() && $notPayable->isNotEmpty()) {
                DB::rollBack();
                return $reject(response()->json([
                    'success'            => false,
                    'error_code'         => 'PAYMENT_ROWS_NOT_PAYABLE',
                    'message'            => 'Some selected installments are already paid or do not belong to this contract: ' . $notPayable->implode(', ') . '.',
                    'invalid_payment_ids' => $notPayable,
                ], 422));
            }
            if ($payments->isEmpty()) {
                DB::rollBack();
                return $reject(response()->json([
                    'success'    => false,
                    'error_code' => 'NO_OPEN_INSTALLMENTS',
                    'message'    => 'The contract has no open installments to pay.',
                ], 422));
            }

            $request->merge(['date' => $date]);

            // ===== Order / Deal =====
            $orderId = $this->generateOrderInNew($request, $payments, Order::REGULAR_FILTER, $date)->id;
            $history = $this->createHistory($request, $orderId);

            $deal = $this->createDeal(
                $amount, null, null, null, null,
                'in',
                $contract->id,
                $contract->client->id,
                $orderId,
                $cash,
                null,
                Contract::REGULAR_PAYMENT,
                'payment',
                $history->id,
                null,
                null,
                1,
                $date,
                $payerClientId
            );

            $journal = DocumentJournal::where('journalable_type', Contract::class)
                ->where('journalable_id', $contract->id)
                ->firstOrFail();

            // ===== Payment Logic =====
            $old = $this->calcPaidAmount($contract);
            $paymentMechanism = $earlyMode;
            $result = $this->paymentService->processPayments(
                $contract,
                $amount,
                $payer,
                $cash,
                $payments,
                $deal->id,
                $journal->id,
                $paymentIds->isNotEmpty(),
                $interestAmount,
                $paymentIds->isNotEmpty(),
                $date,
                $paymentMechanism
            );
            // ===== Update History & Deal =====
            foreach (['interest_amount','penalty','discount','delay_days'] as $field) {
                $history->$field = $result[$field] ?? 0;
                $deal->$field    = $result[$field] ?? 0;
            }
            $partial_amount = $result['partial_amount'] ?? 0;
            $principal = $result['principal_amount'] ?? 0;
            $interest             = $result['interest_amount'];
            $prepaymentPrincipal  = $result['prepayment_principal'] ?? 0;
            $prepaymentInterest   = $result['prepayment_interest'] ?? 0;

            $deal->principal_amount     = $principal + $partial_amount;
            // $prepaymentPrincipal is the full bucket total (principal + deferred interest +
            // partial) — used below, unchanged, for the 39920 posting entry. The deal's own
            // two display columns split it back out using the interest-only slice.
            $deal->prepayment_principal = $prepaymentPrincipal - $prepaymentInterest;
            $deal->prepayment_interest  = $prepaymentInterest;

            $history->save();
            $deal->save();

            // ===== Posting =====
            $class    = $contract->postingClass(); // LP-9: written-off loans keep the loss rules
            $clientId = $contract->client_id;
            $docNum   = Transaction::getNextDocumentNumber();

            // ---- Interest ----
            if ($interest > 0) {
                $rule = $this->getPostingRule($this->resolveEvent('pay_interest_amount', $class, $cash));

                $journalInterest = $this->postEntry(
                    $date,
                    $docNum,
                    DocumentJournal::PAY_INTEREST_AMOUNT,
                    $interest,
                    'interest_amount_payment',
                    $rule->debit_account_id,
                    $rule->credit_account_id,
                    $deal->id,
                    $journal->id,
                    $clientId,
                    $contract->id,
                    $rule,
                    $contract
                );
            }

            // ---- Principal ----
            if ($principal > 0 || $partial_amount > 0) {
                $rule = $this->getPostingRule($this->resolveEvent('pay_mother_amount', $class, $cash,'principal'));

                $journalPrincipal = $this->postEntry(
                    $date,
                    $docNum,
                    DocumentJournal::PAY_MOTHER_AMOUNT,
                    $principal + $partial_amount,
                    'mother_amount_payment',
                    $rule->debit_account_id,
                    $rule->credit_account_id,
                    $deal->id,
                    $journal->id,
                    $clientId,
                    $contract->id,
                    $rule,
                    $contract
                );
            }
            // ---- Prepayment principal (before due date) → Dr 10000/102101 / Cr 39920 ----
            if ($prepaymentPrincipal > 0) {
                $prepaymentEvent = $cash ? 'prepayment_received_cash' : 'prepayment_received';
                $rule = $this->getPostingRule($prepaymentEvent);

                $this->postEntry(
                    $date,
                    $docNum,
                    DocumentJournal::PREPAYMENT_RECEIVED,
                    $prepaymentPrincipal,
                    'prepayment_payment',
                    $rule->debit_account_id,
                    $rule->credit_account_id,
                    $deal->id,
                    $journal->id,
                    $clientId,
                    $contract->id,
                    $rule,
                    $contract
                );
            }

            // ---- Off Balance + Recovery (loss only) ----
            if ($class === 'loss') {
                $lossRules = PostingRule::whereIn('business_event_filter', [
                    'recovery_principal',
                    'recovery_interest',
                ])->get()->keyBy('business_event_filter');

                // Off-balance outgoing for interest
                if ($interest > 0) {

                    // Write-off reversal: Dr null / Cr 86001 (interest recovery)

                    $this->postEntry(
                        $date,
                        $docNum,
                        DocumentJournal::RECOVERY_INTEREST,
                        $interest,
                        'interest_recovery',
                        $lossRules['recovery_interest']->debit_account_id,
                        $lossRules['recovery_interest']->credit_account_id,
                        $deal->id,
                        $journal->id,
                        $clientId,
                        $contract->id,
                        $lossRules['recovery_interest'],
                        $contract
                    );
                }

                // Off-balance outgoing for principal
                // LP-5: same guard as the principal entry above, so principal that comes
                // only from partial_amount is recovered too.
                if ($principal > 0 || $partial_amount > 0) {
                    // Write-off reversal: Dr null / Cr 86000 (principal recovery)
                    $this->postEntry(
                        $date,
                        $docNum,
                        DocumentJournal::RECOVERY_PRINCIPAL,
                        $principal + $partial_amount,
                        'principal_recovery',
                        $lossRules['recovery_principal']->debit_account_id,
                        $lossRules['recovery_principal']->credit_account_id,
                        $deal->id,
                        $journal->id,
                        $clientId,
                        $contract->id,
                        $lossRules['recovery_principal'],
                        $contract
                    );
                }
            }

            // ===== Modification =====
            $new = $old + $amount;

            Modification::create([
                'subject_type' => Contract::class,
                'subject_id'   => $contract->id,
                'modification_type' => 'Modificator',
                'field_code'   => 'AmountsPaid',
                'element_code' => 'Amount',
                'old_value'    => (string)$old,
                'new_value'    => (string)$new,
                'effective_date'=> $date,
            ]);

            $this->activityService->log(
                'make_payment',
                "Payment: {$amount} AMD (contract #{$contract->id})",
                Contract::class,
                $contract->id
            );

            // B17 (Q13b): the last open row can also be closed here, below the payoff
            // threshold (rows close within 0.01, so a few lumas short still closes them).
            // A contract with no open rows is completed, like payoff does; the principal
            // left by those 0.01 closings is not collected.
            $this->closeContractIfNoOpenRows($contract->id, $date);

            // Interest and principal paid both lower the net balance, so bring the
            // client's reserve back to % × net as of the payment date.
            $this->syncClientReserveToTarget($contract->client_id, $date, $contract->id);

            $successPayload = ['success' => true, 'message' => 'Successfully created payment...'];
            // A retry with the same key gets this response back instead of a second
            // payment. Stored in the payment's transaction: both are saved or neither.
            if ($idempotencyKey) {
                IdempotencyKey::where('key', $idempotencyKey)->update([
                    'status_code' => 200,
                    'response'    => json_encode($successPayload),
                    'locked_at'   => null,
                ]);
            }

            DB::commit();

            if ($date < now()->toDateString()) {
                $lastCalculatedDate = DocumentJournal::where('journalable_id', $journal->id)
                    ->where('journalable_type', DocumentJournal::class)
                    ->whereIn('document_type', [
                        DocumentJournal::EFFECTIVE_RATE_AMOUNT,
                        DocumentJournal::INTEREST_RATE_AMOUNT,
                        DocumentJournal::RESERVE_GENERAL_AMOUNT,
                        DocumentJournal::RESERVE_SPECIAL_AMOUNT,
                        DocumentJournal::PENALTY_RATE_AMOUNT,
                    ])
                    ->max('date');

                if ($lastCalculatedDate && $lastCalculatedDate >= $date) {
                    $from = Carbon::parse($date)->addDay()->toDateString();
                    $to   = max($lastCalculatedDate, now()->toDateString());
                    RecalculateContractRangeJob::dispatch($contract->id, $from, $to);
                }
            }

            return response()->json($successPayload);

        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Payment failed: '.$e->getMessage()
            ], 500);
        }
    }
    /**
     * Completes the contract when make-payment left it with no open rows. The residue
     * of principal from rows closed within the 0.01 tolerance is zeroed, not collected.
     */
    private function closeContractIfNoOpenRows(int $contractId, string $date): void
    {
        $contract = Contract::find($contractId);
        if ($contract->status !== 'initial'
            || Payment::where('contract_id', $contractId)->where('status', 'initial')->exists()) {
            return;
        }

        $oldProvided = (float) $contract->provided_amount;
        if ($oldProvided != 0) {
            Modification::create([
                'subject_type'      => Contract::class,
                'subject_id'        => $contract->id,
                'modification_type' => 'Modificator',
                'field_code'        => 'PrincipalAmount',
                'element_code'      => 'Amount',
                'old_value'         => (string) $oldProvided,
                'new_value'         => '0',
                'effective_date'    => $date,
            ]);
            $contract->provided_amount = 0;
        }

        $this->updateContractStatus($contract, $date);
    }

    private function updateContractStatus($contract, $date = null)
    {
        $paymentsLeft = $contract->payments->where('status', 'initial');
        $justCompleted = false;

        if ($paymentsLeft->isEmpty()) {
            $contract->status = 'completed';
            $contract->closed_at = $date ?? Carbon::now()->toDateString();
            $contract->left = 0;
            $justCompleted = true;

            $modifications = [
                [
                    'subject_type' => Contract::class,
                    'subject_id' => $contract->id,
                    'modification_type' => 'Modificator',
                    'field_code' => 'LoanStatus',
                    'element_code' => 'YN',
                    'old_value' => 'Y',
                    'new_value' => 'N',
                    'effective_date' => $date ?? now()->toDateString(),
                ],
            ];
            Modification::insert($modifications);
        }

        $contract->save();

        if ($justCompleted) {
            try {
                $this->releaseReserveBalancesIfClientFullyClosed(
                    clientId:   $contract->client_id,
                    contractId: $contract->id,
                    date:       $date ?? now()->format('Y-m-d'),
                );
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error(
                    "Reserve release after contract completion failed for contract #{$contract->id}: " . $e->getMessage()
                );
            }
        }
    }

    public function previewPayment(Request $request): JsonResponse
    {
        $request->validate([
            'contract_id'       => 'required|exists:contracts,id',
            'amount'            => 'required|numeric|min:0.01',
            'date'              => 'nullable|date',
            // The same values as make-payment (restored 2026-12-17).
            'payment_mechanism' => 'nullable|in:early_split,prepayment,interest,principal',
            'payment_ids'       => 'nullable|array',
            'payment_ids.*'     => 'integer|exists:payments,id',
        ], [
            'payment_mechanism.in' => 'The payment mechanism must be early_split, prepayment, interest or principal.',
        ]);

        $contract = Contract::findOrFail($request->contract_id);
        $date     = $request->date ?? now()->toDateString();

        if ($error = $this->postingDatePolicy->validatePaymentDate($date)) {
            return $error;
        }
        $breakdown = $this->paymentService->previewPaymentBreakdown(
            $contract,
            (float) $request->amount,
            $date,
            // C7: the same default as make-payment, so the preview shows what it will do.
            $request->input('payment_mechanism', 'prepayment'),
            $request->input('payment_ids', [])
        );
        return response()->json(array_merge(
            ['total_amount' => (float) $request->amount],
            $breakdown
        ));
    }

    /**
     * Recalculate late-payment interest for a contract's schedule without recording
     * a payment — lets the frontend refresh the table ahead of an actual payment.
     */
    public function recalculateSchedule(Request $request): JsonResponse
    {
        $request->validate([
            'contract_id' => 'required|exists:contracts,id',
            'date'        => 'nullable|date',
        ]);

        $contract = Contract::findOrFail($request->contract_id);
        $date     = $request->date ?? now()->toDateString();

        if ($error = $this->postingDatePolicy->validate($date)) {
            return $error;
        }

        if ($contract->payment_type === 'amortized') {
            $this->paymentService->recalculateLatePaymentInterest($contract, $date);
        }

        return response()->json([
            'message' => 'Schedule recalculated successfully.',
        ]);
    }

    public function makeFullPayment(Request $request): JsonResponse
    {
        $idempotencyKey = $request->header('Idempotency-Key');
        // Nothing has been written when a request is rejected: release the key so
        // a corrected retry with the same key is processed instead of getting 409.
        $reject = function (JsonResponse $response) use ($idempotencyKey): JsonResponse {
            if ($idempotencyKey) {
                IdempotencyKey::where('key', $idempotencyKey)->update(['locked_at' => null]);
            }
            return $response;
        };

        $request->validate([
            'contract_id'           => 'required|integer',
            'amount'                => 'required|numeric|min:0',
            'posting_date'          => 'nullable|date_format:Y-m-d',
            'contract_created_date' => 'nullable|date_format:Y-m-d',
        ]);

        $contract    = Contract::findOrFail($request->contract_id);
        $totalAmount = $request->amount;
        $payer       = $request->payer;
        $cash        = $request->cash;
        $date        = self::postingDate($request);
        $today       = Carbon::now()->format('Y-m-d');

        // T1: the make-full-payment route reaches here directly, not via makePayment(),
        // so it needs the same open/disbursed check (a payoff of an undisbursed contract
        // drove 16200 negative and refunded a fee that was never charged).
        if ($error = $this->ensureContractOpenForPayment($contract)) {
            return $reject($error);
        }

        if ($error = $this->postingDatePolicy->validatePaymentDate($date)) {
            return $reject($error);
        }

        if ($error = $this->validateFullPaymentContext($contract, $date)) {
            return $reject($error);
        }

        // The amount is checked against the payoff for the PAYMENT date: the
        // interest share is derived from it (amount − principal − penalty), so a
        // quote made for another day would be booked as wrong interest income.
        $quote = $this->calculateFullPaymentQuote($contract, $date);
        $isCash = filter_var($cash, FILTER_VALIDATE_BOOLEAN);
        $expectedAmount = $isCash ? $quote['cash_amount'] : $quote['full_payment_amount'];
        // Cash may be settled at the exact payoff or rounded to 10 dram.
        $accepted = array_unique($isCash
            ? [$quote['full_payment_amount'], $quote['cash_amount']]
            : [$quote['full_payment_amount']]);
        $matches = collect($accepted)->contains(fn ($a) => abs((float) $totalAmount - (float) $a) <= 0.01);

        if (!$matches) {
            return $reject(response()->json([
                'success'         => false,
                'error_code'      => 'AMOUNT_MISMATCH',
                'message'         => "Full payment amount for {$date} must be {$expectedAmount}.",
                'expected_amount' => $expectedAmount,
                'quote'           => $quote,
            ], 422));
        }

        // N5: set by makePayment() when the client paid more than the payoff. The payoff
        // itself is processed on $totalAmount; the excess is received and refunded.
        $overpayment = round((float) $request->attributes->get('overpayment', 0), 2);
        $received    = round((float) $totalAmount + $overpayment, 2);

        return DB::transaction(function () use ($request, $reject, $idempotencyKey, $contract, $totalAmount, $payer, $cash, $date, $today, $overpayment, $received) {
            // Row lock: a second full payment (double click, two tabs) waits here
            // and then sees the contract already completed.
            $contract = Contract::whereKey($contract->id)->lockForUpdate()->first();
            if ($contract->status !== 'initial') {
                return $reject(response()->json([
                    'success'    => false,
                    'error_code' => 'CONTRACT_NOT_OPEN',
                    'message'    => 'The contract is already closed.',
                ], 422));
            }

            $motherAmount = $contract->provided_amount;
            $payerClientId = $this->resolvePayerClientId($payer);

            $type = HistoryType::where('name', 'full_payment')->first();
            $purpose = Contract::FULL_PAYMENT;

            // Order, history and deal show what the client actually handed over.
            $newOrder = $this->generateOrder($contract, $received, $purpose, 'in', $cash, Order::FULL_FILTER, $date);

            $history = History::create([
                'amount' => $received,
                'type_id' => $type->id,
                'user_id' => auth()->id(),
                'order_id' => $newOrder->id,
                'contract_id' => $contract->id,
                'date' => $date,
            ]);

            $deal = $this->createDeal($received, null, null, null, null, 'in', $contract->id, $contract->client->id, $newOrder->id, $cash, null, Contract::FULL_PAYMENT, 'full_payment', $history->id, null, null, null, $date, $payerClientId);
            $oldPaymentAmount = $this->calcPaidAmount($contract);
            $fullPaymentResult = $this->paymentService->processFullPayment($contract, $totalAmount, $payer, $cash, $deal->id,$date);
            $paymentId = $fullPaymentResult['payment_id'];
            $prepaymentRefundAmount = $fullPaymentResult['refund_amount'];
            $interestAmount = (float) ($fullPaymentResult['interest_amount'] ?? 0);
            $penaltyAmount  = (float) ($fullPaymentResult['penalty_amount'] ?? 0);
            $newPaymentAmount = $oldPaymentAmount + $totalAmount;
            $deal->payment_id = $paymentId;
            $deal->principal_amount = $motherAmount;
            $deal->interest_amount  = $interestAmount;
            $deal->penalty          = $penaltyAmount;
            $deal->save();

            $principalFromBucket = (float) ($fullPaymentResult['principal_from_bucket'] ?? 0);
            $cashPrincipal       = round(max(0, (float) $motherAmount - $principalFromBucket), 2);

            // LP-1: a loss client's loan is written off (principal on 86000, interest on
            // 86001), so the payoff is income and a recovery, as in makePayment(): the
            // rules come from resolveEvent() (pay_principal_loss[_cash] Cr 63015,
            // pay_interest_amount_loss[_cash] Cr 60120). The document types stay the
            // standard ones, which the payoff reversal and the deal edit look for.
            $class = $contract->postingClass(); // LP-9
            if ($cashPrincipal > 0) {
                $documentType = $cash ? 'pay_mother_amount_cash' : 'pay_mother_amount';
                $this->createAccountingTransaction(
                    $contract, $cashPrincipal, $this->resolveEvent('pay_mother_amount', $class, $cash, 'principal'),
                    'mother_amount_payment', $deal->id, $date, false, $documentType
                );
            }
            if (($interestAmount) > 0) {
                $documentType = $cash ? 'pay_interest_amount_cash' : 'pay_interest_amount';
                $this->createAccountingTransaction(
                    $contract, ($interestAmount), $this->resolveEvent('pay_interest_amount', $class, $cash),
                    'interest_payment', $deal->id, $date, false, $documentType
                );
            }
            if ($class === 'loss') {
                if ($cashPrincipal > 0) {
                    $this->createAccountingTransaction(
                        $contract, $cashPrincipal, 'recovery_principal', 'principal_recovery',
                        $deal->id, $date, false, DocumentJournal::RECOVERY_PRINCIPAL
                    );
                }
                if ($interestAmount > 0) {
                    $this->createAccountingTransaction(
                        $contract, $interestAmount, 'recovery_interest', 'interest_recovery',
                        $deal->id, $date, false, DocumentJournal::RECOVERY_INTEREST
                    );
                }
            }

            $balanceRow = $this->partnerAccountBalancesSubquery($date)
                ->where('u.partner_id', $contract->client_id)
                ->where('ca.code', '16200')
                ->first();

            $account16200Balance = $balanceRow ? $balanceRow->balance : 0;

            if (abs($account16200Balance) > 0) {
                $this->createAccountingTransaction(
                    $contract,
                    abs($account16200Balance),
                    'close_contract_rule',
                    'contract_closure',
                    $deal->id,
                    $date
                );
            }
            $contract->closed_at = $date;
            $contract->save();
            Modification::create([
                'subject_type' => Contract::class,
                'subject_id' => $contract->id,
                'modification_type' => 'Modificator',
                'field_code' =>'AmountsPaid',
                'element_code' => 'Amount',
                'old_value' => (string)$oldPaymentAmount,
                'new_value' => (string)($newPaymentAmount),
                'effective_date' => $date,
            ]);

            // Payoff (and the 16200 closure above) changes the net balance: zero the
            // reserve if the client has no open contracts left, else bring it to target.
            $this->syncClientReserveToTarget($contract->client_id, $date, $contract->id);

            // ── Backdated payoff: the nightly job kept accruing interest, penalty and
            //    reserve for the days after the payment date — remove those postings,
            //    then bring the reserve to target as of today, so client-level
            //    corrections posted on those days leave no leftover on 16605PC/PS. ──
            if ($date < $today) {
                $this->paymentService->removeDailyAccrualsAfter($contract, $date);
                $this->syncClientReserveToTarget($contract->client_id, $today, $contract->id);
            }

            // ── B4: refund whatever bucket amount could not be offset against payoff ──
            if ($prepaymentRefundAmount > 0) {
                $prepaymentRefundOrder = $this->generateOrder(
                    $contract, $prepaymentRefundAmount, Order::REFUND_PREPAYMENT, 'out', $cash, Order::REFUND_PREPAYMENT_FILTER, $date
                );
                $prepaymentRefundType = HistoryType::where('name', 'prepayment_refund')->first();

                History::create([
                    'amount'      => $prepaymentRefundAmount,
                    'type_id'     => $prepaymentRefundType->id,
                    'user_id'     => auth()->user()->id,
                    'order_id'    => $prepaymentRefundOrder->id,
                    'contract_id' => $contract->id,
                    'date'        => $date,
                ]);

                $prepaymentRefundDeal = $this->createDeal(
                    $prepaymentRefundAmount, null, null, null, null, 'out', $contract->id, $contract->client->id,
                    $prepaymentRefundOrder->id, $cash, null, Order::REFUND_PREPAYMENT, Order::REFUND_PREPAYMENT_FILTER,
                    null, null, null, null, $date
                );
                DealAction::create([
                    'deal_id'         => $prepaymentRefundDeal->id,
                    'actionable_id'   => $paymentId,
                    'actionable_type' => Payment::class,
                    'amount'          => $prepaymentRefundAmount,
                    'type'            => 'refund',
                    'description'     => 'Prepayment bucket refund',
                    'date'            => $date,
                ]);
            }

            if ($overpayment > 0) {
                $this->bookOverpaymentRefund($contract, $overpayment, $cash, $date, $deal->id, $paymentId);
            }

            // Unearned lump fee, counted from the payment date (0 on/after the deadline).
            $refundAmount = $this->calculateEarlyRepaymentLumpRefund($contract, $date);
            if ($refundAmount > 0) {
                    $refundOrder = $this->generateOrder($contract, $refundAmount, Order::REFUND_LUMP, 'out', $cash, Order::REFUND_LUMP_FILTER, $date);
                    $refund_type = HistoryType::where('name', 'one_time_payment_refund')->first();

                    History::create([
                        'amount' => $refundAmount,
                        'type_id' => $refund_type->id,
                        'user_id' => auth()->user()->id,
                        'order_id' => $refundOrder->id,
                        'contract_id' => $contract->id,
                        'date' => $date,
                    ]);

                    $deal = $this->createDeal($refundAmount, null, null, null, null, 'out', $contract->id, $contract->client->id, $refundOrder->id, $cash, null, Order::REFUND_LUMP, Order::REFUND_LUMP_FILTER, null, null, null, null, $date);
                    DealAction::create([
                        'deal_id' => $deal->id,
                        'actionable_id' => $paymentId,
                        'actionable_type' => Payment::class,
                        'amount' => $refundAmount,
                        'type' => 'refund',
                        'description' => 'Refund payment',
                        'date' => $date,
                    ]);
                    $payload = ['success' => 'success', 'message' => 'Full payment created successfully with a lump sum refund', 'refund_amount' => $refundAmount, 'prepayment_refund_amount' => $prepaymentRefundAmount, 'overpayment_refund_amount' => $overpayment];
                    if ($idempotencyKey) {
                        IdempotencyKey::where('key', $idempotencyKey)->update(['status_code' => 200, 'response' => json_encode($payload), 'locked_at' => null]);
                    }
                    return response()->json($payload);
            }
            if ($refundAmount > 0 || $prepaymentRefundAmount > 0 || $overpayment > 0) {
                $payload = ['success' => 'success', 'message' => 'Full payment created successfully with a refund', 'refund_amount' => $refundAmount ?? 0, 'prepayment_refund_amount' => $prepaymentRefundAmount, 'overpayment_refund_amount' => $overpayment];
                if ($idempotencyKey) {
                    IdempotencyKey::where('key', $idempotencyKey)->update(['status_code' => 200, 'response' => json_encode($payload), 'locked_at' => null]);
                }
                return response()->json($payload);
            }

            $payload = ['success' => 'success', 'message' => 'Full payment created successfully'];
            if ($idempotencyKey) {
                IdempotencyKey::where('key', $idempotencyKey)->update(['status_code' => 200, 'response' => json_encode($payload), 'locked_at' => null]);
            }
            return response()->json($payload);
        });
    }

    /**
     * N5: the part of a payment above the payoff. It is received with the payoff
     * (Dr bank/cash, Cr 39920 on the full-payment deal) and returned at once
     * (Dr 39920, Cr bank/cash on its own 'out' deal), so 39920 nets to zero and
     * nothing is booked as income. The refund deal hangs off the payoff's Payment
     * row like the prepayment / lump refunds, so FullPaymentDealReversalService
     * reverses it together with the payoff.
     *
     * Both legs use the prepayment_refund rule (the receipt as its exact
     * counter-entry): prepayment_received credits 39220, not 39920, so pairing the
     * two rules would not net to zero.
     */
    private function bookOverpaymentRefund(Contract $contract, float $amount, $cash, string $date, int $fullPaymentDealId, $paymentId): void
    {
        $isCash     = filter_var($cash, FILTER_VALIDATE_BOOLEAN);
        $refundRule = $isCash ? 'prepayment_refund_cash' : 'prepayment_refund';

        if (!\App\Models\PostingRule::where('business_event_filter', $refundRule)->exists()) {
            throw new \RuntimeException("Posting rule {$refundRule} not found");
        }

        $this->createAccountingTransaction(
            $contract, $amount, $refundRule, 'overpayment_received', $fullPaymentDealId, $date, true, 'overpayment_received'
        );

        $order = $this->generateOrder(
            $contract, $amount, Order::REFUND_OVERPAYMENT, 'out', $cash, Order::REFUND_OVERPAYMENT_FILTER, $date
        );
        $history = History::create([
            'amount'      => $amount,
            'type_id'     => HistoryType::where('name', 'overpayment_refund')->firstOrFail()->id,
            'user_id'     => auth()->id(),
            'order_id'    => $order->id,
            'contract_id' => $contract->id,
            'date'        => $date,
        ]);
        $refundDeal = $this->createDeal(
            $amount, null, null, null, null, 'out', $contract->id, $contract->client->id,
            $order->id, $cash, null, Order::REFUND_OVERPAYMENT, Order::REFUND_OVERPAYMENT_FILTER,
            $history->id, null, null, null, $date
        );
        DealAction::create([
            'deal_id'         => $refundDeal->id,
            'actionable_id'   => $paymentId,
            'actionable_type' => Payment::class,
            'amount'          => $amount,
            'type'            => 'refund',
            'description'     => 'Overpayment refund',
            'date'            => $date,
        ]);

        $this->createAccountingTransaction(
            $contract, $amount, $refundRule, 'overpayment_refund', $refundDeal->id, $date, false, 'overpayment_refund'
        );
    }

    private function ensureContractOpenForPayment(Contract $contract): ?JsonResponse
    {
        if ($contract->status !== Contract::STATUS_INITIAL) {
            return response()->json([
                'success'    => false,
                'error_code' => 'CONTRACT_NOT_OPEN',
                'message'    => 'The contract is not open (status: ' . $contract->status . '); payments cannot be accepted.',
            ], 422);
        }

        if (!Contract::whereKey($contract->id)->provided()->exists()) {
            return response()->json([
                'success'    => false,
                'error_code' => 'CONTRACT_NOT_DISBURSED',
                'message'    => 'The contract has not been disbursed yet; payments cannot be accepted.',
            ], 422);
        }

        return null;
    }

    /**
     * A full payment may only close an open contract, on or after its start, and
     * only as the last operation: a later payment would already have been split
     * using a balance this payoff now says was zero.
     */
    private function validateFullPaymentContext(Contract $contract, string $date): ?JsonResponse
    {
        if ($contract->status !== 'initial') {
            return response()->json([
                'success'    => false,
                'error_code' => 'CONTRACT_NOT_OPEN',
                'message'    => 'The contract is already closed.',
            ], 422);
        }

        if ($contract->date && $date < Carbon::parse($contract->date)->toDateString()) {
            return response()->json([
                'success'    => false,
                'error_code' => 'BEFORE_CONTRACT_DATE',
                'message'    => 'Payment date cannot be before the contract date.',
            ], 422);
        }

        return $this->laterOperationsError($contract, $date);
    }

    /**
     * Partial principal payment, booked like make-payment (Q4b): the money pays the
     * penalty due on the posting date first, the rest reduces principal. Everything
     * (order, deal, schedule, postings) is on the posting date, in one transaction.
     * `amount` is all the money received, penalty included.
     */
    public function payPartial(Request $request): JsonResponse
    {
        $request->validate([
            'contract_id'  => 'required|exists:contracts,id',
            'amount'       => 'required|numeric|min:0.01',
            'posting_date' => 'nullable|date_format:Y-m-d',
            'contract_created_date' => 'nullable|date_format:Y-m-d',
        ]);

        // C10-5: the same date as make-payment and make-full-payment (B14).
        $date = self::postingDate($request);

        // Before anything that is created below.
        if ($error = $this->ensureContractOpenForPayment(Contract::findOrFail($request->contract_id))) {
            return $error;
        }

        if ($error = $this->postingDatePolicy->validatePaymentDate($date)) {
            return $error;
        }

        if ($error = $this->laterOperationsError(Contract::findOrFail($request->contract_id), $date)) {
            return $error;
        }

        DB::beginTransaction();

        try {
            // Row lock, then check again (see makePayment()).
            $contract = Contract::whereKey($request->contract_id)->lockForUpdate()->firstOrFail();
            if ($error = $this->ensureContractOpenForPayment($contract)
                ?? $this->laterOperationsError($contract, $date)) {
                DB::rollBack();
                return $error;
            }

            $cash       = filter_var($request->cash, FILTER_VALIDATE_BOOLEAN);
            $payer      = $request->payer;
            $is_recount = $request->is_recount;
            $amount     = (float) $request->amount;
            if ($cash) {
                $amount = round($amount, 2);
            }

            // As of the posting date (Q14): only a penalty that existed on that date.
            // C10-3: on the late-recalculated row amounts, as the quote and make-payment
            // charge it (B05); the stored amounts gave a smaller penalty.
            $lateAmounts      = $this->paymentService->latePenaltyAmounts($contract, $date);
            $penaltyDue       = (float) $this->countPenalty($contract->id, $date, $lateAmounts)['penalty_amount'];
            $principalPart    = round(max(0, $amount - $penaltyDue), 2);
            $providedAmount   = (float) $contract->provided_amount;

            if ($principalPart > 0 && $providedAmount <= 0) {
                DB::rollBack();
                return response()->json([
                    'message' => 'You have already paid the principal amount.'
                ], 400);
            }

            if ($principalPart > $providedAmount) {
                DB::rollBack();
                return response()->json([
                    'message'     => 'The amount entered is greater than the remaining principal amount plus the penalty.',
                    'max_allowed' => round($providedAmount + $penaltyDue, 2),
                    'penalty'     => round($penaltyDue, 2),
                ], 400);
            }

            // ===== Order / History / Deal =====
            $history_type = HistoryType::where('name', 'partial_payment')->first();
            $client_name  = $contract->client->name.' '.$contract->client->surname.' '.$contract->client->middle_name;
            $new_order    = $this->createNumberedOrderByDate([
                'contract_id' => $contract->id,
                'type'        => 'in',
                'title'       => 'Օրդեր',
                'pawnshop_id' => auth()->user()->pawnshop_id,
                'order'       => $this->getOrder($cash, 'in'),
                'amount'      => $amount,
                'rep_id'      => '2211',
                'date'        => $date,
                'client_name' => $client_name,
                'purpose'     => Contract::PARTIAL_PAYMENT,
                'cash'        => $cash,
                'filter'      => Order::PARTIAL_FILTER,
                'user_id'     => auth()->id(),
            ]);
            $history = History::create([
                'amount'      => $amount,
                'user_id'     => auth()->user()->id,
                'type_id'     => $history_type->id,
                'order_id'    => $new_order->id,
                'contract_id' => $contract->id,
                'date'        => $date,
            ]);
            $deal = $this->createDeal(
                $amount, null, null, null, null,
                'in',
                $contract->id,
                $contract->client->id,
                $new_order->id,
                $cash,
                null,
                Contract::PARTIAL_PAYMENT,
                'partial_payment',
                $history->id,
                null,
                null,
                null,
                $date,
                $this->resolvePayerClientId($payer)
            );
            if ($is_recount) {
                $deal->is_recount = $is_recount;
            }

            $journal = DocumentJournal::where('journalable_type', Contract::class)
                ->where('journalable_id', $contract->id)
                ->firstOrFail();

            $old = $this->calcPaidAmount($contract);

            // DE-7: the open rows as they are before this payment, at full precision, so
            // that deleting it (AdminControllerNew::handlePartialPaymentDeal) puts the
            // schedule back exactly; the per-row history holds 2-decimal values.
            $this->paymentService->recordScheduleSnapshot($contract, $deal->id, $date);

            // ===== Penalty first (Q4b) =====
            $penaltyResult = $this->paymentService->payPenaltyFirst(
                $contract, $amount, $payer, $cash, $deal->id, $journal->id, $date, $lateAmounts
            );
            $principalPart = round((float) $penaltyResult['amount'], 2);

            $history->penalty    = $penaltyResult['penalty'];
            $history->delay_days = $penaltyResult['delay_days'];
            $deal->penalty       = $penaltyResult['penalty'];
            $deal->delay_days    = $penaltyResult['delay_days'];

            // ===== Principal =====
            if ($principalPart > 0) {
                $deal->payment_id = $this->paymentService->payPartial(
                    $contract, $principalPart, $payer, $cash, $deal->id, $date, $is_recount
                );

                $class    = $contract->postingClass(); // LP-9: written-off loans keep the loss rules
                $clientId = $contract->client_id;
                $docNum   = Transaction::getNextDocumentNumber();

                $rule = $this->getPostingRule($this->resolveEvent('pay_mother_amount', $class, $cash, 'principal'));
                $this->postEntry(
                    $date,
                    $docNum,
                    DocumentJournal::PAY_MOTHER_AMOUNT,
                    $principalPart,
                    'mother_amount_payment',
                    $rule->debit_account_id,
                    $rule->credit_account_id,
                    $deal->id,
                    $journal->id,
                    $clientId,
                    $contract->id,
                    $rule,
                    $contract
                );

                // Write-off reversal: Dr null / Cr 86000 (principal recovery), as in makePayment().
                if ($class === 'loss') {
                    $recovery = PostingRule::where('business_event_filter', 'recovery_principal')->first();
                    $this->postEntry(
                        $date,
                        $docNum,
                        DocumentJournal::RECOVERY_PRINCIPAL,
                        $principalPart,
                        'principal_recovery',
                        $recovery->debit_account_id,
                        $recovery->credit_account_id,
                        $deal->id,
                        $journal->id,
                        $clientId,
                        $contract->id,
                        $recovery,
                        $contract
                    );
                }
            }
            $deal->principal_amount = $principalPart;

            $history->save();
            $deal->save();

            $this->updateContractStatus($contract, $date);
            $this->activityService->log(
                'partial_payment',
                "Partial payment: {$amount} AMD for contract #{$contract->id} and deal #{$deal->id}",
                Contract::class,
                $contract->id
            );
            Modification::create([
                'subject_type'      => Contract::class,
                'subject_id'        => $contract->id,
                'modification_type' => 'Modificator',
                'field_code'        => 'AmountsPaid',
                'element_code'      => 'Amount',
                'old_value'         => (string) $old,
                'new_value'         => (string) ($old + $amount),
                'effective_date'    => $date,
            ]);

            $successPayload = [
                'success'   => 'success',
                'message'   => 'Partial payment processed successfully!',
                'penalty'   => (float) $penaltyResult['penalty'],
                'principal' => $principalPart,
            ];
            // C10-4: a retry with the same key gets this answer back instead of a second
            // partial payment. Stored in the payment's transaction, as in makePayment().
            if ($idempotencyKey = $request->header('Idempotency-Key')) {
                IdempotencyKey::where('key', $idempotencyKey)->update([
                    'status_code' => 200,
                    'response'    => json_encode($successPayload),
                    'locked_at'   => null,
                ]);
            }

            DB::commit();

            // Backdated: the nightly accruals after $date were made on the old
            // balance, so recalculate them (same as makePayment()).
            if ($date < now()->toDateString()) {
                $lastCalculatedDate = DocumentJournal::where('journalable_id', $journal->id)
                    ->where('journalable_type', DocumentJournal::class)
                    ->whereIn('document_type', [
                        DocumentJournal::EFFECTIVE_RATE_AMOUNT,
                        DocumentJournal::INTEREST_RATE_AMOUNT,
                        DocumentJournal::RESERVE_GENERAL_AMOUNT,
                        DocumentJournal::RESERVE_SPECIAL_AMOUNT,
                        DocumentJournal::PENALTY_RATE_AMOUNT,
                    ])
                    ->max('date');

                if ($lastCalculatedDate && $lastCalculatedDate >= $date) {
                    $from = Carbon::parse($date)->addDay()->toDateString();
                    $to   = max($lastCalculatedDate, now()->toDateString());
                    RecalculateContractRangeJob::dispatch($contract->id, $from, $to);
                }
            }

            return response()->json($successPayload);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Payment failed: '.$e->getMessage()
            ], 500);
        }
    }
    public function executeItem(ExecuteItemRequest $request)
    {
        DB::beginTransaction();
        try {
            $contractId = $request->contract_id;
            $executedAmount = $request->amount;
            $buyerInfo = $request->buyer_info;
            $num = $request->rep_id;
            $cash = false;


            $contract = Contract::findOrFail($contractId);
            $client_name = $contract->client->name.' '.$contract->client->surname.' '.$contract->client->middle_name;
            if ($contract->status === Contract::STATUS_EXECUTED) {
                throw new \Exception("This contract has already been executed.");
            }
            $contract->status = 'executed';
            $contract->executed = $request->amount;
            $contract->left = 0;
            $contract->closed_at = Carbon::now()->setTimezone('Asia/Yerevan')->format('Y-m-d');
            $contract->save();

            Payment::where('contract_id',$contractId)
                ->where('paid','<=',0)
                ->where('status','initial')
                ->delete();

            Payment::where('contract_id',$contractId)
                ->where('paid','>',0)
                ->where('status','initial')
                ->update([
                    'status' => 'completed'
                ]);
            $order_id = $this->getOrder($cash,'in');
            $res = [
                'contract_id' => $contract->id,
                'type' => 'in',
                'title' => 'Օրդեր',
                'pawnshop_id' => auth()->user()->pawnshop_id,
                'order' => $order_id,
                'amount' => $executedAmount,
                //'rep_id' => '2211',
                'rep_id' => $num,
                'date' => Carbon::now()->format('Y-m-d'),
                'receiver' => $buyerInfo,
                'purpose' => Order::EXECUTION_PURPOSE,
                'client_name' => $client_name,
                'cash' => $cash,
                'filter' => Order::EXPENSE_FILTER,
                'user_id' => auth()->id(),
            ];
            $order = $this->createNumberedOrder($res);
            $type = HistoryType::where('name', 'execution')->first();

            $history = History::create([
                'amount' => $executedAmount,
                'user_id' => auth()->user()->id,
                'type_id' => $type->id,
                'order_id' => $order->id,
                'contract_id' => $contract->id,
                'date' => Carbon::now()->setTimezone('Asia/Yerevan')->format('Y-m-d'),
            ]);
            $deal = $this->createDeal($executedAmount, null,null, null,null,'in', $contract->id,null, $order->id, $cash,$buyerInfo, Order::EXECUTION_PURPOSE,'execution',$history->id,null);
            ContractAmountHistory::create([
                'contract_id' => $contract->id,
                'amount' => $contract->estimated_amount,
                'amount_type' => 'estimated_amount',
                'type' => 'out',
                'date' => now()->format('Y-m-d'),
                'deal_id' => $deal->id ?? null,
                'category_id' => $contract->category_id ?? null,
                'pawnshop_id' => auth()->user()->pawnshop_id ?? 1
            ]);
            ContractAmountHistory::create([
                'contract_id' => $contract->id,
                'amount' => $contract->provided_amount,
                'amount_type' => 'provided_amount',
                'type' => 'out',
                'date' => now()->format('Y-m-d'),
                'deal_id' => $deal->id ?? null,
                'category_id' => $contract->category_id ?? null,
                'pawnshop_id' => auth()->user()->pawnshop_id ?? 1
            ]);
            $this->activityService->log(
                'execute_item',
                "Contract executed. Amount: {$executedAmount} AMD and deal #{$deal->id}",
                Contract::class,
                $contractId
            );

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Execution processed successfully!'
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Execution failed: ' . $e->getMessage()
            ], 500);
        }
    }

    public function bulkUpdate(Request $request): JsonResponse
    {
        $request->validate([
            'payments'                    => ['required', 'array', 'min:1'],
            'payments.*.id'               => ['required', 'integer', 'exists:payments,id'],
            'payments.*.date'             => ['sometimes', 'nullable', 'date'],
            'payments.*.amount'           => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'payments.*.paid'             => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'payments.*.interest_payment' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'payments.*.principal_payment'=> ['sometimes', 'nullable', 'numeric', 'min:0'],
            'payments.*.penalty'          => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'payments.*.status'           => ['sometimes', 'nullable', 'string', 'in:initial,completed,overdue'],
        ]);

        $allowed = ['date', 'amount', 'paid', 'interest_payment', 'principal_payment', 'penalty', 'status'];

        DB::beginTransaction();
        try {
            foreach ($request->input('payments') as $row) {
                $fields = array_intersect_key($row, array_flip($allowed));

                if (empty($fields)) {
                    continue;
                }

                Payment::where('id', $row['id'])->update($fields);
            }

            DB::commit();

            return response()->json(['message' => 'Վճարումները հաջողությամբ թարմացվեցին']);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Թարմացումը ձախողվեց',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    private function calcPaidAmount(Contract $contract)
    {
        return PaymentEntry::where('contract_id', $contract->id)->sum('amount');
    }
}
