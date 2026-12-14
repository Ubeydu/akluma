{{--
    The inbox conversation list (#771). Newest first; unread conversations in bold with a dot.
    $active is the open conversation, if any.
--}}
@php
    $timezone = auth()->user()->timezone ?? config('app.timezone');
    $when = function (?\Illuminate\Support\Carbon $time) use ($timezone): string {
        if ($time === null) {
            return '';
        }
        $local = $time->copy()->timezone($timezone);

        return match (true) {
            $local->isToday() => $local->format('H:i'),
            $local->isYesterday() => 'Yesterday',
            default => $local->format('j M'),
        };
    };
@endphp
<nav aria-label="Conversations" class="flex flex-col">
    @forelse ($conversations as $conversation)
        @php
            $unread = $conversation->unread_count > 0;
            $isActive = isset($active) && $active->is($conversation);
            $latest = $conversation->latestMessage;
        @endphp
        <a href="{{ route('admin.inbox.show', $conversation) }}"
           @class([
               'flex gap-3 border-b border-gray-200 px-4 py-3.5 dark:border-gray-800',
               'bg-violet-50 dark:bg-gray-800' => $isActive,
               'bg-white hover:bg-gray-50 dark:bg-gray-900 dark:hover:bg-gray-800/60' => ! $isActive,
           ])
           @if ($isActive) aria-current="page" @endif>
            @if ($conversation->isGuest())
                <div class="flex size-10 shrink-0 items-center justify-center rounded-full bg-gray-200 text-gray-600 dark:bg-gray-700 dark:text-gray-200">
                    <svg class="size-[18px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/></svg>
                </div>
            @else
                <div @class([
                    'flex size-10 shrink-0 items-center justify-center rounded-full text-[15px]',
                    'bg-violet-600 font-bold text-white' => $unread,
                    'bg-gray-100 font-semibold text-gray-600 dark:bg-gray-700 dark:text-gray-200' => ! $unread,
                ])>{{ mb_strtoupper(mb_substr($conversation->displayName(), 0, 1)) }}</div>
            @endif
            <div class="flex min-w-0 grow flex-col gap-0.5">
                <div class="flex items-baseline justify-between gap-2">
                    <span class="flex min-w-0 items-baseline gap-1.5">
                        <span @class([
                            'truncate text-[15px]',
                            'font-bold text-gray-900 dark:text-white' => $unread,
                            'font-medium text-gray-700 dark:text-gray-200' => ! $unread,
                        ])>{{ $conversation->displayName() }}</span>
                        <span class="shrink-0 text-[11px] font-semibold text-gray-400">{{ $conversation->isGuest() ? 'GUEST' : mb_strtoupper($conversation->languageCode()) }}</span>
                    </span>
                    <span @class([
                        'shrink-0 text-xs',
                        'font-semibold text-violet-600 dark:text-violet-300' => $unread,
                        'text-gray-400' => ! $unread,
                    ])>{{ $when($conversation->last_message_at) }}</span>
                </div>
                <div class="flex items-center justify-between gap-2">
                    <span @class([
                        'truncate text-sm',
                        'font-semibold text-gray-800 dark:text-gray-200' => $unread,
                        'text-gray-500 dark:text-gray-400' => ! $unread,
                    ])>
                        @if ($latest?->isFromAdmin())You: @endif{{ $latest?->body !== '' ? $latest?->body : 'Picture' }}
                    </span>
                    @if ($unread)
                        <span class="size-2 shrink-0 rounded-full bg-violet-500" aria-hidden="true"></span>
                        <span class="sr-only">Unread</span>
                    @endif
                </div>
            </div>
        </a>
    @empty
        <p class="px-4 py-10 text-center text-sm text-gray-500 dark:text-gray-400">No conversations yet.</p>
    @endforelse

    @if ($conversations->hasPages())
        <div class="px-4 py-3">{{ $conversations->links() }}</div>
    @endif
</nav>
