{{--
    The user's Premium (#984): until when, whether it is a gift, and what it includes, from
    the feature catalogue so a tier move updates it. For a subscription (#985) the sentence
    comes from PremiumStandingService, worded as on the Pricing page, so the two pages never
    disagree. The sentence shows everywhere, the Play app included; the subscriber buttons
    and anything about paying stay behind data-purchase (#986).
--}}
@php
    $premiumUser = auth()->user();
    $standing = $premiumStanding;
    $standingCase = $standing['standing'];
    $premiumDate = fn ($date) => \App\Services\PremiumStandingService::displayDate($date, $premiumUser);
    $premiumFeatures = collect(\App\Enums\Feature::cases())->filter(fn ($feature) => $feature->isPremium());
    $isGift = in_array($standingCase, [\App\Enums\PremiumStanding::Gift, \App\Enums\PremiumStanding::GiftNoEnd], true);
@endphp
<section data-premium-status data-premium-standing="{{ $standingCase->value }}">
    <header>
        <h2 class="text-lg font-medium text-gray-900 flex items-center gap-2">
            {{ __('pricing.premium.name') }}
            @if ($isGift)
                <span class="inline-flex items-center rounded-full bg-indigo-100 px-2 py-0.5 text-xs font-medium text-indigo-700">{{ __('premium_gift_badge') }}</span>
            @endif
        </h2>

        <p class="mt-1 text-sm {{ $standingCase === \App\Enums\PremiumStanding::PastDue ? 'text-red-800' : 'text-gray-600' }}">
            @switch($standingCase)
                @case(\App\Enums\PremiumStanding::GiftNoEnd)
                    {{ __('premium_profile_no_end') }}
                    @break
                @case(\App\Enums\PremiumStanding::Renewing)
                    {{ __('pricing.standing.renewing', ['date' => $premiumDate($standing['date'])]) }}
                    @break
                @case(\App\Enums\PremiumStanding::Cancelling)
                    {{ __('pricing.standing.cancelling', ['end' => $premiumDate($standing['date']), 'cancelled' => $premiumDate($standing['cancelled_at'] ?? $standing['date'])]) }}
                    @break
                @case(\App\Enums\PremiumStanding::PastDue)
                    {{ __('pricing.standing.past_due', ['date' => $premiumDate($standing['date'])]) }}
                    @break
                @case(\App\Enums\PremiumStanding::Paused)
                    {{ __('pricing.standing.paused') }}
                    @break
                @default
                    {{ __('premium_profile_until', ['date' => $premiumDate($standing['date'])]) }}
            @endswitch
        </p>
    </header>

    @if (config('features.premium_enforced'))
        <div data-purchase class="mt-4 flex flex-col gap-3">
            @include('partials.premium-subscription-actions')
        </div>
    @endif

    <p class="mt-3 text-sm text-gray-600">{{ __('premium_includes') }}</p>
    <ul class="mt-1 list-disc pl-5 text-sm text-gray-600 space-y-1">
        @foreach ($premiumFeatures as $feature)
            <li>
                @if ($feature->url())
                    <a href="{{ $feature->url() }}" class="underline text-indigo-700 hover:text-indigo-900">{{ __("pricing.feature.{$feature->value}") }}</a>
                @else
                    {{ __("pricing.feature.{$feature->value}") }}@if ($feature->whereToFind()), {{ $feature->whereToFind() }}@endif
                @endif
            </li>
        @endforeach
    </ul>
</section>
