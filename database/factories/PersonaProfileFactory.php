<?php

namespace Database\Factories;

use App\Enums\PersonaActivity;
use App\Enums\PersonaCasing;
use App\Enums\PersonaEmojiFrequency;
use App\Enums\PersonaTemperament;
use App\Enums\PersonaTypos;
use App\Models\PersonaProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PersonaProfile>
 */
class PersonaProfileFactory extends Factory
{
    /**
     * A profile with its account: a Persona made as UserFactory::persona()
     * makes one, writing in English with the habits a new one starts with.
     * Production Personas are only ever made by CreatePersonaAction.
     *
     * The texts generation still reads (short description, character,
     * speech style, topics, never writes about) are left empty: a test that
     * needs one says so.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory()->persona(),
            'languages' => ['en'],
            'emoji_frequency' => PersonaEmojiFrequency::None,
            'favourite_emoji' => [],
            'casing' => PersonaCasing::Normal,
            'typos' => PersonaTypos::None,
            'temperament' => PersonaTemperament::Mixed,
            'activity' => PersonaActivity::Occasional,
            'created_by_user_id' => null,
        ];
    }
}
