{{--
    The confirming line a user with Premium reads where others see the Premium badge (#1031).
    Shows only while selling is on and the user has Premium (PremiumHelper::includes), and only
    for a premium feature. It says nothing about paying, so it carries no data-purchase and the
    Play app shows it too. `as="chip"` is the small "In your Premium" pill for a card header;
    the default line reads Feature::includedNote().
--}}
@props(['feature', 'as' => 'line'])

@if ($feature->isPremium() && \App\Helpers\PremiumHelper::includes(auth()->user()))
    @if ($as === 'chip')
        <span {{ $attributes->class('inline-flex items-center gap-1 rounded-full border border-indigo-200 bg-indigo-50 px-2.5 py-0.5 text-xs font-semibold text-indigo-800') }}>
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor" class="size-3.5 shrink-0" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
            </svg>
            {{ __('premium_included.chip') }}
        </span>
    @else
        <p {{ $attributes->class('flex items-center gap-2') }}>
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor" class="size-4 shrink-0" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
            </svg>
            <span>{{ $feature->includedNote() }}</span>
        </p>
    @endif
@endif
