<?php

namespace Database\Factories;

use App\Enums\PiggyBankEventActor;
use App\Enums\PiggyBankEventType;
use App\Models\PiggyBank;
use App\Models\PiggyBankEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PiggyBankEvent>
 */
class PiggyBankEventFactory extends Factory
{
    protected $model = PiggyBankEvent::class;

    /**
     * A pause by the piggy bank's owner.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'piggy_bank_id' => PiggyBank::factory(),
            'event_type' => PiggyBankEventType::Paused,
            'actor_user_id' => fn (array $attributes) => PiggyBank::find($attributes['piggy_bank_id'])->user_id,
            'actor_type' => PiggyBankEventActor::User,
            'old_values' => ['status' => 'active'],
            'new_values' => ['status' => 'paused'],
        ];
    }
}
