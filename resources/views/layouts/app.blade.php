<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        @include('partials.purchase-gate')
        <meta name="csrf-token" content="{{ csrf_token() }}">
        @auth
            <meta name="heartbeat-url" content="{{ route('activity.heartbeat') }}">
        @endauth

        <title>
            @hasSection('title')
                @yield('title')
            @else
                {{ __('app_name') }}
            @endif
        </title>

        <meta name="description" content="@yield('meta_description', __('default_meta_description'))">

        <!-- Open Graph Meta Tags -->
        <meta property="og:title" content="@yield('og_title', __('app_name'))">
        <meta property="og:description" content="@yield('og_description', __('default_meta_description'))">
        <meta property="og:type" content="@yield('og_type', 'website')">
        <meta property="og:url" content="{{ url()->current() }}">
        <meta property="og:site_name" content="{{ __('app_name') }}">
        <meta property="og:image" content="{{ url('images/og-image.png') }}">
        <meta property="og:image:width" content="1200">
        <meta property="og:image:height" content="630">

        <!-- Twitter Card Meta Tags -->
        <meta name="twitter:card" content="summary_large_image">
        <meta name="twitter:image" content="{{ url('images/og-image.png') }}">
        <meta name="twitter:title" content="{{ $__env->yieldContent('twitter_title', __('app_name')) }}">
        <meta name="twitter:description" content="{{ $__env->yieldContent('twitter_description', __('default_meta_description')) }}">
        <link rel="canonical" href="{{ str_replace('https://www.akluma.com', 'https://akluma.com', url()->current()) }}" />

        @php
            $currentLocale = app()->getLocale();
            $availableLocales = array_keys(config('app.available_languages', []));
            $currentRouteName = Route::currentRouteName();
        @endphp

        @if($currentRouteName && str_starts_with($currentRouteName, 'localized.'))
            @foreach($availableLocales as $locale)
                @php
                    $routeNameParts = explode('.', $currentRouteName);
                    $baseRouteName = implode('.', array_slice($routeNameParts, 0, -1));
                    $localeRouteName = $baseRouteName . '.' . $locale;

                    try {
                        $localizedUrl = str_replace('https://www.akluma.com', 'https://akluma.com',
                            route($localeRouteName, array_merge(request()->route()->parameters(), ['locale' => $locale]))
                        );
                    } catch (Exception $e) {
                        $localizedUrl = null;
                    }
                @endphp

                @if($localizedUrl)
                    <link rel="alternate" hreflang="{{ $locale }}" href="{{ $localizedUrl }}" />
                @endif
            @endforeach

            {{-- x-default hreflang points to your default (English) version --}}
            @php
                $defaultLocale = 'en';
                $routeNameParts = explode('.', $currentRouteName);
                $baseRouteName = implode('.', array_slice($routeNameParts, 0, -1));
                $defaultRouteName = $baseRouteName . '.' . $defaultLocale;
             try {
                    $xDefaultUrl = str_replace('https://www.akluma.com', 'https://akluma.com',
                        route($defaultRouteName, array_merge(request()->route()->parameters(), ['locale' => $defaultLocale]))
                    );
                } catch (Exception $e) {
                    $xDefaultUrl = null;
                }
            @endphp
            @if($xDefaultUrl)
                <link rel="alternate" hreflang="x-default" href="{{ $xDefaultUrl }}" />
            @endif

        @endif

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600&display=swap" rel="stylesheet" />

        <link rel="icon" type="image/png" href="{{ asset('favicon-96x96.png') }}" sizes="96x96" />
        <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}" />
        <link rel="shortcut icon" href="{{ asset('favicon.ico') }}" />
        <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('apple-touch-icon.png') }}" />
        <meta name="apple-mobile-web-app-title" content="Akluma" />
        <link rel="manifest" href="{{ asset('site.webmanifest') }}" />
        <script>
            if ('serviceWorker' in navigator) {
                navigator.serviceWorker.register('/sw.js');
            }
        </script>

        <!-- This makes your Laravel routes available to JavaScript -->
        @routes

        <!-- Scripts -->
        @vite(['resources/css/app.css', 'resources/js/app.js'])

        @include('partials.plausible')
    </head>
    <body class="font-sans antialiased">
        <div class="min-h-screen bg-gray-200 flex flex-col">
            @if(Auth::check() || !isset($useWelcomeLayout))
                @include('layouts.navigation')
            @else

                    <div class="w-full">
                        <x-unauthenticated-header />
                    </div>

            @endif

            {{-- Email verification banner for unverified users --}}
            @auth
                @if (!auth()->user()->hasVerifiedEmail())
                    <div class="w-full bg-amber-50 border-b border-amber-200">
                        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-2.5 flex items-center justify-between text-sm text-amber-800">
                            <span>{{ __('Verify your email to make sure your savings reminders reach you.') }}</span>
                            <a href="{{ localizedRoute('localized.verification.notice') }}"
                               class="shrink-0 ml-4 font-medium underline hover:text-amber-900">
                                {{ __('Verify now') }}
                            </a>
                        </div>
                    </div>
                @endif
            @endauth

            <!-- Page Heading -->
            @isset($header)
                <header class="bg-white shadow-sm">
                    <div class="max-w-7xl mx-auto py-6 px-4 sm:px-6 lg:px-8">
                        {{ $header }}
                    </div>
                </header>
            @endif

            <!-- Page Content -->
            <main class="grow">
                {{ $slot }}
            </main>

            <x-flash-message />

            <x-footer />
        </div>

        @include('partials.support-chat')
        @include('partials.image-viewer')
    </body>

    @vite(['resources/js/activity-heartbeat.js'])
</html>
