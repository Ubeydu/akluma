<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PiggyBankCreateController;
use App\Http\Controllers\PiggyBankShareController;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\PiggyBank;
use App\Services\ClassicReminderService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): View
    {
        return view('auth.login');
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        //        \Log::info('🔍 Login process - Before authentication', [
        //            'intended_url_before' => session('url.intended'),
        //            'session_id' => session()->getId(),
        //        ]);

        $request->authenticate();

        //        \Log::info('🔍 Login process - After authentication, before session regenerate', [
        //            'intended_url_after_auth' => session('url.intended'),
        //            'session_id' => session()->getId(),
        //        ]);

        $request->session()->regenerate();

        //        \Log::info('🔍 Login process - After session regenerate', [
        //            'intended_url_after_regenerate' => session('url.intended'),
        //            'session_id' => session()->getId(),
        //        ]);

        $piggyBank = PiggyBank::createClassicFromSession(auth()->id());
        $language = auth()->user()->language;

        if ($piggyBank) {
            return redirect(localizedRoute('localized.piggy-banks.index', [], $language))
                ->with('newPiggyBankId', $piggyBank->id)
                ->with('newPiggyBankCreatedTime', time())
                ->with('success', app(ClassicReminderService::class)->createdMessage($piggyBank, $language))
                ->with('success_duration', 10000);
        }

        return PiggyBankShareController::pendingInviteRedirect($language)
            ?? PiggyBankCreateController::pendingScheduledSummaryRedirect($language)
            ?? redirect()->intended(localizedRoute('localized.piggy-banks.index', [], $language));
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect('/'.app()->getLocale());
    }
}
