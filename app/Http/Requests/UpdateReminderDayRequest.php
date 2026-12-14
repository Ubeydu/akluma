<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateReminderDayRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     * Authorization is handled in the controller via Gate.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * A monthly panel posts a day of the month and a weekly panel a weekday (#577), so
     * exactly one of the two must arrive. Which one fits the piggy bank's frequency is
     * checked by ReminderDayService.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'reminder_day_of_month' => ['required_without:reminder_weekday', 'prohibits:reminder_weekday', 'nullable', 'integer', 'between:1,31'],
            'reminder_weekday' => ['required_without:reminder_day_of_month', 'nullable', 'integer', 'between:1,7'],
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
            'reminder_day_of_month.required_without' => __('Please choose a day of the month.'),
            'reminder_day_of_month.integer' => __('Please choose a day of the month.'),
            'reminder_day_of_month.between' => __('Please choose a day between 1 and 31.'),
            'reminder_weekday.required_without' => __('Please choose a day of the week.'),
            'reminder_weekday.integer' => __('Please choose a day of the week.'),
            'reminder_weekday.between' => __('Please choose a day of the week.'),
        ];
    }
}
