<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\PremiumGrantService;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Gift Premium to every account created before a cutoff (#984). Its first run is the
 * launch free year (campaign launch-2026), on production after the launch deploy and
 * before PREMIUM_ENFORCED goes on (#968).
 *
 * A user who already holds a grant of the campaign, revoked or not, is skipped, so a
 * re-run or a revoked gift never grants twice. It prints counts only, never names or
 * addresses, because its output lands in a terminal on production.
 *
 * --only and --except narrow the run to some accounts or leave some out (#1015), by user
 * id because the command line stays in the terminal's history. An id in both is left out.
 * A value that is not a list of ids, or an id no account created before the cutoff has,
 * stops the run before anything is granted, on a dry run too.
 */
class GrantPremium extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:grant-premium
        {--campaign= : The gift campaign, e.g. launch-2026}
        {--months= : How many months each gift lasts}
        {--lifetime : Gifts with no end, instead of --months}
        {--notify : Email each user that they were gifted Premium}
        {--created-before= : Only accounts created before this time, in the app timezone; default now}
        {--only= : Gift only these user ids, separated by commas}
        {--except= : Never gift these user ids, separated by commas}
        {--dry-run : Count without granting}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Gift Premium to every account created before a cutoff, or to some of them';

    /**
     * Execute the console command.
     */
    public function handle(PremiumGrantService $grants): int
    {
        $campaign = trim((string) $this->option('campaign'));
        $months = $this->option('months');
        $lifetime = (bool) $this->option('lifetime');

        if ($campaign === '') {
            $this->error('--campaign is required.');

            return self::FAILURE;
        }

        if ($lifetime === ($months !== null)) {
            $this->error('Pass either --months or --lifetime.');

            return self::FAILURE;
        }

        if (! $lifetime && (! ctype_digit((string) $months) || (int) $months < 1)) {
            $this->error('--months must be a whole number of at least 1.');

            return self::FAILURE;
        }

        $cutoff = $this->cutoff();

        if ($cutoff === null) {
            $this->error('--created-before is not a date.');

            return self::FAILURE;
        }

        $only = $this->ids('only');
        $except = $this->ids('except');

        if ($only === false || $except === false) {
            $this->error('--only and --except take user ids separated by commas, e.g. 2,15.');

            return self::FAILURE;
        }

        $startsAt = now();
        $endsAt = $lifetime ? null : $startsAt->copy()->addMonthsNoOverflow((int) $months);

        $created = User::query()->where('created_at', '<', $cutoff);

        $named = array_unique(array_merge($only ?? [], $except ?? []));
        $unknown = array_diff($named, (clone $created)->whereKey($named)->pluck('id')->all());

        if ($unknown !== []) {
            $this->error('No account created before the cutoff has id: '.implode(', ', $unknown).'.');

            return self::FAILURE;
        }

        $total = (clone $created)->count();
        $selected = (clone $created)
            ->when($only !== null, fn ($query) => $query->whereKey($only))
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except));
        $selectedCount = (clone $selected)->count();
        $eligible = (clone $selected)->whereDoesntHave('premiumGrants', fn ($query) => $query->where('campaign', $campaign));
        $toGrant = (clone $eligible)->count();

        $this->line("Accounts created before {$cutoff->toDateTimeString()} {$cutoff->tzName}: {$total}");

        if ($only !== null) {
            $this->line('Picked by --only: '.count($only));
        }

        if ($except !== null) {
            $this->line('Left out by --except: '.count($except));
        }

        $this->line('Already hold a '.$campaign.' grant: '.($selectedCount - $toGrant));
        $this->line('Email to each user: '.($this->option('notify') ? 'yes' : 'no'));
        $this->line('Gifts end: '.($endsAt ? $endsAt->toDateTimeString().' '.$endsAt->tzName : 'never'));

        if ($this->option('dry-run')) {
            $this->info("Would grant: {$toGrant}");

            return self::SUCCESS;
        }

        $granted = 0;

        $notify = (bool) $this->option('notify');

        $eligible->chunkById(500, function ($users) use ($grants, $startsAt, $endsAt, $campaign, $notify, &$granted) {
            foreach ($users as $user) {
                $grants->grantGift($user, $startsAt, $endsAt, $campaign, notify: $notify);
                $granted++;
            }
        });

        $this->info("Granted: {$granted}");

        return self::SUCCESS;
    }

    /**
     * The user ids of --only or --except: null when the option was not passed, false when
     * its value is not whole numbers of at least 1 separated by commas. Presence is read
     * from the input, because a bare or empty option must stop the run instead of reading
     * as "not passed", which for --only would mean every account.
     *
     * @return list<int>|false|null
     */
    private function ids(string $option): array|false|null
    {
        if (! $this->input->hasParameterOption('--'.$option)) {
            return null;
        }

        $items = explode(',', (string) $this->option($option));

        foreach ($items as $item) {
            if (! ctype_digit($item) || (int) $item < 1) {
                return false;
            }
        }

        return array_values(array_unique(array_map('intval', $items)));
    }

    /**
     * The --created-before time, read in the app timezone that created_at is stored in,
     * so the comparison holds whatever APP_TIMEZONE is. The output names that zone.
     */
    private function cutoff(): ?CarbonInterface
    {
        $value = $this->option('created-before');

        if ($value === null) {
            return now();
        }

        try {
            return Carbon::parse($value, config('app.timezone'));
        } catch (Throwable) {
            return null;
        }
    }
}
