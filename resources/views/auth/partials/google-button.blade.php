{{-- Google sign-in, the first way in on both pages (#592). The script sends the browser timezone and language along. --}}
<a href="{{ route('auth.google.redirect') }}"
   id="google-auth-btn"
   class="flex items-center justify-center w-full gap-3 h-12 px-4 border border-gray-300 rounded-xl bg-white hover:bg-gray-50 transition-colors cursor-pointer">
    <x-google-icon />
    <span class="text-[15px] font-semibold text-akluma-navy">{{ __('auth_continue_with_google') }}</span>
</a>

<script>
    document.getElementById('google-auth-btn').addEventListener('click', function(e) {
        e.preventDefault();
        const tz = Intl.DateTimeFormat().resolvedOptions().timeZone;
        const lang = document.getElementById('language') ? document.getElementById('language').value : '{{ session('locale', app()->getLocale()) }}';
        window.location.href = '{{ route('auth.google.redirect') }}' + '?timezone=' + encodeURIComponent(tz) + '&language=' + encodeURIComponent(lang);
    });
</script>

<div class="flex items-center gap-3 my-5">
    <div class="h-px grow bg-gray-200"></div>
    <span class="text-[13px] text-gray-500">{{ __('or') }}</span>
    <div class="h-px grow bg-gray-200"></div>
</div>
