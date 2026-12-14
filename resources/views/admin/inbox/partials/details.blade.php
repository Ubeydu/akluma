{{-- Who the founder is talking to (#771). $active is the conversation. --}}
@php
    $user = $active->user;
@endphp
<dl class="grid grid-cols-2 gap-x-4 gap-y-3 text-sm lg:grid-cols-1">
    @if ($user !== null)
        <div class="flex flex-col gap-0.5">
            <dt class="text-gray-500 dark:text-gray-400">Timezone</dt>
            <dd class="text-gray-900 dark:text-gray-100">{{ $user->timezone ?? '—' }}</dd>
        </div>
        <div class="flex flex-col gap-0.5">
            <dt class="text-gray-500 dark:text-gray-400">Joined</dt>
            <dd class="text-gray-900 dark:text-gray-100">{{ $user->created_at->format('j M Y') }}</dd>
        </div>
        <div class="flex flex-col gap-0.5">
            <dt class="text-gray-500 dark:text-gray-400">Piggy banks</dt>
            <dd class="text-gray-900 dark:text-gray-100">{{ $user->piggy_banks_count }} ({{ $user->active_piggy_banks_count }} active)</dd>
        </div>
    @else
        <div class="flex flex-col gap-0.5">
            <dt class="text-gray-500 dark:text-gray-400">Email</dt>
            <dd class="break-all text-gray-900 dark:text-gray-100">{{ $active->guest_email }}</dd>
        </div>
        <div class="flex flex-col gap-0.5">
            <dt class="text-gray-500 dark:text-gray-400">Account</dt>
            <dd class="text-gray-900 dark:text-gray-100">Guest, no account</dd>
        </div>
    @endif
    <div class="flex flex-col gap-0.5">
        <dt class="text-gray-500 dark:text-gray-400">Language</dt>
        <dd class="text-gray-900 dark:text-gray-100">{{ $languageName }}</dd>
    </div>
    <div class="col-span-2 flex flex-col gap-0.5 lg:col-span-1">
        <dt class="text-gray-500 dark:text-gray-400">Opened the chat on</dt>
        <dd class="break-words text-gray-900 dark:text-gray-100">{{ $openedFrom ?? '—' }}</dd>
    </div>
    @if ($user !== null)
        <div class="col-span-2 lg:col-span-1">
            <a href="{{ route('admin.users.show', $user) }}" class="font-semibold text-violet-700 hover:text-violet-900 dark:text-violet-300 dark:hover:text-violet-200">View user in admin</a>
        </div>
    @endif
</dl>
