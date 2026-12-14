<?php

namespace App\Http\Requests;

use App\Enums\StatisticsPeriod;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StatisticsRequest extends FormRequest
{
    /**
     * Open to everyone: guests see example data, and the service only ever reads the
     * signed-in user's own piggy banks.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * For a signed-in user the year is the only part of the view kept in the address. Week,
     * month or year and the piggy bank filter are saved on the account
     * (UpdateStatisticsPreferencesRequest), and the year is not, so a remembered old year
     * can never hide the current one.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'year' => ['sometimes', 'integer', 'between:2000,2100'],
            // Guests switch the example between week, month and year through the address;
            // a signed-in user's view comes from the account and ignores this.
            'period' => ['sometimes', Rule::enum(StatisticsPeriod::class)],
        ];
    }

    /**
     * A hand-edited query string sends the user to the plain page rather than back, since
     * "back" can be this same URL.
     */
    protected function getRedirectUrl(): string
    {
        return localizedRoute('localized.statistics');
    }
}
