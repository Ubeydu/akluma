{{--
    Every way to the Pricing page outside the menus (#1031). Shows only to guests and users
    without Premium while selling is on (PremiumHelper::offersTo), and always behind
    data-purchase, so the Play app never shows it (#986). `weight` picks the look: `link`
    ("See Premium plans"), `button` ("See Premium") or `strong` (the prices, "Get Premium" and
    the refund line, for a locked page). Call sites add only spacing classes.
--}}
@props(['weight' => 'button'])

@if (\App\Helpers\PremiumHelper::offersTo(auth()->user()))
    @php($pricingUrl = localizedRoute('localized.pricing'))
    @switch($weight)
        @case('link')
            <a data-purchase href="{{ $pricingUrl }}" {{ $attributes->class('flex w-fit min-h-11 items-center gap-1.5 self-start text-base font-semibold text-indigo-700 underline underline-offset-4 hover:text-indigo-900') }}>
                {{ __('premium_offer.plans_link') }}
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" class="size-4 shrink-0" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M13.5 4.5 21 12m0 0-7.5 7.5M21 12H3" />
                </svg>
            </a>
            @break
        @case('strong')
            @php($prices = \App\Helpers\PremiumHelper::prices()['USD'])
            <div data-purchase {{ $attributes->class('flex flex-col gap-3') }}>
                <p class="text-sm text-gray-600">{!! __('premium_offer.price', [
                    'monthly' => '<span class="text-2xl font-bold text-gray-900">'.e($prices['monthly']).'</span>',
                    'yearly' => e($prices['yearly']),
                ]) !!}</p>
                <a href="{{ $pricingUrl }}" class="flex min-h-12 items-center justify-center rounded-lg bg-indigo-600 px-4 text-base font-bold text-white hover:bg-indigo-700">
                    {{ __('premium_offer.get') }}
                </a>
                <p class="text-center text-xs text-gray-500">{{ __('premium_offer.refund') }}</p>
            </div>
            @break
        @default
            <a data-purchase href="{{ $pricingUrl }}" {{ $attributes->class('flex min-h-11 items-center justify-center rounded-lg bg-indigo-600 px-4 text-base font-semibold text-white hover:bg-indigo-700') }}>
                {{ __('premium_offer.see') }}
            </a>
    @endswitch
@endif
