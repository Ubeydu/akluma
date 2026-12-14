@props(['piggyBank', 'newPiggyBankId' => null, 'newPiggyBankCreatedTime' => null])

<a href="{{ localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]) }}" class="block text-current hover:no-underline">
    <div class="p-5 border rounded-lg shadow-md bg-white hover:bg-gray-50 transition-all duration-300 piggy-bank-card"
         data-piggy-bank-id="{{ $piggyBank->id }}"
         data-new-piggy-bank-id="{{ $newPiggyBankId }}"
         data-new-piggy-bank-time="{{ $newPiggyBankCreatedTime }}">

        {{--
            The title column needs min-w-0 or a long name pushes the status badge onto its
            own line: a flex item's automatic minimum is its min-content width, and the
            truncate on the h3 makes that the whole untruncated name. See
            dev-notes/codebase-notes/tap-affordance-and-row-layout.md for the same pairing
            on the dashboard rows.
        --}}
        <div class="flex items-start mb-4">

            <div class="mr-4 w-16 h-16 shrink-0">
                <img src="{{ asset($piggyBank->preview_image) }}" alt="{{ $piggyBank->name }}" class="w-full h-full object-cover rounded-lg shadow-xs">
            </div>

            <div class="flex-1 min-w-0">
                <h3 class="text-lg font-bold text-gray-900 mb-0.5 truncate">{{ $piggyBank->name }}</h3>
                <div class="flex flex-wrap items-center gap-1">
                    <x-piggy-bank-type-badge :type="$piggyBank->type" class="mr-1" />
                    @if($piggyBank->isShared())
                        <x-piggy-bank-shared-badge class="mr-1" />
                    @endif
                    @env(['local', 'staging'])
                        <span class="text-sm text-gray-500">{{ __('piggy_bank_ID') }} {{ $piggyBank->id }}</span>
                    @endenv
                    @if($piggyBank->vault_id)
                        @env(['local', 'staging'])
                            <span class="text-sm text-gray-500">•</span>
                        @endenv
                        <span class="text-sm text-gray-500">{{ __('Vault') }}: {{ Str::limit($piggyBank->vault->name, 15) }}</span>
                    @endif
                </div>

            </div>

            <div class="ml-2 shrink-0">
                @php
                    $statusColors = [
                        'active' => 'bg-green-100 text-green-800',
                        'paused' => 'bg-yellow-100 text-yellow-800',
                        'done' => 'bg-blue-100 text-blue-800',
                        'cancelled' => 'bg-red-100 text-red-800'
                    ];
                    $statusColor = $statusColors[$piggyBank->status] ?? 'bg-gray-100 text-gray-800';
                @endphp
                <span class="inline-flex px-2.5 py-0.5 rounded-full text-xs font-medium {{ $statusColor }}">
                    {{ __(strtolower($piggyBank->status)) }}
                </span>
            </div>
        </div>

        @if(! $piggyBank->isClassic() || $piggyBank->hasTarget())
            {{--
                Progress towards the goal (#584), the same for a scheduled piggy bank and a
                classic one with a target: the bar, the saved amount with its percentage on
                the left, and on the right what is left or how it ended. A cancelled piggy
                bank shows nothing on the right, and a finished one never says "left". The
                saved amount stays on one line; the text on the right wraps under itself
                when the two do not fit.
            --}}
            @php
                $progressColors = [
                    'active' => 'bg-green-500',
                    'paused' => 'bg-yellow-500',
                    'done' => 'bg-blue-500',
                    'cancelled' => 'bg-red-500',
                ];
                $progressPercent = $piggyBank->progressPercent();
                $progressBalance = $piggyBank->balance;
                $progressGoal = $piggyBank->current_goal;
                $progressSentence = null;
                if ($piggyBank->status !== 'cancelled') {
                    if ($progressBalance > $progressGoal) {
                        $progressSentence = __('You saved more than your goal!');
                    } elseif ($progressBalance < $progressGoal) {
                        $progressSentence = $piggyBank->status === 'done' ? __('You saved less than your goal.') : null;
                    } else {
                        $progressSentence = __('You reached your goal!');
                    }
                }
            @endphp
            <div class="mb-4">
                <div class="w-full h-2.5 bg-gray-200 rounded-full overflow-hidden">
                    <div class="{{ $progressColors[$piggyBank->status] ?? 'bg-indigo-500' }} h-full rounded-full"
                         style="width: {{ $progressPercent }}%"></div>
                </div>

                <div class="flex items-start justify-between gap-2 mt-1 text-xs">
                    <span class="text-indigo-700 whitespace-nowrap">
                        {{ __('dashboard_goals_saved', [
                            'amount' => \App\Helpers\MoneyFormatHelper::format($progressBalance, $piggyBank->currency),
                            'percent' => $progressPercent,
                        ]) }}
                    </span>
                    @if($progressSentence)
                        <span class="text-indigo-700 font-semibold text-right">{{ $progressSentence }}</span>
                    @elseif($piggyBank->status !== 'cancelled')
                        <span class="text-gray-500 text-right">
                            {{ __('dashboard_goals_left', [
                                'amount' => \App\Helpers\MoneyFormatHelper::format($piggyBank->remaining_amount, $piggyBank->currency),
                            ]) }}
                        </span>
                    @endif
                </div>
            </div>
        @endif

        @if($piggyBank->isClassic())
            <div class="grid grid-cols-2 gap-4">
                @if(! $piggyBank->hasTarget())
                    {{-- With a target the saved amount stands under the bar (#584) --}}
                    <div>
                        <span class="text-xs text-gray-500 block">{{ __('Total Money Saved') }}</span>
                        <span class="text-sm font-semibold text-blue-900">
                            {{ \App\Helpers\MoneyFormatHelper::format($piggyBank->balance, $piggyBank->currency) }}
                        </span>
                    </div>
                @endif
                <div>
                    <span class="text-xs text-gray-500 block">{{ __('created_at') }}</span>
                    <span class="text-sm font-semibold text-gray-900">
                        {{ $piggyBank->created_at->timezone(auth()->user()->timezone ?: 'UTC')->translatedFormat('d M Y') }}
                    </span>
                </div>

                @if($piggyBank->hasTarget())
                    <div>
                        <span class="text-xs text-gray-500 block">{{ __('classic_target_edit_label') }}</span>
                        <span class="text-sm font-semibold text-gray-900">
                            {{ \App\Helpers\MoneyFormatHelper::format($piggyBank->current_goal, $piggyBank->currency) }}
                        </span>
                    </div>
                @endif

                @if($piggyBank->hasTargetDate())
                    {{--
                        The date to aim for (#1104), with the days left beside it in quiet grey,
                        counted in the viewer's timezone. After the date, and on a done or
                        cancelled piggy bank, the date stands alone: the card never says the
                        date has passed, only the piggy bank page does.
                    --}}
                    @php
                        $targetDateDaysLeft = in_array($piggyBank->status, ['done', 'cancelled'])
                            ? null
                            : $piggyBank->targetDateDaysLeft(auth()->user()->timezone);
                        $targetDateLeftText = match (true) {
                            $targetDateDaysLeft === null => null,
                            $targetDateDaysLeft === 0 => __('classic_target_date_today'),
                            $targetDateDaysLeft === 1 => __('classic_target_date_days_left_one'),
                            default => __('classic_target_date_days_left_many', ['count' => $targetDateDaysLeft]),
                        };
                    @endphp
                    <div>
                        <span class="text-xs text-gray-500 block">{{ __('classic_target_date_label') }}</span>
                        <span class="text-sm font-semibold text-gray-900">
                            {{ $piggyBank->classic_target_date->translatedFormat('j M Y') }}
                        </span>
                    </div>
                    @if($targetDateLeftText !== null)
                        <div class="flex items-end">
                            <span class="text-sm text-gray-600" data-target-date-left>{{ $targetDateLeftText }}</span>
                        </div>
                    @endif
                @endif
            </div>
        @else
            {{-- Scheduled piggy bank: the goal and the dates --}}
            <div class="grid grid-cols-2 gap-4">
                <!-- Left Column -->
                <div>
                    @php
                        $goalWasUpdated = $piggyBank->uptodate_final_total && $piggyBank->uptodate_final_total != $piggyBank->final_total;
                        $isFinished = in_array($piggyBank->status, ['done', 'cancelled']);
                    @endphp

                    @if($goalWasUpdated && $isFinished)
                    {{-- A finished piggy bank shows one goal row: the goal it was judged against --}}
                    <div class="mb-1">
                        <span class="text-xs text-gray-500 block">{{ __('Updated Goal') }}</span>
                        <span class="text-sm font-semibold text-indigo-700">
                            {{ \App\Helpers\MoneyFormatHelper::format($piggyBank->current_goal, $piggyBank->currency) }}
                        </span>
                    </div>
                    @else
                    <div class="mb-1">
                        <span class="text-xs text-gray-500 block">{{ __('Original Goal') }}</span>
                        <span class="text-sm font-semibold text-gray-900">
                            {{ \App\Helpers\MoneyFormatHelper::format($piggyBank->original_goal, $piggyBank->currency) }}
                        </span>
                    </div>

                    @if($goalWasUpdated)
                    <div class="mb-1">
                        <span class="text-xs text-gray-500 block">{{ __('Current Projected') }}</span>
                        <span class="text-sm font-semibold text-indigo-700">
                            {{ \App\Helpers\MoneyFormatHelper::format($piggyBank->uptodate_final_total, $piggyBank->currency) }}
                        </span>
                    </div>
                    @endif
                    @endif

                </div>

                <!-- Right Column -->
                <div>
                    @php
                        $periodicSavingAmount = $piggyBank->periodicSavingAmount();
                        $finalSaving = $piggyBank->finalSaving();
                        $showActualCompletionDate = $piggyBank->status === 'done' && $piggyBank->actual_completed_at;
                        $isCancelled = $piggyBank->status === 'cancelled';
                    @endphp

                    @if($piggyBank->status !== 'done' && !$isCancelled && $finalSaving)
                    <div class="mb-3">
                        @if($piggyBank->status === 'active' && $piggyBank->finalSavingDatePassed())
                            {{-- The date has passed, so a sentence about the last saving replaces the promise (#1040) --}}
                            <span class="text-sm text-gray-900">{!! __('final_saving_was_due_on', ['date' => '<strong>'.e($finalSaving->saving_date->translatedFormat('d F Y')).'</strong>']) !!}</span>
                        @else
                            <span class="text-xs text-gray-500 block">{{ $piggyBank->status === 'paused' ? __('saving_goal_planned_date') : __('saving_goal_reach_date') }}</span>
                            <span class="text-sm font-semibold text-gray-900">{{ $finalSaving->saving_date->translatedFormat('d F Y') }}</span>
                        @endif
                    </div>
                    @endif

                    @if($showActualCompletionDate)
                        <div class="mb-3">
                            <span class="text-xs text-green-700 block">{{ __('actual_completed_at_label') }}</span>
                            <span class="text-sm font-semibold text-green-700">{{ $piggyBank->actual_completed_at->timezone(auth()->user()->timezone ?: 'UTC')->translatedFormat('d F Y') }}</span>
                        </div>
                    @endif

                    @if($isCancelled && $piggyBank->cancelled_at)
                        <div class="mb-3">
                            <span class="text-xs text-gray-500 block">{{ __('cancelled_at_label') }}</span>
                            <span class="text-sm font-semibold text-gray-900">{{ $piggyBank->cancelled_at->timezone(auth()->user()->timezone ?: 'UTC')->translatedFormat('d F Y') }}</span>
                        </div>
                    @endif

                </div>
            </div>

            @php
                // Income share (#76): a percentage or nothing, never a hint, because this page
                // renders one card per piggy bank. $periodicSavingAmount is the query above, so
                // the numerator costs nothing new, and the signed-in user's income rows are read
                // once per page. Full width, so the Turkish and French labels have the room.
                $incomePercentageService = app(\App\Services\IncomePercentageService::class);
                $incomeSharePercent = null;
                if (in_array($piggyBank->status, ['active', 'paused'], true)
                    && in_array($piggyBank->selected_frequency, \App\Services\IncomePercentageService::PERIODS, true)
                    && $periodicSavingAmount !== null) {
                    $incomeSharePercent = $incomePercentageService->shareFor(
                        auth()->user(),
                        $piggyBank->currency,
                        $piggyBank->selected_frequency,
                        $periodicSavingAmount
                    );
                }
            @endphp
            @if($incomeSharePercent !== null)
                <div class="mt-1">
                    <span class="text-xs text-gray-500 block">{{ $incomePercentageService->shareLabel($piggyBank->selected_frequency) }}</span>
                    <span class="text-sm font-semibold text-gray-900">{{ $incomePercentageService->percentText($incomeSharePercent) }}</span>
                </div>
            @endif
        @endif
    </div>
</a>

<style>
    @keyframes highlight {
        0% { transform: scale(1); }
        50% { transform: scale(1.02); }
        100% { transform: scale(1); }
    }

    .highlight-new {
        animation: highlight 1s ease-in-out 3;
    }
</style>
