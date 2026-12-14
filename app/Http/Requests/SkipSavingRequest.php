<?php

namespace App\Http\Requests;

use App\Enums\SkipChoice;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SkipSavingRequest extends FormRequest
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
     * The choice is optional: a tab opened before #1034 shipped sends no body, and it showed
     * the Spread-only dialog, so a missing choice means Spread. Whether the choice is allowed
     * for this saving is the service's call, not validation's.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'choice' => ['sometimes', Rule::enum(SkipChoice::class)],
        ];
    }

    /**
     * The skip choice, Spread when the request names none.
     */
    public function choice(): SkipChoice
    {
        return $this->enum('choice', SkipChoice::class) ?? SkipChoice::Spread;
    }
}
