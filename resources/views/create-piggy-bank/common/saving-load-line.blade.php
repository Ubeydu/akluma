{{--
    What the user's active plans in this currency already ask this month (#722), above the
    step 3 options of both scheduled strategies. It sits outside the container the step 3
    scripts rewrite, so a recalculation never removes it. $savingLoadLine is null when there
    is nothing to say; see PiggyBankCreateController::savingLoadLine(). Locked (#951), the
    amount is a lock and a blurred row of zeros in the currency's format, never the real
    figure, under the tier badge, with a line saying why and a link to the locked page.
--}}
@if($savingLoadLine)
    @php
        $amountHtml = $savingLoadLine['locked']
            ? '<span class="inline-flex items-center gap-1 whitespace-nowrap align-bottom"><svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" class="size-4 shrink-0 text-indigo-600" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 1 0-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H6.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25Z" /></svg>'
              . '<span class="select-none font-semibold text-gray-900 blur-sm" aria-hidden="true">' . e(preg_replace('/\d/', '0', \App\Helpers\MoneyFormatHelper::format(100, $savingLoadLine['currency']))) . '</span><span class="sr-only">' . e(__('feature_hidden_amount')) . '</span></span>'
            : '<span class="font-semibold text-gray-900">' . e(\App\Helpers\MoneyFormatHelper::format($savingLoadLine['amount'], $savingLoadLine['currency'])) . '</span>';
    @endphp
    @if($savingLoadLine['locked'])
        {{-- The badge on top, then the sentence, then the link, as on the Statistics banner --}}
        <div data-saving-load-line class="mb-6 flex flex-col items-start gap-2 rounded-lg border border-gray-200 bg-gray-50 px-4 py-3 text-sm text-gray-700">
            <x-feature-badge :feature="\App\Enums\Feature::SavingLoad" class="px-2" />
            <p>
                {!! __('saving_load.step3_line', [
                    'currency' => e($savingLoadLine['currency']),
                    'amount' => $amountHtml,
                ]) !!}
                {{ __('saving_load.step3_locked_note') }}
            </p>
            <a href="{{ localizedRoute('localized.statistics') }}#saving-load" class="font-medium text-indigo-600 underline hover:text-indigo-800">{{ __('saving_load.step3_locked_link') }}</a>
        </div>
    @else
        <p data-saving-load-line class="mb-6 rounded-lg border border-gray-200 bg-gray-50 px-4 py-3 text-sm text-gray-700">
            {!! __('saving_load.step3_line', [
                'currency' => e($savingLoadLine['currency']),
                'amount' => $amountHtml,
            ]) !!}
            <a href="{{ localizedRoute('localized.statistics') }}#saving-load" class="font-medium text-indigo-600 underline hover:text-indigo-800">{{ __('saving_load.step3_link') }}</a>
        </p>
    @endif
@endif
