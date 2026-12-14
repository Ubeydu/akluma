<p class="mt-4 text-[13px] leading-[19px] text-center text-gray-500">
    {!! __('By continuing, you agree to our :terms and :privacy.', [
        'terms' => '<a href="' . route('localized.terms.' . app()->getLocale(), ['locale' => app()->getLocale()]) . '" class="underline text-gray-700 hover:text-akluma-navy">' . __('terms.title') . '</a>',
        'privacy' => '<a href="' . route('localized.privacy.' . app()->getLocale(), ['locale' => app()->getLocale()]) . '" class="underline text-gray-700 hover:text-akluma-navy">' . __('privacy.title') . '</a>',
    ]) !!}
</p>
