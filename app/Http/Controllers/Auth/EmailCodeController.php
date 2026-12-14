<?php

namespace App\Http\Controllers\Auth;

use App\Helpers\RouteHelper;
use App\Http\Controllers\Controller;
use App\Mail\LoginCodeMail;
use App\Models\LoginCode;
use App\Models\User;
use App\Services\AccountSignInService;
use App\Services\LoginCodeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Sign-in and sign-up with a 6-digit code sent by email (#592).
 *
 * Only the pending email lives in the session. Consent and timezone travel with the
 * verify form itself, because the email's "Enter your code" link may open in a browser
 * that never saw the first step. Nothing here reveals whether an account exists for an
 * email: requesting a code behaves the same either way.
 */
class EmailCodeController extends Controller
{
    public const SESSION_EMAIL = 'login_code.email';

    /**
     * The email step's own error bag, so the password form on the same page does not show
     * its errors and vice versa.
     */
    public const ERROR_BAG = 'emailCode';

    public function __construct(
        private LoginCodeService $codes,
        private AccountSignInService $signIn,
    ) {}

    /**
     * Send a code to the email typed on the login or register page.
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validateWithBag(self::ERROR_BAG, [
            'name' => ['nullable', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'terms' => ['accepted'],
            'privacy' => ['accepted'],
        ]);

        $email = Str::lower(trim($validated['email']));

        try {
            $this->sendCode($email, $validated['name'] ?? null);
        } catch (ValidationException $e) {
            throw $e->errorBag(self::ERROR_BAG);
        }

        $request->session()->put(self::SESSION_EMAIL, $email);

        return redirect(RouteHelper::localizedRoute('localized.email-code.show'));
    }

    /**
     * The screen where the code is typed.
     */
    public function show(Request $request): View|RedirectResponse
    {
        $email = $request->session()->get(self::SESSION_EMAIL);

        if (! $email) {
            return redirect(RouteHelper::localizedRoute('localized.login'));
        }

        return view('auth.email-code-verify', [
            'email' => $email,
            'secondsUntilResend' => $this->codes->secondsUntilResend($email),
        ]);
    }

    /**
     * Check the typed code and sign the user in, creating the account if needed.
     */
    public function verify(Request $request): RedirectResponse
    {
        $email = $request->session()->get(self::SESSION_EMAIL);

        if (! $email) {
            return redirect(RouteHelper::localizedRoute('localized.login'));
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:20'],
            'terms' => ['accepted'],
            'privacy' => ['accepted'],
            'timezone' => ['nullable', 'string', 'max:64'],
        ]);

        if (! $this->codes->verify($email, $validated['code'])) {
            $attemptsLeft = $this->codes->attemptsLeft($email);

            $message = match (true) {
                $attemptsLeft === 0 => __('email_code_used_up'),
                $attemptsLeft === 1 => __('email_code_wrong_one', ['count' => 1]),
                default => __('email_code_wrong_many', ['count' => $attemptsLeft]),
            };

            return back()->withErrors(['code' => $message]);
        }

        $request->session()->forget(self::SESSION_EMAIL);

        $result = $this->signIn->findOrCreateByEmail($email, [
            'name' => $this->codes->nameForLatestCode($email),
            'timezone' => $validated['timezone'] ?? null,
            'language' => session('locale', app()->getLocale()),
        ]);

        return $this->signIn->completeSignIn($result['user'], $result['passwordCleared']);
    }

    /**
     * Send a new code to the pending email from the code screen.
     */
    public function resend(Request $request): RedirectResponse
    {
        $email = $request->session()->get(self::SESSION_EMAIL);

        if (! $email) {
            return redirect(RouteHelper::localizedRoute('localized.login'));
        }

        $this->sendCode($email);

        return redirect(RouteHelper::localizedRoute('localized.email-code.show'))
            ->with('status', __('email_code_resent'));
    }

    /**
     * Forget the pending email so the visitor can start over with another address.
     */
    public function change(Request $request): RedirectResponse
    {
        $request->session()->forget(self::SESSION_EMAIL);

        return redirect(RouteHelper::localizedRoute('localized.login'));
    }

    /**
     * The email's "Enter your code" button. The signed link names the code's row, not the
     * address, and works in any browser as long as that code is still live. It only opens
     * the code screen: the code itself must still be typed.
     */
    public function open(Request $request): RedirectResponse
    {
        $loginCode = $request->hasValidSignature()
            ? LoginCode::find($request->integer('ticket'))
            : null;

        if (! $loginCode || ! $this->codes->isLive($loginCode)) {
            return redirect(RouteHelper::localizedRoute('localized.login'))
                ->with('error', __('email_code_link_expired'));
        }

        $request->session()->put(self::SESSION_EMAIL, $loginCode->email);

        return redirect(RouteHelper::localizedRoute('localized.email-code.show'));
    }

    /**
     * Issue a code and email it, in the account's saved language when the email belongs
     * to one and in the page's language otherwise. A failed send is logged, not shown, so
     * the response stays the same for every email.
     */
    private function sendCode(string $email, ?string $name = null): void
    {
        ['code' => $code, 'loginCode' => $loginCode] = $this->codes->issue($email, $name);

        $locale = User::where('email', $email)->value('language') ?: app()->getLocale();

        $openUrl = URL::temporarySignedRoute(
            'localized.email-code.open.'.$locale,
            now()->addMinutes(LoginCodeService::CODE_LIFETIME_MINUTES),
            ['locale' => $locale, 'ticket' => $loginCode->id],
        );

        try {
            Mail::to($email)->locale($locale)->send(new LoginCodeMail($code, $openUrl));
        } catch (\Throwable $e) {
            Log::error('Failed to send email sign-in code', [
                'login_code_id' => $loginCode->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
