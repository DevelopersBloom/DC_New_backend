<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ItemRequest extends FormRequest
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
    public function rules(): array
    {
        return [
            'items' => 'required|array',
            'items.*.category_id' => 'required|exists:categories,id',
            'items.*.subcategory' => 'nullable|string|max:255',
            'items.*.description' => 'nullable|string|max:1000',
            'items.*.rated' => 'nullable|numeric',

            // Phone-specific rules
            'items.*.model' => 'nullable|string|max:255',
            'items.*.imei' => 'nullable|digits:15',
            'items.*.serialNumber' => 'nullable',

            // Gold-specific rules (required for gold items: see categoryRequiredRules())
            'items.*.weight' => 'nullable|numeric|min:0',
            'items.*.clear_weight' => 'nullable|numeric|min:0',
            'items.*.hallmark' => 'nullable|string|max:255',

            // Car-specific rules (required for car items: see categoryRequiredRules())
            'items.*.car_make' => 'nullable|string|max:255',
            'items.*.manufacture' => 'nullable|integer|min:1900|max:' . date('Y'),
            'items.*.power' => 'nullable|string',
            'items.*.license_plate' => 'nullable|string|max:20',
            'items.*.color' => 'nullable|string|max:50',
            'items.*.registration_certificate' => 'nullable|string|max:50',
            'items.*.identification_number' => 'nullable|string|max:50',
            'items.*.ownership_certificate' => 'nullable|string|max:50',
            'items.*.issued_by' => 'nullable|string|max:255',
            'items.*.date_of_issuance' => 'nullable|date',

            // Real Estate
            'items.*.certificate_number' => 'nullable|string|max:255',
            'items.*.certificate_password' => 'nullable|string|max:255',
            'items.*.cadastral_code' => 'nullable|string|max:255',
            'items.*.area_sqm' => 'nullable|numeric|min:0',
            'items.*.appraiser_company' => 'nullable|string|max:255',
            'items.*.appraisal_report_number' => 'nullable|string|max:255',
            'items.*.appraisal_date' => 'nullable|date',
            'items.*.appraised_value' => 'nullable|numeric|min:0',
            'items.*.unified_reference_number' => 'nullable|string|max:255',
            'items.*.unified_reference_password' => 'nullable|string|max:255',
            'items.*.is_joint' => 'nullable|boolean',
        ] + $this->categoryRequiredRules();
    }

    /** Fields an item of the category (categories.name) must have. car-purchase is left out on purpose. */
    public const REQUIRED_BY_CATEGORY = [
        'gold' => ['weight', 'clear_weight'],
        'car'  => [
            'car_make', 'manufacture', 'power', 'license_plate', 'color',
            'registration_certificate', 'identification_number', 'ownership_certificate',
            'issued_by', 'date_of_issuance',
        ],
    ];

    /**
     * A10: the request carries only items.*.category_id, so the old
     * required_if:items.*.category.name rules never fired. The category of each item
     * is looked up and its fields are required per item index.
     */
    private function categoryRequiredRules(): array
    {
        $items = $this->input('items');
        if (!is_array($items)) {
            return [];
        }

        $ids = collect($items)->pluck('category_id')->filter(fn ($id) => is_numeric($id))->unique();
        if ($ids->isEmpty()) {
            return [];
        }
        $names = \App\Models\Category::whereIn('id', $ids)->pluck('name', 'id');

        $rules = [];
        foreach ($items as $i => $item) {
            $name = is_array($item) ? ($names[$item['category_id'] ?? null] ?? null) : null;
            foreach (self::REQUIRED_BY_CATEGORY[$name] ?? [] as $field) {
                $rules["items.$i.$field"] = 'required';
            }
        }

        return $rules;
    }
}
