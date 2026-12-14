<?php

namespace App\Models;

use App\Helpers\CurrencyHelper;
use App\Helpers\MoneyFormatHelper;
use App\Helpers\TimezoneHelper;
use App\Services\ClassicReminderService;
use App\Services\LinkPreviewService;
use App\Services\PiggyBankEventService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\Carbon;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Log;

/**
 * @property int $id
 * @property string $created_at
 * @property string $updated_at
 * @property int $user_id
 * @property string $name
 * @property float $price
 * @property float|null $starting_amount
 * @property string|null $link
 * @property string|null $details
 * @property string $chosen_strategy
 * @property string $selected_frequency
 * @property int|null $reminder_day_of_month
 * @property int|null $reminder_weekday ISO weekday, 1 = Monday to 7 = Sunday
 * @property string $preview_image
 * @property string $currency
 * @property string $status
 * @property string|null $preview_title
 * @property string|null $preview_description
 * @property string|null $preview_url
 * @property float $final_total
 * @property float|null $classic_target
 * @property Carbon|null $classic_target_date The optional date a classic piggy bank aims for (#1104), a calendar date
 * @property float|null $classic_reminder_amount
 * @property string|null $classic_reminder_frequency weeks or months
 * @property bool $classic_reminder_enabled
 * @property Carbon|null $classic_reminder_changed_at
 * @property Carbon|null $shared_at Set when the first member joins, never cleared (#576)
 * @property-read float $remaining_amount
 * @property-read float $original_goal
 * @property-read float $current_goal
 * @property-read float $balance
 * @property string $type
 */
class PiggyBank extends Model
{
    use HasFactory;

    public const STATUS_OPTIONS = ['active', 'paused', 'done', 'cancelled'];

    public const CLASSIC_STATUS_OPTIONS = ['active', 'done', 'cancelled'];

    /**
     * The form fields of the classic savings reminder (#680), as classicReminderValidation()
     * names them.
     */
    public const CLASSIC_REMINDER_FIELDS = [
        'classic_reminder_enabled',
        'classic_reminder_amount',
        'classic_reminder_frequency',
        'classic_reminder_weekday',
        'classic_reminder_day_of_month',
    ];

    public const MAX_ACTIVE_PIGGY_BANKS = 10;

    /**
     * How many people can join a shared piggy bank, not counting its owner (#576).
     */
    public const MAX_MEMBERS = 5;

    /**
     * How many years ahead of today a classic piggy bank's date to aim for may be (#1104).
     */
    public const CLASSIC_TARGET_DATE_MAX_YEARS = 10;

    protected $fillable = [
        'user_id',
        'type',
        'name',
        'price',
        'starting_amount',
        'link',
        'details',
        'chosen_strategy',
        'selected_frequency',
        'reminder_day_of_month',
        'reminder_weekday',
        'preview_image',
        'currency',
        'status',
        'actual_completed_at',
        'cancelled_at',
        'preview_title',
        'preview_description',
        'preview_url',
        'vault_id',
        'final_total',
        'uptodate_final_total',
        'classic_target',
        'classic_target_date',
        'classic_reminder_amount',
        'classic_reminder_frequency',
        'classic_reminder_enabled',
        'classic_reminder_changed_at',
    ];

    protected $attributes = [
        'type' => 'scheduled',
        'preview_image' => 'images/piggy_banks/default_piggy_bank.png',
        'currency' => 'TRY',
        'status' => 'active',
    ];

    protected $casts = [
        'actual_completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'reminder_day_of_month' => 'integer',
        'reminder_weekday' => 'integer',
        'classic_target_date' => 'date',
        'classic_reminder_amount' => 'decimal:2',
        'classic_reminder_enabled' => 'boolean',
        'classic_reminder_changed_at' => 'datetime',
        'shared_at' => 'datetime',
    ];

    public function isClassic(): bool
    {
        return $this->type === 'classic';
    }

    /**
     * Whether money can be added or taken out right now.
     *
     * A classic piggy bank is closed for good once done or cancelled (#594). A scheduled one
     * takes money only while active (#469). The money form, its preview and save, and Match
     * my bank's list of piggy banks (#1024) all ask here, so the rule has one home.
     */
    public function canTakeMoney(): bool
    {
        if ($this->isClassic()) {
            return ! in_array($this->status, ['done', 'cancelled']);
        }

        return $this->status === 'active';
    }

    /**
     * The balance as the ledger's sum, a string at the currency's decimals. The database adds
     * the decimal column, so no float is involved: a float handed to CurrencyHelper::money()
     * loses its cents without an error. Use this where the figure goes into Money arithmetic.
     */
    public function ledgerBalance(): string
    {
        return self::ledgerSum([$this->id], $this->currency);
    }

    /**
     * What Akluma holds against the account behind this piggy bank, for Match my bank (#1024).
     *
     * In a vault, the money of every active, paused and done piggy bank of the vault in this
     * piggy bank's currency, the same piggy banks Vault::getTotalSavedAttribute() counts,
     * because one account balance covers them all. Without a vault, this piggy bank's own
     * balance. A string at the currency's decimals, like ledgerBalance().
     */
    public function matchMyBankTotal(): string
    {
        if (! $this->vault_id) {
            return $this->ledgerBalance();
        }

        $piggyBankIds = self::query()
            ->where('vault_id', $this->vault_id)
            ->whereIn('status', ['active', 'paused', 'done'])
            ->where('currency', $this->currency)
            ->pluck('id')
            ->all();

        return self::ledgerSum($piggyBankIds, $this->currency);
    }

    /**
     * The piggy banks that can receive the difference when the typed figure is compared with
     * this one's total (#1024): this piggy bank first, then the vault's other piggy banks in
     * the same currency that can take money. Without a vault, this piggy bank alone.
     *
     * @return Collection<int, self>
     */
    public function matchMyBankChoices(): Collection
    {
        $siblings = $this->vault_id
            ? self::query()
                ->where('vault_id', $this->vault_id)
                ->where('currency', $this->currency)
                ->whereKeyNot($this->id)
                ->notShared()
                ->orderBy('name')
                ->get()
                ->filter(fn (self $sibling): bool => $sibling->canTakeMoney())
            : collect();

        return collect([$this])->concat($siblings)->values();
    }

    /**
     * This piggy bank as one choice in Match my bank's dialog (#1024): what the picker shows,
     * what the balance field needs to know about its currency, and the two figures the dialog
     * compares while the saver types. The `_minor` figures are hundredths as integers, so the
     * browser subtracts whole numbers and never floats.
     *
     * @return array{id: int, name: string, type: string, currency: string, balance: string, balance_minor: int, total: string, total_minor: int, has_decimals: bool, decimals_note: ?string}
     */
    public function matchMyBankOption(): array
    {
        $locale = app()->getLocale();
        $balance = CurrencyHelper::money($this->ledgerBalance(), $this->currency);
        $total = CurrencyHelper::money($this->matchMyBankTotal(), $this->currency);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'type' => $this->type,
            'currency' => $this->currency,
            'balance' => $balance->formatToLocale($locale),
            'balance_minor' => $balance->getAmount()->multipliedBy(100)->toInt(),
            'total' => $total->formatToLocale($locale),
            'total_minor' => $total->getAmount()->multipliedBy(100)->toInt(),
            'has_decimals' => CurrencyHelper::hasDecimalPlaces($this->currency),
            'decimals_note' => CurrencyHelper::decimalsNote($this->currency),
        ];
    }

    /**
     * The ledger's sum for some piggy banks of one currency, as a string at that currency's decimals.
     *
     * @param  array<int, int>  $piggyBankIds
     */
    private static function ledgerSum(array $piggyBankIds, string $currency): string
    {
        $sum = PiggyBankTransaction::query()->whereIn('piggy_bank_id', $piggyBankIds)->sum('amount');

        return (string) BigDecimal::of((string) $sum)
            ->toScale(CurrencyHelper::decimalPlaces($currency), RoundingMode::HalfUp);
    }

    /**
     * Whether this is a classic piggy bank with a target set (#594).
     */
    public function hasTarget(): bool
    {
        return $this->isClassic() && $this->classic_target !== null;
    }

    /**
     * Whether a classic piggy bank's balance has reached its target.
     *
     * A milestone, not a status: reaching the target never changes the status, and a
     * classic piggy bank stays active until the user empties it or marks it done.
     */
    public function hasReachedTarget(): bool
    {
        return $this->hasTarget() && $this->balance >= $this->current_goal;
    }

    /**
     * How far a piggy bank is towards its goal, as a whole percentage (#584).
     *
     * The one source of the figure for every bar and every "60% saved" text. It covers a
     * scheduled piggy bank and a classic one with a target. Capped at 100 once the goal is
     * passed, and floored at 0 because unticking a saving can drive a balance negative
     * (#468). It reads 100 only when the balance has reached the goal, so 199 of 200 is 99.
     * 0 for a classic piggy bank without a target.
     */
    public function progressPercent(): int
    {
        $hasGoal = $this->hasTarget() || ! $this->isClassic();

        if (! $hasGoal || $this->current_goal <= 0) {
            return 0;
        }

        $percent = (int) max(0, min(100, round($this->balance / $this->current_goal * 100)));

        return $this->balance < $this->current_goal ? min($percent, 99) : $percent;
    }

    /**
     * The line shown in place of the remaining amount once a classic target is reached.
     *
     * One wording for the top card, the financial summary and the money-move reply (#683).
     * Null while the target is not reached, or when there is no target.
     */
    public function targetReachedMessage(): ?string
    {
        if (! $this->hasReachedTarget()) {
            return null;
        }

        return $this->balance > $this->current_goal
            ? __('You saved more than your goal!')
            : __('You reached your goal!');
    }

    /**
     * Whether this is a classic piggy bank with a date to aim for (#1104).
     */
    public function hasTargetDate(): bool
    {
        return $this->isClassic() && $this->classic_target_date !== null;
    }

    /**
     * How many days are left until the date to aim for, counted in $timezone (#1104).
     *
     * 0 on the day itself. Null when there is no date or it has passed. The stored date is
     * a calendar date, so both sides are compared as dates: today comes from
     * TimezoneHelper::localNow(), which keeps Carbon::setTestNow() and the local Test Tools
     * working, and each viewer passes their own timezone.
     */
    public function targetDateDaysLeft(?string $timezone): ?int
    {
        if (! $this->hasTargetDate() || $this->targetDatePassed($timezone)) {
            return null;
        }

        $today = Carbon::createFromFormat('Y-m-d', TimezoneHelper::localNow($timezone)->toDateString(), 'UTC')->startOfDay();
        $date = Carbon::createFromFormat('Y-m-d', $this->classic_target_date->toDateString(), 'UTC')->startOfDay();

        return (int) $today->diffInDays($date);
    }

    /**
     * Whether the date to aim for is before today in $timezone (#1104).
     *
     * Still false on the day itself, the boundary finalSavingDatePassed() uses. Nothing
     * happens by itself when this turns true; the piggy bank page only says so.
     */
    public function targetDatePassed(?string $timezone): bool
    {
        return $this->hasTargetDate()
            && $this->classic_target_date->toDateString() < TimezoneHelper::localNow($timezone)->toDateString();
    }

    /**
     * The savings reminder in one line for the settings card (#680): "€50.00 every Friday",
     * "€50.00 on day 5 of every month", or "Off". A rule that is off while the target is
     * reached says so, since reaching the target is what switches it off.
     */
    public function classicReminderSummary(): string
    {
        $hasRule = $this->classic_reminder_amount !== null
            && in_array($this->classic_reminder_frequency, ClassicReminderService::FREQUENCIES, true);

        if (! $this->classic_reminder_enabled || ! $hasRule) {
            return $hasRule && $this->hasReachedTarget()
                ? __('classic_reminder_summary_off_target')
                : __('classic_reminder_summary_off');
        }

        $amount = MoneyFormatHelper::format((float) $this->classic_reminder_amount, $this->currency);

        if ($this->classic_reminder_frequency === 'weeks') {
            return __('classic_reminder_summary_weekly', [
                'amount' => $amount,
                'weekday' => Carbon::create(2024, 1, $this->reminder_weekday)->locale(app()->getLocale())->dayName,
            ]);
        }

        return __('classic_reminder_summary_monthly', ['amount' => $amount, 'day' => $this->reminder_day_of_month]);
    }

    /**
     * Every classic creation path ends here: signed in, and the guest stash after login or
     * registration. The savings reminder fields (#680) go through
     * ClassicReminderService::applyRule(), so no path can drop them.
     *
     * A date to aim for (#1104) that is not after the new owner's today is dropped, and the
     * piggy bank is created without one. The forms refuse such a date, so this only happens
     * to a guest whose stashed form waited in the session past its date.
     *
     * @param  array{name: string, currency: string, link: ?string, details: ?string, classic_target?: ?string, classic_target_date?: ?string, classic_reminder_enabled?: mixed, classic_reminder_amount?: ?string, classic_reminder_frequency?: ?string, classic_reminder_weekday?: mixed, classic_reminder_day_of_month?: mixed}  $data
     * @param  array{image: ?string, title: ?string, description: ?string, url: ?string}  $preview
     */
    public static function createClassic(int $userId, array $data, array $preview = []): self
    {
        $targetDate = $data['classic_target_date'] ?? null;
        $ownerToday = TimezoneHelper::localNow(User::query()->whereKey($userId)->value('timezone'))->toDateString();

        if ($targetDate !== null && $targetDate <= $ownerToday) {
            $targetDate = null;
        }

        $piggyBank = new self([
            'user_id' => $userId,
            'type' => 'classic',
            'name' => $data['name'],
            'currency' => $data['currency'],
            'link' => $data['link'] ?? null,
            'details' => $data['details'] ?? null,
            'classic_target' => $data['classic_target'] ?? null,
            'classic_target_date' => $targetDate,
            'price' => 0,
            'final_total' => 0,
            'preview_image' => $preview['image'] ?? 'images/piggy_banks/default_piggy_bank.png',
            'preview_title' => $preview['title'] ?? null,
            'preview_description' => $preview['description'] ?? null,
            'preview_url' => $preview['url'] ?? null,
        ]);

        app(ClassicReminderService::class)->applyRule($piggyBank, $data);

        DB::transaction(function () use ($piggyBank) {
            $piggyBank->save();
            app(PiggyBankEventService::class)->recordCreation($piggyBank);
        });

        return $piggyBank;
    }

    /**
     * Rules and messages for the optional classic target (#594), at the currency's precision.
     *
     * One definition for every form that sets the target: creation, the guest stash and the
     * edit form. The amount rules are CurrencyHelper::amountRules(), the ones the add and
     * take-out form uses. An unknown currency is checked with two decimals and refused by
     * its own rule.
     *
     * @return array{0: array<int, string>, 1: array<string, string>}
     */
    public static function classicTargetValidation(?string $currency): array
    {
        $invalidMessage = CurrencyHelper::hasDecimalPlaces($currency)
            ? __('classic_target_invalid')
            : __('classic_target_invalid_whole');

        return [
            ['nullable', ...CurrencyHelper::amountRules($currency)],
            [
                'classic_target.numeric' => $invalidMessage,
                'classic_target.regex' => $invalidMessage,
                'classic_target.min' => __('classic_target_min'),
            ],
        ];
    }

    /**
     * Rules and messages for the optional date to aim for (#1104).
     *
     * One definition for every form that sets the date: creation, the guest stash and the
     * edit form. $today is the today of the person setting the date, so the caller decides
     * whose timezone counts. The date must be after that day and at most
     * CLASSIC_TARGET_DATE_MAX_YEARS years after it.
     *
     * @return array{0: array<int, string>, 1: array<string, string>}
     */
    public static function classicTargetDateValidation(Carbon $today): array
    {
        $latest = Carbon::createFromFormat('Y-m-d', $today->toDateString(), 'UTC')
            ->startOfDay()
            ->addYears(self::CLASSIC_TARGET_DATE_MAX_YEARS);

        return [
            [
                'nullable',
                'date_format:Y-m-d',
                'after:'.$today->toDateString(),
                'before_or_equal:'.$latest->toDateString(),
            ],
            [
                'classic_target_date.date_format' => __('classic_target_date_after_today'),
                'classic_target_date.after' => __('classic_target_date_after_today'),
                'classic_target_date.before_or_equal' => __('classic_target_date_too_far'),
            ],
        ];
    }

    /**
     * Rules and messages for the optional classic savings reminder (#680).
     *
     * One definition for every form that sets the rule: creation, the guest stash and the
     * edit form. The switch is a hidden 0 followed by a checkbox, so it is always submitted.
     * While it is on, the amount, the rhythm and the day for that rhythm are required.
     * While it is off the fields are optional but still checked, and they are kept, so
     * switching back on restores them. The amount uses the add and take-out form's rules,
     * and while the switch is on it may not be more than a submitted target (the whole
     * target, not what is left, so a normal habit stays valid near the end).
     *
     * @param  array<string, mixed>  $input  The submitted form data
     * @return array{0: array<string, array<int, mixed>>, 1: array<string, string>}
     */
    public static function classicReminderValidation(?string $currency, array $input): array
    {
        $enabled = filter_var($input['classic_reminder_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $frequency = $input['classic_reminder_frequency'] ?? null;
        $target = $input['classic_target'] ?? null;
        $invalidMessage = CurrencyHelper::hasDecimalPlaces($currency)
            ? __('classic_reminder_amount_invalid')
            : __('classic_reminder_amount_invalid_whole');

        return [
            [
                'classic_reminder_enabled' => ['sometimes', 'boolean'],
                'classic_reminder_amount' => [
                    Rule::requiredIf($enabled),
                    'nullable',
                    ...CurrencyHelper::amountRules($currency),
                    function (string $attribute, mixed $value, Closure $fail) use ($enabled, $target) {
                        if ($enabled && is_numeric($target) && is_numeric($value) && (float) $value > (float) $target) {
                            $fail(__('classic_reminder_amount_over_target'));
                        }
                    },
                ],
                'classic_reminder_frequency' => [
                    Rule::requiredIf($enabled),
                    'nullable',
                    Rule::in(ClassicReminderService::FREQUENCIES),
                ],
                'classic_reminder_weekday' => [
                    Rule::requiredIf($enabled && $frequency === 'weeks'),
                    'nullable',
                    'integer',
                    'between:1,7',
                ],
                'classic_reminder_day_of_month' => [
                    Rule::requiredIf($enabled && $frequency === 'months'),
                    'nullable',
                    'integer',
                    'between:1,31',
                ],
            ],
            [
                'classic_reminder_amount.required' => __('classic_reminder_amount_required'),
                'classic_reminder_amount.numeric' => $invalidMessage,
                'classic_reminder_amount.regex' => $invalidMessage,
                'classic_reminder_amount.min' => __('classic_reminder_amount_min'),
                'classic_reminder_frequency' => __('classic_reminder_frequency_required'),
                'classic_reminder_weekday' => __('classic_reminder_weekday_required'),
                'classic_reminder_day_of_month' => __('classic_reminder_day_of_month_required'),
            ],
        ];
    }

    /**
     * Create a classic piggy bank from session-stashed guest data, if present.
     */
    public static function createClassicFromSession(int $userId): ?self
    {
        if (! session()->has('pending_classic_piggy_bank')) {
            return null;
        }

        $activeCount = self::where('user_id', $userId)
            ->whereIn('status', ['active', 'paused'])
            ->count();

        if ($activeCount >= self::MAX_ACTIVE_PIGGY_BANKS) {
            session()->forget('pending_classic_piggy_bank');

            return null;
        }

        $data = session()->pull('pending_classic_piggy_bank');
        $preview = app(LinkPreviewService::class)->getPreviewDataOrFallback($data['link'] ?? null);

        return static::createClassic($userId, $data, $preview);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scheduledSavings(): HasMany
    {
        return $this->hasMany(ScheduledSaving::class);
    }

    /**
     * The saving that ends the plan: the pending, non-archived saving with the latest due date (#629).
     *
     * This is the "final saving" as #572 defined it, and its date is the date the saver reaches
     * the goal. Saved, skipped and archived rows are ignored, and null means nothing is pending.
     * saving_number is an identity, not an order: a resume re-dates only pending rows and a
     * recalculation numbers its rows above every existing one, so the highest number can be due
     * before the last pending saving. The number only breaks a same-day tie.
     */
    public function finalSaving(): ?ScheduledSaving
    {
        return $this->scheduledSavings()
            ->where('status', ScheduledSaving::STATUS_PENDING)
            ->active()
            ->orderByDesc('saving_date')
            ->orderByDesc('saving_number')
            ->first();
    }

    /**
     * The amount the saver chose per saving, for the income share (#76): the first saving of
     * the newest schedule generation.
     *
     * The last saving can be smaller than the others, or larger when a small leftover was
     * folded into it (#1079), so it cannot stand for the plan. A recalculation numbers its
     * rows above every existing one under a higher recalculation_version, so the newest
     * generation's first row carries the amount the saver typed last. A Spread skip can raise
     * that row, an inaccuracy that predates #1079.
     */
    public function periodicSavingAmount(): ?float
    {
        $amount = $this->scheduledSavings()
            ->orderByDesc('recalculation_version')
            ->orderBy('saving_number')
            ->value('amount');

        return $amount === null ? null : (float) $amount;
    }

    /**
     * The amount a goal change remakes the plan at (#573, Decision 14): the amount most
     * pending savings have, and on a tie the one that comes first in due-date order.
     *
     * Plans with unequal savings are ordinary: a Spread skip (#572), a smaller or folded last
     * saving (#1079) and "Lower my savings" (#1105) all produce them. A plan's only remaining
     * saving is usually that smaller or folded last one, so with exactly one pending saving
     * this is periodicSavingAmount(), the amount the saver chose last. Null means nothing is
     * pending. The income share keeps reading periodicSavingAmount().
     */
    public function usualSavingAmount(): ?string
    {
        $amounts = $this->scheduledSavings()
            ->where('status', ScheduledSaving::STATUS_PENDING)
            ->active()
            ->orderBy('saving_date')
            ->orderBy('saving_number')
            ->get()
            ->map(fn (ScheduledSaving $saving) => $saving->amount);

        if ($amounts->isEmpty()) {
            return null;
        }

        if ($amounts->count() === 1) {
            return number_format($this->periodicSavingAmount(), 2, '.', '');
        }

        $counts = $amounts->countBy();

        return (string) $counts->search($counts->max());
    }

    /**
     * The lowest and the highest amount of the pending savings when they are not all the
     * same, for the labels that would otherwise name one amount (#573). Null when one amount
     * describes the plan.
     *
     * The last saving is left out, because a re-plan and the creation flow end most plans on
     * a smaller or folded last saving (#1079): six of 150 and a last one of 100 is a plan of
     * 150. What makes a plan uneven here is a Spread skip (#572) or "Lower my savings" (#1105).
     *
     * @return array{0: string, 1: string}|null
     */
    public function pendingSavingAmountRange(): ?array
    {
        $amounts = $this->scheduledSavings()
            ->where('status', ScheduledSaving::STATUS_PENDING)
            ->active()
            ->orderBy('saving_date')
            ->orderBy('saving_number')
            ->get()
            ->map(fn (ScheduledSaving $saving) => $saving->amount);

        $amounts->pop();

        if ($amounts->unique()->count() < 2) {
            return null;
        }

        $sorted = $amounts->sortBy(fn (string $amount) => (float) $amount)->values();

        return [$sorted->first(), $sorted->last()];
    }

    /**
     * Whether the final saving is dated before today in the owner's timezone (#1040).
     *
     * The card and the financial summary then say when the last saving was due, because
     * "the date you will reach your goal" would name a day that is over. On the final
     * saving's own day this is still false, the same boundary the forecast strip uses.
     * Today is computed in PHP so Carbon::setTestNow() and the local Test Tools apply.
     */
    public function finalSavingDatePassed(): bool
    {
        $finalSaving = $this->finalSaving();

        return $finalSaving !== null
            && $finalSaving->saving_date->toDateString() < TimezoneHelper::localNow($this->user->timezone)->toDateString();
    }

    /**
     * The saving Add Money pays first: the pending, non-archived saving with the earliest due date (#865).
     *
     * The same order ScheduledSavingMarkService::allocate() covers savings in, so the money
     * card's quick amount is always the first saving the dialog lists. A past-due saving
     * comes before any upcoming one, and null means nothing is pending.
     */
    public function nextSaving(): ?ScheduledSaving
    {
        return $this->scheduledSavings()
            ->where('status', ScheduledSaving::STATUS_PENDING)
            ->active()
            ->orderBy('saving_date')
            ->orderBy('saving_number')
            ->first();
    }

    /**
     * The scheduled money card's quick amount: the next saving's amount (#865), or null when nothing is pending.
     *
     * The value is in the form the add-money field accepts, as in quickAddChips(), and the
     * label is the chip's whole text. A done or cancelled piggy bank has none (#1139): an
     * early finish leaves its planned savings pending, and none of them is coming.
     *
     * @return array{value: string, label: string}|null
     */
    public function nextSavingChip(): ?array
    {
        if (in_array($this->status, ['done', 'cancelled'], true)) {
            return null;
        }

        $nextSaving = $this->nextSaving();
        if (! $nextSaving) {
            return null;
        }

        $amount = (float) $nextSaving->amount;

        return [
            'value' => CurrencyHelper::hasDecimalPlaces($this->currency) ? number_format($amount, 2, '.', '') : (string) (int) $amount,
            'label' => __('money_card_next_saving_chip', ['amount' => MoneyFormatHelper::format($amount, $this->currency)]),
        ];
    }

    /**
     * Eloquent accessor for the "remaining_amount" attribute.
     *
     * Always calculated on the fly from the current goal and the transaction ledger (#470).
     * There is no stored copy: the piggy_banks.remaining_amount column was dropped on
     * 2026-09-22, because a cached figure could drift from its own definition.
     *
     * Returns how much more needs to be saved to reach the current goal.
     *
     * Formula: current_goal - balance, rounded to 2 decimals as the stored column was.
     * Negative value means user exceeded their goal.
     *
     * A classic piggy bank has something left to save only when it has a target (#594);
     * without one this is always 0.
     *
     * ⚠️ This method is called automatically by Laravel/Eloquent
     * when you access $piggyBank->remaining_amount.
     *
     * @noinspection PhpUnused
     */
    public function getRemainingAmountAttribute(): float
    {
        if ($this->isClassic() && ! $this->hasTarget()) {
            return 0.0;
        }

        try {
            return round($this->current_goal - $this->balance, 2);
        } catch (\Throwable $e) {
            Log::error('Invalid money calculation in piggy bank', [
                'piggy_bank_id' => $this->id,
                'final_total' => $this->final_total,
                'actual_final_total_saved' => $this->balance,
                'uptodate_final_total' => $this->uptodate_final_total,
                'currency' => $this->currency,
                'error' => $e->getMessage(),
            ]);

            return 0.0;
        }
    }

    /**
     * The financial summary's label for current_goal (#897).
     *
     * "Original Goal" until the schedule changes the goal; after that the goal is the
     * up-to-date total, labelled "Updated Goal" on a finished piggy bank and
     * "Current Projected Total" on one still running.
     */
    public function goalLabel(): string
    {
        if (! $this->uptodate_final_total || $this->uptodate_final_total == $this->final_total) {
            return __('Original Goal');
        }

        return in_array($this->status, ['done', 'cancelled']) ? __('Updated Goal') : __('Current Projected Total');
    }

    /**
     * Eloquent accessor for the "final_total" attribute.
     *
     * This method returns the stable, stored value of the user's intended total—
     * i.e., the amount the user will find in their piggy bank if they complete all scheduled savings,
     * **regardless of any manual additions or withdrawals** made along the way.
     *
     * This is set at creation (starting amount + planned savings) and never changes afterwards;
     * setFinalTotalAttribute() refuses any later change. A goal that changes after creation is
     * stored in uptodate_final_total, and current_goal is the figure to read. It is NOT dynamically
     * recalculated from transaction history, and does not reflect the live current balance.
     *
     * Usage example: $piggyBank->final_total (used in Blade and PHP)
     *
     * @noinspection PhpUnused
     */
    public function getFinalTotalAttribute(): float
    {
        // Always return the stored attribute.
        return $this->attributes['final_total'] ?? 0.0;
    }

    /**
     * Eloquent mutator for the "final_total" attribute.
     *
     * final_total is the original goal, written once at creation. Once the piggy bank exists,
     * any attempt to change it throws instead of being silently dropped, whether it comes from
     * update(), fill() or property assignment. Write a changed goal to uptodate_final_total.
     *
     * @throws \LogicException
     *
     * @noinspection PhpUnused
     */
    public function setFinalTotalAttribute(mixed $value): void
    {
        if ($this->exists && (float) $value !== (float) ($this->attributes['final_total'] ?? 0)) {
            throw new \LogicException(
                'final_total is the original goal and cannot change after creation. Write a changed goal to uptodate_final_total.'
            );
        }

        $this->attributes['final_total'] = $value;
    }

    /**
     * The goal set at creation (starting amount + planned savings). Never changes afterwards.
     *
     * Readable name for the "final_total" column.
     *
     * Usage: $piggyBank->original_goal
     *
     * @noinspection PhpUnused
     */
    public function getOriginalGoalAttribute(): float
    {
        return $this->final_total;
    }

    /**
     * The goal the user is saving towards right now.
     *
     * A recalculation that enlarges the goal stores the new figure in "uptodate_final_total".
     * Until that happens the column is NULL and the original goal still applies.
     * Every screen that shows or divides by "the goal" must read this, not final_total.
     *
     * A classic piggy bank's goal is its optional target in "classic_target" (#594), and 0
     * when it has none. Its final_total is always 0 and uptodate_final_total is never set.
     *
     * Usage: $piggyBank->current_goal
     *
     * @noinspection PhpUnused
     */
    public function getCurrentGoalAttribute(): float
    {
        if ($this->isClassic()) {
            return (float) ($this->classic_target ?? 0);
        }

        return (float) ($this->uptodate_final_total ?? $this->final_total);
    }

    /**
     * The money actually in the piggy bank, summed from the transaction ledger.
     *
     * Usage: $piggyBank->balance
     *
     * @noinspection PhpUnused
     */
    public function getBalanceAttribute(): float
    {
        // Sum all transaction amounts (additions and withdrawals)
        return $this->transactions()->sum('amount');
    }

    /**
     * Older name for the balance, kept for existing callers.
     *
     * Usage: $piggyBank->actual_final_total_saved
     *
     * @noinspection PhpUnused
     */
    public function getActualFinalTotalSavedAttribute(): float
    {
        return $this->balance;
    }

    /**
     * Where the balance comes from, in the three parts that always add up to it (#646).
     *
     * One grouped read of the ledger, so it sums the same rows as balance. The plan part nets
     * ticks against unticks, and the manual part is signed: negative when more was taken out
     * than added. The ledger type is a database enum, so no other type can exist.
     *
     * @return array{starting: float, plan: float, manual: float}
     */
    public function savedBreakdown(): array
    {
        $sums = $this->transactions()
            ->selectRaw('type, SUM(amount) as total')
            ->groupBy('type')
            ->pluck('total', 'type');

        return [
            'starting' => round((float) ($sums['starting_amount'] ?? 0), 2),
            'plan' => round((float) ($sums['scheduled_add'] ?? 0), 2),
            'manual' => round((float) ($sums['manual_add'] ?? 0) + (float) ($sums['manual_withdraw'] ?? 0), 2),
        ];
    }

    /**
     * The last few distinct amounts added by hand, newest first, as quick-add chips (#594).
     *
     * Each chip carries the amount in the form the add-money field accepts ("50.00", or
     * "5000" for a zero-decimal currency) and a formatted label. Withdrawals never appear.
     *
     * @return array<int, array{value: string, label: string}>
     */
    public function quickAddChips(int $limit = 3): array
    {
        $hasDecimals = CurrencyHelper::hasDecimalPlaces($this->currency);

        return $this->transactions()
            ->where('type', 'manual_add')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(50)
            ->pluck('amount')
            ->map(fn ($amount) => (float) $amount)
            ->unique()
            ->take($limit)
            ->map(fn (float $amount) => [
                'value' => $hasDecimals ? number_format($amount, 2, '.', '') : (string) (int) $amount,
                'label' => MoneyFormatHelper::format($amount, $this->currency),
            ])
            ->values()
            ->all();
    }

    public static function getStatusOptions(): array
    {
        return self::STATUS_OPTIONS;
    }

    /**
     * The classic savings reminders that fell due for this piggy bank (#680).
     */
    public function classicReminderSends(): HasMany
    {
        return $this->hasMany(ClassicReminderSend::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(PiggyBankTransaction::class);
    }

    /**
     * The append-only log of this piggy bank's state changes (#472).
     */
    public function events(): HasMany
    {
        return $this->hasMany(PiggyBankEvent::class);
    }

    public function vault(): BelongsTo
    {
        return $this->belongsTo(Vault::class);
    }

    /**
     * Everyone in a shared piggy bank besides its owner (#576), with the date each joined.
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'piggy_bank_members')->using(PiggyBankMember::class)->withPivot('joined_at');
    }

    /**
     * Invite links to this piggy bank, in every state (#576).
     */
    public function invites(): HasMany
    {
        return $this->hasMany(PiggyBankInvite::class);
    }

    /**
     * Whether anyone has ever joined. Stays true after every member has left, so the
     * Shared label, the vault lock and the dashboard exclusions never flip back.
     */
    public function isShared(): bool
    {
        return $this->shared_at !== null;
    }

    public function hasMember(User $user): bool
    {
        return $this->members()->whereKey($user->id)->exists();
    }

    /**
     * Piggy banks the user owns or has joined (#576).
     *
     * @param  Builder<PiggyBank>  $query
     */
    public function scopeOwnedOrJoinedBy(Builder $query, User $user): void
    {
        $query->where(function (Builder $query) use ($user) {
            $query->where('piggy_banks.user_id', $user->id)
                ->orWhereHas('members', fn (Builder $members) => $members->whereKey($user->id));
        });
    }

    /**
     * The piggy banks Statistics counts for the user (#576): owned, joined, or holding a
     * ledger row the user made (a shared piggy bank they left or were removed from, or one
     * they owned that passed to another member).
     *
     * @param  Builder<PiggyBank>  $query
     */
    public function scopeOwnedJoinedOrMovedBy(Builder $query, User $user): void
    {
        $query->where(function (Builder $query) use ($user) {
            $query->where('piggy_banks.user_id', $user->id)
                ->orWhereHas('members', fn (Builder $members) => $members->whereKey($user->id))
                ->orWhereHas('transactions', fn (Builder $rows) => $rows->where('user_id', $user->id));
        });
    }

    /**
     * Piggy banks nobody has ever joined.
     *
     * @param  Builder<PiggyBank>  $query
     */
    public function scopeNotShared(Builder $query): void
    {
        $query->whereNull('piggy_banks.shared_at');
    }
}
