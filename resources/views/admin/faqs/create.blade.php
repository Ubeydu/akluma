<x-admin-layout>
    @section('title', 'New FAQ')

    <div class="space-y-6">
        <a href="{{ route('admin.faqs.index', ['locale' => $locale]) }}"
           class="text-sm font-medium text-violet-600 hover:text-violet-800 dark:text-violet-400 dark:hover:text-violet-200">← Back to FAQ</a>

        <form method="POST" action="{{ route('admin.faqs.store') }}"
              class="max-w-2xl space-y-5 rounded-xl border border-gray-200 bg-white p-6 dark:border-gray-800 dark:bg-gray-900">
            @csrf
            @include('admin.faqs.form', ['faq' => null])

            <div class="flex items-center gap-4 border-t border-gray-100 pt-5 dark:border-gray-800">
                <button type="submit"
                        class="cursor-pointer rounded-lg bg-violet-600 px-4 py-2 text-sm font-medium text-white hover:bg-violet-700 transition-colors">
                    Create FAQ
                </button>
                <a href="{{ route('admin.faqs.index', ['locale' => $locale]) }}"
                   onclick="return confirm('Discard this FAQ? What you typed will be lost.')"
                   class="text-sm font-medium text-gray-600 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white">
                    Cancel
                </a>
            </div>
        </form>
    </div>
</x-admin-layout>
