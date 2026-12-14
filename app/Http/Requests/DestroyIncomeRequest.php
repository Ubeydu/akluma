<?php

namespace App\Http\Requests;

use App\Helpers\CurrencyHelper;
use App\Services\IncomePercentageService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DestroyIncomeRequest extends FormRequest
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
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'currency' => ['required', 'string', 'size:3', Rule::in(CurrencyHelper::codes())],
            'period' => ['required', Rule::in(IncomePercentageService::PERIODS)],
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
        ];
    }
}
