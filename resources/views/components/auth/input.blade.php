@props(['disabled' => false])

{{-- Text field on the sign-in pages (#592). 16px text keeps iOS from zooming in on focus. --}}
<input @disabled($disabled) {{ $attributes->merge(['class' => 'block w-full h-12 px-3.5 rounded-xl border border-gray-300 text-base text-akluma-navy placeholder:text-gray-400 focus:border-indigo-600 focus:ring-4 focus:ring-indigo-600/15 focus:outline-hidden']) }}>
