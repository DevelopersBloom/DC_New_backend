<?php

namespace App\Http\Requests\Concerns;

use App\Models\ChartOfAccount;
use App\Services\ReminderOrderCurrency;
use Illuminate\Validation\Validator;

trait ValidatesReminderOrderAccounts
{
    /**
     * A foreign amount of 0 means "none": treat it as empty so AMD-only orders may send 0.
     */
    protected function prepareForValidation(): void
    {
        if ($this->has('amount_currency') && is_numeric($this->input('amount_currency'))
            && (float) $this->input('amount_currency') == 0.0) {
            $this->merge(['amount_currency' => null]);
        }
    }

    /**
     * A regular reminder order needs both a debit and a credit account.
     * Only off-balance orders (an account whose code starts with 8) may leave one side empty.
     */
    protected function requireBothAccountsUnlessOffBalance(Validator $validator, ?int $debitId, ?int $creditId): void
    {
        if ($validator->errors()->hasAny(['debit_account_id', 'credit_account_id'])) {
            return;
        }

        $codes = ChartOfAccount::whereIn('id', array_filter([$debitId, $creditId]))->pluck('code');
        if ($codes->contains(fn ($code) => str_starts_with((string) $code, '8'))) {
            return;
        }

        if (!$debitId) {
            $validator->errors()->add('debit_account_id', 'Հիշարար օրդերի համար դեբետ հաշիվը պարտադիր է։');
        }
        if (!$creditId) {
            $validator->errors()->add('credit_account_id', 'Հիշարար օրդերի համար կրեդիտ հաշիվը պարտադիր է։');
        }
    }

    /**
     * An order with a foreign-currency account (against AMD or the same foreign
     * currency) needs the foreign amount; an AMD-only order must not carry one;
     * two different foreign currencies are not supported yet.
     */
    protected function validateReminderOrderCurrency(Validator $validator, ?int $debitId, ?int $creditId, $amountCurrency): void
    {
        if ($validator->errors()->hasAny(['debit_account_id', 'credit_account_id', 'amount_currency'])) {
            return;
        }

        foreach (ReminderOrderCurrency::errors($debitId, $creditId, $amountCurrency) as $field => $message) {
            $validator->errors()->add($field, $message);
        }
    }
}
