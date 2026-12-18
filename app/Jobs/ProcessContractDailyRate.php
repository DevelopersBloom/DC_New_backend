<?php

namespace App\Jobs;

use App\Models\Contract;
use App\Models\DocumentJournal;
use App\Models\Transaction;
use App\Models\ChartOfAccount;
use App\Models\PostingRule;
use App\Models\Client;
use App\Models\ClassificationHistory;
use App\Services\EffectiveRateService;
use App\Traits\ContractTrait;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use App\Traits\NotifiesOnFailure;
use Carbon\Carbon;

class ProcessContractDailyRate implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    use ContractTrait;
    use NotifiesOnFailure;

    /** NJ-1: the lines a night's accrual posts (reserve is left out: payouts post it too). */
    private const ACCRUAL_DOCUMENT_TYPES = [
        DocumentJournal::EFFECTIVE_RATE_AMOUNT,
        DocumentJournal::INTEREST_RATE_AMOUNT,
        DocumentJournal::PENALTY_RATE_AMOUNT,
        DocumentJournal::LOSS_INTEREST_EFFECTIVE,
        DocumentJournal::LOSS_INTEREST_NOMINAL,
    ];

    public function __construct()
    {
    }

    private function calculateCurrentAmortizedBalance(Contract $contract, ?string $asOfDate = null): float
    {
        $initialProvided = (float)$contract->mother;

        $fees = $initialProvided * ($contract->lump_rate / 100);
        $netAmount = $initialProvided - $fees;

        $journal = DocumentJournal::where('journalable_type', Contract::class)
            ->where('journalable_id', $contract->id)
            ->first();

        if (!$journal) return $netAmount;

        $effectiveAccrualsSum = DocumentJournal::where('journalable_id', $journal->id)
            ->where('journalable_type', DocumentJournal::class)
            ->where('document_type', DocumentJournal::EFFECTIVE_RATE_AMOUNT)
            ->sum('amount_amd');
        $asOfCutoff = fn ($q) => $q->when($asOfDate, fn ($q) => $q->where('date', '<', $asOfDate));

        $nominalAccrualsSum = DocumentJournal::where('journalable_id', $journal->id)
            ->where('journalable_type', DocumentJournal::class)
            ->whereIn('document_type', [
                DocumentJournal::INTEREST_REPAYMENT,
                DocumentJournal::PREPAYMENT_APPLY_INTEREST,
            ])
            ->tap($asOfCutoff)
            ->sum('amount_amd');

        $motherPaymentsSum = DocumentJournal::where('journalable_id', $journal->id)
            ->where('journalable_type', DocumentJournal::class)
            ->whereIn('document_type', [
                DocumentJournal::PAY_MOTHER_AMOUNT,
                DocumentJournal::PREPAYMENT_APPLY_PRINCIPAL,
            ])
            ->tap($asOfCutoff)
            ->sum('amount_amd');
        return $netAmount + $effectiveAccrualsSum - $nominalAccrualsSum - $motherPaymentsSum;

//        return $netAmount - $nominalAccrualsSum - $motherPaymentsSum;
    }

    public function handle(EffectiveRateService $effectiveRateService)
    {
        $activeContracts = Contract::where('status', 'initial')->provided()->with('client.classification')->get();
        Log::info("Contract processed");
        if ($activeContracts->isEmpty()) {
            // NJ-4: nothing to do is not a failure, so no JobFailedNotification.
            Log::info('No active contracts found to process.');
            return;
        }

        $today = Carbon::now()->format('Y-m-d');
        $systemUserId = 1;
        $errors = [];
        $skipped = 0;
        $caughtUp = 0;

        foreach ($activeContracts as $contract) {
            $journal = DocumentJournal::where('journalable_type', Contract::class)
                ->where('journalable_id', $contract->id)
                ->first();

            if (!$journal) {
                continue;
            }

            // NJ-2 (owner decision 2026-12-18): a night the job did not run is caught up
            // on the next run, each day posted with its own date, oldest first (each
            // day's effective base includes the days before it).
            $days = $this->daysToAccrue($contract, $today);
            if (count($days) > 1) {
                $caughtUp += count($days) - 1;
                Log::info("ProcessContractDailyRate: contract {$contract->id} catches up " . (count($days) - 1) . ' missed day(s) from ' . $days[0]);
            }

            foreach ($days as $date) {
                DB::beginTransaction();
                try {
                    // NJ-1: one day is accrued once per contract, however often the job
                    // runs (an operator restart, a queue retry): the second run posted the
                    // whole night again, and the next nights' effective base grew with it.
                    // Any accrual line of the contract on that date (this job, or the
                    // interest recalculation, which posts the same types) means it is done;
                    // each day is posted in one transaction, so it is all or nothing.
                    $alreadyAccrued = DocumentJournal::where('contract_id', $contract->id)
                        ->whereDate('date', $date)
                        ->whereIn('document_type', self::ACCRUAL_DOCUMENT_TYPES)
                        ->exists();
                    if ($alreadyAccrued) {
                        DB::rollBack();
                        $skipped++;
                        continue;
                    }

                    $this->accrueDay($contract, $journal, $date, $systemUserId);

                    DB::commit();
                } catch (\Exception $e) {
                    DB::rollBack();
                    Log::error("ProcessContractDailyRate failed for contract {$contract->id} on {$date}: " . $e->getMessage());
                    $errors[] = "Contract #{$contract->id} ({$date}): " . $e->getMessage();
                    // Later days would build on the missing one; the next run retries from it.
                    break;
                }
            }
        }

        $notes = ($caughtUp ? " {$caughtUp} missed contract-day(s) caught up." : '')
            . ($skipped ? " {$skipped} contract-day(s) were already accrued and were skipped." : '');

        Log::info('Finished processing all active contracts.' . $notes);

        if (empty($errors)) {
            $this->notifySuccess("{$activeContracts->count()} contract(s) processed successfully for {$today}." . $notes);
        } else {
            $this->notifyAdmins(new \RuntimeException(
                count($errors) . " of {$activeContracts->count()} contract(s) failed:\n" . implode("\n", $errors)
            ));
        }
    }

    /**
     * NJ-2: the days to post for a contract, oldest first, up to $today: from the day
     * after its last accrual line; with none yet, from the day after the disbursement
     * (provided_at), or only $today when that is unknown (imported contracts, whose
     * provided_at was never set). Days in a closed accounting period are left out.
     *
     * @return list<string>
     */
    private function daysToAccrue(Contract $contract, string $today): array
    {
        $last = DocumentJournal::where('contract_id', $contract->id)
            ->whereIn('document_type', self::ACCRUAL_DOCUMENT_TYPES)
            ->max('date');

        if ($last) {
            $from = Carbon::parse(substr((string) $last, 0, 10))->addDay();
        } elseif ($contract->provided_at) {
            $from = Carbon::parse($contract->provided_at)->startOfDay()->addDay();
        } else {
            $from = Carbon::parse($today);
        }

        $days = [];
        for ($d = $from->copy(); $d->toDateString() <= $today; $d->addDay()) {
            $day = $d->toDateString();
            if (\App\Models\AccountingPeriod::isClosed($day)) {
                Log::warning("ProcessContractDailyRate: contract {$contract->id}, {$day} is in a closed period and is not accrued.");
                continue;
            }
            $days[] = $day;
        }

        // Today is always looked at: NJ-1 skips it when it is already posted.
        if (!in_array($today, $days, true) && !\App\Models\AccountingPeriod::isClosed($today)) {
            $days[] = $today;
        }

        return $days;
    }

    /**
     * One day of accrual for one contract, dated $date: effective and nominal interest,
     * reserve and penalty (or the off-balance loss accrual). The caller holds the
     * transaction and has checked that the day is not accrued yet (NJ-1).
     */
    private function accrueDay(Contract $contract, DocumentJournal $journal, string $date, int $systemUserId): void
    {
        $lastClassificationHistory = ClassificationHistory::where('client_id', $contract->client_id)
            ->orderBy('date', 'desc')
            ->with('classification')
            ->first();
        $currentClassificationName = $lastClassificationHistory?->classification->name ?? $contract->client->classification->name;

        // LP-9 (option B): a loan written off at a move to loss keeps the
        // off-balance loss accrual (no 16201NI interest, no reserve) after the
        // client leaves loss, so its payments' loss rules find nothing on 16201NI.
        if ($currentClassificationName === 'loss' || $contract->isWrittenOff()) {
            $this->processLossInterest($contract, $journal, $date, $systemUserId);
            return;
        }

        $nextDocNum = Transaction::getNextDocumentNumber();

        $openingAmount = $this->calculateCurrentAmortizedBalance($contract, $date);
        $dailyEffectiveRate = $contract->effective_daily_rate ?? 0;
        $effectiveAmount = ($openingAmount > 0 && $dailyEffectiveRate > 0) ? ($openingAmount * $dailyEffectiveRate / 100) : 0;

        if ($effectiveAmount > 0) {
            $ruleEffective = PostingRule::where('business_event_filter', 'effective_rate_amount')->first();
            if ($ruleEffective) {
                $journalDocEffective = DocumentJournal::create([
                    'date' => $date,
                    'document_number' => $nextDocNum,
                    'document_type' => DocumentJournal::EFFECTIVE_RATE_AMOUNT,
                    'amount_amd' => $effectiveAmount,
                    'debit_partner_id' => $ruleEffective->resolveDebitPartnerId($contract),
                    'credit_partner_id' => $ruleEffective->resolveCreditPartnerId($contract),
                    'comment' => 'Daily effective interest accrual for contract #' . $contract->id,
                    'debit_account_id' => $ruleEffective->debit_account_id,
                    'credit_account_id' => $ruleEffective->credit_account_id,
                    'user_id' => $systemUserId,
                    'journalable_type' => DocumentJournal::class,
                    'journalable_id' => $journal->id,
                    'contract_id' => $contract->id,
                ]);

                Transaction::create([
                    'date' => $date,
                    'document_number' => $nextDocNum,
                    'document_type' => DocumentJournal::EFFECTIVE_RATE_AMOUNT,
                    'debit_account_id' => $ruleEffective->debit_account_id,
                    'debit_partner_id' => $ruleEffective->resolveDebitPartnerId($contract),
                    'credit_account_id' => $ruleEffective->credit_account_id,
                    'credit_partner_id' => $ruleEffective->resolveCreditPartnerId($contract),
                    'amount_amd' => $effectiveAmount,
                    'comment' => 'Daily effective interest accrual for contract #' . $contract->id,
                    'user_id' => $systemUserId,
                    'is_system' => true,
                    'transactionable_type' => DocumentJournal::class,
                    'transactionable_id' => $journalDocEffective->id,
                    'contract_id' => $contract->id,
                ]);
                $nextDocNum++;

                $this->postReserve($contract, $journal, $effectiveAmount, $date, $systemUserId, "Daily reserve for contract #{$contract->id}");
            }
        }

        $calculatedInterest = ($contract->provided_amount * $contract->interest_rate / 100);
        if ($calculatedInterest > 0) {
            $ruleInterest = PostingRule::where('business_event_filter', 'interest_rate_amount')->first();
            if ($ruleInterest) {
                $journalDocInterest = DocumentJournal::create([
                    'date' => $date,
                    'document_number' => $nextDocNum,
                    'document_type' => DocumentJournal::INTEREST_RATE_AMOUNT,
                    'amount_amd' => $calculatedInterest,
                    'debit_partner_id' => $ruleInterest->resolveDebitPartnerId($contract),
                    'credit_partner_id' => $ruleInterest->resolveCreditPartnerId($contract),
                    'comment' => 'Daily interest calculation for contract #' . $contract->id,
                    'debit_account_id' => $ruleInterest->debit_account_id,
                    'credit_account_id' => $ruleInterest->credit_account_id,
                    'user_id' => $systemUserId,
                    'journalable_type' => DocumentJournal::class,
                    'journalable_id' => $journal->id,
                    'contract_id' => $contract->id,
                ]);

                Transaction::create([
                    'date' => $date,
                    'document_number' => $nextDocNum,
                    'document_type' => DocumentJournal::INTEREST_RATE_AMOUNT,
                    'debit_account_id' => $ruleInterest->debit_account_id,
                    'debit_partner_id' => $ruleInterest->resolveDebitPartnerId($contract),
                    'credit_account_id' => $ruleInterest->credit_account_id,
                    'credit_partner_id' => $ruleInterest->resolveCreditPartnerId($contract),
                    'amount_amd' => $calculatedInterest,
                    'comment' => 'Daily interest calculation for contract #' . $contract->id,
                    'user_id' => $systemUserId,
                    'is_system' => true,
                    'transactionable_type' => DocumentJournal::class,
                    'transactionable_id' => $journalDocInterest->id,
                    'contract_id' => $contract->id,
                ]);
            }
        }

//                $isExpiredContract = !empty($contract->deadline)
//                    && Carbon::parse($contract->deadline, 'Asia/Yerevan')->startOfDay()
//                        ->lt(Carbon::parse($date, 'Asia/Yerevan')->startOfDay());

//                if ($isExpiredContract && (float) ($contract->penalty ?? 0) > 0) {
            $penaltyYesterday = (float) ($this->countPenalty(
                $contract->id,
                Carbon::parse($date, 'Asia/Yerevan')->subDay()->toDateString()
            )['penalty_amount'] ?? 0);

            $penaltyToday = (float) ($this->countPenalty($contract->id, $date)['penalty_amount'] ?? 0);
            $dailyPenaltyAmount = max(0, $penaltyToday - $penaltyYesterday);

            if ($dailyPenaltyAmount > 0) {
                $rulePenalty = PostingRule::where('business_event_filter', 'penalty_rate_amount')->first();
                if ($rulePenalty) {
                    $nextDocNum = Transaction::getNextDocumentNumber();
                    $journalDocPenalty = DocumentJournal::create([
                        'date' => $date,
                        'document_number' => $nextDocNum,
                        'document_type' => DocumentJournal::PENALTY_RATE_AMOUNT,
                        'amount_amd' => $dailyPenaltyAmount,
                        'debit_partner_id' => $rulePenalty->resolveDebitPartnerId($contract),
                        'credit_partner_id' => $rulePenalty->resolveCreditPartnerId($contract),
                        'comment' => 'Daily penalty accrual for contract #' . $contract->id,
                        'debit_account_id' => $rulePenalty->debit_account_id,
                        'credit_account_id' => $rulePenalty->credit_account_id,
                        'user_id' => $systemUserId,
                        'journalable_type' => DocumentJournal::class,
                        'journalable_id' => $journal->id,
                        'contract_id' => $contract->id,
                    ]);

                    Transaction::create([
                        'date' => $date,
                        'document_number' => $nextDocNum,
                        'document_type' => DocumentJournal::PENALTY_RATE_AMOUNT,
                        'debit_account_id' => $rulePenalty->debit_account_id,
                        'debit_partner_id' => $rulePenalty->resolveDebitPartnerId($contract),
                        'credit_account_id' => $rulePenalty->credit_account_id,
                        'credit_partner_id' => $rulePenalty->resolveCreditPartnerId($contract),
                        'amount_amd' => $dailyPenaltyAmount,
                        'comment' => 'Daily penalty accrual for contract #' . $contract->id,
                        'user_id' => $systemUserId,
                        'is_system' => true,
                        'transactionable_type' => DocumentJournal::class,
                        'transactionable_id' => $journalDocPenalty->id,
                        'contract_id' => $contract->id,
                    ]);

                    // Accrued penalty (Dr 16201NI) grows the reserve base too
                    $this->postReserve($contract, $journal, $dailyPenaltyAmount, $date, $systemUserId, "Daily penalty reserve for contract #{$contract->id}");
                }
            }
//                }
    }

    /**
     * Posts the reserve (general for 'standard', special otherwise) on a daily
     * accrual: $baseAmount × the client's reserve_percent.
     */
    private function postReserve(Contract $contract, DocumentJournal $journal, float $baseAmount, string $date, int $systemUserId, string $comment): void
    {
        $classification = $contract->client->classification;
        if (!$classification || $classification->reserve_percent <= 0) {
            return;
        }

        $reserveAmount = $baseAmount * $classification->reserve_percent / 100;
        $isStandard = $classification->name == 'standard';

        $eventFilter = $isStandard ? 'reserve_general_amount' : 'reserve_special_amount';
        $docTypeReserve = $isStandard ? DocumentJournal::RESERVE_GENERAL_AMOUNT : DocumentJournal::RESERVE_SPECIAL_AMOUNT;

        $ruleReserve = PostingRule::where('business_event_filter', $eventFilter)->first();
        if (!$ruleReserve || $reserveAmount <= 0) {
            return;
        }

        $nextDocNum = Transaction::getNextDocumentNumber();
        $journalDocReserve = DocumentJournal::create([
            'date' => $date,
            'document_number' => $nextDocNum,
            'document_type' => $docTypeReserve,
            'amount_amd' => $reserveAmount,
            'debit_partner_id' => $ruleReserve->resolveDebitPartnerId($contract),
            'credit_partner_id' => $ruleReserve->resolveCreditPartnerId($contract),
            'comment' => $comment,
            'debit_account_id' => $ruleReserve->debit_account_id,
            'credit_account_id' => $ruleReserve->credit_account_id,
            'user_id' => $systemUserId,
            'journalable_type' => DocumentJournal::class,
            'journalable_id' => $journal->id,
            'contract_id' => $contract->id,
        ]);

        Transaction::create([
            'date' => $date,
            'document_number' => $nextDocNum,
            'document_type' => $docTypeReserve,
            'debit_account_id' => $ruleReserve->debit_account_id,
            'debit_partner_id' => $ruleReserve->resolveDebitPartnerId($contract),
            'credit_account_id' => $ruleReserve->credit_account_id,
            'credit_partner_id' => $ruleReserve->resolveCreditPartnerId($contract),
            'amount_amd' => $reserveAmount,
            'comment' => $comment,
            'user_id' => $systemUserId,
            'is_system' => true,
            'transactionable_type' => DocumentJournal::class,
            'transactionable_id' => $journalDocReserve->id,
            'contract_id' => $contract->id,
        ]);
    }

    private function processLossInterest(Contract $contract, DocumentJournal $journal, string $date, int $systemUserId): void
    {
        $openingAmount    = $this->calculateCurrentAmortizedBalance($contract, $date);
        $dailyEffectiveRate = $contract->effective_daily_rate ?? 0;

        $effectiveTotalAmount = ($openingAmount > 0 && $dailyEffectiveRate > 0)
            ? round($openingAmount * $dailyEffectiveRate / 100, 2)
            : 0;

        $nominalAmount = round((float)$contract->provided_amount * (float)$contract->interest_rate / 100, 2);

        $effectiveDiffAmount = round(max(0, $effectiveTotalAmount - $nominalAmount), 2);

        // Dr: 86000 / Cr: loss_writeoff_principal credit account
        // Amount: effective interest - nominal interest
        if ($effectiveDiffAmount > 0) {
            $rule86000 = PostingRule::where('business_event_filter', 'loss_writeoff_principal')->first();
            if ($rule86000) {
                $nextDocNum = Transaction::getNextDocumentNumber();
                $doc86000 = DocumentJournal::create([
                    'date'              => $date,
                    'document_number'   => $nextDocNum,
                    'document_type'     => DocumentJournal::LOSS_INTEREST_EFFECTIVE,
                    'amount_amd'        => $effectiveDiffAmount,
                    'debit_partner_id'  => $rule86000->resolveDebitPartnerId($contract),
                    'credit_partner_id' => $rule86000->resolveCreditPartnerId($contract),
                    'comment'           => "Loss effective interest accrual for contract #{$contract->id}",
                    'debit_account_id'  => $rule86000->debit_account_id,
                    'credit_account_id' => $rule86000->credit_account_id,
                    'user_id'           => $systemUserId,
                    'journalable_type'  => DocumentJournal::class,
                    'journalable_id'    => $journal->id,
                    'contract_id'       => $contract->id,
                ]);
                Transaction::create([
                    'date'                 => $date,
                    'document_number'      => $nextDocNum,
                    'document_type'        => DocumentJournal::LOSS_INTEREST_EFFECTIVE,
                    'debit_account_id'     => $rule86000->debit_account_id,
                    'debit_partner_id'     => $rule86000->resolveDebitPartnerId($contract),
                    'debit_currency_id'    => 1,
                    'credit_account_id'    => $rule86000->credit_account_id,
                    'credit_currency_id'   => 1,
                    'credit_partner_id'    => $rule86000->resolveCreditPartnerId($contract),
                    'amount_amd'           => $effectiveDiffAmount,
                    'comment'              => "Loss effective interest accrual for contract #{$contract->id}",
                    'user_id'              => $systemUserId,
                    'is_system'            => true,
                    'disbursement_date'    => $date,
                    'transactionable_type' => DocumentJournal::class,
                    'transactionable_id'   => $doc86000->id,
                    'contract_id'          => $contract->id,
                ]);
            }
        }

        // Dr: 86001 / Cr: loss_writeoff_interest credit account
        // Amount: nominal interest
        if ($nominalAmount > 0) {
            $rule86001 = PostingRule::where('business_event_filter', 'loss_writeoff_interest')->first();
            if ($rule86001) {
                $nextDocNum = Transaction::getNextDocumentNumber();
                $doc86001 = DocumentJournal::create([
                    'date'              => $date,
                    'document_number'   => $nextDocNum,
                    'document_type'     => DocumentJournal::LOSS_INTEREST_NOMINAL,
                    'amount_amd'        => $nominalAmount,
                    'debit_partner_id'  => $rule86001->resolveDebitPartnerId($contract),
                    'credit_partner_id' => $rule86001->resolveCreditPartnerId($contract),
                    'comment'           => "Loss nominal interest accrual for contract #{$contract->id}",
                    'debit_account_id'  => $rule86001->debit_account_id,
                    'credit_account_id' => $rule86001->credit_account_id,
                    'user_id'           => $systemUserId,
                    'journalable_type'  => DocumentJournal::class,
                    'journalable_id'    => $journal->id,
                    'contract_id'       => $contract->id,
                ]);
                Transaction::create([
                    'date'                 => $date,
                    'document_number'      => $nextDocNum,
                    'document_type'        => DocumentJournal::LOSS_INTEREST_NOMINAL,
                    'debit_account_id'     => $rule86001->debit_account_id,
                    'debit_partner_id'     => $rule86001->resolveDebitPartnerId($contract),
                    'debit_currency_id'    => 1,
                    'credit_account_id'    => $rule86001->credit_account_id,
                    'credit_currency_id'   => 1,
                    'credit_partner_id'    => $rule86001->resolveCreditPartnerId($contract),
                    'amount_amd'           => $nominalAmount,
                    'comment'              => "Loss nominal interest accrual for contract #{$contract->id}",
                    'user_id'              => $systemUserId,
                    'is_system'            => true,
                    'disbursement_date'    => $date,
                    'transactionable_type' => DocumentJournal::class,
                    'transactionable_id'   => $doc86001->id,
                    'contract_id'          => $contract->id,
                ]);
            }
        }
    }
}
