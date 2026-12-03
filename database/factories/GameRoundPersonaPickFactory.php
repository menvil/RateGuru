<?php

namespace Database\Factories;

use App\Models\GameRound;
use App\Models\GameRoundPersonaPick;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GameRoundPersonaPick>
 */
class GameRoundPersonaPickFactory extends Factory
{
    /** A Persona choosing option A of a round. */
    public function definition(): array
    {
        return [
            'round_id' => GameRound::factory(),
            'persona_user_id' => User::factory()->persona(),
            'option_position' => 0,
        ];
    }
}
