<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class MarkChatReadRequest extends FormRequest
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
     * up_to is the id of the newest message the panel showed. Founder messages up to it
     * count as read; a message that arrived after the panel rendered stays unread.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'up_to' => ['required', 'integer', 'min:1'],
        ];
    }
}
