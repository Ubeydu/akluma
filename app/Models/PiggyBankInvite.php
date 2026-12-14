<?php

namespace App\Models;

use Database\Factories\PiggyBankInviteFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * An invite link to a shared piggy bank (#576). The link carries a random 22-character
 * token. Only its SHA-256 is used to find the invite; the token itself is kept encrypted
 * so the owner can copy a pending link again, and is wiped once the link is used or
 * cancelled. A link works once and for DAYS_VALID days.
 *
 * @property int $id
 * @property int $piggy_bank_id
 * @property int|null $created_by_user_id
 * @property string|null $label Who the owner meant the link for; only the owner sees it
 * @property string $token_hash
 * @property string|null $token_encrypted
 * @property Carbon $expires_at
 * @property int|null $accepted_by_user_id
 * @property Carbon|null $accepted_at
 * @property Carbon|null $revoked_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class PiggyBankInvite extends Model
{
    /** @use HasFactory<PiggyBankInviteFactory> */
    use HasFactory;

    use MassPrunable;

    public const DAYS_VALID = 7;

    public const TOKEN_LENGTH = 22;

    protected $fillable = [
        'piggy_bank_id',
        'created_by_user_id',
        'label',
        'token_hash',
        'token_encrypted',
        'expires_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'token_encrypted' => 'encrypted',
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * Create a link for the piggy bank and return the invite with its raw token, which
     * the caller turns into the URL. 22 characters of [A-Za-z0-9] carry about 131 bits.
     *
     * @return array{0: PiggyBankInvite, 1: string}
     */
    public static function issue(PiggyBank $piggyBank, User $creator, ?string $label): array
    {
        $token = Str::random(self::TOKEN_LENGTH);

        $invite = static::create([
            'piggy_bank_id' => $piggyBank->id,
            'created_by_user_id' => $creator->id,
            'label' => $label,
            'token_hash' => static::hashToken($token),
            'token_encrypted' => $token,
            'expires_at' => now()->addDays(self::DAYS_VALID),
        ]);

        return [$invite, $token];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Links that can still be used: not accepted, not cancelled, not expired.
     *
     * @param  Builder<PiggyBankInvite>  $query
     */
    public function scopePending(Builder $query): void
    {
        $query->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now());
    }

    /**
     * Cancel the link and drop the copy of its token.
     */
    public function revoke(): void
    {
        $this->forceFill([
            'revoked_at' => now(),
            'token_encrypted' => null,
        ])->save();
    }

    /**
     * Once a link has expired it can never be used again, so the row, and the encrypted
     * token a pending one still holds, has no further purpose.
     */
    public function prunable(): Builder
    {
        return static::where('expires_at', '<', now());
    }

    public function piggyBank(): BelongsTo
    {
        return $this->belongsTo(PiggyBank::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
