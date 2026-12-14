<div
    id="financial-summary-container"
    data-financial-summary-url="{{ localizedRoute('localized.piggy-banks.financial-summary', ['piggy_id' => $piggyBank->id]) }}"
    x-data="{ showMoreDetails: false }"
>
    <div class="space-y-4">
        <div>
            <h3 class="text-sm font-medium text-gray-500">{{ __('Total Money Saved') }}</h3>
            <p class="mt-1 text-xl font-bold text-blue-900">
                {{ \App\Helpers\MoneyFormatHelper::format($piggyBank->balance, $piggyBank->currency) }}
            </p>
        </div>

        {{--
            The optional target (#594). Reaching it is a milestone, not a status: the bank
            stays active, so the reached message sits here and the status block is untouched.
            This partial is re-rendered after every money move, so these lines keep up by
            themselves. The progress bar is in the top money card, not here (#584).
        --}}
        @if($piggyBank->hasTarget())
            <div>
                <h3 class="text-sm font-medium text-gray-500">{{ __('classic_target_edit_label') }}</h3>
                <p class="mt-1 text-base text-gray-900 font-semibold">
                    {{ \App\Helpers\MoneyFormatHelper::format($piggyBank->current_goal, $piggyBank->currency) }}
                </p>
            </div>

            @if($piggyBank->hasReachedTarget())
                <p class="text-sm text-indigo-700 font-semibold">
                    {{ $piggyBank->targetReachedMessage() }}
                </p>
            @else
                <div>
                    <h3 class="text-sm font-medium text-gray-500">{{ __('remaining_amount') }}</h3>
                    <p class="mt-1 text-base text-gray-900 font-semibold">
                        {{ \App\Helpers\MoneyFormatHelper::format($piggyBank->remaining_amount, $piggyBank->currency) }}
                    </p>
                </div>
            @endif
        @endif

        @if($piggyBank->status === 'done' && $piggyBank->actual_completed_at)
            <div>
                <h3 class="text-sm font-medium text-gray-500">{{ __('actual_completed_at_label') }}</h3>
                <p class="mt-1 text-base text-green-700 font-semibold">
                    {{ $piggyBank->actual_completed_at->timezone(auth()->user()->timezone ?: 'UTC')->translatedFormat('d F Y') }}
                </p>
            </div>
        @endif

        @if($piggyBank->status === 'cancelled' && $piggyBank->cancelled_at)
            <div>
                <h3 class="text-sm font-medium text-gray-500">{{ __('cancelled_at_label') }}</h3>
                <p class="mt-1 text-base text-gray-900 font-semibold">
                    {{ $piggyBank->cancelled_at->timezone(auth()->user()->timezone ?: 'UTC')->translatedFormat('d F Y') }}
                </p>
            </div>
        @endif

        {{-- Who put in what, on a shared piggy bank (#576). Everyone sees everyone's amounts. --}}
        @if($piggyBank->isShared())
            @php $contributions = app(\App\Services\SharedPiggyBankService::class)->contributions($piggyBank); @endphp
            <div class="pt-2 border-t border-gray-200" data-who-put-in-what>
                <h3 class="text-sm font-medium text-gray-500 mb-2">{{ __('share_who_put_in') }}</h3>
                <ul class="flex flex-col gap-3">
                    @foreach($contributions as $contribution)
                        <li>
                            <p class="text-sm font-medium break-words {{ $contribution['deletedAccount'] ? 'text-gray-500 italic' : 'text-gray-900' }}">
                                {{ $contribution['deletedAccount'] ? __('share_deleted_account') : $contribution['name'] }}
                                @if($contribution['left'])
                                    {{-- Left or was removed; the account still names them --}}
                                    <span class="ml-1 rounded-full bg-gray-100 px-2 py-0.5 text-[11px] font-semibold not-italic text-gray-600" data-contribution-left>{{ __('share_left_tag') }}</span>
                                @endif
                            </p>
                            <div class="mt-0.5 grid grid-cols-2 gap-4 text-sm">
                                <p class="text-gray-600">{{ __('share_put_in_label') }} <span class="font-medium text-green-700 tabular-nums">{{ \App\Helpers\MoneyFormatHelper::format($contribution['putIn'], $piggyBank->currency) }}</span></p>
                                <p class="text-gray-600">{{ __('share_taken_out_label') }} <span class="font-medium text-orange-700 tabular-nums">{{ \App\Helpers\MoneyFormatHelper::format($contribution['takenOut'], $piggyBank->currency) }}</span></p>
                            </div>
                        </li>
                    @endforeach
                </ul>
                @if($contributions->contains('deletedAccount', true))
                    <p class="mt-2 text-xs text-gray-500">{{ __('share_deleted_account_hint') }}</p>
                @endif
            </div>
        @endif

        @if(isset($manualTransactions) && $manualTransactions->isNotEmpty())
        <div class="pt-2 border-t border-gray-200">
            <h3 class="text-sm font-medium text-gray-500 mb-2">{{ __('classic_transaction_history') }}</h3>
            <ul class="space-y-2 max-h-48 overflow-y-auto">
                @foreach($manualTransactions as $tx)
                <li class="flex flex-wrap items-baseline gap-x-2 gap-y-0.5 text-sm">
                    <span class="text-gray-500 shrink-0">{{ $tx->created_at->timezone(auth()->user()->timezone ?: 'UTC')->translatedFormat('d M Y, H:i') }}</span>
                    <span class="{{ $tx->amount > 0 ? 'text-green-700 font-medium' : 'text-orange-700 font-medium' }}">
                        {{ $tx->amount > 0 ? '+' : '' }}{{ \App\Helpers\MoneyFormatHelper::format($tx->amount, $piggyBank->currency) }}
                    </span>
                    @if($piggyBank->isShared())
                        {{-- Who made the movement (#576) --}}
                        <span class="{{ $tx->user ? 'text-gray-900' : 'text-gray-500 italic' }}" data-activity-maker>{{ $tx->user?->name ?? __('share_deleted_account') }}</span>
                    @endif
                    @if($tx->note)
                        <span class="text-gray-600 italic">— {{ Str::limit($tx->note, 60) }}</span>
                    @endif
                </li>
                @endforeach
            </ul>
        </div>
        @endif

        <!-- Show More/Hide Details Toggle Button -->
        <div class="pt-2">
            <button
                type="button"
                @click="showMoreDetails = !showMoreDetails"
                class="w-full sm:w-auto inline-flex items-center justify-center px-4 py-2 text-sm font-medium rounded-md bg-white text-gray-700 hover:bg-gray-100 hover:text-gray-800 border border-gray-200 shadow-xs transition-colors duration-200 cursor-pointer"
            >
                <span x-text="showMoreDetails ? '{{ __('Hide Details') }}' : '{{ __('Show More') }}'"></span>
                <svg xmlns="http://www.w3.org/2000/svg"
                     class="h-4 w-4 ml-2 transition-transform"
                     :class="{ 'rotate-180': showMoreDetails }"
                     fill="none"
                     viewBox="0 0 24 24"
                     stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                </svg>
            </button>
        </div>

        <!-- Collapsible Details Section -->
        <div x-show="showMoreDetails"
             x-transition:enter="transition ease-out duration-200"
             x-transition:enter-start="opacity-0 transform scale-95"
             x-transition:enter-end="opacity-100 transform scale-100"
             x-transition:leave="transition ease-in duration-150"
             x-transition:leave-start="opacity-100 transform scale-100"
             x-transition:leave-end="opacity-0 transform scale-95"
             class="space-y-4 pt-2 border-t border-gray-200">

            @env(['local', 'staging'])
            <div>
                <h3 class="text-sm font-medium text-gray-500">{{ __('piggy_bank_ID') }}</h3>
                <p class="mt-1 text-base text-gray-900">{{ $piggyBank->id }}</p>
            </div>
            @endenv

            <div>
                <h3 class="text-sm font-medium text-gray-500">{{ __('Link') }}</h3>
                @if($piggyBank->link)
                    <a href="{{ $piggyBank->link }}" target="_blank"
                       class="mt-1 text-base text-blue-600 hover:text-blue-800 break-all">
                        {{ $piggyBank->link }}
                    </a>
                @else
                    <p class="mt-1 text-base text-gray-900">-</p>
                @endif
            </div>

            <div>
                <h3 class="text-sm font-medium text-gray-500">{{ __('created_at') }}</h3>
                <p class="mt-1 text-base text-gray-900">
                    {{ $piggyBank->created_at?->timezone(auth()->user()->timezone ?: 'UTC')->translatedFormat('d F Y H:i') ?? '-' }}
                </p>
            </div>

            <div>
                <h3 class="text-sm font-medium text-gray-500">{{ __('updated_at') }}</h3>
                <p class="mt-1 text-base text-gray-900">
                    {{ $piggyBank->updated_at?->timezone(auth()->user()->timezone ?: 'UTC')->translatedFormat('d F Y H:i') ?? '-' }}
                </p>
            </div>
        </div>
    </div>
</div>
