@php
    use App\Enums\StatisticsPeriod;
    use App\Helpers\MoneyFormatHelper;

    /*
     * The figures above one currency's chart, in two parts ($part): the net headline, and a
     * small table with one row per period (the current one, the one before, and the chart's
     * whole range) and one column per figure. Headers carry the words and cells only amounts, so the layout holds
     * in every language. A figure the user switched off (the chips) hides everything marked
     * with its data-series, which statistics.js toggles. Put in can be negative for one
     * period, when a saving ticked before #467 is unticked later, so it keeps its sign.
     * U+2212 is the minus sign. The net carries ▲ or ▼ so its sign never rests on colour.
     * The month view of an earlier year shows only that year: the current and previous
     * months belong to today, so they would read as months of the year on screen.
     * $years[0] is the current year; guests have no $years and always see the current year.
     */
    $money = fn (float $amount) => MoneyFormatHelper::format(abs($amount), $chart['currency']);
    $net = fn (float $amount) => $amount > 0 ? '▲ +' . $money($amount) : ($amount < 0 ? '▼ −' . $money($amount) : $money($amount));
    $netColor = fn (float $amount) => $amount > 0 ? 'text-emerald-700' : ($amount < 0 ? 'text-rose-700' : 'text-gray-700');
    $cell = fn (string $series, array $sums) => match ($series) {
        'in' => ($sums['in'] > 0 ? '+' : ($sums['in'] < 0 ? '−' : '')) . $money($sums['in']),
        'out' => ($sums['out'] > 0 ? '−' : '') . $money($sums['out']),
        'closed' => $sums['closed_count'] > 0 ? $money($sums['closed']) . ' (' . $sums['closed_count'] . ')' : '—',
        'net' => $net($sums['net']),
    };
    $pastYear = $period === StatisticsPeriod::Month && isset($years) && $year !== $years[0];
    $rows = [
        'current' => [__('statistics.row.current.' . $period->value), $chart['current']],
        'previous' => [__('statistics.row.previous.' . $period->value), $chart['previous']],
        'range' => [__('statistics.row.range.' . $period->value, ['year' => $year]), $chart['totals']],
    ];
    if ($pastYear) {
        $rows = ['range' => $rows['range']];
    }
    $netHidden = in_array('net', $hiddenSeries);
@endphp
@if($part === 'headline')
<div data-series="net" @if($netHidden) hidden @endif class="flex flex-col gap-1">
    @if($pastYear)
        <span class="text-sm text-gray-500">{{ $rows['range'][0] }}</span>
        <span data-statistics-net="range" class="text-3xl font-bold leading-tight tabular-nums {{ $netColor($chart['totals']['net']) }}">{{ $net($chart['totals']['net']) }}</span>
    @else
        <span class="text-sm text-gray-500">{{ __('statistics.net.headline.' . $period->value) }}</span>
        <span data-statistics-net="current" class="text-3xl font-bold leading-tight tabular-nums {{ $netColor($chart['current']['net']) }}">{{ $net($chart['current']['net']) }}</span>
        {{-- Each period and its amount stay together and wrap as one unit, so a phone shows them on two tidy lines. --}}
        <div class="flex flex-wrap gap-x-5 gap-y-1 text-sm text-gray-600 tabular-nums">
            <span class="whitespace-nowrap">{{ $rows['previous'][0] }} <span data-statistics-net="previous" class="font-medium {{ $netColor($chart['previous']['net']) }}">{{ $net($chart['previous']['net']) }}</span></span>
            <span class="whitespace-nowrap">{{ $rows['range'][0] }} <span data-statistics-net="range" class="font-medium {{ $netColor($chart['totals']['net']) }}">{{ $net($chart['totals']['net']) }}</span></span>
        </div>
    @endif
</div>
@else
<div class="overflow-x-auto">
    <table class="w-full text-sm text-gray-900">
        <thead>
            <tr class="border-b border-gray-200 text-gray-600">
                <th scope="col" class="py-2 pr-3 text-left font-normal"><span class="sr-only">{{ __('statistics.row.period') }}</span></th>
                @foreach(['in', 'out', 'closed'] as $series)
                    <th scope="col" data-series="{{ $series }}" @if(in_array($series, $hiddenSeries)) hidden @endif class="py-2 pl-3 text-right align-bottom font-normal">
                        {{ __('statistics.legend.' . $series) }}
                    </th>
                @endforeach
                {{-- No Net column on phones: the headline carries the net there. --}}
                <th scope="col" data-series="net" @if($netHidden) hidden @endif class="hidden sm:table-cell py-2 pl-3 text-right align-bottom font-semibold text-gray-900">
                    {{ __('statistics.legend.net') }}
                </th>
            </tr>
        </thead>
        <tbody>
            @foreach($rows as $line => [$label, $sums])
                <tr data-statistics-line="{{ $line }}" class="{{ $line === 'range' ? 'border-t border-gray-200 text-gray-600' : '' }}">
                    <th scope="row" class="py-1.5 pr-3 text-left font-medium {{ $line === 'current' ? 'text-gray-900' : 'text-gray-600' }}">{{ $label }}</th>
                    @foreach(['in', 'out', 'closed'] as $series)
                        <td data-series="{{ $series }}" @if(in_array($series, $hiddenSeries)) hidden @endif class="py-1.5 pl-3 text-right tabular-nums whitespace-nowrap">{{ $cell($series, $sums) }}</td>
                    @endforeach
                    <td data-series="net" @if($netHidden) hidden @endif class="hidden sm:table-cell py-1.5 pl-3 text-right tabular-nums whitespace-nowrap font-semibold {{ $netColor($sums['net']) }}">{{ $cell('net', $sums) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
@endif
