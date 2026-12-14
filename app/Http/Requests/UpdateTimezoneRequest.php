<?php

namespace App\Http\Requests;

use App\Helpers\TimezoneHelper;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateTimezoneRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     * The route's auth middleware already limits it to the signed-in user's own account.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * Laravel's timezone rule is not used because it refuses the alias names some browsers
     * report (Asia/Calcutta), which the device hint submits as is. TimezoneHelper accepts
     * exactly what the User mutator can store, and the mutator canonicalises it (#493).
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'timezone' => [
                'bail',
                'required',
                'string',
                'max:64',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! TimezoneHelper::isResolvable($value)) {
                        $fail('validation.timezone')->translate();
                    }
                },
            ],
        ];
    }
}
