<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ContractRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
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
            // A6: no negative or zero amounts or term, no negative rates.
            'estimated_amount' => 'required|numeric|gt:0',
            'provided_amount' => 'required|numeric|gt:0',
            // N8: the ceiling cannot be below what is disbursed at once.
            'contract_amount' => 'nullable|numeric|min:0|gte:provided_amount',
            'deadline' => 'required|integer|min:1',
            'contract_created_date' => 'nullable|date',
            'description' => 'nullable|string',
            // A7: contracts.interest_rate is decimal(12,10) (% per day), below 100.
            'interest_rate' => 'required|numeric|min:0|lt:100',
            'effective_rate' => 'nullable|numeric|min:0',
            'fee_annual_rate' => 'nullable|numeric|min:0',
            'penalty' => 'required|numeric|min:0',
            'lump_rate' => 'required|numeric|min:0',
            'payment_type' => 'required|string',
            'kasko_amount' => 'nullable|numeric|min:0',
            'guarantors' => 'nullable|array',
            'guarantors.*.id' => 'nullable|exists:clients,id',
            'seller_id' => 'nullable|exists:clients,id',
            'pledgee_id' => 'nullable|exists:clients,id',
            'category_id' => 'required|exists:categories,id',
            'currency_id' => 'nullable|exists:currencies,id',
            'contract_kind'      => 'nullable|integer',
            'loan_type'          => 'nullable|integer',
            'interest_rate_type' => 'nullable|integer',
            'security_type'      => 'nullable|integer',
            'loan_use_field' => 'nullable|string',
            'loan_use_purpose' => 'nullable|integer|between:0,14',
            'contract_modified_amount' => 'nullable|numeric',
            'provision_of_credit' => 'nullable|boolean',
            'payment_day'   => 'nullable|integer|min:1|max:28',
//            'files' => 'nullable|array',
//            'files.*.file' => 'required|file',
//            'files.*.file_type' => 'required|string',
        ];
    }
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $purpose = $this->input('loan_use_purpose');
            if ($purpose === null || $purpose === '' || $validator->errors()->has('loan_use_purpose')) {
                return;
            }

            $clientType = $this->input('type');
            if (!$clientType && $this->input('client_id')) {
                $clientType = \App\Models\Client::whereKey($this->input('client_id'))->value('type');
            }

            $error = \App\Support\LoanUsePurpose::violation(
                (int) $purpose,
                $clientType,
                $this->input('loan_use_field')
            );
            if ($error) {
                $validator->errors()->add('loan_use_purpose', $error);
            }
        });
    }

    public function messages()
    {
        return [
            'estimated_amount.required' => 'The estimated amount is required.',
            'estimated_amount.numeric' => 'The estimated amount must be a numeric value.',
            'estimated_amount.gt' => 'The estimated amount must be greater than 0.',
            'provided_amount.required' => 'The provided amount is required.',
            'provided_amount.numeric' => 'The provided amount must be a numeric value.',
            'provided_amount.gt' => 'The provided amount must be greater than 0.',
            'contract_amount.min' => 'The contract amount cannot be negative.',
            'contract_amount.gte' => 'The contract amount cannot be less than the provided amount.',
            'deadline.min' => 'The term must be at least 1 month.',
            'interest_rate.required' => 'The interest rate is required.',
            'interest_rate.numeric' => 'The interest rate must be a numeric value.',
            'interest_rate.min' => 'The interest rate cannot be negative.',
            'interest_rate.lt' => 'The interest rate is too high.',
            'effective_rate.min' => 'The effective rate cannot be negative.',
            'fee_annual_rate.min' => 'The service fee rate cannot be negative.',
            'penalty.min' => 'The penalty cannot be negative.',
            'lump_rate.min' => 'The lump rate cannot be negative.',
            'kasko_amount.min' => 'The kasko amount cannot be negative.',
            'effective_rate.required' => 'The interest rate is required.',
            'effective_rate.numeric' => 'The interest rate must be a numeric value.',
            'penalty.required' => 'The penalty amount is required.',
            'penalty.numeric' => 'The penalty must be a numeric value.',
            'deadline.required' => 'The deadline is required.',
            'deadline.integer' => 'The deadline must be an integer.',
            'lump_rate.numeric' => 'The lump rate must be a numeric value.',
            'description.string' => 'The description must be a string.',
            'pawnshop_id.required' => 'The pawnshop ID is required.',
            'pawnshop_id.exists' => 'The pawnshop ID must exist in the pawnshops table.',
//            'files.array' => 'The files must be an array.',
//            'file_type.required' => 'The file type  is required.',
        ];
    }
}
