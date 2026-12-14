<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AddCohortEntriesRequest;
use App\Http\Requests\Admin\StoreCohortRequest;
use App\Http\Requests\Admin\UpdateCohortRequest;
use App\Models\Cohort;
use App\Models\CohortEntry;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class CohortController extends Controller
{
    public function index(): View
    {
        $cohorts = Cohort::query()
            ->withCount('entries')
            ->latest()
            ->get();

        return view('admin.cohorts.index', compact('cohorts'));
    }

    public function store(StoreCohortRequest $request): RedirectResponse
    {
        $cohort = Cohort::create([
            'name' => $request->validated('name'),
            'start_date' => $request->validated('start_date'),
        ]);

        $result = $this->addEmails($cohort, $request->validated('emails') ?? '');

        return redirect()
            ->route('admin.cohorts.show', $cohort)
            ->with('success', "Cohort \"{$cohort->name}\" created. ".$this->summarize($result));
    }

    public function show(Cohort $cohort): View
    {
        $cohort->load(['entries' => fn ($q) => $q->orderBy('email')]);

        $activityCutoff = $cohort->effectiveStartDate();

        $usersByEmail = User::query()
            ->whereIn('email', $cohort->entries->pluck('email'))
            ->withCount(['activityDays as active_days_window_count' => fn ($q) => $q->where('date', '>=', $activityCutoff)])
            ->withSum(['activityDays as seconds_app_window_sum' => fn ($q) => $q->where('date', '>=', $activityCutoff)], 'seconds_via_app')
            ->withSum(['activityDays as seconds_web_window_sum' => fn ($q) => $q->where('date', '>=', $activityCutoff)], 'seconds_via_web')
            ->withExists([
                'piggyBanks as has_active_pb' => fn ($q) => $q->where('status', 'active'),
                'piggyBankTransactions as has_moved_money' => fn ($q) => $q->whereIn('type', ['manual_add', 'manual_withdraw', 'scheduled_add']),
            ])
            ->get()
            ->keyBy(fn (User $user) => strtolower($user->email));

        return view('admin.cohorts.show', compact('cohort', 'usersByEmail'));
    }

    public function update(UpdateCohortRequest $request, Cohort $cohort): RedirectResponse
    {
        $cohort->update(['start_date' => $request->validated('start_date')]);

        return back()->with('success', 'Engagement window now starts '.$cohort->start_date->format('M j, Y').'.');
    }

    public function destroy(Cohort $cohort): RedirectResponse
    {
        $cohort->delete();

        return redirect()
            ->route('admin.cohorts.index')
            ->with('success', "Cohort \"{$cohort->name}\" deleted.");
    }

    public function storeEntries(AddCohortEntriesRequest $request, Cohort $cohort): RedirectResponse
    {
        $result = $this->addEmails($cohort, $request->validated('emails'));

        return back()->with('success', $this->summarize($result));
    }

    public function destroyEntry(Cohort $cohort, CohortEntry $entry): RedirectResponse
    {
        $entry->delete();

        return back()->with('success', "Removed {$entry->email} from the cohort.");
    }

    /**
     * Parse a pasted blob of emails and attach the new ones to the cohort.
     *
     * @return array{added: int, duplicates: int, invalid: int}
     */
    private function addEmails(Cohort $cohort, string $blob): array
    {
        $candidates = collect(preg_split('/[\s,;]+/', $blob, -1, PREG_SPLIT_NO_EMPTY))
            ->map(fn (string $email) => strtolower(trim($email)))
            ->unique()
            ->values();

        [$valid, $invalid] = $candidates->partition(
            fn (string $email) => filter_var($email, FILTER_VALIDATE_EMAIL) !== false
        );

        $existing = $cohort->entries()->pluck('email')->map(fn (string $email) => strtolower($email));
        $new = $valid->diff($existing);

        $cohort->entries()->createMany(
            $new->map(fn (string $email) => ['email' => $email])->all()
        );

        return [
            'added' => $new->count(),
            'duplicates' => $valid->count() - $new->count(),
            'invalid' => $invalid->count(),
        ];
    }

    /**
     * @param  array{added: int, duplicates: int, invalid: int}  $result
     */
    private function summarize(array $result): string
    {
        $parts = ["Added {$result['added']} ".str('email')->plural($result['added']).'.'];

        if ($result['duplicates'] > 0) {
            $parts[] = "Skipped {$result['duplicates']} already on the list.";
        }

        if ($result['invalid'] > 0) {
            $parts[] = "Skipped {$result['invalid']} invalid.";
        }

        return implode(' ', $parts);
    }
}
