{{--
    The searchable time zone picker on the Profile page (#495), built like the currency
    picker (#643). A button shows the chosen zone as city and offset; it opens a panel with
    a search box, the suggestions and every zone sorted by city in the page language. Each
    row shows the city, the country, the offset and the time there now. The behaviour lives
    in resources/js/timezone-picker.js.

    It submits the identifier through a hidden input named $name. Picking dispatches
    timezone-picked with the whole option ({ id, city, country, offset, time }), and a
    timezone-picker-set window event with { id } moves the selection from outside (Cancel,
    the device hint's button). Nothing is saved on pick: the form around it decides that.
    On start it dispatches timezone-device with the device's zone, or null.
--}}
@props(['name' => 'timezone', 'id' => null, 'selected'])

@php
    $timezones = \App\Helpers\TimezoneHelper::pickerOptions($selected);
@endphp

<div
    x-data="timezonePicker(@js([
        'timezones' => $timezones,
        'aliases' => \App\Helpers\TimezoneHelper::aliasMap(),
        'suggested' => [$selected],
        'selected' => $selected,
        'labels' => ['suggested' => __('timezone_picker_suggested'), 'all' => __('timezone_picker_all'), 'device' => __('timezone_picker_this_device')],
    ]))"
    @click.outside="close()"
    @keydown.escape.prevent.stop="close(true)"
    @timezone-picker-set.window="pick($event.detail.id, false)"
    {{ $attributes->class(['relative', 'w-full sm:w-80' => ! $attributes->has('class')]) }}
>
    <input type="hidden" name="{{ $name }}" value="{{ $selected }}" x-ref="input">

    <button
        type="button"
        x-ref="button"
        @if($id) id="{{ $id }}" @endif
        @click="toggle()"
        @keydown.arrow-down.prevent="show()"
        aria-haspopup="listbox"
        :aria-expanded="open"
        class="flex w-full items-center justify-between gap-2 rounded-md border border-gray-300 bg-white px-3 py-2 text-start text-gray-900 shadow-xs cursor-pointer focus:border-indigo-500 focus:outline-hidden focus:ring-1 focus:ring-indigo-500"
    >
        <span class="min-w-0 truncate">
            <span class="font-medium" x-text="timezone(selected).city"></span>
            <span class="text-gray-600" x-text="timezone(selected).offset"></span>
        </span>
        <svg class="h-4 w-4 shrink-0 text-gray-500 transition-transform" :class="{ 'rotate-180': open }" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
            <path fill-rule="evenodd" d="M5.23 7.23a.75.75 0 011.06 0L10 10.94l3.71-3.71a.75.75 0 111.06 1.06l-4 4a.75.75 0 01-1.06 0l-4-4a.75.75 0 010-1.06z" clip-rule="evenodd"/>
        </svg>
    </button>

    <div x-show="open" x-cloak class="absolute left-0 z-50 mt-1 w-full min-w-64 rounded-md border border-gray-200 bg-white shadow-lg">
        <div class="p-2">
            <input
                type="text"
                x-ref="search"
                x-model="query"
                @keydown.arrow-down.prevent="move(1)"
                @keydown.arrow-up.prevent="move(-1)"
                @keydown.enter.prevent="pickActive()"
                @keydown.tab="close()"
                placeholder="{{ __('timezone_picker_search') }}"
                aria-label="{{ __('timezone_picker_search') }}"
                autocomplete="off"
                class="block w-full rounded-md border-gray-300 text-sm focus:border-indigo-500 focus:ring-indigo-500"
            >
        </div>

        <ul role="listbox" x-ref="list" class="max-h-64 overflow-y-auto pb-1">
            <template x-for="(option, index) in options" :key="option.key">
                <li role="none">
                    <div x-show="headerAt(index)" x-text="headerAt(index)" class="px-3 pt-3 pb-1 text-xs font-semibold text-gray-500"></div>
                    <button
                        type="button"
                        role="option"
                        tabindex="-1"
                        :data-index="index"
                        :aria-selected="option.id === selected"
                        @click="pick(option.id)"
                        @mouseenter="active = index"
                        :class="active === index ? 'bg-indigo-50' : ''"
                        class="flex w-full items-baseline justify-between gap-3 px-3 py-2 text-start text-sm text-gray-900 cursor-pointer"
                    >
                        <span class="min-w-0">
                            <span :class="option.id === selected ? 'font-semibold' : ''" x-text="option.city"></span>
                            <span class="text-gray-600" x-text="countryOf(option)"></span>
                        </span>
                        <span class="shrink-0 whitespace-nowrap text-gray-600" x-text="option.offset + ' · ' + option.time"></span>
                    </button>
                </li>
            </template>
            <li x-show="options.length === 0" class="px-3 py-2 text-sm text-gray-500">{{ __('timezone_picker_none') }}</li>
        </ul>
    </div>
</div>
