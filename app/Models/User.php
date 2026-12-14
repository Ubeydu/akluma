<?php

namespace App\Models;

use App\Enums\Feature;
use App\Enums\StatisticsPeriod;
use App\Helpers\TimezoneHelper;
use App\Notifications\LocalizedResetPassword;
use App\Notifications\LocalizedVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * @property mixed $language
 * @property string $currency
 */
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'timezone',
        'timezone_hint_hidden_for',
        'language',
        'currency',
        'preferred_piggy_bank_type',
        'piggy_banks_hide_non_active',
        'piggy_banks_newest_first',
        'statistics_period',
        'statistics_hidden_piggy_banks',
        'statistics_hidden_series',
        'accepted_terms_at',
        'accepted_privacy_at',
        'registration_method',
    ];

    /**
     * How an account was created, stored in users.registration_method. NULL means
     * unknown: an account created before #592 that had both a password and a google_id.
     */
    public const REGISTRATION_PASSWORD = 'password';

    public const REGISTRATION_GOOGLE = 'google';

    public const REGISTRATION_EMAIL_CODE = 'email_code';

    /**
     * The model's default attribute values.
     *
     * These mirror the column defaults declared in the migration. Without them a
     * freshly created instance holds null until it is reloaded, and null reads as
     * oldest-first for the sort toggle.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'piggy_banks_hide_non_active' => false,
        'piggy_banks_newest_first' => true,
        'statistics_period' => 'month',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'google_id',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean',
            'piggy_banks_hide_non_active' => 'boolean',
            'piggy_banks_newest_first' => 'boolean',
            'statistics_period' => StatisticsPeriod::class,
            'statistics_hidden_piggy_banks' => 'array',
            'statistics_hidden_series' => 'array',
            'suspended_at' => 'datetime',
            'excluded_from_metrics' => 'boolean',
            'notification_preferences' => 'array',
            'accepted_terms_at' => 'datetime',
            'accepted_privacy_at' => 'datetime',
        ];
    }

    /**
     * Canonicalise the browser-reported timezone on the way into the column.
     *
     * The value arrives from Intl.DateTimeFormat().resolvedOptions().timeZone and is
     * never typed by a human, but browsers still report deprecated aliases such as
     * Asia/Calcutta. Whether PHP can construct those depends on the host, so an alias
     * that works on Fly throws InvalidTimeZoneException in the Sail container, and every
     * authenticated page 500s for that user because TrackUserActivity runs on the whole
     * web group and asks Carbon for the user's local date.
     *
     * Normalising here rather than in the three controllers is deliberate: this bug
     * exists because a write path went unguarded, and a mutator cannot be bypassed by
     * the next one somebody adds. Unresolvable values become UTC rather than being
     * rejected, so a browser reporting something obsolete can still register.
     *
     * A fallback to UTC is logged rather than silent. Identifiers that PHP can construct
     * but that are absent from the canonical set land here, and for eleven of them UTC is
     * a real shift of up to ten hours. On a reminder app that means the 9AM email arrives
     * at the wrong hour, so it needs to be findable in the logs.
     *
     * See dev-notes/codebase-notes/timezone-normalisation.md and issue #493.
     */
    protected function timezone(): Attribute
    {
        return Attribute::make(
            set: function (?string $value): string {
                $normalized = TimezoneHelper::normalize($value);

                if ($normalized === null && filled($value)) {
                    Log::warning('Unresolvable timezone reported, storing UTC instead', [
                        'reported' => $value,
                        'user_id' => $this->getKey(),
                    ]);
                }

                return $normalized ?? 'UTC';
            },
        );
    }

    public function isAdmin(): bool
    {
        return $this->is_admin === true;
    }

    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    public function isExcludedFromMetrics(): bool
    {
        return $this->excluded_from_metrics === true;
    }

    /**
     * Determine if the user has set a password (not a Google-only user).
     */
    public function hasPassword(): bool
    {
        return $this->password !== null;
    }

    /**
     * Whether the user may use a feature, by its tier in config/features.php and the
     * premium launch switch (#951). Every paid entry point asks this.
     */
    public function canUse(Feature $feature): bool
    {
        return Gate::forUser($this)->allows('use-feature', $feature);
    }

    /**
     * Whether the user has premium: any grant open right now, paid or gifted (#984).
     * Reads only Akluma's own premium_grants table, never the payment provider, and is
     * not memoised, so a grant written earlier in the same request counts at once.
     */
    public function hasPremium(): bool
    {
        return $this->premiumGrants()->active()->exists();
    }

    /**
     * Every Premium grant this user has had, active or not (#984).
     */
    public function premiumGrants(): HasMany
    {
        return $this->hasMany(PremiumGrant::class);
    }

    /**
     * Every paid subscription this user has had, for wording only (#985).
     */
    public function premiumSubscriptions(): HasMany
    {
        return $this->hasMany(PremiumSubscription::class);
    }

    public function piggyBanks(): HasMany
    {
        return $this->hasMany(PiggyBank::class);
    }

    /**
     * Whether the user owns, belongs to or has moved money in a shared piggy bank (#576),
     * which is when the Dashboard and Statistics say what they count of shared piggy banks.
     */
    public function hasSharedPiggyBanks(): bool
    {
        return PiggyBank::ownedJoinedOrMovedBy($this)->whereNotNull('piggy_banks.shared_at')->exists();
    }

    /**
     * Piggy banks someone else owns that this user has joined (#576).
     */
    public function sharedPiggyBanks(): BelongsToMany
    {
        return $this->belongsToMany(PiggyBank::class, 'piggy_bank_members')->using(PiggyBankMember::class)->withPivot('joined_at');
    }

    public function vaults(): HasMany
    {
        return $this->hasMany(Vault::class);
    }

    /**
     * The user's support chat with the founder (#771). One per user: a returning user
     * continues the same thread.
     */
    public function chatConversation(): HasOne
    {
        return $this->hasOne(ChatConversation::class);
    }

    public function activityDays(): HasMany
    {
        return $this->hasMany(UserActivityDay::class);
    }

    public function piggyBankTransactions(): HasMany
    {
        return $this->hasMany(PiggyBankTransaction::class);
    }

    /**
     * Income declarations, grouped by currency and then in period order (weeks, months,
     * years) so every consumer sees the same order without repeating it.
     */
    public function incomes(): HasMany
    {
        return $this->hasMany(UserIncome::class)
            ->orderBy('currency')
            ->orderByRaw("FIELD(period, 'weeks', 'months', 'years')");
    }

    /**
     * Today's date in the user's timezone, used to bucket activity-day rows.
     */
    public function currentActivityDate(): string
    {
        return TimezoneHelper::localNow($this->timezone)->toDateString();
    }

    /**
     * Save a new time zone. A hidden device-mismatch hint was a decision about the old zone,
     * so it is cleared with it (#495).
     */
    public function updateTimezone($timezone): void
    {
        $this->update(['timezone' => $timezone, 'timezone_hint_hidden_for' => null]);
    }

    // Add a method to get default preferences
    public function getNotificationPreferencesAttribute($value)
    {
        if (empty($value)) {
            return [
                'email' => ['enabled' => true],
                'sms' => ['enabled' => true],
                'push' => ['enabled' => true],
            ];
        }

        return json_decode($value, true);
    }

    /**
     * A deleted user's pictures live outside the database, so the cascades cannot remove
     * them (#770). Their folder goes once the row is gone; a storage failure is logged and
     * never blocks the deletion, and the nightly orphan sweep removes whatever is left.
     */
    protected static function booted(): void
    {
        static::created(function ($user) {
            $user->notification_preferences = [
                'email' => ['enabled' => true],
                'sms' => ['enabled' => true],
                'push' => ['enabled' => true],
            ];
            $user->save();
        });

        static::deleted(function (User $user) {
            try {
                Storage::deleteDirectory("users/{$user->id}");
            } catch (Throwable $e) {
                Log::error('Could not delete the files of a deleted user.', [
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }

    /**
     * Rows keyed by this account's email rather than its id, which the cascades cannot
     * reach (#527): a password reset token, sign-in codes, and guest drafts made with the
     * address after the last login. Both deletion paths call this before deleting the user.
     */
    public function deleteEmailKeyedRows(): void
    {
        DB::table('password_reset_tokens')->where('email', $this->email)->delete();

        LoginCode::query()->where('email', $this->email)->delete();

        PiggyBankDraft::query()
            ->whereNull('user_id')
            ->where('email', strtolower($this->email))
            ->delete();
    }

    /**
     * Send the email verification notification.
     */
    public function sendEmailVerificationNotification(): void
    {
        $previousLocale = app()->getLocale();
        app()->setLocale($this->language);

        // Change this line
        $this->notify(new LocalizedVerifyEmail);

        app()->setLocale($previousLocale);
    }

    /**
     * Send the password reset notification.
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification($token): void
    {
        $previousLocale = app()->getLocale();
        app()->setLocale($this->language);

        $this->notify(new LocalizedResetPassword($token));

        app()->setLocale($previousLocale);
    }
}
