<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Cohort;
use App\Models\User;
use App\Services\AdminMetricsService;
use App\Services\PremiumGrantService;
use App\Services\SharedPiggyBankService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class UserController extends Controller
{
    public function index(Request $request, AdminMetricsService $metrics): View
    {
        $cohorts = Cohort::query()->orderBy('name')->get(['id', 'name']);

        $excluded = in_array($request->excluded, ['show', 'only'], true) ? $request->excluded : 'hide';
        $step = $metrics->stepFilter($request->step, [
            'week' => $this->parseDate($request->week, 'Y-m-d', fn (Carbon $date) => $date->isMonday()),
            'month' => $this->parseDate($request->month, 'Y-m', fn (Carbon $date) => true)?->startOfMonth(),
            'as_of' => $request->as_of === 'previous' ? 'previous' : 'current',
            'period' => in_array($request->period, ['previous', 'all'], true) ? $request->period : 'current',
        ]);

        $users = $metrics->userListQuery([
            'search' => $request->search,
            'cohort' => $cohorts->firstWhere('id', (int) $request->cohort),
            'inactive' => in_array($request->inactive, ['3', '7', '14'], true) ? (int) $request->inactive : null,
            'active_pb' => in_array($request->active_pb, ['yes', 'no'], true) ? $request->active_pb : null,
            'moved_money' => in_array($request->moved_money, ['yes', 'no'], true) ? $request->moved_money : null,
            'excluded' => $excluded,
            'step' => $step,
            'sort' => in_array($request->sort, ['last_seen', 'active_days'], true) ? $request->sort : null,
            'direction' => $request->dir === 'asc' ? 'asc' : 'desc',
        ])
            ->paginate(25)
            ->withQueryString();

        $userCounts = $metrics->userListCounts($excluded);

        return view('admin.users.index', [
            'users' => $users,
            'totalUsers' => $userCounts['total'],
            'activeUsers' => $userCounts['active'],
            'hiddenExcluded' => $userCounts['hidden_excluded'],
            'cohorts' => $cohorts,
            'step' => $step,
        ]);
    }

    /**
     * Parse a date from the query string, or null when it is missing, malformed or rejected.
     *
     * @param  callable(Carbon): bool  $accept
     */
    private function parseDate(mixed $value, string $format, callable $accept): ?Carbon
    {
        if (! is_string($value) || ! Carbon::canBeCreatedFromFormat($value, '!'.$format)) {
            return null;
        }

        $date = Carbon::createFromFormat('!'.$format, $value);

        if ($date->format($format) !== $value || ! $accept($date)) {
            return null;
        }

        return $date;
    }

    public function show(User $user, AdminMetricsService $metrics, PremiumGrantService $premium): View
    {
        $metrics->loadUserTotals($user);
        $calendar = $metrics->activityCalendar($user);
        $premiumGrants = $user->premiumGrants()->with('grantedBy')->latest('starts_at')->latest('id')->get();
        $premiumEnd = $premium->currentEnd($user);
        $premiumSubscriptions = $user->premiumSubscriptions()->latest('last_event_at')->latest('id')->get();

        return view('admin.users.show', compact('user', 'calendar', 'premiumGrants', 'premiumEnd', 'premiumSubscriptions'));
    }

    public function suspend(Request $request, User $user): RedirectResponse
    {
        if ($user->is($request->user())) {
            return back()->with('error', 'You cannot suspend your own account.');
        }

        $user->suspended_at = now();
        $user->save();

        return back()->with('success', "User {$user->name} has been suspended.");
    }

    public function unsuspend(Request $request, User $user): RedirectResponse
    {
        if ($user->is($request->user())) {
            return back()->with('error', 'You cannot unsuspend your own account.');
        }

        $user->suspended_at = null;
        $user->save();

        return back()->with('success', "User {$user->name} has been unsuspended.");
    }

    public function exclude(User $user): RedirectResponse
    {
        $user->excluded_from_metrics = true;
        $user->save();

        return back()->with('success', "User {$user->name} is now left out of the metrics.");
    }

    public function include(User $user): RedirectResponse
    {
        $user->excluded_from_metrics = false;
        $user->save();

        return back()->with('success', "User {$user->name} is counted in the metrics again.");
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        if ($user->is($request->user())) {
            return back()->with('error', 'You cannot delete your own account.');
        }

        // Shared piggy banks go on without this account (#576)
        app(SharedPiggyBankService::class)->releaseAccount($user);

        $user->deleteEmailKeyedRows();

        $user->delete();

        return redirect()->route('admin.users.index')->with('success', "User {$user->name} has been deleted.");
    }
}
