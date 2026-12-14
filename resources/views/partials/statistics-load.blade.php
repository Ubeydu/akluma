@php
    use App\Helpers\CurrencyHelper;
    use App\Helpers\MoneyFormatHelper;
    use App\Services\IncomePercentageService;

    /*
     * What active plans ask (#722): one block per currency from SavingLoadService, signed in
     * or the guest example. Each figure is compared with the income declared for its own
     * period (this month with monthly, per week with weekly, next 12 months with yearly), and
     * shows nothing where that income is missing. Guests have no income, so no share, and
     * neither has the blurred example on a locked Statistics page (#951), drawn as a guest's.
     * The markers are data-saving-load-*, never data-statistics-*, so the verification
     * harness keeps reading only the chart cards.
     */
    $incomeShares = app(IncomePercentageService::class);
    $user = $isGuest ? null : auth()->user();
    $figures = ['this_month' => 'months', 'per_week' => 'weeks', 'next_12_months' => 'years'];
@endphp
@if($savingLoad->isNotEmpty())
<section id="saving-load" data-saving-load class="flex flex-col gap-5 rounded-lg border bg-white p-5 shadow-md">
    <div class="flex flex-col gap-1">
        <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
            <h2 class="text-lg font-semibold text-gray-900">{{ $isGuest ? __('saving_load.guest.heading') : __('saving_load.heading') }}</h2>
            @if($isGuest)
                <span class="rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-semibold text-amber-800">{{ __('statistics.guest.example_badge') }}</span>
            @endif
        </div>
        <p class="text-sm text-gray-600">{{ $isGuest ? __('saving_load.guest.intro') : __('saving_load.intro') }}</p>
    </div>

    @foreach($savingLoad as $row)
        <div data-saving-load-currency="{{ $row['currency'] }}" class="flex flex-col gap-2 sm:gap-3 {{ $loop->first ? '' : 'border-t border-gray-100 pt-5' }}">
            <h3 class="text-base font-semibold text-gray-900">{{ CurrencyHelper::name($row['currency']) }} ({{ $row['currency'] }})</h3>

            {{-- A list with label and amount side by side on phones, three tiles from sm up. --}}
            <dl class="flex flex-col divide-y divide-gray-200 rounded-md border border-gray-200 bg-gray-50 sm:grid sm:grid-cols-3 sm:gap-3 sm:divide-y-0 sm:rounded-none sm:border-0 sm:bg-transparent">
                @foreach($figures as $figure => $incomePeriod)
                    @php
                        $share = $user ? $incomeShares->shareFor($user, $row['currency'], $incomePeriod, $row[$figure]) : null;
                    @endphp
                    <div class="flex items-start justify-between gap-3 p-3 sm:flex-col sm:justify-start sm:gap-1 sm:rounded-md sm:border sm:border-gray-200 sm:bg-gray-50 sm:p-4">
                        <dt class="inline-flex items-center gap-1 text-sm text-gray-600">
                            {{ __('saving_load.' . $figure) }}
                            @if($figure === 'per_week')
                                {{-- On phones the bubble opens from its left edge, since the label sits at the card's left --}}
                                <x-info-tooltip icon-class="text-gray-400 hover:text-gray-600"
                                                bubble-class="w-64 px-4 left-0 sm:left-1/2 sm:-translate-x-1/2"
                                                :label="__('saving_load.per_week_info')"
                                                :text="__('saving_load.per_week_tooltip')" />
                            @endif
                        </dt>
                        <dd class="flex flex-col items-end gap-0.5 text-right sm:items-start sm:text-left">
                            <span data-saving-load-figure="{{ $figure }}" class="text-lg font-bold text-gray-900 tabular-nums sm:text-2xl">{{ MoneyFormatHelper::format($row[$figure], $row['currency']) }}</span>
                            @if($share !== null)
                                <span data-saving-load-share="{{ $figure }}" class="text-sm text-gray-600">{{ __('saving_load.share', ['percent' => $incomeShares->percentText($share), 'period' => __('income_period_' . $incomePeriod)]) }}</span>
                            @endif
                        </dd>
                    </div>
                @endforeach
            </dl>

            @foreach($row['yearly_plans'] as $yearlyPlan)
                <p data-saving-load-yearly class="text-sm text-gray-600">{{ __('saving_load.yearly_note', [
                    'name' => $yearlyPlan['name'],
                    'amount' => MoneyFormatHelper::format($yearlyPlan['amount'], $row['currency']),
                    'month' => $yearlyPlan['date']->translatedFormat('F Y'),
                ]) }}</p>
            @endforeach
        </div>
    @endforeach
</section>
@endif
