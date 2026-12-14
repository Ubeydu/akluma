<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdatePiggyBankListPreferencesRequest extends FormRequest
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
     * An unchecked checkbox is absent from the payload rather than sent as false,
     * so both keys are optional and neither rule can produce a user-visible error.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'hide_non_active' => ['sometimes', 'boolean'],
            'newest_first' => ['sometimes', 'boolean'],
        ];
    }
}
