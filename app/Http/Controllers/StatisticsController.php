<?php

namespace App\Http\Controllers;

use App\Enums\Feature;
use App\Enums\StatisticsPeriod;
use App\Enums\StatisticsSeries;
use App\Http\Requests\StatisticsRequest;
use App\Http\Requests\UpdateStatisticsPreferencesRequest;
use App\Http\Requests\UpdateStatisticsSeriesRequest;
use App\Models\PiggyBank;
use App\Services\SavingLoadService;
use App\Services\StatisticsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\View\View;

class StatisticsController extends Controller
{
    /**
     * The Statistics page (#657): money put in and taken out per period, one chart per
     * currency, and above them what active plans ask (#722). Guests see example data. This,
     * updatePreferences() and updateSeries() are the feature's only entry points, and each
     * checks User::canUse() (#951). Guests always see the example, which is the indexed page.
     */
    public function __invoke(StatisticsRequest $request, StatisticsService $statistics, SavingLoadService $savingLoad): View|Response
    {
        $user = $request->user();

        if (! $user) {
            $period = StatisticsPeriod::from($request->validated('period', StatisticsPeriod::Month->value));
            $example = $statistics->example($period);

            return view('statistics', [
                'isGuest' => true,
                'hasNoPiggyBanks' => false,
                'period' => $period,
                'year' => $example['year'],
                'charts' => $example['charts'],
                'savingLoad' => $savingLoad->example(),
                // Guests start without the closed-goals figure, which crowds a first look.
                'hiddenSeries' => [StatisticsSeries::Closed->value],
            ]);
        }

        $savingLoadLocked = ! $user->canUse(Feature::SavingLoad);
        $savingLoadFigures = $savingLoadLocked ? collect() : $savingLoad->forUser($user);

        // Without access the page answers 403 with the badge, what a user can still use, and the
        // reason over the guest example, blurred. The user's own figures are never built (#951).
        if (! $user->canUse(Feature::Statistics)) {
            $example = $statistics->example(StatisticsPeriod::Month);

            return response()->view('statistics', [
                'isGuest' => false,
                'statisticsLocked' => true,
                'hasNoPiggyBanks' => false,
                'period' => StatisticsPeriod::Month,
                'year' => $example['year'],
                'charts' => $example['charts'],
                'savingLoad' => $savingLoadFigures,
                'savingLoadLocked' => $savingLoadLocked,
                'savingLoadPreview' => $savingLoadLocked ? $savingLoad->example() : collect(),
                'hiddenSeries' => [StatisticsSeries::Closed->value],
            ], 403);
        }

        // Owned, joined, or holding money the user moved (#576)
        $piggyBanks = PiggyBank::ownedJoinedOrMovedBy($user)
            ->whereIn('status', StatisticsService::COUNTED_STATUSES)
            ->orderBy('name')
            ->get(['id', 'name', 'currency', 'status']);

        if ($piggyBanks->isEmpty()) {
            return view('statistics', ['isGuest' => false, 'hasNoPiggyBanks' => true]);
        }

        // The account stores the unticked piggy banks, so one created later is included.
        // Until a filter is saved, only active piggy banks are chosen (#939).
        // Unticking every one of them means "all", never a blank page.
        $hidden = $user->statistics_hidden_piggy_banks ?? $piggyBanks->where('status', '!=', 'active')->modelKeys();
        $selectedIds = array_values(array_diff($piggyBanks->modelKeys(), $hidden));
        $filtered = $selectedIds !== [] && count($selectedIds) < $piggyBanks->count();

        $period = $user->statistics_period;
        $result = $statistics->build($user, $period, $request->validated('year'), $filtered ? $selectedIds : null);

        return view('statistics', [
            'isGuest' => false,
            'hasNoPiggyBanks' => false,
            'period' => $period,
            'year' => $result['year'],
            'years' => $result['years'],
            'charts' => $result['charts'],
            // Always every active plan: the period, year, filter and chips do not apply to it.
            'savingLoad' => $savingLoadFigures,
            'piggyBankGroups' => [
                'active' => $piggyBanks->whereIn('status', ['active', 'paused'])->values(),
                'done' => $piggyBanks->where('status', 'done')->values(),
                'cancelled' => $piggyBanks->where('status', 'cancelled')->values(),
            ],
            'selectedIds' => $filtered ? $selectedIds : $piggyBanks->modelKeys(),
            'piggyBankCount' => $piggyBanks->count(),
            'showSharedNote' => $user->hasSharedPiggyBanks(),
            // Until the user taps a chip, closed goals start switched off, as for guests.
            'hiddenSeries' => $user->statistics_hidden_series ?? [StatisticsSeries::Closed->value],
        ]);
    }

    /**
     * Saves which figures the chips show, sent in the background as the user taps them; the
     * page has already updated by then, so this only answers 204.
     */
    public function updateSeries(UpdateStatisticsSeriesRequest $request): Response
    {
        if (! $request->user()->canUse(Feature::Statistics)) {
            abort(403);
        }

        $visible = $request->validated('visible');

        $request->user()->update([
            'statistics_hidden_series' => array_values(array_diff(
                array_column(StatisticsSeries::cases(), 'value'),
                $visible,
            )),
        ]);

        return response()->noContent();
    }

    /**
     * Saves week, month or year and the piggy bank filter on the account, so they survive
     * leaving the page, logging out and changing device. The year stays in the address.
     */
    public function updatePreferences(UpdateStatisticsPreferencesRequest $request): RedirectResponse
    {
        $user = $request->user();

        if (! $user->canUse(Feature::Statistics)) {
            abort(403);
        }

        $ticked = array_map('intval', $request->validated('piggy_banks', []));
        $period = StatisticsPeriod::from($request->validated('period'));

        $user->update([
            'statistics_period' => $period,
            'statistics_hidden_piggy_banks' => $ticked === []
                ? []
                : array_values(array_diff(PiggyBank::ownedJoinedOrMovedBy($user)->pluck('id')->all(), $ticked)),
        ]);

        $year = $request->validated('year');

        return redirect(localizedRoute(
            'localized.statistics',
            $period === StatisticsPeriod::Month && $year !== null ? ['year' => $year] : [],
        ));
    }
}
