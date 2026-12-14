@section('title', __('Login') . ' - ' . __('app_name'))

@php
    // ?password=1 shows the password form instead of the email code form (#592)
    $passwordMode = request()->has('password');

    // A failed password sign-in offers the email code, which works however the account was made
    $codeOffer = $passwordMode && $errors->has('email') && old('email');
@endphp

<x-guest-layout>
    <!-- Session Status -->
    <x-auth-session-status class="mb-4 text-green-700" :status="session('status')" />

    @if (session('error'))
        <div class="mb-4 rounded-xl bg-red-50 border border-red-200 px-4 py-3 text-sm text-red-700">
            {{ session('error') }}
        </div>
    @endif

    {{-- Messages sent to the login page from elsewhere, such as a suspended account, have no field on the code form. --}}
    @if (! $passwordMode && $errors->has('email'))
        <div class="mb-4 rounded-xl bg-red-50 border border-red-200 px-4 py-3 text-sm text-red-700">
            {{ $errors->first('email') }}
        </div>
    @endif

    @if ($passwordMode)
        @include('auth.partials.email-code-offer-error')

        <h1 class="text-2xl font-semibold text-akluma-navy">{{ __('auth_password_sign_in_title') }}</h1>

        <form method="POST" action="{{ localizedRoute('localized.login.store') }}" class="mt-5 flex flex-col gap-4">
            @csrf

            <!-- Email Address -->
            <div>
                <x-auth.label for="email" :value="__('Email')" />
                <x-auth.input id="email" class="mt-1.5" type="email" name="email" :value="old('email', request('email'))" required autofocus autocomplete="username" />
                <x-auth.input-error :messages="$errors->get('email')" class="mt-2" />
                @if ($codeOffer)
                    @include('auth.partials.email-code-offer', ['message' => __('login_failed_code_offer')])
                @endif
            </div>

            <!-- Password -->
            <div>
                <x-auth.label for="password" :value="__('Password')" />
                <x-auth.password-input id="password" name="password" autocomplete="current-password" required />
                <x-auth.input-error :messages="$errors->get('password')" class="mt-2" />
                {{-- Under the field, so Tab goes from Email straight to Password --}}
                @if (Route::has('localized.password.request.' . app()->getLocale()))
                    <div class="mt-2 flex justify-end">
                        <a class="text-sm font-medium text-gray-700 underline hover:text-akluma-navy" href="{{ route('localized.password.request.' . app()->getLocale(), ['locale' => app()->getLocale()]) }}">
                            {{ __('auth_forgot_short') }}
                        </a>
                    </div>
                @endif
            </div>

            <!-- Remember Me -->
            <label for="remember_me" class="flex items-center gap-2.5 min-h-8 text-sm text-gray-700 cursor-pointer">
                <input id="remember_me" type="checkbox" class="h-4.5 w-4.5 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500 cursor-pointer" name="remember">
                {{ __('Remember me') }}
            </label>

            <x-auth.button>
                {{ __('auth_sign_in_button') }}
            </x-auth.button>
        </form>

        @if ($codeOffer)
            {{-- The code can create an account when none exists, so the consent line shows with the offer. --}}
            @include('auth.partials.email-code-offer-form', ['email' => old('email')])
            @include('auth.partials.consent-line')
        @endif

        @include('auth.partials.switch-link', ['href' => localizedRoute('localized.login'), 'toPassword' => false])
    @else
        <h1 class="text-2xl font-semibold text-akluma-navy mb-5">{{ __('auth_sign_in_title') }}</h1>

        @include('auth.partials.google-button')

        @include('auth.partials.email-code-form', ['instruction' => __('email_code_instruction')])

        @include('auth.partials.switch-link', ['href' => localizedRoute('localized.login') . '?password=1', 'toPassword' => true])
    @endif

    <x-slot:below>
        {{ __('auth_no_account_prompt') }}
        <a href="{{ localizedRoute('localized.register') }}{{ $passwordMode ? '?password=1' : '' }}" class="font-semibold text-akluma-navy underline">{{ __('auth_create_account_link') }}</a>
    </x-slot:below>
</x-guest-layout>
