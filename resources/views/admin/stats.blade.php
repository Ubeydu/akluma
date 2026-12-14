<x-admin-layout>
    @section('title', 'Stats')

    @include('admin.partials.funnel-overview')

    <h2 class="mt-8 text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Accounts</h2>
    <div class="mt-3 grid grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-3">

        <div class="rounded-xl border border-gray-200 bg-white p-6 dark:border-gray-800 dark:bg-gray-900">
            <p class="text-sm font-medium text-gray-500 dark:text-gray-400">Organic Users</p>
            <p class="mt-2 text-3xl font-bold text-gray-900 dark:text-white">{{ number_format($stats['total_users']) }}</p>
            <p class="mt-1 text-xs text-gray-400">{{ number_format($stats['new_users_this_month']) }} joined this month</p>
            <p class="mt-1 text-xs text-gray-400">Not admins and not excluded. Every number below counts these users only.</p>
        </div>

        <div class="rounded-xl border border-gray-200 bg-white p-6 dark:border-gray-800 dark:bg-gray-900">
            <p class="text-sm font-medium text-gray-500 dark:text-gray-400">Admin Users</p>
            <p class="mt-2 text-3xl font-bold text-violet-700 dark:text-violet-300">{{ number_format($stats['admin_users']) }}</p>
        </div>

        <div class="rounded-xl border border-gray-200 bg-white p-6 dark:border-gray-800 dark:bg-gray-900">
            <p class="text-sm font-medium text-gray-500 dark:text-gray-400">Suspended Users</p>
            <p class="mt-2 text-3xl font-bold text-red-500 dark:text-red-400">{{ number_format($stats['suspended_users']) }}</p>
        </div>

        <div class="rounded-xl border border-gray-200 bg-white p-6 dark:border-gray-800 dark:bg-gray-900">
            <p class="text-sm font-medium text-gray-500 dark:text-gray-400">Excluded Users</p>
            <p class="mt-2 text-3xl font-bold text-gray-500 dark:text-gray-400">{{ number_format($stats['excluded_users']) }}</p>
            <p class="mt-1 text-xs text-gray-400">Test accounts left out of the metrics</p>
        </div>

        <div class="rounded-xl border border-gray-200 bg-white p-6 dark:border-gray-800 dark:bg-gray-900">
            <p class="text-sm font-medium text-gray-500 dark:text-gray-400">Total Piggy Banks</p>
            <p class="mt-2 text-3xl font-bold text-gray-900 dark:text-white">{{ number_format($stats['total_piggy_banks']) }}</p>
            <p class="mt-1 text-xs text-gray-400">{{ number_format($stats['active_piggy_banks']) }} active</p>
        </div>

        <div class="rounded-xl border border-gray-200 bg-white p-6 dark:border-gray-800 dark:bg-gray-900">
            <p class="text-sm font-medium text-gray-500 dark:text-gray-400">Scheduled Savings</p>
            <p class="mt-2 text-3xl font-bold text-gray-900 dark:text-white">{{ number_format($stats['total_scheduled_savings']) }}</p>
        </div>

    </div>

    {{-- Engagement --}}
    @php
        $formatDuration = function (int $seconds): string {
            if ($seconds >= 3600) {
                return intdiv($seconds, 3600).'h '.intdiv($seconds % 3600, 60).'m';
            }
            if ($seconds >= 60) {
                return intdiv($seconds, 60).'m';
            }

            return $seconds.'s';
        };
        $totalSeconds = $engagement['app_seconds'] + $engagement['web_seconds'];
        $appShare = $totalSeconds > 0 ? round($engagement['app_seconds'] / $totalSeconds * 100) : 0;
        $maxRegistrations = max($registrationsTrend->max('count'), 1);
    @endphp
    <h2 class="mt-8 text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Engagement</h2>
    <div class="mt-3 grid grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-3">

        <div class="rounded-xl border border-gray-200 bg-white p-6 dark:border-gray-800 dark:bg-gray-900">
            <p class="text-sm font-medium text-gray-500 dark:text-gray-400">Active Users</p>
            <div class="mt-2 flex gap-6">
                <div>
                    <p class="text-3xl font-bold text-gray-900 dark:text-white">{{ number_format($engagement['active_7']) }}</p>
                    <p class="mt-1 text-xs text-gray-400">last 7 days</p>
                </div>
                <div>
                    <p class="text-3xl font-bold text-gray-900 dark:text-white">{{ number_format($engagement['active_14']) }}</p>
                    <p class="mt-1 text-xs text-gray-400">last 14 days</p>
                </div>
                <div>
                    <p class="text-3xl font-bold text-gray-900 dark:text-white">{{ number_format($engagement['active_30']) }}</p>
                    <p class="mt-1 text-xs text-gray-400">last 30 days</p>
                </div>
            </div>
            <p class="mt-3 text-xs text-gray-400">Organic users with any activity that day. Data since Aug 3, 2026 — the 14 and 30-day numbers undercount until that much history exists.</p>
        </div>

        <div class="rounded-xl border border-gray-200 bg-white p-6 dark:border-gray-800 dark:bg-gray-900">
            <p class="text-sm font-medium text-gray-500 dark:text-gray-400">Time Spent, App vs Web</p>
            <p class="mt-2 text-3xl font-bold text-gray-900 dark:text-white">{{ $formatDuration($totalSeconds) }}</p>
            <p class="mt-1 text-xs text-gray-400">app {{ $formatDuration($engagement['app_seconds']) }} · web {{ $formatDuration($engagement['web_seconds']) }}</p>
            @if($totalSeconds > 0)
                <div class="mt-3 flex h-2 overflow-hidden rounded-full bg-sky-500">
                    <div class="bg-violet-500" style="width: {{ $appShare }}%"></div>
                </div>
                <p class="mt-1 text-xs text-gray-400"><span class="text-violet-500">■</span> app {{ $appShare }}% · <span class="text-sky-500">■</span> web {{ 100 - $appShare }}%</p>
            @endif
            <p class="mt-3 text-xs text-gray-400">Measured on-screen time since Aug 3, 2026.</p>
        </div>

        <div class="rounded-xl border border-gray-200 bg-white p-6 dark:border-gray-800 dark:bg-gray-900">
            <p class="text-sm font-medium text-gray-500 dark:text-gray-400">Registrations, Last 14 Days</p>
            <p class="mt-2 text-3xl font-bold text-gray-900 dark:text-white">{{ number_format($registrationsTrend->sum('count')) }}</p>
            <div class="mt-3 flex h-16 items-end gap-1">
                @foreach($registrationsTrend as $day)
                    <div class="flex-1 rounded-t {{ $day['count'] > 0 ? 'bg-violet-500' : 'bg-gray-200 dark:bg-gray-800' }}"
                         style="height: {{ $day['count'] > 0 ? max(round($day['count'] / $maxRegistrations * 100), 8) : 4 }}%"
                         title="{{ $day['label'] }} · {{ $day['count'] }} {{ Str::plural('registration', $day['count']) }}"></div>
                @endforeach
            </div>
            <p class="mt-2 flex justify-between text-[10px] text-gray-400 dark:text-gray-500">
                <span>{{ $registrationsTrend->first()['label'] }}</span>
                <span>{{ $registrationsTrend->last()['label'] }}</span>
            </p>
        </div>

    </div>
</x-admin-layout>
