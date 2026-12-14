{{-- Primary action on the sign-in pages (#592). The logged-in app keeps x-primary-button. --}}
<button {{ $attributes->merge(['type' => 'submit', 'class' => 'flex w-full items-center justify-center gap-2 h-12 px-4 rounded-xl bg-indigo-600 text-base font-semibold text-white hover:bg-indigo-700 focus:outline-hidden focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 transition-colors cursor-pointer disabled:opacity-45 disabled:cursor-not-allowed']) }}>
    {{ $slot }}
</button>
