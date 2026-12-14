<?php

namespace App\Http\Requests;

use App\Helpers\CurrencyHelper;
use App\Services\IncomePercentageService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreIncomeRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     * Authorization is handled by the auth middleware on the route.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Coerce the cents box to an integer only when it was sent. A zero-decimal currency
     * must arrive without it, and an unconditional cast would turn "absent" into 0 and
     * trip the prohibited rule.
     */
    protected function prepareForValidation(): void
    {
        if ($this->filled('amount_cents')) {
            $this->merge(['amount_cents' => (int) $this->input('amount_cents')]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * Currency is limited to the configured list because the create flow offers no other,
     * and period excludes days because no daily income exists by design.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $hasDecimals = fn () => CurrencyHelper::hasDecimalPlaces($this->input('currency'));

        return [
            'currency' => ['required', 'string', 'size:3', Rule::in(CurrencyHelper::codes())],
            'period' => ['required', Rule::in(IncomePercentageService::PERIODS)],
            'amount_whole' => ['required', 'integer', 'min:1', 'max:9999999999'],
            'amount_cents' => [
                Rule::requiredIf($hasDecimals),
                Rule::prohibitedIf(fn () => ! $hasDecimals()),
                'integer',
                'min:0',
                'max:99',
            ],
        ];
    }

    /**
     * Get custom error messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'currency.required' => __('income_validation_choice'),
            'currency.string' => __('income_validation_choice'),
            'currency.size' => __('income_validation_choice'),
            'currency.in' => __('income_validation_choice'),
            'period.required' => __('income_validation_choice'),
            'period.in' => __('income_validation_choice'),
            'amount_whole.required' => __('income_validation_amount'),
            'amount_whole.integer' => __('income_validation_amount'),
            'amount_whole.min' => __('income_validation_amount'),
            'amount_whole.max' => __('income_validation_amount'),
            'amount_cents.required' => __('income_validation_cents'),
            'amount_cents.integer' => __('income_validation_cents'),
            'amount_cents.min' => __('income_validation_cents'),
            'amount_cents.max' => __('income_validation_cents'),
            'amount_cents.prohibited' => __('income_validation_cents_prohibited'),
        ];
    }
}
