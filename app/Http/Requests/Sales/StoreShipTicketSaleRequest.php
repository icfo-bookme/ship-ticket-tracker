<?php

namespace App\Http\Requests\Sales;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreShipTicketSaleRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->filled('refund_id') && is_array($this->input('payment_methods'))) {
            $payments = array_filter($this->input('payment_methods'), fn (mixed $payment): bool => ! is_array($payment)
                || ! empty($payment['method']) || (float) ($payment['amount'] ?? 0) !== 0.0);
            $this->merge(['payment_methods' => $payments === [] ? null : array_values($payments)]);
        }
    }

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, string>
     */
    public function rules(): array
    {
        return [
            'customer_name' => 'required|string|max:100',
            'customer_mobile' => 'required|string|min:11|max:20',
            'whatsapp' => 'required_without:whatsapp_username|nullable|string|min:11|max:20',
            'whatsapp_username' => 'required_without:whatsapp|nullable|string|max:100',
            'nid' => 'nullable|string|max:50',
            'email' => 'nullable|string|max:100',
            'sales_source_id' => [
                'required',
                Rule::exists('sales_sources', 'id')->where('is_active', 1),
            ],
            'ship_id' => 'required|exists:ships,id',
            'collect_from_office' => 'required|boolean',
            'collect_from_coxsbazar' => ['sometimes', 'boolean', Rule::when($this->boolean('collect_from_office'), 'declined')],
            'delivery_by_sundarban' => ['sometimes', 'boolean', Rule::when($this->boolean('collect_from_office') || $this->boolean('collect_from_coxsbazar'), 'declined')],
            'address' => [Rule::requiredIf(! $this->boolean('collect_from_office') && ! $this->boolean('collect_from_coxsbazar')), 'nullable', 'string'],
            'journey_date' => 'nullable|date|after_or_equal:today',
            'date_of_birth' => 'nullable|date|before_or_equal:'.now()->subYears(18)->toDateString(),
            'return_date' => 'nullable|date|after_or_equal:journey_date',
            'company_id' => 'nullable',
            'issued_date' => 'required|date',
            'sold_by' => 'required|string|max:100',
            'remark1' => 'nullable|string',
            'remark2' => 'nullable|string',
            'other_fee' => 'nullable|numeric',
            'discount_amount' => 'nullable|numeric|min:0',
            'total_payable' => 'nullable|numeric|min:0',
            'refund_id' => 'nullable|integer|exists:refunds,id|required_with:refund_adjustment_amount',
            'refund_adjustment_amount' => 'nullable|numeric|min:0.01|required_with:refund_id',
            'payment_methods' => 'nullable|required_without:refund_id|array|min:1',
            'payment_methods.*.method' => 'required_with:payment_methods|string|max:100|not_in:Refund Adjusted',
            'payment_methods.*.refund_id' => 'prohibited',
            'payment_methods.*.amount' => 'required_with:payment_methods|numeric|min:0.01',
            'payment_methods.*.is_bftn' => 'nullable|boolean',
            'payment_methods.*.bftn_issue_datetime' => 'nullable|date',
            'bftn_issue_datetime' => 'nullable|date',
            'payment_methods.*.transaction_id' => 'nullable|string|max:255',
            'payment_methods.*.proof_file' => 'nullable|file|mimes:jpg,jpeg,png,webp,pdf|max:5120',
            'ticket_categories' => 'nullable|array',
            'ticket_categories.departure' => 'nullable|array',
            'ticket_categories.return' => 'nullable|array',
            'ticket_categories.*.*.package_id' => 'required|integer|exists:ship_packages,id',
            'ticket_categories.*.*.quantity' => 'required|integer|min:0',
            'co_passengers' => 'nullable|array',
            'co_passengers.*.name' => 'required|string|max:255',
            'co_passengers.*.nid' => 'nullable|string',
            'co_passengers.*.co_passernger_number' => 'nullable|string',
            'co_passengers.*.date_of_birth' => 'nullable|date|before_or_equal:'.now()->subYears(18)->toDateString(),
        ];
    }

    public function messages(): array
    {
        return [
            'collect_from_coxsbazar.declined' => 'Select only one collection office.',
            'delivery_by_sundarban.declined' => 'Sundarban delivery cannot be combined with office collection.',
            'delivery_by_sundarban.boolean' => 'Choose a valid Sundarban delivery option.',
            'collect_from_coxsbazar.boolean' => 'Choose a valid Cox’s Bazar office collection option.',
            'address.required' => 'Enter a delivery address or select a collection office.',
            'refund_adjustment_amount.required_with' => 'Enter the refund adjustment amount.',
            'payment_methods.*.method.not_in' => 'Use the refund selector to create a Refund Adjusted payment.',
            'whatsapp.required_without' => 'Please provide either a WhatsApp number or a WhatsApp username.',
            'whatsapp_username.required_without' => 'Please provide either a WhatsApp number or a WhatsApp username.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $ticketCount = collect($this->input('ticket_categories', []))
                ->flatMap(fn (mixed $categories): array => is_array($categories) ? $categories : [])
                ->sum(fn (mixed $category): int => is_array($category) ? (int) ($category['quantity'] ?? 0) : 0);

            if ($ticketCount < 1) {
                $validator->errors()->add('ticket_categories', 'Select at least one ticket.');
            }
        });
    }
}
