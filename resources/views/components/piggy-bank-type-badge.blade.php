@props(['type', 'iconOnly' => false])

{{--
    Tells a classic piggy bank from a scheduled one at a glance (#594): a stack of coins for
    Classic, a calendar for Plan (Heroicons outline circle-stack and calendar). Outlined on
    purpose, so it never reads as the filled status badge. iconOnly is for tight rows such as
    the dashboard lists; the word stays there for screen readers and as a hover title.
--}}
@php
    $isClassic = $type === 'classic';
    $label = $isClassic ? __('piggy_bank_type_classic') : __('piggy_bank_type_scheduled');
    $iconColor = $isClassic ? 'text-pink-500' : 'text-indigo-500';
    $iconPath = $isClassic
        ? 'M20.25 6.375c0 2.278-3.694 4.125-8.25 4.125S3.75 8.653 3.75 6.375m16.5 0c0-2.278-3.694-4.125-8.25-4.125S3.75 4.097 3.75 6.375m16.5 0v11.25c0 2.278-3.694 4.125-8.25 4.125s-8.25-1.847-8.25-4.125V6.375m16.5 0v3.75m-16.5-3.75v3.75m16.5 0v3.75C20.25 16.153 16.556 18 12 18s-8.25-1.847-8.25-4.125v-3.75m16.5 0c0 2.278-3.694 4.125-8.25 4.125s-8.25-1.847-8.25-4.125'
        : 'M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 0 1 2.25-2.25h13.5A2.25 2.25 0 0 1 21 7.5v11.25m-18 0A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75m-18 0v-7.5A2.25 2.25 0 0 1 5.25 9h13.5A2.25 2.25 0 0 1 21 11.25v7.5';
@endphp

@if($iconOnly)
    <span {{ $attributes->merge(['class' => 'inline-flex shrink-0 '.$iconColor]) }} title="{{ $label }}" data-piggy-bank-type="{{ $isClassic ? 'classic' : 'scheduled' }}">
        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="size-4" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="{{ $iconPath }}" />
        </svg>
        <span class="sr-only">{{ $label }}</span>
    </span>
@else
    <span {{ $attributes->merge(['class' => 'inline-flex shrink-0 items-center gap-1 rounded-full border border-gray-200 bg-white px-2 py-0.5 text-xs font-medium text-gray-700']) }} data-piggy-bank-type="{{ $isClassic ? 'classic' : 'scheduled' }}">
        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="size-3.5 {{ $iconColor }}" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="{{ $iconPath }}" />
        </svg>
        {{ $label }}
    </span>
@endif
