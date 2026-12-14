<x-admin-layout>
    @section('title', 'Cohorts')

    <div class="space-y-6">

        {{-- Create form --}}
        <div class="rounded-xl border border-gray-200 bg-white p-6 dark:border-gray-800 dark:bg-gray-900 max-w-2xl">
            <h2 class="text-sm font-semibold text-gray-900 dark:text-white">New cohort</h2>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                A named email list (e.g. "Family testers"). Paste emails separated by newlines, commas, or spaces — people without an account are kept on the list and matched when they register.
            </p>
            <form method="POST" action="{{ route('admin.cohorts.store') }}" class="mt-4 space-y-3">
                @csrf
                <div>
                    <input
                        type="text"
                        name="name"
                        value="{{ old('name') }}"
                        placeholder="Cohort name…"
                        class="w-full sm:w-80 rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm shadow-xs focus:border-violet-500 focus:ring-violet-500 dark:border-gray-700 dark:bg-gray-900 dark:text-white dark:placeholder-gray-500"
                    >
                    @error('name')
                        <p class="mt-1 text-xs text-red-500">{{ $message }}</p>
                    @enderror
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <label for="start_date" class="text-sm text-gray-500 dark:text-gray-400">Engagement window since</label>
                    <input
                        type="date"
                        id="start_date"
                        name="start_date"
                        value="{{ old('start_date') }}"
                        max="{{ now()->toDateString() }}"
                        class="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-sm shadow-xs focus:border-violet-500 focus:ring-violet-500 dark:border-gray-700 dark:bg-gray-900 dark:text-white"
                    >
                    <span class="text-xs text-gray-400 dark:text-gray-500">optional — defaults to today</span>
                    @error('start_date')
                        <p class="w-full text-xs text-red-500">{{ $message }}</p>
                    @enderror
                </div>
                <div>
                    <textarea
                        name="emails"
                        rows="4"
                        placeholder="Paste emails here (optional — you can add them later)…"
                        class="w-full rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm shadow-xs focus:border-violet-500 focus:ring-violet-500 dark:border-gray-700 dark:bg-gray-900 dark:text-white dark:placeholder-gray-500"
                    >{{ old('emails') }}</textarea>
                    @error('emails')
                        <p class="mt-1 text-xs text-red-500">{{ $message }}</p>
                    @enderror
                </div>
                <button type="submit"
                        class="cursor-pointer rounded-lg bg-violet-600 px-4 py-2 text-sm font-medium text-white hover:bg-violet-700 transition-colors">
                    Create Cohort
                </button>
            </form>
        </div>

        {{-- Cohort list --}}
        <div class="overflow-x-auto rounded-xl border border-gray-200 bg-white dark:border-gray-800 dark:bg-gray-900">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-800">
                <thead class="bg-gray-50 dark:bg-gray-800/50">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Cohort</th>
                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">People</th>
                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Created</th>
                        <th class="px-6 py-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                    @forelse($cohorts as $cohort)
                        <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/40 transition-colors cursor-pointer"
                            onclick="window.location='{{ route('admin.cohorts.show', $cohort) }}'">
                            <td class="px-6 py-4 text-sm font-medium text-gray-900 dark:text-white">{{ $cohort->name }}</td>
                            <td class="px-6 py-4 text-sm text-gray-600 dark:text-gray-400">{{ $cohort->entries_count }}</td>
                            <td class="px-6 py-4 text-sm text-gray-600 dark:text-gray-400">{{ $cohort->created_at->format('M j, Y') }}</td>
                            <td class="px-6 py-4 text-right">
                                <a href="{{ route('admin.cohorts.show', $cohort) }}"
                                   class="text-sm font-medium text-violet-600 hover:text-violet-800 dark:text-violet-400 dark:hover:text-violet-200">
                                    View →
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="px-6 py-12 text-center text-sm text-gray-500 dark:text-gray-400">
                                No cohorts yet. Create one above.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</x-admin-layout>
