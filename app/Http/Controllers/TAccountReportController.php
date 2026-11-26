<?php

namespace App\Http\Controllers;

use App\Models\ChartOfAccount;
use App\Models\DocumentJournal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TAccountReportController extends Controller
{
    private const AMD_ID = 1;

    /**
     * GET /api/admin/reports/t-account
     *
     * T-account (Տ հաշվային) for a single chart-of-accounts code.
     * Data source: documents_journal table only.
     *
     * AMD accounts (chart_of_accounts.currency_id NULL or 1) are reported in amount_amd.
     * Foreign-currency accounts (e.g. 102104 USD) are reported only in their own currency:
     * a journal row counts with its amount_currency when its currency_id matches the
     * account's currency, otherwise (e.g. AMD-only revaluation entries) with 0.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $startDate = $request->query('startDate');
        $endDate   = $request->query('endDate');
        $accountId = $request->query('accountId');
        $accountCode = $request->query('accountCode');

        if ($startDate === null || $startDate === '') {
            return response()->json(['error' => 'startDate is required'], 400);
        }
        if ($endDate === null || $endDate === '') {
            return response()->json(['error' => 'endDate is required'], 400);
        }

        $startParsed = strtotime($startDate);
        $endParsed   = strtotime($endDate);
        if ($startParsed === false || date('Y-m-d', $startParsed) !== $startDate) {
            return response()->json(['error' => 'startDate must be a valid date'], 400);
        }
        if ($endParsed === false || date('Y-m-d', $endParsed) !== $endDate) {
            return response()->json(['error' => 'endDate must be a valid date'], 400);
        }

        if ($startDate > $endDate) {
            return response()->json(['error' => 'startDate must be before or equal to endDate'], 400);
        }

        if (!$accountId && !$accountCode) {
            return response()->json(['error' => 'accountId or accountCode is required'], 400);
        }

        $accountQuery = ChartOfAccount::query()->whereNull('deleted_at');
        if ($accountId) {
            $accountQuery->where('id', $accountId);
        } else {
            $accountQuery->where('code', $accountCode);
        }

        $account = $accountQuery->with('currency:id,code')->first(['id', 'code', 'name', 'currency_id']);
        if (!$account) {
            return response()->json(['error' => 'Հաշիվը չի գտնվել'], 404);
        }

        $accountId = $account->id;

        $foreignCurrencyId = ($account->currency_id && (int) $account->currency_id !== self::AMD_ID)
            ? (int) $account->currency_id
            : null;
        $currencyCode = $foreignCurrencyId ? ($account->currency?->code ?? '') : 'AMD';

        // Amount of one journal row in the account's own currency.
        $amountOf = function ($tx) use ($foreignCurrencyId): float {
            if ($foreignCurrencyId === null) {
                return (float) $tx->amount_amd;
            }

            return (int) $tx->currency_id === $foreignCurrencyId ? (float) $tx->amount_currency : 0.0;
        };

        $sumExpression = $foreignCurrencyId === null
            ? 'COALESCE(SUM(amount_amd), 0)'
            : 'COALESCE(SUM(CASE WHEN currency_id = ' . $foreignCurrencyId . ' THEN amount_currency ELSE 0 END), 0)';

        $openingDebitRaw  = (float) DocumentJournal::query()
            ->whereNull('deleted_at')
            ->where('debit_account_id', $accountId)
            ->whereDate('date', '<', $startDate)
            ->selectRaw($sumExpression . ' AS total')
            ->value('total');

        $openingCreditRaw = (float) DocumentJournal::query()
            ->whereNull('deleted_at')
            ->where('credit_account_id', $accountId)
            ->whereDate('date', '<', $startDate)
            ->selectRaw($sumExpression . ' AS total')
            ->value('total');

        $opening = $this->splitNetBalance($openingDebitRaw - $openingCreditRaw);

        $transactions = DocumentJournal::query()
            ->whereNull('deleted_at')
            ->where(function ($q) use ($accountId) {
                $q->where('debit_account_id', $accountId)
                    ->orWhere('credit_account_id', $accountId);
            })
            ->whereDate('date', '>=', $startDate)
            ->whereDate('date', '<=', $endDate)
            ->with([
                'debitAccount:id,code',
                'creditAccount:id,code',
                'contract:id,num',
            ])
            ->orderBy('date')
            ->orderBy('id')
            ->get([
                'id',
                'date',
                'document_number',
                'comment',
                'amount_amd',
                'currency_id',
                'amount_currency',
                'debit_account_id',
                'credit_account_id',
                'contract_id',
            ]);

        $rows = [];
        $periodDebit  = 0.0;
        $periodCredit = 0.0;

        foreach ($transactions as $tx) {
            $isDebitSide = (int) $tx->debit_account_id === (int) $accountId;
            $amount      = $amountOf($tx);
            $debitAmount  = $isDebitSide ? $amount : null;
            $creditAmount = $isDebitSide ? null : $amount;

            if ($isDebitSide) {
                $periodDebit += $amount;
            } else {
                $periodCredit += $amount;
            }

            $rows[] = [
                'date'                 => $tx->date?->format('Y-m-d'),
                'debit_account_code'   => $tx->debitAccount?->code,
                'credit_account_code'  => $tx->creditAccount?->code,
                // In the account's own currency (see currency_code).
                'debit_amount'         => $debitAmount,
                'credit_amount'        => $creditAmount,
                'document_number'      => $tx->document_number,
                'contract_number'      => $tx->contract?->num,
                'comment'              => $tx->comment,
            ];
        }

        $closingNet = ($opening['debit'] - $opening['credit']) + ($periodDebit - $periodCredit);
        $closing    = $this->splitNetBalance($closingNet);

        return response()->json([
            'account' => [
                'id'   => $account->id,
                'code' => (string) $account->code,
                'name' => (string) $account->name,
                'currency_id'   => $foreignCurrencyId ?? self::AMD_ID,
                'currency_code' => $currencyCode,
            ],
            'currency_code' => $currencyCode,
            'startDate' => $startDate,
            'endDate'   => $endDate,
            'openingBalance' => [
                'debit'  => $opening['debit'],
                'credit' => $opening['credit'],
            ],
            'rows' => $rows,
            'turnover' => [
                'debit'  => round($periodDebit, 2),
                'credit' => round($periodCredit, 2),
            ],
            'closingBalance' => [
                'debit'  => $closing['debit'],
                'credit' => $closing['credit'],
            ],
        ]);
    }

    /**
     * @return array{debit: float|null, credit: float|null}
     */
    private function splitNetBalance(float $net): array
    {
        if ($net > 0) {
            return ['debit' => round($net, 2), 'credit' => null];
        }
        if ($net < 0) {
            return ['debit' => null, 'credit' => round(abs($net), 2)];
        }

        // Zero net balance: show 0 on debit side (matches Excel template).
        return ['debit' => 0.0, 'credit' => null];
    }
}
