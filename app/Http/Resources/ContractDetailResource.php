<?php

namespace App\Http\Resources;

use App\Models\HistoryType;
use Carbon\Carbon;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ContractDetailResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  Request  $request
     * @return array
     */
    public function toArray($request): array
    {
        $maturityDate = $this->payments_to_date_max
            ? Carbon::parse($this->payments_to_date_max)->format('d-m-Y')
            : null;
        $interestStartDate = $this->payments_to_date_min
            ? Carbon::parse($this->payments_to_date_min)->format('d-m-Y')
            : null;

        // Re-provide payout history row -> its agreement (agreement -> deal -> history).
        $agreementsByHistory = $this->relationLoaded('agreements')
            ? $this->agreements->filter(fn ($a) => $a->deal?->history_id)->keyBy(fn ($a) => $a->deal->history_id)
            : collect();

        // C8: the payment's deal per history row, for its third-party payer.
        $dealsByHistory = $this->deals->filter(fn ($d) => $d->history_id)->keyBy('history_id');

        // C7: due dates whose installment money is still an unpaid prepayment (the bucket
        // is keyed by the row's due date, see PrepaymentService::createSingle()).
        $pendingPrepaymentDueDates = $this->prepayments
            ->where('status', 'unpaid')
            ->filter(fn ($p) => $p->due_date)
            ->mapWithKeys(fn ($p) => [Carbon::parse($p->due_date)->toDateString() => true])
            ->all();

        return [
            'contract' => [
                'id'               => $this->id,
                'num'              => $this->num,
                'loan_type'        => $this->payment_type,
                'estimated_amount' => $this->estimated_amount,
                'provided_amount'  => $this->provided_amount,
                'contract_amount'  => $this->contract_amount,
                'interest_rate'    => $this->interest_rate,
                'interest_annual_rate' => $this->interest_rate * 365,
                'effective_annual_rate' => $this->effective_annual_rate,
                'fee_annual_rate'  => $this->fee_annual_rate,
                'penalty'          => $this->penalty,
                'lump_rate'        => $this->lump_rate,
                'description'      => $this->description,
                'status'           => $this->status,
                'provided_at'      => $this->provided_at,
                'is_awaiting_disbursement' => $this->is_awaiting_disbursement,
                'days_since_created' => $this->days_since_created,
                'cancelled_at'     => $this->cancelled_at?->format('d-m-Y H:i'),
                'cancelled_by'     => $this->cancelled_by,
                'cancel_reason_code' => $this->cancel_reason_code,
                'cancel_reason'    => $this->cancel_reason,
                'effective_rate'    => $this->effective_daily_rate,
                'kasko_amount'     => $this->kasko_amount,
                'effective_rate_kasko' => $this->effective_rate_kasko,
                'effective_annual_rate_kasko' => $this->effective_rate_annual_kasko,
                'date' => Carbon::parse($this->date)->format('d-m-Y'),
                'interest_end'=> $maturityDate,
                'interest_start'    => $interestStartDate,
                'unearned_interest' => $this->unearned_interest, //չվաստակած
                'written_off_amount' => $this->written_off_amount,//դուրս գրված
                'written_off_interest' => $this->written_off_interest,
                'overdue_amount' => $this->overdue_amount, //ժամկետնանց գումար
                'overdue_interest' => $this->overdue_interest, //Ժամկետանց տոկոս
                'overdue_amount_interest' => $this->overdue_amount_interest, //Ժամկետանց գումարի տոկոս
                'calculatedEffectiveInterest' => $this->calculatedEffectiveInterest,
                'calculatedInterest' => $this->calculatedInterest,
                'risk_weight' => $this->risk_weight,
                'reserve' => $this->reserve,
                'days_provided' => $this->days_provided,
                'remaining_repayment_days' => $this->remaining_repayment_days,
                'deadline' => Carbon::parse($this->deadline)->format('d-m-Y'),
                'closed_at' => $this->closed_at ? Carbon::parse($this->closed_at)->format('d-m-Y') : null,
                'daily_interest_sum' => $this->daily_interest_sum,
                'daily_effective_sum' => $this->daily_effective_sum,
                'interest_amount' => $this->interest_amount,

            ],
            'client' => [
                'id'                => $this->client->id,
                'name'              => $this->client->name,
                'surname'           => $this->client->surname,
                'middle_name'       => $this->client->middle_name,
                'country'           => $this->client->country ?? $this->client->actual_country,
                'city'              => $this->client->city ?? $this->client->actual_community,
                'street'            => $this->client->street ?? $this->client->actual_street_building,
                'building'          => $this->client->building,
                'phone'             => $this->client->phone,
                'additional_phone'  => $this->client->additional_phone,
                'email'             => $this->client->email,
                'email_verified'    => $this->client->email_verified_at !== null,
                'date_of_birth'     => Carbon::parse($this->client->date_of_birth)->format('d-m-Y'),
                'passport_series'   => $this->client->passport_series,
                'passport_validity' => Carbon::parse($this->client->passport_validity)->format('d-m-Y'),
                'passport_issued'   => $this->client->passport_issued,
                'is_linked_to_company' => (bool)$this->client->is_linked_to_company,
                'is_company_employee' => (bool)$this->client->is_company_employee,
                'classification' => $this->client->classification?->title,
                'reserve_percent' => $this->client->classification?->reserve_percent,
                'risk_weight_percent' => $this->client->classification?->risk_weight,
                'bank_client_id' => $this->client->bank_client_id,
                'social_card_number' => $this->client->social_card_number,
                'tax_number' => $this->client->tax_number,
                'residency_status' => $this->client->residency_status,
                'type' => $this->client->type,
                'gender' => $this->client->gender,
                'document_type' => $this->client->document_type,
            ],
            'guarantors' => $this->guarantors->map(fn ($guarantor) => $this->personSummary($guarantor))->values(),
            'seller' => $this->personSummary($this->seller),
            'pledgee' => $this->personSummary($this->pledgee),

            'payments' => $this->payments->map(function ($payment) use ($pendingPrepaymentDueDates) {
                $entries        = $payment->relationLoaded('entries') ? $payment->entries : $payment->entries()->get();
                $paidTotal      = (float) $entries->sum('amount');
                $paidInterest   = (float) $entries->sum('interest_amount');
                $paidPrincipal  = (float) $entries->sum('principal_amount');
                $interestRemaining =  max(0, (float) $payment->interest_payment - $paidInterest);
                $principalRemaining =  max(0, (float) $payment->principal_payment - $paidPrincipal);
                $amountRemaining = max(0, (float) $payment->amount - $paidTotal);
                if ($entries->isEmpty() && $payment->status === 'completed') {
                    $paidInterest  = max(0, (float) $payment->original_interest_payment - (float) $payment->interest_payment);
                    $paidPrincipal = max(0, (float) $payment->original_principal_payment - (float) $payment->principal_payment);
                    $paidTotal     = $paidInterest + $paidPrincipal;
                    $interestRemaining = $payment->interest_payment;
                    $principalRemaining = $payment->principal_payment;
                    $amountRemaining = $payment->amount;
                }

                return [
                    'id'      => $payment->id,
                    'amount'  => $payment->amount,
                    'original_amount' => $payment->original_amount,
                    'paid'    => $paidTotal,
                    'date'    => Carbon::parse($payment->date)->format('d-m-Y'),
                    'to_date'    => Carbon::parse($payment->to_date)->format('d-m-Y'),
                    'principal_payment'          => $payment->principal_payment,
                    'original_principal_payment' => $payment->original_principal_payment,
                    'interest_payment'           => $payment->interest_payment,
                    'original_interest_payment'  => $payment->original_interest_payment,
                    // A2: the row's service fee and kasko.
                    'service_fee_payment'        => (float) ($payment->service_fee_payment ?? 0),
                    'kasko_amount'               => (float) ($payment->kasko_amount ?? 0),
                    'interest_paid'              => $paidInterest,
                    'principal_paid'             => $paidPrincipal,
                    'interest_remaining'         => $interestRemaining,
                    'principal_remaining'        => $principalRemaining,
                    'amount_remaining'           => $amountRemaining,
                    'remaining' => $payment->remaining,
                    'status'  => $payment->status,
                    // C7: paid before its due date, the money still waits as an unpaid
                    // prepayment (39920) until that date: show it as prepaid, not paid.
                    'prepaid_pending' => $payment->type === 'regular'
                        && isset($pendingPrepaymentDueDates[Carbon::parse($payment->to_date ?? $payment->date)->toDateString()]),
                    'type'    => $payment->type,
                    'mother'  => $payment->mother,
                    'discount_amount' => $payment->discount_amount ?? 0
                ];
            }),
            'deals' => $this->deals->map(function ($deal) {
                return [
                    'id'               => $deal->id,
                    'type'             => $deal->type,
                    'amount'           => $deal->amount,
                    'principal_amount'      => $deal->principal_amount ?? 0,
                    'prepayment_principal'  => $deal->prepayment_principal ?? 0,
                    'prepayment_interest'   => $deal->prepayment_interest ?? 0,
                    'interest_amount'  => $deal->interest_amount ?? 0,
                    'penalty'          => $deal->penalty ?? 0,
                    'discount'         => $deal->discount ?? 0,
                    'delay_days'       => $deal->delay_days ?? 0,
                    'cash'             => $deal->cash,
                    'date'             => $deal->date ? Carbon::parse($deal->date)->format('d-m-Y') : null,
                    'payer'            => $this->payerSummary($deal), // C8
                ];
            }),
            'prepayments' => $this->prepayments->map(function ($prepayment) {
                return [
                    'id'               => $prepayment->id,
                    'amount'           => $prepayment->amount,
                    'principal_amount' => $prepayment->principal_amount ?? 0,
                    'interest_amount'  => $prepayment->interest_amount ?? 0,
                    'partial_amount'   => $prepayment->partial_amount ?? 0,
                    'status'           => $prepayment->status,
                    'due_date'         => $prepayment->due_date ? Carbon::parse($prepayment->due_date)->format('d-m-Y') : null,
                    'paid_at'          => $prepayment->paid_at ? Carbon::parse($prepayment->paid_at)->format('d-m-Y') : null,
                ];
            }),
            'history' => $this->history->map(function ($history) use ($agreementsByHistory, $dealsByHistory) {
                $agreement = $agreementsByHistory->get($history->id);

                return [
                    'agreement' => $agreement ? ['id' => $agreement->id, 'num' => $agreement->num] : null,
                    'payer'     => $this->payerSummary($dealsByHistory->get($history->id)), // C8
                    'id'   => $history->id,
                    'type' => $history->type->title,
                    'date' => Carbon::parse($history->date)->format('d-m-Y'),
                    'interest_amount' => $history->interest_amount ?? 0,
                    'penalty_amount' => $history->penalty ?? 0,
                    'discount' => $history->discount ?? 0,
                    'delay_days' => $history->delay_days ?? 0,
                    'total' => $history->amount,
                    'order' => [
                        'id' => $history->order->id ?? null,
                        'amount' => $history->order->amount ?? null,
                    ]

                ];
            }),
            'files' => $this->files->map(function ($file) {
                return [
                    'id'            => $file->id,
                    'name'          => $file->name,
                    'type'          => $file->type,
                    'original_name' => $file->original_name,
                    'file_type'     => $file->file_type,
                    'url'           => asset('storage/client/files/' . $file->name),
                ];
            }),
            'items' => $this->items->map(function ($item) {
                if ($item->category->name === 'electronics') {
                    $re = $item->realEstate;
                    return [
                        'id'                         => $item->id,
                        'category'                   => $item->category->title,
                        'description'                => $item->description,
                        'rated'                      => $item->provided_amount,
                        'certificate_number'         => $re?->certificate_number,
                        'certificate_password'       => $re?->certificate_password,
                        'cadastral_code'             => $re?->cadastral_code,
                        'area_sqm'                   => $re?->area_sqm,
                        'appraiser_company'          => $re?->appraiser_company,
                        'appraisal_report_number'    => $re?->appraisal_report_number,
                        'appraisal_date'             => $re?->appraisal_date?->format('d-m-Y'),
                        'appraised_value'            => $re?->appraised_value,
                        'unified_reference_number'   => $re?->unified_reference_number,
                        'unified_reference_password' => $re?->unified_reference_password,
                        'is_joint'                   => $re?->is_joint ?? false,
                    ];
                } elseif ($item->category->name === 'gold') {
                    return [
                        'id'          => $item->id,
                        'category'    => $item->category->title,
                        'subcategory' => $item->subcategory,
                        'weight'      => $item->weight,
                        'clear_weight'=> $item->clear_weight,
                        'hallmark'    => $item->hallmark,
                        'description' => $item->description,
                        'rated'       => $item->provided_amount,
                    ];
                } elseif ($item->category->name === 'car') {
                    return [
                        'id'              => $item->id,
                        'category'        => $item->category->title,
                        'car_make'        => $item->car_make,
                        'model'           => $item->model,
                        'manufacture'     => $item->manufacture,
                        'power'           => $item->power,
                        'license_plate'   => $item->license_plate,
                        'color'           => $item->color,
                        'registration'    => $item->registration,
                        'identification'  => $item->identification,
                        'ownership'       => $item->ownership,
                        'issued_by'       => $item->issued_by,
                        'date_of_issuance'=> $item->date_of_issuance,
                        'description'     => $item->description,
                        'rated'           => $item->provided_amount,
                    ];
                } else {
                    return [
                        'id'          => $item->id,
                        'category'    => $item->category->title,
                        'subcategory' => $item->subcategory,
                        'model'       => $item->model,
                        'description' => $item->description,
                    ];
                }
            }),
            'agreements' => $this->whenLoaded('agreements', fn () => $this->agreements->map(fn ($agreement) => [
                'id'              => $agreement->id,
                'num'             => $agreement->num,
                'date'            => $agreement->date->format('d-m-Y'),
                'amount'          => $agreement->amount,
                'lump_amount'     => $agreement->lump_amount,
                'principal_after' => $agreement->principal_after,
                'deadline'        => $agreement->deadline->format('d-m-Y'),
            ])),
            'current_payment_amount' => $this->current_payment_amount,
            'penalty_amount' => $this->penalty_amount,
            'future_interest_discount' => $this->future_interest_discount ?? 0,
//            'mother_amount_to_pay' => $this->mother_amount_to_pay,
//            'prepayment_credit' => $this->prepayment_credit,
            'prepayment_balance' => $this->prepayment_balance,
            'prepayments_total_interest' => $this->prepayments->where('status', 'unpaid')->sum('interest_amount'),
            'prepayments_total_principal' => $this->prepayments->where('status', 'unpaid')->sum(function ($prepayment) {
                return $prepayment->principal_amount + $prepayment->partial_amount;
            }),
        ];
    }

    /**
     * C8: who paid, when a third party paid for the client (deals.payer_client_id);
     * null when the client paid.
     */
    private function payerSummary($deal): ?array
    {
        $payer = $deal?->payer_client_id ? $deal->payerClient : null;
        if (!$payer) {
            return null;
        }

        return [
            'id'      => $payer->id,
            'name'    => $payer->name,
            'surname' => $payer->surname,
            'phone'   => $payer->phone,
        ];
    }

    /**
     * A person linked to the contract (guarantor, seller, pledgor): the same
     * fields for every role so the contract page can list them in one table.
     */
    private function personSummary($person): ?array
    {
        if (!$person) {
            return null;
        }

        $address = collect([
            $person->country ?? $person->actual_country,
            $person->city ?? $person->actual_community,
            $person->street ?? $person->actual_street_building,
            $person->building,
        ])->filter(fn ($part) => $part !== null && $part !== '')->implode(', ');

        return [
            'id'                 => $person->id,
            'type'               => $person->type,
            'name'               => $person->name,
            'surname'            => $person->surname,
            'middle_name'        => $person->middle_name,
            'company_name'       => $person->company_name,
            'display_name'       => $person->display_name,
            'phone'              => $person->phone,
            'additional_phone'   => $person->additional_phone,
            'passport_series'    => $person->passport_series,
            'social_card_number' => $person->social_card_number,
            'tax_number'         => $person->tax_number,
            'address'            => $address !== '' ? $address : null,
        ];
    }
}
