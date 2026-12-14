<?php

namespace App\Http\Requests;

use App\Enums\ReplanMode;
use App\Helpers\CurrencyHelper;
use App\Models\PiggyBank;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The preview and the write of "Change Your Plan" (#573). Both send the mode and the typed
 * value; the write also sends the fingerprint of the preview the saver confirmed.
 */
class ReplanRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * The same check the controller makes, made here too so that it runs before the rules
     * (#1139): another user's piggy bank answers 403 whatever the value, and never a 422
     * that says something about a piggy bank the user may not see. A piggy bank that does
     * not exist is left to the controller's 404.
     */
    public function authorize(): bool
    {
        $piggyBank = PiggyBank::find($this->route('piggy_id'));

        return $piggyBank === null || $this->user()->can('update', $piggyBank);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * The value takes decimals up to the currency's places, and whole numbers only for a
     * currency without decimals. A preview may leave it empty: the form asks for the helper
     * line alone each time it opens. A preview with the list flag also answers with the
     * new savings one by one, which the form asks for when the saver opens the list. The
     * write never reads that flag and has no rule for it.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $currency = PiggyBank::find($this->route('piggy_id'))?->currency;

        $rules = [
            'mode' => ['required', Rule::enum(ReplanMode::class)],
            'value' => [$this->isPreview() ? 'nullable' : 'required', ...CurrencyHelper::amountRules($currency)],
            'fingerprint' => $this->isPreview() ? ['nullable'] : ['required', 'string', 'size:64'],
        ];

        // Only the preview reads the list flag, so only the preview has a rule for it
        if ($this->isPreview()) {
            $rules['list'] = ['sometimes', 'boolean'];
        }

        return $rules;
    }

    /**
     * One sentence of our own for every refusal of the typed value (#1139), where Laravel's
     * would name the field "value" and a minimum the saver never thought about.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'value.required' => __('replan.value_invalid'),
            'value.numeric' => __('replan.value_invalid'),
            'value.min' => __('replan.value_invalid'),
            'value.regex' => __('replan.value_invalid'),
        ];
    }

    public function mode(): ReplanMode
    {
        return $this->enum('mode', ReplanMode::class);
    }

    /**
     * The typed value, or null when a preview sent none.
     */
    public function value(): ?string
    {
        $value = $this->validated('value');

        return $value === null || $value === '' ? null : (string) $value;
    }

    /**
     * Whether the preview should carry the full list of the new savings.
     */
    public function wantsList(): bool
    {
        return $this->boolean('list');
    }

    private function isPreview(): bool
    {
        return str_contains((string) $this->route()?->getName(), 'replan-preview');
    }
}
