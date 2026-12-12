<?php

namespace App\Services\Schedule;

use Carbon\Carbon;

/**
 * Kasko (car insurance) is yearly (A4, owner: option a). The first year is paid at
 * disbursement (EffectiveRateService deducts it from the amount given); each following
 * year is billed with the installment due on or just before the anniversary of the
 * contract date, so the renewal is paid before the insurance lapses:
 *   - 12 months: no kasko row (the only year was paid up front);
 *   - 24 months: the row due on the first anniversary;  36 months: first and second.
 * The last row never carries it: the contract ends there, nothing is renewed.
 *
 * The row is chosen by its calendar (not working-day shifted) due date, so a due date
 * moved past a month end or over a holiday does not move or duplicate the kasko.
 */
class KaskoSchedule
{
    /**
     * @param array  $calendarDates row key => calendar due date (Y-m-d), in schedule order;
     *                              the last element is the contract's last row
     * @param string $contractDate  the contract (disbursement) date, anniversaries count from it
     * @param string|null $deadline the contract deadline (contracts.deadline): only anniversaries
     *                              strictly before it are renewed. C10-1: the last row can fall
     *                              after it (payment_day, a regenerated schedule), and counting
     *                              to that row billed a year that never starts. Without it the
     *                              last row's date is the end.
     * @return array row keys that carry a year of kasko
     */
    public static function anniversaryRows(array $calendarDates, string $contractDate, ?string $deadline = null): array
    {
        if (!$calendarDates) {
            return [];
        }

        $lastKey = array_key_last($calendarDates);
        $end     = Carbon::parse($deadline ?: $calendarDates[$lastKey])->startOfDay();
        $start   = Carbon::parse($contractDate)->startOfDay();
        $keys    = [];

        for ($year = 1; ; $year++) {
            $anniversary = $start->copy()->addYearsNoOverflow($year);
            if ($anniversary->gte($end)) {
                break; // renewal at or after the end: the contract is over by then
            }

            $chosen = null;
            foreach ($calendarDates as $key => $date) {
                if (Carbon::parse($date)->startOfDay()->lte($anniversary)) {
                    $chosen = $key;
                }
            }

            if ($chosen !== null && $chosen !== $lastKey) {
                $keys[] = $chosen;
            }
        }

        return array_values(array_unique($keys, SORT_REGULAR));
    }
}
