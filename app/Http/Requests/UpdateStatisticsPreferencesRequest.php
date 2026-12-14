<?php

namespace App\Http\Requests;

use App\Enums\StatisticsPeriod;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateStatisticsPreferencesRequest extends FormRequest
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
     * The Statistics controls form. Unticked checkboxes are absent from the payload, so
     * piggy_banks lists only the ticked ones, and no piggy_banks at all means none ticked,
     * which the controller reads as all.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'period' => ['required', Rule::enum(StatisticsPeriod::class)],
            'year' => ['sometimes', 'integer', 'between:2000,2100'],
            'piggy_banks' => ['sometimes', 'array'],
            'piggy_banks.*' => ['integer'],
        ];
    }

    /**
     * A hand-made request goes to the plain page rather than back.
     */
    protected function getRedirectUrl(): string
    {
        return localizedRoute('localized.statistics');
    }
}
