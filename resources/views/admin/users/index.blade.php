<x-admin-layout>
    @section('title', 'Users')

    @php
        $currentSort = request('sort');
        $currentDir = request('dir') === 'asc' ? 'asc' : 'desc';
        $sortLink = function (string $column) use ($currentSort, $currentDir) {
            $dir = ($currentSort === $column && $currentDir === 'desc') ? 'asc' : 'desc';

            return request()->fullUrlWithQuery(['sort' => $column, 'dir' => $dir, 'page' => null]);
        };
        $sortArrow = fn (string $column) => $currentSort === $column ? ($currentDir === 'asc' ? '↑' : '↓') : '';
        $formatSeconds = function (?int $seconds): string {
            $seconds = $seconds ?? 0;
            if ($seconds < 60) {
                return $seconds.'s';
            }

            return intdiv($seconds, 60).'m';
        };
    @endphp

    <div class="space-y-4">

        {{-- User counts --}}
        <p class="text-sm text-gray-500 dark:text-gray-400">
            {{ number_format($totalUsers) }} {{ Str::plural('user', $totalUsers) }} · {{ number_format($activeUsers) }} active
            @if($hiddenExcluded > 0)
                · {{ number_format($hiddenExcluded) }} excluded hidden
            @endif
        </p>

        {{-- Step filter from the overview --}}
        @if($step)
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-violet-200 bg-violet-50 px-4 py-3 text-sm text-violet-900 dark:border-violet-900/50 dark:bg-violet-900/20 dark:text-violet-200">
                <div>
                    <p class="font-medium">{{ $step['label'] }}</p>
                    <p class="mt-0.5 text-xs text-violet-700 dark:text-violet-300">
                        {{ $users->total() }} {{ Str::plural('user', $users->total()) }}.
                        @if($step['counts_piggy_banks'])
                            The overview counts piggy banks, so one user with several of them appears once here.
                        @endif
                    </p>
                </div>
                <a href="{{ request()->fullUrlWithQuery(['step' => null, 'week' => null, 'month' => null, 'as_of' => null, 'period' => null, 'page' => null]) }}"
                   class="text-xs font-medium text-violet-700 hover:text-violet-900 dark:text-violet-300 dark:hover:text-violet-100">
                    Clear step
                </a>
            </div>
        @endif

        {{-- Search + filters --}}
        <form method="GET" action="{{ route('admin.users.index') }}" class="flex flex-wrap items-center gap-3"
              x-data="{ search: '{{ request('search') }}' }"
              x-ref="form">
            @if(request('sort'))
                <input type="hidden" name="sort" value="{{ request('sort') }}">
                <input type="hidden" name="dir" value="{{ request('dir') }}">
            @endif
            @if($step)
                @foreach(['step', 'week', 'month', 'as_of', 'period'] as $stepParam)
                    @if(request()->filled($stepParam))
                        <input type="hidden" name="{{ $stepParam }}" value="{{ request($stepParam) }}">
                    @endif
                @endforeach
            @endif
            <input
                type="text"
                name="search"
                x-model="search"
                x-on:input.debounce.400ms="$refs.form.submit()"
                x-init="$el.focus(); $el.setSelectionRange($el.value.length, $el.value.length);"
                value="{{ request('search') }}"
                placeholder="Search by name or email…"
                class="w-full sm:w-80 rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm shadow-xs focus:border-violet-500 focus:ring-violet-500 dark:border-gray-700 dark:bg-gray-900 dark:text-white dark:placeholder-gray-500"
            >
            @php
                $filterSelectClasses = 'cursor-pointer rounded-lg border border-gray-300 bg-white pl-3 pr-10 py-2 text-sm shadow-xs focus:border-violet-500 focus:ring-violet-500 dark:border-gray-700 dark:bg-gray-900 dark:text-white';
            @endphp
            <select name="inactive" x-on:change="$refs.form.submit()" class="{{ $filterSelectClasses }}">
                <option value="">Inactivity: any</option>
                @foreach(['3', '7', '14'] as $days)
                    <option value="{{ $days }}" @selected(request('inactive') === $days)>Inactive {{ $days }}+ days</option>
                @endforeach
            </select>
            <select name="active_pb" x-on:change="$refs.form.submit()" class="{{ $filterSelectClasses }}">
                <option value="">Active PB: any</option>
                <option value="yes" @selected(request('active_pb') === 'yes')>Has active PB</option>
                <option value="no" @selected(request('active_pb') === 'no')>No active PB</option>
            </select>
            @if($cohorts->isNotEmpty())
                <select name="cohort" x-on:change="$refs.form.submit()" class="{{ $filterSelectClasses }}">
                    <option value="">Cohort: any</option>
                    @foreach($cohorts as $cohortOption)
                        <option value="{{ $cohortOption->id }}" @selected(request('cohort') == $cohortOption->id)>{{ $cohortOption->name }}</option>
                    @endforeach
                </select>
            @endif
            <select name="moved_money" x-on:change="$refs.form.submit()" class="{{ $filterSelectClasses }}">
                <option value="">Moved money: any</option>
                <option value="yes" @selected(request('moved_money') === 'yes')>Moved money</option>
                <option value="no" @selected(request('moved_money') === 'no')>Never moved money</option>
            </select>
            <select name="excluded" x-on:change="$refs.form.submit()" class="{{ $filterSelectClasses }}">
                <option value="">Excluded: hidden</option>
                <option value="show" @selected(request('excluded') === 'show')>Show excluded</option>
                <option value="only" @selected(request('excluded') === 'only')>Only excluded</option>
            </select>
            @if(request()->hasAny(['search', 'inactive', 'active_pb', 'moved_money', 'cohort', 'excluded', 'step']))
                <a href="{{ route('admin.users.index') }}"
                   class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 transition-colors dark:border-gray-700 dark:text-gray-300 dark:hover:bg-gray-800">
                    Clear
                </a>
            @endif
        </form>

        {{-- Table --}}
        <div class="overflow-x-auto rounded-xl border border-gray-200 bg-white dark:border-gray-800 dark:bg-gray-900">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-800">
                <thead class="bg-gray-50 dark:bg-gray-800/50">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">User</th>
                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Account</th>
                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Joined</th>
                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">
                            <a href="{{ $sortLink('last_seen') }}" class="hover:text-gray-700 dark:hover:text-gray-200">Last seen {{ $sortArrow('last_seen') }}</a>
                        </th>
                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">
                            <a href="{{ $sortLink('active_days') }}" class="hover:text-gray-700 dark:hover:text-gray-200">Active 30d {{ $sortArrow('active_days') }}</a>
                        </th>
                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Time 30d</th>
                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Engagement</th>
                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Language</th>
                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Piggy Banks</th>
                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Status</th>
                        <th class="px-6 py-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                    @forelse($users as $user)
                        <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/40 transition-colors cursor-pointer"
                            onclick="window.location='{{ route('admin.users.show', $user) }}'">
                            <td class="px-6 py-4">
                                <div class="flex items-center gap-3">
                                    <div class="flex size-9 shrink-0 items-center justify-center rounded-full bg-violet-100 text-sm font-bold text-violet-700 dark:bg-violet-900/40 dark:text-violet-300">
                                        {{ strtoupper(substr($user->name, 0, 1)) }}
                                    </div>
                                    <div>
                                        <p class="text-sm font-medium text-gray-900 dark:text-white">
                                            {{ $user->name }}
                                            @if($user->isAdmin())
                                                <span class="ml-1 inline-flex items-center rounded-full bg-violet-100 px-1.5 py-0.5 text-xs font-medium text-violet-700 dark:bg-violet-900/40 dark:text-violet-300">Admin</span>
                                            @endif
                                            @if($user->isExcludedFromMetrics())
                                                <span class="ml-1 inline-flex items-center rounded-full bg-gray-100 px-1.5 py-0.5 text-xs font-medium text-gray-600 dark:bg-gray-800 dark:text-gray-300" title="Left out of every admin number">Excluded</span>
                                            @endif
                                        </p>
                                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ $user->email }}</p>
                                    </div>
                                </div>
                            </td>
                            {{--
                                Account (#592): how the account was created, any way in added later,
                                and whether the email is verified. Every account can also log in with
                                an email code, so that is never listed.
                            --}}
                            @php
                                $method = $user->registration_method;
                                [$methodLabel, $methodClasses] = match ($method) {
                                    \App\Models\User::REGISTRATION_EMAIL_CODE => ['Email code', 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300'],
                                    \App\Models\User::REGISTRATION_GOOGLE => ['Google', 'bg-sky-100 text-sky-700 dark:bg-sky-900/40 dark:text-sky-300'],
                                    \App\Models\User::REGISTRATION_PASSWORD => ['Password', 'bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-300'],
                                    default => ['Unknown', 'border border-dashed border-gray-300 text-gray-500 dark:border-gray-600 dark:text-gray-400'],
                                };
                                $addedLater = array_filter([
                                    $user->google_id && $method !== \App\Models\User::REGISTRATION_GOOGLE ? 'Google' : null,
                                    $user->hasPassword() && $method !== \App\Models\User::REGISTRATION_PASSWORD ? 'Password' : null,
                                ]);
                            @endphp
                            <td class="px-6 py-4 text-xs whitespace-nowrap">
                                <span class="inline-flex items-center rounded-full px-2 py-0.5 font-medium {{ $methodClasses }}" title="Signed up with">{{ $methodLabel }}</span>
                                @if($addedLater)
                                    <p class="mt-1 text-gray-500 dark:text-gray-400">{{ $method ? 'Also: ' : 'Has: ' }}{{ implode(', ', $addedLater) }}</p>
                                @endif
                                {{-- Created with a password that a later code or Google sign-in turned off, because the email had never been verified --}}
                                @if($method === \App\Models\User::REGISTRATION_PASSWORD && ! $user->hasPassword())
                                    <p class="mt-1 text-gray-500 dark:text-gray-400">Password removed</p>
                                @endif
                                @if(! $user->google_id)
                                    <p class="mt-1 text-gray-400 dark:text-gray-500">
                                        @if($user->email_verified_at)
                                            Verified: {{ $user->email_verified_at->format('M j, Y') }}
                                        @else
                                            <span class="text-amber-500 dark:text-amber-400">Not verified</span>
                                        @endif
                                    </p>
                                @endif
                            </td>
                            <td class="px-6 py-4 text-sm text-gray-600 dark:text-gray-400">
                                {{ $user->created_at->format('M j, Y') }}
                            </td>
                            <td class="px-6 py-4 text-sm text-gray-600 dark:text-gray-400"
                                @if($user->last_seen_at) title="{{ $user->last_seen_at->format('M j, Y H:i') }} UTC" @endif>
                                {{ $user->last_seen_at?->diffForHumans() ?? '—' }}
                            </td>
                            <td class="px-6 py-4">
                                @php
                                    $activeDays = $user->active_days_30_count;
                                    $hasAppDay = (bool) $user->via_app_30_max;
                                    $hasWebDay = (bool) $user->via_web_30_max;
                                @endphp
                                @if($activeDays === 0)
                                    <p class="text-sm text-gray-400 dark:text-gray-500">—</p>
                                @else
                                    <p class="text-sm text-gray-900 dark:text-white">{{ $activeDays }} {{ Str::plural('day', $activeDays) }}</p>
                                    <p class="mt-0.5 flex gap-1">
                                        @if($hasAppDay)
                                            <span class="inline-flex items-center rounded-full bg-violet-100 px-1.5 py-0.5 text-xs font-medium text-violet-700 dark:bg-violet-900/40 dark:text-violet-300">app</span>
                                        @endif
                                        @if($hasWebDay)
                                            <span class="inline-flex items-center rounded-full bg-sky-100 px-1.5 py-0.5 text-xs font-medium text-sky-700 dark:bg-sky-900/40 dark:text-sky-300">web</span>
                                        @endif
                                        @if(!$hasAppDay && !$hasWebDay)
                                            <span class="inline-flex items-center rounded-full bg-gray-100 px-1.5 py-0.5 text-xs font-medium text-gray-500 dark:bg-gray-800 dark:text-gray-400" title="Seen, but the visit source could not be attributed (e.g. a visit without JavaScript)">unknown</span>
                                        @endif
                                    </p>
                                @endif
                            </td>
                            <td class="px-6 py-4 text-sm text-gray-600 dark:text-gray-400">
                                @if($activeDays === 0)
                                    —
                                @else
                                    app {{ $formatSeconds($user->seconds_app_30_sum) }} · web {{ $formatSeconds($user->seconds_web_30_sum) }}
                                @endif
                            </td>
                            <td class="px-6 py-4">
                                <p class="flex flex-wrap gap-1">
                                    @if($user->has_active_pb)
                                        <span class="inline-flex items-center whitespace-nowrap rounded-full bg-green-100 px-2 py-0.5 text-xs font-medium text-green-700 dark:bg-green-900/30 dark:text-green-400">Active PB</span>
                                    @endif
                                    @if($user->has_moved_money)
                                        <span class="inline-flex items-center whitespace-nowrap rounded-full bg-indigo-100 px-2 py-0.5 text-xs font-medium text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300">Moved money</span>
                                    @endif
                                    @if($user->keeping_up_bank_id)
                                        <span class="inline-flex items-center whitespace-nowrap rounded-full bg-emerald-100 px-2 py-0.5 text-xs font-medium text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300" title="A scheduled piggy bank on track, or a classic one that got money in the last 90 days">Keeping up</span>
                                    @endif
                                    @if(!$user->has_active_pb && !$user->has_moved_money && !$user->keeping_up_bank_id)
                                        <span class="text-sm text-gray-400 dark:text-gray-500">—</span>
                                    @endif
                                </p>
                            </td>
                            <td class="px-6 py-4 text-sm text-gray-600 dark:text-gray-400 uppercase">
                                {{ $user->language ?? '—' }}
                            </td>
                            <td class="px-6 py-4">
                                <p class="text-sm text-gray-900 dark:text-white">{{ $user->piggy_banks_count }} total · {{ $user->active_piggy_banks_count }} active</p>
                                <p class="text-xs text-gray-400 dark:text-gray-500">{{ $user->connected_piggy_banks_count }} active in {{ $user->vaults_count }} {{ Str::plural('vault', $user->vaults_count) }}</p>
                            </td>
                            <td class="px-6 py-4">
                                @if($user->isSuspended())
                                    <span class="inline-flex items-center rounded-full bg-red-100 px-2.5 py-0.5 text-xs font-medium text-red-700 dark:bg-red-900/30 dark:text-red-400">
                                        Suspended
                                    </span>
                                @else
                                    <span class="inline-flex items-center rounded-full bg-green-100 px-2.5 py-0.5 text-xs font-medium text-green-700 dark:bg-green-900/30 dark:text-green-400">
                                        Active
                                    </span>
                                @endif
                            </td>
                            <td class="px-6 py-4 text-right">
                                <a href="{{ route('admin.users.show', $user) }}"
                                   class="text-sm font-medium text-violet-600 hover:text-violet-800 dark:text-violet-400 dark:hover:text-violet-200">
                                    View →
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="11" class="px-6 py-12 text-center text-sm text-gray-500 dark:text-gray-400">
                                No users found.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- Pagination --}}
        @if($users->hasPages())
            <div class="mt-4">
                {{ $users->links() }}
            </div>
        @endif
    </div>
</x-admin-layout>
