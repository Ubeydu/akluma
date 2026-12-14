<?php

namespace App\Http\Requests;

use App\Models\PiggyBank;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class DeletePiggyBankRequest extends FormRequest
{
    private ?PiggyBank $piggyBank = null;

    /**
     * Determine if the user is authorized to make this request.
     * The delete ability is checked here and not in the controller, unlike the sibling
     * requests, because validation runs before the controller: a stranger sending a wrong
     * name must get 403, never a validation error (#839).
     */
    public function authorize(): bool
    {
        return $this->user()->can('delete', $this->piggyBank());
    }

    /**
     * The typed name must match the piggy bank's name. Case and spaces at either end are
     * ignored, because phone keyboards capitalise the first letter, and so is the
     * difference between the four letters İ, I, ı and i (see comparable()).
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'confirm_name' => [
                'bail',
                'required',
                'string',
                function (string $attribute, mixed $value, Closure $fail) {
                    if ($this->comparable($value) !== $this->comparable($this->piggyBank()->name)) {
                        $fail(__('piggy_bank_delete_name_mismatch'));
                    }
                },
            ],
        ];
    }

    /**
     * Get custom error messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'confirm_name.required' => __('piggy_bank_delete_name_mismatch'),
            'confirm_name.string' => __('piggy_bank_delete_name_mismatch'),
        ];
    }

    /**
     * The form of a name the match compares: trimmed, lower case, and with İ, I, ı and i
     * all read as i. Without that a Turkish name could not be matched in another case:
     * lowercasing "İ" gives "i" plus a combining dot, and "I" gives "i" where a Turkish
     * keyboard types "ı". The dialog in partials/piggy-bank-delete.blade.php folds the same
     * way, so its button and this rule agree.
     */
    private function comparable(string $name): string
    {
        return str_replace("\u{307}", '', mb_strtolower(str_replace(['İ', 'I', 'ı'], 'i', trim($name))));
    }

    /**
     * The piggy bank named by the route, loaded once for the ability and the name check.
     */
    public function piggyBank(): PiggyBank
    {
        return $this->piggyBank ??= PiggyBank::findOrFail($this->route('piggy_id'));
    }
}
