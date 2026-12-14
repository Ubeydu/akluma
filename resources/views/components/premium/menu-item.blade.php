{{--
    The "Premium · See plans" item in every menu (#1031). Shows only to guests and users without
    Premium while selling is on (PremiumHelper::offersTo), behind data-purchase so the Play app
    never shows it (#986). `variant` follows the menu it sits in: `nav` (desktop bar of the app
    navigation), `responsive` (any mobile menu) or `plain` (the guest headers' desktop links,
    whose classes the caller passes). The label and pill are written once, below. The `plain`
    bars sit in a fixed-width row that was already nearly full, so there the item is the label
    alone: with the pill, the other links wrapped onto two lines.
--}}
@props(['variant' => 'responsive'])

@if (\App\Helpers\PremiumHelper::offersTo(auth()->user()))
    @php($pricingUrl = localizedRoute('localized.pricing'))
    @php($label = '<span class="whitespace-nowrap font-semibold text-indigo-700">'.e(__('premium_menu.label')).'</span>'
        .($variant === 'plain' ? '' : ' <span class="ms-2 whitespace-nowrap rounded-full bg-indigo-600 px-2 py-0.5 text-xs font-semibold text-white">'.e(__('premium_menu.pill')).'</span>'))
    @if ($variant === 'nav')
        <x-nav-link :href="$pricingUrl" :active="request()->routeIs('localized.pricing.*')" data-purchase>{!! $label !!}</x-nav-link>
    @elseif ($variant === 'responsive')
        <x-responsive-nav-link :href="$pricingUrl" :active="request()->routeIs('localized.pricing.*')" data-purchase>{!! $label !!}</x-responsive-nav-link>
    @else
        <a href="{{ $pricingUrl }}" data-purchase {{ $attributes->class('whitespace-nowrap') }}>{!! $label !!}</a>
    @endif
@endif
