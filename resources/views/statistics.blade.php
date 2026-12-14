@php
    use App\Enums\StatisticsPeriod;
    use App\Helpers\CurrencyHelper;
    use App\Helpers\MoneyFormatHelper;

    /*
     * Signed amounts for the chart's hover box. Put in can be negative for one period, when a
     * saving ticked before #467 is unticked later, so it is printed with its sign rather
     * than hidden. U+2212 is the minus sign, not a hyphen.
     */
    $signedIn = fn (float $amount, string $currency) => ($amount > 0 ? '+' : ($amount < 0 ? '−' : ''))
        . MoneyFormatHelper::format(abs($amount), $currency);
    $signedOut = fn (float $amount, string $currency) => ($amount > 0 ? '−' : '')
        . MoneyFormatHelper::format($amount, $currency);
    /*
     * The bars one chart draws, with their labels and tooltip amounts formatted here so the
     * chart uses the app's own currency rules. The figures are StatisticsService's, untouched.
     */
    $userNow = \App\Helpers\TimezoneHelper::localNow(auth()->user()?->timezone);
    $chartBars = fn (array $chart, StatisticsPeriod $period) => array_map(fn (array $bucket) => [
        'start' => $bucket['start']->toDateString(),
        'in' => $bucket['in'],
        'out' => $bucket['out'],
        'net' => $bucket['net'],
        'closed' => $bucket['closed'],
        'closed_count' => $bucket['closed_count'],
        // A period that has not started yet gets no net point, and phones leave it out.
        'future' => $bucket['start']->gt($userNow),
        'label' => match ($period) {
            StatisticsPeriod::Week => $bucket['start']->translatedFormat('j M'),
            StatisticsPeriod::Month => $bucket['start']->translatedFormat('M'),
            StatisticsPeriod::Year => $bucket['start']->format('Y'),
        },
        'title' => match ($period) {
            StatisticsPeriod::Week => $bucket['start']->translatedFormat('j M') . ' – ' . $bucket['start']->copy()->addDays(6)->translatedFormat('j M Y'),
            StatisticsPeriod::Month => $bucket['start']->translatedFormat('F Y'),
            StatisticsPeriod::Year => $bucket['start']->format('Y'),
        },
        'formatted' => [
            'in' => $signedIn($bucket['in'], $chart['currency']),
            'out' => $signedOut($bucket['out'], $chart['currency']),
            'closed' => MoneyFormatHelper::format($bucket['closed'], $chart['currency']),
            'net' => $bucket['net'] > 0
                ? '▲ +' . MoneyFormatHelper::format($bucket['net'], $chart['currency'])
                : ($bucket['net'] < 0 ? '▼ −' . MoneyFormatHelper::format(abs($bucket['net']), $chart['currency']) : MoneyFormatHelper::format(0, $chart['currency'])),
        ],
    ], $chart['buckets']);
@endphp

{{-- Guests get the indexed page: its title, description and H1 target a search keyword per locale (#657). --}}
@if($isGuest)
    @section('title', __('statistics.seo.title'))
    @section('meta_description', __('statistics.seo.meta_description'))
    @section('og_title', __('statistics.seo.title'))
    @section('og_description', __('statistics.seo.meta_description'))
@else
    @section('title', __('Statistics') . ' - ' . __('app_name'))
@endif

<x-app-layout>
    <x-slot name="header">
        @if($isGuest)
            <div class="flex flex-col gap-4 py-2 lg:flex-row lg:items-center lg:justify-between">
                <h1 class="max-w-3xl text-3xl font-bold leading-tight text-gray-900">{{ __('statistics.seo.heading') }}</h1>
                <div class="flex flex-col items-start gap-1 lg:shrink-0 lg:flex-row-reverse lg:items-center lg:gap-6">
                    <a href="{{ localizedRoute('localized.register') }}"
                       class="inline-flex min-h-11 items-center justify-center rounded-md bg-blue-600 px-5 text-base font-semibold text-white hover:bg-blue-700">
                        {{ __('statistics.guest.cta') }}
                    </a>
                    {{-- A way to Premium's plans for a guest, smaller than the sign-up (#1031): under it on phones, to its left on desktop. --}}
                    <x-premium.offer weight="link" class="lg:self-auto" />
                </div>
            </div>
        @else
            <h1 class="font-semibold text-xl text-gray-900 leading-tight">
                {{ __('Statistics') }}
            </h1>
        @endif
    </x-slot>

    <div class="py-4 px-4">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 flex flex-col gap-5">

            {{--
                The Premium notice opens the page, for guests and signed-in users alike, while Statistics
                is premium (#951). A user with Premium reads that it is included instead (#1031).
            --}}
            @if(\App\Enums\Feature::Statistics->isPremium())
                <div class="flex flex-col sm:flex-row sm:items-center gap-2 sm:gap-3 rounded-lg border border-indigo-200 bg-indigo-50 px-4 py-3 text-sm text-indigo-800">
                    @if(\App\Helpers\PremiumHelper::includes(auth()->user()))
                        <x-premium.included :feature="\App\Enums\Feature::Statistics" />
                    @else
                        <x-feature-badge :feature="\App\Enums\Feature::Statistics" class="self-start sm:self-auto px-2" />
                        <span>{{ \App\Enums\Feature::Statistics->note() }}</span>
                    @endif
                </div>
            @endif

            @if($statisticsLocked ?? false)
                {{--
                    Without access (#951): what the user can still use, then the reason over the guest
                    examples of what is locked, blurred and out of reach. The example saving load keeps
                    id="saving-load", so the step 3 link lands on it. The hidden chips tell
                    statistics.js which bars to draw. The user's own figures never reach this page.
                --}}
                @include('partials.statistics-load')

                <div class="relative">
                    <div class="flex flex-col gap-5 blur-sm select-none pointer-events-none" aria-hidden="true" inert>
                        @if($savingLoadLocked)
                            @include('partials.statistics-load', ['isGuest' => true, 'savingLoad' => $savingLoadPreview])
                        @endif
                        <div hidden>@include('partials.statistics-chips', ['isGuest' => true])</div>
                        @foreach($charts as $chart)
                            <section class="flex flex-col gap-4 rounded-lg border bg-white p-5 shadow-md" data-statistics-currency="{{ $chart['currency'] }}">
                                @include('partials.statistics-figures', ['part' => 'headline'])
                                <div class="relative h-64">
                                    <canvas data-statistics-chart
                                            data-label-in="{{ __('statistics.legend.in') }}"
                                            data-label-out="{{ __('statistics.legend.out') }}"
                                            data-label-closed="{{ __('statistics.legend.closed') }}"
                                            data-label-net="{{ __('statistics.legend.net') }}"></canvas>
                                </div>
                                <script type="application/json" data-statistics-buckets>@json($chartBars($chart, $period))</script>
                            </section>
                        @endforeach
                    </div>
                    <section data-feature-locked class="absolute inset-x-4 top-8 flex flex-col gap-2 rounded-lg border-2 border-indigo-600 bg-white p-5 shadow-lg shadow-indigo-200 sm:inset-x-auto sm:left-1/2 sm:w-96 sm:-translate-x-1/2">
                        <h2 class="text-lg font-semibold text-gray-900">{{ __('features.statistics.locked.title') }}</h2>
                        @if($savingLoadLocked)
                            <p class="text-sm text-gray-600">{{ __('features.saving_load.locked.text') }}</p>
                        @endif
                        <p class="text-sm text-gray-600">{{ __($savingLoadLocked ? 'features.statistics.locked.text_also' : 'features.statistics.locked.text') }}</p>
                        {{-- The strong call to action (#1031, board "Statistics · free · B"). --}}
                        <x-premium.offer weight="strong" class="mt-2" />
                    </section>
                </div>
            @elseif(! $isGuest && $hasNoPiggyBanks)
                <x-empty-state
                    :title="__('statistics.empty.no_piggy_banks.title')"
                    :message="__('statistics.empty.no_piggy_banks.message')"
                    :buttonText="__('Create Piggy Bank')"
                    buttonLink="{{ localizedRoute('localized.create-piggy-bank.choose-type') }}"
                />
            @else
                {{-- What active plans ask (#722): above the toolbar because none of its controls apply to it. --}}
                @include('partials.statistics-load')

                @unless($isGuest)
                    {{-- One toolbar for every card: period, year and piggy banks, then the figure chips. --}}
                    <div class="flex flex-col gap-4 rounded-lg border bg-white p-4 shadow-md">
                    <form method="POST"
                          action="{{ localizedRoute('localized.statistics.preferences') }}"
                          class="flex flex-wrap items-end gap-4">
                        @csrf
                        @method('PATCH')
                        {{-- The year dropdown submits without a button. A clicked period button sends its own value after this one, and PHP keeps the last. --}}
                        <input type="hidden" name="period" value="{{ $period->value }}">

                        <div class="flex flex-col gap-1.5 w-full sm:w-auto">
                            <span class="text-sm text-gray-600">{{ __('statistics.show_by') }}</span>
                            <div role="group" aria-label="{{ __('statistics.show_by') }}" class="grid grid-cols-3 sm:flex overflow-hidden rounded-md border border-gray-300">
                                @foreach(StatisticsPeriod::cases() as $eachPeriod)
                                    <button type="submit"
                                            name="period"
                                            value="{{ $eachPeriod->value }}"
                                            aria-pressed="{{ $period === $eachPeriod ? 'true' : 'false' }}"
                                            class="min-h-11 px-4 text-sm cursor-pointer {{ $period === $eachPeriod ? 'bg-gray-800 text-white' : 'bg-white text-gray-700 hover:bg-gray-50' }} {{ ! $loop->first ? 'border-l border-gray-300' : '' }}">
                                        {{ __('statistics.period.' . $eachPeriod->value) }}
                                    </button>
                                @endforeach
                            </div>
                        </div>

                        @if($period === StatisticsPeriod::Month)
                            <div class="flex flex-col gap-1.5">
                                <label for="statistics-year" class="text-sm text-gray-600">{{ __('statistics.year') }}</label>
                                <select id="statistics-year"
                                        name="year"
                                        onchange="this.form.submit()"
                                        class="min-h-11 rounded-md border-gray-300 text-sm">
                                    @foreach($years as $eachYear)
                                        <option value="{{ $eachYear }}" @selected($eachYear === $year)>{{ $eachYear }}</option>
                                    @endforeach
                                </select>
                            </div>
                        @endif

                        <div class="relative flex flex-col gap-1.5 grow sm:grow-0"
                             x-data="{ open: false }"
                             @click.outside="open = false"
                             @keydown.escape.window="open = false">
                            <span class="text-sm text-gray-600">{{ __('statistics.piggy_banks') }}</span>
                            <button type="button"
                                    @click="open = ! open"
                                    :aria-expanded="open.toString()"
                                    class="min-h-11 flex items-center justify-between gap-3 rounded-md border border-gray-300 bg-white px-3 text-sm text-gray-900 cursor-pointer">
                                {{ count($selectedIds) === $piggyBankCount
                                    ? __('statistics.filter.all', ['count' => $piggyBankCount])
                                    : __('statistics.filter.some', ['selected' => count($selectedIds), 'total' => $piggyBankCount]) }}
                                <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.23 7.23a.75.75 0 011.06 0L10 10.94l3.71-3.71a.75.75 0 111.06 1.06l-4 4a.75.75 0 01-1.06 0l-4-4a.75.75 0 010-1.06z" clip-rule="evenodd"/></svg>
                            </button>

                            <div x-show="open"
                                 x-cloak
                                 x-ref="panel"
                                 class="absolute right-0 sm:right-auto sm:left-0 top-full z-20 mt-2 w-80 max-w-[calc(100vw-2rem)] rounded-lg border bg-white py-2 shadow-lg">
                                <div class="max-h-56 sm:max-h-96 overflow-y-auto">
                                    @foreach($piggyBankGroups as $status => $group)
                                        @continue($group->isEmpty())
                                        <div class="{{ ! $loop->first ? 'mt-1 border-t border-gray-100 pt-1' : '' }}">
                                            <label class="flex min-h-11 items-center justify-between gap-3 px-4 cursor-pointer">
                                                <span class="flex items-center gap-3 text-xs font-semibold uppercase tracking-wide text-gray-700">
                                                    <input type="checkbox"
                                                           class="h-4 w-4 rounded border-gray-300 text-indigo-600"
                                                           @checked($group->every(fn ($piggyBank) => in_array($piggyBank->id, $selectedIds)))
                                                           @change="$refs.panel.querySelectorAll('[data-group={{ $status }}]').forEach(box => box.checked = $event.target.checked)">
                                                    {{ __($status) }}
                                                </span>
                                                <span class="text-xs text-gray-500">{{ $group->count() }}</span>
                                            </label>
                                            @foreach($group as $piggyBank)
                                                <label class="flex min-h-11 items-center gap-3 pl-11 pr-4 text-sm text-gray-900 cursor-pointer">
                                                    <input type="checkbox"
                                                           name="piggy_banks[]"
                                                           value="{{ $piggyBank->id }}"
                                                           data-group="{{ $status }}"
                                                           class="h-4 w-4 rounded border-gray-300 text-indigo-600"
                                                           @checked(in_array($piggyBank->id, $selectedIds))>
                                                    <span class="min-w-0 truncate">{{ $piggyBank->name }}</span>
                                                    <span class="text-xs text-gray-500">{{ $piggyBank->currency }}</span>
                                                    @if($piggyBank->status === 'paused')
                                                        <span class="ml-auto rounded-full bg-amber-100 px-2 py-0.5 text-xs text-amber-800">{{ __('paused') }}</span>
                                                    @endif
                                                </label>
                                            @endforeach
                                        </div>
                                    @endforeach
                                </div>
                                <div class="mt-2 flex items-center justify-between gap-3 border-t border-gray-200 px-4 pt-3">
                                    <button type="button"
                                            @click="$refs.panel.querySelectorAll('input[type=checkbox]').forEach(box => box.checked = true)"
                                            class="text-sm text-indigo-600 hover:text-indigo-800 cursor-pointer">
                                        {{ __('statistics.filter.select_all') }}
                                    </button>
                                    <button type="submit"
                                            name="period"
                                            value="{{ $period->value }}"
                                            class="min-h-11 rounded-md bg-blue-600 px-4 text-sm font-semibold text-white hover:bg-blue-700 cursor-pointer">
                                        {{ __('statistics.filter.show') }}
                                    </button>
                                </div>
                            </div>
                        </div>
                    </form>
                        @if($charts->isNotEmpty())
                            <div class="border-t border-gray-100 pt-4">
                                @include('partials.statistics-chips')
                            </div>
                        @endif
                    </div>
                @endunless

                @if($charts->isEmpty())
                    <div class="rounded-lg border-2 border-dashed p-6 text-center">
                        <h2 class="text-xl font-bold">{{ __('statistics.empty.no_movement.title') }}</h2>
                        <p class="mt-2 text-gray-600">{{ __('statistics.empty.no_movement.message') }}</p>
                    </div>
                @endif

                @foreach($charts as $chart)
                    {{-- The data-statistics-* markers let dev-notes/statistics-verification read the printed figures. --}}
                    <section class="flex flex-col gap-4 rounded-lg border bg-white p-5 shadow-md" data-statistics-currency="{{ $chart['currency'] }}">
                        <div class="flex flex-wrap items-center gap-3">
                            <h2 class="text-lg font-semibold text-gray-900">
                                {{ CurrencyHelper::name($chart['currency']) }} ({{ $chart['currency'] }})
                            </h2>
                            @if($isGuest)
                                <span class="rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-semibold text-amber-800">{{ __('statistics.guest.example_badge') }}</span>
                            @endif
                        </div>

                        @include('partials.statistics-figures', ['part' => 'headline'])

                        @if($isGuest)
                            {{-- A guest's one card holds its own controls, so the net and the chart reach the first screen. The period switches through the address; nothing is saved. --}}
                            <div role="group" aria-label="{{ __('statistics.show_by') }}" class="grid grid-cols-3 overflow-hidden rounded-md border border-gray-300 sm:flex sm:self-start">
                                @foreach(StatisticsPeriod::cases() as $eachPeriod)
                                    <a href="{{ localizedRoute('localized.statistics', $eachPeriod === StatisticsPeriod::Month ? [] : ['period' => $eachPeriod->value]) }}"
                                       aria-current="{{ $period === $eachPeriod ? 'true' : 'false' }}"
                                       class="flex min-h-11 items-center justify-center px-4 text-sm {{ $period === $eachPeriod ? 'bg-gray-800 text-white' : 'bg-white text-gray-700 hover:bg-gray-50' }} {{ ! $loop->first ? 'border-l border-gray-300' : '' }}">
                                        {{ __('statistics.period.' . $eachPeriod->value) }}
                                    </a>
                                @endforeach
                            </div>
                            @include('partials.statistics-chips')
                        @endif

                        @include('partials.statistics-figures', ['part' => 'table'])

                        <div class="relative h-64">
                            <canvas data-statistics-chart
                                    role="img"
                                    aria-label="{{ __('statistics.chart_label', ['currency' => $chart['currency']]) }}"
                                    data-label-in="{{ __('statistics.legend.in') }}"
                                    data-label-out="{{ __('statistics.legend.out') }}"
                                    data-label-closed="{{ __('statistics.legend.closed') }}"
                                    data-label-net="{{ __('statistics.legend.net') }}"></canvas>
                        </div>
                        <div class="flex flex-col gap-1.5 text-xs text-gray-600">
                            <span data-series="net" @if(in_array('net', $hiddenSeries)) hidden @endif class="flex items-center gap-2">
                                <span class="w-5 border-t-2 border-emerald-800"></span>{{ __('statistics.net.note') }}
                            </span>
                            <span data-series="closed" @if(in_array('closed', $hiddenSeries)) hidden @endif>{{ __('statistics.legend.closed_note') }}</span>
                        </div>
                        <script type="application/json" data-statistics-buckets>@json($chartBars($chart, $period))</script>
                    </section>
                @endforeach
            @endif

            @if($isGuest)
                <div class="grid gap-5 md:grid-cols-3">
                    @foreach(['automatic', 'currencies', 'choose'] as $point)
                        <div class="flex flex-col gap-2 rounded-lg border bg-white p-5">
                            <h2 class="text-base font-semibold text-gray-900">{{ __('statistics.guest.point.' . $point . '.title') }}</h2>
                            <p class="text-gray-600">{{ __('statistics.guest.point.' . $point . '.text') }}</p>
                        </div>
                    @endforeach
                </div>
            @endif

            @if($isGuest)
                <div class="flex flex-col gap-4 rounded-lg bg-akluma-navy p-8 text-white sm:flex-row sm:items-center sm:justify-between">
                    <div class="flex flex-col gap-1">
                        <h2 class="text-xl font-semibold">{{ __('statistics.guest.cta_title') }}</h2>
                        <p class="text-indigo-100">{{ __('statistics.guest.cta_text') }}</p>
                    </div>
                    <a href="{{ localizedRoute('localized.register') }}"
                       class="inline-flex min-h-11 items-center justify-center self-start rounded-md bg-white px-5 font-semibold text-akluma-navy hover:bg-indigo-50 sm:self-auto">
                        {{ __('statistics.guest.cta') }}
                    </a>
                </div>
            @endif

            {{-- What this page counts of shared piggy banks (#576), at the foot of the page --}}
            @if(! $isGuest && ($showSharedNote ?? false))
                @include('partials.shared-piggy-banks-note', ['noteKey' => 'statistics'])
            @endif

        </div>
    </div>

    @vite(['resources/js/statistics.js'])
</x-app-layout>
