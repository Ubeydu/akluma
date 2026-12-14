@section('title', __('premium_thanks.title') . ' - ' . __('app_name'))

{{--
    Where Paddle's checkout sends a buyer (#985). It promises nothing it cannot know: the
    webhook that writes the grant can arrive after this page loads, so it never reads
    hasPremium().
--}}
<x-app-layout>
    <div class="max-w-xl mx-auto px-4 py-16 text-gray-800">
        <section class="flex flex-col gap-4 rounded-xl border border-gray-200 bg-white p-8 shadow-sm">
            <h1 class="text-2xl font-bold text-gray-900">{{ __('premium_thanks.title') }}</h1>
            <p>{{ __('premium_thanks.active_soon') }}</p>
            <p class="text-sm text-gray-600">{{ __('premium_thanks.receipt') }}</p>
            <div class="mt-2 flex flex-wrap gap-3">
                <a href="{{ localizedRoute('localized.statistics') }}"
                   class="inline-flex min-h-11 items-center justify-center rounded-lg bg-indigo-600 px-5 font-semibold text-white hover:bg-indigo-700">{{ __('premium_thanks.open_statistics') }}</a>
                <a href="{{ localizedRoute('localized.profile.edit') }}#premium"
                   class="inline-flex min-h-11 items-center justify-center rounded-lg border border-indigo-300 bg-white px-5 font-semibold text-indigo-700 hover:bg-indigo-50">{{ __('premium_thanks.see_profile') }}</a>
            </div>
        </section>
    </div>
</x-app-layout>
