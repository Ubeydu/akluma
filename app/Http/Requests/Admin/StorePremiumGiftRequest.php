<?php

namespace App\Http\Requests\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StorePremiumGiftRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     * Authorization is handled by the ensure.admin middleware on the route.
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
            'months' => ['required', 'integer', 'min:1', 'max:120'],
            'starts' => ['required', 'in:now,after_current'],
            'campaign' => ['required', 'string', 'max:64'],
            'note' => ['nullable', 'string', 'max:1000'],
            'notify' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'campaign.required' => 'A gift needs a campaign, so it can be counted later.',
        ];
    }
}
