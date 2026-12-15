<?php

namespace App\Http\Controllers;

use App\Exports\LoanNdmJournalExport;
use App\Http\Requests\StoreLoanNdmRequest;
use App\Models\BusinessEvent;
use App\Models\ChartOfAccount;
use App\Models\Client;
use App\Models\Deal;
use App\Models\DocumentJournal;
use App\Models\IdempotencyKey;
use App\Models\LoanNdm;
use App\Models\NdmRepaymentDetail;
use App\Models\Order;
use App\Models\PostingRule;
use App\Models\Transaction;
use App\Services\ActivityService;
use App\Services\DealUpdateService;
use App\Services\DocumentNumberService;
use App\Services\LoanNdmInterestService;
use App\Traits\ContractTrait;
use App\Traits\Journalable;
use App\Traits\OrderTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

class LoanNdmController extends Controller
{
    use ContractTrait;

    protected $loanNdmInterestService;

    protected $activity;

    public function __construct(LoanNdmInterestService $loanNdmInterestService, ActivityService $activity)
    {
        $this->loanNdmInterestService = $loanNdmInterestService;
        $this->activity = $activity;

        // RS5 / NDM7: the loan-ndms resource was open to any logged-in user. The other
        // routes of this controller carry their own can: in routes/api.php.
        $this->middleware('can:view_loan_by_journal')->only(['index', 'show']);
        $this->middleware('can:create_loan_ndm')->only(['store', 'update', 'destroy']);
    }

    public function index(): JsonResponse
    {
            $loans = LoanNdm::with([
                'client:id,name,surname',
                'currency:id,code,name',
                'account:id,code,name',
                'interestAccount:id,code,name',
                'pawnshop:id,city',
            ])->get();

        $this->activity->log(
            action: 'loan_ndm_list_viewed',
            description: 'Viewed Loan NDM list'
        );
            return response()->json([
                'data'    => $loans,
            ]);
    }

    public function store(StoreLoanNdmRequest $request): JsonResponse
    {
        $data = $request->validated();
        try {
            DB::beginTransaction();

            $yearShort = Carbon::parse($data['contract_date'])->format('y');

            $lastContract = LoanNdm::whereYear('contract_date', Carbon::parse($data['contract_date'])->year)
                ->orderBy('id', 'desc')
                ->first();

            if ($lastContract && isset($lastContract->contract_number)) {
                $lastSequence = intval(substr($lastContract->contract_number, -4));
                $nextSequence = $lastSequence + 1;
            } else {
                $nextSequence = 1;
            }

            $sequencePadded = str_pad($nextSequence, 4, '0', STR_PAD_LEFT);

            $data['contract_number'] = "DM-{$yearShort}-{$sequencePadded}";

            $amount = $data['amount'];
            $interestRate = $data['interest_rate'] ?? 0;

            $disbursementDate = Carbon::parse($data['disbursement_date']);
            $maturityDate     = Carbon::parse($data['maturity_date']);
            $days = $disbursementDate->diffInDays($maturityDate);

            switch ($data['day_count_convention'] ?? 'calendar_year') {
                case 'days_360':
                    $baseDays = 360;
                    break;

                case 'fixed_day':
                $baseDays = 360;
                    break;

                case 'calendar_year':
                default:
                    $year = $disbursementDate->year;
                    $baseDays = Carbon::create($year)->isLeapYear() ? 366 : 365;
                    break;
            }

            $interestAmount = round($amount * ($interestRate / 100) * ($days / $baseDays), 2);

            $data['interest_amount'] = $interestAmount;

            $isPhysical = true;
            $data['income'] = $isPhysical
                // NDM11: tax_rate is optional; it was read unguarded (500). 0 as update() does.
                ? $interestAmount - round($interestAmount * (($data['tax_rate'] ?? 0) / 100), 2)
                : $interestAmount;

            $data['user_id'] = auth()->id();
            $data['calc_date'] = $data['contract_date'];
            $loanNdm = LoanNdm::create($data);

            $this->activity->log(
                action: 'loan_ndm_created',
                description: "Created Loan NDM contract #{$loanNdm->id}",
                model: LoanNdm::class,
                modelId: $loanNdm->id
            );

            DB::commit();

            return response()->json(['message' => 'Loan ndm created successfully'], 201);

        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'error'   => $e->getMessage(),
            ], 500);
        }
    }
    public function update(StoreLoanNdmRequest $request, int $id): \Illuminate\Http\JsonResponse
    {
        $journal = DocumentJournal::findOrFail($id);
        $loan    = LoanNdm::findOrFail($journal->journalable_id);

        $data = $request->validated();

        try {
            DB::beginTransaction();

            $loan->fill($data);

            $amount        = (float)($data['amount'] ?? $loan->amount);
            $interestRate  = (float)($data['interest_rate'] ?? $loan->interest_rate ?? 0);
            $disbursement  = \Carbon\Carbon::parse($data['disbursement_date'] ?? $loan->disbursement_date);
            $maturity      = \Carbon\Carbon::parse($data['maturity_date'] ?? $loan->maturity_date);
            $days          = $disbursement->diffInDays($maturity);

            switch ($data['day_count_convention'] ?? $loan->day_count_convention ?? 'calendar_year') {
                case 'days_360':
                case 'fixed_day':
                    $baseDays = 360;
                    break;
                case 'calendar_year':
                default:
                    $baseDays = $disbursement->isLeapYear() ? 366 : 365;
                    break;
            }

            $interestAmount = round($amount * ($interestRate / 100) * ($days / $baseDays), 2);
            $loan->interest_amount = $interestAmount;

            $isPhysical = true;
            $loan->income = $isPhysical
                ? $interestAmount - round($interestAmount * (($data['tax_rate'] ?? $loan->tax_rate ?? 0) / 100), 2)
                : $interestAmount;

            if (isset($data['effective_interest_rate'])) {
                $loan->effective_interest_amount = round(
                    $amount * (($data['effective_interest_rate'] ?? 0) / 100) * ($days / $baseDays),
                    2
                );
            }

            $loan->user_id = auth()->id();

            $loan->save();
            $journalPayload = $loan->toJournalRow();

            $journal->fill(array_merge($journalPayload, [
                'journalable_id'   => $loan->id,
                'journalable_type' => LoanNdm::class,
            ]));


            $journal->save();
            $this->activity->log(
                action: 'loan_ndm_updated',
                // NDM7: $journalPayload is an array; reading ->id threw and rolled every edit back (500).
                description: "Updated Loan NDM #{$loan->id}, doc journal {$journal->id}",
                model: LoanNdm::class,
                modelId: $loan->id
            );

            DB::commit();

            return response()->json([
                'message' => 'Loan NDM updated successfully',
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Failed to update loan NDM',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Data for copying a loan-NDM logbook row into a new document. attachLoanNdm/repay/postInterest
     * attach postings to whichever journal they receive, so a copy must target the loan's base journal.
     */
    public function copySource(int $journalId): JsonResponse
    {
        $journal = DocumentJournal::findOrFail($journalId);

        $baseJournal = $journal->journalable_type === DocumentJournal::class
            ? DocumentJournal::find($journal->journalable_id)
            : DocumentJournal::where('journalable_type', $journal->journalable_type)
                ->where('journalable_id', $journal->journalable_id)
                ->where('document_type', DocumentJournal::LOAN_NDM_TYPE)
                ->orderBy('id')
                ->first();

        if (!$baseJournal
            || $baseJournal->document_type !== DocumentJournal::LOAN_NDM_TYPE
            || !$baseJournal->journalable instanceof LoanNdm) {
            return response()->json(['message' => 'Այս փաստաթուղթը կապված չէ ներգրավված դրամական միջոցի հետ'], 422);
        }

        $repayment = null;
        if ($journal->ndm_repayment_id) {
            $detail = NdmRepaymentDetail::with('account:id,code,name')->find($journal->ndm_repayment_id);
            $amounts = DocumentJournal::where('ndm_repayment_id', $journal->ndm_repayment_id)
                ->pluck('amount_amd', 'document_type');

            $repayment = [
                'principal_amount'          => (float) ($amounts[DocumentJournal::LOAN_REPAYMENT] ?? 0),
                'interest_amount'           => (float) ($amounts[DocumentJournal::INTEREST_REPAYMENT] ?? 0),
                'interest_unused_part'      => (float) ($detail?->interest_unused_part ?? 0),
                'penalty_overdue_principal' => (float) ($detail?->penalty_overdue_principal ?? 0),
                'penalty_overdue_interest'  => (float) ($detail?->penalty_overdue_interest ?? 0),
                'tax_from_penalty_pr'       => (float) ($detail?->tax_from_penalty_pr ?? 0),
                'tax_from_penalty_int'      => (float) ($detail?->tax_from_penalty_int ?? 0),
                'total_amount'              => (float) ($detail?->total_amount ?? 0),
                'account'                   => $detail?->account
                    ? ['id' => $detail->account->id, 'code' => $detail->account->code, 'name' => $detail->account->name]
                    : null,
            ];
        }

        return response()->json([
            'data' => [
                'base_journal_id' => $baseJournal->id,
                'document_type'   => $journal->document_type,
                'date'            => optional($journal->date)->format('Y-m-d'),
                'amount_amd'      => (float) $journal->amount_amd,
                'cash'            => (bool) $journal->cash,
                'comment'         => $journal->comment,
                'repayment'       => $repayment,
            ],
        ]);
    }

    public function get(int $id): JsonResponse
    {
        $journal = DocumentJournal::with('journalable')->findOrFail($id);

        $loan = $journal->journalable instanceof \App\Models\LoanNdm
            ? $journal->journalable
            : \App\Models\LoanNdm::find($journal->journalable_id);

        if (!$loan) {
            return response()->json(['message' => 'Loan not found for this journal'], 404);
        }

        $loan->load([
            'client:id,name,surname,company_name,type',
            'currency:id,code,name',
            'account:id,code,name',
            'interestAccount:id,code,name',
            'pawnshop:id,city',
            'user:id,name,surname',
        ]);

        $response = [
            'id' => $loan->id,
            'contract_number' => $loan->contract_number,
            'client_id' => $loan->client_id,
            'name' => $loan->name,
            'currency_id' => $loan->currency_id,
            'account_id' => $loan->account_id,
            'interest_account_id' => $loan->interest_account_id,
            'amount' => $loan->amount,
            'contract_date' => optional($loan->contract_date)->format('Y-m-d'),
            'disbursement_date' => optional($loan->disbursement_date)->format('Y-m-d'),
            'maturity_date' => optional($loan->maturity_date)->format('Y-m-d'),
            'comment' => $loan->comment,
            'pawnshop_id' => $loan->pawnshop_id,
            'access_type' => $loan->access_type,
            'interest_schedule_mode' => $loan->interest_schedule_mode,
            'repayment_start_date' => optional($loan->repayment_start_date)->format('Y-m-d'),
            'repayment_end_date' => optional($loan->repayment_end_date)->format('Y-m-d'),
            'day_count_convention' => $loan->day_count_convention,
            'interest_rate' => $loan->interest_rate,
            'department' => $loan->department,
            'tax_rate' => $loan->tax_rate,
            'effective_interest_rate' => $loan->effective_interest_rate,
            'actual_interest_rate' => $loan->actual_interest_rate,
            'effective_interest_amount' => $loan->effective_interest_amount,
            'calculate_effective_amount' => (bool)$loan->calculate_effective_amount,
            'user_id' => $loan->user_id,
            'user' => $loan->user ? [
                'id' => $loan->user->id,
                'name' => $loan->user->name,
                'surname' => $loan->user->surname,
            ] : null,
            'client' => $loan->client,
            'currency' => $loan->currency,
            'account' => $loan->account,
            'interestAccount' => $loan->interestAccount,
            'pawnshop' => $loan->pawnshop,
        ];
        $this->activity->log(
            action: 'loan_ndm_viewed',
            description: "Viewed Loan NDM #{$loan->id}",
            model: LoanNdm::class,
            modelId: $loan->id
        );
        return response()->json(['data' => $response]);
    }

    public function attachLoanNdm(Request $request)
    {
        $data = $request->validate([
            'document_journal_id' => 'required|integer|exists:documents_journal,id',
            'date'         => 'required|date',
            'amount'       => 'required|numeric|min:0.01',
            'cash'         => 'sometimes|boolean',
            'account_id'   => 'required|integer|exists:chart_of_accounts,id',
            'comment'      => 'nullable|string|max:500',
            'document_number' => 'nullable|string|max:64',
        ]);
        // NDM4 (owner decision 2026-12-15): attracted loans are received and repaid by
        // bank only. The posting rules use the bank account (102101), so a 'cash' choice
        // put the money in the cash book while the ledger booked it to the bank.
        $data['cash'] = false;

        try {
            $result = DB::transaction(function () use ($data) {
                $journal = DocumentJournal::with('journalable')
                    ->findOrFail($data['document_journal_id']);

                $loan = $journal->journalable;
                if (!$loan instanceof LoanNdm) {
                    throw new \RuntimeException('Journal is not attached to a LoanNdm');
                }

                //   $loan    = LoanNdm::with(['client','currency','account'])->findOrFail($data['loan_ndm_id']);
                $date    = \Carbon\Carbon::parse($data['date'])->toDateString();
                $amount  = round((float)$data['amount'], 2);
                $docNum  = $data['document_number'] ?? ($loan->contract_number ?? null);

                $rule = PostingRule::where('business_event_filter', 'attach_loan')
                    ->first();

                if (!$rule) {
                    throw new \RuntimeException('Posting rule for attach_loan not found');
                }

                $debitAccountId = $rule->debit_account_id;
                $creditAccountId = $rule->credit_account_id;

                // NDM9: the rule's columns are debit_partner / credit_partner ("client" or
                // a company name); debit_partner_id never existed, so the lender was NULL.
                $partnerId = $rule->resolveDebitPartnerId($loan);
                $creditPartnerId = $rule->resolveCreditPartnerId($loan);

                $order = $this->createNdmOrder($loan, Deal::IN_DEAL, $amount, (bool) $data['cash'], $date, DocumentJournal::LOAN_ATTRACTION);

                $deal = $this->createDeal(
                    $amount,
                    null,
                    null,
                    null,
                    null,
                    Deal::IN_DEAL,
                    null,
                    $creditPartnerId,
                    $order->id,
                    $data['cash'],
                    null,
                    DocumentJournal::LOAN_ATTRACTION,
                    Deal::NDM_DEAL,
                    null,
                    null,
                    null,
                    $loan->pawnshop_id,
                    $date
                );

                $journalDoc = DocumentJournal::create([
                    'date'            => $date,
                    'document_number' => $docNum,
                    'document_type'   => DocumentJournal::LOAN_ATTRACTION,
                    'currency_id'     => $loan->currency_id,
                    'amount_amd'      => $amount,
                    'debit_partner_id' => $partnerId,
                    'credit_partner_id' => $creditPartnerId,
                    'comment'         => $data['comment'] ?? null,
                    'cash'            => (bool) $data['cash'],
                    'debit_account_id' => $debitAccountId,
                    'credit_account_id' => $creditAccountId,
                    'user_id'         => auth()->id(),
                    'journalable_type'   => DocumentJournal::class,
                    'journalable_id'     => $journal->id,
                    'deal_id'            => $deal->id,
                ]);

                Transaction::create([
                    'date'               => $date,
                    'document_number'    => $docNum,
                    'document_type'      => Transaction::LOAN_ATTRACTION,

                    'debit_account_id'   => $debitAccountId,
                    'debit_partner_id' => $partnerId,
                    'debit_currency_id'  => $loan->currency_id,

                    'credit_account_id'  => $creditAccountId,
                    'credit_currency_id' => $loan->currency_id,
                    'credit_partner_id'  => $creditPartnerId,

                    'amount_amd'         => $amount,

                    'comment'            => $data['comment'] ?? null,
                    'user_id'            => auth()->id(),
                    'is_system'          => false,

                    'disbursement_date'  => $date,
                    'transactionable_type'=> DocumentJournal::class,
                    'transactionable_id'  => $data['document_journal_id'],
                ]);

                $this->activity->log(
                    action: 'loan_attraction_created',
                    description: "Created Loan Attraction for NDM #{$loan->id}, amount {$amount},doc #{$journalDoc->id}",
                    model: DocumentJournal::class,
                    modelId: $journalDoc->id
                );

                return response()->json([
                    'message'     => 'Վարկի ներգրավումը հաջողությամբ ստեղծվեց',
                    // So the client can offer the order for download right away.
                    'order_id'    => $order->id,
                ], 201);
            });

            IdempotencyKey::where('key', $request->header('Idempotency-Key'))->update([
                'status_code' => $result->getStatusCode(),
                'response'    => $result->getContent(),
                'locked_at'   => null,
            ]);

            return $result;
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Տեղի ունեցավ սխալ',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }
    public function getLoanAttraction(int $journalId): JsonResponse
    {
        $journal = DocumentJournal::with(['journalable'])
            ->findOrFail($journalId);

        return response()->json([
            'data' => [
                'document_journal_id' => $journal->id,
                'date'                => optional($journal->date)->format('Y-m-d'),
                'amount'              => (float)($journal->amount_amd ?? $tx?->amount_amd ?? 0),
                // Attach did not save cash on the journal row; the deal has it.
                'cash'                => (bool)($journal->deal_id
                    ? (Deal::whereKey($journal->deal_id)->value('cash') ?? $journal->cash)
                    : $journal->cash),
                'account_id'          => (int)$journal->debitAccount->code,
                'comment'             => $journal->comment,
                'document_number'     => $journal->document_number,
            ]
        ]);
    }
    /**
     * Edits a Վարկի ներգրավում. Only date, amount, cash/bank, comment and document
     * number change; the accounts and partners stay as they were posted. The journal
     * row, its Transaction, the cash deal (with the cashbox) and the deal's order are
     * kept in step.
     */
    public function updateLoanAttraction(Request $request): JsonResponse
    {
        $data = $request->validate([
            'document_journal_id' => 'required|integer|exists:documents_journal,id',
            'date'                => 'required|date',
            'amount'              => 'required|numeric|min:0.01',
            'cash'                => 'sometimes|boolean',
            'account_id'          => 'nullable|integer',
            'comment'             => 'nullable|string|max:500',
            'document_number'     => 'nullable|string|max:64',
        ]);
        // NDM4 (owner decision 2026-12-15): attracted loans are received and repaid by
        // bank only. The posting rules use the bank account (102101), so a 'cash' choice
        // put the money in the cash book while the ledger booked it to the bank.
        $data['cash'] = false;

        try {
            return DB::transaction(function () use ($data) {
                /** @var DocumentJournal $journal */
                $journal = DocumentJournal::with('journalable')
                    ->lockForUpdate()
                    ->findOrFail($data['document_journal_id']);

                if ($journal->document_type !== DocumentJournal::LOAN_ATTRACTION) {
                    throw new \RuntimeException('Journal is not a loan attraction');
                }

                // Attach hangs each attraction off the loan's base journal; older rows hang off the loan.
                $owner = $journal->journalable;
                $baseJournal = $owner instanceof DocumentJournal ? $owner : null;
                $loan = $baseJournal ? $baseJournal->journalable : $owner;
                if (!$loan instanceof LoanNdm) {
                    throw new \RuntimeException('Journal is not attached to a LoanNdm');
                }

                $date   = \Carbon\Carbon::parse($data['date'])->toDateString();
                $amount = round((float)$data['amount'], 2);
                $cash   = (bool)$data['cash'];

                $oldDate   = \Carbon\Carbon::parse($journal->date)->toDateString();
                $oldAmount = round((float)$journal->amount_amd, 2);
                $oldDocNum = $journal->document_number;

                // The attraction's posting: same type, date, amount and document number,
                // preferring one booked on this row or its base journal.
                $owners = array_filter([$journal->id, $baseJournal?->id]);
                $tx = Transaction::query()
                    ->where('document_type', Transaction::LOAN_ATTRACTION)
                    ->whereDate('date', $oldDate)
                    ->where('amount_amd', $oldAmount)
                    ->when($oldDocNum !== null, fn ($q) => $q->where('document_number', $oldDocNum))
                    ->orderByRaw(
                        'CASE WHEN transactionable_type = ? AND transactionable_id IN (' . implode(',', array_map('intval', $owners)) . ') THEN 0 ELSE 1 END',
                        [DocumentJournal::class]
                    )
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->first();
                if (!$tx) {
                    throw new \RuntimeException('The posting (Transaction) of this attraction was not found; nothing was changed.');
                }

                if ($loan->calc_date && \Carbon\Carbon::parse($loan->calc_date)->toDateString() === $oldDate) {
                    $loan->calc_date = $date;
                    $loan->save();
                }

                $docNum = $data['document_number'] ?? $oldDocNum;

                $journal->fill([
                    'date'            => $date,
                    'document_number' => $docNum,
                    'amount_amd'      => $amount,
                    'comment'         => $data['comment'] ?? null,
                    'cash'            => $cash,
                    'user_id'         => auth()->id() ?? $journal->user_id,
                ])->save();

                $tx->fill([
                    'date'              => $date,
                    'disbursement_date' => $date,
                    'document_number'   => $docNum,
                    'amount_amd'        => $amount,
                    'comment'           => $data['comment'] ?? null,
                    'user_id'           => auth()->id() ?? $tx->user_id,
                ])->save();

                $this->syncAttractionDealAndOrder($journal, $amount, $cash, $date);

                $this->activity->log(
                    action: 'loan_attraction_updated',
                    description: "Updated Loan Attraction for NDM #{$loan->id}, journal #{$journal->id}: {$oldDate} {$oldAmount} → {$date} {$amount}",
                    model: DocumentJournal::class,
                    modelId: $journal->id
                );

                return response()->json([
                    'message' => 'Վարկի ներգրավումը հաջողությամբ թարմացվեց',
                ]);
            });
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Չհաջողվեց թարմացնել',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Brings the attraction's cash deal and its order in line with an edit. The
     * cashbox moves by the difference (DealUpdateService, pawnshop scope). A new date
     * or cash/bank side moves the order to its place in its series (placeOrder).
     * Attractions from before deals were linked (deal_id null) have nothing to sync.
     */
    private function syncAttractionDealAndOrder(DocumentJournal $journal, float $amount, bool $cash, string $date): void
    {
        $deal = $journal->deal_id ? Deal::find($journal->deal_id) : null;
        if (!$deal) {
            return;
        }

        app(DealUpdateService::class)->updateOne(
            ['id' => $deal->id, 'amount' => $amount, 'cash' => $cash, 'date' => $date],
            ['pawnshop' => true]
        );

        $order = $deal->order_id ? Order::find($deal->order_id) : null;
        if (!$order) {
            return;
        }

        if ((bool)$order->cash !== $cash) {
            $order->order = $this->getOrder($cash, $order->type);
        }
        $order->amount = $amount;
        $order->save();
        app(DocumentNumberService::class)->placeOrder($order, $date, $cash);
    }

    public function calculateInterest(Request $request)
    {
        $data = $request->validate([
            'document_journal_id' => 'required|integer|exists:documents_journal,id',
            'calculation_date' => 'required|date',
            'operation_date'   => 'required|date',
        ]);
        $journal = DocumentJournal::with('journalable')
            ->findOrFail($data['document_journal_id']);

        $loan = LoanNdm::find($journal->journalable_id);

        $from = $loan->calc_date;
        if ($loan) {
            $result = $this->loanNdmInterestService->calculate($loan, $from, $data['calculation_date']);
            return response()->json($result);

        }
        $this->activity->log(
            action: 'loan_interest_calculated',
            description: "Calculated interest for Loan NDM #{$loan->id} from {$from} to {$data['calculation_date']}",
            model: LoanNdm::class,
            modelId: $loan->id
        );

        return "Something went wrong";
    }

    public function postInterest(Request $request)
    {
        $data = $request->validate([
            'document_journal_id'       => 'required|integer|exists:documents_journal,id',
            'operation_date'            => 'required|date',
            'calculation_date'          => 'required|date',
            'interest_amount'           => 'required|numeric|min:0',
            'effective_interest_amount' => 'required|numeric|min:0',
            'comment'                   => 'nullable|string',
        ]);

        $baseJournal = DocumentJournal::with('journalable')->findOrFail($data['document_journal_id']);

        /** @var LoanNdm|null $loan */
        $loan = $baseJournal->journalable instanceof LoanNdm
            ? $baseJournal->journalable
            : LoanNdm::find($baseJournal->journalable_id);

        if (!$loan) {
            return response()->json(['message' => 'Related LoanNdm not found for this journal.'], 404);
        }

        if ((float)$data['interest_amount'] == 0 && (float)$data['effective_interest_amount'] == 0) {
            return response()->json(['message' => 'Both interest amounts are zero; nothing to post.'], 422);
        }

        $ruleEffective = PostingRule::where('business_event_filter', 'effective_interest_calculation')
            ->first();

        if (!$ruleEffective) {
            throw new \RuntimeException('Posting rule for effective_interest_calculation not found');
        }
        $effectiveDebit = $ruleEffective->debit_account_id;
        $effectiveCredit = $ruleEffective->credit_account_id;

        $ruleInterest = PostingRule::where('business_event_filter', 'interest_calculation')
            ->first();

        if (!$ruleInterest) {
            throw new \RuntimeException('Posting rule for interest_calculation not found');
        }
        $interestDebit = $ruleInterest->debit_account_id;
        $interestCredit = $ruleInterest->credit_account_id;


        DB::beginTransaction();

        // NDM2: interest is booked up to calc_date already. Posting up to that date or
        // an earlier one booked a period twice, and an earlier one also moved calc_date
        // back, so the night job accrued it again. Locked, so two posts cannot both pass.
        $bookedTo = LoanNdm::whereKey($loan->id)->lockForUpdate()->value('calc_date');
        if ($bookedTo && Carbon::parse($data['calculation_date'])->startOfDay()->lte(Carbon::parse($bookedTo)->startOfDay())) {
            DB::rollBack();
            throw ValidationException::withMessages([
                'calculation_date' => 'Տոկոսն արդեն հաշվարկված է մինչև ' . Carbon::parse($bookedTo)->format('d.m.Y') . '։ Ընտրեք ավելի ուշ ամսաթիվ։',
            ]);
        }

        try {
            $loan->calc_date = $data['calculation_date'];
            $loan->save();

            $clientId   = $loan->client_id;
            $currencyId = $baseJournal->currency_id ?? $loan->currency_id;

            $nextDocNum = Transaction::getNextDocumentNumber();

            $mkTx = function (array $attrs) use (&$nextDocNum, $data, $currencyId, $baseJournal) {
                $posting = $attrs + [
                        'date'                 => $data['operation_date'],
                        'document_number'      => $nextDocNum++,
                        'debit_currency_id'    => $currencyId,
                        'credit_currency_id'   => $currencyId,
                        'amount_currency'      => $attrs['amount_amd'] ?? 0,
                        'amount_currency_id'   => $currencyId,
                        'comment'              => $data['comment'] ?? null,
                        'user_id'              => Auth::id() ?? $baseJournal->user_id,
                        'is_system'            => false,
                        'transactionable_type' => DocumentJournal::class,
                        'transactionable_id'   => $baseJournal->id,
                    ];

                $this->loanNdmInterestService->recordAccrualJournal($posting);

                return Transaction::create($posting);
            };

            $created = [];

            if ((float)$data['effective_interest_amount'] > 0) {
                $created['effective'] = $mkTx([
                    'document_type'     => DocumentJournal::EFFECTIVE_RATE,
                    'debit_account_id'  => $effectiveDebit,
                    'credit_account_id' => $effectiveCredit,
                    'amount_amd'        => (float) $data['effective_interest_amount'],
                    'credit_partner_id' => $clientId,
                ]);
            }

            if ((float)$data['interest_amount'] > 0) {
                $created['interest'] = $mkTx([
                    'document_type'     => DocumentJournal::INTEREST_RATE,
                    'debit_account_id'  => $interestDebit,
                    'credit_account_id' => $interestCredit,
                    'amount_amd'        => (float) $data['interest_amount'],
                    'debit_partner_id'  => $clientId,
                    'credit_partner_id' => $clientId,
                ]);
            }
            $this->activity->log(
                action: 'loan_interest_posted',
                description: "Posted interest for Loan NDM #{$loan->id}. Effective: {$data['effective_interest_amount']}, Interest: {$data['interest_amount']}",
                model: LoanNdm::class,
                modelId: $loan->id
            );

            DB::commit();

            return response()->json([
                'status'   => 'ok',
                'created'  => [
                    'effective_tx_id' => $created['effective']->id ?? null,
                    'interest_tx_id'  => $created['interest']->id ?? null,
                ],
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Failed to post interest transactions',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    public function repay(Request $request)
    {
        $data = $request->validate([
            'document_journal_id' => 'required|integer|exists:documents_journal,id',
            'operation_date'      => 'required|date',
            'currency_id'         => 'nullable|integer|exists:currencies,id',

            'principal_amount'    => 'nullable|numeric|min:0',
            'interest_amount'     => 'nullable|numeric|min:0',
            'tax_from_interest'   => 'nullable|numeric|min:0',

            'comment'             => 'nullable|string',
            'cash'                => 'boolean',

            'interest_unused_part'      => 'nullable|numeric|min:0',
            'penalty_overdue_principal' => 'nullable|numeric|min:0',
            'penalty_overdue_interest'  => 'nullable|numeric|min:0',
            'tax_total'                 => 'nullable|numeric|min:0',
            'tax_from_penalty_pr'       => 'nullable|numeric|min:0',
            'tax_from_penalty_int'      => 'nullable|numeric|min:0',
            'total_amount'              => 'nullable|numeric|min:0',
            'account_id'                =>  'nullable|integer|exists:chart_of_accounts,id',
        ]);
        // NDM4 (owner decision 2026-12-15): attracted loans are received and repaid by
        // bank only. The posting rules use the bank account (102101), so a 'cash' choice
        // put the money in the cash book while the ledger booked it to the bank.
        $data['cash'] = false;

        $baseJournal = DocumentJournal::with('journalable')->findOrFail($data['document_journal_id']);

        /** @var LoanNdm|null $loan */
        $loan = $baseJournal->journalable instanceof LoanNdm
            ? $baseJournal->journalable
            : LoanNdm::find($baseJournal->journalable_id);

        if (!$loan) {
            return response()->json(['message' => 'Related LoanNdm not found.'], 404);
        }

        $principal = (float)($data['principal_amount'] ?? 0);
        $interest  = (float)($data['interest_amount'] ?? 0);
        $taxInt    = (float)($data['tax_from_interest'] ?? 0);

        // NDM6: an all-zero repayment answered "ok" and stored an empty detail row.
        if ($principal <= 0 && $interest <= 0 && $taxInt <= 0) {
            throw ValidationException::withMessages([
                'principal_amount' => 'Մուտքագրեք մարվող մայր գումարը, տոկոսը կամ հարկը։',
            ]);
        }

        $result = DB::transaction(function () use ($data, $baseJournal, $loan, $principal, $interest, $taxInt) {
            // NDM6: principal could be repaid past what is owed. Locked, so two repayments
            // at once cannot both pass.
            if ($principal > 0) {
                LoanNdm::whereKey($loan->id)->lockForUpdate()->first();
                $owed = $this->ndmPrincipalOwed($loan);
                if ($principal - $owed > 0.009) {
                    throw ValidationException::withMessages([
                        'principal_amount' => 'Մայր գումարի մարումը գերազանցում է պարտքը։ Մնացել է ' . number_format($owed, 2, '.', '') . '։',
                    ]);
                }
            }

            $lombardId = Client::where('company_name','Diamond Credit')->value('id') ?? 1;
            $clientId = $loan->client_id;
            $loanAccountId = $loan->account_id;

            $documentNumber = Transaction::getNextDocumentNumber();
            $transactionDocumentNumber = $documentNumber;

            $creditAccountId = $loan->account_id;
            $commonJ = [
                'date'             => $data['operation_date'],
                'operation_number' => (DocumentJournal::max('operation_number') ?? 0) + 1,
                'currency_id'      => $data['currency_id'] ?? $baseJournal->currency_id,
                'user_id'          => Auth::id() ?? $baseJournal->user_id,
                'journalable_type' => $baseJournal->journalable_type,
                'journalable_id'   => $baseJournal->journalable_id,
                'cash'             => $data['cash'] ?? true,
                'comment'          => $data['comment'] ?? null,
                'pawnshop_id'      => Auth::user()->pawnshop_id,
            ];

            $detailPayload = [
                'interest_unused_part'      => (float)($data['interest_unused_part']      ?? 0),
                'penalty_overdue_principal' => (float)($data['penalty_overdue_principal'] ?? 0),
                'penalty_overdue_interest'  => (float)($data['penalty_overdue_interest']  ?? 0),
                'tax_total'                 => (float)($data['tax_total']                 ?? 0),
                'tax_from_interest'         => (float)($data['tax_from_interest']         ?? 0),
                'tax_from_penalty_pr'       => (float)($data['tax_from_penalty_pr']       ?? 0),
                'tax_from_penalty_int'      => (float)($data['tax_from_penalty_int']      ?? 0),
                'total_amount'              => (float)($data['total_amount']              ?? 0),
                // NDM11: optional (nullable column, only stored here); read unguarded it was a 500.
                'account_id' => $data['account_id'] ?? null,
            ];

            /** @var \App\Models\NdmRepaymentDetail $detail */
            $detail = NdmRepaymentDetail::create($detailPayload);
            $commonJWithFK = $commonJ + ['ndm_repayment_id' => $detail->id];

            if ($interest > 0) {
                $ruleInterestPayment = PostingRule::where('business_event_filter', 'interest_payment')
                    ->first();

                if (!$ruleInterestPayment) {
                    throw new \RuntimeException('Posting rule for interest_payment not found');
                }
                // NDM9: resolve the partner columns (debit_client_id never existed).
                $debitClient = $ruleInterestPayment->resolveDebitPartnerId($loan);
                $creditClient = $ruleInterestPayment->resolveCreditPartnerId($loan);

                $debitInterestPayment = $ruleInterestPayment->debit_account_id;
                $creditInterestPayment = $ruleInterestPayment->credit_account_id;

                $order = $this->createNdmOrder($loan, Deal::OUT_DEAL, $interest, (bool) $commonJ['cash'], $data['operation_date'], 'Տոկոսի մարում');

                $deal = $this->createDeal(
                    $interest,
                    null,
                    null,
                    null,
                    null,
                    Deal::OUT_DEAL,
                    null,
                    $clientId,
                    $order->id,
                    $commonJ['cash'],
                    null,
                    'Տոկոսի մարում',
                    Deal::NDM_DEAL,
                    null,
                    null,
                    null,
                    $loan->pawnshop_id,
                    $data['operation_date']
                );

                $j = DocumentJournal::create($commonJWithFK + [
                        'deal_id'           => $deal->id,
                        'document_type'     => 'Տոկոսի մարում',
                        'document_number'   => $documentNumber,
                        'amount_amd'        => $interest,
                        'debit_account_id'  => $debitInterestPayment,
                        'credit_account_id' => $creditInterestPayment,
                        'debit_partner_id' => $debitClient,
                        'credit_partner_id' => $creditClient,
                    ]);

                // NDM5: on its own row, not the loan's base journal, so deleting this
                // repayment (DocumentJournal::deleting) takes its ledger entry with it.
                $j->transactions()->create([
                    'date'              => $data['operation_date'],
                    'document_type'     => 'Տոկոսի մարում',
                    'document_number' => $transactionDocumentNumber,
                    'debit_account_id'  => $debitInterestPayment,
                    'credit_account_id' => $creditInterestPayment,
                    'currency_id'       => $commonJ['currency_id'],
                    'amount_amd'        => $interest,
                    'amount_currency'   => $interest,
                    'comment'           => 'Տոկոսի մարում',
                    'debit_partner_id' => $debitClient,
                    'credit_partner_id' => $creditClient,
                ]);

                $documentNumber++;
                $transactionDocumentNumber++;
            }

            if ($principal > 0) {

                $ruleLoanPayment = PostingRule::where('business_event_filter', 'loan_payment')
                    ->first();
                if (!$ruleLoanPayment) {
                    throw new \RuntimeException('Posting rule for loan_payment not found');
                }
                // NDM9: resolve the partner columns (debit_client_id never existed).
                $principalDebitClient = $ruleLoanPayment->resolveDebitPartnerId($loan);
                $principalCreditClient = $ruleLoanPayment->resolveCreditPartnerId($loan);

                $debitLoanPayment = $ruleLoanPayment->debit_account_id;
                $creditLoanPayment = $ruleLoanPayment->credit_account_id;

                $order = $this->createNdmOrder($loan, Deal::COST_OUT_DEAL, $principal, (bool) $commonJ['cash'], $data['operation_date'], 'Վարկի մարում');

                $deal = $this->createDeal(
                    $principal,
                    null,
                    null,
                    null,
                    null,
                    Deal::COST_OUT_DEAL,
                    null,
                    $clientId,
                    $order->id,
                    $commonJ['cash'],
                    null,
                    'Վարկի մարում',
                    Deal::NDM_DEAL,
                    null,
                    null,
                    null,
                    $loan->pawnshop_id,
                    $data['operation_date']
                );

                $j = DocumentJournal::create($commonJWithFK + [
                        'deal_id'           => $deal->id,
                        'document_type'     => 'Վարկի մարում',
                        'document_number'   => $documentNumber,
                        'amount_amd'        => $principal,
                        'debit_account_id'  => $debitLoanPayment,
                        'credit_account_id' => $creditLoanPayment,
                        'debit_partner_id' => $principalDebitClient,
                        'credit_partner_id' => $principalCreditClient,
                    ]);

                // NDM5: on its own row, not the loan's base journal, so deleting this
                // repayment (DocumentJournal::deleting) takes its ledger entry with it.
                $j->transactions()->create([
                    'date'              => $data['operation_date'],
                    'document_type'     => Transaction::LOAN_REPAYMENT,
                    'document_number' => $transactionDocumentNumber,
                    'debit_account_id'  => $debitLoanPayment,
                    'credit_account_id' => $creditLoanPayment,
                    'currency_id'       => $commonJ['currency_id'],
                    'amount_amd'        => $principal,
                    'amount_currency'   => $principal,
                    'comment'           => 'loan_repayment',
                    'debit_partner_id' => $principalDebitClient,
                    'credit_partner_id' => $principalCreditClient,
                ]);

                $documentNumber++;
                $transactionDocumentNumber++;
            }

            if ($taxInt > 0) {
                $ruleTax = PostingRule::where('business_event_filter', 'tax_collection')
                    ->first();
                if (!$ruleTax) {
                    throw new \RuntimeException('Posting rule for tax_collection not found');
                }
                // NDM9: resolve the partner columns (debit_client_id never existed).
                $taxDebitClient = $ruleTax->resolveDebitPartnerId($loan);
                $taxCreditClient = $ruleTax->resolveCreditPartnerId($loan);

                $debitTax = $ruleTax->debit_account_id;
                $creditTax = $ruleTax->credit_account_id;

                // NDM5: the tax is withheld from the lender's interest and paid to the
                // state later, so no money leaves now: no cash order and no deal (the
                // deal made the cash book show it as spent). Only the ledger entry moves
                // it from interest payable to tax payable.
                $j = DocumentJournal::create($commonJWithFK + [
                        'document_type'     => 'Հարկի գանձում տոկոսի մարումից',
                        'document_number'   => $documentNumber,
                        'amount_amd'        => $taxInt,
                        'debit_account_id'  => $debitTax,
                        'credit_account_id' => $creditTax,
                        'debit_partner_id' => $taxDebitClient,
                        'credit_partner_id' => $taxCreditClient,
                    ]);

                // NDM5: on its own row, not the loan's base journal, so deleting this
                // repayment (DocumentJournal::deleting) takes its ledger entry with it.
                $j->transactions()->create([
                    'date'              => $data['operation_date'],
                    'document_type'     => 'Հարկի գանձում տոկոսի մարումից',
                    'document_number' => $transactionDocumentNumber,
                    'debit_account_id'  => $debitTax,
                    'credit_account_id' => $creditTax,
                    'currency_id'       => $commonJ['currency_id'],
                    'amount_amd'        => $taxInt,
                    'amount_currency'   => $taxInt,
                    'comment'           => 'Հարկի գանձում տոկոսի մարումից',
                    'debit_partner_id' => $taxDebitClient,
                    'credit_partner_id' => $taxCreditClient,
                ]);

                $documentNumber++;
                $transactionDocumentNumber++;
            }
            $this->activity->log(
                action: 'loan_repayment',
                description: "Repayment for Loan NDM #{$loan->id}. Principal: {$principal}, Interest: {$interest}, Tax: {$taxInt}",
                model: LoanNdm::class,
                modelId: $loan->id
            );

            return response()->json(['status' => 'ok']);
        });

        IdempotencyKey::where('key', $request->header('Idempotency-Key'))->update([
            'status_code' => $result->getStatusCode(),
            'response'    => $result->getContent(),
            'locked_at'   => null,
        ]);

        return $result;
    }



    /**
     * Cash/bank order (Մուտքի / Ելքի օրդեր) for one NDM cash movement, numbered in its
     * series (IN / OUT / T-IN / T-OUT) and dated on the operation day. The lender is
     * the order's client, so the printout's Վճարող / Ստացող row shows them.
     */
    /**
     * NDM6: principal still owed to the lender: every receipt (Վարկի ներգրավում rows on
     * the loan's base journal) less every principal repaid (Վարկի մարում rows on the loan).
     * Over all dates, so a backdated repayment is not refused for its order alone.
     */
    private function ndmPrincipalOwed(LoanNdm $loan): float
    {
        $baseIds = DocumentJournal::where('journalable_type', LoanNdm::class)
            ->where('journalable_id', $loan->id)
            ->where('document_type', DocumentJournal::LOAN_NDM_TYPE)
            ->pluck('id');

        $received = (float) DocumentJournal::where('journalable_type', DocumentJournal::class)
            ->whereIn('journalable_id', $baseIds)
            ->where('document_type', DocumentJournal::LOAN_ATTRACTION)
            ->sum('amount_amd');

        $repaid = (float) DocumentJournal::where('journalable_type', LoanNdm::class)
            ->where('journalable_id', $loan->id)
            ->where('document_type', DocumentJournal::LOAN_REPAYMENT)
            ->sum('amount_amd');

        return round($received - $repaid, 2);
    }

    private function createNdmOrder(LoanNdm $loan, string $type, float $amount, bool $cash, string $date, string $purpose): Order
    {
        // Same rounding createDeal applies, so the order and its deal carry one amount.
        $amount = $cash ? round($amount, 2) : $amount;
        $client = $loan->client;
        $receiver = $client
            ? ($client->type === 'legal'
                ? $client->company_name
                : trim($client->name . ' ' . $client->surname . ' ' . ($client->middle_name ?? '')))
            : null;

        // NDM operations are often entered after the fact: the order goes in at its
        // date's place in the series, like other dated orders.
        return app(DocumentNumberService::class)->createOrderAtDate([
            'type'        => $type,
            'title'       => $purpose,
            'pawnshop_id' => $loan->pawnshop_id ?? Auth::user()->pawnshop_id,
            'order'       => $this->getOrder($cash, $type),
            'amount'      => $amount,
            'date'        => Carbon::parse($date)->toDateString(),
            'purpose'     => $purpose,
            'receiver'    => $receiver,
            'client_id'   => $loan->client_id,
            'cash'        => $cash,
            'filter'      => Order::NDM_FILTER,
            'user_id'     => Auth::id(),
        ]);
    }

public function loanNdmJournal(Request $request): JsonResponse
    {
        $from = $request->query('from_date');
        $to   = $request->query('to_date');

        $query = LoanNdm::with([
            'client:id,type,name,surname,company_name,social_card_number,tax_number',
            'currency:id,code',
            'user:id,name,surname',
        ])
            ->when($from && $to, fn($q) => $q->whereBetween('contract_date', [$from, $to]))
            ->when($from && !$to, fn($q) => $q->where('contract_date', '>=', $from))
            ->when(!$from && $to, fn($q) => $q->where('contract_date', '<=', $to))
            ->orderBy('id', 'desc');

        $page = $query->paginate(20);

        $page->getCollection()->transform(function (LoanNdm $ndm) {
            $client = $ndm->client;
            $partnerName = $client
                ? ($client->type === 'legal'
                    ? ($client->company_name ?? '')
                    : trim(($client->name ?? '').' '.($client->surname ?? '')))
                : null;

            $partnerCode = $client
                ? ($client->type === 'individual'
                    ? ($client->social_card_number ?? null)
                    : ($client->tax_number ?? null))
                : null;

            return [
                'id'                  => $ndm->id,
                'date'                => optional($ndm->contract_date)->format('Y-m-d'),
                'document_number'     => $ndm->contract_number,
                'document_type'       => Transaction::LOAN_NDM_TYPE,
                'amount_amd'          => $ndm->amount,
                'amount_currency_id'  => $ndm->currency_id,
                'debit_partner_code'  => $partnerCode,
                'debit_partner_name'  => $partnerName,
                'comment'             => $ndm->comment ?? null,
                'user_id'             => auth()->user()->id ?? null,
                'disbursement_date'   => optional($ndm->disbursement_date)->format('Y-m-d'),
                'amount_currency_relation' => $ndm->currency ? ['id' => $ndm->currency->id, 'code' => $ndm->currency->code] : null,
                'user' => $ndm->user,

            ];
        });

        return response()->json($page);
    }
}
