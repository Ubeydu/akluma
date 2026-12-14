<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class MarkSeveralSavingsRequest extends FormRequest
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
     * The preview takes either a list of saving ids or up_to_today; the save takes only the
     * list. Whether each id may be marked is the service's call, not validation's.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'up_to_today' => ['sometimes', 'boolean'],
            'saving_ids' => [$this->boolean('up_to_today') ? 'nullable' : 'required', 'array'],
            'saving_ids.*' => ['integer', 'distinct'],
        ];
    }
}
