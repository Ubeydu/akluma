@php use App\Helpers\MoneyFormatHelper; @endphp

{{--
    Saving goals in progress, one block per currency.

    The card leads with the goal rather than with the amount left, because the bar's filled
    portion is the amount SAVED. Leading with what was left put a large figure immediately
    above a bar that represented a different, smaller figure, so the obvious reading was
    "this amount is that percentage", which was wrong about both. Now the headline is the
    whole, the bar is the part, and the two labels beneath sit under the segments they
    describe: saved on the left under the fill, left to go on the right under the gap.

    The whole card is a link to the piggy banks index, which is the only page listing the
    piggy banks it counts. Both branches of the @if are clickable and both carry the
    chevron: making the affordance depend on which branch renders would mean it appeared
    and disappeared between visits, which is the inconsistency this card exists to remove.
    The heading and its tooltip icon live outside this file for the same reason, since an
    icon inside the anchor would open the popover and navigate on one tap.
--}}
<a href="{{ localizedRoute('localized.piggy-banks.index') }}" class="block text-current hover:no-underline">
    <div class="p-5 border rounded-lg shadow-md bg-white hover:bg-gray-50 active:bg-gray-100 transition-colors flex items-start justify-between gap-3">
        <div class="min-w-0 flex-1">
            @if($savingGoals->isNotEmpty())
                <div class="space-y-5">
                    @foreach($savingGoals as $goal)
                        <div>
                            <span class="text-2xl font-bold text-gray-900">
                                {{ MoneyFormatHelper::format($goal['goal'], $goal['currency']) }}
                            </span>
                            {{--
                                Singular and plural as two separate strings rather than a count
                                appended to one noun, which produced "1 piggy banks". Turkish takes
                                the same form after any numeral, so both its keys read the same;
                                keeping two keys anyway means the view never has to know that.
                            --}}
                            <span class="text-sm text-gray-500 ml-2">
                                @if($goal['count'] === 1)
                                    ({{ __('dashboard_goals_count_one', ['count' => $goal['count']]) }})
                                @else
                                    ({{ __('dashboard_goals_count_many', ['count' => $goal['count']]) }})
                                @endif
                            </span>

                            <div class="text-sm text-gray-600 mt-1">
                                {{ \App\Helpers\CurrencyHelper::name($goal['currency']) }}
                            </div>

                            {{--
                                No label on the headline. The two labels under the bar name the part
                                and the remainder, and those two visibly account for the number
                                above, so saying "total goal" as well was a third line earning
                                nothing.
                            --}}
                            <div class="mt-2">
                                <div class="w-full h-2.5 bg-gray-200 rounded-full overflow-hidden">
                                    <div class="bg-indigo-500 h-full rounded-full"
                                         style="width: {{ $goal['percent'] }}%"></div>
                                </div>

                                <div class="flex items-center justify-between mt-1 text-xs gap-2">
                                    <span class="text-indigo-700">
                                        {{ __('dashboard_goals_saved', [
                                            'amount' => MoneyFormatHelper::format($goal['saved'], $goal['currency']),
                                            'percent' => $goal['percent'],
                                        ]) }}
                                    </span>
                                    <span class="text-gray-500">
                                        {{ __('dashboard_goals_left', [
                                            'amount' => MoneyFormatHelper::format($goal['left'], $goal['currency']),
                                        ]) }}
                                    </span>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            @else
                {{-- Owns piggy banks, but none of them is a scheduled goal still in progress. --}}
                <span class="text-base font-medium text-gray-700">{{ __('dashboard_goals_none_scheduled') }}</span>
            @endif
        </div>

        {{--
            One chevron for the whole card, not one per currency block, because the card is
            one link. items-start puts it on the headline amount rather than centring it
            against a card whose height varies with the number of currencies.
        --}}
        <svg xmlns="http://www.w3.org/2000/svg"
            fill="none"
            viewBox="0 0 24 24"
            stroke-width="2"
            stroke="currentColor"
            class="w-5 h-5 text-gray-400 shrink-0 mt-1"
            aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M8.25 4.5l7.5 7.5-7.5 7.5" />
        </svg>
    </div>
</a>
