<?php

namespace Database\Factories;

use App\Models\PiggyBank;
use App\Models\PiggyBankInvite;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<PiggyBankInvite>
 */
class PiggyBankInviteFactory extends Factory
{
    /**
     * A pending link created by the piggy bank's owner. The raw token is in token_encrypted,
     * so a test reads it back with $invite->token_encrypted.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $token = Str::random(PiggyBankInvite::TOKEN_LENGTH);

        return [
            'piggy_bank_id' => PiggyBank::factory()->classic(),
            'created_by_user_id' => fn (array $attributes) => PiggyBank::find($attributes['piggy_bank_id'])->user_id,
            'label' => null,
            'token_hash' => PiggyBankInvite::hashToken($token),
            'token_encrypted' => $token,
            'expires_at' => now()->addDays(PiggyBankInvite::DAYS_VALID),
        ];
    }

    public function expired(): static
    {
        return $this->state(fn (array $attributes) => [
            'expires_at' => now()->subMinute(),
        ]);
    }

    public function revoked(): static
    {
        return $this->state(fn (array $attributes) => [
            'revoked_at' => now()->subHour(),
            'token_encrypted' => null,
        ]);
    }
}
