<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ListChatMessagesRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     * The conversation is always the requester's own, so there is nothing to check here.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * after is the id of the newest message the panel already shows; only newer ones are
     * returned, so a refresh fetches what is missing and nothing twice.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'after' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
