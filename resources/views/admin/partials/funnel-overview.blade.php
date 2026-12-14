{{--
    The overview (#726), one card per step (#914). Every number comes from AdminMetricsService and
    counts organic users only. Each card leads with one figure for the current period, a chip
    comparing it with the period before, and the counts behind every rate, because at this size a
    percentage alone misleads. A period with no one to judge shows "None yet" and no chip. The full
    definition folds under "How it's counted". Now and Before each keep their "See who" link.
--}}
@php
    $seeWho = fn (string $label, array $query) => new \Illuminate\Support\HtmlString(
        '<a href="'.e(route('admin.users.index', $query)).'" class="text-sm font-medium text-violet-700 hover:underline dark:text-violet-300">'.e($label).' →</a>'
    );
    $percent = fn (int $count, int $of) => $of > 0 ? (int) round($count / $of * 100) : null;
    $share = fn (int $count, int $of) => $of > 0 ? ' ('.round($count / $of * 100).'%)' : '';
    $week = fn (array $period) => $period['start']->format('M j').' – '.$period['end']->copy()->subDay()->format('M j');
    $chipClasses = [
        'up' => 'bg-teal-50 text-teal-800 dark:bg-teal-950 dark:text-teal-300',
        'down' => 'bg-orange-50 text-orange-800 dark:bg-orange-950 dark:text-orange-300',
        'same' => 'bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-300',
    ];
    $chip = function (?string $direction, string $text) use ($chipClasses) {
        if ($direction === null) {
            return '';
        }

        return new \Illuminate\Support\HtmlString(
            '<span class="inline-flex shrink-0 items-center rounded-full px-2.5 py-1 text-xs font-semibold '.$chipClasses[$direction].'">'.e($text).'</span>'
        );
    };
    $countChip = function (int $now, int $before) use ($chip) {
        $direction = $now <=> $before;

        return $direction === 0
            ? $chip('same', 'Same as before')
            : $chip($direction > 0 ? 'up' : 'down', ($direction > 0 ? '▲ ' : '▼ ').abs($now - $before).' from '.$before);
    };
    $rateChip = function (?int $now, ?int $before) use ($chip) {
        if ($now === null || $before === null) {
            return '';
        }
        $direction = $now <=> $before;

        return $direction === 0
            ? $chip('same', 'Same as before')
            : $chip($direction > 0 ? 'up' : 'down', ($direction > 0 ? '▲' : '▼').' from '.$before.'%');
    };
    $methodLabels = [
        \App\Models\User::REGISTRATION_GOOGLE => 'Google',
        \App\Models\User::REGISTRATION_PASSWORD => 'Password',
        \App\Models\User::REGISTRATION_EMAIL_CODE => 'Email code',
        'unknown' => 'Unknown',
    ];
    $methods = fn (array $byMethod) => collect($byMethod)->filter()->map(fn (int $count, string $method) => $methodLabels[$method].' '.$count)->implode(' · ');
    $card = 'flex flex-col gap-3 rounded-xl border border-gray-200 bg-white p-5 dark:border-gray-800 dark:bg-gray-900';
    $stepLabel = 'text-xs font-semibold uppercase tracking-wide text-violet-700 dark:text-violet-300';
    $question = 'text-base text-gray-900 dark:text-white';
    $big = 'text-4xl font-bold leading-none text-gray-900 dark:text-white';
    $muted = 'text-sm text-gray-500 dark:text-gray-400';
    $tile = 'flex flex-col gap-1 rounded-lg bg-gray-50 p-3 dark:bg-gray-800/60';
    $before = 'border-t border-gray-100 pt-3 text-sm text-gray-500 dark:border-gray-800 dark:text-gray-400';
    $help = 'text-sm text-gray-500 dark:text-gray-400';
    $summary = 'cursor-pointer text-gray-700 dark:text-gray-300';

    $arrive = $overview['arrive'];
    $start = $overview['start'];
    $keep = $overview['keep'];
    $finish = $overview['finish'];
    $startNow = $percent($start['current']['started'], $start['current']['signups']);
    $startBefore = $percent($start['previous']['started'], $start['previous']['signups']);
    $keepTotal = fn (array $period) => $period['on_track'] + $period['behind'];
    $finishNow = $percent($finish['current']['reached'], $finish['current']['ended']);
@endphp
<div class="flex items-baseline justify-between">
    <h2 class="text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Overview</h2>
    <span class="text-xs text-gray-500 dark:text-gray-400">Now compared with before</span>
</div>
<div class="mt-3 grid grid-cols-1 gap-4 lg:grid-cols-2">

    {{-- 1 · Arrive: the last full week against the week before --}}
    <section class="{{ $card }}">
        <div>
            <p class="{{ $stepLabel }}">1 · Arrive</p>
            <p class="{{ $question }}">How many people signed up?</p>
        </div>
        <div class="flex items-baseline gap-3">
            <span class="{{ $big }}">{{ $arrive['current']['total'] }}</span>
            <span class="{{ $muted }}">{{ Str::plural('signup', $arrive['current']['total']) }}</span>
            <span class="ml-auto">{{ $countChip($arrive['current']['total'], $arrive['previous']['total']) }}</span>
        </div>
        <p class="{{ $muted }}">{{ $week($arrive['current']) }}@if($arrive['current']['total'] > 0) · {{ $methods($arrive['current']['by_method']) }}@endif</p>
        {{ $seeWho('See who signed up', ['step' => 'signed_up', 'week' => $arrive['current']['start']->toDateString()]) }}
        <div class="{{ $before }}">
            Before: {{ $arrive['previous']['total'] }} {{ Str::plural('signup', $arrive['previous']['total']) }} · {{ $week($arrive['previous']) }}@if($arrive['previous']['total'] > 0) · {{ $methods($arrive['previous']['by_method']) }}@endif
            <div class="mt-1">{{ $seeWho('See who signed up before', ['step' => 'signed_up', 'week' => $arrive['previous']['start']->toDateString()]) }}</div>
        </div>
        <details class="{{ $help }}">
            <summary class="{{ $summary }}">How it's counted</summary>
            <p class="mt-2">How many people signed up each week, Monday to Sunday: the last full week, and the week before. The number of visitors is in Plausible.</p>
        </details>
    </section>

    {{-- 2 · Start: the latest week whose signups have all had 7 days, against the week before --}}
    <section class="{{ $card }}">
        <div>
            <p class="{{ $stepLabel }}">2 · Start</p>
            <p class="{{ $question }}">Did new people put money in?</p>
        </div>
        <div class="flex items-baseline gap-3">
            <span class="{{ $big }}">{{ $startNow === null ? 'None yet' : $startNow.'%' }}</span>
            <span class="{{ $muted }}">{{ $start['current']['started'] }} of {{ $start['current']['signups'] }} put money in</span>
            <span class="ml-auto">{{ $rateChip($startNow, $startBefore) }}</span>
        </div>
        <div class="grid grid-cols-2 gap-2">
            <div class="{{ $tile }}">
                <span class="text-xs text-gray-500 dark:text-gray-400">Created a piggy bank</span>
                <span class="text-base font-semibold text-gray-900 dark:text-white">{{ $start['current']['created'] }} of {{ $start['current']['signups'] }}{{ $share($start['current']['created'], $start['current']['signups']) }}</span>
            </div>
            <div class="{{ $tile }}">
                <span class="text-xs text-gray-500 dark:text-gray-400">Created one, no money yet</span>
                <span class="text-base font-semibold text-gray-900 dark:text-white">{{ $start['current']['created'] - $start['current']['started'] }}</span>
            </div>
        </div>
        <p class="{{ $muted }}">Signed up {{ $week($start['current']) }}</p>
        {{ $seeWho('See who started', ['step' => 'started', 'week' => $start['current']['start']->toDateString()]) }}
        <div class="{{ $before }}">
            Before: {{ $start['previous']['started'] }} of {{ $start['previous']['signups'] }} put money in{{ $share($start['previous']['started'], $start['previous']['signups']) }} · {{ $start['previous']['created'] }} of {{ $start['previous']['signups'] }} created a piggy bank · signed up {{ $week($start['previous']) }}
            <div class="mt-1">{{ $seeWho('See who started before', ['step' => 'started', 'week' => $start['previous']['start']->toDateString()]) }}</div>
        </div>
        <details class="{{ $help }}">
            <summary class="{{ $summary }}">How it's counted</summary>
            <p class="mt-2">Of the people who signed up that week, how many created a piggy bank and how many put money into one within their first 7 days. A week is shown only once everyone in it has had their 7 days, so this looks at an earlier week than Arrive.</p>
        </details>
    </section>

    {{-- 3 · Keep: as of today against as of 30 days ago --}}
    <section class="{{ $card }}">
        <div>
            <p class="{{ $stepLabel }}">3 · Keep</p>
            <p class="{{ $question }}">Are people still saving?</p>
        </div>
        <div class="grid grid-cols-2 gap-2">
            @foreach([
                ['label' => 'Scheduled on track', 'count' => $keep['current']['on_track'], 'of' => $keepTotal($keep['current']), 'before' => $percent($keep['previous']['on_track'], $keepTotal($keep['previous']))],
                ['label' => 'Classic got money', 'count' => $keep['current']['kept_up'], 'of' => $keep['current']['classic'], 'before' => $percent($keep['previous']['kept_up'], $keep['previous']['classic'])],
            ] as $figure)
                @php($now = $percent($figure['count'], $figure['of']))
                <div class="{{ $tile }}">
                    <span class="text-xs text-gray-500 dark:text-gray-400">{{ $figure['label'] }}</span>
                    <span class="text-3xl font-bold leading-tight text-gray-900 dark:text-white">{{ $now === null ? 'None yet' : $now.'%' }}</span>
                    <span class="text-xs text-gray-700 dark:text-gray-300">{{ $figure['count'] }} of {{ $figure['of'] }}</span>
                    <span>{{ $rateChip($now, $figure['before']) }}</span>
                </div>
            @endforeach
        </div>
        <p class="{{ $muted }}">As of {{ $keep['current']['measured_at']->format('M j') }} · {{ $keep['current']['nothing_due'] }} more scheduled had no saving due</p>
        {{ $seeWho("See who's keeping up", ['step' => 'keeping_up', 'as_of' => 'current']) }}
        <div class="{{ $before }}">
            Before, as of {{ $keep['previous']['measured_at']->format('M j') }}: {{ $keep['previous']['on_track'] }} of {{ $keepTotal($keep['previous']) }} scheduled on track{{ $share($keep['previous']['on_track'], $keepTotal($keep['previous'])) }} · {{ $keep['previous']['kept_up'] }} of {{ $keep['previous']['classic'] }} classic got money{{ $share($keep['previous']['kept_up'], $keep['previous']['classic']) }} · {{ $keep['previous']['nothing_due'] }} had no saving due
            <div class="mt-1">{{ $seeWho("See who was keeping up before", ['step' => 'keeping_up', 'as_of' => 'previous']) }}</div>
        </div>
        <details class="{{ $help }}">
            <summary class="{{ $summary }}">How it's counted</summary>
            <p class="mt-2">Counted per piggy bank, not per person. A scheduled piggy bank is on track when every saving that came due over the past month was saved or skipped. Savings that came due in the last 7 days don't count yet, so people have time to mark them. A classic piggy bank is kept up when money went into it in the last 90 days. "Before" is the same check as it stood 30 days ago.</p>
        </details>
    </section>

    {{-- 4 · Finish: the last 30 days against the 30 days before, plus all time --}}
    <section class="{{ $card }}">
        <div>
            <p class="{{ $stepLabel }}">4 · Finish</p>
            <p class="{{ $question }}">Did people reach their goal?</p>
        </div>
        <div class="flex items-baseline gap-3">
            <span class="{{ $big }}">{{ $finishNow === null ? 'None yet' : $finishNow.'%' }}</span>
            <span class="{{ $muted }}">{{ $finish['current']['reached'] }} of {{ $finish['current']['ended'] }} reached their goal</span>
            <span class="ml-auto">{{ $rateChip($finishNow, $percent($finish['previous']['reached'], $finish['previous']['ended'])) }}</span>
        </div>
        <p class="{{ $muted }}">Last 30 days · {{ $finish['current']['done_short'] }} marked done short · {{ $finish['current']['cancelled'] }} cancelled</p>
        {{ $seeWho('See who reached their goal', ['step' => 'reached', 'period' => 'current']) }}
        <div class="{{ $before }}">
            Before, the 30 days before: {{ $finish['previous']['reached'] }} of {{ $finish['previous']['ended'] }} reached their goal{{ $share($finish['previous']['reached'], $finish['previous']['ended']) }} · {{ $finish['previous']['done_short'] }} marked done short · {{ $finish['previous']['cancelled'] }} cancelled
            <div class="mt-1">{{ $seeWho('See who reached their goal before', ['step' => 'reached', 'period' => 'previous']) }}</div>
            @php($counts = $finish['all_time'])
            <p class="mt-2">All time: {{ $counts['reached'] }} of {{ $counts['ended'] }} reached their goal{{ $share($counts['reached'], $counts['ended']) }} · {{ $counts['done_short'] }} marked done short · {{ $counts['cancelled'] }} cancelled</p>
        </div>
        <details class="{{ $help }}">
            <summary class="{{ $summary }}">How it's counted</summary>
            <p class="mt-2">Piggy banks that were marked done or cancelled. A done piggy bank reached its goal if its balance was at the goal at any point, even if the money was taken out later. Cancelled piggy banks are counted on their own as given up, whatever their balance. Classic piggy banks without a target are not counted.</p>
        </details>
    </section>

    {{-- Retention: one line per signup month --}}
    <section class="{{ $card }} lg:col-span-2">
        <div>
            <p class="{{ $stepLabel }}">Retention</p>
            <p class="{{ $question }}">Did people come back the next month?</p>
        </div>
        @forelse($overview['retention'] as $month)
            <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                <span class="text-sm text-gray-900 dark:text-white">Signed up in {{ $month['month']->format('F Y') }}: {{ $month['retained'] }} of {{ $month['signups'] }} came back in {{ $month['month']->copy()->addMonth()->format('F') }}{{ $share($month['retained'], $month['signups']) }}@unless($month['complete'])<span class="text-xs text-gray-500 dark:text-gray-400"> (so far)</span>@endunless</span>
                {{ $seeWho('See who came back', ['step' => 'retained', 'month' => $month['month']->format('Y-m')]) }}
            </div>
        @empty
            <p class="{{ $muted }}">No complete signup month yet.</p>
        @endforelse
        <details class="{{ $help }}">
            <summary class="{{ $summary }}">How it's counted</summary>
            <p class="mt-2">Of the people who signed up in a month, how many opened Akluma at least once the next month. Akluma started recording visits on August 3, 2026, so August is the first month. Opening the app is not the same as saving: someone who saves once a year may not open it every month.</p>
        </details>
    </section>
</div>
