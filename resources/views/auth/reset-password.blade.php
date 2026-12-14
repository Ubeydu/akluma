<x-guest-layout>
    <form method="POST" action="{{ route('localized.password.reset.store.' . app()->getLocale(), ['locale' => app()->getLocale()]) }}" class="flex flex-col gap-4" x-data="passwordForm({ checklist: 'password-rules', password: 'password', confirm: 'password_confirmation' })">
        @csrf

        <!-- Password Reset Token -->
        <input type="hidden" name="token" value="{{ $request->route('token') }}">

        <!-- Email Address -->
        <div>
            <x-auth.label for="email" :value="__('Email')" />
            <x-auth.input id="email" class="mt-1.5" type="email" name="email" :value="old('email', $request->email)" required autofocus autocomplete="username" />
            <x-auth.input-error :messages="$errors->get('email')" class="mt-2" />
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

        <x-auth.button x-bind:disabled="! ready">
            {{ __('Reset Password') }}
        </x-auth.button>
    </form>
</x-guest-layout>
