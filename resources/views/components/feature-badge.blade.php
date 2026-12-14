{{--
    The tier badge on a premium feature (#951): "Early access" until the paid plan launches,
    then "Premium", from App\Enums\Feature. Renders nothing for a free feature. Each call
    site adds its own spacing and layout classes; `as` turns the pill into a button.
--}}
@props(['feature', 'as' => 'span'])

@if($feature->isPremium())
    <{{ $as }} {{ $attributes->class('rounded-full bg-indigo-600 py-0.5 text-xs font-semibold text-white') }}>
        {{ $feature->badge() }}
        {{ $slot }}
    </{{ $as }}>
@endif
