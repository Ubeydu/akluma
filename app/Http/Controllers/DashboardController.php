<?php

namespace App\Http\Controllers;

use App\Models\PiggyBank;
use App\Services\DashboardStatsService;

class DashboardController extends Controller
{
    public function index()
    {
        $user = auth()->user();

        // A user who owns nothing gets a designed first-run state rather than the populated
        // layout with every section switched off. Returning here also skips eight queries
        // whose answers are all known to be empty.
        // Owning or belonging to a shared piggy bank is enough for the populated page (#576)
        if (! PiggyBank::ownedOrJoinedBy($user)->exists()) {
            return view('dashboard', ['hasNoPiggyBanks' => true]);
        }

        $dashboardService = new DashboardStatsService;

        // Goal, saved and left all come from one call over one population, so the card
        // cannot show three figures that fail to add up.
        $savingGoals = $dashboardService->savingGoalsByCurrency($user);

        // Needs your attention. Each card renders only when it has rows, and the section
        // disappears when all four are empty.
        $pastDue = $dashboardService->pastDueSavings($user);
        $notStarted = $dashboardService->notStartedPiggyBanks($user);
        $waitingToBegin = $dashboardService->waitingToBeginPiggyBanks($user);
        $goneQuiet = $dashboardService->goneQuietPiggyBanks($user);

        $moneyByCurrency = $dashboardService->moneyByCurrency($user);
        $upcomingSavings = $dashboardService->upcomingSavings($user);

        $hasAttentionItems = $pastDue['rows']->isNotEmpty()
            || $notStarted['rows']->isNotEmpty()
            || $waitingToBegin['rows']->isNotEmpty()
            || $goneQuiet['rows']->isNotEmpty();

        return view('dashboard', compact(
            'savingGoals',
            'pastDue',
            'notStarted',
            'waitingToBegin',
            'goneQuiet',
            'hasAttentionItems',
            'moneyByCurrency',
            'upcomingSavings',
        ) + ['hasNoPiggyBanks' => false, 'showSharedNote' => $user->hasSharedPiggyBanks()]);
    }
}
