<?php

namespace App\Http\Requests\Sales;

use Illuminate\Foundation\Http\FormRequest;

class SearchSalesRequest extends FormRequest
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
        return [
            'mode' => ['required', 'in:id,phone'],
            'q' => ['required', 'string', 'max:40', $this->input('mode') === 'id'
                ? 'regex:/^#?[0-9]{1,18}$/' : 'regex:/^[0-9+().\s-]+$/'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('q'))) {
            $this->merge(['q' => trim($this->input('q'))]);
        }
    }

    public function messages(): array
    {
        return ['q.required' => 'Enter a Sale ID or phone number.', 'q.regex' => 'Enter a valid Sale ID or phone number.',
            'q.max' => 'Search must be at most 40 characters.', 'mode.in' => 'Choose Sale ID or Phone.'];
    }

    public function withValidator(\Illuminate\Validation\Validator $validator): void
    {
        $validator->after(function (\Illuminate\Validation\Validator $validator): void {
            if ($this->input('mode') === 'phone' && is_string($this->input('q'))
                && strlen(preg_replace('/\D/', '', $this->input('q'))) < 3) {
                $validator->errors()->add('q', 'Enter at least 3 phone digits.');
            }
        });
    }
}
