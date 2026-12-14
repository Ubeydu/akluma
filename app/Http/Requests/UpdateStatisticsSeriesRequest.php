<?php

namespace App\Http\Requests;

use App\Enums\StatisticsSeries;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateStatisticsSeriesRequest extends FormRequest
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
     * The figures left switched on. At least one stays on, because the page would otherwise
     * draw empty charts with no explanation; the page's chips enforce the same rule.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'visible' => ['required', 'array', 'min:1'],
            'visible.*' => ['distinct', Rule::enum(StatisticsSeries::class)],
        ];
    }
}
