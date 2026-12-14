{{--
    Page-wide figure chips: statistics.js hides the matching bars, hover lines, table columns
    and notes at once, then saves the choice in the background (a guest's choice is not
    saved). The last chip left on cannot be switched off.
--}}
<div data-statistics-series
     data-save-url="{{ $isGuest ? '' : localizedRoute('localized.statistics.series') }}"
     role="group"
     aria-label="{{ __('statistics.legend.label') }}"
     class="flex flex-wrap gap-2">
    @foreach(['in' => 'bg-indigo-600', 'out' => 'bg-orange-600', 'closed' => 'bg-gray-400', 'net' => 'bg-emerald-800'] as $series => $swatch)
        <button type="button"
                data-series-chip="{{ $series }}"
                aria-pressed="{{ in_array($series, $hiddenSeries) ? 'false' : 'true' }}"
                class="group inline-flex min-h-11 items-center gap-2 rounded-full border px-4 text-sm cursor-pointer border-gray-300 bg-white text-gray-800 aria-pressed:border-gray-800 aria-[pressed=false]:text-gray-400 aria-[pressed=false]:line-through">
            <span class="h-3 w-3 rounded-sm {{ $swatch }} group-aria-[pressed=false]:opacity-30"></span>
            {{ __('statistics.legend.' . $series) }}
        </button>
    @endforeach
</div>
