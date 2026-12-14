@section('title', __('Register') . ' - ' . __('app_name'))

@php
    // ?password=1 shows the password form instead of the email code form (#592)
    $passwordMode = request()->has('password');

    // The register form refuses an email that already has an account; that person is one
    // tap from the code form, which signs any account in by email.
    $emailTaken = $errors->has('email') && old('email')
        && \App\Models\User::where('email', \Illuminate\Support\Str::lower(old('email')))->exists();
@endphp

<x-guest-layout>
    @if ($passwordMode)
        @include('auth.partials.email-code-offer-error')

        <h1 class="text-2xl font-semibold text-akluma-navy">{{ __('auth_password_register_title') }}</h1>

        <form method="POST" action="{{ localizedRoute('localized.register.store') }}" class="mt-5 flex flex-col gap-4" x-data="passwordForm({ checklist: 'password-rules', password: 'password', confirm: 'password_confirmation' })">
            @csrf

            <!-- Name -->
            <div>
                <x-auth.label for="name" :value="__('Name')" />
                <x-auth.input id="name" class="mt-1.5" type="text" name="name" :value="old('name')" required autofocus autocomplete="name" />
                <x-auth.input-error :messages="$errors->get('name')" class="mt-2" />
            </div>

            <!-- Email Address -->
            <div>
                <x-auth.label for="email" :value="__('Email')" />
                <x-auth.input id="email" class="mt-1.5" type="email" name="email" :value="old('email')" required autocomplete="username" />
                @if ($emailTaken)
                    @include('auth.partials.email-code-offer', ['message' => __('register_email_taken_offer')])
                @else
                    <x-auth.input-error :messages="$errors->get('email')" class="mt-2" />
                @endif
            </div>

            <!-- Password -->
            <div>
                <x-auth.label for="password" :value="__('Password')" />
                <x-auth.password-input id="password" name="password" autocomplete="new-password" :with-rules="true" required aria-describedby="password-rules" />
                <x-auth.password-checklist for="password" />
                <x-auth.input-error :messages="$errors->get('password')" class="mt-2" />
            </div>

            <!-- Confirm Password -->
            <div>
                <x-auth.label for="password_confirmation" :value="__('Confirm Password')" />
                <x-auth.password-input id="password_confirmation" name="password_confirmation" autocomplete="new-password" required aria-describedby="password_confirmation-match" />
                <x-auth.password-match for="password" confirm="password_confirmation" />
                <x-auth.input-error :messages="$errors->get('password_confirmation')" class="mt-2" />
            </div>

            {{-- Clicking the button under the consent line is the agreement; RegisteredUserController records it from these two fields. --}}
            <input type="hidden" name="terms" value="1">
            <input type="hidden" name="privacy" value="1">
            <x-auth.input-error :messages="array_merge($errors->get('terms'), $errors->get('privacy'))" />

            <input type="hidden" id="timezone" name="timezone" value="">
            <script>
                document.getElementById('timezone').value = Intl.DateTimeFormat().resolvedOptions().timeZone;
            </script>

            <x-auth.button x-bind:disabled="! ready">
                {{ __('auth_create_account_button') }}
            </x-auth.button>
        </form>

        @if ($emailTaken)
            @include('auth.partials.email-code-offer-form', ['email' => old('email')])
        @endif

        @include('auth.partials.consent-line')

        @include('auth.partials.switch-link', ['href' => localizedRoute('localized.register'), 'toPassword' => false])
    @else
        <h1 class="text-2xl font-semibold text-akluma-navy mb-5">{{ __('auth_register_title') }}</h1>

        @include('auth.partials.google-button')

        @include('auth.partials.email-code-form', [
            'steps' => [__('register_step_email'), __('register_step_code'), __('register_step_start')],
            'withName' => true,
        ])

        @include('auth.partials.switch-link', ['href' => localizedRoute('localized.register') . '?password=1', 'toPassword' => true])
    @endif

    {{-- The Google button sends this language; a visitor who never picked one gets the browser's. --}}
    <input type="hidden" name="language" id="language" value="{{ session('locale') ?? app()->getLocale() }}">
    <script>
        // Only override with browser language if locale wasn't manually selected
        const hasManuallySelectedLanguage = {{ session()->has('locale') ? 'true' : 'false' }};

        if (!hasManuallySelectedLanguage) {
            let langCode = navigator.language.split('-')[0];
            const supportedLanguages = ['en', 'fr', 'tr'];
            if (supportedLanguages.includes(langCode)) {
                document.getElementById('language').value = langCode;
            }
        }
    </script>

    <x-slot:below>
        {{ __('auth_have_account_prompt') }}
        <a href="{{ localizedRoute('localized.login') }}{{ $passwordMode ? '?password=1' : '' }}" class="font-semibold text-akluma-navy underline">{{ __('auth_sign_in_link') }}</a>
    </x-slot:below>
</x-guest-layout>
