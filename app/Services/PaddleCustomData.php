<?php

namespace App\Services;

use App\Models\User;

/**
 * The custom data that ties a Paddle checkout to an Akluma user (#985). Akluma's server
 * writes it into the transaction it creates for each Buy click, and Paddle copies it to
 * the subscription and every renewal.
 *
 * It carries a signature as well as the user id, because Paddle's client-side token is
 * public: anyone could open a checkout of their own with a made-up akluma_user_id. The
 * webhook trusts only data this server signed. Renewals are matched through the earlier
 * grant instead, so changing the app key never breaks a running subscription.
 */
class PaddleCustomData
{
    /**
     * @return array{akluma_user_id: int, akluma_sig: string}
     */
    public function forUser(User $user): array
    {
        return [
            'akluma_user_id' => $user->id,
            'akluma_sig' => $this->sign($user->id),
        ];
    }

    /**
     * The user the custom data names, or null when it is missing, unsigned, signed with
     * another key, or names a user who no longer exists.
     *
     * @param  array<string, mixed>|null  $customData
     */
    public function userFrom(?array $customData): ?User
    {
        $userId = filter_var($customData['akluma_user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $signature = $customData['akluma_sig'] ?? null;

        if ($userId === false || ! is_string($signature) || ! hash_equals($this->sign($userId), $signature)) {
            return null;
        }

        return User::query()->find($userId);
    }

    private function sign(int $userId): string
    {
        return hash_hmac('sha256', 'paddle-checkout:'.$userId, (string) config('app.key'));
    }
}
