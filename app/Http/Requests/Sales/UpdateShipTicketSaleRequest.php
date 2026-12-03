<?php

namespace App\Http\Requests\Sales;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateShipTicketSaleRequest extends FormRequest
{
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
            'customer_name' => 'required|string|max:255',
            'customer_mobile' => 'required|string|min:11|max:20',
            'whatsapp' => 'required_without:whatsapp_username|nullable|string|min:11|max:20',
            'whatsapp_username' => 'required_without:whatsapp|nullable|string|max:100',
            'email' => 'nullable|email|max:255',
            'nid' => 'nullable|string|max:255',
            'date_of_birth' => 'nullable|date|before_or_equal:'.now()->subYears(18)->toDateString(),
            'collect_from_office' => 'required|boolean',
            'collect_from_coxsbazar' => ['sometimes', 'boolean', Rule::when($this->boolean('collect_from_office'), 'declined')],
            'delivery_by_sundarban' => ['sometimes', 'boolean', Rule::when($this->boolean('collect_from_office') || $this->boolean('collect_from_coxsbazar'), 'declined')],
            'address' => [Rule::requiredIf(! $this->boolean('collect_from_office') && ! $this->boolean('collect_from_coxsbazar')), 'nullable', 'string'],
            'ship_id' => 'required|exists:ships,id',
            'company_id' => 'required|exists:company,id',
            'journey_date' => 'nullable|date',
            'return_date' => 'nullable|date|after_or_equal:journey_date',
            'other_fee' => 'nullable|numeric|min:0',
            'discount_amount' => 'nullable|numeric|min:0',
            'total_payable' => 'nullable|numeric|min:0',
            'sales_source' => 'nullable|string|max:255',
            'sold_by' => 'nullable|string|max:255',
            'issued_date' => 'nullable|date',
            'status' => 'required',
            'shipment_id' => 'nullable|string|max:255',
            'remark1' => 'nullable|string',
            'remark2' => 'nullable|string',
            'departure_quantity' => 'nullable|array',
            'return_quantity' => 'nullable|array',
            'departure_quantity.*' => 'nullable|integer|min:0',
            'return_quantity.*' => 'nullable|integer|min:0',
            'payments' => 'nullable|array',
            'refund_id' => 'nullable|integer|exists:refunds,id|required_with:refund_adjustment_amount',
            'refund_adjustment_amount' => 'nullable|numeric|min:0.01|required_with:refund_id',
            'payments.*.payment_method' => 'required|string',
            'payments.*.payment_id' => 'nullable|integer',
            'payments.*.is_bftn' => 'nullable|boolean',
            'payments.*.settlement_status' => 'nullable|in:pending,received',
            'payments.*.bftn_issue_datetime' => 'nullable|date',
            'payments.*.received_amount' => 'required|numeric|min:0',
            'payments.*.paid_date' => 'nullable|date',
            'payments.*.transaction_id' => 'nullable|string|max:255',
            'payments.*.payment_datetime' => 'nullable',
            'payments.*.payment_proof' => 'nullable|string',
            'payments.*.proof_file' => 'nullable|file|mimes:jpg,jpeg,png,webp,pdf|max:5120',
            'payments.*.remark' => 'nullable|string',
            'co_passengers' => 'nullable|array',
            'co_passengers.*.name' => 'nullable|string|max:255',
            'co_passengers.*.nid' => 'nullable|string|max:255',
            'co_passengers.*.co_passernger_number' => 'nullable|string|max:20',
            'co_passengers.*.date_of_birth' => 'nullable|date|before_or_equal:'.now()->subYears(18)->toDateString(),
            'additional_pdf' => 'nullable|array',
            'additional_pdf.*' => 'nullable|string|max:255',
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
            'refund_id.required_with' => 'Select a refund to adjust.',
            'whatsapp.required_without' => 'Please provide either a WhatsApp number or a WhatsApp username.',
            'whatsapp_username.required_without' => 'Please provide either a WhatsApp number or a WhatsApp username.',
        ];
    }
}
