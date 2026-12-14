<?php

namespace App\Http\Middleware;

use App\Helpers\RouteHelper;
use App\Http\Controllers\Auth\EmailCodeController;
use App\Services\LoginCodeService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends a visitor who is still waiting for a sign-in code back to the code screen (#592).
 *
 * The Android Gmail app opens links in a tab that closes when the user goes back to read
 * the code, so they often return to the login or register page with the code in hand.
 * Attached to those two GET routes only, never to the code screen itself. A request for
 * the password form (?password=1) is never redirected, and a pending email whose code is
 * used up or expired is forgotten rather than followed.
 */
class ResumePendingEmailCode
{
    public function __construct(private LoginCodeService $codes) {}

    public function handle(Request $request, Closure $next): Response
    {
        $email = $request->session()->get(EmailCodeController::SESSION_EMAIL);

        if (! $email || $request->has('password')) {
            return $next($request);
        }

        if ($this->codes->attemptsLeft($email) > 0) {
            return redirect(RouteHelper::localizedRoute('localized.email-code.show'));
        }

        $request->session()->forget(EmailCodeController::SESSION_EMAIL);

        return $next($request);
    }
}
