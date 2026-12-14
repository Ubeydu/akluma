@props(['for'])

@php
    // The rules come from the same Password::defaults() the server validates with, so the
    // checklist can never promise something the server rejects or miss something it needs.
    // The live checks are in resources/js/password-rules.js, which uses the same patterns as
    // Illuminate\Validation\Rules\Password; the form buttons read data-tests and data-min.
    $applied = \Illuminate\Validation\Rules\Password::defaults()->appliedRules();

    $rules = [[
        'test' => 'min',
        'label' => $applied['min'] === 1
            ? __('password_rule_min_one', ['count' => 1])
            : __('password_rule_min_many', ['count' => $applied['min']]),
    ]];

    if ($applied['mixedCase']) {
        $rules[] = ['test' => 'mixedCase', 'label' => __('password_rule_mixed_case')];
    } elseif ($applied['letters']) {
        $rules[] = ['test' => 'letters', 'label' => __('password_rule_letters')];
    }

    if ($applied['numbers']) {
        $rules[] = ['test' => 'numbers', 'label' => __('password_rule_numbers')];
    }

    if ($applied['symbols']) {
        $rules[] = ['test' => 'symbols', 'label' => __('password_rule_symbols')];
    }
@endphp

{{-- Live password requirements (#592). Guidance only: the server still validates. --}}
<ul
    id="{{ $for }}-rules"
    data-tests="{{ json_encode(array_column($rules, 'test')) }}"
    data-min="{{ (int) $applied['min'] }}"
    x-data="{
        value: '',
        min: {{ (int) $applied['min'] }},
        init() {
            const password = document.getElementById(@js($for));
            password.addEventListener('input', () => this.value = password.value);
        },
        met(test) {
            return window.passwordRuleMet(test, this.value, this.min);
        },
    }"
    class="mt-2 flex flex-col gap-1 text-[13px]"
>
    @foreach ($rules as $rule)
        <li class="flex items-center gap-1.5" x-bind:class="met(@js($rule['test'])) ? 'text-green-700' : 'text-gray-500'">
            <x-auth.check-icon :test="$rule['test']" />
            {{ $rule['label'] }}
        </li>
    @endforeach

    @if ($applied['uncompromised'])
        <li class="flex items-center gap-1.5 text-gray-500">
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"/></svg>
            {{ __('password_rule_uncompromised') }}
        </li>
    @endif
</ul>
