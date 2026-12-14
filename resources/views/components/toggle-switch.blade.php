{{--
    An on/off switch with its label (#680). It reads and writes the Alpine variable named by
    $model, which an ancestor x-data must define, and submits it as 1 or 0 through a hidden
    input called $name, so the server always receives the field. A disabled switch submits
    nothing, which the server reads as "unchanged".
--}}
@props(['name', 'model', 'label', 'disabled' => false])

<div {{ $attributes->merge(['class' => 'flex items-center justify-between gap-3']) }}>
    <span id="{{ $name }}-label" class="text-sm text-gray-800">{{ $label }}</span>
    <input type="hidden" name="{{ $name }}" :value="{{ $model }} ? 1 : 0" @disabled($disabled)>
    <button type="button"
            role="switch"
            aria-labelledby="{{ $name }}-label"
            :aria-checked="{{ $model }} ? 'true' : 'false'"
            @click="{{ $model }} = !{{ $model }}"
            :class="{{ $model }} ? 'bg-indigo-600' : 'bg-gray-200'"
            class="relative inline-flex h-6 w-11 shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 focus:outline-hidden focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60"
            @disabled($disabled)>
        <span aria-hidden="true"
              :class="{{ $model }} ? 'translate-x-5' : 'translate-x-0'"
              class="pointer-events-none inline-block h-5 w-5 rounded-full bg-white shadow-sm transition duration-200"></span>
    </button>
</div>
