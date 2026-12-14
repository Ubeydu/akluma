<?php

namespace App\Http\Controllers;

use App\Enums\PiggyBankEventType;
use App\Enums\SavingsLoweredSource;
use App\Enums\SkipChoice;
use App\Helpers\CurrencyHelper;
use App\Helpers\MoneyFormatHelper;
use App\Helpers\TimezoneHelper;
use App\Http\Requests\MarkSeveralSavingsRequest;
use App\Http\Requests\SkipSavingRequest;
use App\Http\Requests\SkipSeveralSavingsRequest;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Services\PiggyBankEventService;
use App\Services\ScheduleContinuationService;
use App\Services\ScheduledSavingMarkService;
use App\Services\ScheduledSavingSkipService;
use App\Services\ScheduleForecastService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class ScheduledSavingController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $periodicSavings = ScheduledSaving::all();

        return response()->json($periodicSavings);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validatedData = $request->validate([
            'piggy_bank_id' => 'required|exists:piggy_banks,id',
            'payment_due_date' => 'required|date',
            'amount' => 'required|numeric|min:0',
            'status' => 'required|in:paid,unpaid,snoozed',
        ]);

        $periodicSaving = ScheduledSaving::create($validatedData);

        return response()->json($periodicSaving, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(ScheduledSaving $periodicSaving)
    {
        return response()->json($periodicSaving);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, ScheduledSaving $periodicSaving, ScheduledSavingMarkService $markService)
    {
        //        Log::info('ScheduledSaving update method called.', [
        //            'saving_id' => $periodicSaving->id,
        //            'request_data' => $request->all()
        //        ]);

        // Derive the piggy bank from the bound saving, never from the request body
        $piggyBank = $periodicSaving->piggyBank;

        if (! Gate::allows('update', $piggyBank)) {
            abort(403);
        }

        // The body still carries piggy_bank_id for the frontend's benefit, and it is no
        // longer trusted for anything. A mismatch therefore means a bug or a tampered
        // request, so refuse it rather than silently ignoring the value.
        if ((int) $request->input('piggy_bank_id') !== $periodicSaving->piggy_bank_id) {
            abort(403);
        }

        // Currency-aware amount validation
        $hasDecimals = CurrencyHelper::hasDecimalPlaces($piggyBank->currency);
        $amountRules = $hasDecimals
            ? 'required|numeric|min:0.01'
            : 'required|integer|min:1';

        $validatedData = $request->validate([
            'piggy_bank_id' => 'required|exists:piggy_banks,id',
            'status' => ['required', Rule::in(['saved', 'pending'])],
            'amount' => $amountRules,
        ]);

        try {
            // The service refuses a piggy bank that is not active (#469) and a saving that was
            // skipped or replaced, all under locks (#637)
            DB::transaction(function () use ($periodicSaving, $validatedData, $piggyBank, $markService) {
                $piggyBank = $markService->lockActive($piggyBank);

                if ($validatedData['status'] === 'saved') {
                    $markService->mark($periodicSaving, $validatedData['amount']);
                } else {
                    $markService->unmark($periodicSaving, $validatedData['amount']);
                }

                $markService->settleStatus($piggyBank);
            });

            $updatedPiggyBank = $piggyBank->fresh();

            $messageKey = $validatedData['status'] === 'saved'
                ? 'saving_marked_as_saved'
                : 'saving_marked_as_unsaved';

            return response()->json([
                'status' => $validatedData['status'],
                'translated_status' => __(strtolower($validatedData['status'])),
                'new_balance' => $updatedPiggyBank->balance,
                'remaining_amount' => $updatedPiggyBank->remaining_amount,
                'piggy_bank_status' => $updatedPiggyBank->status,
                'message' => __($messageKey),
            ], 200);

        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (\Exception $e) {
            Log::error('Error updating scheduled saving:', ['error' => $e->getMessage()]);

            return response()->json(['error' => 'Internal Server Error'], 500);
        }
    }

    /**
     * Skip a due saving: spread its amount over the savings not yet due (#572) or lower the goal (#1034).
     *
     * The piggy bank is derived from the bound saving, never from the request body. The
     * service decides whether the choice is allowed and answers a refusal with a 422.
     * increases maps each saving that grew to its formatted increase, for the page's
     * temporary "+€X" lines; it is empty for Lower my goal. Since #1048 the page skips
     * through skipSeveral(); this serves tabs opened before that shipped.
     */
    public function skip(SkipSavingRequest $request, ScheduledSaving $periodicSaving, ScheduledSavingSkipService $skipService): JsonResponse
    {
        $piggyBank = $periodicSaving->piggyBank;

        if (! Gate::allows('update', $piggyBank)) {
            abort(403);
        }

        try {
            $result = $skipService->skipSeveral($piggyBank, [$periodicSaving->id], $request->choice());
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        $piggyBank = $piggyBank->fresh();

        return response()->json([
            'status' => ScheduledSaving::STATUS_SKIPPED,
            'piggy_bank_status' => $piggyBank->status,
            'message' => $request->choice() === SkipChoice::LowerGoal
                ? __('saving_skipped_goal_lowered', ['goal' => MoneyFormatHelper::format($piggyBank->current_goal, $piggyBank->currency)])
                : __('saving_skipped'),
            'increases' => (object) $this->formattedIncreases($piggyBank, $result['shares']),
        ]);
    }

    /**
     * The Skip dialog for the picked savings, or for every due saving when asked (#1048).
     *
     * The page shows only what this returns, so it does no money arithmetic. anchor_id is
     * the saving whose Skip pill opened the dialog; it must be among the picked ones.
     */
    public function skipPreview(SkipSeveralSavingsRequest $request, $piggy_id, ScheduledSavingSkipService $skipService): JsonResponse
    {
        $piggyBank = PiggyBank::findOrFail($piggy_id);

        if (! Gate::allows('update', $piggyBank)) {
            abort(403);
        }

        $today = $skipService->today($piggyBank);
        $notYetDue = $skipService->notYetDue($piggyBank, $today);
        $skippableDue = $skipService->skippableDue($piggyBank, $today);
        $anchorId = (int) $request->validated('anchor_id');

        try {
            $picked = $skipService->pickedForSkip(
                $piggyBank,
                $request->boolean('all_due') ? $skippableDue->pluck('id')->all() : ($request->validated('saving_ids') ?? []),
                $anchorId,
                $today,
                $notYetDue->count(),
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        $finalSaving = $piggyBank->finalSaving();

        return response()->json($skipService->dialogFor(
            $piggyBank,
            $picked,
            $picked->firstWhere('id', $anchorId),
            $notYetDue,
            $skippableDue,
            $today,
            $skipService->toMinor((string) $piggyBank->current_goal),
            $skipService->toMinor((string) $piggyBank->balance),
            $finalSaving && $finalSaving->saving_date->toDateString() > $today
                ? $finalSaving->saving_date->translatedFormat('j F Y')
                : null,
            $request->boolean('with_list'),
        ));
    }

    /**
     * Skip the picked savings together, all or nothing, with one spread or one goal change (#1048).
     *
     * Answers as skip() does. The new page sends one saving through here too; skip() and its
     * PATCH route stay for tabs opened before this shipped.
     */
    public function skipSeveral(SkipSeveralSavingsRequest $request, $piggy_id, ScheduledSavingSkipService $skipService): JsonResponse
    {
        $piggyBank = PiggyBank::findOrFail($piggy_id);

        if (! Gate::allows('update', $piggyBank)) {
            abort(403);
        }

        $choice = $request->enum('choice', SkipChoice::class);

        try {
            $result = $skipService->skipSeveral($piggyBank, $request->validated('saving_ids'), $choice);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        $piggyBank = $piggyBank->fresh();
        $count = $result['skipped']->count();
        $goal = MoneyFormatHelper::format($piggyBank->current_goal, $piggyBank->currency);

        if ($choice === SkipChoice::LowerGoal) {
            $message = $count === 1
                ? __('saving_skipped_goal_lowered', ['goal' => $goal])
                : __('savings_skipped_goal_lowered_many', ['count' => $count, 'goal' => $goal]);
        } else {
            $message = $count === 1 ? __('saving_skipped') : __('savings_skipped_many', ['count' => $count]);
        }

        return response()->json([
            'status' => ScheduledSaving::STATUS_SKIPPED,
            'piggy_bank_status' => $piggyBank->status,
            'message' => $message,
            'increases' => (object) $this->formattedIncreases($piggyBank, $result['shares']),
        ]);
    }

    /**
     * Spread the forecast's shortfall over the savings not yet due (#655).
     *
     * The amount is worked out on the server, never taken from the request.
     */
    public function spreadShortfall($piggy_id, ScheduleForecastService $forecastService): JsonResponse
    {
        $piggyBank = PiggyBank::findOrFail($piggy_id);

        if (! Gate::allows('update', $piggyBank)) {
            abort(403);
        }

        try {
            $result = $forecastService->spreadShortfall($piggyBank);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => __('forecast_spread_done'),
            'increases' => (object) $this->formattedIncreases($piggyBank, $result['shares']),
        ]);
    }

    /**
     * Lower the pending savings so the plan ends at the goal (#1105).
     *
     * The surplus is worked out on the server, never taken from the request, so a second
     * submit finds nothing to lower and is refused.
     */
    public function lowerSavings($piggy_id, ScheduleForecastService $forecastService): JsonResponse
    {
        $piggyBank = PiggyBank::findOrFail($piggy_id);

        if (! Gate::allows('update', $piggyBank)) {
            abort(403);
        }

        try {
            $forecastService->lowerSavings($piggyBank, SavingsLoweredSource::Strip);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json(['message' => __('forecast_lower_done')]);
    }

    /**
     * Each saving's increase from a spread, formatted in the piggy bank's currency.
     *
     * A saving whose share is zero did not grow and is left out (#1034).
     *
     * @param  array<int, int>  $shares  Increases in hundredths, keyed by saving id
     * @return array<int, string>
     */
    private function formattedIncreases(PiggyBank $piggyBank, array $shares): array
    {
        return collect($shares)
            ->filter()
            ->map(fn (int $share) => MoneyFormatHelper::format($share / 100, $piggyBank->currency))
            ->all();
    }

    /**
     * The count, total and dialog rows for the picked savings, plus every saving due by today when asked (#846).
     *
     * The page shows only what this returns, so it does no money arithmetic.
     */
    public function markSeveralPreview(MarkSeveralSavingsRequest $request, $piggy_id, ScheduledSavingMarkService $markService): JsonResponse
    {
        $piggyBank = PiggyBank::findOrFail($piggy_id);

        if (! Gate::allows('update', $piggyBank)) {
            abort(403);
        }

        try {
            $markService->ensureActive($piggyBank);

            // "Select all up to today" adds the due savings to what the saver already picked
            $ids = $request->validated('saving_ids') ?? [];
            if ($request->boolean('up_to_today')) {
                $ids = array_merge($ids, $markService->dueIds($piggyBank));
            }

            $savings = $ids === [] ? collect() : $markService->pickedSavings($piggyBank, $ids);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json($markService->preview($piggyBank, $savings));
    }

    /**
     * Mark the picked savings as saved with their planned amounts, all or nothing (#846).
     */
    public function markSeveral(MarkSeveralSavingsRequest $request, $piggy_id, ScheduledSavingMarkService $markService): JsonResponse
    {
        $piggyBank = PiggyBank::findOrFail($piggy_id);

        if (! Gate::allows('update', $piggyBank)) {
            abort(403);
        }

        try {
            $savings = $markService->markSeveral($piggyBank, $request->validated('saving_ids') ?? []);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        $updatedPiggyBank = $piggyBank->fresh();

        return response()->json([
            'new_balance' => $updatedPiggyBank->balance,
            'remaining_amount' => $updatedPiggyBank->remaining_amount,
            'piggy_bank_status' => $updatedPiggyBank->status,
            'message' => __($savings->count() === 1 ? 'mark_several_done_one' : 'mark_several_done_many', ['count' => $savings->count()]),
        ]);
    }

    /**
     * Pause a piggy bank (stopping scheduled savings temporarily)
     */
    public function pausePiggyBank($piggy_id, PiggyBankEventService $events)
    {
        $piggyBank = PiggyBank::findOrFail($piggy_id);

        if (! Gate::allows('update', $piggyBank)) {
            abort(403);
        }

        if ($piggyBank->isClassic()) {
            return response()->json(['error' => 'Classic piggy banks cannot be paused.'], 400);
        }

        // Ensure we do not pause a completed or cancelled piggy bank
        if (in_array($piggyBank->status, ['done', 'cancelled'])) {
            return response()->json(['error' => 'Cannot pause a completed or cancelled piggy bank.'], 400);
        }

        DB::transaction(function () use ($piggyBank, $events) {
            $oldStatus = $piggyBank->status;
            $piggyBank->update(['status' => 'paused']);
            $events->record($piggyBank, PiggyBankEventType::Paused, ['status' => $oldStatus], ['status' => 'paused']);
        });

        return response()->json(['message' => __('piggy_bank_paused_info'), 'status' => 'paused']);
    }

    /**
     * Resume a piggy bank and, when its first pending saving fell due during the pause, move
     * the pending savings to the saver's day after the saver's today, skipping the periods
     * already paid or skipped (#635)
     */
    public function resumePiggyBank($piggy_id, ScheduleContinuationService $continuationService, PiggyBankEventService $events)
    {
        // \Log::info("Resume called with test date: " . session('test_date'));

        $piggyBank = PiggyBank::findOrFail($piggy_id);

        if (! Gate::allows('update', $piggyBank)) {
            abort(403);
        }

        $scheduleUpdated = false;

        // \Log::info("Found piggy bank with status: " . $piggyBank->status);

        if ($piggyBank->status !== 'paused') {
            return response()->json(['error' => 'Piggy bank is not paused.'], 400);
        }

        DB::transaction(function () use ($piggyBank, $continuationService, $events, &$scheduleUpdated) {
            // Update status back to active
            $piggyBank->update(['status' => 'active']);

            // Get all active (non-archived) pending savings sorted by saving_number
            $pendingSavings = ScheduledSaving::where('piggy_bank_id', $piggyBank->id)
                ->where('status', 'pending')
                ->active()
                ->orderBy('saving_number', 'asc')
                ->get();

            // The schedule moves only when there are pending savings and the first is due by the saver's own today
            $today = TimezoneHelper::localNow($piggyBank->user?->timezone)->toDateString();

            if ($pendingSavings->isNotEmpty() && $pendingSavings->first()->saving_date->toDateString() <= $today) {
                $dates = $continuationService->dates($piggyBank, $pendingSavings->count());

                foreach ($pendingSavings->values() as $index => $saving) {
                    // Update date and reset notification tracking so reminders are sent for the new date
                    $saving->saving_date = $dates[$index];
                    $saving->notification_statuses = null;
                    $saving->notification_attempts = null;
                    // Only a plan's first day keeps today, without a reminder (#962); a moved saving gets one
                    $saving->skip_reminder = $dates[$index]->toDateString() === $today;
                    $saving->save();
                }

                $scheduleUpdated = true;
            }

            $events->record(
                $piggyBank,
                PiggyBankEventType::Resumed,
                ['status' => 'paused'],
                ['status' => 'active'],
                ['schedule_moved' => $scheduleUpdated, 'moved_count' => $scheduleUpdated ? $pendingSavings->count() : 0],
            );
        });

        // \Log::info("All savings processed");
        return response()->json(['message' => __('piggy_bank_resumed_schedule_not_updated_info'),
            'status' => 'active',
            'scheduleUpdated' => $scheduleUpdated,
        ]);

    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(ScheduledSaving $periodicSaving)
    {
        $periodicSaving->delete();

        return response()->json(null, 204);
    }

    public function getSchedulePartial(Request $request, $piggy_id)
    {
        //        \Log::info('Schedule partial request', [
        //            'piggy_id' => $piggy_id,
        //            'is_ajax' => $request->ajax(),
        //            'is_xhr' => $request->header('X-Requested-With') === 'XMLHttpRequest',
        //            'auth_check' => auth()->check(),
        //            'auth_id' => auth()->id(),
        //            'session_id' => session()->getId(),
        //        ]);

        // Existing code to fetch and return the partial view
        $piggyBank = PiggyBank::findOrFail($piggy_id);

        if (! Gate::allows('view', $piggyBank)) {
            abort(403);
        }

        // Paginate the scheduled savings with correct path
        // Filter out archived items, then sort: pending items first (actionable), then saved items (history), chronologically within each group
        $scheduledSavings = $piggyBank->scheduledSavings()
            ->active()
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->orderBy('saving_date', 'asc')
            ->paginate(50)
            ->setPath(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]));

        return view('partials.schedule', compact('piggyBank', 'scheduledSavings'));
    }
}
