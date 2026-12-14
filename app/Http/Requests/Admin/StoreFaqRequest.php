<?php

namespace App\Http\Requests\Admin;

use App\Enums\FaqCategory;
use App\Helpers\RouteSlugHelper;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreFaqRequest extends FormRequest
{
    /**
     * Em dashes, en dashes and doubled hyphens. FAQ copy lives in the database, so this
     * rule is the only place the no-dash convention for app copy can be enforced.
     */
    public const DASH_PATTERN = '/—|–|--/u';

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
            'locale' => ['required', 'string', Rule::in(RouteSlugHelper::getAvailableLocales())],
            'category' => ['required', Rule::enum(FaqCategory::class)],
            'question' => ['required', 'string', 'max:255', 'not_regex:'.self::DASH_PATTERN],
            'answer' => ['required', 'string', 'max:65535', 'not_regex:'.self::DASH_PATTERN],
            'is_published' => ['boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'locale.required' => 'Pick a language.',
            'locale.in' => 'Pick one of the site languages.',
            'category.required' => 'Pick a group.',
            'category.enum' => 'Pick one of the groups.',
            'question.required' => 'A FAQ needs a question.',
            'question.not_regex' => 'The question cannot contain em dashes, en dashes or double hyphens.',
            'answer.required' => 'A FAQ needs an answer.',
            'answer.not_regex' => 'The answer cannot contain em dashes, en dashes or double hyphens.',
        ];
    }
}
