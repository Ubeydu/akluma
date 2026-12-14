{{--
    Premium on Profile for a user who has never had it, or whose Premium ended (#1031, #1017):
    the free plan, what Premium adds from the feature catalogue, and a way to the Pricing page.
    Until #1031 Profile showed nothing to these users; the card renders only while selling is
    on, so it never points to a Pricing page that is not selling. The text shows everywhere,
    the Play app included; only the button is behind data-purchase (#986), inside the offer.
--}}
@php
    $premiumFeatures = collect(\App\Enums\Feature::cases())->filter(fn ($feature) => $feature->isPremium());
@endphp
<section data-premium-free-plan>
    <header>
        <h2 class="text-lg font-medium text-gray-900 flex items-center gap-2">
            {{ __('pricing.premium.name') }}
            <span class="inline-flex items-center rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-700">{{ __('pricing.free.name') }}</span>
        </h2>

        <p class="mt-1 text-sm text-gray-600">{{ __('premium_free_plan.intro') }}</p>
    </header>

    <ul class="mt-2 list-disc pl-5 text-sm text-gray-600 space-y-1">
        @foreach ($premiumFeatures as $feature)
            <li>{{ __("pricing.feature.{$feature->value}") }}</li>
        @endforeach
    </ul>

    <x-premium.offer class="mt-4 sm:inline-flex sm:px-6" />
</section>
