@section('title', __('pricing.title') . ' - ' . __('app_name'))
@section('meta_description', __('pricing.meta_description'))
@section('og_title', __('pricing.title') . ' - ' . __('app_name'))
@section('og_description', __('pricing.meta_description'))

<x-app-layout>
    <div class="max-w-4xl mx-auto px-4 py-10 text-gray-800">
        <h1 class="text-2xl font-bold mb-2">{{ __('pricing.title') }}</h1>
        <p class="mb-8">{{ __('pricing.intro') }}</p>

        <div class="grid gap-6 md:grid-cols-2">
            <section class="bg-white rounded-xl border border-gray-200 shadow-sm p-6">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-gray-500">{{ __('pricing.free.name') }}</h2>
                <p class="mt-2 text-3xl font-bold text-gray-900">{{ __('pricing.free.price') }}</p>
                <p class="mt-1 text-sm text-gray-500">{{ __('pricing.free.note') }}</p>

                <ul class="mt-6 space-y-2">
                    @foreach (['piggy_banks', 'reminders', 'vaults', 'joining'] as $item)
                        <li class="flex gap-2">
                            <span class="text-green-600" aria-hidden="true">&check;</span>
                            <span>{{ __("pricing.free.item.{$item}") }}</span>
                        </li>
                    @endforeach
                </ul>
            </section>

            <section class="bg-white rounded-xl border-2 border-indigo-500 shadow-sm p-6">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-indigo-600">{{ __('pricing.premium.name') }}</h2>
                {{-- Prices, billing text and every purchase control (#985) carry data-purchase, so the Play app shows none of them (#986). --}}
                <p data-purchase class="mt-2 text-3xl font-bold text-gray-900">{{ __('pricing.per_month', ['price' => $prices['USD']['monthly']]) }}</p>
                <p data-purchase class="mt-1 flex flex-wrap items-center gap-2 text-lg font-semibold text-gray-900">
                    {{ __('pricing.per_year', ['price' => $prices['USD']['yearly']]) }}
                    <span class="rounded-full bg-green-100 px-2 py-0.5 text-xs font-semibold text-green-800">{{ __('pricing.yearly_saving', ['percent' => $yearlySavingPercent]) }}</span>
                </p>
                <p data-purchase class="mt-2 text-sm text-gray-500">{{ __('pricing.other_currencies') }}</p>

                <p class="mt-6 font-medium">{{ __('pricing.premium.includes') }}</p>
                <ul class="mt-2 space-y-2">
                    @foreach ($premiumFeatures as $feature)
                        <li class="flex gap-2">
                            <span class="text-indigo-600" aria-hidden="true">&check;</span>
                            <span>{{ __("pricing.feature.{$feature->value}") }}</span>
                        </li>
                    @endforeach
                </ul>

                {{-- Selling (#985): only while the launch switch is on, and never inside the Play app (data-purchase). --}}
                @if ($onSale)
                    @php
                        $standingDate = fn ($date) => \App\Services\PremiumStandingService::displayDate($date, auth()->user());
                        $standingCase = $standing['standing'] ?? null;
                    @endphp
                    <div data-purchase data-pricing-standing="{{ $standingCase?->value ?? 'guest' }}" class="mt-6 flex flex-col gap-3 border-t border-gray-200 pt-5">
                        @guest
                            <a href="{{ localizedRoute('localized.sign-in-to-subscribe') }}"
                               class="flex min-h-11 items-center justify-center rounded-lg bg-indigo-600 px-4 font-semibold text-white hover:bg-indigo-700">{{ __('pricing.sign_in_to_subscribe') }}</a>
                        @endguest

                        @switch($standingCase)
                            @case(\App\Enums\PremiumStanding::Gift)
                                <p class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">{{ __('pricing.standing.gift', ['date' => $standingDate($standing['date'])]) }}</p>
                                @break
                            @case(\App\Enums\PremiumStanding::GiftNoEnd)
                                <p class="rounded-lg border border-indigo-200 bg-indigo-50 p-3 text-sm text-indigo-900">{{ __('pricing.standing.gift_no_end') }}</p>
                                @break
                            @case(\App\Enums\PremiumStanding::PaidUntil)
                                <p class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">{{ __('pricing.standing.paid_until', ['date' => $standingDate($standing['date'])]) }}</p>
                                @break
                            @case(\App\Enums\PremiumStanding::Renewing)
                                <p class="rounded-lg border border-green-200 bg-green-50 p-3 text-sm text-green-800">{{ __('pricing.standing.renewing', ['date' => $standingDate($standing['date'])]) }}</p>
                                @break
                            @case(\App\Enums\PremiumStanding::Cancelling)
                                <p class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">{{ __('pricing.standing.cancelling', ['end' => $standingDate($standing['date']), 'cancelled' => $standingDate($standing['cancelled_at'] ?? $standing['date'])]) }}</p>
                                @break
                            @case(\App\Enums\PremiumStanding::PastDue)
                                <p class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">{{ __('pricing.standing.past_due', ['date' => $standingDate($standing['date'])]) }}</p>
                                @break
                            @case(\App\Enums\PremiumStanding::Paused)
                                <p class="rounded-lg border border-gray-200 bg-gray-50 p-3 text-sm text-gray-700">{{ __('pricing.standing.paused') }}</p>
                                @break
                        @endswitch

                        @include('partials.premium-subscription-actions')

                        @if ($standingCase?->canBuy())
                            <p id="paddle-checkout-message" role="alert" hidden class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800"></p>
                            <div class="flex flex-wrap gap-3">
                                <button type="button" data-paddle-buy="monthly"
                                        class="min-h-11 flex-1 basis-36 cursor-pointer rounded-lg bg-indigo-600 px-4 font-semibold text-white hover:bg-indigo-700">{{ __('pricing.buy_monthly') }}</button>
                                <button type="button" data-paddle-buy="yearly"
                                        class="min-h-11 flex-1 basis-36 cursor-pointer rounded-lg bg-indigo-600 px-4 font-semibold text-white hover:bg-indigo-700">{{ __('pricing.buy_yearly') }}</button>
                            </div>
                            <p class="text-sm text-gray-500">{{ __('pricing.buy_note') }}</p>
                        @endif
                    </div>
                @endif
            </section>
        </div>

        @unless ($onSale)
            <p data-purchase class="mt-8 rounded-lg bg-indigo-50 px-4 py-3 text-indigo-900">{{ __('pricing.status') }}</p>
        @endunless

        <p data-purchase class="mt-6 text-sm text-gray-600">{!! __('pricing.billing', ['url' => localizedRoute('localized.refund')]) !!}</p>
    </div>

    {{--
        Paddle's checkout (#985), loaded only when this viewer may buy, or when Paddle sends a
        buyer back with ?_ptxn= for a card update, signed in or not, since Paddle's emails link
        here. The client-side token is public by design.
    --}}
    @if ($onSale && (request()->filled('_ptxn') || (auth()->check() && $standingCase?->canBuy())))
        <div id="paddle-checkout-config" hidden
             data-client-token="{{ config('services.paddle.client_token') }}"
             data-sandbox="{{ config('services.paddle.sandbox') ? '1' : '0' }}"
             data-locale="{{ app()->getLocale() }}"
             data-start-url="{{ route('checkout.paddle.start') }}"
             data-completed-url="{{ route('checkout.paddle.completed') }}"
             data-success-url="{{ localizedRoute('localized.premium.thank-you') }}"
             data-unreachable="{{ __('checkout.unreachable') }}"></div>
        <script src="https://cdn.paddle.com/paddle/v2/paddle.js"></script>
        @vite('resources/js/paddle-checkout.js')
    @endif
</x-app-layout>
