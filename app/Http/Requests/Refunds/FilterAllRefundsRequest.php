<?php

namespace App\Http\Requests\Refunds;

use App\Enums\RefundStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FilterAllRefundsRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = [
            'status' => ['nullable', Rule::enum(RefundStatus::class)],
            'refund_type' => ['nullable', Rule::in(['all', 'bulk', 'full', 'partial', 'extra_payment'])],
            'ship_id' => ['nullable', 'integer', 'exists:ships,id'],
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'search.value' => ['nullable', 'string', 'max:255'],
            'start' => ['sometimes', 'integer', 'min:0'],
            'length' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
        foreach (['requested', 'portal', 'partner_received', 'refunded', 'departure', 'return'] as $prefix) {
            $rules[$prefix.'_from'] = ['nullable', 'date_format:Y-m-d'];
            $rules[$prefix.'_to'] = ['nullable', 'date_format:Y-m-d'];
            if ($this->filled($prefix.'_from')) {
                $rules[$prefix.'_to'][] = 'after_or_equal:'.$prefix.'_from';
            }
        }

        return $rules;
    }

    public function messages(): array
    {
        return ['status.enum' => 'Choose a valid refund status.', '*.date_format' => 'Enter a valid date.',
            '*.after_or_equal' => 'The end date must be on or after the start date.'];
    }
}
