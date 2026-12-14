<?php

namespace App\Providers;

use App\Enums\Feature;
use App\Enums\FeatureTier;
use App\Helpers\RouteHelper;
use App\Http\Controllers\Auth\EmailCodeController;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Observers\ScheduledSavingObserver;
use App\Policies\PiggyBankPolicy;
use App\Services\GuestChatService;
use App\Services\LinkPreviewService;
use App\Services\LocalizedRouteService;
use Illuminate\Auth\GenericUser;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(LinkPreviewService::class, function ($app) {
            return new LinkPreviewService;
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // 🚦 Every throttle in this application is a named limiter (#944). A plain
        // throttle:N,M keys its counter by the user id alone, or by the IP alone for a
        // guest, so every plain throttle shares one count: the activity heartbeat, which
        // fires on every page, used up the limits of other routes (#495, #944), and a
        // household behind one IP could be locked out of entering a code (#592). Each name
        // below has its own counter. ThrottleGuardTest fails on a plain throttle.

        // Email code sign-in limits (#592). The reply is a message on the page instead of
        // a bare 429.
        RateLimiter::for('email-code-request', function (Request $request) {
            return Limit::perHour(20)->by($request->ip())->response(function (Request $request) {
                if ($request->isMethod('get')) {
                    return redirect(RouteHelper::localizedRoute('localized.login'))
                        ->with('error', __('email_code_too_many_requests'));
                }

                return back()->withInput()->withErrors(['email' => __('email_code_too_many_requests')], EmailCodeController::ERROR_BAG);
            });
        });

        RateLimiter::for('email-code-verify', function (Request $request) {
            return Limit::perMinute(10)->by($request->ip())->response(function () {
                return back()->withErrors(['code' => __('email_code_too_many_tries')]);
            });
        });

        // Invite links to a shared piggy bank (#576), counted per user once signed in and per
        // IP before, so nobody can try tokens by the thousand. A 22-character token cannot be
        // guessed anyway; this keeps the page from being hammered.
        RateLimiter::for('piggy-bank-join', function (Request $request) {
            return Limit::perMinute(30)->by($request->user() ? 'user:'.$request->user()->id : 'ip:'.$request->ip());
        });

        // 💬 Support chat limits (#771). New guest conversations are counted per IP, because a
        // guest has nothing else before the first message. Messages are counted per sender:
        // the user, or the guest's cookie token, falling back to the IP.
        RateLimiter::for('chat-guest-start', function (Request $request) {
            return Limit::perHour(5)->by($request->ip())->response(function () {
                return response()->json(['message' => __('chat_too_many_new_chats')], 429);
            });
        });

        RateLimiter::for('chat-message', function (Request $request) {
            $guestToken = $request->cookie(GuestChatService::COOKIE_NAME);
            $sender = match (true) {
                $request->user() !== null => 'user:'.$request->user()->id,
                is_string($guestToken) && $guestToken !== '' => 'guest:'.GuestChatService::hash($guestToken),
                default => 'ip:'.$request->ip(),
            };

            return Limit::perMinute(20)->by($sender)->response(function () {
                return response()->json(['message' => __('chat_too_many_messages')], 429);
            });
        });

        // 🕘 Time zone changes and the device hint's Hide and Show (#495), ten a minute per
        // user across the three routes.
        RateLimiter::for('timezone', function (Request $request) {
            return Limit::perMinute(10)->by($request->user()?->id ?: $request->ip());
        });

        // 💓 The activity heartbeat (#944), thirty a minute per user, or per IP for the one
        // a browser sends after signing out.
        RateLimiter::for('heartbeat', function (Request $request) {
            return Limit::perMinute(30)->by($request->user()?->id ?: $request->ip());
        });

        // 🔁 The live preview of "Change Your Plan" (#573), which asks again half a second
        // after each pause in typing: sixty a minute per user.
        RateLimiter::for('replan-preview', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // The limits below were plain throttles until #944 and keep their numbers and keys.
        // The first three sit behind auth, which runs before the limiter, so the IP is
        // only a fallback that keeps signed-out requests from sharing one counter.
        RateLimiter::for('verification-link', function (Request $request) {
            return Limit::perMinute(6)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('paddle-checkout', function (Request $request) {
            return Limit::perMinute(20)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('subscription-actions', function (Request $request) {
            return Limit::perMinute(20)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('reminder-emails-stop', function (Request $request) {
            return Limit::perMinute(30)->by($request->user()?->id ?: $request->ip());
        });

        // One counter for the redirect and the callback together.
        RateLimiter::for('google-sign-in', function (Request $request) {
            return Limit::perMinute(10)->by($request->ip());
        });

        RateLimiter::for('paddle-webhook', function (Request $request) {
            return Limit::perMinute(120)->by($request->ip());
        });

        // 💬 The support chat guest guard (#771). A guest has no account, so the guard
        // returns a GenericUser carrying the conversation id; routes/channels.php admits
        // it to that conversation's channel only.
        Auth::viaRequest('chat-guest', function (Request $request) {
            $conversation = app(GuestChatService::class)->conversation($request);

            return $conversation === null ? null : new GenericUser([
                'id' => 'guest:'.$conversation->id,
                'chat_conversation_id' => $conversation->id,
            ]);
        });

        //        // 🔧 System boot log for debugging
        //        \Log::emergency('VERIFY EMAIL DEBUG: Boot method executed');
        //        \Log::emergency('VERIFY EMAIL DEBUG: APP ENV = ' . app()->environment());

        // 👀 Register model observers
        ScheduledSaving::observe(ScheduledSavingObserver::class);

        // 🔐 Authorization policies
        Gate::policy(PiggyBank::class, PiggyBankPolicy::class);

        // 💎 Free features for everyone; premium ones for everyone until launch, then only with premium (#951)
        Gate::define('use-feature', fn (User $user, Feature $feature): bool => $feature->tier() === FeatureTier::Free
            || ! config('features.premium_enforced')
            || $user->hasPremium());

        // 🌐 Set locale if user has one
        Auth::user()?->language && App::setLocale(Auth::user()->language);

        // 🧪 The test-date override lives in App\Http\Middleware\SetTestDate. It cannot work
        // here: providers boot before the middleware pipeline, so the session is not started
        // yet and session('test_date') is always empty at this point.

        // 🌍 Force HTTPS on production and staging
        if ($this->app->environment(['production', 'staging'])) {
            URL::forceScheme('https');
        }

        // 🐛 Debug macro for inspecting signed URLs
        URL::macro('debugSignedRoute', function ($name, $parameters = [], $expiration = null, $absolute = true) {
            $temporarySignedURL = URL::temporarySignedRoute($name, $expiration, $parameters, $absolute);
            \Log::debug('Signed URL debug', [
                'url' => $temporarySignedURL,
                'name' => $name,
                'parameters' => $parameters,
                'expiration' => $expiration,
            ]);

            return $temporarySignedURL;
        });

        // 🔐 Log info about URL signing key (for signature validation debugging)
        URL::setKeyResolver(function () {
            $key = config('app.key');
            \Log::debug('URL signing key info', [
                'key_length' => strlen($key),
                'key_prefix' => substr($key, 0, 7),
            ]);

            return $key;
        });

        ResetPassword::createUrlUsing(function (object $notifiable, string $token) {
            return url("/reset-password/{$token}").
                '?email='.urlencode($notifiable->getEmailForPasswordReset()).
                '&lang='.urlencode($notifiable->language ?? 'en');
        });

        // 🌐 Register custom route helpers as global functions
        if (! function_exists('localizedRoute')) {
            function localizedRoute(string $routeName, array $parameters = [], ?string $locale = null): string
            {
                return RouteHelper::localizedRoute($routeName, $parameters, $locale);
            }
        }

        if (! function_exists('localizedUrl')) {
            function localizedUrl(string $routeName, array $parameters = [], ?string $locale = null): string
            {
                return RouteHelper::localizedUrl($routeName, $parameters, $locale);
            }
        }

        // 🌐 Register route macros for localized routing
        Route::macro('localizedGet', function (string $routeKey, $action) {
            return new class($routeKey, $action, 'get')
            {
                private string $routeKey;

                private $action;

                private string $method;

                private array $options = [];

                public function __construct(string $routeKey, $action, string $method)
                {
                    $this->routeKey = $routeKey;
                    $this->action = $action;
                    $this->method = $method;
                }

                public function name(string $name)
                {
                    $this->options['name'] = $name;

                    return $this;
                }

                public function middleware($middleware)
                {
                    $this->options['middleware'] = $middleware;

                    return $this;
                }

                public function where($key, $pattern = null)
                {
                    if (is_array($key)) {
                        $this->options['where'] = $key;
                    } else {
                        $this->options['where'][$key] = $pattern;
                    }

                    return $this;
                }

                public function __destruct()
                {
                    LocalizedRouteService::register(
                        $this->method,
                        $this->routeKey,
                        $this->action,
                        $this->options['name'] ?? 'unnamed.route',
                        $this->options
                    );
                }
            };
        });

        Route::macro('localizedPost', function (string $routeKey, $action) {
            return new class($routeKey, $action, 'post')
            {
                private string $routeKey;

                private $action;

                private string $method;

                private array $options = [];

                public function __construct(string $routeKey, $action, string $method)
                {
                    $this->routeKey = $routeKey;
                    $this->action = $action;
                    $this->method = $method;
                }

                public function name(string $name)
                {
                    $this->options['name'] = $name;

                    return $this;
                }

                public function middleware($middleware)
                {
                    $this->options['middleware'] = $middleware;

                    return $this;
                }

                public function where($key, $pattern = null)
                {
                    if (is_array($key)) {
                        $this->options['where'] = $key;
                    } else {
                        $this->options['where'][$key] = $pattern;
                    }

                    return $this;
                }

                public function __destruct()
                {
                    LocalizedRouteService::register(
                        $this->method,
                        $this->routeKey,
                        $this->action,
                        $this->options['name'] ?? 'unnamed.route',
                        $this->options
                    );
                }
            };
        });

        Route::macro('localizedPut', function (string $routeKey, $action) {
            return new class($routeKey, $action, 'put')
            {
                private string $routeKey;

                private $action;

                private string $method;

                private array $options = [];

                public function __construct(string $routeKey, $action, string $method)
                {
                    $this->routeKey = $routeKey;
                    $this->action = $action;
                    $this->method = $method;
                }

                public function name(string $name)
                {
                    $this->options['name'] = $name;

                    return $this;
                }

                public function middleware($middleware)
                {
                    $this->options['middleware'] = $middleware;

                    return $this;
                }

                public function where($key, $pattern = null)
                {
                    if (is_array($key)) {
                        $this->options['where'] = $key;
                    } else {
                        $this->options['where'][$key] = $pattern;
                    }

                    return $this;
                }

                public function __destruct()
                {
                    LocalizedRouteService::register(
                        $this->method,
                        $this->routeKey,
                        $this->action,
                        $this->options['name'] ?? 'unnamed.route',
                        $this->options
                    );
                }
            };
        });

        Route::macro('localizedMatch', function (array $methods, string $routeKey, $action) {
            $methodString = implode('|', $methods);

            return new class($routeKey, $action, $methodString)
            {
                private string $routeKey;

                private $action;

                private string $method;

                private array $options = [];

                public function __construct(string $routeKey, $action, string $method)
                {
                    $this->routeKey = $routeKey;
                    $this->action = $action;
                    $this->method = $method;
                }

                public function name(string $name)
                {
                    $this->options['name'] = $name;

                    return $this;
                }

                public function middleware($middleware)
                {
                    $this->options['middleware'] = $middleware;

                    return $this;
                }

                public function where($key, $pattern = null)
                {
                    if (is_array($key)) {
                        $this->options['where'] = $key;
                    } else {
                        $this->options['where'][$key] = $pattern;
                    }

                    return $this;
                }

                public function __destruct()
                {
                    LocalizedRouteService::register(
                        $this->method,
                        $this->routeKey,
                        $this->action,
                        $this->options['name'] ?? 'unnamed.route',
                        $this->options
                    );
                }
            };
        });

        Route::macro('localizedPatch', function (string $routeKey, $action) {
            return new class($routeKey, $action, 'patch')
            {
                private string $routeKey;

                private $action;

                private string $method;

                private array $options = [];

                public function __construct(string $routeKey, $action, string $method)
                {
                    $this->routeKey = $routeKey;
                    $this->action = $action;
                    $this->method = $method;
                }

                public function name(string $name)
                {
                    $this->options['name'] = $name;

                    return $this;
                }

                public function middleware($middleware)
                {
                    $this->options['middleware'] = $middleware;

                    return $this;
                }

                public function where($key, $pattern = null)
                {
                    if (is_array($key)) {
                        $this->options['where'] = $key;
                    } else {
                        $this->options['where'][$key] = $pattern;
                    }

                    return $this;
                }

                public function __destruct()
                {
                    LocalizedRouteService::register(
                        $this->method,
                        $this->routeKey,
                        $this->action,
                        $this->options['name'] ?? 'unnamed.route',
                        $this->options
                    );
                }
            };
        });

        Route::macro('localizedDelete', function (string $routeKey, $action) {
            return new class($routeKey, $action, 'delete')
            {
                private string $routeKey;

                private $action;

                private string $method;

                private array $options = [];

                public function __construct(string $routeKey, $action, string $method)
                {
                    $this->routeKey = $routeKey;
                    $this->action = $action;
                    $this->method = $method;
                }

                public function name(string $name)
                {
                    $this->options['name'] = $name;

                    return $this;
                }

                public function middleware($middleware)
                {
                    $this->options['middleware'] = $middleware;

                    return $this;
                }

                public function where($key, $pattern = null)
                {
                    if (is_array($key)) {
                        $this->options['where'] = $key;
                    } else {
                        $this->options['where'][$key] = $pattern;
                    }

                    return $this;
                }

                public function __destruct()
                {
                    LocalizedRouteService::register(
                        $this->method,
                        $this->routeKey,
                        $this->action,
                        $this->options['name'] ?? 'unnamed.route',
                        $this->options
                    );
                }
            };
        });

    }
}
