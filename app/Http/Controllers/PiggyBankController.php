<?php

namespace App\Http\Controllers;

use App\Enums\Feature;
use App\Enums\MoneyPlanChoice;
use App\Enums\PiggyBankEventType;
use App\Enums\ReplanMode;
use App\Enums\SavingsLoweredSource;
use App\Exceptions\StalePlanException;
use App\Helpers\CurrencyHelper;
use App\Helpers\MoneyFormatHelper;
use App\Http\Requests\DeletePiggyBankRequest;
use App\Http\Requests\ReplanRequest;
use App\Http\Requests\UpdatePiggyBankListPreferencesRequest;
use App\Http\Requests\UpdateReminderDayRequest;
use App\Mail\SharedPiggyBankDeletedMail;
use App\Models\PiggyBank;
use App\Models\Vault;
use App\Services\ClassicReminderService;
use App\Services\PiggyBankEventService;
use App\Services\ReminderDayService;
use App\Services\ReplanPresenter;
use App\Services\SavingDayService;
use App\Services\ScheduledSavingMarkService;
use App\Services\ScheduleForecastService;
use App\Services\ScheduleRecalculationService;
use App\Services\SharedPiggyBankService;
use Brick\Math\BigDecimal;
use Brick\Money\Money;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;
use Throwable;

class PiggyBankController extends Controller
{
    public function index(): View
    {
        $user = auth()->user();

        // Shared piggy banks the user has joined sit among their own, in the same order (#576)
        $query = PiggyBank::ownedOrJoinedBy($user);

        if ($user->piggy_banks_hide_non_active) {
            $query->where('status', 'active');
        }

        $direction = $user->piggy_banks_newest_first ? 'desc' : 'asc';

        $piggyBanks = $query
            ->orderBy('created_at', $direction)
            ->orderBy('id', $direction)
            ->get();

        $hasHiddenPiggyBanks = $piggyBanks->isEmpty()
            && $user->piggy_banks_hide_non_active
            && PiggyBank::ownedOrJoinedBy($user)->exists();

        // Get the values before clearing
        $newPiggyBankId = session('newPiggyBankId');
        $newPiggyBankCreatedTime = session('newPiggyBankCreatedTime');

        // Debug output to laravel.log
        // \Log::info('Piggy Bank Index Page Loaded', [
        //     'session_has_newPiggyBankId' => session()->has('newPiggyBankId'),
        //     'newPiggyBankId' => $newPiggyBankId,
        //     'newPiggyBankCreatedTime' => $newPiggyBankCreatedTime,
        //     'url' => request()->fullUrl(),
        //     'session_id' => session()->getId(),
        //     'time' => now()->toDateTimeString()
        // ]);

        // Clear them after getting the values
        session()->forget(['newPiggyBankId', 'newPiggyBankCreatedTime']);

        return view('piggy-banks.index', compact('piggyBanks', 'newPiggyBankId', 'newPiggyBankCreatedTime', 'hasHiddenPiggyBanks'));
    }

    /**
     * Persist the piggy banks index display preferences for the signed-in user.
     *
     * Both checkboxes live in the same form, so an absent key genuinely means
     * unchecked and both columns are written on every submit.
     */
    public function updateListPreferences(UpdatePiggyBankListPreferencesRequest $request): RedirectResponse
    {
        auth()->user()->update([
            'piggy_banks_hide_non_active' => $request->boolean('hide_non_active'),
            'piggy_banks_newest_first' => $request->boolean('newest_first'),
        ]);

        return redirect(localizedRoute('localized.piggy-banks.index'));
    }

    public function update(Request $request, $piggy_id)
    {
        $piggyBank = PiggyBank::findOrFail($piggy_id);

        if (! Gate::allows('contribute', $piggyBank)) {
            abort(403);
        }

        // A member edits the name, details, target and date only (#576, #1104). The reminder
        // and the vault stay the owner's, and the member's form does not carry them.
        $isOwner = auth()->id() === $piggyBank->user_id;

        if (! $isOwner && $request->hasAny(['vault_id', ...PiggyBank::CLASSIC_REMINDER_FIELDS])) {
            abort(403);
        }

        // Validation
        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'details' => ['nullable', 'string', 'max:5000'],
            'vault_id' => ['nullable', 'exists:vaults,id'],
        ];
        $messages = [];

        // Only a classic piggy bank has an editable target (#594); a scheduled goal is #573
        if ($piggyBank->isClassic()) {
            [$rules['classic_target'], $messages] = PiggyBank::classicTargetValidation($piggyBank->currency);

            // The date to aim for (#1104). The form resubmits every field, so a stored date
            // that has passed must not block a rename: the "after today" rule runs only when
            // the date changes, against the today of whoever is editing. On a done or
            // cancelled piggy bank a changed date is refused further down, whatever its value.
            $storedTargetDate = $piggyBank->classic_target_date?->toDateString();
            $targetDateChanged = $request->has('classic_target_date')
                && $request->input('classic_target_date') !== $storedTargetDate;
            $rules['classic_target_date'] = ['nullable', 'date_format:Y-m-d'];

            if ($targetDateChanged && ! in_array($piggyBank->status, ['cancelled', 'done'])) {
                [$rules['classic_target_date'], $dateMessages] = PiggyBank::classicTargetDateValidation(
                    app(SavingDayService::class)->today()
                );
                $messages = [...$messages, ...$dateMessages];
            }

            if ($isOwner) {
                [$reminderRules, $reminderMessages] = PiggyBank::classicReminderValidation($piggyBank->currency, $request->all());
                $rules = [...$rules, ...$reminderRules];
                $messages = [...$messages, ...$reminderMessages];
            }
        }

        $validator = Validator::make($request->all(), $rules, $messages);

        if ($validator->fails()) {
            return $this->backWithValidationErrors($validator);
        }

        $validated = $validator->validated();

        // The vault select is disabled on a done or cancelled piggy bank, so it is not
        // submitted at all. An absent key means "leave the vault as it is"; reading it
        // unguarded made every save of such a piggy bank a 500.
        $validated['vault_id'] = array_key_exists('vault_id', $validated) ? $validated['vault_id'] : $piggyBank->vault_id;

        // Additional validation: ensure vault belongs to user
        if ($validated['vault_id']) {
            $vault = auth()->user()->vaults()->find($validated['vault_id']);
            if (! $vault) {
                abort(403, 'Vault does not belong to user');
            }
        }

        // A shared piggy bank cannot be in a vault (#576): its money sits in different
        // people's accounts. The select is disabled, so this catches a crafted request.
        if ($piggyBank->isShared() && $validated['vault_id'] !== $piggyBank->vault_id) {
            return redirect()
                ->back()
                ->withErrors(['vault_id' => __('share_vault_locked')])
                ->with('error', __('share_vault_locked'));
        }

        // Prevent connecting to a vault if status is 'cancelled' or 'done'
        if (in_array($piggyBank->status, ['cancelled', 'done']) && $validated['vault_id'] !== $piggyBank->vault_id) {
            $vaultError = __('vault_cant_connect_status', ['status' => strtolower(__($piggyBank->status))]);

            return redirect()
                ->back()
                ->withErrors(['vault_id' => $vaultError])
                ->with('error', $vaultError);
        }

        // An absent key means the field was not submitted (it is disabled on a done or
        // cancelled piggy bank), which leaves the target as it is. A submitted empty value
        // arrives as null and clears it.
        $targetSubmitted = array_key_exists('classic_target', $validated);

        if ($targetSubmitted && in_array($piggyBank->status, ['cancelled', 'done'])) {
            $storedTarget = $piggyBank->classic_target === null ? null : (float) $piggyBank->classic_target;
            $postedTarget = $validated['classic_target'] === null ? null : (float) $validated['classic_target'];

            if ($storedTarget !== $postedTarget) {
                return redirect()
                    ->back()
                    ->withErrors(['classic_target' => __('classic_target_locked_status')])
                    ->with('error', __('classic_target_locked_status'));
            }
        }

        // The date follows the target's rules: an absent key leaves it as it is, a submitted
        // empty value clears it, and a done or cancelled piggy bank refuses any change. A
        // scheduled piggy bank has no rule for the field, so a posted date never gets here.
        $targetDateSubmitted = array_key_exists('classic_target_date', $validated);

        if ($targetDateSubmitted && in_array($piggyBank->status, ['cancelled', 'done'])
            && $validated['classic_target_date'] !== $piggyBank->classic_target_date?->toDateString()) {
            return redirect()
                ->back()
                ->withErrors(['classic_target_date' => __('classic_target_date_locked_status')])
                ->with('error', __('classic_target_date_locked_status'));
        }

        // Update only allowed fields
        $update = [
            'name' => $validated['name'],
            'details' => $validated['details'],
            'vault_id' => $validated['vault_id'],
        ];

        if ($targetSubmitted) {
            $update['classic_target'] = $validated['classic_target'];
        }

        if ($targetDateSubmitted) {
            $update['classic_target_date'] = $validated['classic_target_date'];
        }

        $piggyBank->fill($update);

        // The savings reminder (#680), after the target so a new target is the one checked.
        // Its fields are disabled on a done or cancelled piggy bank, so a submitted rule
        // there is refused if it would change anything.
        $reminderStoredOff = false;

        if ($piggyBank->isClassic() && $isOwner) {
            $reminderStoredOff = app(ClassicReminderService::class)->applyRule($piggyBank, $validated);

            if (in_array($piggyBank->status, ['cancelled', 'done']) && $piggyBank->isDirty(ClassicReminderService::RULE_COLUMNS)) {
                return redirect()
                    ->back()
                    ->withErrors(['classic_reminder_enabled' => __('classic_reminder_locked_status')])
                    ->with('error', __('classic_reminder_locked_status'));
            }
        }

        $piggyBank->save();

        // Get current locale
        $locale = app()->getLocale();

        $redirect = redirect()
            ->route('localized.piggy-banks.show.'.$locale, ['locale' => $locale, 'piggy_id' => $piggyBank->id])
            ->with('status', __('You updated your piggy bank successfully'));

        return $reminderStoredOff
            ? $redirect->with('warning', __('classic_reminder_target_reached_on_save'))
            : $redirect->with('success', __('You updated your piggy bank successfully'));
    }

    public function show($piggy_id): View
    {
        // \Log::info('🏦 PiggyBankController::show called', [
        //     'piggy_id' => $piggy_id,
        //     'url' => request()->fullUrl(),
        //     'user_id' => auth()->id(),
        //     'is_authenticated' => auth()->check(),
        //     'app_locale' => app()->getLocale(),
        //     'session_locale' => session('locale'),
        // ]);

        try {
            $piggyBank = PiggyBank::findOrFail($piggy_id);

            // \Log::info('🏦 PiggyBank found', [
            //     'piggy_bank_id' => $piggyBank->id,
            //     'owner_id' => $piggyBank->user_id,
            //     'current_user_id' => auth()->id(),
            // ]);

            if (! Gate::allows('view', $piggyBank)) {
                // \Log::warning('🚫 Gate check failed for piggy bank access', [
                //     'piggy_bank_id' => $piggyBank->id,
                //     'owner_id' => $piggyBank->user_id,
                //     'current_user_id' => auth()->id(),
                // ]);
                abort(403);
            }

            // \Log::info('✅ Gate check passed, rendering view');

            if (request()->has('cancelled')) {
                session()->flash('warning', __('edit_cancelled_message'));
            }

            if (request()->has('status_updated')) {
                $updatedStatus = request('status_updated');
                if ($updatedStatus === 'done') {
                    session()->flash('success', __('Piggy bank marked as done.'));
                } elseif ($updatedStatus === 'cancelled') {
                    session()->flash('success', __('Piggy bank has been cancelled.'));
                }
            }

            if ($piggyBank->isClassic()) {
                $manualTransactions = $piggyBank->transactions()
                    ->whereIn('type', ['manual_add', 'manual_withdraw'])
                    ->with('user')
                    ->orderByDesc('created_at')
                    ->limit(20)
                    ->get();

                // "I already saved it" in the reminder email (#680) opens the page with ?add=<amount>.
                // It only fills the add field; nothing is written on GET. A value the add form
                // would refuse is ignored, and a closed piggy bank says why instead.
                $prefillAmount = null;
                $prefillOnClosedPiggyBank = false;
                $requestedAmount = request()->query('add');

                if (is_string($requestedAmount)) {
                    if ($piggyBank->status !== 'active') {
                        $prefillOnClosedPiggyBank = true;
                    } elseif (Validator::make(['add' => $requestedAmount], ['add' => ['required', ...CurrencyHelper::amountRules($piggyBank->currency)]])->passes()) {
                        $prefillAmount = $requestedAmount;
                    }
                }

                return view('piggy-banks.show-classic', [
                    'piggyBank' => $piggyBank,
                    'manualTransactions' => $manualTransactions,
                    'prefillAmount' => $prefillAmount,
                    'prefillOnClosedPiggyBank' => $prefillOnClosedPiggyBank,
                    'isOwner' => auth()->id() === $piggyBank->user_id,
                    'accountCheckOptions' => $this->accountCheckOptions($piggyBank),
                    'accountCheckHandoff' => $this->accountCheckHandoff($piggyBank),
                    'sharing' => app(SharedPiggyBankService::class)->sharingCard($piggyBank, auth()->user(), session('new_invite_id')),
                    'deletionStakeholders' => auth()->id() === $piggyBank->user_id
                        ? app(SharedPiggyBankService::class)->deletionStakeholders($piggyBank)
                        : collect(),
                ]);
            }

            $scheduledSavings = $piggyBank->scheduledSavings()
                ->active()
                ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
                ->orderBy('saving_date', 'asc')
                ->paginate(50)
                ->setPath(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]));

            return view('piggy-banks.show', [
                'piggyBank' => $piggyBank,
                'scheduledSavings' => $scheduledSavings,
                'accountCheckOptions' => $this->accountCheckOptions($piggyBank),
                'accountCheckHandoff' => $this->accountCheckHandoff($piggyBank),
            ]);
        } catch (\Exception $e) {
            // \Log::error('❌ Error in PiggyBankController::show', [
            //     'error' => $e->getMessage(),
            //     'trace' => $e->getTraceAsString(),
            // ]);
            throw $e;
        }
    }

    public function cancel($piggy_id)
    {
        $piggyBank = PiggyBank::findOrFail($piggy_id);

        if (! Gate::allows('update', $piggyBank)) {
            abort(403);
        }

        return redirect()
            ->route('localized.piggy-banks.show', ['locale' => app()->getLocale(), 'piggy_id' => $piggyBank->id])
            ->with('status', __('Changes cancelled'))
            ->with('warning', __('You cancelled editing your piggy bank details.'));
    }

    public function updateStatusToCancelled($piggy_id, PiggyBankEventService $events)
    {
        $piggyBank = PiggyBank::findOrFail($piggy_id);

        if (! Gate::allows('update', $piggyBank)) {
            abort(403);
        }

        // Check if piggy bank can be cancelled
        if (in_array($piggyBank->status, ['done', 'cancelled'])) {
            return response()->json([
                'error' => 'Cannot cancel a completed or already cancelled piggy bank.',
            ], 400);
        }

        DB::transaction(function () use ($piggyBank, $events) {
            $old = ['status' => $piggyBank->status, 'vault_id' => $piggyBank->vault_id];

            $piggyBank->update([
                'status' => 'cancelled',
                'vault_id' => null,
                'cancelled_at' => now(),
            ]);

            $events->record($piggyBank, PiggyBankEventType::Cancelled, $old, ['status' => 'cancelled', 'vault_id' => null]);
        });

        return response()->json([
            'status' => 'cancelled',
            'message' => __('Piggy bank has been cancelled.'),
        ]);
    }

    /**
     * Delete a piggy bank for good, in any status (#839). The request has already checked
     * the delete ability and the typed name. The deletion is counted first, because the
     * count reads the row, and the foreign keys remove everything that belongs to the piggy
     * bank. No row lock is taken: SharedPiggyBankService::join() locks the invite and then
     * the piggy bank, and a delete that locked the piggy bank first would reach the invite
     * through the cascade in the opposite order, which can deadlock.
     *
     * On a shared piggy bank everyone else with a stake is read before the delete, and each
     * gets one email with their own totals once it has committed. A suspended person gets
     * none, as with the reminder emails.
     */
    public function destroy(DeletePiggyBankRequest $request, $piggy_id, PiggyBankEventService $events, SharedPiggyBankService $sharedPiggyBanks): RedirectResponse
    {
        $piggyBank = $request->piggyBank();

        $stakeholders = DB::transaction(function () use ($piggyBank, $events, $sharedPiggyBanks) {
            $stakeholders = $sharedPiggyBanks->deletionStakeholders($piggyBank);

            $events->recordDeletion($piggyBank);

            $piggyBank->delete();

            return $stakeholders;
        });

        foreach ($stakeholders as $stakeholder) {
            if ($stakeholder['user']->isSuspended()) {
                continue;
            }

            Mail::to($stakeholder['user'])->queue(
                (new SharedPiggyBankDeletedMail(
                    $stakeholder['user']->name,
                    $request->user()->name,
                    $piggyBank->name,
                    $stakeholder['putIn'],
                    $stakeholder['takenOut'],
                    $piggyBank->currency,
                    $stakeholder['left'],
                ))->locale($stakeholder['user']->language ?? config('app.locale'))
            );
        }

        return redirect(localizedRoute('localized.piggy-banks.index'))
            ->with('success', __('piggy_bank_deleted'));
    }

    public function updateStatusToDone($piggy_id, PiggyBankEventService $events)
    {
        $piggyBank = PiggyBank::findOrFail($piggy_id);

        if (! Gate::allows('update', $piggyBank)) {
            abort(403);
        }

        if (in_array($piggyBank->status, ['done', 'cancelled'])) {
            return response()->json([
                'error' => 'Cannot mark a completed or cancelled piggy bank as done.',
            ], 400);
        }

        DB::transaction(function () use ($piggyBank, $events) {
            $oldStatus = $piggyBank->status;

            $piggyBank->update([
                'status' => 'done',
                'actual_completed_at' => now(),
            ]);

            // The balance and goal at this moment tell a goal finished at 10% from one finished at 100%
            $events->record($piggyBank, PiggyBankEventType::MarkedDone, ['status' => $oldStatus], ['status' => 'done'], [
                'balance' => $piggyBank->balance,
                'goal' => $piggyBank->current_goal,
                'remaining_amount' => $piggyBank->remaining_amount,
            ]);
        });

        return response()->json([
            'status' => 'done',
            'message' => __('Piggy bank marked as done.'),
        ]);
    }

    /**
     * What to ask before money moves (#847): the "What is this money for?" dialog, or a short confirmation.
     *
     * The dialog only for an add on an active scheduled piggy bank with pending savings,
     * unless the amount is an unchanged "Add money now" fill (#655), which stays extra.
     * Everything else gets the short confirmation, so no money moves without one question
     * first. Amounts are formatted here, so the page does no money arithmetic.
     *
     * The dialog also carries `plan` (#1105) when adding the amount as extra money would end
     * the plan above the goal and the pending savings can be lowered to end at it: the two
     * choices shown under "Extra money". An add that completes the goal never carries it.
     * A take out from a scheduled piggy bank carries `plan` when it would leave the plan
     * short of the goal by at least one unit and a saving is due after today, unless it is
     * larger than the balance.
     */
    public function moneyPreview(Request $request, $piggy_id, ScheduledSavingMarkService $markService, ScheduleForecastService $forecastService): JsonResponse
    {
        $piggyBank = PiggyBank::findOrFail($piggy_id);

        if (! Gate::allows('contribute', $piggyBank)) {
            abort(403);
        }

        $lockedError = $this->moneyLockedError($piggyBank);
        if ($lockedError) {
            return response()->json(['status' => 'error', 'message' => $lockedError], 422);
        }

        [$rules, $messages] = $this->moneyRules($piggyBank);

        $validated = $request->validate($rules + [
            'from_forecast' => ['nullable', 'boolean'],
        ], $messages);

        $amount = MoneyFormatHelper::format((float) $validated['amount'], $piggyBank->currency);

        if ($validated['type'] === 'manual_withdraw') {
            $confirmation = [
                'mode' => 'confirm',
                'title' => __('money_confirm_take_out_title', ['amount' => $amount]),
                'button' => __('money_confirm_take_out_button', ['amount' => $amount]),
            ];
            // No choices for a take out larger than the balance: the save refuses it as an overdraft
            $plan = $piggyBank->isClassic() || $validated['amount'] > $piggyBank->balance
                ? null
                : $forecastService->takeOutPlan($piggyBank, $validated['amount']);

            return response()->json($plan === null ? $confirmation : $confirmation + ['plan' => $plan]);
        }

        if (! $piggyBank->isClassic() && ! $request->boolean('from_forecast')) {
            $allocation = $markService->allocate($piggyBank, $validated['amount']);

            if ($allocation['covered']->isNotEmpty() || $allocation['next']) {
                $preview = $markService->addMoneyPreview($piggyBank, $validated['amount'], $allocation);
                $plan = $allocation['completes_goal'] ? null : $forecastService->addMoneyPlan($piggyBank, $validated['amount']);

                return response()->json($plan === null ? $preview : $preview + ['plan' => $plan]);
            }
        }

        // An "Add money now" fill says what it is for, since it differs from the usual question
        $titleKey = ! $piggyBank->isClassic() && $request->boolean('from_forecast')
            ? 'money_confirm_gap_title'
            : 'money_confirm_add_title';

        return response()->json([
            'mode' => 'confirm',
            'title' => __($titleKey, ['amount' => $amount]),
            'button' => __('add_money_button', ['amount' => $amount]),
        ]);
    }

    /**
     * Why this piggy bank cannot take a money move right now, or null when it can.
     *
     * A done or cancelled classic piggy bank is closed for good: its page hides the money
     * form, and this refuses a direct request too (#594). A scheduled piggy bank takes
     * money only while active, as its page's disabled money form already says (#469).
     */
    private function moneyLockedError(PiggyBank $piggyBank): ?string
    {
        if ($piggyBank->canTakeMoney()) {
            return null;
        }

        return $piggyBank->isClassic() ? __('classic_money_locked_status') : __('piggy_bank_not_active');
    }

    /**
     * The piggy banks Match my bank offers on a piggy bank's page (#1024), the open one first,
     * or none when the page shows no button.
     *
     * Only the owner of an unshared piggy bank that can take money gets the button. In a
     * vault the list is the vault's piggy banks that can take money in the open one's
     * currency, because the typed figure is in that currency; without a vault it is the open
     * piggy bank alone.
     *
     * @return array<int, array{id: int, name: string, type: string, currency: string, balance: string, has_decimals: bool, decimals_note: ?string}>
     */
    private function accountCheckOptions(PiggyBank $piggyBank): array
    {
        if (auth()->id() !== $piggyBank->user_id || $piggyBank->isShared() || ! $piggyBank->canTakeMoney()) {
            return [];
        }

        return $piggyBank->matchMyBankChoices()
            ->map(fn (PiggyBank $option): array => $option->matchMyBankOption())
            ->values()
            ->all();
    }

    /**
     * Match my bank's figures as they are now (#1024), for a piggy bank's page or a vault's.
     *
     * The dialog reads this each time it opens. Add Money and Take Out save without reloading
     * the page, and another tab can move money too, so the figures rendered with the page go
     * stale. The checks are the ones accountCheck() makes, and the list is the one the page
     * renders, so the dialog never offers or compares anything the page would not.
     */
    public function accountCheckFigures(Request $request): JsonResponse
    {
        if (! $request->user()->canUse(Feature::MatchMyBank)) {
            abort(403);
        }

        if ($request->filled('vault_id')) {
            $vault = Vault::findOrFail($request->integer('vault_id'));

            if (! Gate::allows('view', $vault)) {
                abort(403);
            }

            return response()->json(['options' => $vault->matchMyBankOptions()]);
        }

        $piggyBank = PiggyBank::findOrFail($request->integer('piggy_bank_id'));

        if (! Gate::allows('update', $piggyBank) || $piggyBank->isShared()) {
            abort(403);
        }

        return response()->json(['options' => $this->accountCheckOptions($piggyBank)]);
    }

    /**
     * What Match my bank handed to this piggy bank's page (#1024), or null on an ordinary visit.
     *
     * accountCheck() flashes the figures for one request, so a reload shows the page as usual.
     * The page fills the amount, opens its own dialog and shows these rows at its top: what
     * the bank account holds, what Akluma held for it (named by the vault, or by the piggy
     * bank when there is none), and the difference with its direction.
     *
     * @return array{type: string, amount: string, compared_total: string, account: string, held_label: string, held: string, difference: string}|null
     */
    private function accountCheckHandoff(PiggyBank $piggyBank): ?array
    {
        $check = session('account_check');

        if (! is_array($check) || ($check['piggy_bank_id'] ?? null) !== $piggyBank->id || ! $piggyBank->canTakeMoney()) {
            return null;
        }

        $locale = app()->getLocale();
        $format = fn (string $figure): string => CurrencyHelper::money($figure, $piggyBank->currency)->formatToLocale($locale);
        $vault = $check['vault_id'] ? $piggyBank->vault : null;

        return [
            'type' => $check['type'],
            'amount' => $check['amount'],
            'compared_total' => $check['compared_total'],
            'account' => $format($check['balance']),
            'held_label' => $vault
                ? __('account_check.vault_label', ['name' => $vault->name])
                : __('account_check.piggy_bank_label', ['name' => $piggyBank->name]),
            'held' => $format($check['compared_total']),
            'difference' => $format($check['amount']),
        ];
    }

    /**
     * Whether the total Match my bank compared with has changed since its check (#1024).
     *
     * Called under the receiving piggy bank's lock, so every move that finished before this
     * save started is counted. A sibling in the vault is not locked: two saves in the same
     * instant from two tabs can both pass, which the plan accepts. False for an ordinary move,
     * which sends no total.
     */
    private function accountCheckChanged(PiggyBank $piggyBank, ?string $checkedTotal): bool
    {
        if ($checkedTotal === null) {
            return false;
        }

        return BigDecimal::of($checkedTotal)->compareTo(BigDecimal::of($piggyBank->matchMyBankTotal())) !== 0;
    }

    /**
     * Match my bank (#1024): compare a typed account balance with what Akluma holds, and hand
     * the difference to the receiving piggy bank's own Add Money or Take Out dialog.
     *
     * Nothing is written here. A higher figure opens the piggy bank's page with an add
     * filled in, a lower one with a take out, and the saver confirms there, so the app keeps
     * one money path. The figures travel in a session flash, never in a URL. An equal figure
     * and a take out larger than the piggy bank holds go back with a message.
     */
    public function accountCheck(Request $request): RedirectResponse
    {
        $request->validateWithBag('accountCheck', [
            'piggy_bank_id' => ['required', 'integer'],
        ]);

        $piggyBank = PiggyBank::findOrFail($request->integer('piggy_bank_id'));

        // Owner only, and never a shared piggy bank: its money sits in several people's accounts (#576)
        if (! Gate::allows('update', $piggyBank) || $piggyBank->isShared()) {
            abort(403);
        }

        $back = redirect()->back(fallback: localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]));

        if (! $request->user()->canUse(Feature::MatchMyBank)) {
            return $back->with('error', Feature::MatchMyBank->note());
        }

        $lockedError = $this->moneyLockedError($piggyBank);
        if ($lockedError) {
            return $back->with('error', $lockedError);
        }

        $currency = $piggyBank->currency;
        $decimalsNote = CurrencyHelper::decimalsNote($currency);

        $validated = $request->validateWithBag('accountCheck', [
            'balance' => ['required', ...CurrencyHelper::amountRules($currency, allowZero: true)],
        ], $decimalsNote ? ['balance.regex' => $decimalsNote] : [], [
            'balance' => __('account_check.balance_label'),
        ]);

        $locale = app()->getLocale();
        $typed = CurrencyHelper::money($validated['balance'], $currency);
        $comparedTotal = $piggyBank->matchMyBankTotal();
        $difference = $typed->minus(CurrencyHelper::money($comparedTotal, $currency));

        if ($difference->isZero()) {
            return $back->with('success', __('account_check.matched', ['amount' => $typed->formatToLocale($locale)]));
        }

        $amount = $difference->abs();

        if ($difference->isNegative()) {
            $holds = fn (PiggyBank $choice): Money => CurrencyHelper::money($choice->ledgerBalance(), $currency);
            $held = $holds($piggyBank);

            if ($amount->isGreaterThan($held)) {
                // Splitting a difference across piggy banks is #630, so when none holds
                // enough the message says what the saver can do by hand
                $anotherCan = $piggyBank->matchMyBankChoices()
                    ->contains(fn (PiggyBank $choice): bool => ! $amount->isGreaterThan($holds($choice)));

                $figures = [
                    'amount' => $amount->formatToLocale($locale),
                    'total' => CurrencyHelper::money($comparedTotal, $currency)->formatToLocale($locale),
                ];

                $message = $anotherCan
                    ? __('account_check.too_much', $figures + ['name' => $piggyBank->name, 'balance' => $held->formatToLocale($locale)])
                    : __('account_check.too_much_all', $figures);

                return $back->withErrors(['balance' => $message], 'accountCheck')->withInput();
            }
        }

        session()->flash('account_check', [
            'piggy_bank_id' => $piggyBank->id,
            'type' => $difference->isNegative() ? 'manual_withdraw' : 'manual_add',
            'amount' => (string) $amount->getAmount(),
            'compared_total' => $comparedTotal,
            'balance' => (string) $typed->getAmount(),
            'vault_id' => $piggyBank->vault_id,
        ]);

        return redirect(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]));
    }

    /**
     * The rules for a money move's type and amount, shared by the preview and the save.
     *
     * One set, so the dialog never shows an amount the save would refuse.
     *
     * @return array{0: array<string, array<int, mixed>>, 1: array<string, string>}
     */
    private function moneyRules(PiggyBank $piggyBank): array
    {
        $decimalsNote = CurrencyHelper::decimalsNote($piggyBank->currency);

        return [
            [
                'type' => ['required', 'in:manual_add,manual_withdraw'],
                'amount' => ['required', ...CurrencyHelper::amountRules($piggyBank->currency)],
            ],
            $decimalsNote ? ['amount.regex' => $decimalsNote] : [],
        ];
    }

    /**
     * Add Money paying pending savings, oldest first (#847).
     *
     * One transaction: lock the piggy bank, then its pending savings in id order (#846's
     * order), work out the allocation again and refuse when it differs from what the dialog
     * showed, before any saving is marked. Then each covered saving is marked with its planned
     * amount, the money left over goes in as extra or toward the next saving, and the done
     * check runs once.
     *
     * @param  array{amount: string|float, note?: ?string, leftover?: ?string, saving_ids?: ?array<int, int>, next_saving_id?: ?int, account_check_total?: ?string}  $validated
     */
    private function addMoneyToSavings(Request $request, PiggyBank $piggyBank, array $validated, ScheduledSavingMarkService $markService): JsonResponse|RedirectResponse
    {
        try {
            [$piggyBank, $markedCount] = DB::transaction(function () use ($piggyBank, $validated, $markService) {
                $piggyBank = $markService->lockActive($piggyBank);

                if ($this->accountCheckChanged($piggyBank, $validated['account_check_total'] ?? null)) {
                    throw new InvalidArgumentException(__('account_check.changed'));
                }

                $allocation = $markService->allocate($piggyBank, $validated['amount'], lock: true);

                $shownIds = array_map('intval', $validated['saving_ids'] ?? []);
                sort($shownIds);
                $coveredIds = $allocation['covered']->pluck('id')->sort()->values()->all();
                $shownNextId = isset($validated['next_saving_id']) ? (int) $validated['next_saving_id'] : null;

                if ($coveredIds !== $shownIds || $allocation['next']?->id !== $shownNextId) {
                    throw new InvalidArgumentException(__('add_money_savings_changed'));
                }

                foreach ($allocation['covered'] as $saving) {
                    $markService->mark($saving, $saving->amount);
                }
                $markedCount = $allocation['covered']->count();

                $leftoverMinor = $allocation['leftover_minor'];
                if ($leftoverMinor > 0) {
                    $leftover = (string) BigDecimal::ofUnscaledValue($leftoverMinor, 2);

                    if ($allocation['next'] && ($validated['leftover'] ?? 'extra') === 'toward_next') {
                        $markService->mark($allocation['next'], $leftover);
                        $markedCount++;
                    } else {
                        $piggyBank->transactions()->create([
                            'user_id' => $piggyBank->user_id,
                            'type' => 'manual_add',
                            'amount' => $leftover,
                            'note' => $validated['note'] ?? null,
                        ]);
                    }
                }

                $markService->settleStatus($piggyBank);

                return [$piggyBank, $markedCount];
            });
        } catch (InvalidArgumentException $e) {
            if ($request->ajax()) {
                return response()->json([
                    'status' => 'error',
                    'message' => $e->getMessage(),
                    // The page empties the amount, so the stale figure is not saved unguarded (#1024)
                    'account_check_changed' => $e->getMessage() === __('account_check.changed'),
                ], 422);
            }

            return back()->withErrors(['amount' => $e->getMessage()])->withInput();
        }

        if ($piggyBank->status === 'done') {
            $successMessage = __('You have successfully completed your savings goal.');
        } elseif ($markedCount > 0) {
            $form = $markedCount === 1 ? 'one' : 'many';
            $successMessage = __("add_money_marked_{$form}", ['count' => $markedCount]);
        } else {
            $successMessage = __('You successfully added money to your piggy bank');
        }

        if ($request->ajax()) {
            return response()->json([
                'status' => 'success',
                'message' => $successMessage,
                'piggy_bank_status' => $piggyBank->status,
                'translated_status' => __(strtolower($piggyBank->status)),
                'marked_count' => $markedCount,
                'new_total' => MoneyFormatHelper::format($piggyBank->balance, $piggyBank->currency),
            ]);
        }

        return redirect(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]))
            ->with('success', $successMessage);
    }

    /**
     * Add money to a piggy bank or take money out of it.
     *
     * An add on a scheduled piggy bank can carry `plan` (#1105). With `lower`, the pending
     * savings are lowered inside the money move's transaction, right after the ledger row,
     * by ScheduleForecastService::lowerSavings(), which works the surplus out again under the
     * lock and compares nothing with what the dialog showed. When the lowering is no longer
     * possible the money still moves, the plan stays as it was, and the message says so
     * (#1105, Decision 11). A take out can carry `raise`, which runs today's Spread,
     * ScheduleForecastService::spreadShortfall(), the same way. A missing `plan` means keep.
     */
    public function addOrRemoveMoney(Request $request, $piggy_id, ScheduledSavingMarkService $markService, ScheduleForecastService $forecastService)
    {
        $piggyBank = PiggyBank::findOrFail($piggy_id);

        if (! Gate::allows('contribute', $piggyBank)) {
            abort(403);
        }

        $lockedError = $this->moneyLockedError($piggyBank);

        if ($lockedError) {
            if ($request->ajax()) {
                return response()->json([
                    'status' => 'error',
                    'message' => $lockedError,
                ], 422);
            }

            return back()->withErrors(['amount' => $lockedError]);
        }

        [$rules, $messages] = $this->moneyRules($piggyBank);

        // Paying pending savings (#847) is open only to an add on a scheduled piggy bank
        $purposes = ! $piggyBank->isClassic() && $request->input('type') === 'manual_add' ? ['savings', 'extra'] : ['extra'];

        // Changing the plan with the move (#1105) is open only to a scheduled piggy bank
        $planChoices = match (true) {
            $piggyBank->isClassic() => [MoneyPlanChoice::Keep],
            $request->input('type') === 'manual_add' => [MoneyPlanChoice::Keep, MoneyPlanChoice::Lower],
            default => [MoneyPlanChoice::Keep, MoneyPlanChoice::Raise],
        };

        $validated = $request->validate($rules + [
            'note' => ['nullable', 'string', 'max:255'],
            'purpose' => ['nullable', Rule::in($purposes)],
            'leftover' => ['nullable', 'in:extra,toward_next'],
            'saving_ids' => ['nullable', 'array'],
            'saving_ids.*' => ['integer'],
            'next_saving_id' => ['nullable', 'integer'],
            'plan' => ['nullable', Rule::enum(MoneyPlanChoice::class)->only($planChoices)],
            // What Match my bank compared with (#1024), sent only by its hand-off
            'account_check_total' => ['nullable', 'string', 'regex:/^-?\d{1,12}(\.\d{1,2})?$/'],
        ], $messages);

        if (($validated['purpose'] ?? 'extra') === 'savings') {
            return $this->addMoneyToSavings($request, $piggyBank, $validated, $markService);
        }

        // Wrap balance check + transaction insert in a lock to prevent race conditions
        $overdraftError = null;
        $changedError = null;
        $signedAmount = 0;
        $balanceBefore = 0.0;
        $reminderStopped = false;
        $plan = $request->enum('plan', MoneyPlanChoice::class) ?? MoneyPlanChoice::Keep;
        // Null while the plan was kept, then whether the change asked for was made
        $planChanged = null;

        DB::transaction(function () use ($piggyBank, $validated, $plan, $forecastService, &$overdraftError, &$changedError, &$signedAmount, &$balanceBefore, &$reminderStopped, &$planChanged) {
            $piggyBank = PiggyBank::where('id', $piggyBank->id)->lockForUpdate()->first();

            if ($this->accountCheckChanged($piggyBank, $validated['account_check_total'] ?? null)) {
                $changedError = __('account_check.changed');

                return;
            }

            $balanceBefore = $piggyBank->balance;

            if ($validated['type'] === 'manual_withdraw') {
                if ($validated['amount'] > $balanceBefore) {
                    $overdraftError = __('You cannot withdraw more money than what is currently in your piggy bank.');

                    return;
                }
            }

            $signedAmount = $validated['type'] === 'manual_add'
                ? $validated['amount']
                : -$validated['amount'];

            // The person who moved the money, owner or member (#576)
            $piggyBank->transactions()->create([
                'user_id' => auth()->id(),
                'type' => $validated['type'],
                'amount' => $signedAmount,
                'note' => $validated['note'] ?? null,
            ]);

            // A deposit that leaves the balance at or above the target switches the savings
            // reminder off for good (#680), under the same lock as the reminder command. A
            // later withdrawal never turns it back on; only the saver can.
            if ($signedAmount > 0
                && $piggyBank->classic_reminder_enabled
                && $piggyBank->hasTarget()
                && $balanceBefore + $signedAmount >= $piggyBank->current_goal) {
                $piggyBank->update(['classic_reminder_enabled' => false]);
                $reminderStopped = true;
            }

            // The plan change the saver picked with the move (#1105). A refusal undoes nothing:
            // the money has moved and the plan stays as it was.
            if ($plan !== MoneyPlanChoice::Keep) {
                try {
                    $plan === MoneyPlanChoice::Lower
                        ? $forecastService->lowerSavings($piggyBank, SavingsLoweredSource::AddMoney)
                        : $forecastService->spreadShortfall($piggyBank);
                    $planChanged = true;
                } catch (InvalidArgumentException) {
                    $planChanged = false;
                }
            }
        });

        if ($overdraftError || $changedError) {
            if ($request->ajax()) {
                return response()->json([
                    'status' => 'error',
                    'message' => $overdraftError ?? $changedError,
                    // The page empties the amount, so the stale figure is not saved unguarded (#1024)
                    'account_check_changed' => $changedError !== null,
                ], 422);
            }

            return back()->withErrors([
                'amount' => $overdraftError ?? $changedError,
            ])->withInput();
        }

        $piggyBank->refresh();

        $newStatus = $piggyBank->status;

        // A deposit that carries a classic piggy bank from below its target to at or above it.
        // A milestone for the celebration only (#594): the status never changes on the way.
        $goalReached = $piggyBank->hasTarget()
            && $signedAmount > 0
            && $balanceBefore < $piggyBank->current_goal
            && $piggyBank->balance >= $piggyBank->current_goal;

        if ($piggyBank->isClassic()) {
            // Classic PBs never auto-change status, with or without a target
            if ($goalReached) {
                $successMessage = $piggyBank->balance > $piggyBank->current_goal
                    ? __('You saved more than your goal!')
                    : __('You reached your goal!');
            } else {
                $successMessage = $signedAmount > 0
                    ? __('You successfully added money to your piggy bank')
                    : __('You successfully took out some money from your piggy bank');
            }

            if ($reminderStopped) {
                $successMessage .= ' '.__('classic_reminder_stopped_at_target');
            }
        } else {
            $markService->settleStatus($piggyBank);
            $newStatus = $piggyBank->status;

            $successMessage = $newStatus === 'done'
                ? __('You have successfully completed your savings goal.')
                : ($signedAmount > 0
                    ? __('You successfully added money to your piggy bank')
                    : __('You successfully took out some money from your piggy bank'));

            if ($planChanged !== null && $newStatus !== 'done') {
                // The money message carries no full stop in any language, so the join supplies it
                $successMessage .= '. '.match (true) {
                    ! $planChanged => __('plan_not_changed'),
                    $plan === MoneyPlanChoice::Lower => __('forecast_lower_done'),
                    default => __('forecast_spread_done'),
                };
            }
        }

        if ($request->ajax()) {
            return response()->json([
                'status' => 'success',
                'message' => $successMessage,
                'piggy_bank_status' => $newStatus,
                'translated_status' => __(strtolower($newStatus)),
                'goal_reached' => $goalReached,
                'recent_deposits' => $piggyBank->isClassic() ? $piggyBank->quickAddChips() : [],

                'new_total' => MoneyFormatHelper::format($piggyBank->balance, $piggyBank->currency),
                'new_remaining' => $piggyBank->hasTarget() && ! $piggyBank->hasReachedTarget()
                    ? MoneyFormatHelper::format($piggyBank->remaining_amount, $piggyBank->currency)
                    : null,
                'target_message' => $piggyBank->targetReachedMessage(),
                'progress_percent' => $piggyBank->hasTarget() ? $piggyBank->progressPercent() : null,
                'progress_text' => $piggyBank->hasTarget()
                    ? __('progress_percent_saved', ['percent' => $piggyBank->progressPercent()])
                    : null,
                'reminder_stopped' => $reminderStopped,
                'reminder_summary' => $piggyBank->isClassic() ? $piggyBank->classicReminderSummary() : null,
            ]);
        }

        return redirect(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]))
            ->with('success', $successMessage);
    }

    /**
     * Empty a classic piggy bank (#594): take out the whole balance and mark it done.
     *
     * The smash moment a real piggy bank has, and the way a classic piggy bank completes,
     * with or without a target. One manual_withdraw of the full balance, so every reader of
     * the ledger sees an ordinary withdrawal. The summary is worked out before the withdrawal
     * is written and returned once; nothing about it is stored.
     */
    public function emptyPiggyBank($piggy_id, PiggyBankEventService $events): JsonResponse
    {
        $piggyBank = PiggyBank::findOrFail($piggy_id);

        if (! Gate::allows('contribute', $piggyBank)) {
            abort(403);
        }

        if (! $piggyBank->isClassic()) {
            return response()->json(['status' => 'error', 'message' => __('classic_empty_only_classic')], 422);
        }

        $error = null;
        $summary = [];

        DB::transaction(function () use ($piggyBank, $events, &$error, &$summary) {
            $piggyBank = PiggyBank::where('id', $piggyBank->id)->lockForUpdate()->first();

            if ($piggyBank->status !== 'active') {
                $error = __('classic_money_locked_status');

                return;
            }

            $balance = $piggyBank->balance;

            if ($balance <= 0) {
                $error = __('classic_empty_nothing');

                return;
            }

            $summary = [
                'taken_out' => $balance,
                'deposits' => $piggyBank->transactions()->where('type', 'manual_add')->count(),
                'first_saved_at' => $piggyBank->transactions()->min('created_at'),
            ];

            // The person who emptied it, owner or member (#576)
            $piggyBank->transactions()->create([
                'user_id' => auth()->id(),
                'type' => 'manual_withdraw',
                'amount' => -$balance,
                'note' => null,
            ]);

            // Emptying ends the savings reminder too (#680)
            $piggyBank->update([
                'status' => 'done',
                'actual_completed_at' => now(),
                'classic_reminder_enabled' => false,
            ]);

            $events->record($piggyBank, PiggyBankEventType::Emptied, ['status' => 'active'], ['status' => 'done'], [
                'withdrawn' => $balance,
                'goal' => $piggyBank->current_goal,
            ]);
        });

        if ($error) {
            return response()->json(['status' => 'error', 'message' => $error], 422);
        }

        return response()->json([
            'status' => 'success',
            'summary' => [
                'taken_out' => MoneyFormatHelper::format($summary['taken_out'], $piggyBank->currency),
                'deposits' => $summary['deposits'],
                'saving_since' => Carbon::parse($summary['first_saved_at'])
                    ->timezone(auth()->user()->timezone ?: 'UTC')
                    ->translatedFormat('d F Y'),
            ],
        ]);
    }

    /**
     * Return just the financial summary partial for AJAX reloads.
     */
    public function getFinancialSummary($piggy_id)
    {
        $piggyBank = PiggyBank::findOrFail($piggy_id);

        if (! Gate::allows('view', $piggyBank)) {
            abort(403);
        }

        $view = $piggyBank->isClassic()
            ? 'partials.classic-piggy-bank-financial-summary'
            : 'partials.piggy-bank-financial-summary';

        $manualTransactions = $piggyBank->isClassic()
            ? $piggyBank->transactions()
                ->whereIn('type', ['manual_add', 'manual_withdraw'])
                ->with('user')
                ->orderByDesc('created_at')
                ->limit(20)
                ->get()
            : collect();

        return view($view, compact('piggyBank', 'manualTransactions'))->render();
    }

    public function getSchedulePartial(Request $request, $piggy_id)
    {
        $piggyBank = PiggyBank::findOrFail($piggy_id);

        if ($request->ajax()) {
            return response()->view('partials.schedule', [
                'piggyBank' => $piggyBank,
            ]);
        }

        // Optional: fallback to redirect/show page if not AJAX
        return redirect()->route('localized.piggy-banks.show', ['piggy_id' => $piggy_id]);
    }

    /**
     * What "Change Your Plan" would do, without writing anything (#573).
     *
     * Answers with every line the preview and the confirmation show, already formatted and
     * translated, so the page does no money or date arithmetic. A request with no value
     * answers with the helper line alone: the form asks for it each time it opens, because
     * the page changes in place when a saving is ticked or money moves. The full list of
     * the new savings travels only when the request asks for it, because it grows with the
     * plan and the preview is asked for on every pause in typing.
     */
    public function replanPreview(ReplanRequest $request, $piggy_id, ScheduleRecalculationService $service, ScheduledSavingMarkService $markService, ReplanPresenter $presenter): JsonResponse
    {
        $piggyBank = PiggyBank::findOrFail($piggy_id);

        if (! Gate::allows('update', $piggyBank)) {
            abort(403);
        }

        $mode = $request->mode();

        if ($refusal = $this->goalChangeRefusal($request, $mode)) {
            return $refusal;
        }

        try {
            if ($request->value() === null) {
                $markService->ensureActive($piggyBank);

                return response()->json(['helper' => $presenter->helper($piggyBank, $mode)]);
            }

            $plan = $service->plan($piggyBank, $mode, $request->value());
            $preview = $presenter->preview($piggyBank, $plan);

            return response()->json($request->wantsList() ? $preview + $presenter->schedule($plan) : $preview);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    /**
     * Store the plan the saver confirmed in "Change Your Plan" (#573).
     *
     * A plan that changed since its preview writes nothing and answers 409 with the fresh
     * preview and a notice. A stored plan flashes its message to the session and answers
     * with the page's URL, which the form then loads. An unexpected failure of the write is
     * logged and answers 500 with a sentence of its own (#1139).
     */
    public function replan(ReplanRequest $request, $piggy_id, ScheduleRecalculationService $service, ReplanPresenter $presenter): JsonResponse
    {
        $piggyBank = PiggyBank::findOrFail($piggy_id);

        if (! Gate::allows('update', $piggyBank)) {
            abort(403);
        }

        $mode = $request->mode();

        if ($refusal = $this->goalChangeRefusal($request, $mode)) {
            return $refusal;
        }

        try {
            $plan = $service->apply($piggyBank, $mode, $request->value(), $request->validated('fingerprint'));
        } catch (StalePlanException $e) {
            return response()->json(
                $presenter->preview($piggyBank->fresh(), $e->plan) + ['notice' => __('replan.stale')],
                409
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            // apply() runs in one transaction, so nothing of the plan was written
            \Log::error('Re-plan failed', [
                'piggy_bank_id' => $piggyBank->id,
                'mode' => $mode->value,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['error' => __('replan.failed')], 500);
        }

        session()->flash('replan_result', $presenter->result($piggyBank->fresh(), $plan));

        return response()->json([
            'redirect' => localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]),
        ]);
    }

    /**
     * Changing the goal is Premium, and changing the amount per saving is free (#573,
     * Decision 17). Null when the request may go on.
     */
    private function goalChangeRefusal(Request $request, ReplanMode $mode): ?JsonResponse
    {
        if ($mode !== ReplanMode::Goal || $request->user()->canUse(Feature::GoalChange)) {
            return null;
        }

        return response()->json(['error' => Feature::GoalChange->note()], 403);
    }

    /**
     * Change the day saving reminders fall on: the day of month on a monthly schedule,
     * the weekday on a weekly one
     */
    public function updateReminderDay(UpdateReminderDayRequest $request, $piggy_id)
    {
        $piggyBank = PiggyBank::findOrFail($piggy_id);

        if (! Gate::allows('update', $piggyBank)) {
            abort(403);
        }

        $validated = $request->validated();
        $field = isset($validated['reminder_weekday']) ? 'reminder_weekday' : 'reminder_day_of_month';
        $day = (int) $validated[$field];

        try {
            $service = app(ReminderDayService::class);

            if ($field === 'reminder_weekday') {
                $service->updateReminderWeekday($piggyBank, $day);
            } else {
                $service->updateReminderDay($piggyBank, $day);
            }

            return redirect(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]))
                ->with('success', __('Your reminder day has been updated. Check your saving schedule for the updated dates.'));

        } catch (InvalidArgumentException $e) {
            // Service validation errors (user-friendly)
            return redirect()
                ->back()
                ->withInput()
                ->withErrors([$field => $e->getMessage()])
                ->with('error', $e->getMessage());

        } catch (\Exception $e) {
            // Unexpected errors
            \Log::error('Reminder day update failed', [
                'piggy_bank_id' => $piggyBank->id,
                $field => $day,
                'error' => $e->getMessage(),
            ]);

            $reminderDayError = __('An error occurred while updating your reminder day. Please try again.');

            return redirect()
                ->back()
                ->withInput()
                ->withErrors([$field => $reminderDayError])
                ->with('error', $reminderDayError);
        }
    }
}
