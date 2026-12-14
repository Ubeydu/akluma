<section>
    <header>
        <h2 class="text-lg font-medium text-gray-900">
            {{ __('Profile Information') }}
        </h2>

        <p class="mt-1 text-sm text-gray-600">
            {{ __("update_profile_information") }}
        </p>
    </header>

    <form id="send-verification" method="post" action="{{ localizedRoute('localized.verification.send') }}">
        @csrf
    </form>




    <form method="post" action="{{ localizedRoute('localized.profile.update') }}" class="mt-6 space-y-6">
        @csrf

        @method('patch')

        <div>
            <x-input-label for="name" :value="__('Name')" />
            <x-text-input id="name" name="name" type="text" class="mt-1 block w-full" :value="old('name', $user->name)" required autocomplete="name" />
            <x-input-error class="mt-2" :messages="$errors->get('name')" />
        </div>

        <div>
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input id="email" name="email" type="email" class="mt-1 block w-full" :value="old('email', $user->email)" required autocomplete="username" />
            <x-input-error class="mt-2" :messages="$errors->get('email')" />

            @if ($user instanceof \Illuminate\Contracts\Auth\MustVerifyEmail && ! $user->hasVerifiedEmail())
                <div x-data="{
                    cooldown: {{ (int) session('cooldown', 0) }},
                    init() {
                        if (this.cooldown > 0) {
                            this.startTimer();
                        }
                    },
                    startTimer() {
                        const interval = setInterval(() => {
                            this.cooldown--;
                            if (this.cooldown <= 0) {
                                this.cooldown = 0;
                                clearInterval(interval);
                            }
                        }, 1000);
                    },
                    get cooldownDisplay() {
                        const m = Math.floor(this.cooldown / 60);
                        const s = this.cooldown % 60;
                        return m + ':' + String(s).padStart(2, '0');
                    }
                }">
                    <p class="text-sm mt-2 text-gray-900">
                        {{ __('Your email address is unverified.') }}

                        <button
                            form="send-verification"
                            class="underline text-sm text-gray-600 hover:text-gray-900 rounded-md focus:outline-hidden focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500 cursor-pointer"
                            x-bind:disabled="cooldown > 0"
                            x-bind:class="{ 'opacity-50 cursor-not-allowed no-underline': cooldown > 0 }"
                            x-show="cooldown <= 0"
                        >
                            {{ __('Click here to re-send the verification email.') }}
                        </button>
                    </p>

                    <p x-show="cooldown > 0" x-cloak class="mt-2 text-sm text-gray-500">
                        {{ __('Resend available in') }} <span x-text="cooldownDisplay"></span>
                    </p>

                    @if (session('status') === 'verification-link-sent')
                        <p class="mt-2 font-medium text-sm text-green-600">
                            {{ __('A new verification link has been sent to your email address.') }}
                        </p>
                    @endif

                    @if (session('email-error'))
                        <p class="mt-2 font-medium text-sm text-red-600">
                            {{ session('email-error') }}
                        </p>
                    @endif
                </div>
            @endif
        </div>

        <div class="flex items-center gap-4">
            <x-primary-button>{{ __('Save') }}</x-primary-button>

            @if (session('status') === 'profile-updated')
                <p
                    x-data="{ show: true }"
                    x-show="show"
                    x-transition
                    x-init="setTimeout(() => show = false, 2000)"
                    class="text-sm text-gray-600"
                >{{ __('Saved.') }}</p>
            @endif
        </div>
    </form>
</section>
