<?php

namespace App\Services;

use App\Models\ChartOfAccount;

/**
 * Works out the currencies of a memorial order (Հիշարար օրդեր) from its accounts.
 *
 * A chart-of-accounts row with currency_id NULL is an AMD account. An order may move
 * money between an AMD account and one foreign-currency account; the foreign side is
 * also recorded in its own currency (reminder_orders.amount_currency). Orders between
 * two foreign-currency accounts are not supported yet.
 */
class ReminderOrderCurrency
{
    public const AMD_ID = 1;

    public const BOTH_FOREIGN_MESSAGE = 'Երկու արտարժութային հաշիվների միջև օրդերը դեռ չի աջակցվում';
    public const FOREIGN_AMOUNT_REQUIRED_MESSAGE = 'Արտարժութային հաշվի դեպքում արտարժույթով գումարը պարտադիր է և պետք է լինի 0-ից մեծ։';
    public const FOREIGN_AMOUNT_NOT_ALLOWED_MESSAGE = 'Արտարժույթով գումարը թույլատրվում է միայն արտարժութային հաշիվ ընտրելու դեպքում։';

    /**
     * @return array{debit_currency_id:int, credit_currency_id:int, foreign_currency_id:?int, both_foreign:bool}
     *         foreign_currency_id is null for AMD-only orders (and when both sides are foreign).
     *         A missing account (off-balance orders) counts as AMD.
     */
    public static function resolve(?int $debitAccountId, ?int $creditAccountId): array
    {
        $currencies = ChartOfAccount::whereIn('id', array_filter([$debitAccountId, $creditAccountId]))
            ->pluck('currency_id', 'id');

        $debit  = $debitAccountId ? (int) ($currencies[$debitAccountId] ?? self::AMD_ID) : self::AMD_ID;
        $credit = $creditAccountId ? (int) ($currencies[$creditAccountId] ?? self::AMD_ID) : self::AMD_ID;

        $debitForeign  = $debit !== self::AMD_ID;
        $creditForeign = $credit !== self::AMD_ID;
        $bothForeign   = $debitForeign && $creditForeign;

        return [
            'debit_currency_id'   => $debit,
            'credit_currency_id'  => $credit,
            'foreign_currency_id' => $bothForeign ? null : ($debitForeign ? $debit : ($creditForeign ? $credit : null)),
            'both_foreign'        => $bothForeign,
        ];
    }

    /**
     * The order-level currency_id: the foreign currency, or AMD.
     */
    public static function orderCurrencyId(array $resolved): int
    {
        return $resolved['foreign_currency_id'] ?? self::AMD_ID;
    }

    /**
     * Validation errors for the given accounts and foreign amount, keyed by field.
     *
     * @return array<string,string>
     */
    public static function errors(?int $debitAccountId, ?int $creditAccountId, $amountCurrency): array
    {
        $resolved = self::resolve($debitAccountId, $creditAccountId);

        if ($resolved['both_foreign']) {
            return ['debit_account_id' => self::BOTH_FOREIGN_MESSAGE];
        }

        if ($resolved['foreign_currency_id']) {
            if (!is_numeric($amountCurrency) || (float) $amountCurrency <= 0) {
                return ['amount_currency' => self::FOREIGN_AMOUNT_REQUIRED_MESSAGE];
            }
        } elseif ($amountCurrency !== null && $amountCurrency !== '' && (float) $amountCurrency != 0.0) {
            return ['amount_currency' => self::FOREIGN_AMOUNT_NOT_ALLOWED_MESSAGE];
        }

        return [];
    }

    /**
     * The foreign amount to store: a positive number for foreign orders, null otherwise.
     */
    public static function foreignAmount(array $resolved, $amountCurrency): ?float
    {
        return $resolved['foreign_currency_id'] && $amountCurrency !== null && $amountCurrency !== ''
            ? (float) $amountCurrency
            : null;
    }
}
