{{-- The link between the code form and the password form (#592). $toPassword picks the direction. --}}
<a href="{{ $href }}" class="mt-5 mx-auto flex w-fit items-center gap-1.5 text-sm font-semibold text-indigo-600 hover:text-indigo-700">
    @if ($toPassword)
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>
        {{ __('auth_use_password') }}
    @else
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2.5"/><path d="M3.5 7l8.5 6 8.5-6"/></svg>
        {{ __('auth_use_email_code') }}
    @endif
</a>
