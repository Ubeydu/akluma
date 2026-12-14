<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Carbon;

/**
 * One person in a shared piggy bank besides its owner (#576), read through
 * PiggyBank::members() and User::sharedPiggyBanks().
 *
 * @property int $id
 * @property int $piggy_bank_id
 * @property int $user_id
 * @property Carbon $joined_at
 */
class PiggyBankMember extends Pivot
{
    protected $table = 'piggy_bank_members';

    public $incrementing = true;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'joined_at' => 'datetime',
        ];
    }
}
