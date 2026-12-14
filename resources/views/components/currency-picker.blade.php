{{--
    The searchable currency picker (#643). A button shows the chosen currency; it opens a
    panel with a search box, up to five suggestions (the chosen currency, the currencies of
    the saver's piggy banks newest first, then USD, EUR and GBP) and every listed currency
    sorted by its name in the page language. The behaviour lives in
    resources/js/currency-picker.js.

    It submits the code through a hidden input named $name. Picking fires a bubbling change
    event on that input and dispatches currency-picked with { code, decimals, note }, so the
    page decides what a new currency does (reload, swap the amount fields, switch the
    account's currency).

    align="right" opens the panel leftwards from the button's right edge, for a picker that sits
    at the end of a row, where a left-aligned panel wider than the button would run off a phone.
--}}
@props(['name' => 'currency', 'id' => null, 'selected' => null, 'align' => 'left'])

@php
    $collator = new \Collator(app()->getLocale());
    $currencies = collect(\App\Helpers\CurrencyHelper::codes())
        ->map(fn (string $code) => [
            'code' => $code,
            'name' => \App\Helpers\CurrencyHelper::name($code),
            'decimals' => \App\Helpers\CurrencyHelper::hasDecimalPlaces($code),
            'note' => \App\Helpers\CurrencyHelper::decimalsNote($code) ?? '',
        ])
        ->sort(fn (array $a, array $b) => $collator->compare($a['name'], $b['name']))
        ->values();
    $selected = \App\Helpers\CurrencyHelper::exists($selected) ? $selected : config('app.default_currency');
    // The chosen currency, then the currencies of the saver's own piggy banks, newest first,
    // then USD, EUR and GBP: the first five without repeats.
    $recent = auth()->check()
        ? auth()->user()->piggyBanks()->latest('id')->limit(50)->pluck('currency')->all()
        : [];
    $suggested = collect([$selected, ...$recent, 'USD', 'EUR', 'GBP'])
        ->filter(fn (?string $code) => \App\Helpers\CurrencyHelper::exists($code))
        ->unique()
        ->take(5)
        ->values();
@endphp

<div
    x-data="currencyPicker(@js([
        'currencies' => $currencies,
        'suggested' => $suggested,
        'selected' => $selected,
        'labels' => ['suggested' => __('currency_picker_suggested'), 'all' => __('currency_picker_all')],
    ]))"
    @click.outside="close()"
    @keydown.escape.prevent.stop="close(true)"
    {{ $attributes->class(['relative', 'w-full sm:w-80' => ! $attributes->has('class')]) }}
>
    <input type="hidden" name="{{ $name }}" value="{{ $selected }}" x-ref="input" data-currency-picker-input @if($id) id="{{ $id }}" @endif>

    <button
        type="button"
        x-ref="button"
        @click="toggle()"
        @keydown.arrow-down.prevent="show()"
        aria-haspopup="listbox"
        :aria-expanded="open"
        class="flex w-full items-center justify-between gap-2 rounded-md border border-gray-300 bg-white px-3 py-2 text-start text-gray-900 shadow-xs cursor-pointer focus:border-indigo-500 focus:outline-hidden focus:ring-1 focus:ring-indigo-500"
    >
        <span class="min-w-0 truncate">
            <span class="font-medium" x-text="selected">{{ $selected }}</span>
            <span class="text-gray-600" x-text="currency(selected).name">{{ \App\Helpers\CurrencyHelper::name($selected) }}</span>
        </span>
        <svg class="h-4 w-4 shrink-0 text-gray-500 transition-transform" :class="{ 'rotate-180': open }" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
            <path fill-rule="evenodd" d="M5.23 7.23a.75.75 0 011.06 0L10 10.94l3.71-3.71a.75.75 0 111.06 1.06l-4 4a.75.75 0 01-1.06 0l-4-4a.75.75 0 010-1.06z" clip-rule="evenodd"/>
        </svg>
    </button>

    <div x-show="open" x-cloak class="absolute {{ $align === 'right' ? 'right-0' : 'left-0' }} z-50 mt-1 w-full min-w-64 rounded-md border border-gray-200 bg-white shadow-lg">
        <div class="p-2">
            <input
                type="text"
                x-ref="search"
                x-model="query"
                @keydown.arrow-down.prevent="move(1)"
                @keydown.arrow-up.prevent="move(-1)"
                @keydown.enter.prevent="pickActive()"
                @keydown.tab="close()"
                placeholder="{{ __('currency_picker_search') }}"
                aria-label="{{ __('currency_picker_search') }}"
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
                        :aria-selected="option.code === selected"
                        @click="pick(option.code)"
                        @mouseenter="active = index"
                        :class="active === index ? 'bg-indigo-50' : ''"
                        class="flex w-full items-baseline gap-3 px-3 py-2 text-start text-sm text-gray-900 cursor-pointer"
                    >
                        <span class="w-10 shrink-0 font-medium" x-text="option.code"></span>
                        <span class="min-w-0" :class="option.code === selected ? 'font-semibold' : ''" x-text="option.name"></span>
                    </button>
                </li>
            </template>
            <li x-show="options.length === 0" class="px-3 py-2 text-sm text-gray-500">{{ __('currency_picker_none') }}</li>
        </ul>
    </div>
</div>
