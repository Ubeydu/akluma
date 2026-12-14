<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Admin Panel') — Akluma Admin</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="h-full bg-gray-50 dark:bg-gray-950 font-sans antialiased">

<div class="flex h-full min-h-screen" x-data="{ sidebarOpen: false }">

    {{-- Mobile backdrop --}}
    <div x-show="sidebarOpen"
         x-transition:enter="transition-opacity duration-300 ease-out"
         x-transition:enter-start="opacity-0"
         x-transition:enter-end="opacity-100"
         x-transition:leave="transition-opacity duration-200 ease-in"
         x-transition:leave-start="opacity-100"
         x-transition:leave-end="opacity-0"
         @click="sidebarOpen = false"
         class="fixed inset-0 z-40 bg-black/50 lg:hidden"
         style="display: none;">
    </div>

    {{-- Sidebar --}}
    <aside x-data="{ ready: false }"
           x-init="$nextTick(() => ready = true)"
           class="fixed inset-y-0 left-0 z-50 flex w-64 -translate-x-full flex-col bg-violet-700 bg-linear-to-b from-violet-600 via-purple-600 to-fuchsia-600 dark:from-violet-900 dark:via-purple-900 dark:to-fuchsia-900 lg:static lg:translate-x-0 lg:shrink-0"
           :class="[sidebarOpen ? 'translate-x-0' : '-translate-x-full', ready ? 'transition-transform duration-300 ease-in-out' : '']">

        {{-- Logo + mobile close --}}
        <div class="flex h-16 items-center justify-between px-6">
            <div class="flex items-center gap-3">
                <x-application-logo class="h-8 w-8 shrink-0 text-white" />
                <div>
                    <p class="text-sm font-bold text-white">Akluma</p>
                    <p class="text-xs font-medium text-white/70">Admin Panel</p>
                </div>
            </div>
            <button @click="sidebarOpen = false" class="cursor-pointer text-white/70 hover:text-white lg:hidden">
                <svg class="size-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                </svg>
            </button>
        </div>

        {{-- Nav --}}
        <nav class="flex-1 space-y-1 px-3 py-4">
            <a href="{{ route('admin.stats') }}"
               @click="sidebarOpen = false"
               class="flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition-colors
                      {{ request()->routeIs('admin.stats') ? 'bg-white/30 text-white font-semibold border-l-2 border-white' : 'text-purple-100 hover:bg-white/10 hover:text-white' }}">
                <svg class="size-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                          d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6"/>
                </svg>
                Stats
            </a>

            <a href="{{ route('admin.users.index') }}"
               @click="sidebarOpen = false"
               class="flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition-colors
                      {{ request()->routeIs('admin.users.*') ? 'bg-white/30 text-white font-semibold border-l-2 border-white' : 'text-purple-100 hover:bg-white/10 hover:text-white' }}">
                <svg class="size-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                          d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z"/>
                </svg>
                Users
            </a>

            <a href="{{ route('admin.cohorts.index') }}"
               @click="sidebarOpen = false"
               class="flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition-colors
                      {{ request()->routeIs('admin.cohorts.*') ? 'bg-white/30 text-white font-semibold border-l-2 border-white' : 'text-purple-100 hover:bg-white/10 hover:text-white' }}">
                <svg class="size-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                          d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"/>
                </svg>
                Cohorts
            </a>

            <a href="{{ route('admin.inbox.index') }}"
               @click="sidebarOpen = false"
               class="flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition-colors
                      {{ request()->routeIs('admin.inbox.*') ? 'bg-white/30 text-white font-semibold border-l-2 border-white' : 'text-purple-100 hover:bg-white/10 hover:text-white' }}">
                <svg class="size-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                          d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/>
                </svg>
                Inbox
                <span x-data="inboxBadge(@js(['count' => $inboxUnreadCount, 'reverb' => $echoSettings]))"
                      x-show="count > 0"
                      x-text="count"
                      @if ($inboxUnreadCount === 0) style="display: none;" @endif
                      class="ms-auto rounded-full bg-white px-2 py-0.5 text-xs font-bold text-violet-700">{{ $inboxUnreadCount }}</span>
            </a>

            <a href="{{ route('admin.faqs.index') }}"
               @click="sidebarOpen = false"
               class="flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition-colors
                      {{ request()->routeIs('admin.faqs.*') ? 'bg-white/30 text-white font-semibold border-l-2 border-white' : 'text-purple-100 hover:bg-white/10 hover:text-white' }}">
                <svg class="size-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                          d="M8.228 9c.549-1.165 2.03-2 3.772-2 2.21 0 4 1.343 4 3 0 1.4-1.278 2.575-3.006 2.907-.542.104-.994.54-.994 1.093m0 3h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                </svg>
                FAQ
            </a>
        </nav>

        {{-- Bottom: back to app, user info, logout --}}
        <div class="border-t border-white/20 px-3 py-4 space-y-1">
            <a href="{{ localizedRoute('localized.dashboard') }}"
               class="flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium text-purple-100 hover:bg-white/10 hover:text-white transition-colors">
                <svg class="size-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"/>
                </svg>
                Back to App
            </a>

            <div class="flex items-center gap-3 rounded-lg px-3 py-2.5">
                <div class="flex size-7 shrink-0 items-center justify-center rounded-full bg-white/20 text-xs font-bold text-white">
                    {{ strtoupper(substr(auth()->user()->name, 0, 1)) }}
                </div>
                <div class="min-w-0">
                    <p class="truncate text-xs font-medium text-white">{{ auth()->user()->name }}</p>
                    <p class="truncate text-xs text-white/60">{{ auth()->user()->email }}</p>
                </div>
            </div>

            <form method="POST" action="{{ localizedRoute('localized.logout') }}">
                @csrf
                <button type="submit"
                        class="flex w-full cursor-pointer items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium text-purple-100 hover:bg-white/10 hover:text-white transition-colors">
                    <svg class="size-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                              d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/>
                    </svg>
                    Log Out
                </button>
            </form>
        </div>
    </aside>

    {{-- Main content --}}
    <div class="flex flex-1 flex-col overflow-hidden">

        {{-- Top bar --}}
        <header class="flex h-16 shrink-0 items-center justify-between border-b border-gray-200 bg-white px-4 sm:px-6 dark:border-gray-800 dark:bg-gray-900">
            <div class="flex items-center gap-3">
                <button @click="sidebarOpen = true" class="cursor-pointer text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200 lg:hidden">
                    <svg class="size-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"/>
                    </svg>
                </button>
                <h1 class="text-lg font-semibold text-gray-900 dark:text-white">@yield('title', 'Admin Panel')</h1>
            </div>
            {{-- On every admin page, so users see the founder online anywhere in the admin area (#771). --}}
            <span x-data="founderPresence(@js(['url' => route('admin.inbox.presence')]))"
                  class="flex items-center gap-1.5 text-xs text-gray-600 sm:text-sm dark:text-gray-300">
                <span :class="online ? 'bg-green-500' : 'bg-gray-400'" class="size-2 rounded-full bg-gray-400" aria-hidden="true"></span>
                <span x-text="online ? 'You\'re online' : 'You\'re away'">You're away</span>
            </span>
        </header>

        {{-- Flash messages --}}
        @if (session('success'))
            <div class="mx-6 mt-4 rounded-lg bg-green-50 px-4 py-3 text-sm text-green-800 dark:bg-green-900/30 dark:text-green-300">
                {{ session('success') }}
            </div>
        @endif

        @if (session('error'))
            <div class="mx-6 mt-4 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800 dark:bg-red-900/30 dark:text-red-300">
                {{ session('error') }}
            </div>
        @endif

        {{-- Page content --}}
        <main @class(['flex-1', 'overflow-y-auto p-6' => ! $flush, 'flex min-h-0 overflow-hidden' => $flush])>
            {{ $slot }}
        </main>
    </div>
</div>

@include('partials.image-viewer')
</body>
</html>
