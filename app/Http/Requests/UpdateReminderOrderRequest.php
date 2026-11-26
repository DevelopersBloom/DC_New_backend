<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesReminderOrderAccounts;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateReminderOrderRequest extends FormRequest
{
    use ValidatesReminderOrderAccounts;

    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules()
    {
        return [
            'order_date'       => 'sometimes|nullable|date',
            'amount'           => 'sometimes|required|numeric|gt:0',
            'amount_currency'  => 'sometimes|nullable|numeric|gt:0',
            'comment'          => 'sometimes|nullable|string|max:1000',
            'debit_account_id' => 'sometimes|nullable|exists:chart_of_accounts,id',
            'credit_account_id'=> 'sometimes|nullable|exists:chart_of_accounts,id',
            'debit_partner_id' => 'sometimes|nullable|exists:clients,id',
            'credit_partner_id'=> 'sometimes|nullable|exists:clients,id',
            'is_draft'         => 'sometimes|nullable|boolean',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $order = $this->route('reminder_order') ?? $this->route('reminderOrder');
            $debit  = $this->has('debit_account_id') ? $this->input('debit_account_id') : $order?->debit_account_id;
            $credit = $this->has('credit_account_id') ? $this->input('credit_account_id') : $order?->credit_account_id;

            $debit  = $debit ? (int) $debit : null;
            $credit = $credit ? (int) $credit : null;
            $amountCurrency = $this->has('amount_currency') ? $this->input('amount_currency') : $order?->amount_currency;

            $this->requireBothAccountsUnlessOffBalance($validator, $debit, $credit);
            $this->validateReminderOrderCurrency($validator, $debit, $credit, $amountCurrency);
        });
    }

    public function messages(): array
    {
        return [
            'order_date.date'          => 'Օրաթվի ձևաչափը պետք է լինի ՏՏՏՏ-ԱԱ-ՕՕ։',
            'amount.numeric'           => 'Գումարը պետք է լինի թիվ։',
            'amount.gt'                => 'Գումարը պետք է լինի 0-ից մեծ։',
            'amount_currency.numeric'  => 'Արտարժույթով գումարը պետք է լինի թիվ։',
            'amount_currency.gt'       => 'Արտարժույթով գումարը պետք է լինի 0-ից մեծ։',
            'comment.string'           => 'Մեկնաբանությունը պետք է լինի տեքստ։',
            'comment.max'              => 'Մեկնաբանությունը չի կարող անցնել 1000 նիշը։',
            'debit_account_id.exists'  => 'Դեբետ հաշիվը սխալ է։',
            'credit_account_id.exists' => 'Կրեդիտ հաշիվը սխալ է։',
            'debit_partner_id.exists'  => 'Դեբետ գործընկերը սխալ է։',
            'credit_partner_id.exists' => 'Կրեդիտ գործընկերը սխալ է։',
            'is_draft.boolean'         => 'Սևագրի դաշտը պետք է լինի true կամ false։',
        ];
    }
}
