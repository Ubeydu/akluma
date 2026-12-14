<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-900 leading-tight">
            {{ __('Profile') }}
        </h2>
    </x-slot>

    <div class="py-4 px-4">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">

            @include('profile.partials.timezone-updated-status')

            {{-- Also for a past-due or paused subscriber with no grant today, so they learn why (#985). --}}
            @if ($premiumStanding['standing'] !== \App\Enums\PremiumStanding::None)
                <div id="premium" class="p-4 sm:p-8 bg-white shadow-sm rounded-lg scroll-mt-4">
                    <div class="max-w-xl">
                        @include('profile.partials.premium-status')
                    </div>
                </div>
            @elseif (\App\Helpers\PremiumHelper::offersTo(auth()->user()))
                {{-- Never had Premium, or it ended: the free plan and what Premium adds (#1031) --}}
                <div id="premium" class="p-4 sm:p-8 bg-white shadow-sm rounded-lg scroll-mt-4">
                    <div class="max-w-xl">
                        @include('profile.partials.premium-free-plan')
                    </div>
                </div>
            @endif

            <div class="p-4 sm:p-8 bg-white shadow-sm rounded-lg">
                <div class="max-w-xl">
                    @include('profile.partials.update-currency-form')
                </div>
            </div>

            <div id="timezone" class="p-4 sm:p-8 bg-white shadow-sm rounded-lg scroll-mt-4">
                <div class="max-w-xl">
                    @include('profile.partials.update-timezone-form')
                </div>
            </div>

            <div class="p-4 sm:p-8 bg-white shadow-sm rounded-lg">
                <div class="max-w-xl">
                    @include('profile.partials.update-income-form')
                </div>
            </div>

            <div class="p-4 sm:p-8 bg-white shadow-sm rounded-lg">
                <div class="max-w-xl">
                    @include('profile.partials.update-notification-preferences-form')
                </div>
            </div>

            <div class="p-4 sm:p-8 bg-white shadow-sm rounded-lg">
                <div class="max-w-xl">
                    @include('profile.partials.update-profile-information-form')
                </div>
            </div>

            @if (auth()->user()->hasPassword())
                <div class="p-4 sm:p-8 bg-white shadow-sm rounded-lg">
                    <div class="max-w-xl">
                        @include('profile.partials.update-password-form')
                    </div>
                </div>
            @endif

            @if (auth()->user()->google_id)
            <div class="p-4 sm:p-8 bg-white shadow-sm rounded-lg">
                <div class="max-w-xl flex items-center gap-3">
                    <x-google-icon class="w-5 h-5 shrink-0" />
                    <p class="text-sm text-gray-600">
                        {{ __('Your account is connected to Google.') }}
                        @if (! auth()->user()->hasPassword())
                            {{ __('You can set a password anytime using the "Forgot your password?" link on the login page.') }}
                        @endif
                    </p>
                </div>
            </div>
            @endif

            <div class="p-4 sm:p-8 bg-white shadow-sm rounded-lg">
                <div class="max-w-xl">
                    @include('profile.partials.delete-user-form')
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
