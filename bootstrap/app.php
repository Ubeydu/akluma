<?php

use App\Http\Middleware\ConditionalLayoutMiddleware;
use App\Http\Middleware\CurrencySwitcher;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\EnsureUserIsNotSuspended;
use App\Http\Middleware\LocalizedAuthenticateMiddleware;
use App\Http\Middleware\RedirectWww;
use App\Http\Middleware\ResumePendingEmailCode;
use App\Http\Middleware\RouteTrackingMiddleware;
use App\Http\Middleware\SetLocaleFromUrl;
use App\Http\Middleware\SetTestDate;
use App\Http\Middleware\TrackUserActivity;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        then: function () {
            Route::middleware('web')->group(base_path('routes/admin.php'));
            Route::group([], base_path('routes/webhooks.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Handle www to non-www redirect FIRST before any other middleware
        $middleware->prepend(RedirectWww::class);

        // The LanguageSwitcher middleware was previously used to set the locale from the session.
        // However, the application now uses SetLocaleFromUrl, which reads the locale from the URL segment (e.g., /en, /fr).
        // This middleware is no longer needed globally and has been disabled to avoid conflicts.
        //
        // $middleware->web(append: LanguageSwitcher::class);
        $middleware->append(RouteTrackingMiddleware::class);
        $middleware->web(append: CurrencySwitcher::class);

        $middleware->web(append: EnsureUserIsNotSuspended::class);

        $middleware->web(append: TrackUserActivity::class);

        // Local-only Test Tools date override. Must run here rather than in a service
        // provider, which boots before StartSession and therefore never sees the session.
        // Kept last so TrackUserActivity still stamps engagement rows with the real date.
        $middleware->web(append: SetTestDate::class);

        $middleware->encryptCookies(except: ['twa_launch']);

        // Plausible's script posts events without a CSRF token (#740). Mail apps post the
        // List-Unsubscribe one-click request without one too (#790); its signature protects it.
        $middleware->preventRequestForgery(except: ['stats/event', 'reminder-emails/stop/*']);

        $middleware->alias([
            'conditional.layout' => ConditionalLayoutMiddleware::class,
            'locale' => SetLocaleFromUrl::class,
            'localized.auth' => LocalizedAuthenticateMiddleware::class,
            'ensure.admin' => EnsureUserIsAdmin::class,
            'resume.email-code' => ResumePendingEmailCode::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
