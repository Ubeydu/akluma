<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StorePiggyBankInviteRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     * PiggyBankShareController checks the share ability itself (#576).
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The optional "Who is the new link for?" label, seen only by the owner.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'label' => ['nullable', 'string', 'max:50'],
        ];
    }
}
