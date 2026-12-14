<?php

namespace App\Policies;

use App\Models\PiggyBank;
use App\Models\User;

class PiggyBankPolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return false;
    }

    /**
     * Determine whether the user can view the model: its owner or a member (#576).
     */
    public function view(User $user, PiggyBank $piggyBank): bool
    {
        return $user->id === $piggyBank->user_id || $piggyBank->hasMember($user);
    }

    /**
     * Determine whether the user can move money and edit the name, details and target
     * (#576). The owner always passes, as with update(), and the controllers keep refusing
     * moves on a piggy bank that is not active. A member passes only while it is active.
     */
    public function contribute(User $user, PiggyBank $piggyBank): bool
    {
        if ($user->id === $piggyBank->user_id) {
            return true;
        }

        return $piggyBank->status === 'active' && $piggyBank->hasMember($user);
    }

    /**
     * Determine whether the user can create an invite link (#576): the owner of an active
     * classic piggy bank that is not in a vault and has room for another member. This is
     * the check the paid plan will extend.
     */
    public function share(User $user, PiggyBank $piggyBank): bool
    {
        return $user->id === $piggyBank->user_id
            && $piggyBank->isClassic()
            && $piggyBank->status === 'active'
            && $piggyBank->vault_id === null
            && $piggyBank->members()->count() < PiggyBank::MAX_MEMBERS;
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return false;
    }

    /**
     * Determine whether the user can update the model. Owner only: every action not opened
     * to members by view() or contribute() keeps this guard (#576).
     */
    public function update(User $user, PiggyBank $piggyBank): bool
    {
        return $user->id === $piggyBank->user_id;
    }

    /**
     * Determine whether the user can delete the model (#839). Owner only, like update(), in
     * every status and whether or not the piggy bank is shared.
     */
    public function delete(User $user, PiggyBank $piggyBank): bool
    {
        return $user->id === $piggyBank->user_id;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, PiggyBank $piggyBank): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, PiggyBank $piggyBank): bool
    {
        return false;
    }
}
