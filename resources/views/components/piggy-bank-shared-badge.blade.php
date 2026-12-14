@props(['iconOnly' => false])

{{--
    Marks a piggy bank that has been shared (#576), for its owner and its members alike.
    Shaped like piggy-bank-type-badge so the two sit side by side, in sky blue so it never
    reads as a status. iconOnly is for tight rows such as the dashboard lists; the word
    stays there for screen readers and as a hover title. Heroicons outline "users".
--}}
@php
    $label = __('piggy_bank_shared_badge');
    $iconPath = 'M15 19.128a9.38 9.38 0 0 0 2.625.372 9.337 9.337 0 0 0 4.121-.952 4.125 4.125 0 0 0-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 0 1 8.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0 1 11.964-3.07M12 6.375a3.375 3.375 0 1 1-6.75 0 3.375 3.375 0 0 1 6.75 0Zm8.25 2.25a2.625 2.625 0 1 1-5.25 0 2.625 2.625 0 0 1 5.25 0Z';
@endphp

@if($iconOnly)
    <span {{ $attributes->merge(['class' => 'inline-flex shrink-0 text-sky-600']) }} title="{{ $label }}" data-piggy-bank-shared>
        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="size-4" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="{{ $iconPath }}" />
        </svg>
        <span class="sr-only">{{ $label }}</span>
    </span>
@else
    <span {{ $attributes->merge(['class' => 'inline-flex shrink-0 items-center gap-1 rounded-full border border-sky-200 bg-sky-50 px-2 py-0.5 text-xs font-medium text-sky-800']) }} data-piggy-bank-shared>
        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="size-3.5 text-sky-600" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="{{ $iconPath }}" />
        </svg>
        {{ $label }}
    </span>
@endif
