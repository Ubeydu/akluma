{{--
    The dashboard for a user who owns at least one piggy bank. The first-run state for a
    user who owns none is a sibling partial, because an empty version of this layout is a
    grid of absences rather than a page.
--}}
{{--
    The section heading sits out here on the gray background rather than inside the card,
    matching the three sections below it. Two reasons, and the second is the load-bearing
    one: as an h3 inside the card it stated a level below "Needs your attention", which is
    its peer, and it kept the tooltip icon inside the element that is now an anchor, where
    one tap would have opened the popover and navigated at the same time.
--}}
<div class="mb-6">
    <h2 class="text-lg font-semibold text-gray-900 mb-4">
        <span class="inline-flex items-center gap-1">
            {{ __('dashboard_goals_title') }}
            {{-- font-normal on the bubble: the heading here is bold and the bubble would otherwise inherit it --}}
            <x-info-tooltip icon-class="text-gray-400 hover:text-gray-600"
                            bubble-class="w-64 px-4 font-normal -translate-x-1/2 left-1/2"
                            :text="__('dashboard_goals_tooltip')" />
        </span>
    </h2>

    @include('partials.dashboard-saving-goals')
</div>

{{--
    Coming up sits directly under the goals card rather than at the foot of the page. What
    is due next is the thing a saver acts on, and at the bottom it was below two sections
    that mostly report rather than ask.
--}}
@if($upcomingSavings['rows']->isNotEmpty())
    <div class="mb-6">
        <h2 class="text-lg font-semibold text-gray-900 mb-4">{{ __('dashboard_upcoming_heading') }}</h2>

        @include('partials.dashboard-upcoming')
    </div>
@endif

{{--
    Needs your attention. The whole section is absent when there is nothing to report,
    because a row of zeros is noise dressed as information.
--}}
@if($hasAttentionItems)
    <div class="mb-6">
        <h2 class="text-lg font-semibold text-gray-900 mb-4">{{ __('dashboard_attention_heading') }}</h2>

        <div class="space-y-4">
            @if($pastDue['rows']->isNotEmpty())
                @include('partials.dashboard-past-due')
            @endif

            @if($goneQuiet['rows']->isNotEmpty())
                @include('partials.dashboard-gone-quiet')
            @endif

            @if($notStarted['rows']->isNotEmpty())
                @include('partials.dashboard-not-started')
            @endif

            @if($waitingToBegin['rows']->isNotEmpty())
                @include('partials.dashboard-waiting-to-begin')
            @endif
        </div>
    </div>
@endif

{{--
    Money you have saved. Kept in its own block, well away from Left to Save, because the
    two will not reconcile and are not meant to: Left to Save covers active non-classic
    banks with a positive remaining amount and reads a cached column, while this reads the
    ledger live across every status.
--}}
@if($moneyByCurrency->isNotEmpty())
    <div class="mb-6">
        <h2 class="text-lg font-semibold text-gray-900 mb-4">{{ __('dashboard_money_heading') }}</h2>

        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
            @foreach($moneyByCurrency as $money)
                @include('partials.dashboard-money-card', ['money' => $money])
            @endforeach
        </div>
    </div>
@endif
