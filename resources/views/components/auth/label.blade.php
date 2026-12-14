@props(['value'])

<label {{ $attributes->merge(['class' => 'block text-sm font-semibold text-akluma-navy']) }}>
    {{ $value ?? $slot }}
</label>
