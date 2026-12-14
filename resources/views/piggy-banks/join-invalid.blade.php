{{-- An invite address that matches no link, or /join with no invite in the session (#576). --}}
@section('title', __('join_page_title').' - '.__('app_name'))

<x-guest-layout>
    <h1 class="text-lg font-semibold text-gray-900">{{ __('join_invalid_title') }}</h1>
    <p class="mt-2 text-sm text-gray-700">{{ __('join_invalid_text') }}</p>

    @auth
        <a href="{{ localizedRoute('localized.piggy-banks.index') }}"
           class="mt-4 inline-flex min-h-11 items-center justify-center rounded-md bg-blue-600 px-4 font-medium text-white hover:bg-blue-700">
            {{ __('join_go_to_piggy_banks') }}
        </a>
    @endauth
</x-guest-layout>
