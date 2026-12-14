<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

class DocumentJournal extends Model
{
    use HasFactory,SoftDeletes;

    protected $table = 'documents_journal';

    const REMINDER_ORDER_TYPE = 'Հիշարար օրդեր';
    const LOAN_NDM_TYPE      = 'Ներգրավված Դրամական Միջոցներ';
    const LOAN_ATTRACTION    = 'Վարկի ներգրավում';
    const EFFECTIVE_RATE     = 'Արդյունավետ տոկոսի հաշվարկում';
    const INTEREST_RATE      = 'Տոկոսի հաշվարկում';
    const INTEREST_ACCRUAL_TYPES = [self::EFFECTIVE_RATE, self::INTEREST_RATE];

    const INTEREST_REPAYMENT = 'Տոկոսի մարում';
    const LOAN_REPAYMENT = 'Վարկի մարում';
    const TAX_REPAYMENT = 'Հարկի գանձում տոկոսի մարումից';
    const PAY_INTEREST_AMOUNT = 'Տոկոսի մարում';
    const PROVIDE_CONTRACT_AMOUNT = 'Վարկի Տրամադրում-անվանական գումար';
    const PAY_MOTHER_AMOUNT = 'Վարկերի մարում անվանական արժեքով';
    const PAY_MOTHER_AMOUNT_CASH = 'pay_mother_amount_cash';
    // Full-payment flow (createAccountingTransaction) stores the posting-rule
    // key as document_type, so these variants exist alongside the ones above.
    const PAY_MOTHER_AMOUNT_TRANSFER = 'pay_mother_amount';
    const PAY_INTEREST_AMOUNT_TRANSFER = 'pay_interest_amount';
    const PAY_INTEREST_AMOUNT_CASH = 'pay_interest_amount_cash';
    const PROVIDED_AMOUNT_CHANGE = 'Վերականգնումներ ընդհանուր պահուստին իրականացված հատկացումների մասով';
    const PROVIDE_SPECIAL_AMOUNT_CHANGE = 'Վերականգնումներ հատուկր պահուստին իրականացված հատկացումների մասով';
    const RESERVE_SPECIAL_AMOUNT = 'Հատկացումներ հատուկ պահուստին';
    const RESERVE_GENERAL_AMOUNT = 'Հատկացումներ ընդհանուր պահուստին';

    const EFFECTIVE_RATE_AMOUNT = 'Տոկոսային եկամուտ արդյունավետ';
    const INTEREST_RATE_AMOUNT = 'Տոկոսային եկամուտ անվանական';
    const PENALTY_RATE_AMOUNT = 'Տուգանքի հաշվեգրում';
    const PAY_PENALTY_AMOUNT = 'Տուգանքի մարում';
    const CLASSIFICATION = 'Պահուստների միջև վերադասակարգում';
    const LOSS_RESERVE_AMOUNT = 'Վարկերի դուրս գրում-անվանական արժեքով';
    const LOSS_RESERVE_EFFECTIVE = 'Վարկերի դուրս գրում-արդյունավետ արժեքով';
    const LOSS_RESERVE = 'Վարկի դուրս գրում';
    const OFF_BALANCE_INCOMING  = 'Արտաբալան Մուտքային';
    const OFF_BALANCE_OUTGOING  = 'Արտաբալանսային Ելքային';
    const RECOVERY_PRINCIPAL    = 'Հիմնական գումարի վերականգնում';
    const RECOVERY_INTEREST     = 'Տոկոսի վերականգնում';
    const LOSS_WRITEOFF_NET_TRANSFER = 'Վարկի դուրս գրում - ընդհանուր գումարի տեղաշարժ';
    const LOSS_INTEREST_EFFECTIVE    = 'Կորստի արդյունավետ տոկոս';
    const LOSS_INTEREST_NOMINAL      = 'Կորստի անվանական տոկոս';
    const LOSS_PENALTY               = 'Կորստի տուգանք';
    const PREPAYMENT_RECEIVED        = 'Կանխավճար ստացված';
    const PREPAYMENT_APPLY_PRINCIPAL = 'Կանխավճարի կիրառում - մայր գումար';
    const PREPAYMENT_APPLY_INTEREST  = 'Կանխավճարի կիրառում - տոկոս';
    const PREPAYMENT_REFUND          = 'Կանխավճարի ետվերադարձ';
    protected $fillable = [
        'date',
        'operation_number',
        'operation_name',

        'document_number',
        'document_type',

        'amount_amd',
        'currency_id',
        'amount_currency',

        'debit_partner_id',
        'credit_partner_id',
        'debit_account_id',
        'credit_account_id',
        'ndm_repayment_id',

        'cash',
        'pawnshop_id',

        'comment',
        'user_id',

        'journalable_type',
        'journalable_id',
        'deal_id',
        'contract_id',
        'payer_client_id',
    ];

    protected $casts = [
        'date'                       => 'date:Y-m-d',
        'cash'                       => 'boolean',
        'amount_amd'                 => 'decimal:2',
        'amount_currency'            => 'decimal:2',
    ];
    /** A Տոկոսի / Վարկի մարում or tax row of an NDM loan whose cash deal is $deal. */
    private static function isNdmRepaymentDeal(DocumentJournal $journal, ?Deal $deal): bool
    {
        return $deal
            && $deal->filter_type === Deal::NDM_DEAL
            && in_array($journal->document_type, [self::INTEREST_REPAYMENT, self::LOAN_REPAYMENT, self::TAX_REPAYMENT], true);
    }

    /**
     * NDM5: the ledger rows of an NDM loan's repayment rows (interest, principal, tax),
     * each hung on its own row (they used to hang on the loan's base journal). A soft
     * delete of the loan reaches them through LoanNdm::deleting, which deletes each
     * row; a force delete of the loan uses this query so none is left behind.
     */
    public static function ndmRepaymentTransactions(?string $loanType, $loanId)
    {
        $ids = self::withTrashed()->where('journalable_type', $loanType)
            ->where('journalable_id', $loanId)
            ->whereIn('document_type', [self::INTEREST_REPAYMENT, self::LOAN_REPAYMENT, self::TAX_REPAYMENT])
            ->pluck('id');

        return Transaction::query()
            ->where('transactionable_type', self::class)
            ->whereIn('transactionable_id', $ids);
    }

    /**
     * Repeats (+1) or takes back (-1) an NDM deal's movement in the pawnshop's cash
     * or bank box: in-deals add money, out-deals take it.
     */
    private static function moveNdmDealCash(Deal $deal, int $direction): void
    {
        if (!$deal->pawnshop_id || (float) $deal->amount <= 0) {
            return;
        }
        $pawnshop = Pawnshop::find($deal->pawnshop_id);
        if (!$pawnshop) {
            return;
        }
        $column = $deal->cash ? 'cashbox' : 'bank_cashbox';
        $sign = $deal->type === Deal::IN_DEAL ? 1 : -1;
        $pawnshop->{$column} = (float) ($pawnshop->{$column} ?? 0) + $sign * $direction * (float) $deal->amount;
        $pawnshop->save();
    }

    protected static function booted(): void
    {
        parent::booted();
        // Carry the payer (the "another payer" client) down from the deal this
        // journal row belongs to, so payer info is queryable straight off the journal.
        static::creating(function (DocumentJournal $journal) {
            if (empty($journal->payer_client_id) && !empty($journal->deal_id)) {
                $journal->payer_client_id = Deal::whereKey($journal->deal_id)->value('payer_client_id');
            }
        });
//        static::created(function (DocumentJournal $journal) {
//            $journal->loadMissing(['debitAccount', 'creditAccount']);
//
//            $debitCode = $journal->debitAccount->code ?? '';
//            $creditCode = $journal->creditAccount->code ?? '';
//
//            $isDebitBank = str_starts_with($debitCode, '102101');
//            $isCreditBank = str_starts_with($creditCode, '102101');
//            if ($isDebitBank || $isCreditBank) {
//                $bankAccountIds = \App\Models\ChartOfAccount::where('code', 'like', '10210%')->pluck('id');
//
//                $debitSum = Transaction::whereIn('debit_account_id', $bankAccountIds)->sum('amount_amd');
//                $creditSum = Transaction::whereIn('credit_account_id', $bankAccountIds)->sum('amount_amd');
//
//                $currentBalance = $debitSum - $creditSum;
//
////                $provisionAmount = $currentBalance * 0.01;
//                $provisionAmount = $journal->amount_amd * 0.01;
//                $provisionAmount = max($provisionAmount, 0);
//                    if ($isDebitBank) {
//                        self::createProvisionEntry($journal, $provisionAmount, 'Պահուստավորում', '730041', '15300PC');
//                    } else {
//                        self::createProvisionEntry($journal, $provisionAmount, 'Ապապահուստավորում', '15300PC', '63102');
//                    }
//            }
//        });
        static::deleting(function (DocumentJournal $journal) {
            DB::transaction(function () use ($journal) {
                // Avoid cascading deletion of all documents in a deal when deleting
                // a single child journal row (e.g. one payment line).
                if (
                    $journal->deal_id &&
                    $journal->deal &&
                    $journal->journalable_type !== self::class
                ) {
                    // An NDM repayment paid money out of the box: put it back. Deal::deleting
                    // deletes this same row again, so only the outer call moves the money.
                    if (self::isNdmRepaymentDeal($journal, $journal->deal) && !Deal::isBeingDeleted($journal->deal->id)) {
                        self::moveNdmDealCash($journal->deal, -1);
                    }
                    $journal->deal->delete();
                }
                self::syncContractProvidedAmountOnMotherPaymentDelete($journal);
                if ($journal->document_type == self::LOAN_ATTRACTION) {
                    // Attraction rows hang off the base journal (journalable_type === self),
                    // so the guard above skips them — but each owns its Deal outright.
                    // Query-builder delete (still a soft delete) so Deal::deleting doesn't
                    // re-enter this hook via $deal->documents().
                    if ($journal->deal_id) {
                        // Take the cash back out of the box and drop the order with the deal.
                        $deal = Deal::find($journal->deal_id);
                        if ($deal) {
                            self::moveNdmDealCash($deal, -1);
                            if ($deal->order_id) {
                                Order::whereKey($deal->order_id)->delete();
                            }
                        }
                        Deal::whereKey($journal->deal_id)->delete();
                    }

                    $ndmId   = $journal->journalable_id;
                    $ndmType = $journal->journalable_type;

                    $nextAttraction = self::query()
                        ->where('journalable_id',  $ndmId)
                        ->where('journalable_type', $ndmType)
                        ->where('document_type', self::LOAN_ATTRACTION)
                        ->where('date', '>', $journal->date)
                        ->orderBy('date')->orderBy('id')
                        ->first();

                    $txQ = Transaction::query()
                        ->where('transactionable_id',  $ndmId)
                        ->where('transactionable_type', $ndmType)
                        ->whereDate('date', '>=', $journal->date);

                    if ($nextAttraction) {
                        $txQ->whereDate('date', '<', $nextAttraction->date);
                    }

                    $txQ->delete(); // soft delete

                    // Interest accruals booked in this attraction's window go with it; repayments stay.
                    $accrualQ = self::query()
                        ->where('journalable_id',  $ndmId)
                        ->where('journalable_type', $ndmType)
                        ->whereIn('document_type', self::INTEREST_ACCRUAL_TYPES)
                        ->whereDate('date', '>=', $journal->date);

                    if ($nextAttraction) {
                        $accrualQ->whereDate('date', '<', $nextAttraction->date);
                    }

                    $accrualQ->delete(); // soft delete

                    $lastCalcDate = self::lastInterestCalcDate($ndmType, $ndmId);

                    $contractDate = LoanNdm::query()
                        ->whereKey($ndmId)
                        ->value('contract_date');

                    $calcDate = $lastCalcDate ?? $contractDate;

                    if ($calcDate) {
                        LoanNdm::query()->whereKey($ndmId)->update(['calc_date' => $calcDate]);
                    }

                }
                elseif (self::isInterestAccrual($journal)) {
                    self::interestAccrualTwin($journal, Transaction::query())->delete();
                }
//                elseif (in_array($journal->document_type, [
//                    self::INTEREST_REPAYMENT,
//                    self::LOAN_REPAYMENT,
//                    self::TAX_REPAYMENT,
//                ], true)) {
//                    $journal->transactions()->delete();
//                    $journal->journals()->delete();
//                }
                else {
                    $childIds = $journal->journals()->pluck('id')->toArray();

                    $histories = ClassificationHistory::where('actionable_type', DocumentJournal::class)
                        ->where(function ($q) use ($journal, $childIds) {
                            $q->where('actionable_id', $journal->id)
                                ->orWhereIn('actionable_id', $childIds);
                        })
                        ->get();

                    foreach ($histories as $history) {
                        $client = $history->client;
                        if ($client) {
                            $oldClassificationId = $history->meta['old_classification_id'] ?? null;
                            $client->classification_id = $oldClassificationId;
                            $client->save();
                        }
                        $history->delete();
                    }

                    $journal->transactions()->delete();
                    $journal->classificationHistories()->delete();
//                    $journal->journals()->delete();
                    $journal->journals()->get()->each(function (DocumentJournal $child) {
                        $child->transactions()->delete();
                        $child->delete();
                    });
                    $related = $journal->journalable;
//                    if ($related instanceof Contract) {
//                        $related->delete();
//                    }
                }
            });
        });

        static::restoring(function (DocumentJournal $journal) {
            DB::transaction(function () use ($journal) {
                $trashedNdmDeal = $journal->deal_id ? Deal::onlyTrashed()->find($journal->deal_id) : null;
                if ($trashedNdmDeal && $journal->document_type != self::LOAN_ATTRACTION
                    && !self::isNdmRepaymentDeal($journal, $trashedNdmDeal)) {
                    $trashedNdmDeal = null;
                }
                if ($journal->deal_id) {
                    $journal->deal()->withTrashed()->restore();
                }
                if ($trashedNdmDeal) {
                    // Undo what delete did: the box moves again and the order comes back.
                    self::moveNdmDealCash($trashedNdmDeal, 1);
                    if ($trashedNdmDeal->order_id) {
                        Order::onlyTrashed()->whereKey($trashedNdmDeal->order_id)->restore();
                    }
                }
                self::syncContractProvidedAmountOnMotherPaymentRestore($journal);
                if ($journal->document_type == self::LOAN_ATTRACTION) {

                    $ndmId   = $journal->journalable_id;
                    $ndmType = $journal->journalable_type;

                    $nextAttraction = self::withTrashed()
                        ->where('journalable_id',  $ndmId)
                        ->where('journalable_type', $ndmType)
                        ->where('document_type', self::LOAN_ATTRACTION)
                        ->where('date', '>', $journal->date)
                        ->orderBy('date')->orderBy('id')
                        ->first();

                    $txQ = Transaction::onlyTrashed()
                        ->where('transactionable_id',  $ndmId)
                        ->where('transactionable_type', $ndmType)
                        ->whereDate('date', '>=', $journal->date);

                    if ($nextAttraction) {
                        $txQ->whereDate('date', '<', $nextAttraction->date);
                    }

                    $txQ->restore();

                    $accrualQ = self::onlyTrashed()
                        ->where('journalable_id',  $ndmId)
                        ->where('journalable_type', $ndmType)
                        ->whereIn('document_type', self::INTEREST_ACCRUAL_TYPES)
                        ->whereDate('date', '>=', $journal->date);

                    if ($nextAttraction) {
                        $accrualQ->whereDate('date', '<', $nextAttraction->date);
                    }

                    $accrualQ->restore();

                    $lastCalcDate = self::lastInterestCalcDate($ndmType, $ndmId);

                    $contractDate = LoanNdm::query()
                        ->whereKey($ndmId)
                        ->value('contract_date');

                    $calcDate = $lastCalcDate ?? $contractDate;

                    if ($calcDate) {
                        LoanNdm::query()->whereKey($ndmId)->update(['calc_date' => $calcDate]);
                    }

                }
                elseif (in_array($journal->document_type, [
                    self::INTEREST_REPAYMENT,
                    self::LOAN_REPAYMENT,
                    self::TAX_REPAYMENT,
                ], true)) {

                    $journal->transactions()->onlyTrashed()->restore();
                    $journal->journals()->onlyTrashed()->restore();
                } elseif (self::isInterestAccrual($journal)) {
                    // Must not fall into the generic branch below: it treats journalable_id as a loan id.
                    self::interestAccrualTwin($journal, Transaction::onlyTrashed())->restore();
                } else {

                        $ndmId   = $journal->journalable_id;
                        $ndmType = $journal->journalable_type ?: LoanNdm::class;
                        if (class_exists($ndmType)) {
                            $ndmType::withTrashed()->whereKey($ndmId)->restore();
                        } else {
                            LoanNdm::withTrashed()->whereKey($ndmId)->restore();
                        }

                        $journal->journals()
                            ->onlyTrashed()
                            ->get()
                            ->each(function (DocumentJournal $child) {
                                $child->restore();

                                $child->transactions()->onlyTrashed()->restore();
                            });

                        $journal->transactions()->onlyTrashed()->restore();

                        Transaction::onlyTrashed()
                            ->where('transactionable_id',  $ndmId)
                            ->where('transactionable_type', $ndmType)
                            ->restore();

                        $lastCalcDate = self::lastInterestCalcDate($ndmType, $ndmId);

                        $contractDate = LoanNdm::query()
                            ->whereKey($ndmId)
                            ->value('contract_date');

                        $calcDate = $lastCalcDate ?? $contractDate;

                        if ($calcDate) {
                            LoanNdm::query()
                                ->whereKey($ndmId)
                                ->update(['calc_date' => $calcDate]);
                        }

                }


            });
        });
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class, 'deal_id');
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class, 'contract_id');
    }
    public function payerClient(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'payer_client_id');
    }
    public function journalable(): MorphTo
    {
        return $this->morphTo();
    }

    public function transactions()
    {
        return $this->morphMany(Transaction::class, 'transactionable');
    }
    public function classificationHistories(): \Illuminate\Database\Eloquent\Relations\MorphMany
    {
        return $this->morphMany(ClassificationHistory::class, 'actionable');
    }
    public function journals() {
        return $this->morphMany(self::class, 'journalable');
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function debitPartner(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'debit_partner_id');
    }

    public function creditPartner(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'credit_partner_id');
    }

    public function debitAccount(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'debit_account_id');
    }

    public function creditAccount(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'credit_account_id');
    }

    public function pawnshop(): BelongsTo
    {
        return $this->belongsTo(Pawnshop::class, 'pawnshop_id');
    }
    public function ndmRepayment(): BelongsTo
    {
        return $this->belongsTo(NdmRepaymentDetail::class, 'ndm_repayment_id');
    }
    public function parentDoc()
    {
        return $this->morphTo(__FUNCTION__, 'journalable_type', 'journalable_id');
    }
    public function children()
    {
        return $this->hasMany(DocumentJournal::class, 'parent_id');
    }
    public function scopeBetweenDates($query, $from = null, $to = null)
    {
        if ($from && $to) {
            return $query->whereBetween('date', [$from, $to]);
        }
        if ($from) return $query->where('date', '>=', $from);
        if ($to)   return $query->where('date', '<=', $to);
        return $query;
    }
    public function scopeByDocument($query, ?string $type = null, ?string $number = null)
    {
        if ($type)   $query->where('document_type', 'LIKE', '%' . $type . '%');
        if ($number) $query->where('document_number', 'LIKE', $number . '%');
        return $query;
    }
    public function remainingCapacity(?string $toDate = null): float
    {
        // Attractions hang off this base journal; repayments hang off the loan itself (see repay()).
        $totalAttraction = self::where('journalable_id', $this->id)
            ->where('journalable_type', self::class)
            ->where('document_type', self::LOAN_ATTRACTION)
            ->sum('amount_amd');

        $totalRepayment = self::where('journalable_id', $this->journalable_id)
            ->where('journalable_type', $this->journalable_type)
            ->where('document_type', self::LOAN_REPAYMENT)
            ->sum('amount_amd');

        $loanAmount = LoanNdm::where('id',$this->journalable_id)->select('amount');

        $loanAmount = (float) (LoanNdm::query()
            ->whereKey($this->journalable_id)
            ->value('amount') ?? 0);

        $remainingBalance = (float)$loanAmount - (float)$totalAttraction + (float)$totalRepayment;
        return max($remainingBalance,0);
    }

    /** Latest loan-NDM interest accrual date among journal rows attached to the given parent. */
    protected static function lastInterestCalcDate(?string $parentType, $parentId): ?string
    {
        return self::query()
            ->where('journalable_type', $parentType)
            ->where('journalable_id', $parentId)
            ->whereIn('document_type', self::INTEREST_ACCRUAL_TYPES)
            ->max('date');
    }

    protected static function isInterestAccrual(DocumentJournal $journal): bool
    {
        return $journal->journalable_type === self::class
            && in_array($journal->document_type, self::INTEREST_ACCRUAL_TYPES, true);
    }

    /** The `transactions` posting written together with an interest accrual row (postInterest / daily job). */
    protected static function interestAccrualTwin(DocumentJournal $journal, Builder $query): Builder
    {
        return $query
            ->where('transactionable_type', $journal->journalable_type)
            ->where('transactionable_id', $journal->journalable_id)
            ->where('document_type', $journal->document_type)
            ->where('document_number', $journal->document_number)
            ->whereDate('date', $journal->date)
            ->where('amount_amd', $journal->amount_amd);
    }

    protected static function createProvisionEntry(DocumentJournal $parent, $amount, $label, $debitCode, $creditCode)
    {
        $debitAcc = ChartOfAccount::where('code', $debitCode)->first();
        $creditAcc = ChartOfAccount::where('code', $creditCode)->first();
        if (!$debitAcc || !$creditAcc) return;

        DB::transaction(function () use ($parent, $amount, $label, $debitAcc, $creditAcc) {
            $nextDocNum = Transaction::getNextDocumentNumber();

            $childJournal = DocumentJournal::create([
                'date'               => $parent->date,
                'document_type'      => $label,
                'document_number'    => $nextDocNum,
                'amount_amd'         => $amount,
                'debit_account_id'   => $debitAcc->id,
                'credit_account_id'  => $creditAcc->id,
                'user_id'            => $parent->user_id,
                'journalable_type'   => DocumentJournal::class,
                'journalable_id'     => $parent->id,
                'comment'            => $label . ' (Անկանխիկի 1%)',
            ]);

            Transaction::create([
                'date'                 => $parent->date,
                'document_type'        => $label,
                'document_number'      => $nextDocNum,
                'debit_account_id'     => $debitAcc->id,
                'credit_account_id'    => $creditAcc->id,
                'amount_amd'           => $amount,
                'user_id'              => $parent->user_id,
                'transactionable_type' => DocumentJournal::class,
                'transactionable_id'   => $childJournal->id,
                'is_system'            => true,
            ]);
        });
    }

    protected static function syncContractProvidedAmountOnMotherPaymentDelete(DocumentJournal $journal): void
    {
        if ($journal->document_type !== self::PAY_MOTHER_AMOUNT) {
            return;
        }

        $contract = self::resolveContractFromPaymentJournal($journal);
        if (!$contract) {
            return;
        }

        $amount = (float) ($journal->amount_amd ?? 0);
        if ($amount <= 0) {
            return;
        }

        $contract->provided_amount = (float) ($contract->provided_amount ?? 0) + $amount;
        $contract->left = (float) ($contract->left ?? 0) + $amount;
        $contract->save();
    }

    protected static function syncContractProvidedAmountOnMotherPaymentRestore(DocumentJournal $journal): void
    {
        if ($journal->document_type !== self::PAY_MOTHER_AMOUNT) {
            return;
        }

        $contract = self::resolveContractFromPaymentJournal($journal);
        if (!$contract) {
            return;
        }

        $amount = (float) ($journal->amount_amd ?? 0);
        if ($amount <= 0) {
            return;
        }

        $contract->provided_amount = max(0, (float) ($contract->provided_amount ?? 0) - $amount);
        $contract->left = max(0, (float) ($contract->left ?? 0) - $amount);
        $contract->save();
    }

    protected static function resolveContractFromPaymentJournal(DocumentJournal $journal): ?Contract
    {
        if ($journal->journalable_type !== self::class || !$journal->journalable_id) {
            return null;
        }

        $parentJournal = self::withTrashed()->find($journal->journalable_id);
        if (!$parentJournal) {
            return null;
        }

        $contractTypes = [Contract::class, 'Contract'];
        if (!in_array($parentJournal->journalable_type, $contractTypes, true)) {
            return null;
        }

        return Contract::withTrashed()->find($parentJournal->journalable_id);
    }
}
