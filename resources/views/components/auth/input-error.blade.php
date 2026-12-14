@props(['messages'])

{{--
    A server error for one field (#592). It disappears as soon as the user types in that
    field again, so it never contradicts the live checklist or a value the user already
    corrected. Place it inside the same wrapper as the field it belongs to.
--}}
@if ($messages)
    <div x-data="{ edited: false }" x-init="$el.parentElement.addEventListener('input', () => edited = true)" x-show="! edited">
        <x-input-error :messages="$messages" {{ $attributes }} />
    </div>
@endif
