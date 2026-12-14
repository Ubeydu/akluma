{{--
    The account's currency (#643), which the user menu used to switch. Picking one goes
    through global.currency.switch, which writes users.currency and the session together
    and comes back here with a confirmation.
--}}
<section>
    <header>
        <h2 class="text-lg font-medium text-gray-900">
            {{ __('Currency') }}
        </h2>

        <p class="mt-1 text-sm text-gray-600">
            {{ __('currency_section_description') }}
        </p>
    </header>

    <div class="mt-6" x-data @currency-picked="window.location = @js(route('global.currency.switch', ['currency' => 'CODE'])).replace(/CODE$/, $event.detail.code)">
        <x-currency-picker id="profile_currency" :selected="auth()->user()->currency" />
    </div>
</section>
