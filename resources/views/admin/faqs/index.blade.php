<x-admin-layout>
    @section('title', 'FAQ')

    <div class="space-y-6">

        <div class="flex flex-wrap items-center justify-between gap-4">
            <nav class="flex flex-wrap gap-2" aria-label="Language">
                @foreach($locales as $code)
                    <a href="{{ route('admin.faqs.index', ['locale' => $code]) }}"
                       @if($code === $locale) aria-current="page" @endif
                       class="rounded-lg px-3 py-1.5 text-sm font-medium transition-colors
                              {{ $code === $locale ? 'bg-violet-600 text-white' : 'border border-gray-300 text-gray-600 hover:bg-gray-100 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-gray-800' }}">
                        {{ strtoupper($code) }} <span class="opacity-75">{{ $counts[$code] ?? 0 }}</span>
                    </a>
                @endforeach
            </nav>
            <a href="{{ route('admin.faqs.create', ['locale' => $locale]) }}"
               class="rounded-lg bg-violet-600 px-4 py-2 text-sm font-medium text-white hover:bg-violet-700 transition-colors">
                New FAQ
            </a>
        </div>

        @forelse($groups as $group)
            <section class="space-y-3">
                <h2 class="text-sm font-semibold text-gray-900 dark:text-white">{{ $group['heading'] }}</h2>
                <div class="overflow-x-auto rounded-xl border border-gray-200 bg-white dark:border-gray-800 dark:bg-gray-900">
                    <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-800">
                        <thead class="bg-gray-50 dark:bg-gray-800/50">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Move</th>
                                <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Question</th>
                                <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Status</th>
                                <th class="px-6 py-3"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @foreach($group['faqs'] as $faq)
                                <tr>
                                    <td class="whitespace-nowrap px-6 py-3">
                                        <div class="flex gap-1">
                                            @foreach(['up' => 'M5 15l7-7 7 7', 'down' => 'M19 9l-7 7-7-7'] as $direction => $path)
                                                @if(($direction === 'up' && ! $loop->parent->first) || ($direction === 'down' && ! $loop->parent->last))
                                                    <form method="POST" action="{{ route('admin.faqs.move', $faq) }}">
                                                        @csrf
                                                        @method('PATCH')
                                                        <input type="hidden" name="direction" value="{{ $direction }}">
                                                        <button type="submit" aria-label="Move {{ $direction }}"
                                                                class="flex size-8 cursor-pointer items-center justify-center rounded-md border border-gray-300 text-gray-600 hover:bg-gray-100 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-gray-800">
                                                            <svg class="size-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="{{ $path }}"/>
                                                            </svg>
                                                        </button>
                                                    </form>
                                                @else
                                                    <span class="size-8"></span>
                                                @endif
                                            @endforeach
                                        </div>
                                    </td>
                                    <td class="px-6 py-3 text-sm text-gray-900 dark:text-white">{{ $faq->question }}</td>
                                    <td class="whitespace-nowrap px-6 py-3">
                                        @if($faq->is_published)
                                            <span class="rounded-full bg-green-100 px-2 py-0.5 text-xs font-semibold text-green-800 dark:bg-green-950 dark:text-green-300">Published</span>
                                        @else
                                            <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs font-semibold text-gray-600 dark:bg-gray-800 dark:text-gray-400">Draft</span>
                                        @endif
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-3 text-right">
                                        <div class="flex items-center justify-end gap-4">
                                            <a href="{{ route('admin.faqs.edit', $faq) }}"
                                               class="text-sm font-medium text-violet-600 hover:text-violet-800 dark:text-violet-400 dark:hover:text-violet-200">
                                                Edit
                                            </a>
                                            <form method="POST" action="{{ route('admin.faqs.destroy', $faq) }}"
                                                  onsubmit="return confirm('Delete this FAQ? This cannot be undone.')">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="cursor-pointer text-sm font-medium text-red-600 hover:text-red-800 dark:text-red-400 dark:hover:text-red-300">
                                                    Delete
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @empty
            <div class="rounded-xl border border-gray-200 bg-white px-6 py-12 text-center text-sm text-gray-500 dark:border-gray-800 dark:bg-gray-900 dark:text-gray-400">
                No FAQs in this language yet.
            </div>
        @endforelse

        <p class="text-xs text-gray-500 dark:text-gray-400">
            This is the order the public page shows. The arrows move a question within its group. A new FAQ goes to the bottom of its group.
        </p>
    </div>
</x-admin-layout>
