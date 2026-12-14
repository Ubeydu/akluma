@props(['id', 'name', 'autocomplete' => 'current-password', 'withRules' => false, 'variant' => 'auth', 'wrapperClass' => ''])

@php
    // A new password carries the passwordrules hint so password managers generate one
    // that passes; it comes from the same Password::defaults() the server validates with.
    $passwordRules = $withRules ? \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() : null;

    // 'auth' is the sign-in pages' style; 'app' matches x-text-input on logged-in pages.
    [$inputClasses, $buttonClasses, $wrapperSpacing] = $variant === 'app'
        ? [
            'block w-full pr-11 rounded-md border-gray-300 shadow-xs focus:border-indigo-500 focus:ring-indigo-500',
            'top-1/2 right-1 h-9 w-9 -translate-y-1/2 rounded-md',
            'mt-1',
        ]
        : [
            'block w-full h-12 pl-3.5 pr-13 rounded-xl border border-gray-300 text-base text-akluma-navy focus:border-indigo-600 focus:ring-4 focus:ring-indigo-600/15 focus:outline-hidden',
            'top-0.5 right-0.5 h-11 w-11 rounded-[10px]',
            'mt-1.5',
        ];
@endphp

{{-- Password field with a show/hide toggle (#592), used on every page that asks for a password. --}}
<div x-data="{ shown: false }" class="relative {{ $wrapperSpacing }} {{ $wrapperClass }}">
    <input
        id="{{ $id }}"
        name="{{ $name }}"
        type="password"
        x-bind:type="shown ? 'text' : 'password'"
        autocomplete="{{ $autocomplete }}"
        @if ($passwordRules) passwordrules="{{ $passwordRules }}" @endif
        {{ $attributes->merge(['class' => $inputClasses]) }}
    >
    <button
        type="button"
        x-on:click="shown = ! shown"
        x-bind:aria-label="shown ? @js(__('password_hide')) : @js(__('password_show'))"
        aria-label="{{ __('password_show') }}"
        aria-controls="{{ $id }}"
        class="absolute {{ $buttonClasses }} flex items-center justify-center text-gray-600 hover:text-gray-900 focus:outline-hidden focus:ring-2 focus:ring-indigo-500 cursor-pointer"
    >
        <svg x-show="! shown" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
        <svg x-show="shown" x-cloak class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3l18 18"/><path d="M10.6 5.1A10.4 10.4 0 0 1 12 5c6.5 0 10 7 10 7a17 17 0 0 1-3.2 4.2"/><path d="M6.6 6.6C3.8 8.4 2 12 2 12s3.5 7 10 7c1.9 0 3.5-.6 4.9-1.4"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>
    </button>
</div>
