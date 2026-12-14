@section('title', __('faq.page_title') . ' - ' . __('app_name'))
@section('meta_description', __('faq.meta_description'))
@section('og_title', __('faq.page_title') . ' - ' . __('app_name'))
@section('og_description', __('faq.meta_description'))

<x-app-layout>
    {{-- faqSearch (resources/js/faq-search.js) filters the rows below as the visitor types. Without
         JavaScript the search field stays hidden by x-cloak and the page is complete as rendered. --}}
    <div class="mx-auto flex max-w-3xl flex-col gap-8 px-4 pt-10 pb-14 text-gray-800"
         x-data="faqSearch(@js(['labels' => ['zero' => __('faq.search_count_zero'), 'one' => __('faq.search_count_one'), 'other' => __('faq.search_count_other')]]))">
        <div class="flex flex-col gap-3">
            <h1 class="text-[28px] leading-tight font-bold text-gray-900">{{ __('faq.heading') }}</h1>
            <p class="text-gray-600">{{ __('faq.intro') }}</p>
        </div>

        @if($faqs->isEmpty())
            <p class="text-gray-600">{{ __('faq.empty') }}</p>
        @else
            @php
                $faqSchema = json_encode([
                    '@context' => 'https://schema.org',
                    '@type' => 'FAQPage',
                    'mainEntity' => $faqs->map(fn ($faq) => [
                        '@type' => 'Question',
                        'name' => $faq->display('question'),
                        'acceptedAnswer' => ['@type' => 'Answer', 'text' => $faq->display('answer')],
                    ])->all(),
                ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);
            @endphp
            @if($faqSchema !== false)
                <script type="application/ld+json">{!! $faqSchema !!}</script>
            @endif

            <div class="flex flex-col gap-3.5">
                <div x-cloak class="relative flex items-center">
                    <label for="faq-search" class="sr-only">{{ __('faq.search_label') }}</label>
                    <svg class="pointer-events-none absolute left-4 size-5 text-gray-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                        <circle cx="11" cy="11" r="7"/>
                        <path d="M20 20l-3.5-3.5"/>
                    </svg>
                    <input id="faq-search" type="search" autocomplete="off" x-model="query" x-ref="search"
                           placeholder="{{ __('faq.search_placeholder') }}"
                           class="h-[52px] w-full rounded-xl border border-gray-300 bg-white pr-[52px] pl-[46px] text-base text-gray-900 focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500 [&::-webkit-search-cancel-button]:hidden">
                    <button type="button" x-show="active" @click="clear()" aria-label="{{ __('faq.search_clear') }}"
                            class="absolute right-1 flex size-11 cursor-pointer items-center justify-center text-gray-500 hover:text-gray-700 focus-visible:rounded-lg focus-visible:outline-2 focus-visible:outline-indigo-500">
                        <svg class="size-[18px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true">
                            <path d="M6 6l12 12M18 6L6 18"/>
                        </svg>
                    </button>
                </div>
                <p role="status" x-cloak x-show="active" x-text="status" class="text-sm text-gray-600"></p>
                <nav aria-label="{{ __('faq.topics_label') }}" x-show="!active" class="flex flex-wrap gap-2">
                    @foreach($groups as $group)
                        @if($group['category'])
                            <a href="#topic-{{ $group['category']->value }}"
                               class="inline-flex min-h-9 items-center rounded-full border border-gray-300 bg-white px-3.5 text-sm font-medium text-gray-700 hover:border-gray-400 focus-visible:outline-2 focus-visible:outline-indigo-500">
                                {{ $group['category']->label() }}
                            </a>
                        @endif
                    @endforeach
                </nav>
            </div>

            @foreach($groups as $group)
                {{-- A group with no category holds the rows the admin has not put in a group yet (#913). --}}
                <section class="flex flex-col gap-3" data-faq-group
                         @if($group['category']) id="topic-{{ $group['category']->value }}" aria-labelledby="topic-{{ $group['category']->value }}-h" @endif>
                    @if($group['category'])
                        <h2 id="topic-{{ $group['category']->value }}-h" class="text-lg leading-[1.4] font-bold text-gray-900">{{ $group['category']->label() }}</h2>
                    @endif
                    {{-- A row gets its top line only when a visible row sits above it in the card. --}}
                    <div class="overflow-hidden rounded-2xl border border-gray-300 bg-white [&>details:not([hidden])~details:not([hidden])]:border-t">
                        @foreach($group['faqs'] as $faq)
                            <details data-faq-row class="group border-gray-200 open:bg-indigo-50/60">
                                <summary class="flex min-h-14 cursor-pointer list-none items-center justify-between gap-4 px-[20px] py-4 leading-[1.45] font-semibold text-gray-900 group-open:text-indigo-800 focus-visible:rounded-2xl focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-indigo-500 [&::-webkit-details-marker]:hidden">
                                    <span data-faq-question>{{ $faq->display('question') }}</span>
                                    <svg class="size-5 shrink-0 text-gray-500 transition-transform group-open:rotate-180" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
                                    </svg>
                                </summary>
                                <div data-faq-answer class="whitespace-pre-line px-[20px] pb-5 leading-[1.65] text-gray-700">{{ $faq->display('answer') }}</div>
                            </details>
                        @endforeach
                    </div>
                </section>
            @endforeach

            <div x-cloak x-show="none" class="flex flex-col gap-1.5 rounded-2xl border border-gray-300 bg-white px-6 py-7">
                <p class="font-semibold text-gray-900">{{ __('faq.search_none') }}</p>
                <p class="text-gray-600">{{ __('faq.search_none_hint') }}</p>
            </div>
        @endif

        <div class="rounded-xl bg-indigo-50 p-6">
            <p class="font-medium text-gray-800">{{ __('faq.still_question') }}</p>
            <div class="mt-4 flex flex-wrap gap-3">
                <button type="button"
                        x-data
                        @click="$dispatch('open-support-chat')"
                        class="inline-flex min-h-11 max-w-full flex-[1_1_200px] cursor-pointer items-center justify-center gap-2 rounded-lg bg-indigo-600 px-6 py-2.5 font-semibold text-white hover:bg-indigo-700 transition-colors">
                    <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/>
                    </svg>
                    {{ __('faq.chat_button') }}
                </button>
                <a href="{{ localizedRoute('localized.create-piggy-bank.choose-type') }}"
                   class="inline-flex min-h-11 flex-[1_1_200px] items-center justify-center rounded-lg border border-indigo-600 bg-white px-6 py-2.5 font-semibold text-indigo-700 hover:bg-indigo-100 transition-colors">
                    {{ __('faq.create_button') }}
                </a>
            </div>
            {{-- Official Google Play badge, as on the welcome page; hidden inside the Android app by activity-heartbeat.js.
                 The image has a built-in transparent margin of about 13px at this height, so negative
                 margins line its visible edge up with the buttons. Only the English image has that
                 margin at its sides; the French and Turkish ones reach their edges, so they get no pull. --}}
            <a href="https://play.google.com/store/apps/details?id=com.akluma.app&amp;referrer=utm_source%3Dakluma.com%26utm_medium%3Dfaq"
               target="_blank" rel="noopener noreferrer" data-hide-in-twa class="-mb-3 flex justify-center sm:inline-flex sm:justify-start {{ app()->getLocale() === 'en' ? 'sm:-ml-3' : '' }}">
                <img src="{{ asset('images/google-play-badge-' . app()->getLocale() . '.png') }}"
                     alt="{{ __('google_play_badge_alt') }}" width="646" height="250" class="h-20 w-auto">
            </a>
        </div>
    </div>
</x-app-layout>
