<?php

namespace App\Http\Controllers;

use App\Exports\DocumentsJournalExport;
use App\Http\Resources\DocumentJournalResource;
use App\Models\Client;
use App\Models\DocumentJournal;
use App\Models\LoanNdm;
use App\Models\ReminderOrder;
use App\Services\ReminderOrderCurrency;
use Illuminate\Validation\ValidationException;
use App\Services\ActivityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;

class DocumentJournalController
{
    protected ActivityService $activity;

    public function __construct(ActivityService $activity)
    {
        $this->activity = $activity;
    }
    public function index(Request $request): JsonResponse
    {
        $from           = $request->query('from_date');
        $to             = $request->query('to_date');
        $documentNumber = $request->query('document_number');
        $partnerName    = $request->query('partner_name');
        $partnerIds     = $request->query('partner_ids', []);
        $comment        = trim((string) $request->query('comment', ''));

        $typeMap = [
            'ndm' => DocumentJournal::LOAN_NDM_TYPE,
            // 'cash_in' => DocumentJournal::CASH_IN_TYPE,
            // 'cash_out' => DocumentJournal::CASH_OUT_TYPE,
        ];

        $requestType  = $request->query('document_type');
        $documentType = $typeMap[$requestType] ?? $requestType;

        // document_types[]=...: exact match on any of the selected types
        $documentTypes = collect((array) $request->query('document_types', []))
            ->filter(fn ($t) => is_string($t) && trim($t) !== '')
            ->map(fn ($t) => $typeMap[trim($t)] ?? trim($t))
            ->unique()
            ->values()
            ->all();

        $sortKey = (string) $request->query('sort_by', 'id');
        $sortDir = strtolower((string) $request->query('sort_dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        $sortMap = [
            'date'              => 'date',
            'document_number'   => 'document_number',
            'document_type'     => 'document_type',
            'amount_amd'        => 'amount_amd',
            'amount_foreign'    => 'amount_currency',
            'disbursement_date' => 'created_at',
            'debit_partner_name'=> 'debit_partner_id',
            'credit_partner_name'=> 'credit_partner_id',
        ];
        $sortColumn = $sortMap[$sortKey] ?? 'id';

        $query = DocumentJournal::with([
            'currency:id,code',
            'debitAccount:id,code,currency_id',
            'debitAccount.currency:id,code',
            'creditAccount:id,code,currency_id',
            'creditAccount.currency:id,code',
            'debitPartner:id,type,name,surname,company_name,social_card_number,tax_number',
            'creditPartner:id,type,name,surname,company_name,social_card_number,tax_number',
            'user:id,name,surname',
        ])
            ->when($documentType, fn($q) => $q->where('document_type','LIKE', '%' . $documentType . '%'))
            ->when(!empty($documentTypes), fn($q) => $q->whereIn('document_type', $documentTypes))
            ->when($documentNumber, fn($q) => $q->where('document_number', 'LIKE', $documentNumber . '%'))
            ->when($comment !== '', fn($q) => $q->where('comment', 'LIKE', '%' . addcslashes($comment, '%_\\') . '%'))
            ->when($from && $to,  fn($q) => $q->whereBetween('date', [$from, $to]))
            ->when($from && !$to, fn($q) => $q->where('date', '>=', $from))
            ->when(!$from && $to, fn($q) => $q->where('date', '<=', $to))
            ->when(!empty($partnerIds), function ($q) use ($partnerIds) {
                $ids = is_array($partnerIds) ? $partnerIds : [$partnerIds];
                $q->where(function ($q2) use ($ids) {
                    $q2->whereIn('debit_partner_id', $ids)
                       ->orWhereIn('credit_partner_id', $ids);
                });
            })
            ->when($partnerName, function ($q) use ($partnerName) {
                $nameIds = Client::where(function ($c) use ($partnerName) {
                    $c->where('company_name', 'LIKE', '%' . $partnerName . '%')
                      ->orWhereRaw("CONCAT(COALESCE(name,''), ' ', COALESCE(surname,'')) LIKE ?", ['%' . $partnerName . '%'])
                      ->orWhere('name', 'LIKE', '%' . $partnerName . '%')
                      ->orWhere('surname', 'LIKE', '%' . $partnerName . '%');
                })->pluck('id');

                $q->where(function ($q2) use ($nameIds) {
                    $q2->whereIn('debit_partner_id', $nameIds)
                       ->orWhereIn('credit_partner_id', $nameIds);
                });
            })
            ->orderBy($sortColumn, $sortDir)
            ->orderByDesc('id');

        $perPage = (int) $request->query('per_page', 20);
        $perPage = $perPage > 0 ? min($perPage, 100) : 20;
        $amountSum = (float) (clone $query)->sum('amount_amd');
        $page = $query->paginate($perPage);

        $page->getCollection()->transform(function (DocumentJournal $j) {
            $partner = $j->debitPartner;
            $creditPartner = $j->creditPartner;

            $partnerCode = $partner
                ? ($partner->type === 'individual'
                    ? ($partner->social_card_number ?? null)
                    : ($partner->tax_number ?? null))
                : null;
            $creditPartnerCode = $creditPartner
                ? ($creditPartner->type === 'individual'
                    ? ($creditPartner->social_card_number ?? null)
                    : ($creditPartner->tax_number ?? null))
                : null;

            $partnerName = $partner
                ? ($partner->type === 'legal'
                    ? ($partner->company_name ?? '')
                    : trim(($partner->name ?? '') . ' ' . ($partner->surname ?? '')))
                : null;
            $creditPartnerName = $creditPartner
                ? ($creditPartner->type === 'legal'
                    ? ($creditPartner->company_name ?? '')
                    : trim(($creditPartner->name ?? '') . ' ' . ($creditPartner->surname ?? '')))
                : null;

            return [
                'id' => $j->id,
                'date'                => optional($j->date)->format('Y-m-d'),
                'document_number'     => $j->document_number,
                'document_type'       => $j->document_type,
                'amount_currency'     => $j->currency?->code,
                'amount_currency_id'  => $j->currency_id,
                'amount_amd'          => $j->amount_amd,
                'debit_account_id'    => $j->debit_account_id,
                'credit_account_id'    => $j->credit_account_id,
                'debit_account_code'  => $j->debitAccount?->code,
                'credit_account_code' => $j->creditAccount?->code,
                'amount_foreign'      => $j->amount_currency,
                'debit_account_currency_id'    => $j->debitAccount ? ($j->debitAccount->currency_id ?? 1) : null,
                'debit_account_currency_code'  => $j->debitAccount ? ($j->debitAccount->currency?->code ?? 'AMD') : null,
                'credit_account_currency_id'   => $j->creditAccount ? ($j->creditAccount->currency_id ?? 1) : null,
                'credit_account_currency_code' => $j->creditAccount ? ($j->creditAccount->currency?->code ?? 'AMD') : null,
                'debit_partner_id'    => $j->debit_partner_id,
                'debit_partner_code'  => $partnerCode,
                'debit_partner_name'  => $partnerName,
                'credit_partner_id'   => $j->credit_partner_id,
                'credit_partner_code'  => $creditPartnerCode,
                'credit_partner_name'  => $creditPartnerName,
                'cash'                => (bool) $j->cash,
                'comment'             => $j->comment,
                'user_id'             => $j->user_id,
                'user'                => $j->user,
                'disbursement_date'   => optional($j->created_at)->format('Y-m-d H:i:s'),
                'journalable_id'      => $j->journalable_id,
            ];
        });

        $pagePayload = $page->toArray();
        $pagePayload['amount_sum'] = $amountSum;

        return response()->json($pagePayload);
    }
    public function documentTypes(Request $request): JsonResponse
    {
        $from = $request->query('from_date');
        $to   = $request->query('to_date');

        $types = DocumentJournal::query()
            ->when($from && $to, fn ($q) => $q->whereBetween('date', [$from, $to]))
            ->when($from && !$to, fn ($q) => $q->where('date', '>=', $from))
            ->when(!$from && $to, fn ($q) => $q->where('date', '<=', $to))
            ->whereNotNull('document_type')
            ->where('document_type', '!=', DocumentJournal::LOAN_NDM_TYPE)
            ->distinct()
            ->orderBy('document_type')
            ->pluck('document_type');

        return response()->json(['data' => $types]);
    }

    public function show($id): JsonResponse
    {
        $j = DocumentJournal::with([
            'currency:id,code',
            'debitAccount:id,code,currency_id',
            'debitAccount.currency:id,code',
            'creditAccount:id,code,currency_id',
            'creditAccount.currency:id,code',
            'debitPartner:id,type,name,surname,company_name,social_card_number,tax_number',
            'user:id,name,surname',
        ])->findOrFail($id);

        $partner = $j->debitPartner;

        $partnerCode = $partner
            ? ($partner->type === 'individual'
                ? ($partner->social_card_number ?? null)
                : ($partner->tax_number ?? null))
            : null;

        $partnerName = $partner
            ? ($partner->type === 'legal'
                ? ($partner->company_name ?? '')
                : trim(($partner->name ?? '') . ' ' . ($partner->surname ?? '')))
            : null;

        $data = [
            'id'                  => $j->id,
            'date'                => optional($j->date)->format('Y-m-d'),
            'document_number'     => $j->document_number,
            'document_type'       => $j->document_type,
            'amount_currency'     => $j->currency?->code,
            'amount_currency_id'  => $j->currency_id,
            'amount_amd'          => $j->amount_amd,
            'amount_foreign'      => $j->amount_currency,
            'debit_account_id'    => $j->debit_account_id,
            'credit_account_id'   => $j->credit_account_id,
            'debit_account_code'  => $j->debitAccount?->code,
            'credit_account_code' => $j->creditAccount?->code,
            'debit_account_currency_id'    => $j->debitAccount ? ($j->debitAccount->currency_id ?? 1) : null,
            'debit_account_currency_code'  => $j->debitAccount ? ($j->debitAccount->currency?->code ?? 'AMD') : null,
            'credit_account_currency_id'   => $j->creditAccount ? ($j->creditAccount->currency_id ?? 1) : null,
            'credit_account_currency_code' => $j->creditAccount ? ($j->creditAccount->currency?->code ?? 'AMD') : null,
            'debit_partner_code'  => $partnerCode,
            'debit_partner_name'  => $partnerName,
            'comment'             => $j->comment,
            'user_id'             => $j->user_id,
            'user'                => $j->user,
            'disbursement_date'   => optional($j->created_at)->format('Y-m-d H:i:s'),
        ];

        return response()->json($data);
    }

    public function trashed(Request $request): JsonResponse
    {
        $from = $request->query('from_date');
        $to   = $request->query('to_date');

        $query = DocumentJournal::onlyTrashed()
            ->with([
                'currency:id,code',
                'debitPartner:id,type,name,surname,company_name,social_card_number,tax_number',
                'user:id,name,surname',
            ])
            ->betweenDates($from, $to)
            ->orderByDesc('id');

        $perPage = (int) $request->query('per_page', 20);
        $perPage = $perPage > 0 ? min($perPage, 100) : 20;
        $page = $query->paginate($perPage);

        $page->getCollection()->transform(function (DocumentJournal $j) {
            $partner = $j->debitPartner;
            $partnerCode = $partner
                ? ($partner->type === 'individual'
                    ? ($partner->social_card_number ?? null)
                    : ($partner->tax_number ?? null))
                : null;

            $partnerName = $partner
                ? ($partner->type === 'legal'
                    ? ($partner->company_name ?? '')
                    : trim(($partner->name ?? '') . ' ' . ($partner->surname ?? '')))
                : null;

            return [
                'id'                  => $j->id,
                'date'                => optional($j->date)->format('Y-m-d'),
                'document_number'     => $j->document_number,
                'document_type'       => $j->document_type,
                'amount_currency'     => $j->currency?->code,
                'amount_currency_id'  => $j->currency_id,
                'amount_amd'          => $j->amount_amd,
                'debit_partner_code'  => $partnerCode,
                'debit_partner_name'  => $partnerName,
                'comment'             => $j->comment,
                'user_id'             => $j->user_id,
                'user'                => $j->user,
                'disbursement_date'   => optional($j->created_at)->format('Y-m-d H:i:s'),
                'deleted_at'          => optional($j->deleted_at)?->format('Y-m-d H:i:s'),
            ];
        });

        return response()->json($page);
    }
    public function restore(int $id): JsonResponse
    {
        DB::beginTransaction();
        try {
            $journal = DocumentJournal::onlyTrashed()->findOrFail($id);

            $journal->restore();

            DB::commit();
            return response()->json(['message' => 'Փաստաթուղթը վերականգնվեց հաջողությամբ.']);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Վերականգնումը ձախողվեց',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }
    public function forceDestroy(int $id): JsonResponse
    {
        DB::beginTransaction();
        try {
            $journal = DocumentJournal::withTrashed()->findOrFail($id);
            $journal->loadMissing(['journalable', 'transactions' => fn($q) => $q->withTrashed(),
                'journals'     => fn($q) => $q->withTrashed()]);

            if ($journal->document_type === DocumentJournal::LOAN_NDM_TYPE) {
                $journal->transactions()->withTrashed()->forceDelete();
                // NDM5: repayment entries hang on their own rows now.
                DocumentJournal::ndmRepaymentTransactions($journal->journalable_type, $journal->journalable_id)->withTrashed()->forceDelete();
                $journal->journals()->withTrashed()->forceDelete();

                $source = $journal->journalable;
                if ($source instanceof \App\Models\LoanNdm) {
                    method_exists($source, 'forceDelete') ? $source->forceDelete() : $source->delete();
                }
            }

            $journal->forceDelete();

            DB::commit();
            return response()->json(['message' => 'Փաստաթուղթը վերջնական ջնջվեց.']);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Վերջնական ջնջումը ձախողվեց',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    public function export(Request $request)
    {
        $from = $request->query('from_date');
        $to   = $request->query('to_date');
        $type = $request->query('document_type');

        $this->activity->log(
            'export_v01',
            "Export V01 to {$to}"
        );
        return Excel::download(
            new DocumentsJournalExport($from, $to, $type),
            'ՓաստաթղթերիՄատյան.xlsx'
        );
    }

    public function update(Request $request, DocumentJournal $journal): JsonResponse
    {
        $data = $request->validate([
            'date'             => ['sometimes','date'],
            'document_number'  => ['sometimes','string','nullable','max:255'],
            'document_type'    => ['sometimes','string','max:255'],
            'currency_id'      => ['sometimes','nullable','integer','exists:currencies,id'],
            'amount_amd'       => ['sometimes','numeric'],
            'amount_currency'  => ['sometimes','nullable','numeric'],
            'debit_partner_id' => ['sometimes','nullable','integer','exists:clients,id'],
            'credit_partner_id' => ['sometimes','nullable','integer','exists:clients,id'],
            'debit_account_id'  => ['sometimes','nullable','integer','exists:chart_of_accounts,id'],
            'credit_account_id' => ['sometimes','nullable','integer','exists:chart_of_accounts,id'],
            'cash'             => ['sometimes','boolean'],
            'comment'          => ['sometimes','nullable','string'],
             'user_id'         => ['sometimes','nullable','integer','exists:users,id'],
        ]);

        $journal->loadMissing('journalable');
        $source = $journal->journalable;

        // Memorial orders: currencies follow the accounts (per side), never a client currency_id.
        $orderCurrency = null;
        if ($source instanceof ReminderOrder) {
            unset($data['currency_id']);
            if (array_key_exists('amount_currency', $data) && is_numeric($data['amount_currency'])
                && (float) $data['amount_currency'] == 0.0) {
                $data['amount_currency'] = null;
            }

            $debitId  = array_key_exists('debit_account_id', $data) ? $data['debit_account_id'] : $source->debit_account_id;
            $creditId = array_key_exists('credit_account_id', $data) ? $data['credit_account_id'] : $source->credit_account_id;
            $amountCurrency = array_key_exists('amount_currency', $data) ? $data['amount_currency'] : $source->amount_currency;
            $debitId  = $debitId ? (int) $debitId : null;
            $creditId = $creditId ? (int) $creditId : null;

            $errors = ReminderOrderCurrency::errors($debitId, $creditId, $amountCurrency);
            if (array_key_exists('amount_amd', $data) && (!is_numeric($data['amount_amd']) || (float) $data['amount_amd'] <= 0)) {
                $errors['amount_amd'] = 'Գումարը պետք է լինի 0-ից մեծ։';
            }
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }

            $orderCurrency = ReminderOrderCurrency::resolve($debitId, $creditId);
            $foreignAmount = ReminderOrderCurrency::foreignAmount($orderCurrency, $amountCurrency);
            $data['currency_id']     = ReminderOrderCurrency::orderCurrencyId($orderCurrency);
            $data['amount_currency'] = $foreignAmount ?? 0;
        }

        DB::beginTransaction();
        try {
            $originalType = $journal->document_type;

            $journal->fill($data);
            $journal->save();

            // Many rows share a LoanNdm/parent journal as journalable; only the row that
            // represents the source record itself may write back to it.
            if ($source instanceof LoanNdm && $originalType === DocumentJournal::LOAN_NDM_TYPE) {
                $this->copyMapped($data, $source, [
                    'date'             => 'contract_date',
                    'document_number'  => 'contract_number',
                    'currency_id'      => 'currency_id',
                    'amount_amd'       => 'amount',
                    'debit_partner_id' => 'client_id',
                    'comment'          => 'comment',
                ]);
                $source->save();
            } elseif ($source instanceof ReminderOrder) {
                $this->copyMapped($data, $source, [
                    'date'              => 'order_date',
                    'document_number'   => 'num',
                    'amount_amd'        => 'amount',
                    'currency_id'       => 'currency_id',
                    'comment'           => 'comment',
                    'debit_account_id'  => 'debit_account_id',
                    'debit_partner_id'  => 'debit_partner_id',
                    'credit_account_id' => 'credit_account_id',
                    'credit_partner_id' => 'credit_partner_id',
                ]);
                // The journal row stores 0 for "no foreign amount"; the order stores null.
                $source->amount_currency = $orderCurrency['foreign_currency_id'] ? $data['amount_currency'] : null;
                $source->save();

                // Keep the ledger rows in step with the journal row.
                $txData = [];
                foreach (['date', 'document_number', 'amount_amd', 'comment',
                          'debit_account_id', 'debit_partner_id',
                          'credit_account_id', 'credit_partner_id'] as $col) {
                    if (array_key_exists($col, $data)) {
                        $txData[$col] = $data[$col];
                    }
                }
                $txData['debit_currency_id']  = $orderCurrency['debit_currency_id'];
                $txData['credit_currency_id'] = $orderCurrency['credit_currency_id'];
                $txData['amount_currency']    = $data['amount_currency'];
                $txData['amount_currency_id'] = $orderCurrency['foreign_currency_id'];
                if (array_key_exists('debit_account_id', $data) || array_key_exists('credit_account_id', $data)) {
                    $type = $source->resolveDocumentType();
                    if ($journal->document_type !== $type) {
                        $journal->document_type = $type;
                        $journal->save();
                    }
                    $txData['document_type'] = $type;
                }
                if ($txData) {
                    $journal->transactions()->update($txData);
                }
            }

            DB::commit();

            return response()->json([
                'message' => 'Document journal updated successfully',
            ]);

        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Update failed',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }
    private function copyMapped(array $data, \Illuminate\Database\Eloquent\Model $target, array $map): void
    {
        foreach ($map as $from => $to) {
            if (!array_key_exists($from, $data)) {
                continue;
            }
            foreach ((array) $to as $column) {
                $target->{$column} = $data[$from];
            }
        }
    }

    public function destroy(DocumentJournal $journal): JsonResponse
    {
        DB::beginTransaction();
        try {
            $journal->loadMissing(['journalable', 'transactions', 'journals']);

            $source = $journal->journalable;

            if ($journal->document_type === DocumentJournal::LOAN_NDM_TYPE) {
                $journal->transactions()->delete();
                $journal->journals()->delete();

                if ($source instanceof LoanNdm) {
                    $source->delete();
                }
            } elseif ($source instanceof ReminderOrder) {
                $journal->transactions()->delete();
                $source->delete();
            }

            $journal->delete();

            DB::commit();
            return response()->json(['message' => 'Document journal deleted successfully']);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Delete failed',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }
    public function getContractDocsHistory(int $contractId): JsonResponse
    {
        $contract = \App\Models\Contract::find($contractId);

        if (!$contract) {
            return response()->json(['message' => 'Պայմանագիրը չի գտնվել'], 404);
        }

        $rootDoc = DocumentJournal::where('journalable_id', $contractId)
            ->whereIn('journalable_type', ['Contract', 'App\Models\Contract'])
            ->first();

        if (!$rootDoc) {
            return response()->json(['message' => 'Պայմանագրի հետ կապված փաստաթուղթ չի գտնվել'], 404);
        }

        $allIds = $this->collectAllRelatedIds($rootDoc,$contractId);

        $clientId = $contract->client_id;

        $documents = DocumentJournal::whereIn('id', $allIds)
            ->where(function ($q) use ($clientId) {
                $q->where('debit_partner_id', $clientId)
                  ->orWhere('credit_partner_id', $clientId);
            })
            ->with(['debitAccount:id,code', 'creditAccount:id,code'])
            ->orderBy('id', 'desc')
            ->get();

        return response()->json(DocumentJournalResource::collection($documents));
    }

    private function collectAllRelatedIds(DocumentJournal $doc, $contractId = null, &$ids = []): array
    {
        $ids[] = $doc->id;

        $children = DocumentJournal::where(function ($query) use ($doc, $contractId) {
            $query->where(function ($q) use ($doc) {
                $q->where('journalable_id', $doc->id)
                    ->where('journalable_type', DocumentJournal::class);
            });

            if ($contractId !== null) {
                $query->orWhere(function ($q) use ($contractId) {
                    $q->where('journalable_type', 'App\Models\Contract')
                        ->where('journalable_id', $contractId);
                });
            }
        })->orderBy('id','desc')->get();

        foreach ($children as $child) {
            $this->collectAllRelatedIds($child,null, $ids);
        }

        return $ids;
    }
    public function journalVsTransactionMismatch(Request $request)
    {
        $rows = DB::table('documents_journal as dj')
            ->join('transactions as t', function ($join) {
                $join->on('t.transactionable_id', '=', 'dj.id')
                    ->where('t.transactionable_type', '=', DocumentJournal::class);
            })
            ->whereNull('dj.deleted_at')
            ->whereNull('t.deleted_at')
            ->whereRaw('ABS(dj.amount_amd - t.amount_amd) > 0.01')
            ->select([
                'dj.id as journal_id',
                'dj.date',
                'dj.document_type',
                'dj.document_number',
                'dj.amount_amd as journal_amount',
                't.id as transaction_id',
                't.amount_amd as transaction_amount',
                DB::raw('(dj.amount_amd - t.amount_amd) as diff'),
            ])
            ->orderBy('dj.id')
            ->get();

        return response()->json([
            'count' => $rows->count(),
            'data'  => $rows,
        ]);
    }
    /**
     * GET /api/inner/tx-dj-diff-ids?to=2026-04-30
     *
     * Ցույց է տալիս ԿՈՆԿՐԵՏ ID-ները որոնք պատճառ են difference-ի:
     *   tx_only  = transactions որ journal-ում ՉԿԱՆ  → ավելացնում են tx side
     *   dj_only  = journals      որ transaction-ում ՉԿԱՆ → ավելացնում են dj side
     *   difference = tx_only_total - dj_only_total
     */
    public function txDjDiffIds(Request $request)
    {
        $to      = $request->query('to', now()->toDateString());
        $djClass = DocumentJournal::class;

        // ── A. Transactions-ն ՈՐ JOURNAL-ՈՒՄ ՉԿԱՆ ──────────────────────────
        // A1. transactionable_type = null
        $txNullType = DB::table('transactions')
            ->whereNull('deleted_at')
            ->whereNull('transactionable_type')
            ->whereDate('date', '<=', $to)
            ->select('id as tx_id', 'date', 'document_type', 'document_number', 'amount_amd', 'comment')
            ->orderBy('id')->get();

        // A2. transactionable_type = DocumentJournal, բայց journal soft-deleted
        $txJournalDeleted = DB::table('transactions as t')
            ->join('documents_journal as dj', 'dj.id', '=', 't.transactionable_id')
            ->whereNull('t.deleted_at')
            ->whereNotNull('dj.deleted_at')
            ->where('t.transactionable_type', $djClass)
            ->whereDate('t.date', '<=', $to)
            ->select('t.id as tx_id', 't.date', 't.document_type', 't.document_number',
                     't.amount_amd', 't.comment',
                     'dj.id as journal_id', 'dj.deleted_at as journal_deleted_at')
            ->orderBy('t.id')->get();

        // A3. transactionable_type = DocumentJournal, բայց journal row-ն ընդհանրապես չկա
        $txOrphan = DB::table('transactions as t')
            ->leftJoin('documents_journal as dj', function ($j) use ($djClass) {
                $j->on('dj.id', '=', 't.transactionable_id')
                  ->where('t.transactionable_type', '=', $djClass);
            })
            ->whereNull('t.deleted_at')
            ->where('t.transactionable_type', $djClass)
            ->whereDate('t.date', '<=', $to)
            ->whereNull('dj.id')
            ->select('t.id as tx_id', 't.date', 't.document_type', 't.document_number',
                     't.amount_amd', 't.comment', 't.transactionable_id as missing_journal_id')
            ->orderBy('t.id')->get();

        $txOnlyTotal = $txNullType->sum('amount_amd')
                     + $txJournalDeleted->sum('amount_amd')
                     + $txOrphan->sum('amount_amd');

        // ── B. Journals-ն ՈՐ TRANSACTION-ՈՒՄ ՉԿԱՆ ──────────────────────────
        $djNoTx = DB::table('documents_journal as dj')
            ->leftJoin('transactions as t', function ($j) use ($djClass) {
                $j->on('t.transactionable_id', '=', 'dj.id')
                  ->where('t.transactionable_type', '=', $djClass)
                  ->whereNull('t.deleted_at');
            })
            ->whereNull('dj.deleted_at')
            ->whereDate('dj.date', '<=', $to)
            ->whereNull('t.id')
            ->select('dj.id as journal_id', 'dj.date', 'dj.document_type', 'dj.document_number',
                     'dj.amount_amd', 'dj.comment')
            ->orderBy('dj.id')->get();

        $djOnlyTotal = $djNoTx->sum('amount_amd');

        // ── Totals & check ───────────────────────────────────────────────────
        $txTotal = DB::table('transactions')->whereNull('deleted_at')->whereDate('date', '<=', $to)->sum('amount_amd');
        $djTotal = DB::table('documents_journal')->whereNull('deleted_at')->whereDate('date', '<=', $to)->sum('amount_amd');

        return response()->json([
            'to'                      => $to,
            'transactions_total'      => $txTotal,
            'documents_journal_total' => $djTotal,
            'difference'              => round($txTotal - $djTotal, 2),

            'tx_only' => [
                'total'           => round($txOnlyTotal, 2),
                'null_type'       => ['cnt' => $txNullType->count(),       'total' => $txNullType->sum('amount_amd'),       'rows' => $txNullType],
                'journal_deleted' => ['cnt' => $txJournalDeleted->count(), 'total' => $txJournalDeleted->sum('amount_amd'), 'rows' => $txJournalDeleted],
                'orphan'          => ['cnt' => $txOrphan->count(),         'total' => $txOrphan->sum('amount_amd'),         'rows' => $txOrphan],
            ],

            'dj_only' => [
                'total' => round($djOnlyTotal, 2),
                'cnt'   => $djNoTx->count(),
                'rows'  => $djNoTx,
            ],

            // tx_only_total - dj_only_total պետք է = difference
            'check_formula' => round($txOnlyTotal - $djOnlyTotal, 2),
        ]);
    }

    /**
     * GET /api/inner/tx-vs-journal-diff?to=2026-04-30
     */
    public function txVsJournalDiff(Request $request)
    {
        $to      = $request->query('to', now()->toDateString());
        $djClass = DocumentJournal::class;

        $byType = DB::table('transactions')
            ->whereNull('deleted_at')
            ->whereDate('date', '<=', $to)
            ->selectRaw('COALESCE(transactionable_type, "(null)") as transactionable_type, COUNT(*) as cnt, SUM(amount_amd) as total')
            ->groupBy('transactionable_type')
            ->orderByRaw('SUM(amount_amd) DESC')
            ->get();

        // 2. Journal soft-deleted, transaction active
        $journalDeletedRows = DB::table('transactions as t')
            ->join('documents_journal as dj', 'dj.id', '=', 't.transactionable_id')
            ->whereNull('t.deleted_at')
            ->whereNotNull('dj.deleted_at')
            ->where('t.transactionable_type', $djClass)
            ->whereDate('t.date', '<=', $to)
            ->select([
                't.id as transaction_id', 't.date', 't.document_type', 't.document_number',
                't.amount_amd as tx_amount', 't.comment as tx_comment',
                'dj.id as journal_id', 'dj.amount_amd as journal_amount',
                'dj.comment as journal_comment', 'dj.deleted_at as journal_deleted_at',
            ])
            ->orderBy('t.date')->get();

        $journalDeleted = [
            'cnt'   => $journalDeletedRows->count(),
            'total' => $journalDeletedRows->sum('tx_amount'),
            'rows'  => $journalDeletedRows,
        ];

        // 3. Orphan — transactionable_type = DocumentJournal, բայց journal row չկա
        $orphanRows = DB::table('transactions as t')
            ->leftJoin('documents_journal as dj', function ($join) use ($djClass) {
                $join->on('dj.id', '=', 't.transactionable_id')
                     ->where('t.transactionable_type', '=', $djClass);
            })
            ->whereNull('t.deleted_at')
            ->where('t.transactionable_type', $djClass)
            ->whereDate('t.date', '<=', $to)
            ->whereNull('dj.id')
            ->select([
                't.id as transaction_id', 't.date', 't.document_type', 't.document_number',
                't.amount_amd as tx_amount', 't.comment as tx_comment',
                't.transactionable_id as missing_journal_id',
            ])
            ->orderBy('t.date')->get();

        $orphan = [
            'cnt'   => $orphanRows->count(),
            'total' => $orphanRows->sum('tx_amount'),
            'rows'  => $orphanRows,
        ];

        // 4. NULL transactionable_type (NULL != X → NULL in SQL, ուստի առանձին query)
        $nullTypeRows = DB::table('transactions')
            ->whereNull('deleted_at')
            ->whereNull('transactionable_type')
            ->whereDate('date', '<=', $to)
            ->select([
                'id as transaction_id', 'date', 'document_type', 'document_number',
                'amount_amd as tx_amount', 'comment as tx_comment', 'transactionable_id',
            ])
            ->orderBy('date')->get();

        $nullType = [
            'cnt'   => $nullTypeRows->count(),
            'total' => $nullTypeRows->sum('tx_amount'),
            'rows'  => $nullTypeRows,
        ];

        // 5. Journals WITHOUT any active transaction
        $journalNoTxRows = DB::table('documents_journal as dj')
            ->leftJoin('transactions as t', function ($join) use ($djClass) {
                $join->on('t.transactionable_id', '=', 'dj.id')
                     ->where('t.transactionable_type', '=', $djClass)
                     ->whereNull('t.deleted_at');
            })
            ->whereNull('dj.deleted_at')
            ->whereDate('dj.date', '<=', $to)
            ->whereNull('t.id')
            ->select([
                'dj.id as journal_id', 'dj.date', 'dj.document_type', 'dj.document_number',
                'dj.amount_amd as journal_amount', 'dj.comment as journal_comment',
            ])
            ->orderBy('dj.date')->get();

        $journalNoTx = [
            'cnt'   => $journalNoTxRows->count(),
            'total' => $journalNoTxRows->sum('journal_amount'),
            'rows'  => $journalNoTxRows,
        ];

        // Totals
        $txTotal = DB::table('transactions')->whereNull('deleted_at')->whereDate('date', '<=', $to)->sum('amount_amd');
        $djTotal = DB::table('documents_journal')->whereNull('deleted_at')->whereDate('date', '<=', $to)->sum('amount_amd');

        return response()->json([
            'to'                           => $to,
            'transactions_total'           => $txTotal,
            'documents_journal_total'      => $djTotal,
            'difference'                   => round($txTotal - $djTotal, 2),
            'breakdown_by_type'            => $byType,
            'journal_soft_deleted'         => $journalDeleted,
            'orphan_transactions'          => $orphan,
            'null_type_transactions'       => $nullType,
            'journals_without_transaction' => $journalNoTx,
        ]);
    }
}
