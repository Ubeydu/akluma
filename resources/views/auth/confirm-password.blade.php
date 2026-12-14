<x-guest-layout>
    <p class="text-[15px] leading-[22px] text-gray-600">
        {{ __('This is a secure area of the application. Please confirm your password before continuing.') }}
    </p>

    <form method="POST" action="{{ route('localized.password.store.' . app()->getLocale(), ['locale' => app()->getLocale()]) }}" class="mt-5 flex flex-col gap-4">
        @csrf

        <!-- Password -->
        <div>
            <x-auth.label for="password" :value="__('Password')" />
            <x-auth.password-input id="password" name="password" autocomplete="current-password" required />
            <x-auth.input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <x-auth.button>
            {{ __('Confirm') }}
        </x-auth.button>
    </form>
</x-guest-layout>
