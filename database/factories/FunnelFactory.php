<?php

namespace Database\Factories;

use App\Models\Funnel;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Funnel>
 */
class FunnelFactory extends Factory
{
    /** From an arrival to an account within a day, as an administrator saved it. */
    public function definition(): array
    {
        return [
            'name' => 'Funnel '.fake()->unique()->numberBetween(1, 99999),
            'definition' => ['steps' => [['type' => 'landed'], ['type' => 'signed_up']], 'order' => 'in_order', 'window' => 'day', 'audience' => []],
            'is_goal' => false,
            'created_by_user_id' => User::factory()->admin(),
            'lock_version' => 1,
        ];
    }

    public function goal(): static
    {
        return $this->state(['is_goal' => true]);
    }
}
