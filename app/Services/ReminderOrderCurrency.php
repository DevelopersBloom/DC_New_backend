<?php

namespace App\Services;

use App\Models\ChartOfAccount;

/**
 * Works out the currencies of a memorial order (Հիշարար օրդեր) from its accounts.
 *
 * A chart-of-accounts row with currency_id NULL is an AMD account. An order may move
 * money between an AMD account and one foreign-currency account, or between two accounts
 * in the same foreign currency; the foreign amount is recorded in that currency
 * (reminder_orders.amount_currency). Orders between accounts in two different foreign
 * currencies are not supported yet.
 */
class ReminderOrderCurrency
{
    public const AMD_ID = 1;

    public const MIXED_FOREIGN_MESSAGE = 'Տարբեր արտարժույթներով հաշիվների միջև օրդերը դեռ չի աջակցվում';
    public const FOREIGN_AMOUNT_REQUIRED_MESSAGE = 'Արտարժութային հաշվի դեպքում արտարժույթով գումարը պարտադիր է և պետք է լինի 0-ից մեծ։';
    public const FOREIGN_AMOUNT_NOT_ALLOWED_MESSAGE = 'Արտարժույթով գումարը թույլատրվում է միայն արտարժութային հաշիվ ընտրելու դեպքում։';

    /**
     * @return array{debit_currency_id:int, credit_currency_id:int, foreign_currency_id:?int, mixed_foreign:bool}
     *         foreign_currency_id is null for AMD-only orders (and when the sides are in two
     *         different foreign currencies); with both sides in the same foreign currency it is that currency.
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
        $mixedForeign  = $debitForeign && $creditForeign && $debit !== $credit;

        return [
            'debit_currency_id'   => $debit,
            'credit_currency_id'  => $credit,
            'foreign_currency_id' => $mixedForeign ? null : ($debitForeign ? $debit : ($creditForeign ? $credit : null)),
            'mixed_foreign'       => $mixedForeign,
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

        if ($resolved['mixed_foreign']) {
            return ['debit_account_id' => self::MIXED_FOREIGN_MESSAGE];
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
