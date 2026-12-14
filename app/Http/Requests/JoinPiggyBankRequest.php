<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class JoinPiggyBankRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     * The invite in the session decides who may join (#576).
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The name the others in the piggy bank will see, saved to the profile on joining. The
     * same rule as ProfileUpdateRequest's name.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
        ];
    }
}
