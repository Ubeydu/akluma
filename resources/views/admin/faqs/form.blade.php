{{-- Shared fields for admin/faqs/create and admin/faqs/edit. Expects $locales, $faq (null on create) and $locale. --}}
<div>
    <label for="locale" class="block text-sm font-medium text-gray-700 dark:text-gray-200">Language</label>
    <select id="locale" name="locale"
            class="mt-1 w-full sm:w-60 rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm shadow-xs focus:border-violet-500 focus:ring-violet-500 dark:border-gray-700 dark:bg-gray-900 dark:text-white">
        @foreach($locales as $code)
            <option value="{{ $code }}" @selected(old('locale', $faq?->locale ?? $locale) === $code)>{{ strtoupper($code) }}</option>
        @endforeach
    </select>
    @error('locale')
        <p class="mt-1 text-xs text-red-500">{{ $message }}</p>
    @enderror
</div>

<div>
    <label for="category" class="block text-sm font-medium text-gray-700 dark:text-gray-200">Group</label>
    <select id="category" name="category"
            class="mt-1 w-full sm:w-60 rounded-lg border bg-white px-3 py-2 text-sm shadow-xs focus:border-violet-500 focus:ring-violet-500 dark:bg-gray-900 dark:text-white {{ $errors->has('category') ? 'border-red-400' : 'border-gray-300 dark:border-gray-700' }}">
        @if($faq?->category === null)
            <option value="">Pick a group</option>
        @endif
        @foreach(\App\Enums\FaqCategory::cases() as $category)
            <option value="{{ $category->value }}" @selected(old('category', $faq?->category?->value) === $category->value)>{{ __('faq.category.' . $category->value, [], 'en') }}</option>
        @endforeach
    </select>
    @error('category')
        <p class="mt-1 text-xs text-red-500">{{ $message }}</p>
    @enderror
</div>

<div>
    <label for="question" class="block text-sm font-medium text-gray-700 dark:text-gray-200">Question</label>
    <input type="text" id="question" name="question" value="{{ old('question', $faq?->question) }}" maxlength="255"
           class="mt-1 w-full rounded-lg border px-4 py-2 text-sm shadow-xs focus:border-violet-500 focus:ring-violet-500 dark:bg-gray-900 dark:text-white {{ $errors->has('question') ? 'border-red-400' : 'border-gray-300 dark:border-gray-700' }}">
    @error('question')
        <p class="mt-1 text-xs text-red-500">{{ $message }}</p>
    @enderror
</div>

<div>
    <label for="answer" class="block text-sm font-medium text-gray-700 dark:text-gray-200">Answer</label>
    <textarea id="answer" name="answer" rows="8"
              class="mt-1 w-full rounded-lg border px-4 py-2 text-sm shadow-xs focus:border-violet-500 focus:ring-violet-500 dark:bg-gray-900 dark:text-white {{ $errors->has('answer') ? 'border-red-400' : 'border-gray-300 dark:border-gray-700' }}">{{ old('answer', $faq?->answer) }}</textarea>
    @error('answer')
        <p class="mt-1 text-xs text-red-500">{{ $message }}</p>
    @enderror
    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Plain text. Line breaks are kept; links and formatting are not supported.</p>
</div>

<div class="flex items-center gap-2">
    <input type="hidden" name="is_published" value="0">
    <input type="checkbox" id="is_published" name="is_published" value="1"
           @checked(old('is_published', $faq?->is_published ?? false))
           class="size-4 rounded border-gray-300 text-violet-600 focus:ring-violet-500 dark:border-gray-700 dark:bg-gray-900">
    <label for="is_published" class="text-sm text-gray-700 dark:text-gray-200">Published (visible on the public page)</label>
</div>
