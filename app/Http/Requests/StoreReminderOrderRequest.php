<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesReminderOrderAccounts;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreReminderOrderRequest extends FormRequest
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
    public function rules(): array
    {
        return [
            'order_date'       => 'date',
            'amount'           => 'required|numeric|gt:0',
            'amount_currency'  => 'nullable|numeric|gt:0',
            'comment'          => 'nullable|string|max:1000',
            'debit_account_id' => 'nullable|exists:chart_of_accounts,id',
            'debit_partner_id' => 'nullable|exists:clients,id',
            'credit_account_id'=> 'nullable|exists:chart_of_accounts,id',
            'credit_partner_id'=> 'nullable|exists:clients,id',
            'is_draft'         => 'boolean',
        ];
    }
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $debit  = $this->input('debit_account_id') ? (int) $this->input('debit_account_id') : null;
            $credit = $this->input('credit_account_id') ? (int) $this->input('credit_account_id') : null;

            $this->requireBothAccountsUnlessOffBalance($validator, $debit, $credit);
            $this->validateReminderOrderCurrency($validator, $debit, $credit, $this->input('amount_currency'));
        });
    }

    public function messages(): array
    {
        return [
            'order_date.date'            => 'Օրդերի ամսաթիվը պետք է լինի ճիշտ ձևաչափով (ՏՏՏՏ-ԱԱ-ՕՕ)։',
            'amount.numeric'             => 'Գումարը պետք է լինի թիվ։',
            'amount.gt'                  => 'Գումարը պետք է լինի 0-ից մեծ։',
            'amount_currency.numeric'    => 'Արտարժույթով գումարը պետք է լինի թիվ։',
            'amount_currency.gt'         => 'Արտարժույթով գումարը պետք է լինի 0-ից մեծ։',
            'comment.string'             => 'Մեկնաբանությունը պետք է լինի տեքստ։',
            'comment.max'                => 'Մեկնաբանությունը չի կարող գերազանցել 1000 նիշ։',
            'debit_account_id.exists'    => 'Դեբետ հաշիվը սխալ է։',
            'debit_partner_id.exists'    => 'Դեբետ գործընկերը սխալ է։',
            'credit_account_id.exists'   => 'Կրեդիտ հաշիվը սխալ է։',
            'credit_partner_id.exists'   => 'Կրեդիտ գործընկերը սխալ է։',
            'is_draft.boolean'           => 'Սևագրի դաշտը պետք է լինի true կամ false։',
        ];
    }
}
