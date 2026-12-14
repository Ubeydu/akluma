@php
    // After the page reloads with an error or the "Saved." note, bring this section into
    // view; it sits below the fold, so otherwise the result is invisible (#592).
    $passwordErrors = $errors->updatePassword;
    $firstErrorField = collect([
        'current_password' => 'update_password_current_password',
        'password' => 'update_password_password',
        'password_confirmation' => 'update_password_password_confirmation',
    ])->first(fn ($id, $field) => $passwordErrors->has($field));
    $bringIntoView = $passwordErrors->any() || session('status') === 'password-updated';
@endphp

<section
    id="update-password"
    @if ($bringIntoView)
        x-data
        x-init="$nextTick(() => {
            $el.scrollIntoView({ block: 'start' });
            @if ($firstErrorField) document.getElementById(@js($firstErrorField))?.focus({ preventScroll: true }); @endif
        })"
    @endif
>
    <header>
        <h2 class="text-lg font-medium text-gray-900">
            {{ __('Update Password') }}
        </h2>

        <p class="mt-1 text-sm text-gray-600">
            {{ __('Ensure your account is using a long, random password to stay secure.') }}
        </p>
    </header>

    <form
        method="post"
        action="{{ route('localized.password.update.' . app()->getLocale(), ['locale' => app()->getLocale()]) }}"
        class="mt-6 space-y-6"
        x-data="passwordForm({ checklist: 'update_password_password-rules', password: 'update_password_password', confirm: 'update_password_password_confirmation', required: ['update_password_current_password'] })"
    >
        @csrf
        @method('put')

        <div>
            <x-input-label for="update_password_current_password" :value="__('Current Password')" />
            <x-auth.password-input id="update_password_current_password" name="current_password" variant="app" autocomplete="current-password" required />
            <x-auth.input-error :messages="$errors->updatePassword->get('current_password')" class="mt-2" />
        </div>

        <div>
            <x-input-label for="update_password_password" :value="__('New Password')" />
            <x-auth.password-input id="update_password_password" name="password" variant="app" autocomplete="new-password" :with-rules="true" required aria-describedby="update_password_password-rules" />
            <x-auth.password-checklist for="update_password_password" />
            <x-auth.input-error :messages="$errors->updatePassword->get('password')" class="mt-2" />
        </div>

        <div>
            <x-input-label for="update_password_password_confirmation" :value="__('Confirm Password')" />
            <x-auth.password-input id="update_password_password_confirmation" name="password_confirmation" variant="app" autocomplete="new-password" required aria-describedby="update_password_password_confirmation-match" />
            <x-auth.password-match for="update_password_password" confirm="update_password_password_confirmation" />
            <x-auth.input-error :messages="$errors->updatePassword->get('password_confirmation')" class="mt-2" />
        </div>

        <div class="flex items-center gap-4">
            <x-primary-button x-bind:disabled="! ready" class="disabled:opacity-50">{{ __('Save') }}</x-primary-button>

            @if (session('status') === 'password-updated')
                <p
                    x-data="{ show: true }"
                    x-show="show"
                    x-transition
                    x-init="setTimeout(() => show = false, 5000)"
                    class="text-sm text-green-600"
                >{{ __('Saved.') }}</p>
            @endif
        </div>
    </form>
</section>
