<x-admin-layout>
    @section('title', $cohort->name)

    <div class="space-y-6">

        {{-- Back link --}}
        <a href="{{ route('admin.cohorts.index') }}"
           class="inline-flex items-center gap-1 text-sm text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200">
            ← Back to Cohorts
        </a>

        {{-- Cohort card --}}
        <div class="rounded-xl border border-gray-200 bg-white p-6 dark:border-gray-800 dark:bg-gray-900 max-w-2xl">
            <h2 class="text-xl font-bold text-gray-900 dark:text-white">{{ $cohort->name }}</h2>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                {{ $cohort->entries->count() }} {{ Str::plural('person', $cohort->entries->count()) }} · created {{ $cohort->created_at->format('M j, Y') }}
            </p>
            <form method="POST" action="{{ route('admin.cohorts.update', $cohort) }}" class="mt-4 flex flex-wrap items-center gap-2">
                @csrf @method('PATCH')
                <label for="start_date" class="text-sm text-gray-500 dark:text-gray-400">Engagement window since</label>
                <input
                    type="date"
                    id="start_date"
                    name="start_date"
                    value="{{ $cohort->effectiveStartDate() }}"
                    max="{{ now()->toDateString() }}"
                    class="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-sm shadow-xs focus:border-violet-500 focus:ring-violet-500 dark:border-gray-700 dark:bg-gray-900 dark:text-white"
                >
                <button type="submit"
                        class="cursor-pointer rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50 transition-colors dark:border-gray-700 dark:text-gray-300 dark:hover:bg-gray-800">
                    Save
                </button>
            </form>
            @error('start_date')
                <p class="mt-1 text-xs text-red-500">{{ $message }}</p>
            @enderror
            <p class="mt-2 text-xs text-gray-400 dark:text-gray-500">
                Active days and time below count from this date (defaults to the cohort's creation day).
                @if($cohort->effectiveStartDate() < '2026-08-03')
                    Engagement capture began Aug 3, 2026 — days before that are dark, even inside the window.
                @endif
            </p>
        </div>

        {{-- Add emails --}}
        <div class="rounded-xl border border-gray-200 bg-white p-6 dark:border-gray-800 dark:bg-gray-900 max-w-2xl">
            <h3 class="text-sm font-semibold text-gray-900 dark:text-white">Add people</h3>
            <form method="POST" action="{{ route('admin.cohorts.entries.store', $cohort) }}" class="mt-3 space-y-3">
                @csrf
                <div>
                    <textarea
                        name="emails"
                        rows="3"
                        placeholder="Paste emails separated by newlines, commas, or spaces…"
                        class="w-full rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm shadow-xs focus:border-violet-500 focus:ring-violet-500 dark:border-gray-700 dark:bg-gray-900 dark:text-white dark:placeholder-gray-500"
                    >{{ old('emails') }}</textarea>
                    @error('emails')
                        <p class="mt-1 text-xs text-red-500">{{ $message }}</p>
                    @enderror
                </div>
                <button type="submit"
                        class="cursor-pointer rounded-lg bg-violet-600 px-4 py-2 text-sm font-medium text-white hover:bg-violet-700 transition-colors">
                    Add to Cohort
                </button>
            </form>
        </div>

        {{-- Funnel --}}
        @php
            $formatSeconds = function (?int $seconds): string {
                $seconds = $seconds ?? 0;
                if ($seconds < 60) {
                    return $seconds.'s';
                }

                return intdiv($seconds, 60).'m';
            };
        @endphp
        <div class="overflow-x-auto rounded-xl border border-gray-200 bg-white dark:border-gray-800 dark:bg-gray-900">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-800">
                <thead class="bg-gray-50 dark:bg-gray-800/50">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Person</th>
                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Registered</th>
                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Verified</th>
                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Last seen</th>
                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Active since {{ ($cohort->start_date ?? $cohort->created_at)->format('M j') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Time since {{ ($cohort->start_date ?? $cohort->created_at)->format('M j') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Engagement</th>
                        <th class="px-6 py-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                    @forelse($cohort->entries as $entry)
                        @php $member = $usersByEmail[$entry->email] ?? null; @endphp
                        <tr>
                            <td class="px-6 py-4">
                                @if($member)
                                    <a href="{{ route('admin.users.show', $member) }}"
                                       class="text-sm font-medium text-violet-600 hover:text-violet-800 dark:text-violet-400 dark:hover:text-violet-200">
                                        {{ $member->name }}
                                    </a>
                                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ $entry->email }}</p>
                                @else
                                    <p class="text-sm text-gray-900 dark:text-white">{{ $entry->email }}</p>
                                @endif
                            </td>
                            <td class="px-6 py-4 text-sm">
                                @if($member)
                                    <span class="text-gray-600 dark:text-gray-400">{{ $member->created_at->format('M j, Y') }}</span>
                                @else
                                    <span class="inline-flex items-center rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-500 dark:bg-gray-800 dark:text-gray-400">Not registered</span>
                                @endif
                            </td>
                            <td class="px-6 py-4 text-sm text-gray-600 dark:text-gray-400">
                                @if($member && ($member->google_id || $member->email_verified_at))
                                    <span class="text-green-600 dark:text-green-400">Yes</span>
                                @elseif($member)
                                    <span class="text-amber-500 dark:text-amber-400">No</span>
                                @else
                                    —
                                @endif
                            </td>
                            <td class="px-6 py-4 text-sm text-gray-600 dark:text-gray-400"
                                @if($member?->last_seen_at) title="{{ $member->last_seen_at->format('M j, Y H:i') }} UTC" @endif>
                                {{ $member?->last_seen_at?->diffForHumans() ?? '—' }}
                            </td>
                            <td class="px-6 py-4 text-sm text-gray-600 dark:text-gray-400">
                                @if($member && $member->active_days_window_count > 0)
                                    {{ $member->active_days_window_count }} {{ Str::plural('day', $member->active_days_window_count) }}
                                @else
                                    —
                                @endif
                            </td>
                            <td class="px-6 py-4 text-sm text-gray-600 dark:text-gray-400">
                                @if($member && $member->active_days_window_count > 0)
                                    app {{ $formatSeconds($member->seconds_app_window_sum) }} · web {{ $formatSeconds($member->seconds_web_window_sum) }}
                                @else
                                    —
                                @endif
                            </td>
                            <td class="px-6 py-4">
                                @if($member)
                                    <p class="flex flex-wrap gap-1">
                                        @if($member->has_active_pb)
                                            <span class="inline-flex items-center rounded-full bg-green-100 px-2 py-0.5 text-xs font-medium text-green-700 dark:bg-green-900/30 dark:text-green-400">Active PB</span>
                                        @endif
                                        @if($member->has_moved_money)
                                            <span class="inline-flex items-center rounded-full bg-indigo-100 px-2 py-0.5 text-xs font-medium text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300">Moved money</span>
                                        @endif
                                        @if(!$member->has_active_pb && !$member->has_moved_money)
                                            <span class="text-sm text-gray-400 dark:text-gray-500">—</span>
                                        @endif
                                    </p>
                                @else
                                    <span class="text-sm text-gray-400 dark:text-gray-500">—</span>
                                @endif
                            </td>
                            <td class="px-6 py-4 text-right">
                                <form method="POST" action="{{ route('admin.cohorts.entries.destroy', [$cohort, $entry]) }}"
                                      onsubmit="return confirm('Remove ' + @js($entry->email) + ' from this cohort?')">
                                    @csrf @method('DELETE')
                                    <button type="submit"
                                            class="cursor-pointer text-sm font-medium text-red-500 hover:text-red-700 dark:hover:text-red-400">
                                        Remove
                                    </button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="px-6 py-12 text-center text-sm text-gray-500 dark:text-gray-400">
                                Nobody on this list yet. Paste emails above.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- Delete cohort --}}
        <form method="POST" action="{{ route('admin.cohorts.destroy', $cohort) }}"
              onsubmit="return confirm('Delete cohort ' + @js($cohort->name) + ' and its list? User accounts are not affected.')">
            @csrf @method('DELETE')
            <button type="submit"
                    class="cursor-pointer rounded-lg bg-red-600 px-4 py-2 text-sm font-medium text-white hover:bg-red-700 transition-colors">
                Delete Cohort
            </button>
        </form>

    </div>
</x-admin-layout>
