<?php

use App\Helpers\CurrencyHelper;
use App\Http\Controllers\ActivityHeartbeatController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EmailImageController;
use App\Http\Controllers\FaqController;
use App\Http\Controllers\PaddleCheckoutController;
use App\Http\Controllers\PiggyBankController;
use App\Http\Controllers\PiggyBankCreateController;
use App\Http\Controllers\PiggyBankDraftController;
use App\Http\Controllers\PiggyBankShareController;
use App\Http\Controllers\PlausibleProxyController;
use App\Http\Controllers\PremiumSubscriptionController;
use App\Http\Controllers\PricingController;
use App\Http\Controllers\PricingSignInController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReminderEmailsStopController;
use App\Http\Controllers\ScheduledSavingController;
use App\Http\Controllers\StatisticsController;
use App\Http\Controllers\UserPreferencesController;
use App\Http\Controllers\VaultController;
use App\Http\Middleware\DoNotSaveSession;
use App\Mail\SavingReminderMail;
use App\Models\PiggyBank;
use App\Models\User;
use Brick\Money\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

// Redirect base URL to localized version
Route::get('/', function () {
    // Get user's preferred locale or default to English
    $locale = Auth::check() ? Auth::user()->language : (session('locale') ?? 'en');

    // Validate against available languages
    $availableLocales = array_keys(config('app.available_languages', []));
    if (! in_array($locale, $availableLocales)) {
        $locale = 'en';
    }

    // Signed-in visitors land on their own piggy banks rather than the marketing
    // page (#502). The locale is passed explicitly because this route carries no
    // `locale` middleware, so app()->getLocale() is still the config default here.
    if (Auth::check()) {
        return redirect(localizedRoute('localized.piggy-banks.index', [], $locale));
    }

    if (! request()->is($locale) && ! request()->is($locale.'/*')) {
        return redirect("/$locale");
    }

    abort(404); // prevent infinite loop
});

Route::get('/sitemap.xml', function () {
    return response()->view('sitemap')->header('Content-Type', 'text/xml');
});

// Plausible served through akluma.com (#740). Not localized, and kept off the
// /js/script.js and /api/event paths that ad blockers match.
Route::get('/stats/js', [PlausibleProxyController::class, 'script'])->name('plausible.script');
Route::post('/stats/event', [PlausibleProxyController::class, 'event'])->name('plausible.event');
Route::get('/stats/ignore-me', [PlausibleProxyController::class, 'ignore'])->name('plausible.ignore');

// Pictures in emails (#770). Not localized: mail apps fetch it, and the signature in
// the link is what grants access.
Route::get('/images/{path}', EmailImageController::class)
    ->name('images.email')
    ->where('path', 'users/[0-9]+/.+')
    ->middleware('signed');

// "Stop all reminder emails" (#790). Not localized: the signed link in every reminder email
// and its List-Unsubscribe header point here, and the page uses the user's own language.
// The POST is exempt from CSRF in bootstrap/app.php; the signature protects it.
Route::get('/reminder-emails/stop/{user}', [ReminderEmailsStopController::class, 'show'])
    ->whereNumber('user')
    ->name('reminder-emails.stop');
Route::post('/reminder-emails/stop/{user}', [ReminderEmailsStopController::class, 'stop'])
    ->whereNumber('user')
    ->middleware('throttle:reminder-emails-stop')
    ->name('reminder-emails.stop.confirm');

// Engagement heartbeat (#434). Deliberately not localized: it is a
// machine-facing AJAX endpoint with no user-visible URL. It reads the
// session to identify the user but never saves it (#801). It carries no
// auth middleware on purpose: auth answers a guest with a redirect to login
// and keeps the Referer as the page to open after the next sign-in, which
// sent a sign-in to the page the previous account had left (#1050).
// ActivityHeartbeatRequest refuses a guest with a 401 instead.
Route::post('/activity/heartbeat', ActivityHeartbeatController::class)
    ->name('activity.heartbeat')
    ->middleware(['throttle:heartbeat', DoNotSaveSession::class]);

// Buy on the Pricing page (#985). Not localized, like the heartbeat: the page's script calls
// these on click. The server decides whether a checkout may start and creates its transaction.
Route::prefix('checkout/paddle')
    ->middleware(['auth', 'locale', 'throttle:paddle-checkout'])
    ->group(function () {
        Route::post('/', [PaddleCheckoutController::class, 'start'])->name('checkout.paddle.start');
        Route::post('/completed', [PaddleCheckoutController::class, 'completed'])->name('checkout.paddle.completed');
    });

// The subscriber buttons on Pricing and Profile (#985). Not localized, like checkout: plain
// form posts that act on the signed-in user's own subscription and return to the page.
Route::prefix('subscription')
    ->middleware(['auth', 'locale', 'throttle:subscription-actions'])
    ->group(function () {
        Route::post('/portal', [PremiumSubscriptionController::class, 'portal'])->name('subscription.portal');
        Route::post('/undo-cancellation', [PremiumSubscriptionController::class, 'undoCancellation'])->name('subscription.undo-cancellation');
    });

// Support chat (#771). Not localized, like the heartbeat: the panel calls these from
// any page. Open to guests, who are recognised by a cookie (GuestChatService). The
// locale middleware still sets the language from the user or the session, and a new
// conversation stores it.
Route::prefix('chat')
    ->name('chat.')
    ->middleware('locale')
    ->group(function () {
        Route::get('/messages', [ChatController::class, 'index'])->name('messages.index');
        Route::post('/messages', [ChatController::class, 'store'])
            ->middleware('throttle:chat-message')
            ->name('messages.store');
        Route::post('/read', [ChatController::class, 'markRead'])->name('read');
        Route::post('/guest', [ChatController::class, 'startGuest'])
            ->middleware('throttle:chat-guest-start')
            ->name('guest.start');
        // Checks its own signature, so a damaged or outdated link still lands on a page.
        Route::get('/continue/{conversation}', [ChatController::class, 'continueGuest'])
            ->whereNumber('conversation')
            ->name('guest.continue');
    });

Route::localizedGet('dashboard', [DashboardController::class, 'index'])
    ->name('localized.dashboard')
    ->middleware(['locale', 'auth']);

Route::localizedGet('piggy-banks', [PiggyBankController::class, 'index'])
    ->name('localized.piggy-banks.index')
    ->middleware(['auth']);

Route::localizedPatch('piggy-banks/list-preferences', [PiggyBankController::class, 'updateListPreferences'])
    ->name('localized.piggy-banks.list-preferences')
    ->middleware(['auth']);

Route::localizedGet('piggy-banks/{piggy_id}', [PiggyBankController::class, 'show'])
    ->name('localized.piggy-banks.show')
    ->middleware(['auth'])
    ->where('piggy_id', '[0-9]+');

Route::localizedPut('piggy-banks/{piggy_id}', [PiggyBankController::class, 'update'])
    ->name('localized.piggy-banks.update')
    ->middleware(['auth'])
    ->where('piggy_id', '[0-9]+');

Route::localizedDelete('piggy-banks/{piggy_id}', [PiggyBankController::class, 'destroy'])
    ->name('localized.piggy-banks.destroy')
    ->middleware(['auth'])
    ->where('piggy_id', '[0-9]+');

Route::localizedGet('piggy-banks/{piggy_id}/financial-summary', [PiggyBankController::class, 'getFinancialSummary'])
    ->name('localized.piggy-banks.financial-summary')
    ->middleware(['auth'])
    ->where('piggy_id', '[0-9]+');

Route::localizedPatch('piggy-banks/{piggy_id}/pause', [ScheduledSavingController::class, 'pausePiggyBank'])
    ->name('localized.piggy-banks.pause')
    ->middleware(['auth'])
    ->where('piggy_id', '[0-9]+');

Route::localizedPatch('piggy-banks/{piggy_id}/resume', [ScheduledSavingController::class, 'resumePiggyBank'])
    ->name('localized.piggy-banks.resume')
    ->middleware(['auth'])
    ->where('piggy_id', '[0-9]+');

Route::localizedPatch('piggy-banks/{piggy_id}/update-status-cancelled', [PiggyBankController::class, 'updateStatusToCancelled'])
    ->name('localized.piggy-banks.update-status-cancelled')
    ->middleware(['auth'])
    ->where('piggy_id', '[0-9]+');

Route::localizedPatch('piggy-banks/{piggy_id}/update-status-done', [PiggyBankController::class, 'updateStatusToDone'])
    ->name('localized.piggy-banks.update-status-done')
    ->middleware(['auth'])
    ->where('piggy_id', '[0-9]+');

Route::localizedGet('piggy-banks/{piggy_id}/schedule', [ScheduledSavingController::class, 'getSchedulePartial'])
    ->name('localized.piggy-banks.schedule')
    ->middleware(['auth'])
    ->where('piggy_id', '[0-9]+');

Route::localizedPost('piggy-banks/{piggy_id}/cancel', [PiggyBankController::class, 'cancel'])
    ->name('localized.piggy-banks.cancel')
    ->middleware(['auth'])
    ->where('piggy_id', '[0-9]+');

Route::localizedPost('piggy-banks/{piggy_id}/add-remove-money', [PiggyBankController::class, 'addOrRemoveMoney'])
    ->name('localized.piggy-banks.add-remove-money')
    ->middleware(['auth'])
    ->where('piggy_id', '[0-9]+');

Route::localizedPost('piggy-banks/{piggy_id}/add-remove-money/preview', [PiggyBankController::class, 'moneyPreview'])
    ->name('localized.piggy-banks.add-remove-money.preview')
    ->middleware(['auth'])
    ->where('piggy_id', '[0-9]+');

// Match my bank (#1024): the typed account balance is compared with what Akluma holds, and the
// difference is handed to the receiving piggy bank's page. The piggy bank comes in the form,
// because the vault page posts here too.
Route::localizedPost('account-check', [PiggyBankController::class, 'accountCheck'])
    ->name('localized.account-check')
    ->middleware(['auth']);

// The dialog's figures as they are now, read each time it opens, so a move made since the
// page loaded is never compared with an old total. Takes piggy_bank_id or vault_id.
Route::localizedGet('account-check/options', [PiggyBankController::class, 'accountCheckFigures'])
    ->name('localized.account-check.options')
    ->middleware(['auth']);

Route::localizedPost('piggy-banks/{piggy_id}/spread-shortfall', [ScheduledSavingController::class, 'spreadShortfall'])
    ->name('localized.piggy-banks.spread-shortfall')
    ->middleware(['auth'])
    ->where('piggy_id', '[0-9]+');

Route::localizedPost('piggy-banks/{piggy_id}/lower-savings', [ScheduledSavingController::class, 'lowerSavings'])
    ->name('localized.piggy-banks.lower-savings')
    ->middleware(['auth'])
    ->where('piggy_id', '[0-9]+');

Route::localizedPost('piggy-banks/{piggy_id}/mark-several-saved/preview', [ScheduledSavingController::class, 'markSeveralPreview'])
    ->name('localized.piggy-banks.mark-several-saved.preview')
    ->middleware(['auth'])
    ->where('piggy_id', '[0-9]+');

Route::localizedPost('piggy-banks/{piggy_id}/mark-several-saved', [ScheduledSavingController::class, 'markSeveral'])
    ->name('localized.piggy-banks.mark-several-saved')
    ->middleware(['auth'])
    ->where('piggy_id', '[0-9]+');

Route::localizedPost('piggy-banks/{piggy_id}/skip-savings/preview', [ScheduledSavingController::class, 'skipPreview'])
    ->name('localized.piggy-banks.skip-savings.preview')
    ->middleware(['auth'])
    ->where('piggy_id', '[0-9]+');

Route::localizedPost('piggy-banks/{piggy_id}/skip-savings', [ScheduledSavingController::class, 'skipSeveral'])
    ->name('localized.piggy-banks.skip-savings')
    ->middleware(['auth'])
    ->where('piggy_id', '[0-9]+');

Route::localizedPost('piggy-banks/{piggy_id}/empty', [PiggyBankController::class, 'emptyPiggyBank'])
    ->name('localized.piggy-banks.empty')
    ->middleware(['auth'])
    ->where('piggy_id', '[0-9]+');

// Shared piggy banks (#576)
Route::localizedPost('piggy-banks/{piggy_id}/invites', [PiggyBankShareController::class, 'storeInvite'])
    ->name('localized.piggy-banks.invites.store')
    ->middleware(['auth'])
    ->where('piggy_id', '[0-9]+');

Route::localizedDelete('piggy-banks/{piggy_id}/invites/{invite_id}', [PiggyBankShareController::class, 'destroyInvite'])
    ->name('localized.piggy-banks.invites.destroy')
    ->middleware(['auth'])
    ->where(['piggy_id' => '[0-9]+', 'invite_id' => '[0-9]+']);

Route::localizedPost('piggy-banks/{piggy_id}/leave', [PiggyBankShareController::class, 'leave'])
    ->name('localized.piggy-banks.leave')
    ->middleware(['auth'])
    ->where('piggy_id', '[0-9]+');

Route::localizedDelete('piggy-banks/{piggy_id}/members/{user_id}', [PiggyBankShareController::class, 'removeMember'])
    ->name('localized.piggy-banks.members.destroy')
    ->middleware(['auth'])
    ->where(['piggy_id' => '[0-9]+', 'user_id' => '[0-9]+']);

// The invite page: opened from a link, then at the clean address, and the Join form (#576)
Route::localizedGet('join/{token}', [PiggyBankShareController::class, 'showJoin'])
    ->name('localized.join.link')
    ->middleware(['throttle:piggy-bank-join'])
    ->where('token', '[A-Za-z0-9]{22}');

Route::localizedGet('join', [PiggyBankShareController::class, 'showJoin'])
    ->name('localized.join')
    ->middleware(['throttle:piggy-bank-join']);

Route::localizedPost('join', [PiggyBankShareController::class, 'acceptJoin'])
    ->name('localized.join.accept')
    ->middleware(['auth', 'throttle:piggy-bank-join']);

Route::localizedPost('piggy-banks/{piggy_id}/replan/preview', [PiggyBankController::class, 'replanPreview'])
    ->name('localized.piggy-banks.replan-preview')
    ->middleware(['auth', 'throttle:replan-preview'])
    ->where('piggy_id', '[0-9]+');

Route::localizedPost('piggy-banks/{piggy_id}/replan', [PiggyBankController::class, 'replan'])
    ->name('localized.piggy-banks.replan')
    ->middleware(['auth'])
    ->where('piggy_id', '[0-9]+');

Route::localizedPost('piggy-banks/{piggy_id}/reminder-day', [PiggyBankController::class, 'updateReminderDay'])
    ->name('localized.piggy-banks.reminder-day')
    ->middleware(['auth'])
    ->where('piggy_id', '[0-9]+');

// Draft Piggy Banks routes
Route::localizedGet('draft-piggy-banks', [PiggyBankDraftController::class, 'index'])
    ->name('localized.draft-piggy-banks.index')
    ->middleware(['auth']);

Route::localizedGet('draft-piggy-banks/{draft}', [PiggyBankDraftController::class, 'show'])
    ->name('localized.draft-piggy-banks.show')
    ->middleware(['auth'])
    ->where('draft', '[0-9]+');

Route::localizedPost('draft-piggy-banks/store', [PiggyBankDraftController::class, 'store'])
    ->name('localized.draft-piggy-banks.store')
    ->middleware(['auth']);

Route::localizedPost('draft-piggy-banks/{draft}/resume', [PiggyBankDraftController::class, 'resume'])
    ->name('localized.draft-piggy-banks.resume')
    ->middleware(['auth'])
    ->where('draft', '[0-9]+');

Route::localizedDelete('draft-piggy-banks/{draft}', [PiggyBankDraftController::class, 'destroy'])
    ->name('localized.draft-piggy-banks.destroy')
    ->middleware(['auth'])
    ->where('draft', '[0-9]+');

// Guest Draft Piggy Banks routes (no auth required)
Route::localizedPost('draft-piggy-banks/guest-store', [PiggyBankDraftController::class, 'guestStore'])
    ->name('localized.draft-piggy-banks.guest-store');

Route::localizedGet('draft-piggy-banks/saved', [PiggyBankDraftController::class, 'guestSaved'])
    ->name('localized.draft-piggy-banks.guest-saved');

// Vault routes
Route::localizedGet('vaults', [VaultController::class, 'index'])
    ->name('localized.vaults.index')
    ->middleware(['auth']);

Route::localizedGet('vaults/{vault_id}', [VaultController::class, 'show'])
    ->name('localized.vaults.show')
    ->middleware(['auth'])
    ->where('vault_id', '[0-9]+');

Route::localizedGet('vaults/create', [VaultController::class, 'create'])
    ->name('localized.vaults.create')
    ->middleware(['auth']);

Route::localizedPost('vaults', [VaultController::class, 'store'])
    ->name('localized.vaults.store')
    ->middleware(['auth']);

Route::localizedGet('vaults/{vault_id}/edit', [VaultController::class, 'edit'])
    ->name('localized.vaults.edit')
    ->middleware(['auth'])
    ->where('vault_id', '[0-9]+');

Route::localizedPut('vaults/{vault_id}', [VaultController::class, 'update'])
    ->name('localized.vaults.update')
    ->middleware(['auth'])
    ->where('vault_id', '[0-9]+');

Route::localizedDelete('vaults/{vault_id}', [VaultController::class, 'destroy'])
    ->name('localized.vaults.destroy')
    ->middleware(['auth'])
    ->where('vault_id', '[0-9]+');

Route::localizedGet('vaults/{vault_id}/cancel', [VaultController::class, 'cancel'])
    ->name('localized.vaults.cancel')
    ->middleware(['auth'])
    ->where('vault_id', '[0-9]+');

Route::localizedPost('vaults/{vault_id}/connect-piggy-bank', [VaultController::class, 'connectPiggyBank'])
    ->name('localized.vaults.connect-piggy-bank')
    ->middleware(['auth'])
    ->where('vault_id', '[0-9]+');

Route::localizedDelete('vaults/{vault_id}/disconnect-piggy-bank', [VaultController::class, 'disconnectPiggyBank'])
    ->name('localized.vaults.disconnect-piggy-bank')
    ->middleware(['auth'])
    ->where('vault_id', '[0-9]+');

// Test routes for development
Route::localizedPost('test-date/{piggy_id}', function ($piggy_id, Request $request) {
    // Verify the piggy bank exists but don't store the result
    PiggyBank::findOrFail($piggy_id);
    session(['test_date' => $request->test_date]);

    return back()->with('success', 'Test date set to: '.$request->test_date);
})
    ->name('localized.test.set-date')
    ->middleware(['auth'])
    ->where('piggy_id', '[0-9]+');

Route::localizedPost('test-date/{piggy_id}/clear', function () {
    session()->forget('test_date');

    return back()->with('success', 'Test date cleared');
})
    ->name('localized.test.clear-date')
    ->middleware(['auth'])
    ->where('piggy_id', '[0-9]+');

Route::localizedGet('profile', [ProfileController::class, 'edit'])
    ->name('localized.profile.edit')
    ->middleware(['locale', 'auth']);

Route::localizedPatch('profile', [ProfileController::class, 'update'])
    ->name('localized.profile.update')
    ->middleware(['auth']);

Route::localizedDelete('profile', [ProfileController::class, 'destroy'])
    ->name('localized.profile.destroy')
    ->middleware(['auth']);

// Income rows are keyed by currency and period in the request body and scoped through
// the user's relation, so there is no id parameter and no policy to bypass.
Route::localizedPost('profile/income', [ProfileController::class, 'storeIncome'])
    ->name('localized.profile.income.store')
    ->middleware(['auth']);

Route::localizedDelete('profile/income', [ProfileController::class, 'destroyIncome'])
    ->name('localized.profile.income.destroy')
    ->middleware(['auth']);

// Terms and Privacy routes (converted to localized macros)
Route::localizedGet('terms-of-service', function () {
    return view('legal.terms');
})
    ->name('localized.terms')
    ->middleware(['conditional.layout']);

Route::localizedGet('privacy-policy', function () {
    return view('legal.privacy');
})
    ->name('localized.privacy')
    ->middleware(['conditional.layout']);

Route::localizedGet('refund-policy', function () {
    return view('legal.refund');
})
    ->name('localized.refund')
    ->middleware(['conditional.layout']);

Route::localizedGet('pricing', PricingController::class)
    ->name('localized.pricing')
    ->middleware(['conditional.layout']);

Route::localizedGet('pricing-sign-in', PricingSignInController::class)
    ->name('localized.sign-in-to-subscribe');

// Where Paddle's checkout sends a buyer (#985). It never reads hasPremium(), because the
// webhook that writes the grant can arrive after this redirect.
Route::localizedGet('premium-thank-you', function () {
    return view('premium.thank-you');
})
    ->name('localized.premium.thank-you')
    ->middleware(['locale', 'auth']);

Route::localizedGet('about', function () {
    return view('about');
})
    ->name('localized.about')
    ->middleware(['conditional.layout']);

Route::localizedGet('faq', FaqController::class)
    ->name('localized.faq')
    ->middleware(['conditional.layout']);

// Open to guests, who see example data. The controller checks User::canUse() for signed-in users (#951).
Route::localizedGet('statistics', StatisticsController::class)
    ->name('localized.statistics')
    ->middleware(['conditional.layout']);

Route::localizedPatch('statistics/preferences', [StatisticsController::class, 'updatePreferences'])
    ->name('localized.statistics.preferences')
    ->middleware(['auth']);

Route::localizedPatch('statistics/series', [StatisticsController::class, 'updateSeries'])
    ->name('localized.statistics.series')
    ->middleware(['auth']);

// The welcome route - handled manually to avoid URI conflicts
Route::get('{locale}', function () {
    return view('welcome');
})
    ->name('localized.welcome')
    ->where('locale', implode('|', array_keys(config('app.available_languages'))))
    ->middleware('locale');

// \Log::info('DEBUG: Available locales from config:', array_keys(config('app.available_languages', [])));
// \Log::info('DEBUG: Current locale during route registration:', (array) app()->getLocale());

// Choose piggy bank type (gateway screen)
Route::localizedGet('create-piggy-bank/choose-type', [PiggyBankCreateController::class, 'chooseType'])
    ->name('localized.create-piggy-bank.choose-type')
    ->middleware(['conditional.layout']);

Route::localizedPost('create-piggy-bank/choose-type', [PiggyBankCreateController::class, 'storeTypeSelection'])
    ->name('localized.create-piggy-bank.store-type')
    ->middleware(['conditional.layout']);

// Classic piggy bank creation
Route::localizedGet('create-piggy-bank/classic', [PiggyBankCreateController::class, 'classicForm'])
    ->name('localized.create-piggy-bank.classic')
    ->middleware(['conditional.layout']);

Route::localizedPost('create-piggy-bank/classic/store', [PiggyBankCreateController::class, 'storeClassicPiggyBank'])
    ->name('localized.create-piggy-bank.classic.store')
    ->middleware(['auth', 'conditional.layout']);

Route::localizedPost('create-piggy-bank/classic/stash', [PiggyBankCreateController::class, 'stashClassicData'])
    ->name('localized.create-piggy-bank.classic.stash')
    ->middleware(['conditional.layout']);

Route::localizedPost('create-piggy-bank/scheduled/stash', [PiggyBankCreateController::class, 'stashScheduledSummary'])
    ->name('localized.create-piggy-bank.scheduled.stash')
    ->middleware(['conditional.layout']);

// Clear piggy bank type preference ("remember my choice")
Route::localizedGet('create-piggy-bank/clear-preference', [PiggyBankCreateController::class, 'clearTypePreference'])
    ->name('localized.create-piggy-bank.clear-preference')
    ->middleware(['auth']);

Route::localizedGet('create-piggy-bank/step-1', [PiggyBankCreateController::class, 'step1'])
    ->name('localized.create-piggy-bank.step-1')
    ->middleware(['conditional.layout']);

Route::localizedGet('create-piggy-bank/step-2', [PiggyBankCreateController::class, 'showStep2'])
    ->name('localized.create-piggy-bank.step-2.get')
    ->middleware(['conditional.layout']);

Route::localizedPost('create-piggy-bank/step-2', [PiggyBankCreateController::class, 'step2'])
    ->name('localized.create-piggy-bank.step-2')
    ->middleware(['conditional.layout']);

Route::localizedPost('create-piggy-bank/cancel', [PiggyBankCreateController::class, 'cancelCreation'])
    ->name('localized.create-piggy-bank.cancel')
    ->middleware(['conditional.layout']);

Route::localizedPost('create-piggy-bank/clear', function () {
    try {
        session()->forget([
            'pick_date_step1',
            'chosen_strategy',
            'pick_date_step3',
            'enter_saving_amount_step3',
            'payment_schedule',
            'final_payment_date',
            PiggyBankCreateController::PLAN_REFRESHED_SESSION_KEY,
        ]);
        session()->flash('success', __('You cleared the form.'));
    } catch (Exception) {
        session()->flash('error', __('There was an error during clearing the form. Refresh the page and try again.'));
    }

    return redirect()->back();
})
    ->name('localized.create-piggy-bank.clear')
    ->middleware(['conditional.layout']);

Route::localizedPost('create-piggy-bank/choose-strategy', [PiggyBankCreateController::class, 'storeStrategySelection'])
    ->name('localized.create-piggy-bank.choose-strategy')
    ->middleware(['conditional.layout']);

Route::localizedGet('create-piggy-bank/pick-date/step-3', [PiggyBankCreateController::class, 'renderStrategyView'])
    ->name('localized.create-piggy-bank.pick-date.step-3')
    ->middleware(['conditional.layout']);

Route::localizedGet('create-piggy-bank/enter-saving-amount/step-3', [PiggyBankCreateController::class, 'renderStrategyView'])
    ->name('localized.create-piggy-bank.enter-saving-amount.step-3')
    ->middleware(['conditional.layout']);

Route::localizedPost('create-piggy-bank/enter-saving-amount/calculate-target-dates', [PiggyBankCreateController::class, 'calculateTargetDates'])
    ->name('localized.create-piggy-bank.enter-saving-amount.calculate-target-dates')
    ->middleware(['conditional.layout']);

Route::localizedGet('create-piggy-bank/pick-date/show-summary', [PiggyBankCreateController::class, 'showSummary'])
    ->name('localized.create-piggy-bank.pick-date.show-summary')
    ->middleware(['conditional.layout']);

Route::localizedPost('create-piggy-bank/pick-date/show-summary', [PiggyBankCreateController::class, 'showSummary'])
    ->name('localized.create-piggy-bank.pick-date.show-summary.post')
    ->middleware(['conditional.layout']);

Route::localizedPost('create-piggy-bank/pick-date/store', [PiggyBankCreateController::class, 'storePiggyBank'])
    ->name('localized.create-piggy-bank.pick-date.store')
    ->middleware(['conditional.layout', 'auth']);

Route::localizedGet('create-piggy-bank/enter-saving-amount/show-summary', [PiggyBankCreateController::class, 'showEnterSavingAmountSummary'])
    ->name('localized.create-piggy-bank.enter-saving-amount.show-summary')
    ->middleware(['conditional.layout']);

Route::localizedPost('create-piggy-bank/enter-saving-amount/show-summary', [PiggyBankCreateController::class, 'showEnterSavingAmountSummary'])
    ->name('localized.create-piggy-bank.enter-saving-amount.show-summary.post')
    ->middleware(['conditional.layout']);

Route::localizedPost('create-piggy-bank/enter-saving-amount/store', [PiggyBankCreateController::class, 'storeEnterSavingAmountPiggyBank'])
    ->name('localized.create-piggy-bank.enter-saving-amount.store')
    ->middleware(['auth', 'conditional.layout']);

Route::localizedPost('create-piggy-bank/enter-saving-amount/process-step-3', [PiggyBankCreateController::class, 'processEnterSavingAmountStep3'])
    ->name('localized.create-piggy-bank.enter-saving-amount.process-step-3')
    ->middleware(['conditional.layout']);

// API and internal routes for create-piggy-bank (non-localized)
Route::post('api/create-piggy-bank/link-preview', [PiggyBankCreateController::class, 'fetchLinkPreview'])
    ->name('create-piggy-bank.api.link-preview');

Route::get('{locale}/create-piggy-bank/get-flash-messages', function () {
    $successMessage = session('success');
    $errorMessage = session('error');
    $warningMessage = session('warning');
    $infoMessage = session('info');

    if ($successMessage || $errorMessage || $warningMessage || $infoMessage) {
        session()->forget(['success', 'error', 'warning', 'info']);
    }

    return response()->json([
        'success' => $successMessage,
        'error' => $errorMessage,
        'warning' => $warningMessage,
        'info' => $infoMessage,
    ]);
})->name('create-piggy-bank.get-flash-messages');

Route::post('{locale}/create-piggy-bank/pick-date/calculate-frequencies', [PiggyBankCreateController::class, 'calculateFrequencyOptions'])
    ->name('create-piggy-bank.pick-date.calculate-frequencies')
    ->middleware('locale');

Route::post('create-piggy-bank/pick-date/store-frequency', [PiggyBankCreateController::class, 'storeSelectedFrequency'])
    ->name('create-piggy-bank.pick-date.store-frequency');

Route::post('create-piggy-bank/pick-date/show-summary', [PiggyBankCreateController::class, 'showSummary'])
    ->name('create-piggy-bank.pick-date.show-summary');

Route::post('create-piggy-bank/pick-date/store', [PiggyBankCreateController::class, 'storePiggyBank'])
    ->middleware(['auth'])
    ->name('create-piggy-bank.pick-date.store');

// Localized route group
Route::prefix('{locale}')
    ->middleware('locale')
    ->where(['locale' => '[a-z]{2}'])
    ->group(function () {

        Route::middleware(['auth'])->group(function () {

            Route::patch('preferences/update',
                [UserPreferencesController::class, 'updatePreferences'])
                ->name('localized.preferences.update');

            Route::patch('scheduled-savings/{periodicSaving}', [ScheduledSavingController::class, 'update'])
                ->name('localized.scheduled-savings.update');

            Route::patch('scheduled-savings/{periodicSaving}/skip', [ScheduledSavingController::class, 'skip'])
                ->name('localized.scheduled-savings.skip');

            Route::post('update-timezone', [UserPreferencesController::class, 'updateTimezone'])
                ->name('localized.update-timezone')
                ->middleware('throttle:timezone');

            Route::post('timezone-hint/hide', [UserPreferencesController::class, 'hideTimezoneHint'])
                ->name('localized.timezone-hint.hide')
                ->middleware('throttle:timezone');

            Route::post('timezone-hint/show', [UserPreferencesController::class, 'showTimezoneHint'])
                ->name('localized.timezone-hint.show')
                ->middleware('throttle:timezone');

        });

        Route::get('format-date', function (Request $request) {
            $date = $request->query('date');

            if (! $date) {
                return response()->json(['error' => 'Invalid date'], 400);
            }

            try {
                $dateObject = new DateTime($date);

                $locale = app()->getLocale();
                $formatter = new IntlDateFormatter(
                    $locale,
                    IntlDateFormatter::LONG,
                    IntlDateFormatter::NONE
                );
                $formattedDate = $formatter->format($dateObject);

                return response()->json(['formatted_date' => $formattedDate]);
            } catch (Exception $e) {
                return response()->json(['error' => 'Date formatting failed: '.$e->getMessage()], 500);
            }
        })->name('localized.format-date');

    });

Route::get('currency/switch/{currency}', action: function ($currency, Request $request) {
    try {
        //        \Illuminate\Support\Facades\Log::info('Currency switch route hit', [
        //            'referer_header' => $request->headers->get('referer'),
        //            'request_path' => $request->path(),
        //            'full_url' => $request->fullUrl(),
        //            'previous_url' => url()->previous(),
        //        ]);

        // Debug locale information
        $referer = $request->headers->get('referer');
        $localeFromReferer = null;

        if ($referer) {
            // Extract locale from referer URL - look for /xx/ pattern
            preg_match('/\/([a-z]{2})\//', $referer, $matches);
            $localeFromReferer = $matches[1] ?? null;
        }

        // Try to set locale based on referer first
        if ($localeFromReferer) {
            app()->setLocale($localeFromReferer);
            //            \Illuminate\Support\Facades\Log::info('Set locale from referer', [
            //                'new_locale' => app()->getLocale(),
            //            ]);
        }

        // Validate currency exists in config
        if (! CurrencyHelper::exists($currency)) {
            throw new Exception('Invalid currency.');
        }

        // Store the currency in session
        session(['currency' => $currency]);

        // Store in user record if authenticated
        if (auth()->check()) {
            /** @var User $user */
            $user = auth()->user();
            $user->setAttribute('currency', $currency);
            $user->save();
        }

        // Get the translated name with debug
        $currencyName = CurrencyHelper::name($currency);

        $successMessage = __('You switched the currency to :currency', ['currency' => $currencyName]);

        session()->flash('success', $successMessage);

        // Determine redirect target without triggering route() if avoidable
        $redirectTarget = $referer;

        if (! $redirectTarget) {
            try {
                $redirectTarget = route('localized.dashboard', ['locale' => app()->getLocale()]);
            } catch (Exception $e) {
                Log::warning('Dashboard route not found, falling back to root', ['locale' => app()->getLocale()]);
                $redirectTarget = '/';
            }
        }

        //        \Illuminate\Support\Facades\Log::info('Currency switch: redirect decision', [
        //            'referer_header' => $request->headers->get('referer'),
        //            'referer_variable' => $referer,
        //            'redirect_target' => $redirectTarget,
        //        ]);

        //        \Illuminate\Support\Facades\Log::info('Redirect response created', [
        //            'response_class' => get_class($response),
        //            'response_content' => method_exists($response, 'getTargetUrl') ? $response->getTargetUrl() : 'unknown',
        //        ]);

        return redirect($redirectTarget);
    } catch (Exception $e) {
        Illuminate\Support\Facades\Log::error('Currency switch error', [
            'error' => $e->getMessage(),
            'referer' => $request->headers->get('referer'),
            'previous_url' => url()->previous(),
        ]);

        session()->flash('error', __('There was a problem setting currency. Please reload the page and try again.'));

        // Try route fallback safely
        $fallback = url()->previous();
        if (! $fallback) {
            try {
                $fallback = route('localized.dashboard', ['locale' => app()->getLocale()]);
            } catch (Exception $ex) {
                Log::warning('Dashboard route not found in catch block, falling back to root', ['locale' => app()->getLocale()]);
                $fallback = '/';
            }
        }

        Illuminate\Support\Facades\Log::info('Redirecting after error to', ['url' => $fallback]);

        return redirect($fallback);
    }
})->name('global.currency.switch');

// Debug route for currency
// visit this to test: http://127.0.0.1:8000/current-currency
Route::get('/current-currency', function () {
    $currencyCode = session('currency', config('app.default_currency'));
    dd([
        'code' => $currencyCode,
        'name' => CurrencyHelper::name($currencyCode),
        'decimal_places' => CurrencyHelper::decimalPlaces($currencyCode),
    ]);
});

if (app()->environment('local')) {
    Route::get('/test-money', function () {
        try {
            // Test XOF with decimal
            $xof_decimal = Money::of('1000.00', 'XOF');
            dump('XOF with decimal: '.$xof_decimal->getAmount());
            dump('XOF with decimal (minor units): '.$xof_decimal->getMinorAmount()->toInt());

            // Test XOF without decimal
            $xof_whole = Money::of('1000', 'XOF');
            dump('XOF without decimal: '.$xof_whole->getAmount());
            dump('XOF without decimal (minor units): '.$xof_whole->getMinorAmount()->toInt());

            // Compare with EUR for reference
            $eur = Money::of('1000.00', 'EUR');
            dump('EUR: '.$eur->getAmount());
            dump('EUR (minor units): '.$eur->getMinorAmount()->toInt());

        } catch (Exception $e) {
            dump('Error: '.$e->getMessage());
        }
    });
}

if (app()->environment('local')) {
    Route::get('/test-currency-helper', function () {
        // Test with XOF (should return false)
        dump('XOF has decimals: '.(CurrencyHelper::hasDecimalPlaces('XOF') ? 'true' : 'false'));

        // Test with EUR (should return true)
        dump('EUR has decimals: '.(CurrencyHelper::hasDecimalPlaces('EUR') ? 'true' : 'false'));

        // Test with your current session currency
        $currentCurrency = session('currency', config('app.default_currency'));
        dump('Current currency ('.$currentCurrency.') has decimals: '.
            (CurrencyHelper::hasDecimalPlaces($currentCurrency) ? 'true' : 'false'));
    });
}

if (app()->environment('local')) {
    Route::get('/email/preview/saving-reminder', function () {
        $user = User::first();
        $piggyBank = $user->piggyBanks()->first();
        $scheduledSaving = $piggyBank->scheduledSavings()->first();

        return new SavingReminderMail(
            $user,
            $piggyBank,
            $scheduledSaving
        );
    });
}

Route::get('/debug-route-registration', function () {
    echo '<h1>🔍 Route Registration Debug</h1>';

    // Clear existing routes to start fresh
    echo '<h2>Clearing existing routes...</h2>';

    // Re-register just the welcome route to see what happens
    echo '<h2>Manually testing welcome route registration...</h2>';

    // Test the macro directly
    try {
        $macro = Route::localizedGet('test-welcome', function () {
            return 'test welcome';
        })->name('localized.test-welcome');

        // Force destructor
        unset($macro);

        echo '<pre>Welcome macro test completed</pre>';

        // Check what routes were created
        $routeCollection = Route::getRoutes();
        foreach ($routeCollection as $route) {
            $name = $route->getName() ?? 'unnamed';
            if (str_contains($name, 'test-welcome')) {
                echo "<pre>✅ Found: $name → {$route->uri()}</pre>";
            }
        }

    } catch (Exception $e) {
        echo "<pre>❌ Error: {$e->getMessage()}</pre>";
    }

    return '';
});

Route::fallback(function (Request $request) {
    // If this fallback is hit because of an auth failure, redirect to log in
    //    \Log::info('🔍 Fallback route hit', [
    //        'path' => $request->path(),
    //        'has_intended_url' => $request->session()->has('url.intended'),
    //        'intended_url' => session('url.intended'),
    //        'requested_locale' => session('requested_locale'),
    //        'segment_1' => $request->segment(1),
    //    ]);

    if ($request->session()->has('url.intended')) {
        // Use the requested locale if available
        $redirectLocale = session('requested_locale', $request->segment(1));
        $availableLocales = array_keys(config('app.available_languages', []));

        if (! in_array($redirectLocale, $availableLocales)) {
            $redirectLocale = session('locale', 'en');
        }

        return redirect()->route('localized.login.'.$redirectLocale, ['locale' => $redirectLocale]);
    }

    // Otherwise, use the existing fallback logic
    $locale = Auth::check() ? Auth::user()->language : (session('locale') ?? 'en');

    $availableLocales = array_keys(config('app.available_languages', []));
    if (! in_array($locale, $availableLocales)) {
        $locale = 'en';
    }

    return redirect("/$locale");
});

require __DIR__.'/auth.php';
