<?php

namespace App\Http\Requests;

use App\Enums\SkipChoice;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SkipSeveralSavingsRequest extends FormRequest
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
     * The preview names the tapped saving and takes either a list of saving ids or all_due;
     * the skip takes the list and the choice. Whether the savings can be skipped together,
     * and whether the choice is offered for them, is the service's call, not validation's.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $isPreview = $this->routeIs('localized.piggy-banks.skip-savings.preview.*');

        return [
            'anchor_id' => [$isPreview ? 'required' : 'sometimes', 'integer'],
            'all_due' => ['sometimes', 'boolean'],
            'saving_ids' => [$isPreview && $this->boolean('all_due') ? 'nullable' : 'required', 'array'],
            'saving_ids.*' => ['integer', 'distinct'],
            'with_list' => ['sometimes', 'boolean'],
            'choice' => [$isPreview ? 'sometimes' : 'required', Rule::enum(SkipChoice::class)],
        ];
    }
}
