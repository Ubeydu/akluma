<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property string|null $details
 * @property string $created_at
 * @property string $updated_at
 */
class Vault extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'details',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function piggyBanks(): HasMany
    {
        return $this->hasMany(PiggyBank::class);
    }

    /**
     * The date the vault's last active goal is reached: the latest final saving among its active scheduled piggy banks (#578).
     *
     * Each piggy bank's date comes from PiggyBank::finalSaving(), the one definition of a finish
     * date, so the vault never disagrees with the piggy bank cards. Classic, paused, done and
     * cancelled piggy banks are left out, and null means no active scheduled piggy bank has a
     * saving left, in which case the vault shows no date.
     */
    public function finishDate(): ?Carbon
    {
        return $this->piggyBanks()
            ->where('status', 'active')
            ->where('type', 'scheduled')
            ->get()
            ->map(fn (PiggyBank $piggyBank) => $piggyBank->finalSaving()?->saving_date)
            ->filter()
            ->max();
    }

    /**
     * Match my bank's choices on the vault page (#1024): every piggy bank of the vault that can
     * take money, each from PiggyBank::matchMyBankOption(). Nothing is picked there, and the
     * pick decides the currency of the typed figure. The page and the dialog's refresh both
     * read this, so the list has one definition.
     *
     * @return array<int, array<string, mixed>>
     */
    public function matchMyBankOptions(): array
    {
        return $this->piggyBanks()
            ->notShared()
            ->orderBy('name')
            ->get()
            ->filter(fn (PiggyBank $piggyBank): bool => $piggyBank->canTakeMoney())
            ->map(fn (PiggyBank $piggyBank): array => $piggyBank->matchMyBankOption())
            ->values()
            ->all();
    }

    public function getTotalSavedAttribute(): array
    {
        return $this->piggyBanks()
            ->whereIn('status', ['active', 'paused', 'done'])
            ->get()
            ->groupBy('currency')
            ->map(function ($piggyBanks) {
                return $piggyBanks->sum('balance');
            })
            ->toArray();
    }
}
