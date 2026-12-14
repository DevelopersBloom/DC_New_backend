<?php

namespace App\Services;

use App\Models\Deal;
use App\Models\Pawnshop;
use Illuminate\Support\Facades\DB;

/**
 * Cash in the cashbox as the cash book (DealController::calculateDailyCashbox) counts
 * it: cash 'in' deals minus cash 'out' / 'expense' / 'cost_out' deals.
 *
 * deals.date is a string: the app writes Y-m-d, DealImport wrote d.m.Y. Both are read
 * here, so imported deals (and any opening balance among them) are counted.
 */
class CashboxBalanceService
{
    private const OUT_TYPES = [Deal::OUT_DEAL, Deal::EXPENSE_DEAL, Deal::COST_OUT_DEAL];

    private const DEAL_DATE = "COALESCE(STR_TO_DATE(`date`, '%d.%m.%Y'), DATE(`date`))";

    /** Cash balance at the end of $date (Y-m-d), or of all deals when $date is null. */
    public function cashBalance(int $pawnshopId, ?string $date = null): float
    {
        $row = Deal::query()
            ->where('pawnshop_id', $pawnshopId)
            ->where('cash', true)
            ->when($date, fn ($q) => $q->whereRaw(self::DEAL_DATE . ' <= ?', [$date]))
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN type = ? THEN amount ELSE 0 END), 0)
                 - COALESCE(SUM(CASE WHEN type IN (?, ?, ?) THEN amount ELSE 0 END), 0) AS balance",
                array_merge([Deal::IN_DEAL], self::OUT_TYPES)
            )
            ->first();

        return round((float) ($row->balance ?? 0), 2);
    }

    /**
     * Cash that can be paid out on $date without the cashbox going negative: the
     * balance on that date, and for a backdated payout also today's balance, so the
     * days after it cannot go below zero either. Locks the pawnshop row so two
     * cash payouts at once cannot both pass the check; call inside a transaction.
     */
    public function availableForPayout(int $pawnshopId, string $date): float
    {
        Pawnshop::whereKey($pawnshopId)->lockForUpdate()->first();

        return min($this->cashBalance($pawnshopId, $date), $this->cashBalance($pawnshopId));
    }
}
