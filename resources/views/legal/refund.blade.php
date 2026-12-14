@section('title', __('refund.title') . ' - ' . __('app_name'))
@section('og_title', __('refund.title') . ' - ' . __('app_name'))

<x-app-layout>
    <div class="max-w-3xl mx-auto px-4 py-10 text-gray-800">
        <h1 class="text-2xl font-bold mb-6">{{ __('refund.title') }}</h1>

        <p class="mb-4">{{ __('refund.updated') }}</p>

        <h2 class="font-semibold mt-6 mb-2">{{ __('refund.window_title') }}</h2>
        <p class="mb-4">{{ __('refund.window_text') }}</p>

        <h2 class="font-semibold mt-6 mb-2">{{ __('refund.request_title') }}</h2>
        <p class="mb-4">{!! nl2br(e(__('refund.request_text'))) !!}</p>
        <p class="mb-4">{!! __('refund.request_paddle') !!}</p>

        <h2 class="font-semibold mt-6 mb-2">{{ __('refund.cancel_title') }}</h2>
        <p class="mb-4">{{ __('refund.cancel_text') }}</p>

        <h2 class="font-semibold mt-6 mb-2">{{ __('refund.after_title') }}</h2>
        <p class="mb-4">{{ __('refund.after_text') }}</p>

        <h2 class="font-semibold mt-6 mb-2">{{ __('refund.rights_title') }}</h2>
        <p class="mb-4">{{ __('refund.rights_text') }}</p>

        <h2 class="font-semibold mt-6 mb-2">{{ __('refund.contact_title') }}</h2>
        <p class="mb-4">
            {{ __('refund.contact_intro') }}

            <span class="inline-flex items-center space-x-1">
        <span class="help-email">contact@akluma.com</span>
        <button class="help-copy-btn" title="{{ __('copy_email_title') }}">
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect>
                <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path>
            </svg>
        </button>
    </span>

            {{ __('refund.contact_linkedin') }}
            <a
                href="https://www.linkedin.com/in/ubeydullah-kele%C5%9F-2221a915/"
                target="_blank"
                rel="noopener noreferrer"
                class="text-blue-500 hover:underline"
            >
                Ubeydullah Keleş
            </a>.
        </p>
    </div>
</x-app-layout>
