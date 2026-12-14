{{--
    Explains a password-form dead end and offers the email code in one tap (#592). It sits
    inside the password form, so its button submits the separate form from
    email-code-offer-form.blade.php through the form attribute; forms cannot be nested.
--}}
<div class="mt-2 rounded-xl border border-indigo-100 bg-indigo-50 px-4 py-3">
    <p class="text-sm leading-5 text-akluma-navy">{{ $message }}</p>
    <x-auth.button form="email-code-offer" class="mt-3 h-11 text-[15px]">
        {{ __('email_code_button') }}
    </x-auth.button>
</div>
